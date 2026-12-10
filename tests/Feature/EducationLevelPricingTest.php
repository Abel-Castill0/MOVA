<?php

namespace Tests\Feature;

use App\Models\ClassRequest;
use App\Models\EducationLevel;
use App\Models\Lesson;
use App\Models\Student;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Services\PricingService;
use Database\Seeders\EducationLevelSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\Support\Day;
use Tests\TestCase;

/**
 * Tarifas por nivel educativo: catálogo education_levels (Base/PRO), niveles por profesor con verificación del admin,
 * nivel obligatorio en la solicitud, tarifa calculada y congelada en el servidor (PricingService +
 * LessonSchedulingService) y compatibilidad con el historial. MOVA no cobra la clase al padre (MOVA_V1_DECISIONS §7):
 * el «monto» de la clase es price_frozen_pen, y el profesor consume 1 crédito por hora en todos los niveles.
 */
class EducationLevelPricingTest extends TestCase
{
    use RefreshDatabase;

    private Subject $subject;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        foreach (['admin', 'teacher', 'parent'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->seed(EducationLevelSeeder::class);
        $this->subject = Subject::firstOrCreate(['name' => 'Matemática']);
    }

    // 1 ─ PricingService: S/ 20, 20, 30, 35 (Base) y 25, 25, 35, 40 (PRO), siempre 1 crédito.
    public function test_pricing_service_returns_the_exact_base_and_pro_rates_with_one_credit(): void
    {
        $service = app(PricingService::class);
        $base = TeacherProfile::create(['user_id' => User::factory()->create()->id]);
        $pro = new class extends TeacherProfile {
            public function isPro(): bool
            {
                return true;
            }
        };

        $expected = ['primaria' => ['20.00', '25.00'], 'secundaria' => ['20.00', '25.00'], 'preuniversitario' => ['30.00', '35.00'], 'universitario' => ['35.00', '40.00']];
        foreach ($expected as $slug => [$baseRate, $proRate]) {
            $level = $this->level($slug);
            $this->assertSame(['hourly_rate' => $baseRate, 'credits_cost' => 1, 'tier' => 'base', 'currency' => 'PEN'], $service->resolveHourlyRate($base, $level), $slug);
            $this->assertSame(['hourly_rate' => $proRate, 'credits_cost' => 1, 'tier' => 'pro', 'currency' => 'PEN'], $service->resolveHourlyRate($pro, $level), $slug);
        }
    }

    public function test_pro_tier_follows_the_existing_experience_rule(): void
    {
        [, $profile] = $this->verifiedTeacher();
        $this->assertFalse($profile->isPro());

        $profile->forceFill(['completed_classes_count' => 5])->save();
        DB::table('teacher_reviews')->insert($this->reviewRow($profile, 5));

        $this->assertTrue($profile->fresh()->isPro());
        $this->assertSame('35.00', app(PricingService::class)->resolveHourlyRate($profile->fresh(), $this->level('preuniversitario'))['hourly_rate']);
    }

    // 2 ─ Niveles pedidos por el profesor: no son reservables hasta que el admin los verifica.
    public function test_requested_levels_are_not_bookable_until_the_admin_verifies_them(): void
    {
        [$teacher, $profile] = $this->verifiedTeacher(); // backfill/regla de compatibilidad: Primaria y Secundaria
        $this->actingAs($teacher)->patch(route('teacher.profile.update'), [
            'mentorship_slots_total' => 0,
            'subject_ids' => [$this->subject->id],
            'education_level_ids' => [$this->level('preuniversitario')->id, $this->level('universitario')->id],
        ])->assertSessionHasNoErrors();

        $this->assertFalse($profile->hasVerifiedLevel($this->level('universitario')->id), 'Pedido, pero pendiente.');
        $this->assertSame([], $this->publicLevelSlugs($profile), 'Quitó Primaria/Secundaria y lo nuevo sigue pendiente.');

        [$parent, $student] = $this->parentWithStudent();
        $this->request($parent, $student, 'universitario', ['teacher_referral_code' => $profile->referral_code])
            ->assertSessionHasErrors('education_level_id');

        $admin = $this->admin();
        $this->actingAs($admin)->post(route('admin.teachers.levels.verify', [$profile, $this->level('universitario')]))->assertRedirect();

        $this->assertSame(['universitario'], $this->publicLevelSlugs($profile));
        $this->request($parent, $student, 'universitario', ['teacher_referral_code' => $profile->referral_code])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->level('universitario')->id, ClassRequest::latest('id')->first()->education_level_id);

        // Revocar lo vuelve a pendiente y deja de ser reservable.
        $this->actingAs($admin)->post(route('admin.teachers.levels.revoke', [$profile, $this->level('universitario')]))->assertRedirect();
        $this->assertFalse($profile->fresh()->hasVerifiedLevel($this->level('universitario')->id));
    }

    public function test_verifying_a_teacher_approves_the_levels_they_requested(): void
    {
        $user = User::factory()->create();
        $user->assignRole('teacher');
        $profile = TeacherProfile::create(['user_id' => $user->id, 'is_verified' => false]);
        $profile->educationLevels()->attach($this->level('preuniversitario')->id, ['is_verified' => false]);

        $this->actingAs($this->admin())->post(route('admin.teachers.verify', $profile))->assertRedirect();

        $this->assertSame(['preuniversitario'], $this->publicLevelSlugs($profile->fresh()), 'Solo lo que pidió, sin añadir Primaria/Secundaria.');
    }

    public function test_bulk_verification_never_re_approves_a_revoked_level_nor_one_the_admin_did_not_see(): void
    {
        $admin = $this->admin();
        $user = User::factory()->create();
        $user->assignRole('teacher');
        $profile = TeacherProfile::create(['user_id' => $user->id, 'is_verified' => false]);
        $profile->educationLevels()->attach([
            $this->level('primaria')->id => ['is_verified' => false],
            $this->level('universitario')->id => ['is_verified' => false],
            $this->level('preuniversitario')->id => ['is_verified' => false],
        ]);
        // El admin revocó Universitario antes (queda marcado) y no vio Preuniversitario (lo añadió el profesor después).
        $this->actingAs($admin)->post(route('admin.teachers.levels.revoke', [$profile, $this->level('universitario')]));

        $this->actingAs($admin)->post(route('admin.teachers.verify', $profile), [
            'level_ids' => [$this->level('primaria')->id, $this->level('universitario')->id],
        ])->assertRedirect();

        $this->assertSame(['primaria'], $this->publicLevelSlugs($profile->fresh()));

        // Repetir la verificación sobre un perfil ya verificado no aprueba nada nuevo.
        $this->actingAs($admin)->post(route('admin.teachers.verify', $profile))->assertRedirect();
        $this->assertSame(['primaria'], $this->publicLevelSlugs($profile->fresh()));
    }

    public function test_revoking_the_level_after_the_proposal_blocks_the_lesson_and_reserves_no_credits(): void
    {
        [$teacher, $profile] = $this->verifiedTeacher(credits: 5);
        [$parent, $student] = $this->parentWithStudent();
        $this->request($parent, $student, 'secundaria')->assertSessionHasNoErrors();
        $request = ClassRequest::firstOrFail();

        $this->actingAs($teacher)->post(route('teacher.requests.counteroffer', $request), [
            'counteroffer_time' => Carbon::parse($request->preferred_date.' 15:00', 'America/Lima')->utc()->toIso8601String(),
            'duration_minutes' => 60,
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin())->post(route('admin.teachers.levels.revoke', [$profile, $this->level('secundaria')]));

        $request->refresh();
        $this->actingAs($parent)->post(route('class-requests.counteroffer.accept', $request), ['counteroffer_ref' => $request->counterofferRef()]);

        $this->assertDatabaseCount('classes', 0);
        $this->assertSame(5, (int) $profile->fresh()->credits_available);
        $this->assertSame(0, (int) $profile->fresh()->credits_reserved);
    }

    // 3 ─ Un nivel no verificado se rechaza con 422 y no crea nada.
    public function test_booking_a_level_the_teacher_has_not_verified_fails_with_422_and_creates_nothing(): void
    {
        [, $profile] = $this->verifiedTeacher(); // Primaria y Secundaria
        [$parent, $student] = $this->parentWithStudent();

        $this->actingAs($parent)->postJson(route('class-requests.store'), [
            ...Day::tomorrow(),
            'student_id' => $student->id,
            'subject_id' => $this->subject->id,
            'education_level_id' => $this->level('universitario')->id,
            'teacher_referral_code' => $profile->referral_code,
            'help_needed' => 'Integrales dobles para el parcial.',
        ])->assertStatus(422)->assertJsonValidationErrors('education_level_id');

        $this->actingAs($parent)->postJson(route('class-requests.store'), [
            ...Day::tomorrow(), 'student_id' => $student->id, 'subject_id' => $this->subject->id, 'help_needed' => 'Sin nivel elegido.',
        ])->assertStatus(422)->assertJsonValidationErrors('education_level_id');

        $this->assertDatabaseCount('class_requests', 0);
        $this->assertDatabaseCount('classes', 0);
        $this->assertDatabaseCount('credit_transactions', 0);
    }

    // 4 ─ El monto de la clase sale del nivel × horas, ignorando cualquier precio enviado en la request.
    public function test_the_lesson_amount_is_level_rate_times_hours_and_ignores_client_prices(): void
    {
        [$teacher, $profile] = $this->verifiedTeacher(credits: 10);
        $this->actingAs($this->admin())->post(route('admin.teachers.levels.verify', [$profile, $this->level('universitario')]));
        [$parent, $student] = $this->parentWithStudent();

        $this->request($parent, $student, 'universitario', ['price' => 1, 'hourly_rate' => 1, 'price_frozen_pen' => 1, 'amount' => 1])
            ->assertSessionHasNoErrors();
        $lesson = $this->proposeAndConfirm($teacher, $parent, ClassRequest::firstOrFail(), 90); // 90 min = 2 horas de crédito

        $this->assertSame('35.00', $lesson->hourly_rate_frozen_pen);
        $this->assertSame('70.00', $lesson->price_frozen_pen);
        $this->assertSame($this->level('universitario')->id, $lesson->education_level_id);
        $this->assertSame(8, (int) $profile->fresh()->credits_available, '1 crédito por hora: 2 reservados.');
        $this->assertSame(2, (int) $profile->fresh()->credits_reserved);
    }

    // 5 ─ Snapshot inmutable.
    public function test_a_price_change_never_alters_an_existing_lesson(): void
    {
        [$teacher] = $this->verifiedTeacher();
        [$parent, $student] = $this->parentWithStudent();
        $this->request($parent, $student, 'secundaria')->assertSessionHasNoErrors();
        $lesson = $this->proposeAndConfirm($teacher, $parent, ClassRequest::firstOrFail(), 60);
        $this->assertSame('20.00', $lesson->price_frozen_pen);

        $this->level('secundaria')->update(['base_price' => '99.00', 'pro_price' => '120.00']);

        $this->assertSame('20.00', $lesson->fresh()->price_frozen_pen);
        $this->assertSame('20.00', $lesson->fresh()->hourly_rate_frozen_pen);
    }

    // 6 ─ Historial sin nivel: carga en padre, profesor y admin sin 500 y conserva su regla anterior.
    public function test_legacy_requests_and_lessons_without_level_keep_working(): void
    {
        [$teacher, $profile] = $this->verifiedTeacher();
        [$parent, $student] = $this->parentWithStudent();
        $legacy = ClassRequest::create(['student_id' => $student->id, 'subject_id' => $this->subject->id, 'help_needed' => 'Solicitud antigua sin nivel.', 'status' => 'open']);
        Lesson::create(['teacher_profile_id' => $profile->id, 'student_id' => $student->id, 'start_time' => now()->subDays(3), 'duration_minutes' => 60, 'price_frozen_pen' => '20.00', 'status' => 'completed']);

        $this->actingAs($parent)->get(route('class-requests.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('requests.0.education_level', null));
        $this->actingAs($teacher)->get(route('teacher.requests'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('requests.0.id', $legacy->id)->where('requests.0.hourly_rate', null));
        $this->actingAs($parent)->get(route('parent.lessons'))->assertOk();
        $this->actingAs($teacher)->get(route('teacher.lessons'))->assertOk();
        $this->actingAs($this->admin())->get(route('admin.teachers.pending'))->assertOk();
        $this->actingAs($this->admin())->get(route('admin.lessons'))->assertOk();
    }

    // 7 ─ Solo Universitario verificado: «Desde S/ 35/h» y no recibe solicitudes de Primaria.
    public function test_a_university_only_teacher_starts_at_35_and_never_gets_primary_requests(): void
    {
        $user = User::factory()->create();
        $user->assignRole('teacher');
        $profile = TeacherProfile::create(['user_id' => $user->id, 'is_verified' => false, 'credits_available' => 5]);
        $profile->subjects()->sync([$this->subject->id]);
        $profile->educationLevels()->attach($this->level('universitario')->id, ['is_verified' => false]);
        $this->actingAs($this->admin())->post(route('admin.teachers.verify', $profile))->assertRedirect();

        $this->get(route('teachers.show', $profile))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('teacher.starting_rate', '35.00')->where('teacher.education_levels.0.slug', 'universitario'));
        $this->get(route('marketplace'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('teachers.data.0.starting_rate', '35.00'));

        [$parent, $student] = $this->parentWithStudent();
        $this->request($parent, $student, 'primaria')->assertSessionHasNoErrors(); // solicitud general de Primaria
        $primary = ClassRequest::firstOrFail();

        $this->actingAs($user)->get(route('teacher.requests'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('requests', []));
        $this->assertFalse($primary->fresh()->isEligibleTeacherUser($user), 'No se le avisa.');
        $this->actingAs($user)->post(route('teacher.requests.counteroffer', $primary), [
            'counteroffer_time' => Carbon::parse(Day::tomorrow()['preferred_date'].' 15:00', 'America/Lima')->utc()->toIso8601String(),
            'duration_minutes' => 60,
        ])->assertForbidden();
        $this->assertSame('open', $primary->fresh()->status);
    }

    public function test_the_teacher_sees_the_booked_level_and_its_rate_in_the_inbox(): void
    {
        [$teacher] = $this->verifiedTeacher();
        [$parent, $student] = $this->parentWithStudent();
        $this->request($parent, $student, 'secundaria')->assertSessionHasNoErrors();

        $this->actingAs($teacher)->get(route('teacher.requests'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('requests.0.education_level.name', 'Secundaria')
                ->where('requests.0.hourly_rate', '20.00')
                ->where('requests.0.help_needed', 'Necesita repasar ecuaciones.'));
    }

    public function test_migration_backfill_gives_already_verified_teachers_primary_and_secondary(): void
    {
        $profile = TeacherProfile::create(['user_id' => User::factory()->create()->id, 'is_verified' => false]);
        DB::table('teacher_profiles')->where('id', $profile->id)->update(['is_verified' => true]); // verificado «antes» de los niveles
        $this->assertFalse($profile->educationLevels()->exists());

        $migration = require database_path('migrations/2026_12_10_000001_create_education_levels_and_teacher_levels.php');
        $migration->up(); // idempotente: tablas y columnas ya existen
        $migration->up();

        $this->assertSame(['primaria', 'secundaria'], $this->publicLevelSlugs($profile->fresh()));
        $this->assertSame(4, EducationLevel::count());
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function level(string $slug): EducationLevel
    {
        return EducationLevel::where('slug', $slug)->firstOrFail();
    }

    /** @return list<string> */
    private function publicLevelSlugs(TeacherProfile $profile): array
    {
        return $profile->verifiedEducationLevels()->pluck('slug')->all();
    }

    /** Profesor verificado (recibe Primaria y Secundaria por la regla de compatibilidad). */
    private function verifiedTeacher(int $credits = 10): array
    {
        $user = User::factory()->create();
        $user->assignRole('teacher');
        $profile = TeacherProfile::create(['user_id' => $user->id, 'hourly_rate' => 20, 'bio' => 'Profesor.', 'is_verified' => true, 'credits_available' => $credits, 'credits_reserved' => 0]);
        $profile->subjects()->sync([$this->subject->id => ['specific_rate' => null]]);

        return [$user, $profile];
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        return $admin;
    }

    private function parentWithStudent(): array
    {
        $parent = User::factory()->create(['phone' => '911222333']);
        $parent->assignRole('parent');
        $student = Student::create(['parent_user_id' => $parent->id, 'first_name' => 'Ana', 'last_name' => 'Pérez', 'birth_date' => '2010-05-01', 'grade_level' => 'secundaria', 'school' => 'Colegio']);

        return [$parent, $student];
    }

    private function request(User $parent, Student $student, string $levelSlug, array $extra = [])
    {
        return $this->actingAs($parent)->post(route('class-requests.store'), array_merge([
            ...Day::tomorrow(),
            'student_id' => $student->id,
            'subject_id' => $this->subject->id,
            'education_level_id' => $this->level($levelSlug)->id,
            'help_needed' => 'Necesita repasar ecuaciones.',
        ], $extra));
    }

    private function proposeAndConfirm(User $teacher, User $parent, ClassRequest $request, int $minutes): Lesson
    {
        $this->actingAs($teacher)->post(route('teacher.requests.counteroffer', $request), [
            'counteroffer_time' => Carbon::parse($request->preferred_date.' 15:00', 'America/Lima')->utc()->toIso8601String(),
            'duration_minutes' => $minutes,
        ])->assertSessionHasNoErrors();

        $request->refresh();
        $this->actingAs($parent)->post(route('class-requests.counteroffer.accept', $request), ['counteroffer_ref' => $request->counterofferRef()])
            ->assertSessionHasNoErrors();

        return Lesson::where('class_request_id', $request->id)->firstOrFail();
    }

    private function reviewRow(TeacherProfile $profile, int $rating): array
    {
        [$parent, $student] = $this->parentWithStudent();
        $lesson = Lesson::create(['teacher_profile_id' => $profile->id, 'student_id' => $student->id, 'start_time' => now()->subDays(2), 'duration_minutes' => 60, 'price_frozen_pen' => '20.00', 'status' => 'completed']);

        return ['lesson_id' => $lesson->id, 'teacher_profile_id' => $profile->id, 'parent_id' => $parent->id, 'student_id' => $student->id, 'rating' => $rating, 'comment' => 'Muy bien', 'is_visible' => true, 'created_at' => now(), 'updated_at' => now()];
    }
}
