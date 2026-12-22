<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasSellerAssignment extends Model
{
    use CentralConnection;

    protected $table = 'saas_seller_assignments';

    protected $fillable = [
        'tenant_id',
        'previous_seller_id',
        'new_seller_id',
        'reason',
        'assigned_by',
        'assigned_by_name',
        'assigned_at',
    ];

    protected $casts = [
        'previous_seller_id' => 'integer',
        'new_seller_id' => 'integer',
        'assigned_by' => 'integer',
        'assigned_at' => 'datetime',
    ];

    /**
     * Tenant cuya cartera fue asignada o reasignada.
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id', 'id');
    }

    /**
     * Vendedor anterior (puede ser nulo si es la primera asignación).
     */
    public function previousSeller(): BelongsTo
    {
        return $this->belongsTo(SaasSeller::class, 'previous_seller_id');
    }

    /**
     * Nuevo vendedor asignado (puede ser nulo si se liberó la cartera).
     */
    public function newSeller(): BelongsTo
    {
        return $this->belongsTo(SaasSeller::class, 'new_seller_id');
    }
}
