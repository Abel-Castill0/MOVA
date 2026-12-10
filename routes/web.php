<?php

use App\Http\Controllers\AboutController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\NotificationPreferencesController;
use App\Http\Controllers\DiagnosticsController;
use App\Http\Controllers\ClassOfferController;
use App\Http\Controllers\ClassRequestController;
use App\Http\Controllers\ComplaintController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\LessonController;
use App\Http\Controllers\MarketplaceController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ParentSettingsController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\StudentInvitationController;
use App\Http\Controllers\TeacherInvitationController;
use App\Http\Controllers\TeacherProfileController;
use App\Http\Controllers\LessonReportController;
use App\Http\Controllers\AiUsageController;
use App\Http\Controllers\Admin\MfaController as AdminMfaController;
use App\Http\Controllers\Admin\OperationsController;
use App\Http\Controllers\Admin\RechargeController;
use App\Http\Controllers\Admin\WhatsAppController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\TeacherPublicController;
use App\Http\Controllers\TeacherReviewController;
use App\Http\Controllers\CounterofferController;
use App\Http\Controllers\WelcomeController;
use App\Http\Controllers\LegalAcceptanceController;
use App\Http\Controllers\Teacher\CreditController;
use App\Http\Controllers\Teacher\CreditCheckoutController;
use App\Http\Controllers\Teacher\CulqiCheckoutController;
use App\Http\Controllers\Teacher\AvailabilityController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\ChatbotController;
use Illuminate\Support\Facades\Route;

// ── Health checks (sin sesión, sin auth, sin cookies) ───────────────────────
// P0-J: /healthz liveness, /readyz readiness. Fuera de sesión para que cada
// sonda no cree una fila en `sessions` (SESSION_DRIVER=database en Azure).
Route::withoutMiddleware([
    \App\Http\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\Session\Middleware\AuthenticateSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \App\Http\Middleware\VerifyCsrfToken::class,
    \App\Http\Middleware\HandleInertiaRequests::class,
])->group(function () {
    Route::get('/healthz', [HealthController::class, 'live'])->name('healthz');
    Route::get('/readyz', [HealthController::class, 'ready'])->name('readyz');
});

// ── SEO: sitemap + robots dinámicos ──────────────────────────────────────────
// robots.txt vivía como archivo estático en public/ sin referenciar ningún
// sitemap (que tampoco existía). Ambos ahora se generan a partir de APP_URL
// en runtime — si el dominio cambia (dominio propio en vez del subdominio de
// Railway), ninguno de los dos queda desactualizado.
//
// AZ-3F: con seo.indexing_enabled=false (default fuera del cutover a dominio
// final) robots.txt bloquea todo el sitio y no anuncia el sitemap del
// hostname temporal — sea cual sea ese hostname, sin hardcodearlo aquí.
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap');
Route::get('/robots.txt', function () {
    if (! config('seo.indexing_enabled')) {
        return response("User-agent: *\nDisallow: /\n")
            ->header('Content-Type', 'text/plain');
    }

    return response("User-agent: *\nDisallow:\n\nSitemap: ".route('sitemap')."\n")
        ->header('Content-Type', 'text/plain');
})->name('robots');

// ── Legal pages (public, no auth required) ───────────────────────────────────
Route::get('/terminos', [LegalController::class, 'terms'])->name('legal.terms');
Route::get('/privacidad', [LegalController::class, 'privacy'])->name('legal.privacy');
Route::get('/politica-de-devoluciones', [LegalController::class, 'refunds'])->name('legal.refunds');
// P0-K — Libro de Reclamaciones virtual (público; con o sin sesión).
Route::get('/libro-de-reclamaciones', [ComplaintController::class, 'create'])->name('complaints.create');
Route::post('/libro-de-reclamaciones', [ComplaintController::class, 'store'])->middleware('throttle:5,1')->name('complaints.store');

// ── Public pages ────────────────────────────────────────────────────────────
Route::get('/', [WelcomeController::class, 'index'])->name('welcome');
Route::get('/quienes-somos', [AboutController::class, 'index'])->name('about');
// Campaña física con QR (tarjetas para profesores y volantes para padres): rutas cortas para un QR con pocos módulos.
Route::get('/{campaign}', [\App\Http\Controllers\CampaignLandingController::class, 'show'])->where('campaign', 'profe|familias')->name('campaign.show');
Route::get('/{campaign}/empezar', [\App\Http\Controllers\CampaignLandingController::class, 'start'])->where('campaign', 'profe|familias')->name('campaign.start');
Route::post('/{campaign}/evento', [\App\Http\Controllers\CampaignLandingController::class, 'event'])->where('campaign', 'profe|familias')->middleware('throttle:30,1')->name('campaign.event');

// Catálogo y compra PÚBLICOS (sin sesión): lo que MOVA vende, con precio visible y un botón de compra funcional. No cobra ni
// crea recargas por sí mismo; el cobro es teacher.credits.checkout.store (profesor autenticado).
Route::get('/servicios', [CatalogController::class, 'index'])->name('catalog.index');
Route::get('/comprar-creditos/{package}', [CatalogController::class, 'package'])->where('package', '[a-z0-9_-]+')->name('catalog.package');
Route::get('/invitacion/profesor', [TeacherInvitationController::class, 'index'])->name('landing.teacher');
Route::get('/invitacion/alumno', [StudentInvitationController::class, 'index'])->name('landing.student');
Route::get('/marketplace', [MarketplaceController::class, 'index'])->name('marketplace');
Route::get('/teachers/{teacherProfile}', [TeacherPublicController::class, 'show'])->name('teachers.show');

// ── Chatbot Movi (Asistente IA con Gemini) ───────────────────────────────────
// POST web normal: pasa por VerifyCsrfToken (no está en $except) — Axios ya
// envía X-XSRF-TOKEN. Limitador dedicado 'chatbot' (RouteServiceProvider):
// por usuario/IP por minuto + techo global diario para no quemar la cuota
// del proveedor desde un endpoint público anónimo.
Route::post('/chatbot/message', [ChatbotController::class, 'message'])
    ->middleware(['throttle:chatbot'])
    ->name('chatbot.message');

// ── Suspended account page (auth only, no suspension check) ──────────────────
Route::middleware('auth')->get('/suspended', fn () => \Inertia\Inertia::render('Suspended'))->name('suspended');

Route::get('/cuenta/solicitud', [\App\Http\Controllers\AccountLifecycleController::class, 'status'])->name('account.closure.status');
// Privacy rights remain accessible without accepting new legal versions or
// completing verification; sending a proof still requires a verified email.
Route::middleware(['auth', 'admin.mfa'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::get('/account/settings', [ProfileController::class, 'edit'])->name('account.settings');
    Route::post('/profile/closure-code', [\App\Http\Controllers\AccountLifecycleController::class, 'sendCode'])
        ->middleware('throttle:3,10,account-closure-code')->name('account.closure.code');
    Route::delete('/profile', [\App\Http\Controllers\AccountLifecycleController::class, 'store'])
        ->middleware('throttle:5,1,account-closure-submit')->name('profile.destroy');
});

Route::middleware(['auth', 'role:admin', 'admin.mfa', 'not.suspended'])->group(function () {
    Route::get('/admin/account-deletions', [\App\Http\Controllers\Admin\AccountDeletionController::class, 'index'])->name('admin.account-deletions.index');
    Route::patch('/admin/account-deletions/{deletion}', [\App\Http\Controllers\Admin\AccountDeletionController::class, 'update'])
        ->middleware('throttle:20,1')->name('admin.account-deletions.update');
});

// ── Authenticated routes ─────────────────────────────────────────────────────
// P0-C — MFA admin: enrolamiento y challenge quedan FUERA de admin.mfa
// (son el camino para satisfacerlo); todo lo demás autenticado pasa por él.
Route::middleware(['auth', 'role:admin'])->prefix('admin/mfa')->name('admin.mfa.')->group(function () {
    Route::get('/setup', [AdminMfaController::class, 'setup'])->name('setup');
    Route::post('/setup', [AdminMfaController::class, 'confirm'])->middleware('throttle:10,1')->name('confirm');
    Route::get('/challenge', [AdminMfaController::class, 'challenge'])->name('challenge');
    Route::post('/challenge', [AdminMfaController::class, 'verify'])->middleware('throttle:10,1')->name('verify');
    Route::get('/recovery-codes', [AdminMfaController::class, 'recoveryCodes'])->middleware('admin.mfa')->name('recovery-codes');
    Route::post('/recovery-codes', [AdminMfaController::class, 'regenerateRecoveryCodes'])->middleware(['admin.mfa:sensitive', 'throttle:5,1'])->name('recovery-codes.regenerate');
});

// C-P1-LEGAL-REACCEPTANCE: fuera del grupo con 'legal.current' (sin bucle).
Route::middleware(['auth'])->group(function () {
    Route::get('/legal/aceptar', [LegalAcceptanceController::class, 'show'])->name('legal.accept');
    Route::post('/legal/aceptar', [LegalAcceptanceController::class, 'store'])->middleware('throttle:10,1')->name('legal.accept.store');
});

Route::middleware(['auth', 'admin.mfa', 'legal.current'])->group(function () {

    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    Route::patch('/profile', [ProfileController::class, 'update'])->middleware('throttle:20,1')->name('profile.update');

    // Consentimiento de notificaciones por WhatsApp. Fuera del grupo por rol:
    // padres, profesores y admins reciben avisos y todos deben poder darse de
    // baja. No afecta al OTP de verificación.
    Route::patch('/profile/notifications', [NotificationPreferencesController::class, 'update'])
        ->middleware('throttle:20,1')->name('profile.notifications.update');
    Route::post('/profile/avatar', [ProfileController::class, 'updateAvatar'])->middleware('throttle:10,1')->name('profile.avatar');
    Route::delete('/profile/avatar', [ProfileController::class, 'removeAvatar'])->middleware('throttle:10,1')->name('profile.avatar.remove');

    // Límite PROPIO (tercer parámetro): sin él, Laravel comparte un solo contador por usuario con todas las rutas `throttle:N,M`
    // y cada negociación (una por carga de página) gastaría los intentos de crear solicitudes, alumnos, etc.
    Route::post('/realtime/negotiate', [\App\Http\Controllers\RealtimeController::class, 'negotiate'])
        ->middleware(['throttle:30,1,realtime-negotiate', 'not.suspended'])->name('realtime.negotiate');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->middleware('throttle:60,1')->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->middleware('throttle:20,1')->name('notifications.readAll');

    // ── Parent ──────────────────────────────────────────────────────────────
    Route::middleware(['role:parent', 'not.suspended'])->group(function () {
        Route::get('/diagnostics/create', [DiagnosticsController::class, 'create'])->name('diagnostics.create');
        Route::post('/diagnostics', [DiagnosticsController::class, 'store'])->middleware('throttle:5,1')->name('diagnostics.store');
        Route::get('/diagnostics/{diagnostic}/results', [DiagnosticsController::class, 'results'])->name('diagnostics.results');
        Route::post('/diagnostics/{diagnostic}/request/{classOffer}', [DiagnosticsController::class, 'requestClass'])->middleware('throttle:20,1')->name('diagnostics.request');

        Route::resource('students', StudentController::class)->except(['show'])->middleware('throttle:20,1');
        Route::get('/class-requests', [ClassRequestController::class, 'index'])->name('class-requests.index');
        Route::get('/class-requests/create', [ClassRequestController::class, 'create'])->name('class-requests.create');
        Route::get('/class-requests/lookup-code', [ClassRequestController::class, 'lookupTeacherByCode'])->middleware('throttle:30,1')->name('class-requests.lookup-code');
        Route::post('/class-requests', [ClassRequestController::class, 'store'])->middleware('throttle:10,1')->name('class-requests.store');
        Route::post('/class-requests/{classRequest}/approve', [ClassRequestController::class, 'approve'])->middleware('throttle:20,1')->name('class-requests.approve');
        Route::post('/class-requests/{classRequest}/reject', [ClassRequestController::class, 'reject'])->middleware('throttle:20,1')->name('class-requests.reject');
        Route::post('/class-requests/{classRequest}/renew', [ClassRequestController::class, 'renew'])->middleware('throttle:20,1')->name('class-requests.renew');
        // Respuesta del padre dueño a una contraoferta (CSRF de la sesión web,
        // ownership en ClassRequestPolicy::respondToCounteroffer). Aceptar
        // agenda la clase con LessonSchedulingService, la misma primitiva
        // que la aceptación normal del profesor.
        Route::post('/class-requests/{classRequest}/counteroffer/accept', [CounterofferController::class, 'accept'])->middleware('throttle:10,1')->name('class-requests.counteroffer.accept');
        Route::post('/class-requests/{classRequest}/counteroffer/reject', [CounterofferController::class, 'reject'])->middleware('throttle:10,1')->name('class-requests.counteroffer.reject');
        Route::get('/my-classes', [LessonController::class, 'parentIndex'])->name('parent.lessons');
        Route::post('/lessons/{lesson}/confirm-payment', [LessonController::class, 'confirmPayment'])->middleware('throttle:10,1')->name('lessons.confirm-payment');
        Route::get('/lessons/{lesson}/review/create', [TeacherReviewController::class, 'create'])->name('reviews.create');
        Route::post('/lessons/{lesson}/review', [TeacherReviewController::class, 'store'])->middleware('throttle:10,1')->name('reviews.store');
        Route::get('/my-reports', [LessonReportController::class, 'parentIndex'])->name('parent.reports');
        Route::patch('/settings/parental-control', [ParentSettingsController::class, 'update'])->middleware('throttle:20,1')->name('parent.settings.update');
    });

    // ── Teacher ─────────────────────────────────────────────────────────────
    Route::middleware(['role:teacher', 'not.suspended'])->group(function () {
        Route::get('/teacher/setup', [TeacherProfileController::class, 'setup'])->name('teacher.setup');
        Route::post('/teacher/setup', [TeacherProfileController::class, 'storeSetup'])->middleware('throttle:10,1')->name('teacher.setup.store');
        Route::get('/teacher/profile', [TeacherProfileController::class, 'edit'])->name('teacher.profile');
        Route::patch('/teacher/profile', [TeacherProfileController::class, 'update'])->middleware('throttle:20,1')->name('teacher.profile.update');
        // Disponibilidad semanal declarada (hora de Lima). Informativa: orienta
        // las recomendaciones del diagnóstico; no autoriza ni bloquea agendas.
        Route::put('/teacher/availability', [AvailabilityController::class, 'update'])->middleware('throttle:20,1')->name('teacher.availability.update');
        Route::get('/teacher/credits', [CreditController::class, 'index'])->name('teacher.credits.index');
        Route::post('/teacher/credits/recharge', [CreditController::class, 'storeRecharge'])->middleware('throttle:10,1')->name('teacher.credits.recharge');

        // Checkout automático (Mercado Pago Payments API — Yape). Vive
        // aparte de /teacher/credits/recharge (flujo manual con revisión de
        // admin): ambos crean RechargeRequest, pero solo este camino tiene
        // PaymentOrder asociados y acredita sin intervención humana (ver
        // App\Http\Controllers\Teacher\CreditCheckoutController).
        Route::post('/teacher/credits/checkout', [CreditCheckoutController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('teacher.credits.checkout.store');
        Route::get('/teacher/credits/checkout/{recharge}', [CreditCheckoutController::class, 'show'])
            ->name('teacher.credits.checkout.show');
        Route::post('/teacher/credits/checkout/{recharge}/pay', [CreditCheckoutController::class, 'pay'])
            ->middleware('throttle:10,1')
            ->name('teacher.credits.checkout.pay');
        Route::get('/teacher/credits/checkout/{recharge}/status', [CreditCheckoutController::class, 'status'])
            ->middleware('throttle:60,1')
            ->name('teacher.credits.checkout.status');
        // STATUS SEMANTICS (MOVA Yape Final Pre-Card Gate): refresh() es el
        // único que reconcilia contra Mercado Pago (POST, explícito) —
        // status() (GET) es lectura pura. Mismo límite que status() porque
        // es el endpoint que el polling del frontend llama de verdad.
        Route::post('/teacher/credits/checkout/{recharge}/refresh', [CreditCheckoutController::class, 'refresh'])
            ->middleware('throttle:60,1')
            ->name('teacher.credits.checkout.refresh');

        // Culqi Custom Checkout: pasos propios de Culqi (3DS en dos tiempos y órdenes de pago). Las demás
        // acciones (store/show/pay/status/refresh) comparten ruta con Mercado Pago y se delegan según el
        // payment_method de la recarga. Una recarga que no sea 'culqi' responde 404 aquí.
        Route::post('/teacher/credits/checkout/{recharge}/3ds', [CulqiCheckoutController::class, 'threeDs'])
            ->middleware('throttle:10,1')
            ->name('teacher.credits.checkout.three-ds');
        Route::post('/teacher/credits/checkout/{recharge}/3ds/cancel', [CulqiCheckoutController::class, 'cancelThreeDs'])
            ->middleware('throttle:10,1')
            ->name('teacher.credits.checkout.three-ds.cancel');
        Route::post('/teacher/credits/checkout/{recharge}/order', [CulqiCheckoutController::class, 'order'])
            ->middleware('throttle:10,1')
            ->name('teacher.credits.checkout.order');
        Route::post('/teacher/credits/checkout/{recharge}/new-qr', [CulqiCheckoutController::class, 'newQr'])
            ->middleware('throttle:6,1')
            ->name('teacher.credits.checkout.new-qr');
        Route::post('/teacher/credits/checkout/{recharge}/client-error', [CulqiCheckoutController::class, 'clientError'])
            ->middleware('throttle:10,1')
            ->name('teacher.credits.checkout.client-error');

        // 'create'/'store' deliberadamente excluidos: el profesor ya no
        // publica anuncios (marketplace informativo, HANDOFF_FINAL.md §21) —
        // "el profe elige a quién enseñar aceptando solicitudes abiertas",
        // no publicando ofertas. index/edit/update/destroy/toggle se dejan
        // vivos para que un profesor con ofertas ya creadas antes de este
        // cambio pueda seguir gestionándolas (desactivar, ajustar tarifa
        // específica, borrar) — solo se cierra la puerta a crear nuevas.
        // ClassOffer ya no alimenta ninguna recomendación: el matching del
        // diagnóstico usa el perfil docente (verificación, materias, nivel,
        // experiencia y disponibilidad declarada). Las ofertas antiguas solo
        // se gestionan aquí y no tienen efecto en el ranking.
        Route::resource('class-offers', ClassOfferController::class)->except(['show', 'create', 'store'])->middleware('throttle:20,1');
        Route::post('/class-offers/{classOffer}/toggle', [ClassOfferController::class, 'toggleActive'])->middleware('throttle:20,1')->name('class-offers.toggle');

        Route::get('/teacher/requests', [ClassRequestController::class, 'teacherIndex'])->name('teacher.requests');
        Route::get('/teacher/requests/{classRequest}/accept', [ClassRequestController::class, 'accept'])->name('teacher.requests.accept');
        Route::post('/teacher/requests/{classRequest}/reject', [ClassRequestController::class, 'teacherReject'])->middleware('throttle:20,1')->name('teacher.requests.reject');
        // Contraoferta de horario: el profesor propone hora exacta + duración.
        // El padre responde SOLO dentro de MOVA (rutas de padre, abajo) —
        // nunca por un endpoint público ni por respuesta de WhatsApp.
        Route::post('/class-requests/{classRequest}/counteroffer', [CounterofferController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('teacher.requests.counteroffer');
        Route::post('/lessons', [LessonController::class, 'store'])->middleware('throttle:10,1')->name('lessons.store');
        Route::get('/teacher/classes', [LessonController::class, 'teacherIndex'])->name('teacher.lessons');
        Route::get('/teacher/reports', [LessonReportController::class, 'teacherIndex'])->name('teacher.reports');
        Route::get('/lessons/{lesson}/report/create', [LessonReportController::class, 'create'])->name('lesson-reports.create');
        Route::post('/lessons/{lesson}/report', [LessonReportController::class, 'store'])->middleware('throttle:20,1')->name('lesson-reports.store');
    });

    // ── Shared: cancel, reschedule & join (parent, teacher, admin) ────────────
    Route::middleware('not.suspended')->group(function () {
        Route::post('/lessons/{lesson}/cancel', [LessonController::class, 'cancel'])->middleware('throttle:10,1')->name('lessons.cancel');
        Route::post('/lessons/{lesson}/reschedule', [LessonController::class, 'reschedule'])->middleware('throttle:20,1')->name('lessons.reschedule');
        Route::get('/lessons/{lesson}/join', [LessonController::class, 'join'])->name('lessons.join');

        // H-06 — Movida desde el grupo `role:teacher`.
        //
        // La ruta era MÁS restrictiva que su propia autorización:
        // LessonReportController::show() llama a authorize('view', $lesson), y
        // LessonPolicy::view() autoriza al profesor dueño, al PADRE del alumno y
        // al admin. Pero el middleware de rol daba 403 al padre antes de que la
        // policy llegara a opinar (docs/MOVA_SYSTEM_MAP.md H-06, C-1).
        //
        // El padre ya veía exactamente estos datos en /my-reports, así que no se
        // expone nada nuevo: se elimina una incoherencia por la que un enlace
        // directo al reporte de su propio hijo fallaba. Quien decide sigue
        // siendo la policy, que es donde vive la regla de ownership.
        Route::get('/lessons/{lesson}/report', [LessonReportController::class, 'show'])->name('lesson-reports.show');
    });

    // ── Admin ────────────────────────────────────────────────────────────────
    // Deliberadamente SIN 'not.suspended': a diferencia de parent/teacher, un admin
    // suspendido debe conservar acceso. Si se le aplicara la misma restricción, un
    // admin suspendido (por error o por otro admin) quedaría sin forma de
    // revertir su propia suspensión, dejando la plataforma sin administrador activo.
    Route::middleware('role:admin')->prefix('admin')->group(function () {
        Route::get('/users', [AdminController::class, 'users'])->name('admin.users');
        Route::get('/pending-teachers', [AdminController::class, 'pendingTeachers'])->name('admin.teachers.pending');
        Route::post('/teachers/{teacher}/verify', [AdminController::class, 'verifyTeacher'])->middleware(['admin.mfa:sensitive', 'throttle:20,1'])->name('admin.teachers.verify');
        Route::post('/teachers/{teacher}/reject', [AdminController::class, 'rejectTeacher'])->middleware(['admin.mfa:sensitive', 'throttle:20,1'])->name('admin.teachers.reject');
        Route::post('/teachers/{teacher}/levels/{level}/verify', [AdminController::class, 'verifyTeacherLevel'])->middleware(['admin.mfa:sensitive', 'throttle:30,1'])->name('admin.teachers.levels.verify');
        Route::post('/teachers/{teacher}/levels/{level}/revoke', [AdminController::class, 'revokeTeacherLevel'])->middleware(['admin.mfa:sensitive', 'throttle:30,1'])->name('admin.teachers.levels.revoke');
        Route::post('/users/{user}/suspend', [AdminController::class, 'suspendUser'])->middleware(['admin.mfa:sensitive', 'throttle:20,1'])->name('admin.users.suspend');
        Route::post('/users/{user}/unsuspend', [AdminController::class, 'unsuspendUser'])->middleware(['admin.mfa:sensitive', 'throttle:20,1'])->name('admin.users.unsuspend');
        Route::get('/users/{user}/erasure-preview', [AdminController::class, 'erasurePreview'])->middleware('throttle:30,1')->name('admin.users.erasure-preview');
        Route::post('/users/{user}/erase', [AdminController::class, 'eraseUser'])->middleware(['admin.mfa:sensitive', 'throttle:5,1'])->name('admin.users.erase');
        Route::get('/requests', [AdminController::class, 'requests'])->name('admin.requests');
        Route::get('/lessons', [AdminController::class, 'lessons'])->name('admin.lessons');
        Route::post('/lessons/{lesson}/cancel', [AdminController::class, 'cancelLesson'])->middleware(['admin.mfa:sensitive', 'throttle:10,1'])->name('admin.lessons.cancel');
        Route::post('/lessons/{lesson}/force-complete', [AdminController::class, 'forceCompleteLesson'])->middleware(['admin.mfa:sensitive', 'throttle:10,1'])->name('admin.lessons.force-complete');
        Route::post('/lessons/{lesson}/force-refund', [AdminController::class, 'forceRefundLesson'])->middleware(['admin.mfa:sensitive', 'throttle:10,1'])->name('admin.lessons.force-refund');
        // Fase 3A — Centro de Operaciones. Solo lectura + cierre manual de la
        // INCIDENCIA (no del recurso); ninguna acción financiera vive aquí
        // (ver el docblock de OperationsController).
        Route::get('/operations', [OperationsController::class, 'index'])->name('admin.operations');
        Route::post('/operations/{alert}/close', [OperationsController::class, 'close'])
            ->middleware('throttle:20,1')
            ->name('admin.operations.close');

        Route::get('/recharges', [RechargeController::class, 'index'])->name('admin.recharges.index');
        Route::post('/recharges/{recharge}/approve', [RechargeController::class, 'approve'])->middleware(['admin.mfa:sensitive', 'throttle:10,1'])->name('admin.recharges.approve');
        Route::post('/recharges/{recharge}/reject', [RechargeController::class, 'reject'])->middleware(['admin.mfa:sensitive', 'throttle:20,1'])->name('admin.recharges.reject');
        // H-02: la reversión existía como servicio probado pero sin ninguna ruta
        // que la alcanzara. throttle:10,1 igual que approve — es una operación
        // financiera, no una consulta.
        Route::post('/recharges/{recharge}/reverse', [RechargeController::class, 'reverse'])->middleware(['admin.mfa:sensitive', 'throttle:10,1'])->name('admin.recharges.reverse');
        // Incidente 2026-10-06: cierre ACOTADO de un intento de Mercado Pago en revisión cuya creación fue rechazada de forma
        // terminal y sin pago remoto. MFA sensible: aunque no mueve dinero, cambia el estado financiero de un intento.
        Route::post('/recharges/{recharge}/close-rejected-payment', [RechargeController::class, 'closeRejectedPayment'])->middleware(['admin.mfa:sensitive', 'throttle:5,1'])->name('admin.recharges.close-rejected-payment');
        Route::get('/reviews', [TeacherReviewController::class, 'adminIndex'])->name('admin.reviews');
        Route::post('/reviews/{review}/hide', [TeacherReviewController::class, 'hide'])->middleware('throttle:20,1')->name('admin.reviews.hide');
        Route::post('/reviews/{review}/show', [TeacherReviewController::class, 'showReview'])->middleware('throttle:20,1')->name('admin.reviews.show');
        Route::get('/ai-usage', [AiUsageController::class, 'index'])->name('admin.ai-usage');
        Route::get('/complaints', [ComplaintController::class, 'adminIndex'])->name('admin.complaints');
        Route::post('/complaints/{complaint}/respond', [ComplaintController::class, 'respond'])->middleware('throttle:20,1')->name('admin.complaints.respond');

        // WhatsApp (WAHA): panel nativo de vinculación y administración. Consultar = solo lectura; el QR, controlar la sesión,
        // pedir un código y el mensaje de prueba exigen MFA reciente (step-up). Ver docs/whatsapp-waha.md.
        Route::get('/whatsapp', [WhatsAppController::class, 'index'])->name('admin.whatsapp.index');
        Route::get('/whatsapp/status', [WhatsAppController::class, 'status'])->middleware('throttle:90,1,waha-status')->name('admin.whatsapp.status');
        Route::get('/whatsapp/qr', [WhatsAppController::class, 'qr'])->middleware(['admin.mfa:sensitive', 'throttle:40,1,waha-qr'])->name('admin.whatsapp.qr');
        Route::post('/whatsapp/session/{action}', [WhatsAppController::class, 'control'])->whereIn('action', ['start', 'restart', 'reset'])
            ->middleware(['admin.mfa:sensitive', 'throttle:6,1,waha-control'])->name('admin.whatsapp.control');
        Route::post('/whatsapp/pairing-code', [WhatsAppController::class, 'pairingCode'])->middleware(['admin.mfa:sensitive', 'throttle:5,1,waha-pair'])->name('admin.whatsapp.pairing-code');
        Route::post('/whatsapp/send-test', [WhatsAppController::class, 'sendTest'])->middleware(['admin.mfa:sensitive', 'throttle:10,1,waha-test'])->name('admin.whatsapp.send-test');
    });
});

require __DIR__ . '/auth.php';
