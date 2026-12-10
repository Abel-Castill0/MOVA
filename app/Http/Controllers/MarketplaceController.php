<?php

namespace App\Http\Controllers;

use App\Models\Lesson;
use App\Models\TeacherProfile;
use Inertia\Inertia;

class MarketplaceController extends Controller
{
    /**
     * Vista puramente informativa: lista de profesores verificados. El
     * padre NO elige ni contacta a un profesor específico desde aquí — solo
     * conoce quién enseña en MOVA. Solicitar una clase pasa siempre por el
     * formulario abierto (ClassRequestController::create), sin profesor
     * preseleccionado; el único atajo directo a un profesor es el código
     * de referido, que se consigue fuera de esta pantalla (ver
     * TeacherPublicController::show() y JitsiModal.vue).
     *
     * Antes esta vista listaba ClassOffer (con filtros de materia/nivel/
     * precio y botones "Solicitar clase" por oferta) — eso es exactamente
     * el "elegir profesor directamente" que se elimina aquí. ClassOffer
     * sigue existiendo sin cambios (el profesor lo sigue usando para fijar
     * su tarifa específica y sus cupos de mentoría); solo deja de ser la
     * fuente de esta pantalla pública.
     */
    public function index()
    {
        return Inertia::render('Marketplace/Index', [
            'teachers' => TeacherProfile::where('is_verified', true)->whereHas('user', fn ($q) => $q->whereNull('account_closed_at'))
                // P0 encontrado y corregido en esta pasada: el allow-list de
                // columnas iba antes como segundo argumento de paginate() —
                // ->paginate(24, ['id','user_id','bio','hourly_rate']) — y
                // NO se aplicaba. Verificado en vivo (json_encode() del
                // resultado real): con withAvg()/withCount() ya presentes en
                // el query builder, ese segundo argumento se ignora y
                // paginate() devuelve TODAS las columnas de la tabla —
                // yape_number, plin_number, referral_code, rejection_reason,
                // credits_available/reserved, todo — a un endpoint público
                // sin autenticación. Exactamente lo que el comentario
                // original de este método decía que nunca debía pasar.
                // ->select() explícito ANTES de with()/withAvg()/withCount()
                // sí se respeta (withAvg/withCount usan addSelect(), que no
                // pisa un select() ya fijado) — verificado con el mismo
                // json_encode() de control, sin este cambio.
                ->select(['id', 'user_id', 'bio', 'hourly_rate', 'completed_classes_count'])
                ->with(['user:id,name,avatar_url', 'subjects:id,name', 'verifiedEducationLevels:id,name,slug,base_price,pro_price,credits_cost'])
                ->withAvg('visibleReviews as avg_rating', 'rating')
                ->withCount('visibleReviews as review_count')
                ->orderByDesc('review_count')
                ->paginate(24)
                // Segundo hallazgo de la misma familia de raíz, encontrado por
                // un test de allowlist (no por inspección manual): el pivot de
                // `subjects` (belongsToMany con withPivot('specific_rate') en
                // TeacherProfile::subjects()) viaja igual aunque se restrinja
                // 'subjects:id,name' — el allow-list de columnas del modelo
                // relacionado no suprime las columnas del pivot, que Eloquent
                // adjunta aparte. Verificado con json_encode(): sin esto,
                // cada materia llegaba con
                // `pivot: {teacher_profile_id, subject_id, specific_rate}` —
                // la tarifa específica que el profesor fijó por materia,
                // nunca pensada como dato público.
                ->through(function (TeacherProfile $teacher) {
                    $teacher->subjects->each->makeHidden('pivot');

                    // Tarifas por nivel (PricingService): «Desde S/ X/h» y los niveles verificados con su tarifa.
                    // completed_classes_count solo se carga para resolver la tarifa PRO; no viaja al cliente.
                    $levels = app(\App\Services\PricingService::class)->verifiedLevelsWithRates($teacher);
                    $teacher->setAttribute('education_levels', $levels->map(fn ($l) => collect($l)->only(['id', 'name', 'hourly_rate']))->all());
                    $teacher->setAttribute('starting_rate', $levels->isEmpty() ? null : number_format($levels->min(fn ($l) => (float) $l['hourly_rate']), 2, '.', ''));
                    $teacher->makeHidden(['completed_classes_count', 'verifiedEducationLevels']);

                    return $teacher;
                }),

            // Mismos conteos que WelcomeController::index() (misma fuente de
            // verdad, sin duplicar la consulta de forma distinta) — refuerzan
            // confianza sin ser un filtro ni un buscador.
            'stats' => [
                'teachers' => TeacherProfile::where('is_verified', true)->whereHas('user', fn ($q) => $q->whereNull('account_closed_at'))->count(),
                'completed' => Lesson::where('status', 'completed')->count(),
            ],
        ]);
    }
}
