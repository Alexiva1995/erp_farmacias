<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaasSellerAssignmentResource extends JsonResource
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
            'tenant_id' => $this->tenant_id,
            'tenant' => $this->whenLoaded('tenant', fn () => $this->tenant ? [
                'id' => $this->tenant->id,
                'company_name' => $this->tenant->company_name ?? $this->tenant->id,
                'vertical' => $this->tenant->vertical,
            ] : null),
            'previous_seller_id' => $this->previous_seller_id,
            'previous_seller' => $this->whenLoaded('previousSeller', fn () => $this->previousSeller ? [
                'id' => $this->previousSeller->id,
                'code' => $this->previousSeller->code,
                'name' => $this->previousSeller->name,
            ] : null),
            'new_seller_id' => $this->new_seller_id,
            'new_seller' => $this->whenLoaded('newSeller', fn () => $this->newSeller ? [
                'id' => $this->newSeller->id,
                'code' => $this->newSeller->code,
                'name' => $this->newSeller->name,
            ] : null),
            'reason' => $this->reason,
            'assigned_by' => $this->assigned_by,
            'assigned_by_name' => $this->assigned_by_name,
            'assigned_at' => $this->assigned_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
