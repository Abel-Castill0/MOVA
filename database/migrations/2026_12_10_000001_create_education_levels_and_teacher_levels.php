<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tarifas por nivel educativo.
 *
 * - `education_levels`: catálogo de niveles con su tarifa Base y PRO (PEN/hora) y su costo en créditos para el profesor.
 *   Los valores vivos los mantiene EducationLevelSeeder (idempotente por slug); aquí se insertan solo si faltan, para
 *   poder hacer el backfill en la misma migración.
 * - `teacher_education_level`: niveles que el profesor pide dictar; cada uno queda pendiente hasta que un admin lo
 *   verifica. Solo los verificados son reservables.
 * - `class_requests.education_level_id` y `classes.education_level_id` (nulos = historial anterior) más
 *   `classes.hourly_rate_frozen_pen`: la clase congela su tarifa al crearse (junto al ya existente price_frozen_pen),
 *   así un cambio posterior de precios nunca altera clases pasadas.
 *
 * Compatibilidad: todo profesor YA verificado recibe Primaria y Secundaria verificadas (la tarifa que ya cobraba),
 * para no dejar de ser reservable. Idempotente (insertOrIgnore por la clave única).
 */
return new class extends Migration
{
    private const LEVELS = [
        ['name' => 'Primaria', 'slug' => 'primaria', 'base_price' => '20.00', 'pro_price' => '25.00', 'sort_order' => 1],
        ['name' => 'Secundaria', 'slug' => 'secundaria', 'base_price' => '20.00', 'pro_price' => '25.00', 'sort_order' => 2],
        ['name' => 'Preuniversitario', 'slug' => 'preuniversitario', 'base_price' => '30.00', 'pro_price' => '35.00', 'sort_order' => 3],
        ['name' => 'Universitario', 'slug' => 'universitario', 'base_price' => '35.00', 'pro_price' => '40.00', 'sort_order' => 4],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('education_levels')) {
            Schema::create('education_levels', function (Blueprint $table) {
                $table->id();
                $table->string('name', 60);
                $table->string('slug', 40)->unique();
                $table->decimal('base_price', 8, 2);
                $table->decimal('pro_price', 8, 2);
                $table->unsignedTinyInteger('credits_cost')->default(1);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('teacher_education_level')) {
            Schema::create('teacher_education_level', function (Blueprint $table) {
                $table->id();
                $table->foreignId('teacher_profile_id')->constrained()->cascadeOnDelete();
                $table->foreignId('education_level_id')->constrained()->restrictOnDelete();
                $table->boolean('is_verified')->default(false);
                $table->timestamp('verified_at')->nullable();
                $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
                // Revocado por un admin: verificar al profesor en bloque nunca lo vuelve a aprobar (solo una aprobación
                // explícita de ese nivel).
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();
                $table->unique(['teacher_profile_id', 'education_level_id'], 'teacher_level_unique');
            });
        }

        // En SQLite añadir una FK a una tabla existente obliga a reconstruirla (copiar + borrar la original) y ese
        // borrado dispara los ON DELETE CASCADE de las tablas que la referencian. Allí se añade solo la columna
        // indexada; en MySQL (producción) va con su FK.
        $withForeignKey = DB::getDriverName() !== 'sqlite';

        if (! Schema::hasColumn('class_requests', 'education_level_id')) {
            Schema::table('class_requests', function (Blueprint $table) use ($withForeignKey) {
                $column = $table->foreignId('education_level_id')->nullable()->after('subject_id');
                $withForeignKey ? $column->constrained()->restrictOnDelete() : $column->index();
            });
        }

        if (! Schema::hasColumn('classes', 'education_level_id')) {
            Schema::table('classes', function (Blueprint $table) use ($withForeignKey) {
                $column = $table->foreignId('education_level_id')->nullable()->after('class_offer_id');
                $withForeignKey ? $column->constrained()->restrictOnDelete() : $column->index();
                $table->decimal('hourly_rate_frozen_pen', 8, 2)->nullable()->after('price_frozen_pen');
            });
        }

        $now = now();
        DB::table('education_levels')->insertOrIgnore(array_map(
            fn (array $level) => $level + ['credits_cost' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            self::LEVELS,
        ));

        // Profesores ya verificados: Primaria y Secundaria verificadas (lo que hoy podían recibir a su tarifa).
        $defaultLevelIds = DB::table('education_levels')->whereIn('slug', ['primaria', 'secundaria'])->pluck('id');
        DB::table('teacher_profiles')->where('is_verified', true)->orderBy('id')->pluck('id')
            ->each(function (int $teacherProfileId) use ($defaultLevelIds, $now) {
                DB::table('teacher_education_level')->insertOrIgnore($defaultLevelIds->map(fn (int $levelId) => [
                    'teacher_profile_id' => $teacherProfileId,
                    'education_level_id' => $levelId,
                    'is_verified' => true,
                    'verified_at' => $now,
                    'verified_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });
    }

    public function down(): void
    {
        $withForeignKey = DB::getDriverName() !== 'sqlite';
        if (Schema::hasColumn('classes', 'education_level_id')) {
            Schema::table('classes', function (Blueprint $table) use ($withForeignKey) {
                $withForeignKey ? $table->dropConstrainedForeignId('education_level_id') : $table->dropIndex(['education_level_id']);
                $table->dropColumn(array_filter(['hourly_rate_frozen_pen', $withForeignKey ? null : 'education_level_id']));
            });
        }
        if (Schema::hasColumn('class_requests', 'education_level_id')) {
            Schema::table('class_requests', function (Blueprint $table) use ($withForeignKey) {
                if ($withForeignKey) {
                    $table->dropConstrainedForeignId('education_level_id');
                } else {
                    $table->dropIndex(['education_level_id']);
                    $table->dropColumn('education_level_id');
                }
            });
        }
        Schema::dropIfExists('teacher_education_level');
        Schema::dropIfExists('education_levels');
    }
};
