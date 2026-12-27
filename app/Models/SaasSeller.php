<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasSeller extends Model
{
    use CentralConnection, SoftDeletes;

    protected $table = 'saas_sellers';

    protected $fillable = [
        'code',
        'name',
        'document_number',
        'email',
        'phone',
        'user_id',
        'access_enabled',
        'commission_type',
        'commission_value',
        'compensation_rules',
        'monthly_goal_usd',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'access_enabled' => 'boolean',
        'commission_value' => 'float',
        'compensation_rules' => 'array',
        'monthly_goal_usd' => 'float',
        'is_active' => 'boolean',
    ];

    /**
     * Tenants asignados actualmente a este vendedor.
     */
    public function tenants(): HasMany
    {
        return $this->hasMany(Tenant::class, 'seller_id');
    }

    /**
     * Suscripciones vinculadas actualmente a este vendedor.
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(SaasSubscription::class, 'seller_id');
    }

    /**
     * Historial de asignaciones donde este vendedor fue el destino.
     */
    public function assignmentsAsNew(): HasMany
    {
        return $this->hasMany(SaasSellerAssignment::class, 'new_seller_id');
    }

    /**
     * Historial de asignaciones donde este vendedor fue el origen previo.
     */
    public function assignmentsAsPrevious(): HasMany
    {
        return $this->hasMany(SaasSellerAssignment::class, 'previous_seller_id');
    }

    /**
     * Facturas emitidas con snapshot de este vendedor.
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(SaasInvoice::class, 'seller_id');
    }

    /**
     * Comisiones individuales devengadas en el ledger para este vendedor.
     */
    public function commissions(): HasMany
    {
        return $this->hasMany(SaasSellerCommission::class, 'seller_id');
    }

    /**
     * Liquidaciones pagadas a este vendedor.
     */
    public function payouts(): HasMany
    {
        return $this->hasMany(SaasSellerPayout::class, 'seller_id');
    }
}
