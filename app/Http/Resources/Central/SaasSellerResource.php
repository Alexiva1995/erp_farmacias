<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Enums\SaasCommissionTypeEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaasSellerResource extends JsonResource
{
    /**
     * Transformar el recurso en un arreglo.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $commissionType = SaasCommissionTypeEnum::tryFrom((string) $this->commission_type)
            ?? SaasCommissionTypeEnum::PERCENTAGE;

        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'commission_type' => $commissionType->value,
            'commission_type_label' => $commissionType->label(),
            'commission_value' => (float) ($this->commission_value ?? 0),
            'monthly_goal_usd' => (float) ($this->monthly_goal_usd ?? 0),
            'is_active' => (bool) $this->is_active,
            'notes' => $this->notes,
            'tenants_count' => $this->whenCounted('tenants', fn () => (int) ($this->tenants_count ?? 0), 0),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
