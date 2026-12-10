<?php

namespace App\Services;

use App\Models\EducationLevel;
use App\Models\TeacherProfile;
use Illuminate\Support\Collection;

/**
 * Fuente ÚNICA de la tarifa por hora de una clase según su nivel educativo.
 *
 * - Tarifa = `pro_price` del nivel si el profesor es PRO (TeacherProfile::isPro(): ya alcanzó el escalafón de
 *   experiencia), si no `base_price`.
 * - Costo para el profesor: `credits_cost` créditos por hora (1 en todos los niveles; 1 crédito = S/ 2,00).
 * - El monto se calcula siempre aquí, en el servidor, con datos de la base: nunca con un precio que venga del cliente.
 *
 * MOVA no cobra la clase al padre (docs/release/MOVA_V1_DECISIONS.md §7): esta tarifa es la que se muestra y la que
 * queda congelada en la clase (`hourly_rate_frozen_pen`, `price_frozen_pen`); el padre la paga al profesor fuera de la
 * plataforma.
 */
class PricingService
{
    public const CURRENCY = 'PEN';

    /**
     * @return array{hourly_rate: string, credits_cost: int, tier: 'base'|'pro', currency: string}
     */
    public function resolveHourlyRate(TeacherProfile $teacher, EducationLevel $level): array
    {
        $pro = $teacher->isPro();

        return [
            'hourly_rate' => number_format((float) ($pro ? $level->pro_price : $level->base_price), 2, '.', ''),
            'credits_cost' => (int) $level->credits_cost,
            'tier' => $pro ? 'pro' : 'base',
            'currency' => self::CURRENCY,
        ];
    }

    /**
     * Precio total congelado de una clase: tarifa del nivel × horas de crédito. Si la solicitud llegó por una oferta
     * con tarifa propia más baja, se respeta esa (el profesor puede cobrar menos, nunca más que su nivel).
     *
     * @return array{hourly_rate: string, total: string}
     */
    public function lessonPrice(TeacherProfile $teacher, EducationLevel $level, int $creditHours, ?string $offerRate = null): array
    {
        $rate = (float) $this->resolveHourlyRate($teacher, $level)['hourly_rate'];
        if ($offerRate !== null && (float) $offerRate > 0) {
            $rate = min($rate, (float) $offerRate);
        }

        return [
            'hourly_rate' => number_format($rate, 2, '.', ''),
            'total' => number_format(round($rate * $creditHours, 2), 2, '.', ''),
        ];
    }

    /**
     * Niveles VERIFICADOS del profesor con su tarifa para él, en el orden del catálogo.
     *
     * @return Collection<int, array{id: int, name: string, slug: string, hourly_rate: string, credits_cost: int, tier: string}>
     */
    public function verifiedLevelsWithRates(TeacherProfile $teacher): Collection
    {
        // Usa la relación ya cargada si existe (listados públicos sin una consulta por profesor).
        $levels = $teacher->relationLoaded('verifiedEducationLevels')
            ? $teacher->verifiedEducationLevels
            : $teacher->verifiedEducationLevels()->get();

        return $levels
            ->map(fn (EducationLevel $level) => [
                'id' => $level->id,
                'name' => $level->name,
                'slug' => $level->slug,
                ...collect($this->resolveHourlyRate($teacher, $level))->only(['hourly_rate', 'credits_cost', 'tier'])->all(),
            ])
            ->values();
    }

    /** Tarifa más baja entre los niveles verificados del profesor («Desde S/ X/h»); null si aún no tiene ninguno. */
    public function startingRate(TeacherProfile $teacher): ?string
    {
        $min = $this->verifiedLevelsWithRates($teacher)->min(fn (array $l) => (float) $l['hourly_rate']);

        return $min === null ? null : number_format($min, 2, '.', '');
    }
}
