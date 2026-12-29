<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasSellerRouteLog extends Model
{
    use CentralConnection;

    protected $table = 'saas_seller_route_logs';

    protected $fillable = [
        'seller_id',
        'route_date',
        'visits_count',
        'zone',
        'notes',
        'status',
        'validated_by',
        'validated_at',
    ];

    protected $casts = [
        'seller_id' => 'integer',
        'route_date' => 'date',
        'visits_count' => 'integer',
        'validated_by' => 'integer',
        'validated_at' => 'datetime',
    ];

    /**
     * Vendedor comercial al que pertenece la jornada.
     */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(SaasSeller::class, 'seller_id');
    }

    /**
     * Visitas con evidencia (nombre, hora, foto) registradas en esta jornada.
     */
    public function visits(): HasMany
    {
        return $this->hasMany(SaasSellerRouteVisit::class, 'route_log_id')
            ->orderBy('visited_at')
            ->orderBy('id');
    }

    /**
     * Usuario administrador que validó o rechazó la jornada.
     */
    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }
}
