<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasSubscriptionPayment extends Model
{
    use CentralConnection;

    protected $table = 'saas_subscription_payments';

    protected $fillable = [
        'saas_subscription_id',
        'saas_invoice_id',
        'transaction_id',
        'tenant_id',
        'plan_code',
        'receipt_number',
        'amount_usd',
        'exchange_rate',
        'amount_paid_currency',
        'currency',
        'payment_method',
        'reference_number',
        'proof_path',
        'status',
        'payment_cycle_type',
        'period_starts_at',
        'period_ends_at',
        'paid_at',
        'reported_by',
        'approved_by',
        'notes',
    ];

    protected $casts = [
        'saas_invoice_id' => 'integer',
        'transaction_id' => 'integer',
        'amount_usd' => 'float',
        'exchange_rate' => 'float',
        'amount_paid_currency' => 'float',
        'period_starts_at' => 'date',
        'period_ends_at' => 'date',
        'paid_at' => 'datetime',
    ];

    /**
     * Suscripción a la que pertenece el pago.
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(SaasSubscription::class, 'saas_subscription_id');
    }

    /**
     * Factura de licencia a la que se imputa el pago (opcional para retrocompatibilidad).
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SaasInvoice::class, 'saas_invoice_id');
    }

    /**
     * Ingreso contable generado automáticamente en transactions.
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'transaction_id');
    }
}
