<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaasSellerPayoutResource extends JsonResource
{
    /**
     * Transformar el recurso en un arreglo.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'seller_id' => $this->seller_id,
            'seller_name' => $this->whenLoaded('seller', fn () => $this->seller?->name),
            'seller_code' => $this->whenLoaded('seller', fn () => $this->seller?->code),
            'period_from' => $this->period_from?->format('Y-m-d'),
            'period_to' => $this->period_to?->format('Y-m-d'),
            'first_month_usd' => (float) $this->first_month_usd,
            'recurring_usd' => (float) $this->recurring_usd,
            'bonuses_usd' => (float) $this->bonuses_usd,
            'total_usd' => (float) $this->total_usd,
            'payment_method' => $this->payment_method,
            'reference_number' => $this->reference_number,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'expense_id' => $this->expense_id,
            'transaction_id' => $this->transaction_id,
            'notes' => $this->notes,
            'paid_by' => $this->paid_by,
            'commissions_count' => $this->whenCounted('commissions', fn () => (int) ($this->commissions_count ?? 0), 0),
            'commissions' => SaasSellerCommissionResource::collection($this->whenLoaded('commissions')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
