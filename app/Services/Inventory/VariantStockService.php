<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Exceptions\InsufficientStockException;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * Servicio centralizado para gestionar existencias de variantes sobre product_lots
 * manteniendo la regla contable: products.stock = SUM(product_lots.quantity)
 * y product_variants.stock = SUM(product_lots.quantity de esa variante).
 */
class VariantStockService
{
    /**
     * Asigna stock inicial a una variante recién creada mediante su lote inicial y Kardex.
     */
    public function allocateInitialVariantStock(
        Product $product,
        ProductVariant $variant,
        int $quantity,
        ?int $userId = null
    ): ?ProductLot {
        if ($quantity <= 0) {
            return null;
        }

        $stockBefore = (float) $product->lots()->sum('quantity');
        $hasVariantCol = Schema::hasColumn('product_lots', 'product_variant_id');

        $lotData = [
            'product_id' => $product->id,
            'lot_number' => 'LOTE-INICIAL-' . $variant->id,
            'quantity' => $quantity,
            'unit_cost' => $product->unit_cost ?? 0,
            'expiration_date' => now()->addYears(5)->format('Y-m-d'),
            'location' => 'PRINCIPAL',
        ];
        if ($hasVariantCol) {
            $lotData['product_variant_id'] = $variant->id;
        }

        $lot = ProductLot::create($lotData);

        if (!$hasVariantCol) {
            $variant->update(['stock' => $quantity]);
        }

        $movementData = [
            'product_id' => $product->id,
            'product_lot_id' => $lot->id,
            'movement_type' => 'adjustment',
            'quantity' => $quantity,
            'invoice_id' => null,
            'supplier_id' => null,
            'order_id' => null,
            'user_id' => $userId ?? Auth::id(),
            'stock_before' => $stockBefore,
            'stock_after' => $stockBefore + $quantity,
            'movement_date' => now(),
        ];
        if (Schema::hasColumn('inventory_movements', 'product_variant_id')) {
            $movementData['product_variant_id'] = $variant->id;
        }

        InventoryMovement::create($movementData);

        return $lot;
    }

    /**
     * Consume stock en orden FEFO con bloqueo pesimista para un producto o una variante específica.
     *
     * @return array<int, array{lot_id: int, quantity: float}>
     */
    public function consumeStockFefo(
        Product $product,
        ?ProductVariant $variant,
        float $quantity,
        array $context = []
    ): array {
        if ($quantity <= 0) {
            return [];
        }

        $hasVariantCol = Schema::hasColumn('product_lots', 'product_variant_id');
        $today = now()->format('Y-m-d');

        $lotsQuery = ProductLot::where('product_id', $product->id)
            ->where('quantity', '>', 0)
            ->where(function ($sub) use ($today) {
                $sub->whereNull('expiration_date')
                    ->orWhere('expiration_date', '>=', $today);
            });

        if ($variant && $hasVariantCol) {
            $lotsQuery->where('product_variant_id', $variant->id);
        }

        $lots = $lotsQuery
            ->orderByRaw('CASE WHEN expiration_date IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('expiration_date', 'asc')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->get();

        $available = (float) $lots->sum('quantity');
        if ($available < $quantity) {
            $label = $variant
                ? "{$product->name} ({$variant->attribute_value})"
                : $product->name;

            throw new InsufficientStockException(
                $label,
                (int) floor(max(0, $available)),
                (int) ceil($quantity),
                "Stock insuficiente para '{$label}'. Disponible: {$available}."
            );
        }

        $remaining = $quantity;
        $consumptions = [];
        $hasMovementVariantCol = Schema::hasColumn('inventory_movements', 'product_variant_id');
        $movementType = $context['movement_type'] ?? 'sale';

        foreach ($lots as $lot) {
            if ($remaining <= 0) {
                break;
            }

            $take = min((float) $lot->quantity, $remaining);
            $stockBeforeGlobal = (float) ProductLot::where('product_id', $product->id)->sum('quantity');

            $lot->quantity = round((float) $lot->quantity - $take, 4);
            $lot->save();

            $stockAfterGlobal = round($stockBeforeGlobal - $take, 4);

            if (!empty($context['create_movement'] ?? true)) {
                $movementData = [
                    'product_id' => $product->id,
                    'product_lot_id' => $lot->id,
                    'movement_type' => $movementType,
                    'quantity' => -$take,
                    'invoice_id' => $context['invoice_id'] ?? null,
                    'supplier_id' => $context['supplier_id'] ?? null,
                    'order_id' => $context['order_id'] ?? null,
                    'user_id' => $context['user_id'] ?? Auth::id(),
                    'stock_before' => $stockBeforeGlobal,
                    'stock_after' => $stockAfterGlobal,
                    'movement_date' => now(),
                ];
                if ($hasMovementVariantCol) {
                    $movementData['product_variant_id'] = $variant?->id;
                }
                InventoryMovement::create($movementData);
            }

            $consumptions[] = [
                'lot_id' => $lot->id,
                'quantity' => $take,
            ];

            $remaining = round($remaining - $take, 4);
        }

        return $consumptions;
    }

    /**
     * Reintegra existencias al lote correspondiente (por cancelación o devolución).
     */
    public function restoreStock(
        Product $product,
        ?ProductVariant $variant,
        float $quantity,
        array $context = []
    ): ?ProductLot {
        if ($quantity <= 0) {
            return null;
        }

        $hasVariantCol = Schema::hasColumn('product_lots', 'product_variant_id');
        $targetLot = null;

        if (!empty($context['product_lot_id'])) {
            $targetLot = ProductLot::where('id', $context['product_lot_id'])
                ->where('product_id', $product->id)
                ->when($variant && $hasVariantCol, fn ($q) => $q->where('product_variant_id', $variant->id))
                ->first();
        }

        if (!$targetLot) {
            $targetLot = ProductLot::where('product_id', $product->id)
                ->when($variant && $hasVariantCol, fn ($q) => $q->where('product_variant_id', $variant->id))
                ->where(function ($q) {
                    $q->whereNull('expiration_date')
                        ->orWhere('expiration_date', '>', now());
                })
                ->orderBy('expiration_date', 'asc')
                ->orderBy('id', 'asc')
                ->first()
                ?? ProductLot::where('product_id', $product->id)
                    ->when($variant && $hasVariantCol, fn ($q) => $q->where('product_variant_id', $variant->id))
                    ->orderBy('id', 'desc')
                    ->first();
        }

        if (!$targetLot) {
            $lotData = [
                'product_id' => $product->id,
                'lot_number' => $variant ? ('LOT-RETURN-' . $product->id . '-V' . $variant->id) : ('LOT-RETURN-' . $product->id),
                'quantity' => 0,
                'expiration_date' => now()->addYears(2)->format('Y-m-d'),
                'unit_cost' => $product->unit_cost ?? 0,
            ];
            if ($hasVariantCol && $variant) {
                $lotData['product_variant_id'] = $variant->id;
            }
            $targetLot = ProductLot::create($lotData);
        }

        $stockBefore = (float) ProductLot::where('product_id', $product->id)->sum('quantity');

        $targetLot->quantity = round((float) $targetLot->quantity + $quantity, 4);
        $targetLot->save();

        $stockAfter = round($stockBefore + $quantity, 4);

        if (!empty($context['create_movement'] ?? true)) {
            $movementData = [
                'product_id' => $product->id,
                'product_lot_id' => $targetLot->id,
                'movement_type' => $context['movement_type'] ?? 'return',
                'quantity' => $quantity,
                'invoice_id' => $context['invoice_id'] ?? null,
                'supplier_id' => $context['supplier_id'] ?? null,
                'order_id' => $context['order_id'] ?? null,
                'user_id' => $context['user_id'] ?? Auth::id(),
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'movement_date' => now(),
            ];
            if (Schema::hasColumn('inventory_movements', 'product_variant_id')) {
                $movementData['product_variant_id'] = $variant?->id;
            }
            InventoryMovement::create($movementData);
        }

        return $targetLot;
    }

    /**
     * Recalcula el stock de una variante a partir de sus lotes activos.
     */
    public function syncVariantStockFromLots(int $variantId): int
    {
        if (!Schema::hasColumn('product_lots', 'product_variant_id')) {
            return (int) (ProductVariant::where('id', $variantId)->value('stock') ?? 0);
        }

        $stock = (int) round((float) ProductLot::where('product_variant_id', $variantId)
            ->where('quantity', '>', 0)
            ->sum('quantity'));

        ProductVariant::where('id', $variantId)->update(['stock' => max(0, $stock)]);

        return max(0, $stock);
    }
}
