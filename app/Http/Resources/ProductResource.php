<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $canViewCost = app(\App\Services\Products\ProductPermissionService::class)
            ->hasCapability($request->user(), 'products.view_cost');
        $canViewPrice = app(\App\Services\Products\ProductPermissionService::class)
            ->hasCapability($request->user(), 'products.view_price');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'active_ingredient' => $this->active_ingredient,
            'laboratory_id' => $this->laboratory_id,
            'category_id' => $this->category_id,
            'origin_id' => $this->origin_id,
            'group_id' => $this->group_id,
            'barcode' => $this->barcode,
            'unit_cost' => $this->when($canViewCost, fn () => $this->unit_cost),
            'purchase_cost' => $canViewCost ? ($this->purchase_cost !== null ? (float) $this->purchase_cost : null) : null,
            'purchase_unit_name' => $this->purchase_unit_name,
            'pack_unit_name' => $this->pack_unit_name,
            'units_per_inner_pack' => $this->units_per_inner_pack !== null ? (float) $this->units_per_inner_pack : null,
            'supplier_id' => $this->supplier_id ?? null,
            'supplier_ids' => $this->whenLoaded('productSuppliers', function () {
                return $this->productSuppliers->pluck('supplier_id')->map(fn ($id) => (int) $id)->values()->all();
            }, []),
            'sale_price' => $canViewPrice ? $this->sale_price : null,
            'designated_price' => $canViewPrice ? ($this->designated_price !== null ? (float) $this->designated_price : null) : null,
            'designated_price_cop' => $canViewPrice ? ($this->designated_price_cop !== null ? (float) $this->designated_price_cop : null) : null,
            'price_cop' => $canViewPrice ? (float) $this->price_cop : null,
            'price_bs' => $canViewPrice ? (float) $this->price_bs : null,
            'iva' => $this->iva,
            'is_colombian_origin' => (bool) $this->is_colombian_origin,
            'psychotropic' => (bool) $this->psychotropic,
            'is_novaventa' => (bool) $this->is_novaventa,
            'is_scarce' => (bool) $this->is_scarce,
            'is_unified_group' => (bool) $this->is_unified_group,
            'is_favorite' => (bool) $this->is_favorite,
            'is_chronic' => (bool) $this->is_chronic,
            'treatment_duration_days' => (int) ($this->treatment_duration_days ?? 30),
            'requires_cold_chain' => (bool) $this->requires_cold_chain,
            'exclude_from_promotions' => (bool) $this->exclude_from_promotions,
            'min_stock' => $this->min_stock !== null ? (float) $this->min_stock : null,
            'max_stock' => $this->max_stock !== null ? (float) $this->max_stock : null,
            'reorder_point' => $this->reorder_point !== null ? (float) $this->reorder_point : null,
            'allow_fractional_sale' => (bool) $this->allow_fractional_sale,
            'fraction_unit_name' => $this->fraction_unit_name,
            'fractions_per_box' => $this->fractions_per_box !== null ? (int) $this->fractions_per_box : null,
            'fraction_sale_price' => $canViewPrice ? ($this->fraction_sale_price !== null ? (float) $this->fraction_sale_price : null) : null,
            'is_active' => $this->is_active !== 0 && $this->is_active !== false,
            'no_pvp' => (bool) $this->no_pvp,
            'presentation' => $this->presentation,
            'unit_of_measure' => $this->unit_of_measure,
            'stock_calculado' => $this->stock_calculado ?? 0,
            'blocked_stock' => $this->when(
                array_key_exists('blocked_stock', $this->resource->getAttributes()),
                fn () => (float) $this->blocked_stock
            ),
            'lots_count' => $this->when(
                array_key_exists('lots_count', $this->resource->getAttributes()),
                fn () => (int) $this->lots_count
            ),
            'ultima_fecha_vencimiento' => $this->formatPlainDate($this->ultima_fecha_vencimiento),
            'lot_locations' => $this->whenLoaded('lots', fn () => $this->lot_locations, []),
            'photo_url' => $this->photo_url ?? $this->master_photo_url ?? null,
            'active_branches' => $this->active_branches ?? [],
            'supplier_offers' => $this->supplier_offers ?? [],
            'category' => $this->whenLoaded('category', function () {
                return $this->category ? [
                    'id' => $this->category->id,
                    'name' => $this->category->name,
                ] : null;
            }),
            'laboratory' => $this->whenLoaded('laboratory', function () {
                return $this->laboratory ? [
                    'id' => $this->laboratory->id,
                    'name' => $this->laboratory->name,
                ] : null;
            }),
            'origin' => $this->whenLoaded('origin', function () {
                return $this->origin ? [
                    'id' => $this->origin->id,
                    'name' => $this->origin->name,
                ] : null;
            }),
            'group' => $this->whenLoaded('group', function () {
                return $this->group ? [
                    'id' => $this->group->id,
                    'name' => $this->group->name,
                ] : null;
            }),
            'profitability' => $this->whenLoaded('profitability', function () use ($canViewCost) {
                if (!$canViewCost) {
                    return null;
                }
                return $this->profitability ? [
                    'id' => $this->profitability->id,
                    'product_id' => $this->profitability->product_id,
                    'profitability_percentage' => $this->profitability->profitability_percentage,
                    'is_locked' => $this->profitability->is_locked,
                ] : null;
            }),
            'lots' => $this->whenLoaded('lots', function () {
                return $this->lots->map(function ($lot) {
                    return [
                        'id' => $lot->id,
                        'product_id' => $lot->product_id,
                        'lot_number' => $lot->lot_number,
                        'expiration_date' => $this->formatPlainDate($lot->expiration_date),
                        'quantity' => $lot->quantity,
                        'location' => $lot->location,
                        'status' => $lot->status ?? 'available',
                        'status_reason' => $lot->status_reason,
                    ];
                });
            }),
            'variants' => $this->whenLoaded('variants', function () {
                return $this->variants->map(function ($variant) {
                    return [
                        'id' => $variant->id,
                        'product_id' => $variant->product_id,
                        'sku' => $variant->sku,
                        'barcode' => $variant->barcode,
                        'attribute_type' => $variant->attribute_type,
                        'attribute_value' => $variant->attribute_value,
                        'color_hex' => $variant->color_hex,
                        'photo_url' => $variant->photo_url,
                        'image_url' => $variant->image_url ?? $variant->photo_url,
                        'price_modifier' => (float) $variant->price_modifier,
                        'stock' => (int) $variant->stock,
                        'is_active' => $variant->is_active ?? true,
                    ];
                });
            }),
            'alternate_barcodes' => $this->whenLoaded('barcodes', function () {
                return $this->barcodes->map(function ($item) {
                    return [
                        'id' => $item->id,
                        'barcode' => $item->barcode,
                        'label' => $item->label,
                    ];
                })->values();
            }),
        ];
    }

    /**
     * Normaliza fechas a formato plano Y-m-d para evitar desfases horarios UTC en el frontend.
     */
    private function formatPlainDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $stringValue = trim((string) $value);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $stringValue, $matches)) {
            return $matches[1];
        }

        return $stringValue;
    }
}
