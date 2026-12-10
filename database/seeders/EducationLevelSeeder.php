<?php

namespace Database\Seeders;

use App\Models\EducationLevel;
use Illuminate\Database\Seeder;

/**
 * Catálogo oficial de niveles educativos y sus tarifas (PEN por hora). Idempotente por `slug`: se puede ejecutar en
 * producción tantas veces como haga falta (`php artisan db:seed --class=EducationLevelSeeder --force`); nunca borra ni
 * duplica. Cambiar un precio aquí solo afecta a clases futuras: cada clase congela su tarifa al crearse.
 */
class EducationLevelSeeder extends Seeder
{
    public const LEVELS = [
        ['name' => 'Primaria', 'slug' => 'primaria', 'base_price' => '20.00', 'pro_price' => '25.00', 'credits_cost' => 1, 'sort_order' => 1],
        ['name' => 'Secundaria', 'slug' => 'secundaria', 'base_price' => '20.00', 'pro_price' => '25.00', 'credits_cost' => 1, 'sort_order' => 2],
        ['name' => 'Preuniversitario', 'slug' => 'preuniversitario', 'base_price' => '30.00', 'pro_price' => '35.00', 'credits_cost' => 1, 'sort_order' => 3],
        ['name' => 'Universitario', 'slug' => 'universitario', 'base_price' => '35.00', 'pro_price' => '40.00', 'credits_cost' => 1, 'sort_order' => 4],
    ];

    public function run(): void
    {
        foreach (self::LEVELS as $level) {
            $model = EducationLevel::firstOrNew(['slug' => $level['slug']]);
            // Un nivel desactivado a propósito no se reactiva al volver a sembrar; uno nuevo nace activo.
            $model->fill($level + ($model->exists ? [] : ['is_active' => true]))->save();
        }
    }
}
