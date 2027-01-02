<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SaasVisitRouteStopStatusEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasVisitRouteStop extends Model
{
    use CentralConnection;

    protected $table = 'saas_visit_route_stops';

    protected $fillable = [
        'visit_route_id',
        'lead_id',
        'google_place_id',
        'place_name',
        'address',
        'phone',
        'latitude',
        'longitude',
        'stop_order',
        'status',
        'visited_at',
        'seller_route_visit_id',
        'notes',
    ];

    protected $casts = [
        'visit_route_id' => 'integer',
        'lead_id' => 'integer',
        'latitude' => 'float',
        'longitude' => 'float',
        'stop_order' => 'integer',
        'status' => SaasVisitRouteStopStatusEnum::class,
        'visited_at' => 'datetime',
        'seller_route_visit_id' => 'integer',
    ];

    /**
     * Ruta planificada a la que pertenece la parada.
     */
    public function route(): BelongsTo
    {
        return $this->belongsTo(SaasVisitRoute::class, 'visit_route_id');
    }

    /**
     * Lead vinculado en saas_leads si existe.
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(SaasLead::class, 'lead_id');
    }

    /**
     * Evidencia de visita registrada para cálculo de viáticos.
     */
    public function sellerRouteVisit(): BelongsTo
    {
        return $this->belongsTo(SaasSellerRouteVisit::class, 'seller_route_visit_id');
    }
}
