<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Nivel educativo con tarifa propia (PEN por hora): Base para profesores nuevos y PRO para profesores que ya
 * alcanzaron el escalafón de experiencia (TeacherProfile::isPro()). Cada hora consume `credits_cost` créditos del
 * profesor en todos los niveles. La tarifa se resuelve SIEMPRE con App\Services\PricingService.
 */
class EducationLevel extends Model
{
    protected $fillable = ['name', 'slug', 'base_price', 'pro_price', 'credits_cost', 'sort_order', 'is_active'];

    protected $casts = [
        'base_price' => 'decimal:2',
        'pro_price' => 'decimal:2',
        'credits_cost' => 'integer',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('education_levels.is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('education_levels.sort_order')->orderBy('education_levels.id');
    }

    public function teachers()
    {
        return $this->belongsToMany(TeacherProfile::class, 'teacher_education_level')
            ->withPivot(['is_verified', 'verified_at', 'verified_by'])
            ->withTimestamps();
    }
}
