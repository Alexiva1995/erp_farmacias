<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductGroupAiProposalResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'product_id' => (int) $this->resource['product_id'],
            'barcode' => $this->resource['barcode'] ?? null,
            'product_name' => (string) ($this->resource['product_name'] ?? ''),
            'laboratory_name' => $this->resource['laboratory_name'] ?? null,
            'current_active_ingredient' => $this->resource['current_active_ingredient'] ?? null,
            'proposed_active_ingredient' => $this->resource['proposed_active_ingredient'] ?? null,
            'proposed_group_id' => isset($this->resource['proposed_group_id']) && $this->resource['proposed_group_id'] !== null
                ? (int) $this->resource['proposed_group_id']
                : null,
            'proposed_group_name' => $this->resource['proposed_group_name'] ?? null,
            'suggested_group_name' => $this->resource['suggested_group_name'] ?? null,
            'match_type' => (string) ($this->resource['match_type'] ?? 'none'),
            'confidence' => (string) ($this->resource['confidence'] ?? 'low'),
            'change_request_id' => isset($this->resource['change_request_id']) && $this->resource['change_request_id'] !== null
                ? (int) $this->resource['change_request_id']
                : null,
            'change_request_status' => $this->resource['change_request_status'] ?? null,
            'reason' => $this->resource['reason'] ?? null,
        ];
    }
}
