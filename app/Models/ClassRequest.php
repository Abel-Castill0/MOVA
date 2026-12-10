<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class ClassRequest extends Model
{
    use HasFactory;

    // teacher_profile_id y teacher_referral_code NO están aquí a propósito:
    // solo ClassRequestController::store() debe fijarlos, tras validar el
    // código contra la BD — dejarlos mass-assignable permitiría que un
    // request manipulado se autoasignara a cualquier profesor sin pasar por
    // esa validación (ver ClassRequestPolicy::accept(), que confía en este
    // campo para dar acceso exclusivo).
    protected $fillable = [
        'student_id', 'subject_id', 'education_level_id', 'class_offer_id',
        'is_mentorship', 'help_needed', 'preferred_times', 'preferred_date', 'preferred_slot', 'status',
        'request_reminder_sent_at', 'student_diagnostic_id',
        'teacher_rejected_at', 'teacher_rejection_reason',
        // Campos de contraoferta — asignados solo desde CounterofferController
        // (propuesta/rechazo) y LessonSchedulingService (aceptación), siempre
        // con valores ya validados server-side, nunca desde un request body
        // genérico.
        'counteroffer_time', 'counteroffer_duration_minutes', 'counteroffer_teacher_profile_id',
    ];

    protected $casts = [
        'preferred_times'            => 'array',
        'is_mentorship'              => 'boolean',
        'request_reminder_sent_at'   => 'datetime',
        'final_reminder_sent_at'     => 'datetime',
        'republished_at'             => 'datetime',
        'teacher_rejected_at'        => 'datetime',
        'counteroffer_time'          => 'datetime',
        'counteroffer_duration_minutes' => 'integer',
    ];

    /**
     * `preferred_date` se queda como cadena «Y-m-d» (día calendario de Lima), sin cast a fecha: un Carbon en UTC
     * podría desplazarlo un día al serializarse. Las solicitudes históricas tienen ambos campos en NULL.
     */
    public function getPreferredDateAttribute($value): ?string
    {
        return $value === null ? null : substr((string) $value, 0, 10);
    }

    /** ¿Trae el nuevo día + franja? (solicitudes anteriores: no.) */
    public function hasPreferredDay(): bool
    {
        return $this->preferred_date !== null && $this->preferred_slot !== null;
    }

    /** ¿Esta hora propuesta cae dentro del día + franja pedidos? Sin preferencia de día, siempre sí. */
    public function proposalFitsPreference(\Carbon\CarbonInterface $instant): bool
    {
        return ! $this->hasPreferredDay() || \App\Support\RequestSlots::fits($this->preferred_date, $this->preferred_slot, $instant);
    }

    /** Estados que todavía esperan a alguien y, por tanto, tienen una fecha límite. */
    public const LIVE_STATUSES = ['open', 'counteroffered', 'pending_parent_approval'];

    /** 'slot' (día + franja), 'mentorship' (acompañamiento) o 'legacy' (solicitudes antiguas sin día). */
    public function deadlinePolicy(): string
    {
        if ($this->hasPreferredDay()) {
            return 'slot';
        }

        return $this->is_mentorship ? 'mentorship' : 'legacy';
    }

    /** Desde cuándo cuenta el plazo: la publicación o la última renovación / republicación. */
    public function deadlineBasis(): \Illuminate\Support\Carbon
    {
        $created = $this->created_at ?? now();

        return $this->republished_at && $this->republished_at->greaterThan($created) ? $this->republished_at->copy() : $created->copy();
    }

    /**
     * Hasta cuándo puede recibir (o confirmar) una propuesta: su oportunidad real.
     *   slot        fin de la franja pedida (hora de Lima → UTC, RequestSlots)
     *   mentorship  publicación/renovación + mentorship_expiry_days
     *   legacy      publicación + expiry_hours (la regla con la que se crearon)
     */
    public function responseDeadline(): ?\Illuminate\Support\Carbon
    {
        return match ($this->deadlinePolicy()) {
            'slot' => \App\Support\RequestSlots::window($this->preferred_date, $this->preferred_slot)[1] ?? null,
            'mentorship' => $this->deadlineBasis()->addDays((int) config('class_requests.mentorship_expiry_days', 7)),
            default => $this->deadlineBasis()->addHours((int) config('class_requests.expiry_hours', 24)),
        };
    }

    /** Inicio de la franja pedida (solo clases con día + franja). */
    public function slotStart(): ?\Illuminate\Support\Carbon
    {
        return $this->hasPreferredDay() ? (\App\Support\RequestSlots::window($this->preferred_date, $this->preferred_slot)[0] ?? null) : null;
    }

    /** ¿Ya no queda oportunidad real de atenderla? */
    public function opportunityHasPassed(?\Carbon\CarbonInterface $now = null): bool
    {
        $deadline = $this->responseDeadline();

        return $deadline !== null && ($now ?? now())->greaterThanOrEqualTo($deadline);
    }

    public function isTeacherRejected(): bool
    {
        return $this->status === 'teacher_rejected';
    }

    /**
     * F-18 (regresión corregida en Fase 4) — `withTrashed()` es OBLIGATORIO.
     *
     * Al añadir SoftDeletes a Student, esta relación empezó a devolver NULL en
     * cuanto el padre daba de baja al alumno. Verificado empíricamente: las
     * clases históricas perdían su alumno, y —más grave— `?->parent?->notify()`
     * dejaba de encontrar destinatario, así que el padre dejaba de recibir
     * avisos de cancelación y devolución SIN ningún error visible.
     *
     * Un registro histórico debe seguir resolviendo su alumno aunque este ya
     * no aparezca en la lista activa del padre. Los datos personales del menor
     * ya se sustituyen al darlo de baja (Student::anonymize()), así que esto no
     * reexpone información.
     */
    public function student()
    {
        return $this->belongsTo(Student::class)->withTrashed();
    }

    /** Nivel educativo elegido por la familia (null en solicitudes anteriores a las tarifas por nivel). */
    public function educationLevel()
    {
        return $this->belongsTo(EducationLevel::class);
    }

    /**
     * ¿Puede este profesor tomar la solicitud por su nivel? Solo con el nivel VERIFICADO; una solicitud anterior sin
     * nivel la sigue pudiendo tomar cualquier profesor elegible (compatibilidad).
     */
    public function levelAllowsTeacher(TeacherProfile $profile): bool
    {
        return $this->education_level_id === null || $profile->hasVerifiedLevel($this->education_level_id);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function classOffer()
    {
        return $this->belongsTo(ClassOffer::class);
    }

    // Vínculo directo por código de referido (Opción A) — NULL si la
    // solicitud está abierta a quien matchee por oferta/materia.
    public function teacherProfile()
    {
        return $this->belongsTo(TeacherProfile::class);
    }

    /** Rechazos individuales de una solicitud pública (sin cerrar la solicitud global). */
    public function teacherDeclines()
    {
        return $this->hasMany(ClassRequestTeacherDecline::class);
    }

    public function scopeNotDeclinedBy(Builder $query, int $teacherProfileId): Builder
    {
        return $query->whereDoesntHave('teacherDeclines', fn ($q) => $q->where('teacher_profile_id', $teacherProfileId));
    }

    /**
     * Solicitudes que un profesor puede ver/gestionar: vinculadas
     * directamente a él por código de referido, O sin vínculo directo y que
     * matcheen por oferta/materia (el comportamiento de siempre). Antes esta
     * condición estaba duplicada palabra por palabra entre 'open' y
     * 'teacher_rejected' en ClassRequestController::teacherIndex() — la
     * misma deuda que hasScheduleOverlap() dejó duplicado en C-2.
     */
    public function scopeVisibleToTeacher(Builder $query, int $teacherProfileId, $offerIds, $subjectIds, $verifiedLevelIds = null): Builder
    {
        // Nivel educativo: solo solicitudes de un nivel que el profesor tiene VERIFICADO (las anteriores, sin nivel,
        // siguen visibles). null = sin filtro, para llamadores que no conocen los niveles.
        if ($verifiedLevelIds !== null) {
            $query->where(fn ($q) => $q->whereNull('education_level_id')->orWhereIn('education_level_id', $verifiedLevelIds));
        }

        return $query->whereHas('student.parent', fn ($q) => $q->whereNull('account_closed_at'))->where(function ($q) use ($teacherProfileId, $offerIds, $subjectIds) {
            $q->where('teacher_profile_id', $teacherProfileId)
                ->orWhere(function ($inner) use ($offerIds, $subjectIds) {
                    $inner->whereNull('teacher_profile_id')
                        ->where(function ($q2) use ($offerIds, $subjectIds) {
                            $q2->whereIn('class_offer_id', $offerIds)
                                ->orWhere(function ($q3) use ($subjectIds) {
                                    $q3->whereNull('class_offer_id')->whereIn('subject_id', $subjectIds);
                                });
                        });
                });
        });
    }

    /**
     * Usuarios-profesor que deben enterarse de esta solicitud. Tres caminos
     * excluyentes, en orden de especificidad:
     *
     *   1. teacher_profile_id  -> código de referido (Opción A): EXCLUSIVA de
     *      ese profesor, nunca se difunde por materia.
     *   2. class_offer_id      -> el profesor dueño de la oferta.
     *   3. ninguno (abierta)   -> todos los profesores VERIFICADOS de la materia.
     *
     * F-10: esta resolución vivía solo dentro de SendClassRequestNotifications.
     * SendClassReminders reimplementaba únicamente el caso 2, así que las
     * solicitudes de los casos 1 y 3 —el flujo mayoritario— se marcaban como
     * avisadas sin avisar a nadie, y quedaban excluidas para siempre del
     * barrido. Ahora ambos caminos comparten este método y no pueden divergir.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    public function eligibleTeacherUsers(): \Illuminate\Support\Collection
    {
        if ($this->student?->parent?->account_closed_at !== null) return collect();
        // Los tres caminos exigen un perfil VERIFICADO vigente: una
        // notificación lleva el nombre del menor, y la verificación pudo
        // retirarse después de crear la solicitud (p. ej. antes de que el
        // padre la aprobara).
        // Además, si la solicitud tiene nivel educativo, solo cuenta un profesor con ese nivel VERIFICADO.
        if ($this->teacher_profile_id) {
            $profile = $this->teacherProfile;
            $user = $profile?->is_verified && $this->levelAllowsTeacher($profile) ? $profile->user : null;

            return $user && ! $user->account_closed_at ? collect([$user]) : collect();
        }

        if ($this->class_offer_id) {
            $profile = $this->classOffer?->teacherProfile;
            $user = $profile?->is_verified && $this->levelAllowsTeacher($profile) ? $profile->user : null;

            return $user && ! $user->account_closed_at ? collect([$user]) : collect();
        }

        $subjectIds = Subject::equivalentIds([$this->subject_id]);

        return TeacherProfile::whereHas('subjects', fn ($q) => $q->whereIn('subjects.id', $subjectIds))
            ->whereNotIn('id', $this->teacherDeclines()->select('teacher_profile_id'))
            ->where('is_verified', true)->whereHas('user', fn ($q) => $q->whereNull('account_closed_at'))
            ->when($this->education_level_id, fn ($q) => $q->whereHas('verifiedEducationLevels', fn ($l) => $l->where('education_levels.id', $this->education_level_id)))
            ->with('user')
            ->get()
            ->map(fn (TeacherProfile $profile) => $profile->user)
            ->filter()
            ->values();
    }

    /**
     * ¿Este usuario está entre eligibleTeacherUsers()? Misma regla, acotada a
     * un solo destinatario (una consulta), para re-evaluar en la entrega de
     * cada notificación sin reconstruir la lista completa de profesores.
     */
    public function isEligibleTeacherUser(User $user): bool
    {
        if ($user->fresh()?->account_closed_at !== null || $this->student?->parent?->fresh()?->account_closed_at !== null) return false;
        if ($this->teacher_profile_id) {
            $profile = $this->teacherProfile;

            return (bool) ($profile?->is_verified && $profile->user_id === $user->id && $this->levelAllowsTeacher($profile));
        }

        if ($this->class_offer_id) {
            $profile = $this->classOffer?->teacherProfile;

            return (bool) ($profile?->is_verified && $profile->user_id === $user->id && $this->levelAllowsTeacher($profile));
        }

        $profileId = $user->teacherProfile?->id;
        if ($profileId && $this->teacherDeclines()->where('teacher_profile_id', $profileId)->exists()) {
            return false;
        }

        return TeacherProfile::where('user_id', $user->id)
            ->where('is_verified', true)->whereHas('user', fn ($q) => $q->whereNull('account_closed_at'))
            ->whereHas('subjects', fn ($q) => $q->whereIn('subjects.id', Subject::equivalentIds([$this->subject_id])))
            ->when($this->education_level_id, fn ($q) => $q->whereHas('verifiedEducationLevels', fn ($l) => $l->where('education_levels.id', $this->education_level_id)))
            ->exists();
    }

    /**
     * Qué puede decírsele con verdad al padre sobre la entrega de su solicitud:
     *   awaiting_parent  falta su propia aprobación (control parental); ningún profesor la ve.
     *   directed         va a un profesor concreto (código u oferta) que hoy puede verla.
     *   published        solicitud general con al menos un profesor verificado compatible.
     *   no_teachers      hoy ningún profesor verificado puede verla (seguirá abierta hasta vencer).
     * null para estados que ya no están esperando a un profesor.
     */
    public function deliveryState(): ?string
    {
        if ($this->status === 'pending_parent_approval') {
            return 'awaiting_parent';
        }
        if ($this->status !== 'open') {
            return null;
        }
        if ($this->eligibleTeacherUsers()->isEmpty()) {
            return 'no_teachers';
        }

        return $this->teacher_profile_id || $this->class_offer_id ? 'directed' : 'published';
    }

    public function lesson()
    {
        return $this->hasOne(Lesson::class);
    }

    /**
     * El profesor que hizo la contraoferta de horario. Distinto de
     * teacherProfile() (el profesor al que va dirigida la solicitud por
     * código de referido) — un profesor sin código de referido también
     * puede hacer una contraoferta sobre una solicitud abierta.
     */
    public function counterofferTeacherProfile()
    {
        return $this->belongsTo(TeacherProfile::class, 'counteroffer_teacher_profile_id');
    }

    /**
     * Huella opaca de la propuesta vigente. El padre la reenvía al
     * aceptar/rechazar y el servidor la compara bajo lock: una pestaña vieja
     * nunca responde a una propuesta distinta de la que vio — ni siquiera a
     * una re-propuesta con los MISMOS términos tras un rechazo, porque cada
     * propuesta queda versionada por su evento 'counteroffer_proposed'
     * (id autoincremental, escrito en la misma transacción que la propuesta).
     * HMAC con la APP_KEY para no exponer ids internos del profesor.
     */
    public function counterofferRef(): ?string
    {
        if ($this->counteroffer_teacher_profile_id === null
            || $this->counteroffer_time === null
            || $this->counteroffer_duration_minutes === null) {
            return null;
        }

        $proposalVersion = ClassEvent::where('class_request_id', $this->id)
            ->where('event_type', 'counteroffer_proposed')
            ->max('id');

        return hash_hmac('sha256', implode('|', [
            $this->id,
            (int) $proposalVersion,
            $this->counteroffer_teacher_profile_id,
            $this->counteroffer_time->getTimestamp(),
            (int) $this->counteroffer_duration_minutes,
        ]), (string) config('app.key'));
    }
}
