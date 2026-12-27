<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Enums\SaasSellerCommissionConceptEnum;
use App\Enums\SaasSellerCommissionStatusEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaasSellerCommissionResource extends JsonResource
{
    /**
     * Transformar el recurso en un arreglo.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $concept = $this->concept instanceof SaasSellerCommissionConceptEnum
            ? $this->concept
            : (SaasSellerCommissionConceptEnum::tryFrom((string) $this->concept) ?? SaasSellerCommissionConceptEnum::RECURRING);

        $status = $this->status instanceof SaasSellerCommissionStatusEnum
            ? $this->status
            : (SaasSellerCommissionStatusEnum::tryFrom((string) $this->status) ?? SaasSellerCommissionStatusEnum::PENDING);

        return [
            'id' => (int) $this->id,
            'seller_id' => (int) $this->seller_id,
            'tenant_id' => $this->tenant_id,
            'client_name' => $this->client_name ?: ($this->tenant_id ?: 'Cartera SaaS'),
            'saas_invoice_id' => $this->saas_invoice_id ? (int) $this->saas_invoice_id : null,
            'invoice_number' => $this->whenLoaded('invoice', fn () => $this->invoice?->invoice_number),
            'saas_subscription_payment_id' => $this->saas_subscription_payment_id ? (int) $this->saas_subscription_payment_id : null,
            'route_log_id' => $this->route_log_id ? (int) $this->route_log_id : null,
            'milestone_number' => $this->milestone_number !== null ? (int) $this->milestone_number : null,
            'concept' => $concept->value,
            'concept_label' => $concept->label(),
            'concept_color' => $concept->color(),
            'description' => $this->description ?: $concept->label(),
            'period' => $this->period,
            'earned_at' => $this->earned_at?->toIso8601String(),
            'cutoff_date' => $this->cutoff_date?->format('Y-m-d'),
            'base_amount_usd' => round((float) $this->base_amount_usd, 2),
            'rate_percent' => $this->rate_percent !== null ? round((float) $this->rate_percent, 2) : null,
            'commission_usd' => round((float) $this->commission_usd, 2),
            'status' => $status->value,
            'status_label' => $status->label(),
            'status_color' => $status->color(),
            'payout_id' => $this->payout_id ? (int) $this->payout_id : null,
            'payout' => $this->whenLoaded('payout', fn () => $this->payout ? [
                'id' => (int) $this->payout->id,
                'paid_at' => $this->payout->paid_at?->toIso8601String(),
                'payment_method' => $this->payout->payment_method,
                'reference_number' => $this->payout->reference_number,
            ] : null),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
