<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\MailDeliveryException;
use App\Http\Controllers\Controller;
use App\Models\LegalAcceptance;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\User;
use App\Rules\NormalizablePhone;
use App\Http\Controllers\TeacherProfileController;
use App\Notifications\WelcomeParentNotification;
use App\Notifications\WelcomeTeacherNotification;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    public function create(Request $request): Response
    {
        // "Soy profesor"/"Soy padre" en la landing llegan con ?role=... — se
        // valida contra una lista blanca (nunca se confía en el string crudo)
        // y se pasa como prop para que Register.vue preseleccione y BLOQUEE
        // el paso 1, en vez de que el usuario tenga que volver a elegir.
        $role = $request->query('role');
        $lockedRole = in_array($role, ['parent', 'teacher'], true) ? $role : null;

        return Inertia::render('Auth/Register', [
            'lockedRole' => $lockedRole,
            'googleLoginEnabled' => GoogleAuthController::isAvailable(),
            // Catálogo cerrado de materias para el paso del profesor (se eligen, no se escriben).
            'subjects' => Subject::forPicker(),
            // Niveles educativos con su tarifa Base y PRO (el profesor elige cuáles dicta).
            'educationLevels' => TeacherProfileController::levelOptions(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if (\App\Models\ClosureBlocklist::blocks((string) $request->input('email'), $request->input('phone'))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['email' => 'No es posible crear una cuenta con estos datos. Escríbenos a soporte.']);
        }
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            // H-12 (bug hermano) — El registro validaba solo la longitud, así
            // que aceptaba "12345" y creaba una cuenta con un teléfono que
            // NUNCA podría verificarse. Ahora usa la misma regla que el perfil
            // (App\Rules\NormalizablePhone → User::normalizePhone()), de modo
            // que el número que entra al sistema es siempre uno que el flujo de
            // verificación por WhatsApp puede procesar.
            //
            // Sigue siendo opcional: quien no quiera darlo, no lo da.
            'phone' => ['nullable', 'string', 'max:20', new NormalizablePhone],
            'role' => 'required|in:parent,teacher',
            'accepted_terms' => 'accepted',
            // Avisos por WhatsApp: casilla propia, sin marcar por defecto y solo con teléfono (ver WhatsAppConsent::TEXT).
            'whatsapp_consent' => 'sometimes|boolean',
            // Profesor: materias del catálogo cerrado, solo por id (ver TeacherProfileController::subjectRules).
            // Para un padre el campo se descarta.
            'subject_ids' => ['exclude_unless:role,teacher', 'required', 'array', 'min:1', 'max:'.TeacherProfileController::MAX_SUBJECTS],
            'subject_ids.*' => ['exclude_unless:role,teacher', 'integer', 'distinct', TeacherProfileController::catalogSubjectExists()],
            'teacher_subject_names' => ['prohibited'],
            // Profesor: niveles educativos que pide dictar; quedan pendientes hasta que el admin los verifique.
            'education_level_ids' => ['exclude_unless:role,teacher', 'required', 'array', 'min:1', 'max:10'],
            'education_level_ids.*' => ['exclude_unless:role,teacher', 'integer', 'distinct', TeacherProfileController::activeLevelExists()],
        ], [
            'accepted_terms.accepted' => 'Debes aceptar los Términos y Condiciones y la Política de Privacidad para continuar.',
            ...TeacherProfileController::SUBJECT_MESSAGES,
            ...TeacherProfileController::LEVEL_MESSAGES,
        ]);

        // Envuelto en transacción: encontrado al corregir el abort_if() de
        // abajo (mismo bug ya arreglado en ClassRequestController::store(),
        // commit 206d886) - sin transacción, User::create() y
        // TeacherProfile::create() ya habían escrito filas reales ANTES de
        // llegar al chequeo de materias, así que lanzar una excepción ahí
        // dejaba una cuenta huérfana a medio crear en vez de simplemente
        // no crear nada (confirmado con una prueba real que falló primero
        // en assertDatabaseCount('users', 0) antes de este cambio - no
        // asumido). El comentario original de NotProfane.php ya reconocía
        // este riesgo ("ninguno de esos dos flujos usa DB::transaction()
        // hoy, así que fallar tarde ahí dejaría filas huérfanas") como una
        // razón para preferir rechazar en el validate() inicial - pero no
        // elimina el riesgo si de todos modos se llega aquí, así que se
        // cierra la brecha en la fuente en vez de seguir dependiendo solo
        // de que el validate() inicial atrape todo antes.
        $user = DB::transaction(function () use ($request) {
            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'phone' => $request->phone,
                'email_verified_at' => app()->environment('local') ? now() : null,
            ]);

            $user->assignRole($request->role);

            if ($request->role === 'teacher') {
                $profile = TeacherProfile::create(['user_id' => $user->id, 'hourly_rate' => 20]);

                // Ids ya validados contra el catálogo (exists): aquí no se crea ninguna materia.
                $profile->subjects()->sync(
                    collect($request->input('subject_ids', []))->map(fn ($id) => (int) $id)->unique()
                        ->mapWithKeys(fn (int $id) => [$id => ['specific_rate' => null]])
                        ->all()
                );
                TeacherProfileController::syncEducationLevels($profile, $request->input('education_level_ids', []));
            }

            // P0-K: versión + timestamp de lo aceptado, en la misma transacción.
            LegalAcceptance::recordCurrent($user, $request);

            if ($request->boolean('whatsapp_consent') && filled($request->phone)) {
                $user->optInToWhatsApp('registration');
            }

            return $user;
        });

        // La cuenta ya está confirmada: se autentica ANTES del evento para que
        // un fallo del correo de verificación no deje al usuario creado, sin
        // sesión y con un 500 (reintentar el registro chocaría con el email).
        Auth::login($user);

        $verificationMailFailed = false;
        try {
            event(new Registered($user));
        } catch (MailDeliveryException $e) {
            // Solo el fallo de ENTREGA del correo se recupera; cualquier otra
            // excepción de un listener sigue propagándose.
            report($e);
            $verificationMailFailed = true;
        }

        // El onboarding in-app (canal database) no depende del correo.
        $welcome = $request->role === 'parent' ? new WelcomeParentNotification() : new WelcomeTeacherNotification();
        $user->notify($welcome);
        $user->update(['welcome_notification_sent_at' => now()]);

        // El correo ya no es requisito de acceso: un fallo de entrega del correo de confirmación opcional no
        // interrumpe el registro (se reportó arriba) y la persona entra directamente a su panel.

        $next = $request->role === 'parent' ? route('students.create') : route('teacher.setup');

        // Quien aceptó los avisos y dio un teléfono pasa por la verificación (un código que pide él mismo; puede omitirla y
        // seguir usando MOVA con avisos por correo e internos). Al terminar vuelve a su siguiente paso de incorporación.
        if ($user->whatsapp_opt_in_at !== null && filled($user->phone) && PhoneVerificationController::isAvailable()) {
            session()->put('url.intended', $next);

            return redirect()->route('phone.verification.notice');
        }

        return redirect()->to($next);
    }
}
