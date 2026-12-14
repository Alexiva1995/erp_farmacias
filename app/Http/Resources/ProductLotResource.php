<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Services\Products\ProductPermissionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductLotResource extends JsonResource
{
    /**
     * Transforma el lote en un arreglo seguro sin exponer costos ni disparar appends de Product.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $canViewCost = app(ProductPermissionService::class)
            ->hasCapability($request->user(), 'products.view_cost');

        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product_variant_id' => $this->product_variant_id,
            'supplier_id' => $this->supplier_id,
            'lot_number' => $this->lot_number,
            'expiration_date' => $this->expiration_date,
            'quantity' => $this->quantity !== null ? (float) $this->quantity : 0.0,
            'location' => $this->location,
            'status' => $this->status ?? 'available',
            'status_reason' => $this->status_reason,
            'unit_cost' => $this->when($canViewCost, fn () => $this->unit_cost !== null ? (float) $this->unit_cost : null),
            'amount_usd' => $this->when($canViewCost, fn () => $this->amount_usd !== null ? (float) $this->amount_usd : null),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'product' => $this->whenLoaded('product', function () {
                if (!$this->product) {
                    return null;
                }

                $data = [
                    'id' => $this->product->id,
                    'name' => $this->product->name,
                    'active_ingredient' => $this->product->active_ingredient,
                    'presentation' => $this->product->presentation,
                    'unit_of_measure' => $this->product->unit_of_measure,
                    'photo_url' => $this->product->photo_url,
                    'psychotropic' => (bool) $this->product->psychotropic,
                    'iva' => (bool) $this->product->iva,
                    'is_colombian_origin' => (bool) $this->product->is_colombian_origin,
                    'laboratory_id' => $this->product->laboratory_id,
                    'origin_id' => $this->product->origin_id,
                ];

                if ($this->product->relationLoaded('laboratory')) {
                    $data['laboratory'] = $this->product->laboratory ? [
                        'id' => $this->product->laboratory->id,
                        'name' => $this->product->laboratory->name,
                    ] : null;
                }

                if ($this->product->relationLoaded('origin')) {
                    $data['origin'] = $this->product->origin ? [
                        'id' => $this->product->origin->id,
                        'name' => $this->product->origin->name,
                    ] : null;
                }

                return $data;
            }),
            'supplier' => $this->whenLoaded('supplier', function () {
                return $this->supplier ? [
                    'id' => $this->supplier->id,
                    'name' => $this->supplier->name,
                ] : null;
            }),
            'variant' => $this->whenLoaded('variant', function () {
                return $this->variant ? [
                    'id' => $this->variant->id,
                    'name' => $this->variant->name,
                    'sku' => $this->variant->sku ?? null,
                ] : null;
            }),
        ];
    }
}
