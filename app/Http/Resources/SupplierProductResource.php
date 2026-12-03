<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SupplierProductResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'cod_supplier' => $this->cod_supplier ?? null,
            'name' => $this->name,
            'photo_url' => $this->photo_url ?? $this->product?->photo_url ?? null,
            'active_ingredient' => $this->active_ingredient ?? null,
            'laboratory_name' => $this->laboratory_name ?? $this->laboratory ?? 'N/A',
            'unit_cost' => $this->unit_cost_usd ?? $this->unit_cost_bs ?? $this->unit_cost ?? 0,
            'unit_cost_usd' => (float) ($this->unit_cost_usd ?? 0),
            'final_cost_bs' => $this->final_cost_usd ?? $this->final_cost_bs ?? $this->unit_cost_with_discount ?? $this->unit_cost ?? 0,
            'final_cost_usd' => (float) (($this->final_cost_usd ?? $this->unit_cost_usd_with_discount ?? 0) > 0 ? ($this->final_cost_usd ?? $this->unit_cost_usd_with_discount) : ($this->unit_cost_usd ?? 0)),
            'our_cost_usd' => (float) ($this->our_unit_cost_usd ?? $this->product?->unit_cost ?? 0),
            'supplier_id' => $this->supplier_id ?? null,
            'supplier_name' => $this->supplier_name ?? $this->supplier?->name ?? 'N/A',
            'supplier_logo' => $this->supplier_logo ?? $this->supplier?->logo_url ?? null,
            'barcode' => $this->barcode ?? $this->barcode_match ?? null,
            'barcode_match' => $this->barcode_match ?? null,
            'expiration' => $this->expiration ?? null,
            'credit_days' => isset($this->credit_days) && $this->credit_days !== null ? (int) $this->credit_days : null,
            'discount_percentage' => (float) ($this->discount_percentage ?? 0),
            'supplier_stock' => (int) ($this->supplier_stock ?? $this->quantity ?? 0),
            'own_stock' => (int) ($this->own_stock ?? 0),
            'in_transit' => (int) ($this->in_transit ?? 0),
            'consolidated_stock' => (int) ($this->consolidated_stock ?? 0),
            'is_psychotropic' => (bool) ($this->is_psychotropic ?? false),
            'is_outlier_price' => (bool) ($this->is_outlier_price ?? false),
            'sales_average' => (float) ($this->sales_average ?? 0),
            'coverage_days' => isset($this->coverage_days) ? (int) $this->coverage_days : null,
            'has_expiring_lots' => (bool) ($this->has_expiring_lots ?? false),
            'group_id' => $this->group_id ?? null,
            'alternative_offers' => $this->alternative_offers ?? [],
            'market_signals' => $this->market_signals ?? [],
            'is_active' => (bool) ($this->is_active ?? true),
        ];
    }
}
