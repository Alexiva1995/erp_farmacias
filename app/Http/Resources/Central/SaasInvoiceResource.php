<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Enums\SaasInvoiceStatusEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaasInvoiceResource extends JsonResource
{
    /**
     * Transformar el recurso en un arreglo.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = SaasInvoiceStatusEnum::tryFrom((string) $this->status) ?? SaasInvoiceStatusEnum::PENDING;
        $isReferencePaid = (bool) ($this->is_reference_paid ?? false);
        $displayNumber = '#' . str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);

        return [
            'id' => $this->id,
            'display_number' => $displayNumber,
            'invoice_number' => $this->invoice_number,
            'tenant_id' => $this->tenant_id,
            'saas_subscription_id' => $this->saas_subscription_id,
            'company_name' => $this->whenLoaded('subscription', fn () => $this->subscription?->company_name)
                ?? $this->whenLoaded('tenant', fn () => $this->tenant?->company_name),
            'plan_code' => $this->whenLoaded('subscription', fn () => $this->subscription?->plan_code),
            'billing_cycle' => $this->whenLoaded('subscription', fn () => $this->subscription?->billing_cycle),
            'seller_id' => $this->seller_id,
            'seller_name' => $this->seller_name ?? $this->whenLoaded('seller', fn () => $this->seller?->name),
            'seller' => $this->whenLoaded('seller', fn () => $this->seller ? [
                'id' => $this->seller->id,
                'code' => $this->seller->code,
                'name' => $this->seller->name,
                'commission_type' => $this->seller->commission_type,
                'commission_value' => (float) $this->seller->commission_value,
            ] : null),
            'period_start' => $this->period_start?->format('Y-m-d'),
            'period_end' => $this->period_end?->format('Y-m-d'),
            'due_date' => $this->due_date?->format('Y-m-d'),
            'subtotal_usd' => (float) $this->subtotal_usd,
            'discount_usd' => (float) $this->discount_usd,
            'total_usd' => (float) $this->total_usd,
            'paid_usd' => (float) $this->paid_usd,
            'balance_usd' => (float) $this->balance_usd,
            'status' => $statusEnum->value,
            'status_label' => $isReferencePaid ? 'Pagada (Ref.)' : $statusEnum->label(),
            'status_color' => $statusEnum->color(),
            'is_reference_paid' => $isReferencePaid,
            'reference_paid_at' => $this->reference_paid_at?->toIso8601String(),
            'reference_paid_by' => $this->reference_paid_by,
            'reference_paid_reason' => $this->reference_paid_reason,
            'notes' => $this->notes,
            'void_reason' => $this->void_reason,
            'voided_at' => $this->voided_at?->toIso8601String(),
            'issued_by' => $this->issued_by,
            'voided_by' => $this->voided_by,
            'payments' => SaasSubscriptionPaymentResource::collection($this->whenLoaded('payments')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
