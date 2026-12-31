<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\MasterChangeRequestStatusEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MasterProductChangeRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = $this->status instanceof MasterChangeRequestStatusEnum
            ? $this->status
            : MasterChangeRequestStatusEnum::tryFrom((string) $this->status);

        return [
            'id' => (int) $this->id,
            'tenant_id' => $this->tenant_id,
            'master_product_id' => $this->master_product_id !== null ? (int) $this->master_product_id : null,
            'tenant_product_id' => $this->tenant_product_id !== null ? (int) $this->tenant_product_id : null,
            'barcode' => $this->barcode,
            'previous_values' => $this->previous_values ?? [],
            'proposed_changes' => $this->proposed_changes ?? [],
            'laboratory_labels' => $this->getAttribute('laboratory_labels') ?? [],
            'group_labels' => $this->getAttribute('group_labels') ?? [],
            'origin_labels' => $this->getAttribute('origin_labels') ?? [],
            'current_product' => $this->getAttribute('current_product'),
            'suggested_group_id' => $this->getAttribute('suggested_group_id') !== null ? (int) $this->getAttribute('suggested_group_id') : null,
            'suggested_group_name' => $this->getAttribute('suggested_group_name'),
            'suggested_group_match_type' => $this->getAttribute('suggested_group_match_type') ?? 'none',
            'reason' => $this->reason,
            'status' => $statusEnum?->value ?? (string) $this->status,
            'status_label' => $statusEnum?->label() ?? (string) $this->status,
            'status_color' => $statusEnum?->color() ?? 'default',
            'requested_by_user_id' => $this->requested_by_user_id !== null ? (int) $this->requested_by_user_id : null,
            'requested_by_name' => $this->requested_by_name,
            'reviewed_by_user_id' => $this->reviewed_by_user_id !== null ? (int) $this->reviewed_by_user_id : null,
            'reviewed_by_name' => $this->reviewed_by_name,
            'review_notes' => $this->review_notes,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
