<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SaasInvoiceStatusEnum;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasInvoice extends Model
{
    use CentralConnection, SoftDeletes;

    protected $table = 'saas_invoices';

    protected $fillable = [
        'invoice_number',
        'tenant_id',
        'saas_subscription_id',
        'seller_id',
        'seller_name',
        'period_start',
        'period_end',
        'due_date',
        'subtotal_usd',
        'discount_usd',
        'total_usd',
        'paid_usd',
        'balance_usd',
        'status',
        'is_reference_paid',
        'reference_paid_at',
        'reference_paid_by',
        'reference_paid_reason',
        'notes',
        'void_reason',
        'voided_at',
        'issued_by',
        'voided_by',
    ];

    protected $casts = [
        'saas_subscription_id' => 'integer',
        'seller_id' => 'integer',
        'period_start' => 'date',
        'period_end' => 'date',
        'due_date' => 'date',
        'subtotal_usd' => 'float',
        'discount_usd' => 'float',
        'total_usd' => 'float',
        'paid_usd' => 'float',
        'balance_usd' => 'float',
        'is_reference_paid' => 'boolean',
        'reference_paid_at' => 'datetime',
        'reference_paid_by' => 'integer',
        'voided_at' => 'datetime',
        'issued_by' => 'integer',
        'voided_by' => 'integer',
    ];

    /**
     * Tenant al que corresponde la factura de licencia.
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id', 'id');
    }

    /**
     * Suscripción asociada al cargo.
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(SaasSubscription::class, 'saas_subscription_id');
    }

    /**
     * Vendedor snapshot al momento de emitir la factura.
     */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(SaasSeller::class, 'seller_id');
    }

    /**
     * Pagos y abonos aplicados a esta factura.
     */
    public function payments(): HasMany
    {
        return $this->hasMany(SaasSubscriptionPayment::class, 'saas_invoice_id');
    }

    /**
     * Indica si la factura está anulada.
     */
    public function isVoided(): bool
    {
        return (string) $this->status === SaasInvoiceStatusEnum::VOIDED->value;
    }

    /**
     * Indica si la factura está pagada totalmente.
     */
    public function isPaid(): bool
    {
        return (string) $this->status === SaasInvoiceStatusEnum::PAID->value;
    }

    /**
     * Indica si la factura fue marcada como pagada por referencia (sin ingreso ni comisión).
     */
    public function isReferencePaid(): bool
    {
        return (bool) $this->is_reference_paid;
    }

    /**
     * Determina el estado derivado según el monto pagado, total y fecha de vencimiento.
     */
    public function resolveStatus(float $paidUsd, float $totalUsd, ?Carbon $referenceDate = null): SaasInvoiceStatusEnum
    {
        if ($this->isVoided()) {
            return SaasInvoiceStatusEnum::VOIDED;
        }

        if ($this->isReferencePaid()) {
            return SaasInvoiceStatusEnum::PAID;
        }

        $balance = round(max(0.0, $totalUsd - $paidUsd), 2);
        if ($balance <= 0.009) {
            return SaasInvoiceStatusEnum::PAID;
        }

        if ($paidUsd > 0.009) {
            return SaasInvoiceStatusEnum::PARTIAL;
        }

        $today = ($referenceDate ? clone $referenceDate : Carbon::today())->startOfDay();
        if ($this->due_date && Carbon::parse($this->due_date)->startOfDay()->lt($today)) {
            return SaasInvoiceStatusEnum::OVERDUE;
        }

        return SaasInvoiceStatusEnum::PENDING;
    }
}
