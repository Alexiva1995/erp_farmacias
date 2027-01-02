<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SaasVisitRouteStatusEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasVisitRoute extends Model
{
    use CentralConnection;

    protected $table = 'saas_visit_routes';

    protected $fillable = [
        'name',
        'planned_date',
        'seller_id',
        'city',
        'status',
        'origin_address',
        'origin_lat',
        'origin_lng',
        'total_distance_meters',
        'total_duration_seconds',
        'encoded_polyline',
        'google_maps_share_url',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'planned_date' => 'date:Y-m-d',
        'seller_id' => 'integer',
        'status' => SaasVisitRouteStatusEnum::class,
        'origin_lat' => 'float',
        'origin_lng' => 'float',
        'total_distance_meters' => 'integer',
        'total_duration_seconds' => 'integer',
        'created_by' => 'integer',
    ];

    /**
     * Vendedora comercial asignada a la ruta (null = fundador/admin).
     */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(SaasSeller::class, 'seller_id');
    }

    /**
     * Usuario administrador que creó la ruta planificada.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Paradas ordenadas de la ruta.
     */
    public function stops(): HasMany
    {
        return $this->hasMany(SaasVisitRouteStop::class, 'visit_route_id')
            ->orderBy('stop_order')
            ->orderBy('id');
    }
}
