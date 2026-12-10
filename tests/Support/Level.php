<?php

namespace Tests\Support;

use App\Models\EducationLevel;

/** Nivel educativo para el POST de una solicitud (obligatorio desde las tarifas por nivel). */
class Level
{
    public static function payload(string $slug = 'secundaria'): array
    {
        return ['education_level_id' => EducationLevel::where('slug', $slug)->value('id')];
    }
}
