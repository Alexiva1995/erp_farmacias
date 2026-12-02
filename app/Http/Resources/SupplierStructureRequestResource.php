<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SupplierStructureRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'master_supplier_id' => $this->master_supplier_id ? (int) $this->master_supplier_id : null,
            'supplier_name' => (string) $this->supplier_name,
            'supplier_rif' => $this->supplier_rif,
            'tenant_id' => (string) $this->tenant_id,
            'tenant_name' => $this->tenant_name ?: $this->tenant_id,
            'connection_type' => (string) ($this->connection_type ?? 'file'),
            'format_type' => (string) ($this->format_type ?? 'primary'),
            'current_structure' => is_array($this->current_structure) ? $this->current_structure : [],
            'proposed_structure' => is_array($this->proposed_structure) ? $this->proposed_structure : [],
            'requested_by_name' => $this->requested_by_name,
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : (string) $this->status,
            'reviewed_by_name' => $this->reviewed_by_name,
            'review_notes' => $this->review_notes,
            'reviewed_at' => $this->reviewed_at ? (string) $this->reviewed_at : null,
            'created_at' => $this->created_at ? (string) $this->created_at : null,
        ];
    }
}
