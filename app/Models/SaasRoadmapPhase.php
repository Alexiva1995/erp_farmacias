<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasRoadmapPhase extends Model
{
    use CentralConnection;

    protected $table = 'saas_roadmap_phases';

    protected $fillable = [
        'roadmap_id',
        'title',
        'date_range_label',
        'goal',
        'start_date',
        'end_date',
        'color',
        'sort_order',
    ];

    protected $casts = [
        'roadmap_id' => 'integer',
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'sort_order' => 'integer',
    ];

    /**
     * Hoja de ruta a la que pertenece esta fase.
     */
    public function roadmap(): BelongsTo
    {
        return $this->belongsTo(SaasRoadmap::class, 'roadmap_id');
    }

    /**
     * Tareas ordenadas de esta fase.
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(SaasRoadmapTask::class, 'phase_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }
}
