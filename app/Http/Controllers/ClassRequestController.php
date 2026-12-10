<?php

namespace App\Http\Controllers;

use App\Events\ClassRequestCreated;
use App\Models\ClassEvent;
use App\Models\ClassOffer;
use App\Models\ClassRequest;
use App\Models\ClassRequestTeacherDecline;
use App\Models\EducationLevel;
use App\Models\Student;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Notifications\ClassRequestRejectedNotification;
use App\Services\ClassRequestNotifier;
use App\Services\PricingService;
use App\Support\LimaClock;
use App\Support\RequestSlots;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ClassRequestController extends Controller
{
    public function create(Request $request)
    {
        // Encontrado durante el cierre de la familia P0 de exposición
        // pública (docs/MOVA_DESIGN_AUDIT_FINAL.md): esta ruta exige
        // `role:parent`, no es pública — pero CUALQUIER padre autenticado
        // puede pasar `?offer_id=N` (IDs secuenciales, fáciles de
        // enumerar) y antes recibía el `ClassOffer` completo con
        // `teacherProfile.user` SIN ninguna restricción de columnas.
        // Verificado con json_encode() antes de corregir: filtraba
        // yape_number/plin_number/referral_code del profesor (además de
        // lo que TeacherProfile::$hidden ya cubre) y el `User` completo
        // del profesor — email, phone, phone_verification_code_hash,
        // suspension_reason, etc. — a un padre que no tiene ninguna
        // relación todavía con ese profesor. Mismo patrón de raíz que
        // MarketplaceController/WelcomeController/AdminController: una
        // relación cargada sin proyección explícita. Create.vue solo lee
        // subject.name, teacher_profile.hourly_rate y
        // teacher_profile.user.name (verificado leyendo la plantilla).
        $offer = $request->offer_id
            ? ClassOffer::select(['id', 'teacher_profile_id', 'subject_id', 'specific_rate'])
                ->with(['subject:id,name', 'teacherProfile:id,user_id,hourly_rate', 'teacherProfile.user:id,name'])
                ->findOrFail($request->offer_id)
            : null;

        // ?code=ABC123 desde "Solicitar clase" en el marketplace — prellena
        // el input, pero el valor real sigue resolviéndose en store() contra
        // la BD; esto es solo conveniencia de UI.
        $prefillCode = $request->filled('code') ? strtoupper(trim((string) $request->query('code'))) : null;

        // ?subject_id=N desde las tarjetas de "Materias disponibles" de la
        // landing (Welcome.vue) — antes enlazaban a un marketplace con
        // filtro por materia que ya no existe; ahora abren directo el
        // formulario con la materia elegida, sin preseleccionar profesor.
        $prefillSubjectId = $request->filled('subject_id') && ! $offer
            ? Subject::where('id', $request->query('subject_id'))->value('id')
            : null;

        return Inertia::render('ClassRequests/Create', [
            // has_teachers: si HOY hay algún profesor verificado que recibiría una solicitud general de esa materia.
            // El formulario lo dice antes de enviar, para no prometer una entrega que no existe.
            'subjects' => (function () {
                $withTeachers = Subject::idsWithVerifiedTeachers();

                return Subject::orderBy('name')->get(['id', 'name', 'level'])
                    ->map(fn (Subject $s) => [...$s->only(['id', 'name', 'level']), 'has_teachers' => $withTeachers->contains($s->id)])
                    ->values();
            })(),
            'students' => auth()->user()->students()->get(),
            'offer' => $offer,
            'isMentorship' => $request->boolean('is_mentorship'),
            'prefillReferralCode' => $prefillCode,
            // Niveles educativos (tarifa Base y PRO por hora). Con una oferta, solo los niveles VERIFICADOS de ese profesor
            // con su tarifa real para él.
            'educationLevels' => EducationLevel::active()->ordered()->get(['id', 'name', 'slug', 'base_price', 'pro_price', 'credits_cost']),
            'offerLevels' => $offer ? $this->publicLevels(TeacherProfile::find($offer->teacher_profile_id), $offer->specific_rate) : null,
            'prefillSubjectId' => $prefillSubjectId,
            // Franjas y límites: única fuente en config/class_requests.php. Hoy y el horizonte se calculan en Lima
            // en el servidor, para que el navegador no decida qué día es.
            'slots' => collect(RequestSlots::all())->map(fn ($s, $key) => ['value' => $key, ...$s])->values(),
            'todayLima' => RequestSlots::today(),
            'maxDaysAhead' => (int) config('class_requests.max_days_ahead', 60),
        ]);
    }

    /**
     * Búsqueda en vivo para el input "Código del profesor" — el padre ve a
     * quién le llegaría la solicitud ANTES de enviarla. Solo lectura, sin
     * side effects; la resolución real (la que de verdad importa) vuelve a
     * pasar por aquí mismo dentro de store(), nunca confía en lo que el
     * frontend ya validó.
     */
    public function lookupTeacherByCode(Request $request)
    {
        $code = strtoupper(trim((string) $request->query('code', '')));

        $profile = $code !== '' ? TeacherProfile::where('referral_code', $code)
            ->where('is_verified', true)->whereHas('user', fn ($q) => $q->whereNull('account_closed_at'))
            ->with('user')
            ->first() : null;

        if (! $profile) {
            return response()->json(['found' => false]);
        }

        return response()->json([
            'found' => true,
            'name' => $profile->user->name,
            // Solo los niveles VERIFICADOS (los únicos reservables) con la tarifa que cobra este profesor.
            'levels' => $this->publicLevels($profile),
        ]);
    }

    /**
     * Niveles VERIFICADOS de un profesor con la tarifa que cobra (la de la oferta si es más baja), recortados a lo que
     * necesita el formulario. Nunca el pivote ni el escalafón.
     */
    private function publicLevels(?TeacherProfile $profile, ?string $offerRate = null): array
    {
        if (! $profile) {
            return [];
        }
        $pricing = app(PricingService::class);

        return $profile->verifiedEducationLevels()->get()->map(fn (EducationLevel $level) => [
            'id' => $level->id,
            'name' => $level->name,
            'slug' => $level->slug,
            'hourly_rate' => $pricing->lessonPrice($profile, $level, 1, $offerRate)['hourly_rate'],
        ])->values()->all();
    }

    /**
     * Ventana de deduplicación: un reintento de red (no un doble-click —
     * eso ya lo cubre `form.processing` en Create.vue) que reenvía
     * exactamente la misma intención debe colapsar en UNA sola solicitud,
     * no crear una segunda. 30s cubre con margen cualquier timeout/retry
     * de red real; no bloquea que el mismo padre pida la misma materia
     * otra vez minutos después, que es una intención distinta y legítima.
     */
    private const DUPLICATE_SUBMISSION_WINDOW_SECONDS = 30;

    /**
     * Servidor = autoridad: el día debe existir, no ser pasado en hora de Lima ni estar fuera del horizonte, y si es hoy
     * la franja no puede haber terminado ya. Un fallo es un error de formulario (preferred_date / preferred_slot).
     */
    private function assertPreferredDay(array $data): void
    {
        $date = $data['preferred_date'] ?? null;
        $slot = $data['preferred_slot'] ?? null;
        if ($date === null && $slot === null) {
            return;
        }
        if ($date === null || $slot === null || ! RequestSlots::isValidDate($date)) {
            throw ValidationException::withMessages(['preferred_date' => 'Elige un día y una franja válidos.']);
        }

        $today = RequestSlots::today();
        $limit = \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $today, LimaClock::TIMEZONE)
            ->addDays((int) config('class_requests.max_days_ahead', 60))->format('Y-m-d');
        if ($date < $today) {
            throw ValidationException::withMessages(['preferred_date' => 'Ese día ya pasó. Elige hoy o una fecha futura.']);
        }
        if ($date > $limit) {
            throw ValidationException::withMessages(['preferred_date' => 'Elige un día dentro de los próximos '.config('class_requests.max_days_ahead', 60).' días.']);
        }
        if (RequestSlots::hasEnded($date, $slot)) {
            throw ValidationException::withMessages(['preferred_slot' => 'Esa franja de hoy ya terminó. Elige otra o un día posterior.']);
        }
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'student_id' => 'required|exists:students,id',
            'subject_id' => 'required|exists:subjects,id',
            // Nivel educativo: fija la tarifa (PricingService). Obligatorio en solicitudes nuevas.
            'education_level_id' => ['required', 'integer', Rule::exists('education_levels', 'id')->where('is_active', true)],
            'class_offer_id' => 'nullable|exists:class_offers,id',
            'teacher_referral_code' => 'nullable|string|max:6',
            'is_mentorship' => 'sometimes|boolean',
            'help_needed' => 'required|string|max:2000',
            'preferred_times' => 'nullable|array|list|max:6',
            'preferred_times.*' => ['required', 'string', 'distinct', Rule::in([
                'morning_weekday', 'afternoon_weekday', 'evening_weekday',
                'morning_weekend', 'afternoon_weekend', 'flexible',
            ])],
            // Día + franja (Lima). Preferencia, nunca una reserva. Obligatorios en una clase puntual; el
            // acompañamiento continuo no tiene un día concreto.
            'preferred_date' => [Rule::requiredIf(fn () => ! $request->boolean('is_mentorship')), 'nullable', 'date_format:Y-m-d'],
            'preferred_slot' => [Rule::requiredIf(fn () => ! $request->boolean('is_mentorship')), 'nullable', Rule::in(RequestSlots::keys())],
        ], [
            'preferred_date.required' => 'Elige el día de la clase.',
            'preferred_date.date_format' => 'Elige un día válido.',
            'preferred_slot.required' => 'Elige mañana, tarde o noche.',
            'preferred_slot.in' => 'Elige mañana, tarde o noche.',
            'education_level_id.required' => 'Elige el nivel educativo de la clase.',
            'education_level_id.exists' => 'Elige un nivel educativo válido.',
        ]);

        if ($request->boolean('is_mentorship')) {
            // El acompañamiento continuo no se ata a un día: ni se valida ni se guarda una preferencia que no aplica.
            $data['preferred_date'] = $data['preferred_slot'] = null;
        } else {
            $this->assertPreferredDay($data);
        }

        // Ensure the student belongs to the authenticated parent
        $student = auth()->user()->students()->findOrFail($data['student_id']);

        $status = auth()->user()->parental_control ? 'pending_parent_approval' : 'open';
        $data['is_mentorship'] = (bool) ($data['is_mentorship'] ?? false);

        // Resolución real del código — nunca confía en lo que devolvió
        // lookupTeacherByCode() al frontend, esto es la garantía.
        //
        // Encontrado al preparar el rediseño de Create.vue, verificado en
        // vivo antes de asumir nada: este `abort_unless(..., 422, $msg)`
        // (y los dos de abajo) NUNCA llegaban al frontend como un error de
        // formulario. `abort()` lanza una HttpException genérica — sin
        // `ValidationException`, Inertia no la reconoce como error de
        // formulario y Laravel devuelve su página de error HTML genérica
        // ("Oops! An Error Occurred"), no una respuesta Inertia. Confirmado
        // con una request real: `session('errors')` quedaba `null`, el
        // mensaje en español se perdía por completo — `form.errors.
        // teacher_referral_code` en Create.vue era código muerto. Mismo
        // bug en los tres casos, mismo archivo, mismo formulario que se
        // está rediseñando — se corrige aquí. `ValidationException::
        // withMessages()` es el mecanismo real que Inertia sí traduce a
        // `form.errors` — ya usado correctamente para `start_time` en
        // `LessonController::store()`.
        $teacherProfileId = null;
        $rawCode = trim((string) ($data['teacher_referral_code'] ?? ''));
        if ($rawCode !== '') {
            $code = strtoupper($rawCode);
            $teacherProfile = TeacherProfile::where('referral_code', $code)
                ->where('is_verified', true)->whereHas('user', fn ($q) => $q->whereNull('account_closed_at'))
                ->first();

            if (! $teacherProfile) {
                throw ValidationException::withMessages([
                    'teacher_referral_code' => 'Código de profesor no encontrado.',
                ]);
            }
            $teacherProfileId = $teacherProfile->id;
        }

        // P2 → RESOLVED (docs/MOVA_DESIGN_AUDIT_FINAL.md): antes solo se
        // validaba `is_active`/`is_verified` de la oferta en el camino de
        // mentoría — una solicitud normal podía quedar vinculada a una
        // oferta inactiva o de un profesor no verificado y nacer ya
        // muerta (nadie autorizado podría aceptarla nunca). Se valida
        // temprano para las DOS rutas, no solo mentoría, y se reutiliza
        // el mismo offer/teacherProfile ya cargado para el check de cupos.
        $offerTeacherProfile = null;
        if (! empty($data['class_offer_id'])) {
            $offer = ClassOffer::with('teacherProfile')->findOrFail($data['class_offer_id']);
            $offerTeacherProfile = $offer->teacherProfile;

            if (! ($offer->is_active && $offerTeacherProfile?->is_verified && $offerTeacherProfile->user?->account_closed_at === null)) {
                throw ValidationException::withMessages([
                    'class_offer_id' => 'Esta oferta ya no está disponible.',
                ]);
            }

            if ($data['is_mentorship'] && ! $offerTeacherProfile->hasAvailableMentorshipSlots()) {
                throw ValidationException::withMessages([
                    'is_mentorship' => 'Este profesor tiene la agenda llena para acompañamiento continuo.',
                ]);
            }
        }

        // Nivel educativo: si la solicitud va a un profesor concreto (código u oferta), ese profesor debe tener el nivel
        // VERIFICADO; si no, nadie podría tomarla a esa tarifa. Error de formulario (422), sin crear nada.
        $directedProfile = $offerTeacherProfile ?? ($teacherProfileId ? TeacherProfile::find($teacherProfileId) : null);
        if ($directedProfile && ! $directedProfile->hasVerifiedLevel((int) $data['education_level_id'])) {
            throw ValidationException::withMessages([
                'education_level_id' => 'Este profesor no tiene verificado ese nivel educativo. Elige uno de sus niveles.',
            ]);
        }

        // Oferta + código de referido deben señalar al MISMO profesor: si no,
        // la solicitud del menor iría (por exclusividad del código) a un
        // profesor distinto del que el padre ve en el resumen, y la clase se
        // tarifaría con la oferta de otro.
        if ($teacherProfileId !== null && $offerTeacherProfile !== null && $offerTeacherProfile->id !== $teacherProfileId) {
            throw ValidationException::withMessages([
                'teacher_referral_code' => 'Este código corresponde a otro profesor distinto al de la oferta elegida.',
            ]);
        }

        // P2 → RESOLVED: dedup de intención repetida (reintento de red,
        // no doble-click — Create.vue ya deshabilita el botón mientras
        // `form.processing`, eso no cubre un timeout/reconexión real que
        // reenvía el mismo POST). Se serializa por el Student — es el
        // recurso más específico ya validado como propio del padre, y
        // ninguna solicitud legítima distinta puede compartir exactamente
        // los mismos 6 campos de intención para el mismo alumno en 30s.
        // No se añade columna/idempotency-key nueva: se reutiliza el
        // propio contenido de la solicitud como huella de intención.
        $classRequest = DB::transaction(function () use ($student, $data, $status, $teacherProfileId, $rawCode, $offerTeacherProfile) {
            Student::whereKey($student->id)->lockForUpdate()->first();
            $participantIds = [$student->parent_user_id];
            if ($teacherProfileId) {
                $participantIds[] = TeacherProfile::findOrFail($teacherProfileId)->user_id;
            }
            if ($offerTeacherProfile) {
                $participantIds[] = $offerTeacherProfile->user_id;
            }
            \App\Services\AccountLifecycleService::lockOpenParticipants($participantIds);

            $duplicate = ClassRequest::where('student_id', $data['student_id'])
                ->where('subject_id', $data['subject_id'])
                ->where('education_level_id', $data['education_level_id'])
                ->where('help_needed', $data['help_needed'])
                ->where('is_mentorship', $data['is_mentorship'])
                ->where('class_offer_id', $data['class_offer_id'] ?? null)
                ->where('teacher_profile_id', $teacherProfileId)
                ->where('preferred_date', $data['preferred_date'] ?? null)
                ->where('preferred_slot', $data['preferred_slot'] ?? null)
                ->where('created_at', '>=', now()->subSeconds(self::DUPLICATE_SUBMISSION_WINDOW_SECONDS))
                ->first();

            if ($duplicate) {
                return $duplicate;
            }

            $classRequest = new ClassRequest($data);
            $classRequest->status = $status;
            // teacher_profile_id/teacher_referral_code quedan fuera de
            // $fillable a propósito (ver ClassRequest.php) — asignación
            // directa, solo tras la validación de arriba.
            $classRequest->teacher_profile_id = $teacherProfileId;
            $classRequest->teacher_referral_code = $teacherProfileId ? strtoupper($rawCode) : null;
            $classRequest->save();

            return $classRequest;
        });

        // Encolar el aviso solo DESPUÉS del commit. Si un worker consume el job
        // antes de que el INSERT sea visible, SerializesModels puede fallar al
        // rehidratar la solicitud. Un reintento deduplicado tampoco debe
        // generar otra notificación para el mismo registro.
        if ($classRequest->wasRecentlyCreated) {
            event(new ClassRequestCreated($classRequest));
        }

        $deadline = $classRequest->responseDeadline();
        $until = $deadline ? ' hasta el '.LimaClock::dateTimeLong($deadline) : '';
        $message = match ($classRequest->deliveryState()) {
            'awaiting_parent' => 'Solicitud guardada. Está pendiente de tu aprobación antes de llegar a los profesores.',
            'directed' => 'Solicitud enviada. El profesor que elegiste ya puede verla en su panel.',
            'published' => 'Solicitud publicada. Los profesores verificados de la materia ya pueden verla en su panel.',
            default => "Solicitud guardada, pero hoy no hay profesores verificados de esta materia. Seguirá abierta{$until} por si alguno se incorpora; también puedes probar con otra materia o con el código de un profesor.",
        };

        return redirect()->route('class-requests.index')->with('success', $message);
    }

    public function index()
    {
        $studentIds = auth()->user()->students()->pluck('id');
        return Inertia::render('ClassRequests/Index', [
            'requests' => ClassRequest::whereIn('student_id', $studentIds)
                ->with(['student', 'subject', 'classOffer.teacherProfile.user', 'counterofferTeacherProfile.user'])
                ->latest()->get()
                ->map(fn (ClassRequest $r) => [
                    ...$this->requestSummary($r),
                    // Entrega real a profesores (ver ClassRequest::deliveryState); solo un estado, sin identidades.
                    'delivery' => $r->deliveryState(),
                    'class_offer' => $r->classOffer ? [
                        'id'              => $r->classOffer->id,
                        'teacher_profile' => ['user' => ['name' => $r->classOffer->teacherProfile?->user?->name]],
                    ] : null,
                    // Solo el nombre visible del profesor que propone, y solo
                    // mientras la propuesta está pendiente — nunca teléfono,
                    // email, ids internos ni datos de pago.
                    'counteroffer_teacher' => $r->status === 'counteroffered' && $r->counterofferTeacherProfile
                        ? ['name' => $r->counterofferTeacherProfile->user?->name]
                        : null,
                    // Huella opaca (HMAC) de la propuesta mostrada; el padre la
                    // reenvía al responder — ver CounterofferController.
                    'counteroffer_ref' => $r->status === 'counteroffered' ? $r->counterofferRef() : null,
                ]),
            'mentorshipExpiryDays' => (int) config('class_requests.mentorship_expiry_days', 7),
        ]);
    }

    public function approve(ClassRequest $classRequest, ClassRequestNotifier $notifier)
    {
        $this->authorize('view', $classRequest);

        $approvedRequest = null;

        DB::transaction(function () use ($classRequest, &$approvedRequest) {
            $classRequest = ClassRequest::whereKey($classRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorize('view', $classRequest);
            \App\Services\AccountLifecycleService::lockOpenParticipants([$classRequest->student->parent_user_id]);
            abort_unless(
                $classRequest->status === 'pending_parent_approval',
                422,
                'Solo se pueden aprobar solicitudes pendientes de aprobación.'
            );
            // Publicar una clase puntual cuya franja ya terminó no le sirve a nadie.
            abort_if($classRequest->opportunityHasPassed(), 422, 'El día y la franja de esta solicitud ya pasaron. Crea una nueva solicitud.');

            $classRequest->update(['status' => 'open']);
            $approvedRequest = $classRequest;
        });

        // Fuera de la transacción, solo si de verdad se aprobó (nunca en el
        // camino que aborta por estado): avisar en base a un estado que
        // todavía pudiera revertirse por rollback sería notificar sobre algo
        // que nunca ocurrió.
        if ($approvedRequest) {
            $notifier->notifyEligibleTeachers($approvedRequest);
        }

        return back()->with('success', 'Solicitud aprobada.');
    }

    /**
     * Acompañamiento continuo: el padre puede darle otros N días a una solicitud que venció sin profesor o a la que le
     * queda poco. Las clases puntuales no se renuevan (su día pasó: se pide otro). No toca dinero.
     */
    private function canRenew(ClassRequest $r): bool
    {
        if (! $r->is_mentorship || $r->hasPreferredDay() || ! in_array($r->status, ['open', 'expired'], true)) {
            return false;
        }
        if ($r->status === 'expired') {
            return true;
        }
        $deadline = $r->responseDeadline();

        return $deadline !== null && now()->addDays((int) config('class_requests.mentorship_renew_window_days', 2))->greaterThanOrEqualTo($deadline);
    }

    public function renew(ClassRequest $classRequest, ClassRequestNotifier $notifier)
    {
        $this->authorize('view', $classRequest);

        $renewed = DB::transaction(function () use ($classRequest) {
            $locked = ClassRequest::whereKey($classRequest->id)->lockForUpdate()->firstOrFail();
            $this->authorize('view', $locked);
            \App\Services\AccountLifecycleService::lockOpenParticipants([$locked->student->parent_user_id]);
            abort_unless($locked->student && ! $locked->student->trashed(), 422, 'El alumno de esta solicitud ya no está activo.');
            abort_unless($this->canRenew($locked), 422, 'Esta solicitud no se puede renovar ahora.');

            $wasExpired = $locked->status === 'expired';
            $locked->forceFill([
                'status' => 'open', 'republished_at' => now(), 'request_reminder_sent_at' => null, 'final_reminder_sent_at' => null,
            ])->save();
            ClassEvent::log('request_renewed', auth()->id(), null, $locked->id, 'El padre renovó el acompañamiento continuo.');

            return [$locked, $wasExpired];
        });

        // Una solicitud vencida vuelve a la bandeja: se avisa a los profesores elegibles, como al publicarla.
        if ($renewed[1]) {
            $notifier->notifyEligibleTeachers($renewed[0]);
        }

        $deadline = $renewed[0]->fresh()->responseDeadline();

        return back()->with('success', 'Solicitud renovada: seguirá abierta hasta el '.LimaClock::dateTimeLong($deadline).'.');
    }

    public function reject(ClassRequest $classRequest)
    {
        $this->authorize('view', $classRequest);

        DB::transaction(function () use ($classRequest) {
            $classRequest = ClassRequest::whereKey($classRequest->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorize('view', $classRequest);
            abort_unless(
                $classRequest->status === 'pending_parent_approval',
                422,
                'Solo se pueden rechazar solicitudes pendientes de aprobación.'
            );

            $classRequest->update(['status' => 'rejected']);
        });

        return back()->with('success', 'Solicitud rechazada.');
    }

    public function teacherIndex()
    {
        $profile = auth()->user()->teacherProfile;

        // Privacidad de menores: sin un TeacherProfile VERIFICADO vigente no se
        // consulta ni se serializa ninguna solicitud (abierta, contraofertada ni
        // rechazada). La respuesta es idéntica haya o no solicitudes que
        // coincidan, así no se filtra ni su existencia. Un perfil recién
        // registrado o con la verificación retirada por un admin cae aquí.
        if (! $profile || ! $profile->is_verified) {
            return Inertia::render('ClassRequests/TeacherIndex', [
                'requests'               => [],
                'counterofferedRequests' => [],
                'rejectedRequests'       => [],
                'verificationPending'    => true,
            ]);
        }

        $offerIds   = $profile->classOffers()->pluck('id');
        $subjectIds = $profile->matchableSubjectIds();
        // Solo solicitudes de niveles que el profesor tiene VERIFICADOS (las anteriores, sin nivel, siguen visibles).
        $levelIds   = $profile->verifiedEducationLevels()->pluck('education_levels.id');

        $open = ClassRequest::where('status', 'open')
            ->visibleToTeacher($profile->id, $offerIds, $subjectIds, $levelIds)
            ->notDeclinedBy($profile->id)
            ->with(['student', 'subject', 'educationLevel'])
            ->latest()->get()
            // Sin oportunidad real (franja terminada) ya no se ofrece, aunque el barrido de vencimiento aún no haya pasado.
            ->reject(fn (ClassRequest $r) => $r->opportunityHasPassed())
            ->values();

        // Solicitudes que ESTE profesor ya contraofreció y están esperando
        // respuesta del padre. Solo se muestran las propias del profesor
        // logueado (counteroffer_teacher_profile_id === $profile->id).
        $counteroffered = ClassRequest::where('status', 'counteroffered')->whereHas('student.parent', fn ($q) => $q->whereNull('account_closed_at'))
            ->where('counteroffer_teacher_profile_id', $profile->id)
            ->where(fn ($q) => $q->whereNull('education_level_id')->orWhereIn('education_level_id', $levelIds))
            ->with(['student', 'subject', 'educationLevel'])
            ->latest()
            ->get();

        $rejected = ClassRequest::where('status', 'teacher_rejected')
            ->visibleToTeacher($profile->id, $offerIds, $subjectIds, $levelIds)
            ->with(['student', 'subject', 'educationLevel'])
            ->latest('teacher_rejected_at')
            ->take(10)
            ->get();

        // En solicitudes públicas cada profesor conserva su propio rechazo; los
        // demás docentes siguen viendo la solicitud abierta para aceptarla.
        $publicDeclines = ClassRequest::where('status', 'open')
            ->visibleToTeacher($profile->id, $offerIds, $subjectIds, $levelIds)
            ->whereHas('teacherDeclines', fn ($q) => $q->where('teacher_profile_id', $profile->id))
            ->with(['student', 'subject', 'educationLevel', 'teacherDeclines' => fn ($q) => $q->where('teacher_profile_id', $profile->id)])
            ->latest()
            ->take(10)
            ->get();

        $rejectedSummaries = $rejected->map(fn (ClassRequest $r) => $this->teacherRequestSummary($r));
        $publicDeclineSummaries = $publicDeclines->map(function (ClassRequest $r) {
            $decline = $r->teacherDeclines->first();

            return [
                ...$this->teacherRequestSummary($r),
                'status' => 'teacher_rejected', // Vista individual, no estado persistido de la solicitud.
                'teacher_rejected_at' => $decline?->declined_at,
                'teacher_rejection_reason' => $decline?->reason,
            ];
        });

        // P0-B: el profesor solo ve lo necesario para decidir. Nunca
        // birth_date, school ni parent_user_id del menor — y, antes de que la
        // clase exista, tampoco su apellido (teacherRequestSummary).
        return Inertia::render('ClassRequests/TeacherIndex', [
            'requests'               => $open->map(fn (ClassRequest $r) => $this->teacherRequestSummary($r)),
            'counterofferedRequests' => $counteroffered->map(fn (ClassRequest $r) => $this->teacherRequestSummary($r)),
            'rejectedRequests'       => $publicDeclineSummaries->concat($rejectedSummaries)->take(10)->values(),
            'verificationPending'    => false,
            'slots'                  => collect(RequestSlots::all())->map(fn ($s, $key) => ['value' => $key, ...$s])->values(),
        ]);
    }

    /** Allowlist compartida por Index/TeacherIndex (contrato en ClassRequestIndexExposureTest). */
    private function requestSummary(ClassRequest $r): array
    {
        return [
            'id'                       => $r->id,
            'status'                   => $r->status,
            'is_mentorship'            => $r->is_mentorship,
            'help_needed'              => $r->help_needed,
            'preferred_times'          => $r->preferred_times,
            // Día + franja (Lima). null en solicitudes anteriores. `preference_label` ya viene redactado para mostrarse.
            'preferred_date'           => $r->preferred_date,
            'preferred_slot'           => $r->preferred_slot,
            'preference_label'         => RequestSlots::describe($r->preferred_date, $r->preferred_slot),
            // ¿La hora propuesta cae fuera de lo que pidió la familia? (solo con propuesta vigente)
            'counteroffer_outside_preference' => $r->counteroffer_time !== null && ! $r->proposalFitsPreference($r->counteroffer_time),
            // Fecha límite visible (instante UTC; la UI lo muestra en hora de Perú). Una propuesta pendiente vence en su
            // propia hora. null cuando ya no espera a nadie (aceptada, rechazada, vencida).
            'deadline_policy'          => $r->deadlinePolicy(),
            'respond_by'               => in_array($r->status, ['open', 'pending_parent_approval'], true) ? $r->responseDeadline()?->toIso8601String() : null,
            'counteroffer_respond_by'  => $r->status === 'counteroffered' ? $r->counteroffer_time?->toIso8601String() : null,
            'can_renew'                => $this->canRenew($r),
            'teacher_rejected_at'      => $r->teacher_rejected_at,
            'teacher_rejection_reason' => $r->teacher_rejection_reason,
            'counteroffer_time'             => $r->counteroffer_time,
            'counteroffer_duration_minutes' => $r->counteroffer_duration_minutes,
            'created_at'               => $r->created_at,
            'student'                  => $r->student ? [
                'first_name'  => $r->student->first_name,
                'last_name'   => $r->student->last_name,
                'grade_level' => $r->student->grade_level,
            ] : null,
            'subject'                  => $r->subject ? ['id' => $r->subject->id, 'name' => $r->subject->name] : null,
            'education_level'          => $r->educationLevel ? ['id' => $r->educationLevel->id, 'name' => $r->educationLevel->name] : null,
        ];
    }

    /**
     * Minimización previa a la aceptación (C-P0-LEGAL-TRUTH / Privacidad §4):
     * mientras no hay clase agendada, el profesor decide con la necesidad
     * académica, la materia, el grado y un nombre de pila para dirigirse al
     * alumno. El apellido solo llega con la clase ya creada (Lesson).
     */
    private function teacherRequestSummary(ClassRequest $r): array
    {
        $profile = auth()->user()?->teacherProfile;
        $rate = $profile && $r->educationLevel ? app(PricingService::class)->resolveHourlyRate($profile, $r->educationLevel) : null;

        return [
            ...$this->requestSummary($r),
            // Tarifa por hora que ESTE profesor cobraría por el nivel reservado (null en solicitudes anteriores sin nivel).
            'hourly_rate' => $rate['hourly_rate'] ?? null,
            'student' => $r->student ? [
                'first_name'  => $r->student->first_name,
                'grade_level' => $r->student->grade_level,
            ] : null,
        ];
    }

    public function teacherReject(ClassRequest $classRequest)
    {
        $this->authorize('reject', $classRequest);
        abort_unless($classRequest->status === 'open', 422, 'Solo se pueden rechazar solicitudes abiertas.');

        $data = request()->validate([
            'reason' => 'required|string|min:10|max:500',
        ]);

        // Bajo lock: una aceptación o contraoferta concurrente que ya sacó la
        // solicitud de 'open' no puede ser sobrescrita por este rechazo.
        $isPublicRequest = false;
        DB::transaction(function () use ($classRequest, $data, &$isPublicRequest) {
            $locked = ClassRequest::whereKey($classRequest->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'open', 422, 'Solo se pueden rechazar solicitudes abiertas.');

            $isPublicRequest = $locked->teacher_profile_id === null && $locked->class_offer_id === null;
            if ($isPublicRequest) {
                $decline = ClassRequestTeacherDecline::firstOrCreate(
                    ['class_request_id' => $locked->id, 'teacher_profile_id' => auth()->user()->teacherProfile->id],
                    ['reason' => $data['reason'], 'declined_at' => now()]
                );

                if ($decline->wasRecentlyCreated) {
                    ClassEvent::log('request_declined_by_teacher', auth()->id(), null, $locked->id, $data['reason']);
                }

                return;
            }

            $locked->update([
                'status'                     => 'teacher_rejected',
                'teacher_rejected_at'        => now(),
                'teacher_rejection_reason'   => $data['reason'],
            ]);
            ClassEvent::log('request_rejected', auth()->id(), null, $locked->id, $data['reason']);
        });

        $classRequest->refresh()->load(['student.parent', 'subject']);

        if (! $isPublicRequest && $classRequest->student?->parent) {
            $classRequest->student->parent->notify(new ClassRequestRejectedNotification($classRequest));
        }

        return back()->with('success', $isPublicRequest
            ? 'Has descartado esta solicitud. Sigue disponible para otros profesores.'
            : 'Solicitud rechazada. El padre ha sido notificado.');
    }

    public function accept(ClassRequest $classRequest)
    {
        $this->authorize('accept', $classRequest);

        // Hallazgo de revisión, distinto del anterior (proyección de
        // columnas): `ClassRequestPolicy::accept()` solo comprueba
        // ELEGIBILIDAD (verificado, materia/oferta, código de referido) —
        // nunca el `status` de la solicitud. Antes de este chequeo, un
        // profesor podía cargar este GET para una solicitud YA aceptada
        // (por él mismo o por otro) y recibir el payload completo del
        // alumno igual que si siguiera abierta; el POST ya bloqueaba
        // aceptar de nuevo, pero el ciclo de vida del recurso importa tanto
        // como la autorización de la acción — un profesor que ya no puede
        // (ni debe poder) actuar sobre esta solicitud tampoco necesita
        // seguir viendo los datos del alumno. Confirmado en vivo antes de
        // este fix: GET sobre una solicitud ya `accepted` devolvía 200 con
        // el nombre/apellido/grado del alumno intactos.
        if ($classRequest->status !== 'open') {
            return redirect()->route('teacher.requests')
                ->with('error', 'Esta solicitud ya no está disponible — probablemente otro profesor la aceptó primero.');
        }

        // Con día + franja pedidos la clase NO se crea al instante: el profesor propone la hora exacta y la familia la
        // confirma (CounterofferController). Aceptar directo se reserva para solicitudes anteriores sin esa preferencia.
        if ($classRequest->hasPreferredDay()) {
            return redirect()->route('teacher.requests')
                ->with('error', 'Esta solicitud pide un día y una franja concretos: propón la hora exacta y la familia la confirmará.');
        }

        $profile = auth()->user()->teacherProfile;

        // Proyección explícita: `Accept.vue` solo lee subject.name y
        // student.first_name (verificado leyendo el archivo, no
        // supuesto). `Student` tiene `birth_date` y `school` — datos reales
        // de un menor que este profesor todavía ni siquiera aceptó — sin
        // ninguna columna elegida aquí, `->load(['student','subject'])`
        // serializaba la fila completa al cliente igual que el hallazgo ya
        // corregido en ClassRequestController::create() (?offer_id=), mismo
        // patrón de proyección implícita, encontrado ahora en un endpoint
        // distinto. `parent_user_id` tampoco se envía (auditoría Codex P0-02):
        // el profesor no necesita ningún identificador del padre.
        // Tampoco el apellido: la solicitud sigue abierta (ver
        // teacherRequestSummary).
        $classRequest->load([
            'student:id,first_name,grade_level',
            'subject:id,name',
            'educationLevel:id,name,base_price,pro_price,credits_cost',
        ]);

        // Tarifa del nivel reservado para este profesor (PricingService); solicitudes anteriores sin nivel: la de su perfil.
        $hourlyRate = $classRequest->educationLevel
            ? (float) app(PricingService::class)->lessonPrice($profile, $classRequest->educationLevel, 1, $classRequest->classOffer?->specific_rate)['hourly_rate']
            : (float) ($profile->hourly_rate ?? 0);

        return Inertia::render('ClassRequests/Accept', [
            'classRequest' => $classRequest,
            'creditsAvailable' => $profile->credits_available ?? 0,
            'hourlyRate' => $hourlyRate,
        ]);
    }
}
