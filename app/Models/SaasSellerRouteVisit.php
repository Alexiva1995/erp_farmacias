<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasSellerRouteVisit extends Model
{
    use CentralConnection;

    protected $table = 'saas_seller_route_visits';

    protected $fillable = [
        'route_log_id',
        'lead_id',
        'pharmacy_name',
        'visited_at',
        'photo_path',
        'notes',
    ];

    protected $casts = [
        'route_log_id' => 'integer',
        'lead_id' => 'integer',
    ];

    /**
     * Jornada de ruta a la que pertenece esta evidencia de visita.
     */
    public function routeLog(): BelongsTo
    {
        return $this->belongsTo(SaasSellerRouteLog::class, 'route_log_id');
    }

    /**
     * Lead vinculado en caso de haberse registrado desde la visita.
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(SaasLead::class, 'lead_id');
    }
}
