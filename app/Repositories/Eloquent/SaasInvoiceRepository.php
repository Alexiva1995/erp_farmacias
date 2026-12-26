<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\SaasInvoiceRepositoryInterface;
use App\Models\SaasInvoice;
use App\Models\SaasSubscriptionPayment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class SaasInvoiceRepository implements SaasInvoiceRepositoryInterface
{
    /**
     * @inheritDoc
     */
    public function paginate(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = SaasInvoice::query()
            ->select([
                'id',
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
                'created_at',
                'updated_at',
            ])
            ->with([
                'tenant:id,company_name,is_master,seller_id',
                'subscription:id,tenant_id,company_name,plan_code,billing_cycle,status',
                'seller:id,code,name,commission_type,commission_value',
                'payments:id,saas_invoice_id,receipt_number,amount_usd,currency,payment_method,reference_number,proof_path,status,paid_at',
            ]);

        if (!empty($filters['tenant_id'])) {
            $query->where('tenant_id', (string) $filters['tenant_id']);
        }

        if (!empty($filters['saas_subscription_id'])) {
            $query->where('saas_subscription_id', (int) $filters['saas_subscription_id']);
        }

        if (!empty($filters['seller_id']) && $filters['seller_id'] !== 'all') {
            $rawSeller = $filters['seller_id'];
            if ($rawSeller === 'unassigned' || $rawSeller === 'null') {
                $query->whereNull('seller_id');
            } else {
                $query->where('seller_id', (int) $rawSeller);
            }
        }

        if (!empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        } else {
            // Excluir facturas anuladas del listado y conteo por defecto; solo visibles filtrando por 'voided'
            $query->where('status', '!=', \App\Enums\SaasInvoiceStatusEnum::VOIDED->value);
        }

        if (!empty($filters['due_from'])) {
            $query->whereDate('due_date', '>=', (string) $filters['due_from']);
        }

        if (!empty($filters['due_to'])) {
            $query->whereDate('due_date', '<=', (string) $filters['due_to']);
        }

        if (!empty($filters['search'])) {
            $rawSearch = trim((string) $filters['search']);
            $term = '%' . $rawSearch . '%';
            $numericId = ltrim($rawSearch, '#');
            $numericId = ctype_digit($numericId) ? (int) $numericId : null;

            $query->where(function ($q) use ($term, $numericId) {
                $q->where('invoice_number', 'like', $term)
                    ->orWhere('tenant_id', 'like', $term)
                    ->orWhere('seller_name', 'like', $term)
                    ->orWhereHas('subscription', function ($sq) use ($term) {
                        $sq->where('company_name', 'like', $term);
                    });

                if ($numericId !== null && $numericId > 0) {
                    $q->orWhere('id', $numericId);
                }
            });
        }

        return $query->orderBy('due_date', 'desc')->orderBy('id', 'desc')->paginate($perPage);
    }

    /**
     * @inheritDoc
     */
    public function findById(int $id): ?SaasInvoice
    {
        return SaasInvoice::query()
            ->with([
                'tenant:id,company_name,is_master,seller_id',
                'subscription:id,tenant_id,company_name,plan_code,billing_cycle,status,price_agreed_usd,current_period_ends_at,grace_period_ends_at',
                'seller:id,code,name,commission_type,commission_value',
                'payments' => fn ($q) => $q->orderBy('paid_at', 'desc')->orderBy('id', 'desc'),
            ])
            ->find($id);
    }

    /**
     * @inheritDoc
     */
    public function create(array $data): SaasInvoice
    {
        return SaasInvoice::create($data);
    }

    /**
     * @inheritDoc
     */
    public function update(SaasInvoice $invoice, array $data): SaasInvoice
    {
        $invoice->update($data);

        return $invoice->fresh([
            'tenant:id,company_name,is_master,seller_id',
            'subscription:id,tenant_id,company_name,plan_code,billing_cycle,status',
            'seller:id,code,name,commission_type,commission_value',
            'payments' => fn ($q) => $q->orderBy('paid_at', 'desc')->orderBy('id', 'desc'),
        ]);
    }

    /**
     * @inheritDoc
     */
    public function createPayment(array $data): SaasSubscriptionPayment
    {
        return SaasSubscriptionPayment::create($data);
    }

    /**
     * @inheritDoc
     */
    public function paginatePayments(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = SaasSubscriptionPayment::query()
            ->select([
                'id',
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
                'created_at',
            ])
            ->with([
                'subscription:id,tenant_id,company_name,license_key,seller_id,seller_name',
                'invoice:id,invoice_number,seller_id,seller_name,total_usd,paid_usd,balance_usd,status',
            ]);

        if (!empty($filters['tenant_id'])) {
            $query->where('tenant_id', (string) $filters['tenant_id']);
        }

        if (!empty($filters['saas_invoice_id'])) {
            $query->where('saas_invoice_id', (int) $filters['saas_invoice_id']);
        }

        if (!empty($filters['saas_subscription_id'])) {
            $query->where('saas_subscription_id', (int) $filters['saas_subscription_id']);
        }

        if (!empty($filters['seller_id']) && $filters['seller_id'] !== 'all') {
            $rawSeller = $filters['seller_id'];
            if ($rawSeller === 'unassigned' || $rawSeller === 'null') {
                $query->where(function ($q) {
                    $q->whereHas('invoice', fn ($iq) => $iq->whereNull('seller_id'))
                        ->orWhere(function ($sq) {
                            $sq->whereNull('saas_invoice_id')
                                ->whereHas('subscription', fn ($subQ) => $subQ->whereNull('seller_id'));
                        });
                });
            } else {
                $sellerId = (int) $rawSeller;
                $query->where(function ($q) use ($sellerId) {
                    $q->whereHas('invoice', fn ($iq) => $iq->where('seller_id', $sellerId))
                        ->orWhere(function ($sq) use ($sellerId) {
                            $sq->whereNull('saas_invoice_id')
                                ->whereHas('subscription', fn ($subQ) => $subQ->where('seller_id', $sellerId));
                        });
                });
            }
        }

        // Excluir pagos vinculados a facturas anuladas
        $query->where(static function ($q): void {
            $q->whereNull('saas_invoice_id')
                ->orWhereHas('invoice', static fn ($iq) => $iq->where('status', '!=', \App\Enums\SaasInvoiceStatusEnum::VOIDED->value));
        });

        if (!empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        if (!empty($filters['paid_from'])) {
            $query->whereDate('paid_at', '>=', (string) $filters['paid_from']);
        }

        if (!empty($filters['paid_to'])) {
            $query->whereDate('paid_at', '<=', (string) $filters['paid_to']);
        }

        if (!empty($filters['search'])) {
            $term = '%' . trim((string) $filters['search']) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('receipt_number', 'like', $term)
                    ->orWhere('reference_number', 'like', $term)
                    ->orWhere('tenant_id', 'like', $term)
                    ->orWhereHas('invoice', fn ($iq) => $iq->where('invoice_number', 'like', $term))
                    ->orWhereHas('subscription', fn ($sq) => $sq->where('company_name', 'like', $term));
            });
        }

        return $query->orderBy('paid_at', 'desc')->orderBy('id', 'desc')->paginate($perPage);
    }
}
