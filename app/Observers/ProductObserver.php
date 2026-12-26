<?php

namespace App\Observers;

use App\Models\Product;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\ReturnEntry;
use App\Exceptions\InsufficientStockException;
use Illuminate\Support\Facades\Auth;

class ProductObserver
{
    /**
     * Handle the Product "updated" event.
     * Gestiona alertas de stockouts, sincronización de lote único y actualización de recetas.
     */
    public function updated(Product $product): void
    {
        if (
            $product->wasChanged('unit_cost')
            || $product->wasChanged('cost_price')
            || $product->wasChanged('presentation')
            || $product->isDirty('unit_cost')
            || $product->isDirty('cost_price')
            || $product->isDirty('presentation')
        ) {
            try {
                if (\Illuminate\Support\Facades\Schema::hasTable('dish_ingredients')) {
                    $isIngredient = \Illuminate\Support\Facades\DB::table('dish_ingredients')
                        ->where('product_id', $product->id)
                        ->exists();

                    if ($isIngredient) {
                        app(\App\Contracts\Dish::class)->syncCostsAndFlagUnprofitableDishes();
                    }
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('No se pudo sincronizar costos de recetas tras actualizar producto: ' . $e->getMessage());
            }
        }

        if ($product->isDirty('stock')) {
            $newStock = (float) ($product->stock ?? 0);
            $oldStock = (float) ($product->getOriginal('stock') ?? 0);
            \App\Services\Inventory\StockoutService::syncStockout($product, $newStock);

            if ($newStock == 0 && $oldStock > 0) {
                self::notifyStockoutToTelegram($product);
            }

            $enableLots = \App\Models\GeneralSetting::first()?->enable_lots ?? true;
            if (!$enableLots) {
                $uniqueLot = $product->lots()->first();
                if (!$uniqueLot) {
                    \App\Models\ProductLot::create([
                        'product_id' => $product->id,
                        'lot_number' => 'LOTE-UNICO',
                        'quantity' => $newStock,
                        'expiration_date' => '2050-12-31',
                        'unit_cost' => $product->unit_cost ?? 0,
                        'location' => 'PRINCIPAL',
                    ]);
                } else {
                    $uniqueLot->update(['quantity' => $newStock]);
                }
            }
        }
    }

    /**
     * Manejar movimientos de órdenes (ventas).
     * La única fuente de verdad es SUM(product_lots.quantity).
     * Product.stock se sincroniza desde los lotes; si el resultado fuera negativo, se lanza InsufficientStockException.
     */
    public static function handleOrderMovement(Order $order): void
    {
        if (InventoryMovement::where('order_id', $order->id)->exists()) {
            return;
        }

        foreach ($order->details as $detail) {
            $product = $detail->product;
            if (!$product) {
                continue;
            }
            $lotsSum = (float) $product->lots()->sum('quantity');
            $stockAfter = $lotsSum;
            $stockBefore = $lotsSum + (float) $detail->quantity;

            if ($stockAfter < 0) {
                throw new InsufficientStockException(
                    $product->name ?? 'Producto',
                    max(0, $lotsSum),
                    (int) $detail->quantity,
                    "Inconsistencia de inventario: la suma de lotes para '{$product->name}' es negativa ({$lotsSum})."
                );
            }

            Product::withoutEvents(function () use ($product, $stockAfter) {
                $product->update(['stock' => $stockAfter]);
            });

            \App\Services\Inventory\StockoutService::syncStockout($product, $stockAfter);

            if ($stockAfter == 0 && $stockBefore > 0) {
                self::notifyStockoutToTelegram($product);
            }

            $movementData = [
                'product_id' => $product->id,
                'product_lot_id' => $detail->product_lot_id ?? null,
                'movement_type' => 'sale',
                'quantity' => -$detail->quantity,
                'invoice_id' => null,
                'supplier_id' => null,
                'order_id' => $order->id,
                'user_id' => $order->seller_id,
                'stock_before' => $stockBefore,
                'stock_after' => $stockAfter,
                'movement_date' => now(),
            ];
            if (\Illuminate\Support\Facades\Schema::hasColumn('inventory_movements', 'product_variant_id')) {
                $movementData['product_variant_id'] = $detail->product_variant_id ?? null;
            }
            InventoryMovement::create($movementData);
        }
    }

    /**
     * Manejar movimientos de facturas (compras).
     * Se llama únicamente desde InvoiceActionService::approveInvoice (cuando la factura
     * pasa de 'cargada' a 'ordenada para pago'). No se debe llamar al cargar la factura
     * ni al archivarla (ordered).
     */
    public static function handleInvoiceMovement(Invoice $invoice): void
    {
        foreach ($invoice->details as $detail) {
            self::handleInvoiceDetailMovement($invoice, $detail);
        }
    }

    /**
     * Manejar movimiento de inventario para un renglón individual de factura.
     */
    public static function handleInvoiceDetailMovement(Invoice $invoice, InvoiceDetail $detail, ?int $productLotId = null): void
    {
        // Obtener la instancia fresca del producto desde la base de datos
        $product = Product::find($detail->product_id);
        if (!$product) {
            return;
        }

        if (!$product->relationLoaded('profitability')) {
            $product->load('profitability');
        }

        $stockAfter = (float) $product->lots()->sum('quantity');
        $stockBefore = $stockAfter - (float) $detail->quantity;

        // Calcular costo promedio ponderado usando products.unit_cost como fuente de verdad
        $currentUnitCost = (float) ($product->unit_cost ?? 0);
        $rate = $invoice->exchange_rate > 0 ? (float) $invoice->exchange_rate : 1.0;
        $incomingUnitCost = (float) $detail->unit_cost;

        // Convertir a base (USD) si la factura no está en USD
        if ($invoice->currency !== 'USD') {
            $incomingUnitCost = $incomingUnitCost / $rate;
        }

        // Calcular nuevo costo promedio
        // (StockActual * CostoActual) + (CantidadEntrante * CostoEntrante) / StockTotal
        $totalValueBefore = $stockBefore * $currentUnitCost;
        $totalValueIncoming = (float) $detail->quantity * $incomingUnitCost;
        $newUnitCost = 0.0;

        if ($stockAfter > 0) {
            $newUnitCost = ($totalValueBefore + $totalValueIncoming) / $stockAfter;
        } else {
            $newUnitCost = $incomingUnitCost; // Safe fallback
        }

        // Capturar valores previos de costo y P.V.P. antes de actualizar sin eventos
        $oldUnitCost = $product->unit_cost !== null ? round((float) $product->unit_cost, 4) : null;
        $oldSalePrice = $product->sale_price !== null ? round((float) $product->sale_price, 4) : null;

        // Calcular precio de venta usando el motor unificado de rentabilidad (simple/compuesto + categoría + bloqueo)
        $newSalePrice = app(\App\Services\ProfitabilityServices::class)
            ->calculateSalePriceForProduct($product, $newUnitCost);

        // Evitar doble registro de historial entre el evento updated del modelo y el registro explícito de compra
        $product->skipPriceHistory = true;
        try {
            Product::withoutEvents(function () use ($product, $stockAfter, $newUnitCost, $newSalePrice) {
                $product->update([
                    'stock' => $stockAfter,
                    'unit_cost' => $newUnitCost,
                    'sale_price' => $newSalePrice,
                ]);
            });
        } finally {
            $product->skipPriceHistory = false;
        }

        // Registrar trazabilidad en historial de precios por cada compra aprobada (aunque el costo no cambie)
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('product_price_histories')) {
                $reference = !empty($invoice->invoice_number)
                    ? trim((string) $invoice->invoice_number)
                    : ('INV-' . $invoice->id);

                $historyPayload = [
                    'product_id' => $product->id,
                    'user_id' => auth()->id() ?? $invoice->ordered_by ?? $invoice->registered_by,
                    'old_unit_cost' => $oldUnitCost,
                    'new_unit_cost' => round((float) $newUnitCost, 4),
                    'old_sale_price' => $oldSalePrice,
                    'new_sale_price' => round((float) $newSalePrice, 4),
                    'source' => 'purchase',
                    'notes' => 'Compra aprobada (' . $reference . ')',
                ];

                if (\Illuminate\Support\Facades\Schema::hasColumn('product_price_histories', 'supplier_id')) {
                    $historyPayload['supplier_id'] = $invoice->supplier_id;
                }

                if (\Illuminate\Support\Facades\Schema::hasColumn('product_price_histories', 'reference')) {
                    $historyPayload['reference'] = substr($reference, 0, 80);
                }

                \App\Models\ProductPriceHistory::create($historyPayload);
            }
        } catch (\Throwable $e) {
            // Silenciar errores de auditoría para no interrumpir la aprobación de la compra
        }

        \App\Services\Inventory\StockoutService::syncStockout($product, $stockAfter);

        // Buscar el lote asociado recién creado si no fue provisto
        if (!$productLotId) {
            $lotQuery = \App\Models\ProductLot::where('product_id', $product->id)
                ->where('supplier_id', $invoice->supplier_id);
            if (\Illuminate\Support\Facades\Schema::hasColumn('product_lots', 'product_variant_id') && !empty($detail->product_variant_id)) {
                $lotQuery->where('product_variant_id', $detail->product_variant_id);
            }
            $productLotId = $lotQuery->latest('id')->value('id');
        }

        $movementData = [
            'product_id' => $product->id,
            'product_lot_id' => $productLotId,
            'movement_type' => 'purchase',
            'quantity' => $detail->quantity,
            'invoice_id' => $invoice->id,
            'supplier_id' => $invoice->supplier_id,
            'order_id' => null,
            'user_id' => $invoice->registered_by,
            'stock_before' => $stockBefore,
            'stock_after' => $stockAfter,
            'movement_date' => now(),
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('inventory_movements', 'product_variant_id')) {
            $movementData['product_variant_id'] = $detail->product_variant_id ?? null;
        }

        InventoryMovement::create($movementData);
    }

    /**
     * Obtener el porcentaje de rentabilidad para un producto
     */
    private static function getProfitabilityPercentage(Product $product): float
    {
        // Si el producto tiene rentabilidad bloqueada, usar ese porcentaje
        if ($product->profitability && $product->profitability->is_locked) {
            return (float) $product->profitability->profitability_percentage;
        }

        // Si no, usar el porcentaje por defecto del sistema
        $profitabilitySetting = \App\Models\ProfitabilitySetting::orderBy('id', 'desc')->first();
        return $profitabilitySetting ? (float) $profitabilitySetting->default_profitability_percentage : 0;
    }

    /**
     * Manejar movimientos de devolución
     */
    public static function handleReturnMovement(ReturnEntry $return): void
    {

        $product = $return->product;
        $stockBefore = $product->stock ?? 0;
        $stockAfter = $stockBefore + $return->quantity;

        Product::withoutEvents(function () use ($product, $stockAfter) {
            $product->update(['stock' => $stockAfter]);
        });

        \App\Services\Inventory\StockoutService::syncStockout($product, $stockAfter);

        InventoryMovement::create([
            'product_id' => $product->id,
            'product_lot_id' => null,
            'movement_type' => 'return',
            'quantity' => $return->quantity,
            'invoice_id' => null,
            'supplier_id' => null,
            'order_id' => $return->order_id,
            'user_id' => $return->generated_by_id ?? Auth::id(),
            'stock_before' => $stockBefore,
            'stock_after' => $stockAfter,
            'movement_date' => now(),
        ]);

    }

    /**
     * Notificar stock 0 a Telegram con análisis de costo de proveedores.
     */
    public static function notifyStockoutToTelegram(Product $product): void
    {
        try {
            $telegram = resolve(\App\Services\TelegramService::class);
            if (!$telegram->isModuleEnabled('farmacia')) {
                return;
            }
            $botToken = $telegram->getToken();
            $targetChatId = $telegram->getTargetChatIdForCommand('/fallas', 'farmacia') ?: $telegram->getAdminChatId();

            if (!$targetChatId || !$botToken) {
                return;
            }

            // Buscar ofertas de proveedores para este producto
            $offers = \App\Models\ProductSupplier::where('product_id', $product->id)
                ->with('supplier')
                ->get();

            $costoBase = (float)($product->unit_cost ?? 0);
            $msg = "🚨 *[ALERTA DE INVENTARIO AGOTADO]*\n\n";
            $msg .= "📦 *Producto:* {$product->name}\n";
            $msg .= "💵 *Costo Base:* " . number_format($costoBase, 2) . " USD\n\n";

            // Unidades recomendadas a pedir (por defecto 10, o según sugeridos)
            $qtyToRecommend = 10;
            if ($product->sales_average && $product->sales_average > 0) {
                $qtyToRecommend = max(5, (int)round($product->sales_average * 1.5));
            }

            $bestOffer = null;
            $bestPrice = null;
            $buttons = [];

            if ($offers->isNotEmpty()) {
                $msg .= "🔍 *Análisis de Proveedores:*\n";
                foreach ($offers as $offer) {
                    $supplierPrice = (float)($offer->unit_cost_usd_with_discount > 0 
                        ? $offer->unit_cost_usd_with_discount 
                        : ($offer->unit_cost_usd > 0 ? $offer->unit_cost_usd : 0));

                    if ($supplierPrice <= 0) continue;

                    $diffText = "";
                    if ($costoBase > 0) {
                        $diffPercent = round((($supplierPrice - $costoBase) / $costoBase) * 100, 2);
                        if ($diffPercent < 0) {
                            $diffText = "📉 *Ahorra " . abs($diffPercent) . "%*";
                        } elseif ($diffPercent > 0) {
                            $diffText = "📈 Encarece +{$diffPercent}%";
                        } else {
                            $diffText = "⚖️ Mismo costo";
                        }
                    } else {
                        $diffText = "💰 Nuevo costo";
                    }

                    $msg .= "• *{$offer->supplier->name}*:\n  • Costo: " . number_format($supplierPrice, 2) . " USD ({$diffText})\n";

                    if ($bestPrice === null || $supplierPrice < $bestPrice) {
                        $bestPrice = $supplierPrice;
                        $bestOffer = $offer;
                    }
                }
            } else {
                $msg .= "⚠️ *No hay proveedores asociados registrados para este producto.*";
            }

            // Si hay un mejor proveedor, agregamos botones interactivos
            if ($bestOffer) {
                $msg .= "\n💡 *Recomendación:* Pedir *{$qtyToRecommend}* unidades a *{$bestOffer->supplier->name}*.";
                
                $buttons = [
                    [
                        [
                            'text' => "🛒 Pedir {$qtyToRecommend} unid.",
                            'callback_data' => "stockout_auto_{$product->id}_{$bestOffer->supplier_id}_{$qtyToRecommend}_{$bestOffer->id}"
                        ]
                    ],
                    [
                        [
                            'text' => "✏️ Cambiar unidades",
                            'callback_data' => "stockout_edit_{$product->id}_{$bestOffer->supplier_id}_{$bestOffer->id}"
                        ]
                    ]
                ];
            }

            $payload = [
                'chat_id' => $targetChatId,
                'text' => $msg,
                'parse_mode' => 'Markdown',
            ];

            if (!empty($buttons)) {
                $payload['reply_markup'] = json_encode(['inline_keyboard' => $buttons]);
            }

            \Illuminate\Support\Facades\Http::post("https://api.telegram.org/bot{$botToken}/sendMessage", $payload);

        } catch (\Exception $e) {
            \Log::error("Error en notificar stockout: " . $e->getMessage());
        }
    }
}
