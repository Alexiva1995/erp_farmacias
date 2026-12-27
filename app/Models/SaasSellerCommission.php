<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SaasSellerCommissionConceptEnum;
use App\Enums\SaasSellerCommissionStatusEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasSellerCommission extends Model
{
    use CentralConnection;

    protected $table = 'saas_seller_commissions';

    protected $fillable = [
        'seller_id',
        'tenant_id',
        'client_name',
        'saas_invoice_id',
        'saas_subscription_payment_id',
        'route_log_id',
        'milestone_number',
        'concept',
        'description',
        'period',
        'earned_at',
        'cutoff_date',
        'base_amount_usd',
        'rate_percent',
        'commission_usd',
        'status',
        'payout_id',
    ];

    protected $casts = [
        'seller_id' => 'integer',
        'saas_invoice_id' => 'integer',
        'saas_subscription_payment_id' => 'integer',
        'route_log_id' => 'integer',
        'milestone_number' => 'integer',
        'concept' => SaasSellerCommissionConceptEnum::class,
        'earned_at' => 'datetime',
        'cutoff_date' => 'date',
        'base_amount_usd' => 'float',
        'rate_percent' => 'float',
        'commission_usd' => 'float',
        'status' => SaasSellerCommissionStatusEnum::class,
        'payout_id' => 'integer',
    ];

    /**
     * Vendedor titular de la comisión.
     */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(SaasSeller::class, 'seller_id');
    }

    /**
     * Cliente (tenant) origen de la comisión cuando aplica.
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    /**
     * Factura SaaS asociada a la comisión.
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SaasInvoice::class, 'saas_invoice_id');
    }

    /**
     * Pago aprobado de suscripción que originó la comisión.
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(SaasSubscriptionPayment::class, 'saas_subscription_payment_id');
    }

    /**
     * Jornada de ruta validada que originó el viático.
     */
    public function routeLog(): BelongsTo
    {
        return $this->belongsTo(SaasSellerRouteLog::class, 'route_log_id');
    }

    /**
     * Liquidación en la que fue pagada esta comisión.
     */
    public function payout(): BelongsTo
    {
        return $this->belongsTo(SaasSellerPayout::class, 'payout_id');
    }
}
