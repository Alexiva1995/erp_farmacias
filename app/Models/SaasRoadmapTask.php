<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SaasRoadmapTaskStatusEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasRoadmapTask extends Model
{
    use CentralConnection;

    protected $table = 'saas_roadmap_tasks';

    protected $fillable = [
        'phase_id',
        'title',
        'details',
        'day_label',
        'scheduled_date',
        'status',
        'completed_at',
        'completed_by',
        'notes',
        'sort_order',
    ];

    protected $casts = [
        'phase_id' => 'integer',
        'scheduled_date' => 'date:Y-m-d',
        'status' => SaasRoadmapTaskStatusEnum::class,
        'completed_at' => 'datetime',
        'completed_by' => 'integer',
        'sort_order' => 'integer',
    ];

    /**
     * Fase a la que pertenece esta tarea.
     */
    public function phase(): BelongsTo
    {
        return $this->belongsTo(SaasRoadmapPhase::class, 'phase_id');
    }

    /**
     * Usuario que marcó la tarea como completada.
     */
    public function completedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }
}
