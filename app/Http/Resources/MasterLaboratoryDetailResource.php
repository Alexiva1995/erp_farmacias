<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MasterLaboratoryDetailResource extends JsonResource
{
    /**
     * Transforma el detalle completo de un laboratorio en el Catálogo Maestro.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = is_array($this->resource) ? $this->resource : (array) $this->resource;

        return [
            'laboratory' => $data['laboratory'] ?? null,
            'summary' => [
                'products_count' => (int) ($data['summary']['products_count'] ?? 0),
                'branches_count' => (int) ($data['summary']['branches_count'] ?? 0),
                'branches_total_stock' => round((float) ($data['summary']['branches_total_stock'] ?? 0), 2),
                'suppliers_count' => (int) ($data['summary']['suppliers_count'] ?? 0),
                'supplier_offers_count' => (int) ($data['summary']['supplier_offers_count'] ?? 0),
            ],
            'branches' => array_values($data['branches'] ?? []),
            'suppliers' => array_values($data['suppliers'] ?? []),
            'direct_supplier_links' => array_values($data['direct_supplier_links'] ?? []),
            'products' => $data['products'] ?? [
                'data' => [],
                'total' => 0,
                'current_page' => 1,
                'per_page' => 15,
            ],
        ];
    }
}
