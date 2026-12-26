<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MasterLaboratoryResource extends JsonResource
{
    /**
     * Transforma un laboratorio maestro con sus resúmenes de farmacias y proveedores.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'name' => (string) $this->name,
            'group_id' => $this->group_id ? (int) $this->group_id : null,
            'group' => $this->group_id && isset($this->group_name) ? [
                'id' => (int) $this->group_id,
                'name' => (string) $this->group_name,
            ] : null,
            'products_count' => (int) ($this->products_count ?? 0),
            'branches_count' => (int) ($this->branches_count ?? 0),
            'branches_total_stock' => round((float) ($this->branches_total_stock ?? 0), 2),
            'branches' => array_values($this->branches ?? []),
            'suppliers_count' => (int) ($this->suppliers_count ?? 0),
            'supplier_offers_count' => (int) ($this->supplier_offers_count ?? 0),
            'suppliers' => array_values($this->suppliers ?? []),
            'created_at' => $this->created_at ?? null,
            'updated_at' => $this->updated_at ?? null,
        ];
    }
}
