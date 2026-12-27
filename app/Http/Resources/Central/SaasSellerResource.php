<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Enums\SaasCommissionTypeEnum;
use App\Models\User;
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

        $accessUser = null;
        if ($this->user_id !== null) {
            if ($this->resource->getAttribute('access_user_summary') !== null) {
                $accessUser = $this->resource->getAttribute('access_user_summary');
            } else {
                $user = User::query()
                    ->select(['id', 'username', 'email', 'role_id', 'is_active'])
                    ->find($this->user_id);

                if ($user) {
                    $accessUser = [
                        'id' => (int) $user->id,
                        'username' => (string) $user->username,
                        'email' => $user->email,
                        'role_id' => (int) $user->role_id,
                        'is_active' => (bool) $user->is_active,
                    ];
                }
            }
        }

        $generatedPassword = $this->resource->getAttribute('generated_access_password');

        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'document_number' => $this->document_number,
            'email' => $this->email,
            'phone' => $this->phone,
            'user_id' => $this->user_id !== null ? (int) $this->user_id : null,
            'access_enabled' => (bool) ($this->access_enabled ?? false),
            'access_user' => $accessUser,
            'commission_type' => $commissionType->value,
            'commission_type_label' => $commissionType->label(),
            'commission_value' => (float) ($this->commission_value ?? 0),
            'has_custom_compensation' => !empty($this->compensation_rules),
            'compensation_rules' => $this->compensation_rules,
            'monthly_goal_usd' => (float) ($this->monthly_goal_usd ?? 0),
            'pending_commissions_usd' => round((float) ($this->resource->getAttribute('pending_commissions_usd') ?? 0), 2),
            'is_active' => (bool) $this->is_active,
            'notes' => $this->notes,
            'tenants_count' => $this->whenCounted('tenants', fn () => (int) ($this->tenants_count ?? 0), 0),
            'generated_password' => $this->when($generatedPassword !== null, $generatedPassword),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
