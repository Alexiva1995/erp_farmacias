<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SaasRoadmapStatusEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasRoadmap extends Model
{
    use CentralConnection, SoftDeletes;

    protected $table = 'saas_roadmaps';

    protected $fillable = [
        'title',
        'description',
        'start_date',
        'end_date',
        'global_goal',
        'status',
        'owner_user_id',
        'created_by',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'status' => SaasRoadmapStatusEnum::class,
        'owner_user_id' => 'integer',
        'created_by' => 'integer',
    ];

    /**
     * Fases ordenadas pertenecientes a la hoja de ruta.
     */
    public function phases(): HasMany
    {
        return $this->hasMany(SaasRoadmapPhase::class, 'roadmap_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * Usuario propietario principal de la hoja de ruta.
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * Usuarios autorizados para visualizar (y opcionalmente editar tareas en) esta hoja de ruta.
     */
    public function assignedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'saas_roadmap_user', 'roadmap_id', 'user_id')
            ->withPivot(['can_edit_tasks', 'assigned_by'])
            ->withTimestamps();
    }
}
