<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\Credit;
use App\Models\FiscalHistory;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use App\Models\CashClosing;
use Exception;
use App\Exceptions\InsufficientStockException;
use Illuminate\Http\Request;
use Carbon\Carbon;
use App\Models\ProductLot;
use App\Services\Resources\ResourceService;
use App\Models\IndividualOffer;
use App\Models\CategoryOffer;
use App\Models\FiscalHistoryDetail;

class OrderActionService
{
    public function createOrder(array $data): Order
    {
        // DB::beginTransaction();
        try {
            return DB::transaction(function () use ($data) {
                $sellerId = Auth::id() ?: $data['seller_id'];
                $data['seller_id'] = $sellerId;

                $pendingOrder = Order::where('seller_id', $sellerId)
                    ->where('status', Order::PENDING)
                    ->withCount('details')
                    ->first();

                if ($pendingOrder && $pendingOrder->details_count > 0) {
                    $requestedClientId = !empty($data['client_id']) ? (int) $data['client_id'] : null;
                    if ($requestedClientId && (int) $pendingOrder->client_id !== $requestedClientId) {
                        $pendingOrder->client_id = $requestedClientId;
                        $pendingOrder->save();
                    }
                    $pendingOrder->load('seller', 'client');
                    return $pendingOrder;
                }

                // Si hay una orden pendiente pero está vacía, la eliminamos antes de crear la nueva
                if ($pendingOrder) {
                    $pendingOrder->delete();
                }

                $openCashRegisterClosing = CashClosing::where('seller_id', $data['seller_id'])
                    ->where('status', CashClosing::OPEN)
                    ->first();

                if (!$openCashRegisterClosing) {
                    $openCashRegisterClosing = CashClosing::create([
                        'seller_id' => $data['seller_id'],
                        'status' => CashClosing::OPEN,
                        'opening_date' => Carbon::now(),
                    ]);
                }

                $data['cash_closing_id'] = $openCashRegisterClosing->id;
                $data['total_amount'] = $data['total_amount'] ?? 0;
                $data['total_amount_usd'] = $data['total_amount_usd'] ?? 0;
                $data['money_returns'] = $data['money_returns'] ?? 0;
                $data['total_cost'] = $data['total_cost'] ?? 0;
                $data['payment_methods'] = null;
                $data['currency'] = $data['currency'] ?? 'COP';

                $order = Order::create($data);
                $order->load('seller', 'client');
                return $order;
            });

            /*  $openCashRegisterClosing = CashClosing::where('seller_id', $data['seller_id'])
                ->where('status', CashClosing::OPEN)
                ->first();*/

            /* if (!$openCashRegisterClosing) {
                throw new Exception('No se encontró un cierre de caja abierto para el vendedor.');
            } else {
                $data['cash_closing_id'] = $openCashRegisterClosing->id;
                $data['total_amount'] = $data['total_amount'] ?? 0;
                $data['total_amount_usd'] = $data['total_amount_usd'] ?? 0;
                $data['money_returns'] = $data['money_returns'] ?? 0;
                $data['total_cost'] = $data['total_cost'] ?? 0;
                $data['payment_methods'] = null;
            }

            $order = Order::create($data);
            DB::commit();
            $order->load('seller', 'client');
            return $order;*/
        } catch (\Exception $e) {
            Log::error('Error al crear la orden: ' . $e->getMessage());
            throw $e;
        }
    }

    public function getMyOpenOrder(int $sellerId): array
    {
        try {
            // Asegurar que el vendedor tenga un turno de caja abierto al entrar al TPV
            $openCashClosing = \App\Models\CashClosing::where('seller_id', $sellerId)
                ->where('status', \App\Models\CashClosing::OPEN)
                ->first();

            if (!$openCashClosing) {
                \App\Models\CashClosing::create([
                    'seller_id' => $sellerId,
                    'status' => \App\Models\CashClosing::OPEN,
                    'opening_date' => \Illuminate\Support\Carbon::now(),
                ]);
            }

            $productWith = ['laboratory'];
            if (\Illuminate\Support\Facades\Schema::hasTable('product_variants')) {
                $productWith[] = 'variants';
            }

            $detailsWith = [
                'product' => function ($q) use ($productWith) {
                    $q->with($productWith)
                        ->withSum('lots', 'quantity');
                },
            ];

            if (\Illuminate\Support\Facades\Schema::hasColumn('order_details', 'product_variant_id')) {
                $detailsWith[] = 'variant';
            }

            if (\Illuminate\Support\Facades\Schema::hasTable('dishes')) {
                $detailsWith['dish'] = function ($q) {
                    $q->with('category');
                };
            }

            if (\Illuminate\Support\Facades\Schema::hasTable('courts')) {
                $detailsWith[] = 'court';
            }

            $withRelations = [
                'client',
                'seller',
                'details' => function ($query) use ($detailsWith) {
                    $query->with($detailsWith);
                }
            ];

            $openOrder = Order::where('seller_id', $sellerId)
                ->where('status', Order::PENDING)
                ->with($withRelations)
                ->first();

            $reservedOrder = Order::where('seller_id', $sellerId)
                ->where('status', Order::RESERVED)
                ->with($withRelations)
                ->first();

            return [
                'pending_order' => $openOrder,
                'reserved_order' => $reservedOrder
            ];
        } catch (\Exception $e) {
            Log::error('Error en getMyOpenOrder para seller_id: ' . $sellerId . ' - ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'exception' => $e
            ]);
            throw $e;
        }
    }


    public function addUpdateOrderItems(Order $order, array $validatedData): OrderDetail
    {
        DB::beginTransaction();
        try {
            // HANDLE DISHES (Only for restaurant mode)
            $dishId = $validatedData['dish_id'] ?? null;
            if ($dishId) {
                $dish = \App\Models\Dish::with(['ingredients', 'modifierGroups.options'])->findOrFail($dishId);
                $requestedQuantity = (int)$validatedData['quantity'];
                $notes = isset($validatedData['notes']) ? trim((string)$validatedData['notes']) : null;
                $modifiersInput = $validatedData['modifiers'] ?? [];
                $orderDetailId = $validatedData['order_detail_id'] ?? null;

                // Calcular impacto de modificadores en precio y costo
                $extraPriceUsd = 0.0;
                $extraCostUsd = 0.0;
                $normalizedModifiers = [];

                if (!empty($modifiersInput) && is_array($modifiersInput)) {
                    foreach ($modifiersInput as $mod) {
                        $option = null;
                        if (!empty($mod['modifier_option_id'])) {
                            $option = \App\Models\ModifierOption::with(['product', 'group'])->find($mod['modifier_option_id']);
                        }

                        $modName = $mod['name'] ?? ($option?->name ?? 'Modificador');
                        $modType = $mod['modifier_type'] ?? ($option?->modifier_type?->value ?? ($option?->modifier_type ?? 'add'));
                        $modExtraPrice = (float)($mod['extra_price_usd'] ?? ($option?->extra_price_usd ?? 0));
                        $modProductId = $mod['product_id'] ?? ($option?->product_id ?? null);
                        $baseProductId = $mod['base_product_id'] ?? ($option?->group?->base_product_id ?? null);

                        // Si sustituye a un ingrediente base de la receta, hereda automáticamente la porción de la receta
                        $dishBaseIng = $baseProductId ? $dish->ingredients->firstWhere('id', $baseProductId) : null;
                        $recipePortion = (float)($dishBaseIng?->pivot?->portion ?? 0);
                        $modPortion = (float)($mod['portion'] ?? ($option?->portion ?? 0));
                        if ($modPortion <= 0 && $recipePortion > 0) {
                            $modPortion = $recipePortion;
                        }

                        if ($modType === 'add') {
                            $extraPriceUsd += $modExtraPrice;
                            if ($option && $option->product) {
                                $pres = $option->product->presentation > 0 ? $option->product->presentation : 1;
                                $extraCostUsd += ($modPortion * ($option->product->unit_cost ?? 0)) / $pres;
                            }
                        } elseif ($modType === 'remove') {
                            $targetProduct = $option?->product ?: ($modProductId ? \App\Models\Product::find($modProductId) : null);
                            if ($targetProduct) {
                                $pres = $targetProduct->presentation > 0 ? (float)$targetProduct->presentation : 1.0;
                                $dishIng = $dish->ingredients->firstWhere('id', $targetProduct->id);
                                $portionToRemove = $modPortion > 0 ? $modPortion : (float)($dishIng?->pivot?->portion ?? 0);
                                $extraCostUsd -= ($portionToRemove * (float)($targetProduct->unit_cost ?? 0)) / $pres;
                            }
                        } elseif ($modType === 'substitute' || (!empty($baseProductId) && $modProductId)) {
                            $extraPriceUsd += $modExtraPrice;
                            if ($dishBaseIng) {
                                $basePres = (float)($dishBaseIng->presentation ?? 1) > 0 ? (float)$dishBaseIng->presentation : 1.0;
                                $extraCostUsd -= ($modPortion * (float)($dishBaseIng->unit_cost ?? 0)) / $basePres;
                            }
                            $targetProduct = $option?->product ?: ($modProductId ? \App\Models\Product::find($modProductId) : null);
                            if ($targetProduct) {
                                $targetPres = (float)($targetProduct->presentation ?? 1) > 0 ? (float)$targetProduct->presentation : 1.0;
                                $extraCostUsd += ($modPortion * (float)($targetProduct->unit_cost ?? 0)) / $targetPres;
                            }
                        }

                        $normalizedModifiers[] = [
                            'modifier_option_id' => $option?->id ?? ($mod['modifier_option_id'] ?? null),
                            'name' => $modName,
                            'modifier_type' => $modType,
                            'extra_price_usd' => $modExtraPrice,
                            'product_id' => $modProductId,
                            'base_product_id' => $baseProductId,
                            'portion' => $modPortion,
                        ];
                    }
                }

                // Calcular costo dinámico actual de los ingredientes de la receta ajustado por modificadores (+ 5% de imprevisto)
                $dishLiveRawCost = 0.0;
                foreach ($dish->ingredients as $dishIng) {
                    $ingPortion = (float)($dishIng->pivot?->portion ?? 0);
                    $ingCost = (float)($dishIng->unit_cost ?? 0);
                    $ingPres = (float)($dishIng->presentation ?? 1) > 0 ? (float)$dishIng->presentation : 1.0;
                    $dishLiveRawCost += ($ingPortion * $ingCost) / $ingPres;
                }
                if ($dishLiveRawCost > 0) {
                    $netRawCost = max(0.0, $dishLiveRawCost + $extraCostUsd);
                    $unitCost = round($netRawCost * 1.05, 4);
                } else {
                    $unitCost = max(0, round((float)($dish->cost_price ?? 0) + $extraCostUsd, 4));
                }

                // Derivar precio total en USD (base + modificadores) manteniendo el precio de venta si extra_price_usd es 0
                $price_usd = (float)($dish->designated_price ?? 0) + $extraPriceUsd;

                $targetCurrency = $order->currency;
                if ($targetCurrency === 'USD') {
                    $unitPriceAtOrder = $price_usd;
                } elseif ($targetCurrency === 'COP') {
                    $designatedCop = (float)($dish->designated_price_cop ?? 0);
                    $resourceService = app(\App\Services\Resources\ResourceService::class);
                    $tasaCop = $resourceService->getExchangeRate('COP') ?: 1;

                    if ($designatedCop > 0) {
                        // Si hay modificadores extra en USD, se convierten a COP y se adicionan al precio fijo asignado
                        $extraCop = $extraPriceUsd > 0 ? (ceil(round($extraPriceUsd * $tasaCop) / 100) * 100) : 0;
                        $unitPriceAtOrder = $designatedCop + $extraCop;
                    } else {
                        $unitPriceAtOrder = ceil(round($price_usd * $tasaCop) / 100) * 100;
                    }
                } elseif ($targetCurrency === 'BS') {
                    $resourceService = app(\App\Services\Resources\ResourceService::class);
                    $tasaBs = $resourceService->getExchangeRate('BS') ?: 1;
                    $unitPriceAtOrder = round($price_usd * $tasaBs, 2);
                } else {
                    $unitPriceAtOrder = $price_usd;
                }

                // Evaluar ofertas Individual / Categoría para el plato
                $promoResolver = app(\App\Services\Promotions\PromotionResolverService::class);
                $channel = $promoResolver->resolveOrderChannel($order);
                $dishDiscount = $promoResolver->resolveItemBaseDiscount(null, $dish, Carbon::now(), $channel);
                $dishDiscountPct = (float) ($dishDiscount['pct'] ?? 0);
                $dishDiscountType = $dishDiscount['type'] ?? null;
                $dishDiscountSource = $dishDiscount['source'] ?? null;
                $discountedPriceAtOrder = $dishDiscountPct > 0
                    ? round($unitPriceAtOrder * (1 - ($dishDiscountPct / 100)), 2)
                    : $unitPriceAtOrder;
                $discountedPriceUsd = $dishDiscountPct > 0
                    ? round($price_usd * (1 - ($dishDiscountPct / 100)), 4)
                    : $price_usd;

                // Determinar si editamos una línea específica o agregamos
                $existingItem = null;
                if ($orderDetailId) {
                    $existingItem = $order->details()->where('id', $orderDetailId)->where('dish_id', $dishId)->first();
                } else {
                    // Buscar si ya existe una línea idéntica (mismo plato, misma nota y mismos modificadores)
                    $candidateItems = $order->details()->with('modifiers')->where('dish_id', $dishId)->get();
                    $modOptionIdsInput = collect($normalizedModifiers)->pluck('modifier_option_id')->filter()->sort()->values()->all();

                    foreach ($candidateItems as $candidate) {
                        $candidateNotes = trim((string)($candidate->notes ?? ''));
                        $currentNotes = trim((string)($notes ?? ''));
                        if ($candidateNotes !== $currentNotes) {
                            continue;
                        }
                        $candidateOptionIds = $candidate->modifiers->pluck('modifier_option_id')->filter()->sort()->values()->all();
                        if ($candidateOptionIds === $modOptionIdsInput) {
                            $existingItem = $candidate;
                            break;
                        }
                    }
                }

                if ($requestedQuantity === 0) {
                    if ($existingItem) {
                        $existingItem->modifiers()->delete();
                        $existingItem->delete();
                    }
                    $order->updateTotals();
                    DB::commit();
                    return new OrderDetail(['dish_id' => $dishId, 'quantity' => 0]);
                }

                if ($existingItem) {
                    $updateData = [
                        'quantity' => $requestedQuantity,
                        'price' => $discountedPriceAtOrder,
                        'unit_cost' => $unitCost,
                        'unit_price_usd' => $discountedPriceUsd,
                        'discount_percentage' => $dishDiscountPct > 0 ? $dishDiscountPct : null,
                        'discount_type' => $dishDiscountType,
                        'discount_source_id' => $dishDiscountSource,
                        'notes' => $notes,
                    ];
                    if (empty($existingItem->kitchen_status) || $existingItem->kitchen_status === \App\Enums\KitchenStatusEnum::DRAFT->value) {
                        $updateData['kitchen_status'] = \App\Enums\KitchenStatusEnum::QUEUED->value;
                        $updateData['commanded_at'] = $existingItem->commanded_at ?? Carbon::now();
                    }
                    $existingItem->update($updateData);
                    $existingItem->modifiers()->delete();
                    foreach ($normalizedModifiers as $nm) {
                        $existingItem->modifiers()->create($nm);
                    }
                    $orderItem = $existingItem;
                } else {
                    $orderItem = $order->details()->create([
                        'dish_id' => $dishId,
                        'quantity' => $requestedQuantity,
                        'price' => $discountedPriceAtOrder,
                        'unit_cost' => $unitCost,
                        'unit_price_usd' => $discountedPriceUsd,
                        'discount_percentage' => $dishDiscountPct > 0 ? $dishDiscountPct : null,
                        'discount_type' => $dishDiscountType,
                        'discount_source_id' => $dishDiscountSource,
                        'product_type' => 'dish',
                        'notes' => $notes,
                        'kitchen_status' => \App\Enums\KitchenStatusEnum::QUEUED->value,
                        'course_number' => (int) ($validatedData['course_number'] ?? 1),
                        'commanded_at' => Carbon::now(),
                    ]);
                    foreach ($normalizedModifiers as $nm) {
                        $orderItem->modifiers()->create($nm);
                    }
                }

                $order->updateTotals();
                DB::commit();
                $orderItem = $orderItem->fresh(['dish.category', 'modifiers.product']);
                return $orderItem;
            }

            // HANDLE COURTS (Only for sports_rental mode)
            $courtId = $validatedData['court_id'] ?? null;
            if ($courtId) {
                $court = \App\Models\Court::findOrFail($courtId);
                $requestedQuantity = (float)$validatedData['quantity'];
                
                $price_usd = (float)$validatedData['price_usd_unit'];
                $unitPriceAtOrder = (float)$validatedData['price_at_product'];

                // 1. Remove existing detail for this court
                $order->details()->where('court_id', $courtId)->delete();

                if ($requestedQuantity <= 0) {
                    $order->updateTotals();
                    DB::commit();
                    return new OrderDetail(['court_id' => $courtId, 'quantity' => 0]);
                }

                // 2. Create detail
                $orderItem = $order->details()->create([
                    'court_id' => $courtId,
                    'quantity' => $requestedQuantity,
                    'price' => $unitPriceAtOrder,
                    'unit_cost' => 0,
                    'unit_price_usd' => $price_usd,
                    'product_type' => 'court',
                    'notes' => $validatedData['notes'] ?? null,
                ]);

                $order->updateTotals();
                DB::commit();
                return $orderItem->fresh(['court']);
            }

            $product = Product::findOrFail($validatedData['product_id']);
            if ((float) ($validatedData['quantity'] ?? 0) > 0 && !$product->isSellable()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'product_id' => [$product->unsellableMessage()],
                ]);
            }
            $hasOrderDetailVariantCol = \Illuminate\Support\Facades\Schema::hasColumn('order_details', 'product_variant_id');
            $hasLotVariantCol = \Illuminate\Support\Facades\Schema::hasColumn('product_lots', 'product_variant_id');
            $hasVariantsTable = \Illuminate\Support\Facades\Schema::hasTable('product_variants');
            $variantId = $validatedData['product_variant_id'] ?? $validatedData['variant_id'] ?? null;
            $packId = $validatedData['pack_id'] ?? null;
            $isFractionalRequest = (bool) ($validatedData['is_fractional'] ?? false);
            $variant = null;

            if (
                $hasVariantsTable
                && !$variantId
                && !$packId
                && !$isFractionalRequest
                && (float) ($validatedData['quantity'] ?? 0) > 0
            ) {
                $hasActiveVariants = \App\Models\ProductVariant::query()
                    ->where('product_id', $product->id)
                    ->where('is_active', true)
                    ->exists();

                if ($hasActiveVariants) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'product_variant_id' => ['Este producto tiene variaciones activas. Debe seleccionar una variación antes de agregarlo.'],
                    ]);
                }
            }

            if ($variantId) {
                $variant = \App\Models\ProductVariant::where('id', $variantId)
                    ->where('product_id', $product->id)
                    ->where('is_active', true)
                    ->firstOrFail();
                $availableStock = $hasLotVariantCol
                    ? (float) $product->lots()->available()->where('product_variant_id', $variant->id)->sum('quantity')
                    : (float) $variant->stock;
            } else {
                $product->loadSum(['lots' => fn ($q) => $q->available()], 'quantity');
                $availableStock = (float) ($product->lots_sum_quantity ?? 0);
            }

            $requestedQuantity = $validatedData['quantity'];
            $baseProductUsd = (float) ($product->designated_price ?? $product->sale_price ?? 0);
            $variantModifierUsd = $variant ? (float) ($variant->price_modifier ?? 0) : 0.0;

            $price_usd = array_key_exists('price_usd_unit', $validatedData) && $validatedData['price_usd_unit'] !== null
                ? (float) $validatedData['price_usd_unit']
                : ($baseProductUsd + $variantModifierUsd);

            // Asegurar que el price_modifier se aplique si se envió el precio base sin ajustar
            $modifierAppliedOnServer = false;
            if ($variant && abs($variantModifierUsd) > 0.0001 && abs($price_usd - $baseProductUsd) < 0.01) {
                $price_usd = round($baseProductUsd + $variantModifierUsd, 2);
                $modifierAppliedOnServer = true;
            }

            $unitPriceAtOrder = array_key_exists('price_at_product', $validatedData) && $validatedData['price_at_product'] !== null
                ? (float) $validatedData['price_at_product']
                : $price_usd;

            if ($modifierAppliedOnServer) {
                if ($order->currency === 'USD') {
                    $unitPriceAtOrder = $price_usd;
                } elseif ($baseProductUsd > 0 && $unitPriceAtOrder > 0) {
                    $currencyRatio = $unitPriceAtOrder / $baseProductUsd;
                    $unitPriceAtOrder = round($price_usd * $currencyRatio, 2);
                }
            }

            if ($order->currency === 'COP') {
                $unitPriceAtOrder = $unitPriceAtOrder; // Ya no redondeamos por unidad
            }

            // HANDLE PACKS: Use standard logic (single line, no splitting)
            if ($packId) {
                // ... Existing Pack Logic ...
                $orderItem = $order->details()->where('product_id', $validatedData['product_id'])->where('pack_id', $packId)->first();

                if ($requestedQuantity === 0) {
                    if ($orderItem) {
                        $orderItem->delete();
                        DB::commit();
                        $orderItem->quantity = 0;
                        return $orderItem;
                    }
                    DB::commit();
                    return new OrderDetail(['product_id' => $validatedData['product_id'], 'quantity' => 0]);
                }

                if ($requestedQuantity > $availableStock) {
                    throw new InsufficientStockException(
                        $product->name,
                        $availableStock,
                        $requestedQuantity,
                        'Stock insuficiente para la cantidad solicitada.'
                    );
                }

                if ($orderItem) {
                    $orderItem->quantity = $requestedQuantity;
                    // Pack price handling (unit price)
                    $orderItem->price = $unitPriceAtOrder;
                    $orderItem->unit_cost = $product->unit_cost ?? 0;
                    $orderItem->unit_price_usd = $price_usd;
                    $orderItem->save();
                } else {
                    $orderItem = $order->details()->create([
                        'product_id' => $validatedData['product_id'],
                        'quantity' => $requestedQuantity,
                        'price' => $unitPriceAtOrder,
                        'unit_cost' => $product->unit_cost ?? 0,
                        'unit_price_usd' => $price_usd,
                        'pack_id' => $packId,
                        'product_type' => 'pack',
                    ]);
                }

                DB::commit();
                $orderItem->load([
                    'product' => function ($q) {
                        $q->withSum('lots', 'quantity');
                    }
                ]);
                if ($orderItem->product) {
                    $orderItem->product->valid_stock_sum = $orderItem->product->lots_sum_quantity ?? 0;
                }
                return $orderItem;
            }

            // HANDLE NORMAL PRODUCTS: Split based on Expiration Rules
            $hasFractionalCols = \Illuminate\Support\Facades\Schema::hasColumn('order_details', 'is_fractional')
                && \Illuminate\Support\Facades\Schema::hasColumn('order_details', 'fractions_sold')
                && \Illuminate\Support\Facades\Schema::hasColumn('order_details', 'box_equivalent_qty');
            $isFractional = (bool) ($validatedData['is_fractional'] ?? false);
            $fractionsSoldTotal = null;
            $fractionsPerBox = null;

            if ($isFractional) {
                $fractionsPerBox = (int) ($product->fractions_per_box ?? 0);
                if (!$product->allow_fractional_sale || $fractionsPerBox < 2) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'is_fractional' => ['Este producto no está configurado para venta fraccionada.'],
                    ]);
                }

                $fractionsSoldTotal = isset($validatedData['fractions_sold'])
                    ? (int) $validatedData['fractions_sold']
                    : (int) round((float) $requestedQuantity);

                if ($fractionsSoldTotal <= 0) {
                    $requestedQuantity = 0;
                } else {
                    // Derivar cantidad equivalente en cajas desde backend para integridad de stock y analítica
                    $requestedQuantity = round($fractionsSoldTotal / $fractionsPerBox, 4);

                    // Convertir precio de fracción a precio equivalente por caja para que quantity * price sea exacto
                    $fractionPriceUsd = (float) ($product->fraction_sale_price ?? 0);
                    if ($fractionPriceUsd > 0) {
                        $price_usd = round($fractionPriceUsd * $fractionsPerBox, 4);
                        if ($order->currency === 'USD') {
                            $unitPriceAtOrder = $price_usd;
                        } else {
                            $unitPriceAtOrder = round($unitPriceAtOrder * $fractionsPerBox, 4);
                        }
                    } else {
                        $price_usd = round($price_usd * $fractionsPerBox, 4);
                        $unitPriceAtOrder = round($unitPriceAtOrder * $fractionsPerBox, 4);
                    }
                }
            }

            // 1. Remove existing non-pack items for this product (and variant/modality if applicable)
            $deleteQuery = $order->details()->where('product_id', $validatedData['product_id'])->whereNull('pack_id');
            if ($hasOrderDetailVariantCol) {
                $variantId
                    ? $deleteQuery->where('product_variant_id', $variantId)
                    : $deleteQuery->whereNull('product_variant_id');
            }
            if ($hasFractionalCols) {
                $isFractional
                    ? $deleteQuery->where('is_fractional', true)
                    : $deleteQuery->where(function ($q) {
                        $q->where('is_fractional', false)->orWhereNull('is_fractional');
                    });
            }
            $deleteQuery->delete();

            if ($requestedQuantity === 0) {
                DB::commit();
                return new OrderDetail(['product_id' => $validatedData['product_id'], 'quantity' => 0]);
            }

            if ($requestedQuantity > $availableStock) {
                throw new InsufficientStockException($product->name, $availableStock, $requestedQuantity, 'Stock insuficiente.');
            }

            // --- FETCH OFFERS (Individual & Category) ---
            $now = Carbon::now();
            $promoResolver = app(\App\Services\Promotions\PromotionResolverService::class);
            $channel = $promoResolver->resolveOrderChannel($order);
            $resolvedBase = $promoResolver->resolveItemBaseDiscount($product, null, $now, $channel);

            $individualOffer = $resolvedBase['individual_offer'];

            // Determine Best Base Discount configuration
            $baseDiscountPromo = ['pct' => 0, 'type' => null, 'source' => null];
            $baseDiscountRegular = ['pct' => 0, 'type' => null, 'source' => null];

            if ($resolvedBase['type'] === 'category') {
                $baseDiscountRegular = [
                    'pct' => $resolvedBase['pct'],
                    'type' => 'category',
                    'source' => $resolvedBase['source'],
                ];
                $baseDiscountPromo = $baseDiscountRegular;
            }

            $promoUnitsRemaining = null; // null means unlimited

            if ($individualOffer) {
                if (!empty($individualOffer->one_per_customer)) {
                    $hasBought = false;
                    if ($order->client_id) {
                        $hasBought = \App\Models\Order::where('client_id', $order->client_id)
                            ->where('id', '!=', $order->id)
                            ->where('created_at', '>=', \Carbon\Carbon::now()->subDays(7))
                            ->whereNotIn('status', ['Abandoned', 'Cancelled'])
                            ->whereHas('details', function ($q) use ($product, $individualOffer) {
                                $q->where('product_id', $product->id)
                                    ->where('discount_type', 'individual')
                                    ->where('discount_source_id', $individualOffer->id);
                            })->exists();
                    }
                    $promoUnitsRemaining = $hasBought ? 0 : 1;
                }

                if ((float) $individualOffer->discount_percent > $baseDiscountPromo['pct']) {
                    $baseDiscountPromo = [
                        'pct' => (float) $individualOffer->discount_percent,
                        'type' => 'individual',
                        'source' => $individualOffer->id,
                    ];
                }

                if ($promoUnitsRemaining === null && (float) $individualOffer->discount_percent > $baseDiscountRegular['pct']) {
                    $baseDiscountRegular = [
                        'pct' => (float) $individualOffer->discount_percent,
                        'type' => 'individual',
                        'source' => $individualOffer->id,
                    ];
                }
            }

            // 2. Fetch Rules and Lots (respetando productos excluidos de ofertas por vencimiento)
            $expirationOffers = $promoResolver->getActiveExpirationOffersForProduct((int) $product->id);

            $lotsQuery = $product->lots()->available()->where('quantity', '>', 0);
            if ($variant && $hasLotVariantCol) {
                $lotsQuery->where('product_variant_id', $variant->id);
            }
            $lots = $lotsQuery->orderBy('expiration_date', 'asc')->get();

            // 3. Distribute
            $remainingQty = $requestedQuantity;
            $buckets = [];

            foreach ($lots as $lot) {
                if ($remainingQty <= 0)
                    break;

                $take = min($remainingQty, $lot->quantity);
                $remainingQty -= $take;

                $matchedRule = null;
                $expDate = $lot->expiration_date instanceof \Carbon\Carbon 
                    ? $lot->expiration_date 
                    : (is_string($lot->expiration_date) ? \Carbon\Carbon::tryParse($lot->expiration_date) : null);

                if ($expDate && $expirationOffers->isNotEmpty()) {
                    $now = now();
                    $diffMonths = ($expDate->year - $now->year) * 12 + $expDate->month - $now->month + 1;
                    $monthsToExpiry = max(1, $diffMonths);
                    foreach ($expirationOffers as $offer) {
                        if ($monthsToExpiry <= $offer->months_to_expiration) {
                            $matchedRule = $offer;
                            break;
                        }
                    }
                }

                $qtyToPromo = $take;
                $qtyToRegular = 0;

                if ($promoUnitsRemaining !== null) {
                    $qtyToPromo = min($take, $promoUnitsRemaining);
                    $qtyToRegular = $take - $qtyToPromo;
                    $promoUnitsRemaining -= $qtyToPromo;
                }

                if ($qtyToPromo > 0) {
                    $key = ($matchedRule ? 'offer_' . $matchedRule->id : 'normal') . '_promo';
                    if (!isset($buckets[$key])) {
                        $buckets[$key] = ['qty' => 0, 'rule' => $matchedRule, 'is_promo' => true];
                    }
                    $buckets[$key]['qty'] += $qtyToPromo;
                }

                if ($qtyToRegular > 0) {
                    $key = ($matchedRule ? 'offer_' . $matchedRule->id : 'normal') . '_regular';
                    if (!isset($buckets[$key])) {
                        $buckets[$key] = ['qty' => 0, 'rule' => $matchedRule, 'is_promo' => false];
                    }
                    $buckets[$key]['qty'] += $qtyToRegular;
                }
            }

            if ($remainingQty > 0) {
                $qtyToPromo = $remainingQty;
                $qtyToRegular = 0;

                if ($promoUnitsRemaining !== null) {
                    $qtyToPromo = min($remainingQty, $promoUnitsRemaining);
                    $qtyToRegular = $remainingQty - $qtyToPromo;
                }

                if ($qtyToPromo > 0) {
                    if (!isset($buckets['normal_promo'])) {
                        $buckets['normal_promo'] = ['qty' => 0, 'rule' => null, 'is_promo' => true];
                    }
                    $buckets['normal_promo']['qty'] += $qtyToPromo;
                }
                if ($qtyToRegular > 0) {
                    if (!isset($buckets['normal_regular'])) {
                        $buckets['normal_regular'] = ['qty' => 0, 'rule' => null, 'is_promo' => false];
                    }
                    $buckets['normal_regular']['qty'] += $qtyToRegular;
                }
            }

            // 4. Create Lines
            $mainItem = null;

            foreach ($buckets as $key => $data) {
                $qty = $data['qty'];
                $rule = $data['rule'];
                $isPromo = $data['is_promo'] ?? true;

                if ($qty <= 0)
                    continue;

                $finalUnitPrice = $unitPriceAtOrder;

                // Start with Base Discount
                $baseConfig = $isPromo ? $baseDiscountPromo : $baseDiscountRegular;
                $discountPct = $baseConfig['pct'];
                $discountType = $baseConfig['type'];
                $discountSource = $baseConfig['source'];

                // If Expiration Rule exists, compare and take Max
                if ($rule) {
                    if ($rule->discount_percentage > $discountPct) {
                        $discountPct = $rule->discount_percentage;
                        $discountType = 'expiration';
                        $discountSource = $rule->id;
                    }
                }

                // Apply logic
                if ($discountPct > 0) {
                    $finalUnitPrice = $unitPriceAtOrder * (1 - ($discountPct / 100));
                }

                // Compute Unit Price Explicitly
                $calculatedUnitPrice = (float) $finalUnitPrice;

                $detailCreateData = [
                    'product_id' => $validatedData['product_id'],
                    'quantity' => $qty,
                    'price' => $calculatedUnitPrice,
                    'unit_cost' => $product->unit_cost ?? 0, // Costo real del producto (siempre en moneda base USD de costos)
                    'unit_price_usd' => $discountPct > 0 ? ($price_usd * (1 - ($discountPct / 100))) : $price_usd,
                    'pack_id' => null,
                    'product_type' => $rule ? 'offer' : 'normal', // Keep 'offer' if expiration involved, or maybe 'discounted'? Leaving as is for now.
                    'discount_percentage' => $discountPct > 0 ? $discountPct : null,
                    'discount_type' => $discountType,
                    'discount_source_id' => $discountSource,
                ];
                if ($hasOrderDetailVariantCol) {
                    $detailCreateData['product_variant_id'] = $variantId;
                }
                if ($hasFractionalCols) {
                    $detailCreateData['is_fractional'] = $isFractional;
                    $detailCreateData['fractions_sold'] = $isFractional && $fractionsPerBox
                        ? (int) round($qty * $fractionsPerBox)
                        : null;
                    $detailCreateData['box_equivalent_qty'] = $isFractional ? round((float) $qty, 4) : null;
                }
                $newItem = $order->details()->create($detailCreateData);

                if (!$mainItem || $qty > $mainItem->quantity) {
                    $mainItem = $newItem;
                }
            }


            $order->updateTotals();

            DB::commit();
            if ($mainItem) {
                $loadRelations = [
                    'product' => function ($q) {
                        $q->withSum('lots', 'quantity');
                    }
                ];
                if ($hasOrderDetailVariantCol) {
                    $loadRelations[] = 'variant';
                }
                $mainItem->load($loadRelations);
                if ($mainItem->product) {
                    $mainItem->product->valid_stock_sum = $variant
                        ? $availableStock
                        : ($mainItem->product->lots_sum_quantity ?? 0);
                }
                return $mainItem;
            }

            // Fallback if transaction commited but no items created (qty 0 case handled above)
            return new OrderDetail([
                'product_id' => $validatedData['product_id'] ?? null,
                'dish_id' => $validatedData['dish_id'] ?? null,
                'quantity' => 0
            ]);
        } catch (InsufficientStockException $e) {
            DB::rollBack();
            Log::warning("Intento de agregar o actualizar productos con stock insuficiente: " . $e->getMessage(), [
                'order_id' => $order->id,
                'product_id' => $validatedData['product_id'] ?? null,
                'dish_id' => $validatedData['dish_id'] ?? null,
                'requested_quantity' => $validatedData['quantity'],
                'available_stock' => $e->getAvailableStock(),
            ]);
            throw $e;
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Error al agregar o actualizar ítems de la orden: ' . $e->getMessage(), [
                'order_id' => $order->id,
                'validated_data' => $validatedData,
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }
    public function updateordenCurrency(Order $order, array $validatedData): Order
    {
        DB::beginTransaction();
        try {
            $targetCurrency = $validatedData['currency'];
            $order->total_amount = $validatedData['total_amount'];
            $order->total_amount_usd = $validatedData['total_amount_usd'];
            // $order->total_cost = $validatedData['total_cost']; // No usar costo del frontend
            $order->currency = $targetCurrency;
            $order->save();
            $detailRelations = ['details.product'];
            if (\Illuminate\Support\Facades\Schema::hasTable('dishes')) {
                $detailRelations[] = 'details.dish';
            }
            $order->load($detailRelations);

            // Instanciamos dinámicamente la estrategia de precios utilizando el Factory
            $pricingStrategy = \App\Services\Order\Strategies\PricingStrategyFactory::make($targetCurrency);

            foreach ($order->details as $item) {
                if ($item->dish_id || $item->court_id) {
                    $usdPrice = (float) $item->unit_price_usd;
                    if ($targetCurrency === 'USD') {
                        $priceToSet = $usdPrice;
                    } elseif ($targetCurrency === 'COP') {
                        $resourceService = app(\App\Services\Resources\ResourceService::class);
                        $tasaCop = (float) ($resourceService->getExchangeRate('COP') ?: 1);
                        $designatedCop = ($item->dish_id && $item->dish) ? (float) ($item->dish->designated_price_cop ?? 0) : 0.0;

                        // Si el plato tiene precio designado en COP, respetarlo y sumar solo modificadores extra
                        if ($designatedCop > 0) {
                            $baseUsd = (float) ($item->dish->designated_price ?? 0);
                            $extraUsd = max(0.0, $usdPrice - $baseUsd);
                            $extraCop = $extraUsd > 0 ? (ceil(round($extraUsd * $tasaCop) / 100) * 100) : 0.0;
                            $priceToSet = $designatedCop + $extraCop;
                        } else {
                            $rawCop = $usdPrice * $tasaCop;
                            $priceToSet = ceil(round($rawCop) / 100) * 100;
                        }
                    } elseif ($targetCurrency === 'BS') {
                        $resourceService = app(\App\Services\Resources\ResourceService::class);
                        $tasaBs = $resourceService->getExchangeRate('BS') ?: 1;
                        $priceToSet = round($usdPrice * $tasaBs, 2);
                    } else {
                        $priceToSet = $usdPrice;
                    }
                } else {
                    $product = $item->product;
                    
                    // Aplicamos el Patrón Estrategia para obtener el precio base de venta según divisa
                    $priceToSet = $pricingStrategy->calculatePrice($product, $item);
                }

                // Preservar y re-aplicar descuento si existe
                if ($item->discount_percentage > 0 && $item->discount_type) {
                    $discountFactor = 1 - ($item->discount_percentage / 100);
                    $priceToSet = $priceToSet * $discountFactor;
                }

                $item->price = $priceToSet;
                $item->save();
            }
            $order->updateTotals(); // Recalcular costos y totales correctamente en el servidor
            DB::commit();
            return $order;
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function deleteDetail(Order $order, OrderDetail $orderDetail): bool
    {
        DB::beginTransaction();
        try {
            if ($orderDetail->order_id !== $order->id) {
                throw new \InvalidArgumentException("Order detail does not belong to the specified order.");
            }

            $orderDetail->delete();
            DB::commit();
            return true;
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Error al eliminar el producto de la orden: ' . $e->getMessage(), [
                'order_detail_id' => $orderDetail->id,
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    public function abandonOrder(Order $order): Order
    {
        DB::beginTransaction();
        try {
            $order->status = Order::ABANDONED;
            $order->save();

            // Si la orden provenía de una precotización aún no cobrada, devolverla a abiertas
            if ($order->quotation_id) {
                \App\Models\Quotation::where('id', $order->quotation_id)
                    ->where('status', \App\Enums\QuotationStatus::IN_CHECKOUT->value)
                    ->update([
                        'status' => \App\Enums\QuotationStatus::OPEN->value,
                        'locked_by' => null,
                        'locked_at' => null,
                        'order_id' => null,
                    ]);
            }

            DB::commit();
            return $order;
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Error al abandonar la orden: ' . $e->getMessage(), [
                'order_id' => $order->id,
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    public function invoicing(Order $order, $spe)
    {
        // Determinar si aplica SPE basándonos en la orden procesada
        $applySpe = ($order->spe_surcharge_rate > 0);
        $spe = $applySpe ? 1 : 0;

        $fiscalexist = FiscalHistory::where('order_id', $order->id)->first();
        $totalIva = 0;
        $exemptAmount = 0;
        $taxableAmount = 0;
        $taxable_base = 0;
        $client = $order->client;

        $resourceService = app(ResourceService::class);
        $exchangeRate = $resourceService->getExchangeRate('BS');
        $currencyOfOrder = strtoupper($order->currency ?? 'BS');
        $rateOfOrder = $resourceService->getExchangeRate($currencyOfOrder) ?: 1;

        if (!$fiscalexist) {
            $detailsForHash = [];
            foreach ($order->details as $detail) {
                // Los platos de restaurante pueden ser gravados o exentos según dish->iva
                if ($detail->product_type === 'dish') {
                    $dish = $detail->dish;
                    $priceBs = (float)($detail->price_bs ?? $detail->price);
                    $quantity = $detail->quantity;
                    $itemSubtotal = $priceBs * $quantity;
                    $isDishTaxable = $dish && (bool) $dish->iva;

                    if ($isDishTaxable) {
                        $ratePct = ((float) ($dish->tax_rate ?? 16.0)) / 100;
                        $itemIva = $itemSubtotal * $ratePct;
                        $totalIva += $itemIva;
                        $taxableAmount += $itemSubtotal;
                    } else {
                        $exemptAmount += $itemSubtotal;
                    }

                    $detailsForHash[] = "dish_{$detail->dish_id}:{$quantity}:" . number_format($priceBs, 4, '.', '');
                    continue;
                }

                $product = $detail->product;
                $quantity = $detail->quantity;

                // detail->price_bs y product->price_bs representan siempre el precio unitario NETO (sin IVA)
                $priceBs = (float)($detail->price_bs ?? ($product->price_bs * (1 - (($detail->discount_percentage ?? 0) / 100))));

                $itemSubtotal = $priceBs * $quantity;

                if ($product->iva == 1) {
                    $ivaRate = 0.16;
                    $itemIva = $itemSubtotal * $ivaRate;
                    $totalIva += $itemIva;
                    $taxableAmount += $itemSubtotal;
                } else {
                    $exemptAmount += $itemSubtotal;
                }

                // Colectar detalles para el hash: product_id:qty:price_bs_unit
                $detailsForHash[] = "{$product->id}:{$quantity}:" . number_format($priceBs, 4, '.', '');
            }

            // --- CÁLCULOS FISCALES (Uniformidad total BS/COP/USD) ---
            $taxable_base = $exemptAmount + $taxableAmount + $totalIva;
            
            // Si aplica SPE / Divisa, calculamos el IGTF al 3% sobre el total
            $speRate = $applySpe ? 3.00 : 0.00;
            $speAmountBs = $applySpe ? ($taxable_base * 0.03) : 0.00;

            $totalAmountBs = $taxable_base + $speAmountBs;

            // --- GENERACIÓN DE HASH DE AUDITORÍA ---
            $clientIdentification = $client?->identification ?? '00000000';
            $clientBusinessName = $client ? trim($client->name . ' ' . $client->last_name) : 'CLIENTE GENERICO';
            $clientIdentificationFull = $client ? ($client->identification_type . $client->identification) : 'V00000000';
            $clientAddress = $client?->address ?? 'N/A';

            $auditString = implode('|', [
                $clientIdentification,
                number_format($exemptAmount, 2, '.', ''),
                number_format($taxableAmount, 2, '.', ''),
                number_format($totalIva, 2, '.', ''),
                number_format($totalAmountBs, 2, '.', ''),
                $order->id,
                implode('|', $detailsForHash)
            ]);
            $auditHash = hash('sha256', $auditString);

            $fiscalHistory = FiscalHistory::create([
                'user_id' => $order->seller_id ?: (\Illuminate\Support\Facades\Auth::id() ?? 1),
                'order_id' => $order->id,
                'invoice_number' => null,
                'business_name' => $clientBusinessName,
                'identification' => $clientIdentificationFull,
                'address' => $clientAddress,
                'exempt_amount' => $exemptAmount,
                'taxable_amount' => $taxableAmount,
                'iva_amount' => $totalIva,
                'total_amount' => $totalAmountBs,
                'spe_surcharge_rate' => $speRate,
                'spe_surcharge_amount' => $speAmountBs,
                'exchange_rate' => $exchangeRate,
                'invoice_date' => Carbon::now(),
                'spe' => $spe,
                'is_queued' => true,
                'audit_hash' => $auditHash,
            ]);

            foreach ($order->details as $detail) {
                $unitPriceInOrderCurrency = $detail->unit_cost;
                $quantity = $detail->quantity;

                // Los platos de restaurante registran IVA si dish->iva es true
                if ($detail->product_type === 'dish') {
                    $dish = $detail->dish;
                    $priceBs = $detail->price_bs ?? (float)$detail->price;
                    $isDishTaxable = $dish && (bool) $dish->iva;
                    $ratePct = $isDishTaxable ? (((float) ($dish->tax_rate ?? 16.0)) / 100) : 0;
                    $itemSubtotalBs = $priceBs * $quantity;
                    $itemIvaSubtotal = $isDishTaxable ? ($itemSubtotalBs * $ratePct) : 0;
                    $itemTotalAmount = $itemSubtotalBs + $itemIvaSubtotal;

                    FiscalHistoryDetail::create([
                        'fiscal_history_id' => $fiscalHistory->id,
                        'product_id'        => null,
                        'product_name'      => $dish?->name ?? 'Plato',
                        'quantity'          => $quantity,
                        'vat_status'        => $isDishTaxable ? 1 : 0,
                        'exempt_amount'     => !$isDishTaxable ? $itemSubtotalBs : 0,
                        'iva_amount'        => $itemIvaSubtotal,
                        'total_amount'      => $itemTotalAmount,
                        'big_amount'        => $itemTotalAmount,
                    ]);
                    continue;
                }

                // Las canchas no tienen producto, tratar como exentas
                if ($detail->product_type === 'court') {
                    $court = $detail->court;
                    $priceBs = $detail->price_bs ?? (float)$detail->price;
                    FiscalHistoryDetail::create([
                        'fiscal_history_id' => $fiscalHistory->id,
                        'product_id'        => null,
                        'product_name'      => 'Alquiler: ' . ($court?->name ?? 'Cancha'),
                        'quantity'          => $quantity,
                        'vat_status'        => 0,
                        'exempt_amount'     => $priceBs,
                        'iva_amount'        => 0,
                        'total_amount'      => $priceBs,
                        'big_amount'        => $priceBs,
                    ]);
                    continue;
                }

                $product = $detail->product;

                // detail->price_bs y product->price_bs representan siempre el precio unitario NETO (sin IVA)
                $priceBs = (float)($detail->price_bs ?? ($product->price_bs * (1 - (($detail->discount_percentage ?? 0) / 100))));

                $isTaxable = ($product->iva == 1);
                $itemSubtotalBs = $priceBs * $quantity;
                $itemIvaSubtotal = $isTaxable ? ($itemSubtotalBs * 0.16) : 0;
                $itemTotalAmount = $itemSubtotalBs + $itemIvaSubtotal;

                $isZoomItem = !empty($detail->notes) && (
                    str_starts_with($product->barcode ?? '', 'ZOOM-SERVICE') ||
                    str_starts_with($product->name ?? '', 'SERVICIO ZOOM')
                );
                $printedProductName = $isZoomItem ? $detail->notes : $product->name;

                // Insertamos en la tabla de detalles (multiplicado por la cantidad del renglón)
                FiscalHistoryDetail::create([
                    'fiscal_history_id' => $fiscalHistory->id,
                    'product_id'        => $product->id,
                    'product_name'      => $printedProductName,
                    'quantity'          => $quantity,
                    'vat_status'        => $isTaxable ? 1 : 0,
                    'exempt_amount'     => !$isTaxable ? $itemSubtotalBs : 0,
                    'iva_amount'        => $itemIvaSubtotal,
                    'total_amount'      => $itemTotalAmount,
                    'big_amount'        => $itemTotalAmount,
                ]);
            }

            // Si la máquina fiscal configurada es The Factory HKA, emitir impresión directa por Socket TCP
            $generalSetting = \App\Models\GeneralSetting::first();
            if ($generalSetting && $generalSetting->fiscal_machine_type === 'factory') {
                try {
                    $factoryService = app(\App\Contracts\Fiscal\FactoryFiscalServiceInterface::class);
                    $factoryService->printInvoice($fiscalHistory->id);
                } catch (\Exception $ex) {
                    \Illuminate\Support\Facades\Log::warning("[FactoryFiscal] No se pudo imprimir la factura fiscal en tiempo real: " . $ex->getMessage());
                }
            }

            return $fiscalHistory;
        }
        return $fiscalexist;
    }

    /**
     * Crea el comprobante fiscal para una orden (si no existe) y solicita su impresión fiscal.
     *
     * @param int|Order $order
     * @return FiscalHistory
     * @throws \Exception
     */
    public function createAndPrintFiscalInvoice(int|Order $order): FiscalHistory
    {
        if (!$order instanceof Order) {
            $order = Order::with(['details.product', 'details.dish', 'details.court', 'client', 'fiscalHistory'])->findOrFail($order);
        } else {
            $order->loadMissing(['details.product', 'details.dish', 'details.court', 'client', 'fiscalHistory']);
        }

        $normalizedStatus = strtolower((string) ($order->status ?? ''));
        if (in_array($normalizedStatus, ['cancelled', 'abandoned', 'abandonada', 'cancelada'], true)) {
            throw new \Exception('No se puede generar comprobante fiscal para una orden cancelada o abandonada.');
        }

        $spe = ($order->spe_surcharge_rate > 0) ? 1 : 0;

        // Si no tiene historial fiscal, se crea e inicializa la emisión
        if (!$order->fiscalHistory) {
            $fiscalHistory = $this->invoicing($order, $spe);
        } else {
            // Si ya existe, reencolar e intentar la impresión fiscal
            $fiscalHistory = $order->fiscalHistory;
            $fiscalHistory->update(['is_queued' => true]);

            $generalSetting = \App\Models\GeneralSetting::first();
            if ($generalSetting && $generalSetting->fiscal_machine_type === 'factory') {
                try {
                    $factoryService = app(\App\Contracts\Fiscal\FactoryFiscalServiceInterface::class);
                    $factoryService->printInvoice($fiscalHistory->id);
                } catch (\Throwable $ex) {
                    Log::warning("[FactoryFiscal] Reintento de impresión fiscal falló: " . $ex->getMessage());
                }
            }
        }

        return $fiscalHistory->loadMissing(['details', 'user']);
    }

    /**
     * Obtiene la vista previa de los datos fiscales en Bolívares que se generarán para una orden.
     *
     * @param int|Order $order
     * @return array<string, mixed>
     * @throws \Exception
     */
    public function previewFiscalInvoice(int|Order $order): array
    {
        if (!$order instanceof Order) {
            $order = Order::with(['details.product', 'details.dish', 'details.court', 'client', 'fiscalHistory'])->findOrFail($order);
        } else {
            $order->loadMissing(['details.product', 'details.dish', 'details.court', 'client', 'fiscalHistory']);
        }

        $applySpe = ($order->spe_surcharge_rate > 0);
        $spe = $applySpe ? 1 : 0;
        $totalIva = 0;
        $exemptAmount = 0;
        $taxableAmount = 0;
        $client = $order->client;

        $resourceService = app(ResourceService::class);
        $exchangeRate = (float) ($resourceService->getExchangeRate('BS') ?: 1);
        $currencyOfOrder = strtoupper($order->currency ?? 'BS');

        $items = [];
        foreach ($order->details as $detail) {
            if ($detail->product_type === 'dish') {
                $dish = $detail->dish;
                $priceBs = (float) ($detail->price_bs ?? $detail->price);
                $quantity = (float) $detail->quantity;
                $itemSubtotal = $priceBs * $quantity;
                $isDishTaxable = $dish && (bool) $dish->iva;

                if ($isDishTaxable) {
                    $ratePct = ((float) ($dish->tax_rate ?? 16.0)) / 100;
                    $itemIva = $itemSubtotal * $ratePct;
                    $totalIva += $itemIva;
                    $taxableAmount += $itemSubtotal;
                } else {
                    $exemptAmount += $itemSubtotal;
                    $itemIva = 0;
                }

                $items[] = [
                    'name' => $dish?->name ?? 'Plato',
                    'quantity' => $quantity,
                    'price_bs' => round($priceBs, 4),
                    'is_taxable' => $isDishTaxable,
                    'iva_amount_bs' => round($itemIva, 4),
                    'total_amount_bs' => round($itemSubtotal + $itemIva, 4),
                ];
                continue;
            }

            if ($detail->product_type === 'court') {
                $court = $detail->court;
                $priceBs = (float) ($detail->price_bs ?? $detail->price);
                $quantity = (float) $detail->quantity;
                $itemSubtotal = $priceBs * $quantity;
                $exemptAmount += $itemSubtotal;

                $items[] = [
                    'name' => 'Alquiler: ' . ($court?->name ?? 'Cancha'),
                    'quantity' => $quantity,
                    'price_bs' => round($priceBs, 4),
                    'is_taxable' => false,
                    'iva_amount_bs' => 0,
                    'total_amount_bs' => round($itemSubtotal, 4),
                ];
                continue;
            }

            $product = $detail->product;
            $quantity = (float) $detail->quantity;
            $priceBs = (float) ($detail->price_bs ?? ($product ? ($product->price_bs * (1 - (($detail->discount_percentage ?? 0) / 100))) : $detail->price));
            $itemSubtotal = $priceBs * $quantity;
            $isTaxable = $product && ((int) $product->iva === 1);

            if ($isTaxable) {
                $itemIva = $itemSubtotal * 0.16;
                $totalIva += $itemIva;
                $taxableAmount += $itemSubtotal;
            } else {
                $exemptAmount += $itemSubtotal;
                $itemIva = 0;
            }

            $isZoomItem = !empty($detail->notes) && (
                str_starts_with($product?->barcode ?? '', 'ZOOM-SERVICE') ||
                str_starts_with($product?->name ?? '', 'SERVICIO ZOOM')
            );
            $printedProductName = $isZoomItem ? $detail->notes : ($product?->name ?? 'Producto');

            $items[] = [
                'name' => $printedProductName,
                'quantity' => $quantity,
                'price_bs' => round($priceBs, 4),
                'is_taxable' => $isTaxable,
                'iva_amount_bs' => round($itemIva, 4),
                'total_amount_bs' => round($itemSubtotal + $itemIva, 4),
            ];
        }

        $taxableBase = $exemptAmount + $taxableAmount + $totalIva;
        $speRate = $applySpe ? 3.00 : 0.00;
        $speAmountBs = $applySpe ? ($taxableBase * 0.03) : 0.00;
        $totalAmountBs = $taxableBase + $speAmountBs;

        $clientName = $client ? trim($client->name . ' ' . $client->last_name) : 'CLIENTE GENERICO';
        $clientIdentification = $client ? ($client->identification_type . $client->identification) : 'V00000000';
        $clientAddress = $client?->address ?? 'N/A';

        return [
            'order_id' => $order->id,
            'client_name' => $clientName,
            'client_identification' => $clientIdentification,
            'client_address' => $clientAddress,
            'currency' => $currencyOfOrder,
            'exchange_rate' => $exchangeRate,
            'items' => $items,
            'exempt_amount_bs' => round($exemptAmount, 2),
            'taxable_amount_bs' => round($taxableAmount, 2),
            'iva_amount_bs' => round($totalIva, 2),
            'subtotal_bs' => round($taxableBase, 2),
            'spe' => (bool) $spe,
            'spe_surcharge_rate' => $speRate,
            'spe_surcharge_amount_bs' => round($speAmountBs, 2),
            'total_amount_bs' => round($totalAmountBs, 2),
            'has_fiscal_record' => (bool) $order->fiscalHistory,
            'invoice_number' => $order->fiscalHistory?->invoice_number,
        ];
    }

    /**
     * Valida que la suma de los pagos cubra el total de la orden (en la moneda de la orden).
     * Lanza \App\Exceptions\PaymentDiscrepancyException si no coinciden o la suma es menor.
     */
    private function validatePaymentsCoverOrderTotal(Order $order, array $payments, float $moneyReturns): void
    {
        $resourceService = app(ResourceService::class);
        $orderCurrency = strtoupper($order->currency ?? 'USD');
        $generalSettings = \DB::table('general_settings')->first();
        $isFiscalActive = $generalSettings && $generalSettings->fiscal_mode === 'activa';
        $chargeSpeToCustomer = $isFiscalActive && (bool)($generalSettings->enable_ce ?? false);
        $orderTotal = (float) $order->total_amount + ($chargeSpeToCustomer ? (float) ($order->spe_surcharge_amount ?? 0) : 0);

        $rates = [
            'USD' => (float) ($resourceService->getExchangeRate('USD') ?: 1),
            'COP' => (float) ($resourceService->getExchangeRate('COP') ?: 1),
            'BS'  => (float) ($resourceService->getExchangeRate('BS') ?: 1),
        ];

        $isMulticurrency = false;
        if (count($payments) > 1) {
            $currencies = collect($payments)->pluck('currency')->map(fn($c) => strtoupper($c))->unique();
            if ($currencies->count() > 1) {
                $isMulticurrency = true;
            }
        }

        $bcvRate = $rates['BS'] ?? 1.0;
        if ($isMulticurrency) {
            $tolerance = ($orderCurrency === 'COP') ? 12000.0 : (3.0 * $bcvRate); // Margen para absorber diferencias de tasa cruzada
        } else {
            if ($orderCurrency === 'COP') {
                $tolerance = 2500.0;
            } elseif ($orderCurrency === 'BS') {
                // Margen de tolerancia para absorber diferencias de redondeo por renglón acumuladas (hasta 5 BS o 0.01 USD equivalente)
                $tolerance = max(5.0, 0.01 * $bcvRate);
            } else {
                $tolerance = 1.0;
            }
        }

        $sumInOrderCurrency = 0;
        foreach ($payments as $p) {
            $amount = (float) ($p['amount'] ?? 0);
            $currency = strtoupper($p['currency'] ?? 'USD');
            $rate = $rates[$currency] ?? 1;
            
            if ($currency === $orderCurrency) {
                $sumInOrderCurrency += $amount;
            } else {
                $amountInBase = ($currency === 'USD') ? $amount : ($amount / $rate);
                $sumInOrderCurrency += $amountInBase * ($rates[$orderCurrency] ?? 1);
            }
        }
        $changeInOrderCurrency = 0.0;
        if ($moneyReturns > 0) {
            // Si la orden está en USD y el vuelto es un monto alto (como 4900 pesos COP)
            if ($orderCurrency === 'USD' && $moneyReturns > 50) {
                $copRate = (float) ($rates['COP'] ?? 1);
                $changeInOrderCurrency = $copRate > 0 ? ($moneyReturns / $copRate) : $moneyReturns;
            } elseif ($orderCurrency === 'BS' && $moneyReturns > 100) {
                $copRate = (float) ($rates['COP'] ?? 1);
                $bsRate = (float) ($rates['BS'] ?? 1);
                $changeInOrderCurrency = $copRate > 0 ? (($moneyReturns / $copRate) * $bsRate) : $moneyReturns;
            } else {
                $changeInOrderCurrency = $moneyReturns;
            }
        }

        $netPaid = $sumInOrderCurrency - $changeInOrderCurrency;

        // Si el pago neto cubre el total de la orden (o está dentro de la tolerancia permitida), permitir la transacción.
        // Solo bloquear si lo pagado es estrictamente MENOR al total menos la tolerancia.
        if ($netPaid < ($orderTotal - $tolerance)) {
            Log::warning("Discrepancia de pago bloqueada (Monto insuficiente):", [
                'order_id' => $order->id,
                'total_paid' => $sumInOrderCurrency,
                'money_returns' => $moneyReturns,
                'net_paid' => $netPaid,
                'order_total' => $orderTotal,
                'diff' => $orderTotal - $netPaid
            ]);

            throw new \App\Exceptions\PaymentDiscrepancyException(
                $netPaid,
                $orderTotal,
                $orderCurrency,
                'Discrepancia detectada: El pago neto (' . round($netPaid, 2) . ' ' . $orderCurrency . ') es menor al total de la factura (' . round($orderTotal, 2) . ' ' . $orderCurrency . '). Por favor, verifique los montos ingresados.'
            );
        }
    }

    public function complete(Order $orderId, Request $request, $sellerId): array
    {
        DB::beginTransaction();
        try {
            // 1. Idempotencia: si la orden ya está completada, retornar sin reprocesar
            $order = Order::where('id', $orderId->id)->lockForUpdate()->firstOrFail();
            if ($order->status === Order::COMPLETED || $order->status === 'paid') {
                DB::commit();
                $order->load(['seller', 'client', 'details.product']);
                return [
                    'orderCompletada' => $order,
                    'already_completed' => true,
                ];
            }

            // Detección automática: si todos los pagos fueron realizados en una sola moneda distinta a la de la orden, convertir la orden a esa moneda
            if (!empty($request->payments) && is_array($request->payments)) {
                $paymentCurrencies = collect($request->payments)
                    ->pluck('currency')
                    ->filter()
                    ->map(fn($c) => strtoupper($c))
                    ->unique();

                if ($paymentCurrencies->count() === 1) {
                    $singleCurrency = $paymentCurrencies->first();
                    if ($singleCurrency !== strtoupper($orderId->currency)) {
                        $resourceService = app(\App\Services\Resources\ResourceService::class);
                        $tasaCop = (float) ($resourceService->getExchangeRate('COP') ?: 1);
                        $tasaBs = (float) ($resourceService->getExchangeRate('BS') ?: 1);

                        $newTotalAmount = $orderId->total_amount;
                        if ($singleCurrency === 'COP') {
                            $newTotalAmount = ($orderId->currency === 'USD') ? ($orderId->total_amount * $tasaCop) : $orderId->total_amount;
                        } elseif ($singleCurrency === 'BS') {
                            $newTotalAmount = ($orderId->currency === 'USD') ? ($orderId->total_amount * $tasaBs) : $orderId->total_amount;
                        } elseif ($singleCurrency === 'USD') {
                            $newTotalAmount = $orderId->total_amount_usd ?: ($orderId->total_amount / ($orderId->currency === 'COP' ? ($tasaCop ?: 1) : ($tasaBs ?: 1)));
                        }

                        $this->updateordenCurrency($orderId, [
                            'currency' => $singleCurrency,
                            'total_amount' => $newTotalAmount,
                            'total_amount_usd' => $orderId->total_amount_usd ?? ($newTotalAmount / ($tasaCop ?: 1)),
                        ]);
                        $orderId->refresh();
                    }
                }
            }

            // Sincronizar cliente enviado en el cobro para evitar facturas emitidas con un cliente desactualizado
            if ($request->filled('client_id')) {
                $requestedClientId = (int) $request->input('client_id');
                if ((int) $orderId->client_id !== $requestedClientId) {
                    $orderId->client_id = $requestedClientId;
                    $orderId->unsetRelation('client');
                    $orderId->load('client');
                }
            }

            $orderId->status = Order::COMPLETED;
            $orderId->payment_methods = $request->payments;
            $ivaEjecuted = false;

            $generalSettings = DB::table('general_settings')->first();
            $isFiscalActive = $generalSettings && $generalSettings->fiscal_mode === 'activa';

            if ($request->hasFile('prescription_image')) {
                $path = $request->file('prescription_image')->store('recipe', 'public');
                $orderId->url_recipe = $path;
            }

            // Save discount details if provided (optimizado: cargar detalles una vez)
            if ($request->has('items') && !empty($request->items)) {
                $rawItems = $request->items;
                $items = is_string($rawItems) ? json_decode($rawItems, true) : $rawItems;

                if (is_array($items)) {
                    $detailWith = ['product'];
                    if (\Illuminate\Support\Facades\Schema::hasTable('dishes')) {
                        $detailWith[] = 'dish';
                    }
                    $detailsById = $orderId->details()->with($detailWith)->get()->keyBy('id');

                    foreach ($items as $itemData) {
                        $detailId = $itemData['order_detail_id'] ?? null;
                        $detail = $detailId ? $detailsById->get($detailId) : null;
                        if (!$detail) {
                            continue;
                        }
                        if (isset($itemData['quantity'])) {
                            $detail->quantity = $itemData['quantity'];
                        }
                        if ($orderId->currency === 'COP') {
                            $rawItemPrice = (float) ($itemData['price'] ?? 0);
                            $rawBeforeDiscount = (float) ($itemData['price_before_discount'] ?? 0);
                            $tasaCop = (float) (app(\App\Services\Resources\ResourceService::class)->getExchangeRate('COP') ?: 1);
                            $isDishDetail = ($detail->product_type === 'dish' || !empty($detail->dish_id)) && $detail->dish;
                            $designatedCop = $isDishDetail ? (float) ($detail->dish->designated_price_cop ?? 0) : 0.0;

                            // Si es un plato con precio designado en COP y el frontend envió USD (< 100), respetar designated_price_cop
                            if ($isDishDetail && $designatedCop > 0 && $rawItemPrice < 100) {
                                $baseUsd = (float) ($detail->dish->designated_price ?? 0);
                                $unitUsd = (float) ($detail->unit_price_usd ?: $rawItemPrice);
                                $extraUsd = max(0.0, $unitUsd - $baseUsd);
                                $extraCop = $extraUsd > 0 ? (ceil(round($extraUsd * $tasaCop) / 100) * 100) : 0.0;
                                $baseCopPrice = $designatedCop + $extraCop;
                                $discountPct = (float) ($itemData['discount_percentage'] ?? $detail->discount_percentage ?? 0);

                                $detail->price_before_discount = $baseCopPrice;
                                $detail->price = $discountPct > 0
                                    ? ($baseCopPrice * (1 - ($discountPct / 100)))
                                    : $baseCopPrice;
                            } else {
                                // Si el frontend envió el precio en USD (< 100), convertirlo a COP
                                if ($rawItemPrice < 100 && $tasaCop > 1) {
                                    $detail->price = ceil(($rawItemPrice * $tasaCop) / 100) * 100;
                                } else {
                                    $detail->price = $rawItemPrice;
                                }

                                if ($rawBeforeDiscount < 100 && $tasaCop > 1) {
                                    $detail->price_before_discount = ceil(($rawBeforeDiscount * $tasaCop) / 100) * 100;
                                } else {
                                    $detail->price_before_discount = $rawBeforeDiscount;
                                }
                            }
                        } else {
                            $detail->price = ($itemData['price'] ?? 0);
                            $detail->price_before_discount = ($itemData['price_before_discount'] ?? 0);
                        }
                        if (isset($itemData['price_bs'])) {
                            $detail->price_bs = $itemData['price_bs'];
                        }
                        if (isset($itemData['price_before_discount_bs'])) {
                            $detail->price_before_discount_bs = $itemData['price_before_discount_bs'];
                        }
                        if (isset($itemData['discount_percentage'])) {
                            $detail->discount_percentage = $itemData['discount_percentage'];
                            $detail->discount_type = $itemData['discount_type'] ?? null;
                            $detail->discount_source_id = $itemData['discount_source_id'] ?? null;
                        }
                        $detail->save();
                    }
                }
            }


            $isManualChange = filter_var($request->input('manual_change_entry', false), FILTER_VALIDATE_BOOLEAN);
            if ($isManualChange) {
                // Registro manual y combinado de vuelto real entregado por falta de sencillo
                $deliveredUsd = (float) ($request->input('change_delivered_usd', 0));
                $deliveredCop = (float) ($request->input('change_delivered_cop', 0));
                $deliveredBs = (float) ($request->input('change_delivered_bs', 0));
                $surplusUsd = (float) ($request->input('change_rounding_surplus_usd', 0));

                $orderId->change_delivered_usd = $deliveredUsd;
                $orderId->change_delivered_cop = $deliveredCop;
                $orderId->change_delivered_bs = $deliveredBs;
                $orderId->change_rounding_surplus_usd = $surplusUsd;
                $orderId->usd_conversion = $deliveredUsd;
                $orderId->money_returns = $deliveredCop > 0 ? $deliveredCop : ($deliveredBs > 0 ? $deliveredBs : $deliveredUsd);
            } elseif ($request->filled('change_currency_mode')) {
                // Modo de vuelto multimoneda configurado por el cajero
                $mode = strtoupper((string) $request->input('change_currency_mode'));
                $mixedCurrency = strtoupper((string) $request->input('change_mixed_currency', 'COP'));
                if ($mode === 'BS') {
                    $deliveredBs = (float) ($request->input('change_delivered_bs', 0));
                    $orderId->money_returns = $deliveredBs;
                    $orderId->usd_conversion = 0.0;
                    $orderId->change_delivered_bs = $deliveredBs;
                    $orderId->change_delivered_usd = 0.0;
                    $orderId->change_delivered_cop = 0.0;
                } elseif ($mode === 'COP') {
                    // En modo COP el vuelto físico se entrega en pesos; nunca descontar dólares
                    $deliveredCop = (float) ($request->input('change_delivered_cop', 0));
                    $orderId->money_returns = $deliveredCop;
                    $orderId->usd_conversion = (float) ($request->input('changeAmountUSD', 0));
                    $orderId->change_delivered_cop = $deliveredCop;
                    $orderId->change_delivered_usd = 0.0;
                    $orderId->change_delivered_bs = 0.0;
                } elseif ($mode === 'MIXED' && $mixedCurrency === 'BS') {
                    $deliveredBs = (float) ($request->input('change_delivered_bs', 0));
                    $deliveredUsd = (float) ($request->input('change_delivered_usd', 0));
                    $orderId->money_returns = $deliveredBs;
                    $orderId->usd_conversion = $deliveredUsd;
                    $orderId->change_delivered_bs = $deliveredBs;
                    $orderId->change_delivered_usd = $deliveredUsd;
                    $orderId->change_delivered_cop = 0.0;
                } elseif ($mode === 'USD' || $mode === 'MIXED') {
                    $deliveredCop = (float) ($request->input('change_delivered_cop', 0));
                    $deliveredUsd = (float) ($request->input('change_delivered_usd', 0));
                    $orderId->money_returns = $deliveredCop;
                    $orderId->usd_conversion = $deliveredUsd;
                    $orderId->change_delivered_cop = $deliveredCop;
                    $orderId->change_delivered_usd = $deliveredUsd;
                    $orderId->change_delivered_bs = 0.0;
                }
            } else {
                if ($request->has('changeAmountInCop') && (float)$request->changeAmountInCop > 0) {
                    $orderId->money_returns = (float) $request->changeAmountInCop;
                } elseif ($orderId->currency === 'COP') {
                    if (isset($request->changeAmount)) {
                        $resourceService = app(\App\Services\Resources\ResourceService::class);
                        $tasaCop = (float) ($resourceService->getExchangeRate('COP') ?: 1);
                        $rawChange = (float) $request->changeAmount;
                        $orderId->money_returns = ($rawChange < 1000 && $tasaCop > 1) ? round($rawChange * $tasaCop) : $rawChange;
                    }
                } else {
                    if (isset($request->changeAmount)) {
                        $orderId->money_returns = (float) $request->changeAmount;
                    }
                }

                if (isset($request->changeAmountUSD)) {
                    $orderId->usd_conversion = $request->changeAmountUSD;
                }
            }

            $currencies = [];
            foreach ($request->payments as $payment) {
                $method = $payment['method'];
                if ($payment['currency'] == 'USD') {
                    $currencies[] = 'USD';
                } elseif ($payment['currency'] == 'BS') {
                    $currencies[] = 'BS';
                } elseif ($payment['currency'] == 'COP') {
                    $currencies[] = 'COP';
                }
                if ($method === 'binance' || $method === 'paypal') {
                    $currencies[] = 'USD';
                } elseif ($method === 'credit' && empty($payment['currency'])) {
                    $currencies[] = 'USD';
                }
            }

            $uniqueCurrencies = array_unique($currencies);
            $orderId->has_multiple_currencies = (count($uniqueCurrencies) > 1) ? 1 : 0;

            // Bloqueo anti-overselling: cargar y bloquear los lotes de los productos de la orden
            // También cargamos la relación dish para los ítems de tipo plato (restaurante)
            $completeLoad = ['details.product'];
            if (\Illuminate\Support\Facades\Schema::hasTable('dishes')) {
                $completeLoad[] = 'details.dish';
            }
            $orderId->load($completeLoad);
            $productIds = $orderId->details->whereNotIn('product_type', ['dish', 'court'])->pluck('product_id')->unique()->filter()->values()->all();
            
            // Si hay platos, extraer todos los product_id de sus ingredientes y modificadores
            $dishDetails = $orderId->details->where('product_type', 'dish');
            if ($dishDetails->isNotEmpty()) {
                $dishIds = $dishDetails->pluck('dish_id')->unique()->all();
                $ingredientProductIds = DB::table('dish_ingredients')
                    ->whereIn('dish_id', $dishIds)
                    ->pluck('product_id')
                    ->unique()
                    ->all();
                
                $modifierDetailIds = $dishDetails->pluck('id')->all();
                $modifierProductIds = DB::table('order_detail_modifiers')
                    ->whereIn('order_detail_id', $modifierDetailIds)
                    ->whereNotNull('product_id')
                    ->pluck('product_id')
                    ->unique()
                    ->all();

                $productIds = array_unique(array_merge($productIds, $ingredientProductIds, $modifierProductIds));
            }

            $lotsByProduct = collect();
            if (!empty($productIds)) {
                $lockedLots = ProductLot::available()
                    ->whereIn('product_id', $productIds)
                    ->where('quantity', '>', 0)
                    ->orderBy('expiration_date')
                    ->lockForUpdate()
                    ->get();
                $lotsByProduct = $lockedLots->groupBy('product_id');
            }

            foreach ($orderId->details as $detail) {
                // Las canchas son servicios sin inventario — omitir descuento de stock
                if ($detail->product_type === 'court') {
                    continue;
                }

                if ($detail->product_type === 'dish') {
                    $dish = \App\Models\Dish::with('ingredients')->findOrFail($detail->dish_id);
                    $detail->load(['modifiers.option.group']);

                    // Construir consumo por producto considerando modificadores add, remove y substitute
                    $effectiveIngredients = [];
                    foreach ($dish->ingredients as $ingredient) {
                        $effectiveIngredients[$ingredient->id] = [
                            'product' => $ingredient,
                            'portion' => (float)$ingredient->pivot->portion,
                        ];
                    }

                    foreach ($detail->modifiers as $mod) {
                        if (!$mod->product_id) continue;
                        $mType = $mod->modifier_type instanceof \App\Enums\ModifierTypeEnum ? $mod->modifier_type->value : (string)$mod->modifier_type;
                        $baseProductId = $mod->base_product_id ?? ($mod->option?->group?->base_product_id ?? null);
                        $modPortion = (float)$mod->portion;

                        if ($mType === 'substitute' || (!empty($baseProductId) && isset($effectiveIngredients[$baseProductId]))) {
                            $recipeBasePortion = isset($effectiveIngredients[$baseProductId]) ? $effectiveIngredients[$baseProductId]['portion'] : 0;
                            $portionToUse = $modPortion > 0 ? $modPortion : $recipeBasePortion;

                            // Eliminar el insumo base sustituido de la receta para no descontarlo
                            if (!empty($baseProductId) && isset($effectiveIngredients[$baseProductId])) {
                                unset($effectiveIngredients[$baseProductId]);
                            }

                            // Añadir el insumo sustituto (sabor) con la misma porción de la receta
                            if (isset($effectiveIngredients[$mod->product_id])) {
                                $effectiveIngredients[$mod->product_id]['portion'] += $portionToUse;
                            } else {
                                $pObj = \App\Models\Product::find($mod->product_id);
                                if ($pObj) {
                                    $effectiveIngredients[$mod->product_id] = [
                                        'product' => $pObj,
                                        'portion' => $portionToUse,
                                    ];
                                }
                            }
                        } elseif ($mType === 'remove') {
                            if (isset($effectiveIngredients[$mod->product_id])) {
                                if ($modPortion <= 0) {
                                    unset($effectiveIngredients[$mod->product_id]);
                                } else {
                                    $effectiveIngredients[$mod->product_id]['portion'] = max(0, $effectiveIngredients[$mod->product_id]['portion'] - $modPortion);
                                    if ($effectiveIngredients[$mod->product_id]['portion'] <= 0) {
                                        unset($effectiveIngredients[$mod->product_id]);
                                    }
                                }
                            }
                        } elseif ($mType === 'add') {
                            if (isset($effectiveIngredients[$mod->product_id])) {
                                $effectiveIngredients[$mod->product_id]['portion'] += $modPortion;
                            } else {
                                $pObj = \App\Models\Product::find($mod->product_id);
                                if ($pObj) {
                                    $effectiveIngredients[$mod->product_id] = [
                                        'product' => $pObj,
                                        'portion' => $modPortion,
                                    ];
                                }
                            }
                        }
                    }

                    foreach ($effectiveIngredients as $ingData) {
                        $ingredient = $ingData['product'];
                        $portionToUse = $ingData['portion'];
                        $presentation = $ingredient->presentation > 0 ? $ingredient->presentation : 1;
                        $quantityToReduce = ($portionToUse * $detail->quantity) / $presentation;
                        $lots = $lotsByProduct->get($ingredient->id, collect())->sortBy('expiration_date')->values();
                        
                        foreach ($lots as $lot) {
                            if ($quantityToReduce <= 0) {
                                break;
                            }
                            
                            $taken = 0;
                            if ($lot->quantity >= $quantityToReduce) {
                                $taken = $quantityToReduce;
                                $lot->quantity -= $quantityToReduce;
                                ProductLot::withoutEvents(function () use ($lot) {
                                    $lot->save();
                                });
                                $quantityToReduce = 0;
                            } else {
                                $taken = $lot->quantity;
                                $quantityToReduce -= $lot->quantity;
                                $lot->quantity = 0;
                                ProductLot::withoutEvents(function () use ($lot) {
                                    $lot->save();
                                });
                            }
                            
                            $globalStockAfter = (float) ProductLot::available()->where('product_id', $ingredient->id)->sum('quantity');

                            \App\Models\InventoryMovement::create([
                                'product_id' => $ingredient->id,
                                'product_lot_id' => $lot->id,
                                'movement_type' => 'sale',
                                'quantity' => -$taken,
                                'invoice_id' => null,
                                'supplier_id' => null,
                                'order_id' => $orderId->id,
                                'dish_id' => $dish->id,
                                'user_id' => $orderId->seller_id,
                                'stock_before' => $globalStockAfter + $taken,
                                'stock_after' => $globalStockAfter,
                                'movement_date' => \Carbon\Carbon::now(),
                            ]);
                        }
                        
                        if ($quantityToReduce > 0) {
                            $fallbackLot = ProductLot::available()->where('product_id', $ingredient->id)->first();
                            if (!$fallbackLot) {
                                $fallbackLot = ProductLot::create([
                                    'product_id' => $ingredient->id,
                                    'lot_number' => 'S/L',
                                    'expiration_date' => \Carbon\Carbon::now()->addYears(5)->toDateString(),
                                    'quantity' => 0,
                                    'unit_cost' => $ingredient->unit_cost ?? 0,
                                ]);
                            }
                            
                            $fallbackLot->quantity -= $quantityToReduce;
                            ProductLot::withoutEvents(function () use ($fallbackLot) {
                                $fallbackLot->save();
                            });
                            
                            $globalStockAfterFallback = (float) ProductLot::available()->where('product_id', $ingredient->id)->sum('quantity');

                            \App\Models\InventoryMovement::create([
                                'product_id' => $ingredient->id,
                                'product_lot_id' => $fallbackLot->id,
                                'movement_type' => 'sale',
                                'quantity' => -$quantityToReduce,
                                'invoice_id' => null,
                                'supplier_id' => null,
                                'order_id' => $orderId->id,
                                'dish_id' => $dish->id,
                                'user_id' => $orderId->seller_id,
                                'stock_before' => $globalStockAfterFallback + $quantityToReduce,
                                'stock_after' => $globalStockAfterFallback,
                                'movement_date' => \Carbon\Carbon::now(),
                            ]);
                            
                            $quantityToReduce = 0;
                        }
                    }
                } else {
                    $quantityToReduce = (float) $detail->quantity;
                    $quantityExpiration = 0;
                    $lots = $lotsByProduct->get($detail->product_id, collect())->sortBy('expiration_date')->values();
                    if (!empty($detail->product_variant_id) && \Illuminate\Support\Facades\Schema::hasColumn('product_lots', 'product_variant_id')) {
                        $lots = $lots->where('product_variant_id', (int) $detail->product_variant_id)->values();
                    }

                    foreach ($lots as $lot) {
                        if ($quantityToReduce <= 0) {
                            break;
                        }

                        $taken = 0;
                        //  dd($lot->quantity >= $quantityToReduce);
                        if ($lot->quantity >= $quantityToReduce) {
                            $taken = $quantityToReduce;
                            $lot->quantity -= $quantityToReduce;
                            ProductLot::withoutEvents(function () use ($lot) {
                                $lot->save();
                            });
                            $quantityToReduce = 0;
                        } else {
                            $taken = $lot->quantity;
                            $quantityToReduce -= $lot->quantity;
                            $lot->quantity = 0;
                            ProductLot::withoutEvents(function () use ($lot) {
                                $lot->save();
                            });
                        }

                        $globalStockAfter = (float) ProductLot::available()
                            ->where('product_id', $detail->product_id)
                            ->sum('quantity');

                        // Registrar el movimiento de inventario con el lote exacto vendido
                        $saleMovementData = [
                            'product_id' => $detail->product_id,
                            'product_lot_id' => $lot->id,
                            'movement_type' => 'sale',
                            'quantity' => -$taken,
                            'invoice_id' => null,
                            'supplier_id' => null,
                            'order_id' => $orderId->id,
                            'user_id' => $orderId->seller_id,
                            'stock_before' => $globalStockAfter + $taken,
                            'stock_after' => $globalStockAfter,
                            'movement_date' => \Carbon\Carbon::now(),
                        ];
                        if (\Illuminate\Support\Facades\Schema::hasColumn('inventory_movements', 'product_variant_id')) {
                            $saleMovementData['product_variant_id'] = $detail->product_variant_id ?? null;
                        }
                        \App\Models\InventoryMovement::create($saleMovementData);


                        // Check if this lot is expiring (within 6 months)
                        if ($lot->expiration_date) {
                            $expDate = Carbon::parse($lot->expiration_date);
                            $sixMonthsLimit = Carbon::now()->addMonths(6);
                            if ($expDate->lt($sixMonthsLimit)) {
                                $quantityExpiration += $taken;
                            }
                        }
                    }

                    if ($quantityToReduce > 0) {
                        $product = $detail->product;
                        $productName = $product?->name ?? 'Producto';
                        $available = $product ? (float) $product->lots->sum('quantity') : 0;
                        throw new InsufficientStockException(
                            $productName,
                            $available,
                            (float) $detail->quantity,
                            "No hay suficiente stock para '{$productName}'. Disponible: {$available}, solicitado: {$detail->quantity}."
                        );
                    }

                    // Save quantity_expiration
                    if ($quantityExpiration > 0) {
                        $detail->quantity_expiration = $quantityExpiration;
                        $detail->save();
                    }

                    if (!empty($detail->product_variant_id)) {
                        app(\App\Services\Inventory\VariantStockService::class)
                            ->syncVariantStockFromLots((int) $detail->product_variant_id);
                    }
                }
            }

            // Recalcular totales desde los detalles en BD (no confiar en el cliente)
            $orderId->updateTotals();
            $orderId->total_amount_usd = $orderId->details->sum(function ($d) {
                $qty = (float) ($d->quantity ?? 0);
                $unitUsd = (float) ($d->unit_price_usd ?? 0);
                $isTaxable = false;
                $taxMultiplier = 1.0;
                if ($d->product_type === 'dish' && $d->dish && (bool)$d->dish->iva) {
                    $isTaxable = true;
                    $taxMultiplier = 1 + (((float)($d->dish->tax_rate ?? 16.0)) / 100);
                } elseif ($d->product_type !== 'dish' && $d->product_type !== 'court' && ((int) ($d->product?->iva ?? 0) === 1)) {
                    $isTaxable = true;
                    $taxMultiplier = 1.16;
                }
                return ($unitUsd * $qty) * ($isTaxable ? $taxMultiplier : 1.0);
            });

            // Determinar si aplica Recargo Sujeto Pasivo Especial (CE / IGTF 3%)
            $currency = strtoupper($orderId->currency);
            $isForeignCurrency = in_array($currency, ['USD', 'COP']);
            $isCeEnabled = $generalSettings && (bool) ($generalSettings->enable_ce ?? false);
            $chargeSpeToCustomer = $isFiscalActive && $isCeEnabled;
            
            $hasIvaItems = $orderId->details->contains(function ($detail) {
                if ($detail->product_type === 'dish') {
                    return $detail->dish && (bool)$detail->dish->iva;
                }
                return optional($detail->product)->iva == 1;
            });

            // Determinar si aplica Recargo Sujeto Pasivo Especial (CE / IGTF 3%)
            $applySpe = false;
            if ($isForeignCurrency && $isCeEnabled) {
                $applySpe = true;
            }

            if ($applySpe) {
                $orderId->spe_surcharge_rate = 3.00;
                $orderId->spe_surcharge_amount = round($orderId->total_amount * 0.03, 2);
            } else {
                $orderId->spe_surcharge_rate = 0.00;
                $orderId->spe_surcharge_amount = 0.00;
            }

            // Detección de pago por crédito
            $hasCreditInRequest = filter_var($request->credit, FILTER_VALIDATE_BOOLEAN) || 
                collect($request->payments)->contains(function ($payment) {
                    $method = is_array($payment) ? ($payment['method'] ?? '') : ($payment->method ?? '');
                    return in_array(strtolower((string) $method), ['credit', 'cashea']);
                });

            // Si incluye crédito, sincronizar el renglón de crédito al monto exacto restante de la orden para evitar discrepancias por recálculo
            if ($hasCreditInRequest && !empty($request->payments) && is_array($request->payments)) {
                $orderTotalCalculated = (float) $orderId->total_amount + ($chargeSpeToCustomer ? (float) ($orderId->spe_surcharge_amount ?? 0) : 0);
                $orderCurrency = strtoupper($orderId->currency ?? 'USD');
                $resourceService = app(ResourceService::class);
                $rates = [
                    'USD' => (float) ($resourceService->getExchangeRate('USD') ?: 1),
                    'COP' => (float) ($resourceService->getExchangeRate('COP') ?: 1),
                    'BS'  => (float) ($resourceService->getExchangeRate('BS') ?: 1),
                ];

                $otherPaymentsTotal = 0;
                $paymentsList = $request->payments;
                foreach ($paymentsList as $p) {
                    $m = strtolower((string) ($p['method'] ?? ''));
                    if ($m !== 'credit') {
                        $amt = (float) ($p['amount'] ?? 0);
                        $cur = strtoupper($p['currency'] ?? 'USD');
                        $rate = $rates[$cur] ?? 1;
                        $amtInBase = ($cur === 'USD') ? $amt : ($amt / $rate);
                        $otherPaymentsTotal += $amtInBase * ($rates[$orderCurrency] ?? 1);
                    }
                }

                $creditNeeded = max(0, $orderTotalCalculated - $otherPaymentsTotal);

                foreach ($paymentsList as $idx => $p) {
                    $m = strtolower((string) ($p['method'] ?? ''));
                    if ($m === 'credit') {
                        $payCurrency = strtoupper($p['currency'] ?? $orderCurrency);
                        if ($payCurrency === $orderCurrency) {
                            $paymentsList[$idx]['amount'] = round($creditNeeded, 2);
                        } else {
                            $rateOrder = $rates[$orderCurrency] ?? 1;
                            $ratePay = $rates[$payCurrency] ?? 1;
                            $neededInUsd = ($orderCurrency === 'USD') ? $creditNeeded : ($creditNeeded / ($rateOrder ?: 1));
                            $neededInPayCurrency = ($payCurrency === 'USD') ? $neededInUsd : ($neededInUsd * $ratePay);
                            $paymentsList[$idx]['amount'] = round($neededInPayCurrency, 2);
                        }
                        $paymentsList[$idx]['currency'] = $payCurrency;
                    }
                }

                $request->merge(['payments' => $paymentsList]);
                $orderId->payment_methods = $paymentsList;
            }

            // Validación de integridad financiera: el neto (pagos - vuelto) debe ser igual al total (incluyendo recargos)
            $this->validatePaymentsCoverOrderTotal($orderId, $request->payments, (float) ($request->changeAmount ?? 0));

            $orderId->taxable_base = $orderId->total_amount;
            $orderId->order_date = Carbon::now();

            // Now save the order - this will trigger OrderObserver which calls handleOrderMovement
            // The sale movement will be created, and then when ProductLotObserver fires (if withoutEvents didn't work),
            // it will see the recent sale movement and skip creating expired/adjustment movements
            $orderId->save();

            $balancePayment = collect($request->payments)->firstWhere('method', 'balance');
            if ($balancePayment) {
                $client = $orderId->client;
                $client->balance -= (float) ($balancePayment['amount'] ?? 0);
                $client->save();
            }

            if ($hasCreditInRequest) {
                // Registrar el crédito con el monto equivalente en USD (moneda base de la tabla credits)
                $creditPaymentItem = collect($request->payments)->first(function ($p) {
                    return strtolower((string)($p['method'] ?? '')) === 'credit';
                });
                $rawCreditAmount = $creditPaymentItem ? (float) ($creditPaymentItem['amount'] ?? 0) : (float) $orderId->total_amount;
                $creditCurrency = strtoupper($creditPaymentItem['currency'] ?? $orderId->currency ?? 'USD');

                $creditAmountUsd = $rawCreditAmount;
                if ($creditCurrency !== 'USD') {
                    $resourceService = app(ResourceService::class);
                    $rate = (float) ($resourceService->getExchangeRate($creditCurrency) ?: 1);
                    if ($rate > 0) {
                        $creditAmountUsd = round($rawCreditAmount / $rate, 2);
                    }
                }

                                    $casheaPaymentItem = collect($request->payments)->first(function ($p) {
                        return strtolower((string)($p['method'] ?? '')) === 'cashea';
                    });
                    $isCasheaCredit = !empty($casheaPaymentItem);
                    $targetPaymentItem = $casheaPaymentItem ?: $creditPaymentItem;
                    
                    $rawTargetAmount = $targetPaymentItem ? (float) ($targetPaymentItem['amount'] ?? 0) : (float) $orderId->total_amount;
                    $targetCurrency = strtoupper($targetPaymentItem['currency'] ?? $orderId->currency ?? 'USD');
                    $targetAmountUsd = $rawTargetAmount;
                    if ($targetCurrency !== 'USD') {
                        $resourceService = app(ResourceService::class);
                        $rate = (float) ($resourceService->getExchangeRate($targetCurrency) ?: 1);
                        if ($rate > 0) {
                            $targetAmountUsd = round($rawTargetAmount / $rate, 2);
                        }
                    }

                    if ($targetAmountUsd > 0) {
                        $generalSettings = \DB::table('general_settings')->first();
                        $resourceService = app(ResourceService::class);
                        $creditClientId = $request->client_id ?? $orderId->client_id;
                        $creditClient = $creditClientId ? \App\Models\Client::find($creditClientId) : null;

                        if (!$isCasheaCredit) {
                            if (!$creditClient) {
                                throw new \InvalidArgumentException('Debe seleccionar un cliente registrado para vender a crédito.');
                            }

                            $fullNameLower = mb_strtolower(trim("{$creditClient->name} {$creditClient->last_name}"));
                            if (str_contains($fullNameLower, 'consumidor final') || $creditClient->identification === '00000000') {
                                throw new \InvalidArgumentException('No se puede otorgar crédito a Consumidor Final. Seleccione o registre el cliente.');
                            }

                            $isAdminUser = Auth::user()?->role_id === 1;
                            $overrideApproved = filter_var($request->input('credit_override_approved', false), FILTER_VALIDATE_BOOLEAN);

                            if (!$isAdminUser && !$overrideApproved) {
                                $creditLimit = (float) ($creditClient->credit_limit_usd ?? 0);
                                if ($creditLimit > 0) {
                                    $currentDebt = (float) Credit::where('client_id', $creditClient->id)
                                        ->where('status', 'Active')
                                        ->sum('pending_amount');

                                    if (($currentDebt + $targetAmountUsd) > $creditLimit) {
                                        $available = max(0, round($creditLimit - $currentDebt, 2));
                                        throw new \InvalidArgumentException(
                                            "El crédito supera el límite configurado ($" . number_format($creditLimit, 2) . "). Disponible: $" . number_format($available, 2) . "."
                                        );
                                    }
                                }
                            }
                        }

                        $installmentsCount = $isCasheaCredit ? (int)($targetPaymentItem['installments_count'] ?? ($generalSettings->cashea_installments_count ?? 3)) : 1;
                        $installmentDays = $isCasheaCredit ? (int)($generalSettings->cashea_installment_days ?? 14) : 0;
                        $initialPaymentUsd = 0;
                    if ($isCasheaCredit) {
                        // Calcular suma en USD de todos los pagos que NO sean cashea
                        foreach ($request->payments as $p) {
                            if (strtolower((string)($p['method'] ?? '')) !== 'cashea') {
                                $pAmt = (float)($p['amount'] ?? 0);
                                $pCur = strtoupper($p['currency'] ?? 'USD');
                                if ($pCur === 'USD') {
                                    $initialPaymentUsd += $pAmt;
                                } else {
                                    $pRate = (float)($resourceService->getExchangeRate($pCur) ?: 1);
                                    if ($pRate > 0) $initialPaymentUsd += round($pAmt / $pRate, 2);
                                }
                            }
                        }
                        if ($initialPaymentUsd <= 0 && isset($targetPaymentItem['initial_payment_usd'])) {
                            $initialPaymentUsd = (float)$targetPaymentItem['initial_payment_usd'];
                        }
                    }
                        $standardDays = (int) ($creditClient?->default_credit_days ?? ($generalSettings->default_credit_days ?? 0));
                        $nextDueDate = $isCasheaCredit
                            ? Carbon::now()->addDays($installmentDays)
                            : ($standardDays > 0 ? Carbon::now()->addDays($standardDays) : null);

                        $exchangeRateIssue = (float) ($resourceService->getExchangeRate('BS') ?: 0);

                        $newCredit = Credit::create([
                            'client_id' => $creditClientId,
                            'order_id' => $orderId->id,
                            'credit_amount' => $targetAmountUsd,
                            'pending_amount' => $targetAmountUsd,
                            'credit_date' => Carbon::now(),
                            'status' => 'Active',
                            'credit_type' => $isCasheaCredit ? 'cashea' : 'standard',
                            'cashea_order_reference' => $isCasheaCredit ? ($targetPaymentItem['reference'] ?? ($request->cashea_reference ?? null)) : null,
                            'initial_payment_usd' => $initialPaymentUsd,
                            'installments_count' => $installmentsCount,
                            'next_due_date' => $nextDueDate,
                            'exchange_rate_issue' => $exchangeRateIssue > 0 ? $exchangeRateIssue : null,
                        ]);

                        if ($isCasheaCredit && $installmentsCount > 0) {
                            $installmentAmountUsd = round($targetAmountUsd / $installmentsCount, 2);
                            for ($i = 1; $i <= $installmentsCount; $i++) {
                                $currentAmount = ($i === $installmentsCount) 
                                    ? ($targetAmountUsd - ($installmentAmountUsd * ($installmentsCount - 1))) 
                                    : $installmentAmountUsd;

                                \App\Models\CreditInstallment::create([
                                    'credit_id' => $newCredit->id,
                                    'installment_number' => $i,
                                    'amount_usd' => $currentAmount,
                                    'paid_amount_usd' => 0,
                                    'due_date' => Carbon::now()->addDays($i * $installmentDays),
                                    'status' => 'Pending',
                                ]);
                            }
                        }
                    }
            }


            /*if ($isFiscalActive) {
                $this->invoicing($orderId, $request->spe);
                $ivaEjecuted = true;
            } else if ($request->generate_invoice) {
                $this->invoicing($orderId, $request->spe);
                $ivaEjecuted = true;
            }*/

            // Determinar si se genera la factura fiscal:
            // - Modo Activo: Emisión total del 100% de las ventas regulares
            // - Modo Demo:
            //   1. Moneda es Bolívares (BS)
            //   2. Tiene productos con IVA gravado
            //   3. El vendedor marcó "generar factura" explícitamente en el request
            //   4. Se aplicó CE/SPE (con CE activo en divisas)
            $skipFiscal = filter_var($request->input('skip_fiscal', false), FILTER_VALIDATE_BOOLEAN);
            $shouldInvoice = !$skipFiscal && ($isFiscalActive || ($currency === 'BS') || $hasIvaItems || $request->generate_invoice || $applySpe);

            if ($shouldInvoice) {
                $this->invoicing($orderId, $request->spe);
                $ivaEjecuted = true;
            }

            /*if (!$ivaEjecuted) {
                foreach ($orderId->details as $detail) {
                    if ($detail->product) {
                        if (!$request->generate_invoice) {
                            if (($orderId->currency == "BS" || $detail->product->iva == 1) && !$ivaEjecuted) {
                                $this->invoicing($orderId, $request->spe);
                                $ivaEjecuted = true;
                            }
                        }
                    }
                }
            }*/

            DB::table('order_details')->where('order_id', $orderId->id)->update(['updated_at' => Carbon::now()]);
            $current_cash = CashClosing::where('status', CashClosing::OPEN)->where('seller_id', $orderId->seller_id)->first();
            if (!$current_cash) {
                throw new \Exception('No se encontró un cierre de caja abierto para el vendedor. Debe abrir caja antes de completar la venta.');
            }

            // Vincular la orden con el cierre de caja abierto donde realmente se cobró
            if ((int) $orderId->cash_closing_id !== (int) $current_cash->id) {
                $orderId->cash_closing_id = $current_cash->id;
                $orderId->save();
            }

            // Usar montos validados: el total de la orden (calculado en servidor) para crédito;
            // los montos por método se validaron en validatePaymentsCoverOrderTotal
            $orderTotal = (float) $orderId->total_amount;
            $orderCurrency = strtoupper($orderId->currency);

            foreach ($request->payments as $payment) {
                $method = $payment['method'] ?? null;
                $amount = (float) ($payment['amount'] ?? 0);

                if (isset($method)) {
                    switch ($method) {
                        case 'cash':
                            $payCurr = strtoupper($payment['currency'] ?? $orderCurrency);
                            if ($payCurr === 'COP') {
                                $copPortion = ($orderCurrency === 'COP' && (count($request->payments) === 1 || $amount >= $orderTotal))
                                    ? $orderTotal
                                    : ($orderCurrency === 'COP' ? min($amount, $orderTotal) : $amount);
                                $current_cash->cop_cash += $copPortion;
                            } elseif ($payCurr === 'BS') {
                                $current_cash->bs_cash += $amount;
                            } else {
                                $current_cash->usd_cash += $amount;
                            }
                            break;
                        case 'cash_usd':
                            $current_cash->usd_cash += $amount;
                            break;
                        case 'binance':
                            $current_cash->usd_binance += $amount;
                            break;
                        case 'paypal':
                            $current_cash->usd_paypal += $amount;
                            break;
                        case 'credit':
                            $payCurr = strtoupper($payment['currency'] ?? $orderCurrency);
                            if ($payCurr === 'USD') {
                                $current_cash->usd_credit += ($amount > 0 ? $amount : $orderTotal);
                            } else {
                                $resourceService = app(ResourceService::class);
                                $rate = (float) ($resourceService->getExchangeRate($payCurr) ?: 1);
                                $rawCred = $amount > 0 ? $amount : $orderTotal;
                                $current_cash->usd_credit += ($rate > 0) ? round($rawCred / $rate, 2) : $rawCred;
                            }
                            break;
                        case 'cashea':
                            $payCurr = strtoupper($payment['currency'] ?? $orderCurrency);
                            if ($payCurr === 'USD') {
                                $current_cash->usd_cashea_credit += ($amount > 0 ? $amount : $orderTotal);
                            } else {
                                $resourceService = app(ResourceService::class);
                                $rate = (float) ($resourceService->getExchangeRate($payCurr) ?: 1);
                                $rawCred = $amount > 0 ? $amount : $orderTotal;
                                $current_cash->usd_cashea_credit += ($rate > 0) ? round($rawCred / $rate, 2) : $rawCred;
                            }
                            break;
                        case 'cash_bs':
                            $current_cash->bs_cash += $amount;
                            break;
                        case 'mobile_payment':
                            $current_cash->bs_mobile += $amount;
                            break;
                        case 'biopago':
                            $current_cash->bs_biopago += $amount;
                            break;
                        case 'bank_transfer_bs':
                            $current_cash->bs_transfer += $amount;
                            break;
                        case 'debit_card':
                            $current_cash->bs_card_debito += $amount;
                            break;
                        case 'credit_card':
                            $current_cash->bs_card_credit += $amount;
                            break;
                        case 'cash_cop':
                            if ($orderCurrency === 'COP') {
                                // En ventas en COP se acumula estrictamente el valor neto de la orden ($orderTotal) sin importar el billete ingresado
                                $copPortion = (count($request->payments) === 1 || $amount >= $orderTotal) ? $orderTotal : min($amount, $orderTotal);
                                $current_cash->cop_cash += $copPortion;
                            } else {
                                $current_cash->cop_cash += $amount;
                            }
                            break;
                        case 'bank_transfer':
                            $current_cash->cop_transfer += $amount;
                            break;
                        case 'balance':
                            $current_cash->usd_balance += $amount;
                            break;
                    }
                }
            }


            // Descontar el vuelto entregado en efectivo según las monedas efectivamente entregadas
            $moneyReturns = (float) ($orderId->money_returns ?? 0);
            $changeAmountUSD = (float) ($request->changeAmountUSD ?? 0);
            $hasExplicitChange = $isManualChange || $request->filled('change_currency_mode');
            $explicitMode = strtoupper((string) $request->input('change_currency_mode', ''));
            $allowUsdChangeDeduction = $isManualChange || in_array($explicitMode, ['USD', 'MIXED'], true);
            $isCopEnabled = $this->isCopCurrencyEnabled();

            if ($hasExplicitChange) {
                // Descuento exacto por cada moneda entregada sin restar de USD si el modo no es USD/MIXED/manual
                $deliveredUsd = (float) ($orderId->change_delivered_usd ?? 0);
                $deliveredCop = (float) ($orderId->change_delivered_cop ?? 0);
                $deliveredBs = (float) ($orderId->change_delivered_bs ?? 0);

                if ($deliveredUsd > 0 && $allowUsdChangeDeduction) {
                    $current_cash->usd_cash -= $deliveredUsd;
                }
                if ($deliveredBs > 0) {
                    $current_cash->bs_cash -= $deliveredBs;
                }
                if ($deliveredCop > 0 && $orderCurrency !== 'COP' && $isCopEnabled) {
                    // Registrar trazabilidad en cop_conversion sin llevar cop_cash a negativo si no hay efectivo COP en gaveta
                    $current_cash->cop_cash = max(0.0, (float) $current_cash->cop_cash - $deliveredCop);
                    $current_cash->cop_conversion += $deliveredCop;
                }
            } elseif ($moneyReturns > 0 || $changeAmountUSD > 0) {
                if ($orderCurrency === 'COP') {
                    // Para ventas en COP ya se acumuló el valor neto directo de la compra en cop_cash
                } elseif ($orderCurrency === 'BS') {
                    $current_cash->bs_cash -= $moneyReturns;
                } elseif ($orderCurrency === 'USD') {
                    $copChangeAmount = 0;
                    if ($isCopEnabled) {
                        if ($request->has('changeAmountInCop') && (float)$request->changeAmountInCop > 0) {
                            $copChangeAmount = (float) $request->changeAmountInCop;
                        } elseif ($moneyReturns > 100) {
                            $copChangeAmount = $moneyReturns;
                        } elseif ($changeAmountUSD > 0 && (float)($request->changeAmount ?? 0) > 0) {
                            $resourceService = app(\App\Services\Resources\ResourceService::class);
                            $copRate = (float) ($resourceService->getExchangeRate('COPC') ?: ($resourceService->getExchangeRate('COP') ?: 1));
                            $copChangeAmount = floor(($changeAmountUSD * $copRate) / 100) * 100;
                        }
                    }

                    if ($copChangeAmount > 0 && $isCopEnabled) {
                        // Vuelto otorgado en COP para un pago recibido en USD sin llevar cop_cash a negativo
                        $current_cash->cop_cash = max(0.0, (float) $current_cash->cop_cash - $copChangeAmount);
                        $current_cash->cop_conversion += $copChangeAmount;
                        $current_cash->usd_conversion += $changeAmountUSD;
                    } else {
                        // Vuelto otorgado directamente en USD
                        $vueltoUSD = $changeAmountUSD > 0 ? $changeAmountUSD : $moneyReturns;
                        $current_cash->usd_cash -= $vueltoUSD;
                    }
                }
            }

            // Recalcular todos los totales usando la lógica unificada en el modelo
            $current_cash->closing_date = Carbon::now();
            $current_cash->recalculateTotals();


            /*$reservedOrder = Order::where('seller_id', $sellerId)
                ->where('status', Order::RESERVED)
                ->first();*/


            $newPendingOrder = null;

            /*if ($reservedOrder) {
                $reservedOrder->status = Order::PENDING;
                $reservedOrder->save();
                $reservedOrder->load('seller', 'client', 'details.product');
                $newPendingOrder = $reservedOrder;
            }*/

            $finalLoad = ['seller', 'client', 'details.product'];
            if (\Illuminate\Support\Facades\Schema::hasTable('dishes')) {
                $finalLoad[] = 'details.dish';
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('courts')) {
                $finalLoad[] = 'details.court';
            }
            // Si la orden provenía de una precotización, marcarla como cobrada y vincular la orden
            if ($orderId->quotation_id) {
                \App\Models\Quotation::where('id', $orderId->quotation_id)
                    ->where('status', '!=', \App\Enums\QuotationStatus::COMPLETED->value)
                    ->update([
                        'status' => \App\Enums\QuotationStatus::COMPLETED->value,
                        'order_id' => $orderId->id,
                        'completed_at' => now(),
                        'locked_by' => null,
                        'locked_at' => null,
                    ]);
            }

            $orderId->load($finalLoad);
            DB::commit();
            return [
                //'order' => $newPendingOrder,
                'orderCompletada' => $orderId,
            ];
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Error al completar la orden: ' . $e->getMessage(), [
                'order_id' => $orderId->id,
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    public function reserveOrder(Order $order, $sellerId): array
    {
        DB::beginTransaction();
        try {

            $generalSettings = DB::table('general_settings')->first();
            $isRestaurant = $generalSettings && $generalSettings->business_type === 'restaurant';

            if (!$isRestaurant) {
                $alreadyReserved = Order::where('seller_id', $sellerId)
                    ->where('status', Order::RESERVED)
                    ->where('id', '!=', $order->id)
                    ->lockForUpdate()
                    ->exists();

                if ($alreadyReserved) {
                    throw new \Exception("Ya tienes una orden reservada. No puedes tener dos al mismo tiempo.");
                }
            }

            $order->status = Order::RESERVED;
            $order->save();
            $order->load('seller', 'client', 'details.product');

            DB::commit();
            return [
                'reserved_order' => $order,
            ];
        } catch (\Throwable $e) {

            DB::rollBack();
            Log::error('Error al reservar la orden: ' . $e->getMessage(), [
                'order_id' => $order->id,
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }



    public function reserveAndAddOrder(Order $order, $sellerId): array
    {
        try {
            return DB::transaction(function () use ($order, $sellerId) {
                $previouslyReserved = Order::where('seller_id', $sellerId)
                    ->where('status', Order::RESERVED)
                    ->where('id', '!=', $order->id)
                    ->lockForUpdate()
                    ->first();

                if ($previouslyReserved) {
                    $previouslyReserved->status = Order::PENDING;
                    $previouslyReserved->save();
                }

                $order->status = Order::RESERVED;
                $order->seller_id = $sellerId;
                $order->save();
                $order->load('seller', 'client', 'details.product');
                if ($previouslyReserved) {
                    $previouslyReserved->load('seller', 'client', 'details.product');
                }


                return [
                    'reserved_order' => $order,
                    'pending_order' => $previouslyReserved,
                ];
            });
        } catch (\Exception $e) {
            Log::error("Error en reserveAndAddOrder: " . $e->getMessage());
            throw $e;
        }
    }

    /*  public function reserveAndAddOrder(Order $order, $sellerId): array
    {
        DB::beginTransaction();
        try {
            $orderOpen = Order::where('seller_id', $sellerId)
                ->where('status', Order::PENDING)
                ->first();

            if (!$orderOpen) {
                throw new \Exception("No hay una orden abierta para este vendedor.");
            }

            $orderOpen->status = Order::RESERVED;
            $order->status = Order::PENDING;

            $orderOpen->save();
            $order->save();

            $orderOpen->load('seller', 'client', 'details.product');
            $order->load('seller', 'client', 'details.product');

            DB::commit();
            return [
                'reserved_order' => $orderOpen,
                'pending_order' => $order,
            ];
        } catch (\Throwable $e) {

            DB::rollBack();
            Log::error('Error al agregar la orden: ' . $e->getMessage(), [
                'order_id' => $order->id,
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }*/

    public function cancelledOrder(Order $order): Order
    {
        $wasCompleted = strtolower((string) $order->status) === strtolower(Order::COMPLETED);
        $connection = $order->getConnectionName() ?: config('database.default');

        // Si la orden estaba en Pending o Reserved, aún no descontó stock ni sumó a ningún cierre de caja
        if (!$wasCompleted) {
            DB::connection($connection)->beginTransaction();
            try {
                $order->status = Order::CANCELLED;
                $order->save();

                // Si la orden provenía de una precotización en caja, devolverla a abiertas para no perderla
                if ($order->quotation_id) {
                    \App\Models\Quotation::where('id', $order->quotation_id)
                        ->where('status', \App\Enums\QuotationStatus::IN_CHECKOUT->value)
                        ->update([
                            'status' => \App\Enums\QuotationStatus::OPEN->value,
                            'locked_by' => null,
                            'locked_at' => null,
                            'order_id' => null,
                        ]);
                }

                DB::connection($connection)->commit();
                return $order;
            } catch (\Throwable $e) {
                DB::connection($connection)->rollBack();
                Log::error('Error al cancelar orden no completada: ' . $e->getMessage(), [
                    'order_id' => $order->id,
                    'trace' => $e->getTraceAsString(),
                ]);
                throw $e;
            }
        }

        // Regla fiscal SENIAT: una orden con factura fiscal emitida no puede cancelarse; requiere Devolución / Nota de Crédito
        $order->loadMissing('fiscalHistory');
        if (!empty($order->fiscalHistory?->invoice_number)) {
            throw new \Exception(
                "No se puede cancelar una orden que ya posee Factura Fiscal emitida (N° {$order->fiscalHistory->invoice_number}). Debe procesarse como una Devolución / Nota de Crédito."
            );
        }

        $cashClosing = $order->cashClosing ?? ($order->cash_closing_id ? \App\Models\CashClosing::find($order->cash_closing_id) : null);
        if (!$cashClosing && $order->seller_id) {
            $cashClosing = \App\Models\CashClosing::where('seller_id', $order->seller_id)
                ->where('status', \App\Models\CashClosing::OPEN)
                ->first();
        }

        // Regla estricta: Solo se pueden cancelar órdenes completadas pertenecientes a un cierre de caja abierto
        if (!$cashClosing || $cashClosing->status === \App\Models\CashClosing::CLOSED || !empty($cashClosing->daily_closure_id)) {
            throw new \Exception('No se puede cancelar una orden perteneciente a un cierre de caja ya cerrado o consolidado. Solo se permiten cancelaciones en cajas actualmente abiertas.');
        }

        DB::connection($connection)->beginTransaction();
        try {
            $order->status = Order::CANCELLED;
            $order->save();
            $order->load('details.product', 'cashClosing', 'credit');

            // Detectar si la orden ya tuvo movimientos de retorno previos (para prevenir doble descuento en reintentos)
            $alreadyReturned = \App\Models\InventoryMovement::where('order_id', $order->id)
                ->where('movement_type', 'return')
                ->exists();

            if (!$alreadyReturned) {
                foreach ($order->details as $item) {
                    if (!$item->product_id || $item->product_type === 'court') {
                        continue;
                    }

                    $this->returnProductQuantityToInventory(
                        $order,
                        (int) $item->product_id,
                        (float) $item->quantity,
                        $item->product,
                        null,
                        null,
                        !empty($item->product_variant_id) ? (int) $item->product_variant_id : null
                    );
                }

                // Devolver ingredientes consumidos por platos de restaurante y registrar su trazabilidad
                $this->returnDishIngredientsToInventory($order);

                // Descontar montos de los métodos de pago en el cierre de caja abierto
                $paymentMethods = is_array($order->payment_methods) ? $order->payment_methods : (json_decode($order->payment_methods ?? '[]', true) ?: []);
                $hasExplicitOrderChange = ((float) ($order->change_delivered_usd ?? 0) > 0)
                    || ((float) ($order->change_delivered_cop ?? 0) > 0)
                    || ((float) ($order->change_delivered_bs ?? 0) > 0);
                $orderCurrForCancel = strtoupper($order->currency ?? '');
                foreach ($paymentMethods as $payment) {
                    $amount = (float) ($payment['amount'] ?? 0);
                    $method = $payment['method'] ?? '';
                    switch ($method) {
                        case 'cash':
                            $payCurr = strtoupper($payment['currency'] ?? $order->currency ?? 'USD');
                            if ($payCurr === 'COP') {
                                $copPortion = ($orderCurrForCancel === 'COP' && (count($order->payment_methods ?? []) === 1 || $amount >= (float) $order->total_amount))
                                    ? (float) $order->total_amount
                                    : ($orderCurrForCancel === 'COP' ? min($amount, (float) $order->total_amount) : $amount);
                                $cashClosing->cop_cash -= $copPortion;
                            } elseif ($payCurr === 'BS') {
                                $cashClosing->bs_cash -= $amount;
                            } else {
                                $cashClosing->usd_cash -= $amount;
                            }
                            break;
                        case 'cash_usd':
                            if ($hasExplicitOrderChange) {
                                $cashClosing->usd_cash -= $amount;
                            } elseif (isset($order->usd_conversion) && $order->usd_conversion > 0.0) {
                                $montoDesc = $amount - $order->usd_conversion;
                                $cashClosing->usd_cash -= $montoDesc;
                                $cashClosing->usd_conversion -= $order->usd_conversion ?? null;
                            } else {
                                $cashClosing->usd_cash -= $amount;
                            }
                            break;
                        case 'binance':
                            $cashClosing->usd_binance -= $amount;
                            break;
                        case 'paypal':
                            $cashClosing->usd_paypal -= $amount;
                            break;
                        case 'credit':
                            $cashClosing->usd_credit -= $order->total_amount;
                            break;
                        case 'cash_bs':
                            $cashClosing->bs_cash -= $amount;
                            break;
                        case 'mobile_payment':
                            $cashClosing->bs_mobile -= $amount;
                            break;
                        case 'biopago':
                            $cashClosing->bs_biopago -= $amount;
                            break;
                        case 'bank_transfer_bs':
                            $cashClosing->bs_transfer -= $amount;
                            break;
                        case 'debit_card':
                            $cashClosing->bs_card_debito -= $amount;
                            break;
                        case 'credit_card':
                            $cashClosing->bs_card_credit -= $amount;
                            break;
                        case 'cash_cop':
                            $orderCurr = strtoupper($order->currency ?? '');
                            if ($orderCurr === 'COP') {
                                $copPortion = (count($order->payment_methods ?? []) === 1 || $amount >= (float)$order->total_amount) ? (float)$order->total_amount : min($amount, (float)$order->total_amount);
                                $cashClosing->cop_cash -= $copPortion;
                            } elseif (!$hasExplicitOrderChange && isset($order->money_returns) && $order->money_returns > 0.0) {
                                // Si se dio vuelto en pesos, el monto neto cobrado en COP es el pago - vuelto
                                $montoDescCOP = $amount - $order->money_returns;
                                $cashClosing->cop_cash -= $montoDescCOP;
                                $cashClosing->cop_conversion -= $order->money_returns ?? null;
                            } else {
                                $cashClosing->cop_cash -= $amount;
                            }
                            break;
                        case 'bank_transfer':
                            $cashClosing->cop_transfer -= $amount;
                            break;
                        case 'balance':
                            $cashClosing->usd_balance -= $amount;
                            break;
                    }
                }

                // Revertir el vuelto exacto entregado por cada moneda cuando fue registrado explícitamente
                if ($hasExplicitOrderChange) {
                    $deliveredUsd = (float) ($order->change_delivered_usd ?? 0);
                    $deliveredCop = (float) ($order->change_delivered_cop ?? 0);
                    $deliveredBs = (float) ($order->change_delivered_bs ?? 0);

                    if ($deliveredUsd > 0) {
                        $cashClosing->usd_cash += $deliveredUsd;
                    }
                    if ($deliveredBs > 0) {
                        $cashClosing->bs_cash += $deliveredBs;
                    }
                    if ($deliveredCop > 0 && $orderCurrForCancel !== 'COP') {
                        $cashClosing->cop_cash += $deliveredCop;
                        $cashClosing->cop_conversion = max(0, (float) $cashClosing->cop_conversion - $deliveredCop);
                    }
                }
            } else {
                Log::info("Orden ID {$order->id} ya tenía movimientos de retorno registrados. Se omite doble descuento de inventario y caja.");
            }

            // Anular crédito asociado si existiera
            if ($order->credit && $order->credit->status !== 'cancelled') {
                $order->credit->status = 'cancelled';
                $order->credit->pending_amount = 0;
                $order->credit->save();
            }

            $cashClosing->recalculateTotals();

            DB::connection($connection)->commit();
            return $order;
        } catch (\Throwable $e) {
            DB::connection($connection)->rollBack();
            Log::error('Error al cancelar la orden: ' . $e->getMessage(), [
                'order_id' => $order->id,
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    /**
     * Devuelve al inventario los ingredientes consumidos por platos de restaurante al cancelar una orden.
     * Prioriza los movimientos de venta originales para revertir exactamente los mismos lotes y cantidades.
     */
    private function returnDishIngredientsToInventory(Order $order): void
    {
        $dishSaleMovements = \App\Models\InventoryMovement::where('order_id', $order->id)
            ->where('movement_type', 'sale')
            ->whereNotNull('dish_id')
            ->orderBy('id', 'asc')
            ->get();

        if ($dishSaleMovements->isNotEmpty()) {
            $productsById = \App\Models\Product::whereIn(
                'id',
                $dishSaleMovements->pluck('product_id')->filter()->unique()->all()
            )->get()->keyBy('id');

            foreach ($dishSaleMovements as $saleMovement) {
                $qty = abs((float) $saleMovement->quantity);
                if ($qty <= 0 || !$saleMovement->product_id) {
                    continue;
                }

                $this->returnProductQuantityToInventory(
                    $order,
                    (int) $saleMovement->product_id,
                    $qty,
                    $productsById->get($saleMovement->product_id),
                    $saleMovement->product_lot_id ? (int) $saleMovement->product_lot_id : null,
                    (int) $saleMovement->dish_id
                );
            }

            return;
        }

        // Respaldo: si no existen movimientos de venta previos con dish_id, reconstruir consumo desde receta y modificadores
        $dishDetails = $order->details->filter(
            fn ($detail) => ($detail->product_type === 'dish' || !empty($detail->dish_id)) && !empty($detail->dish_id)
        );

        if ($dishDetails->isEmpty()) {
            return;
        }

        $dishIds = $dishDetails->pluck('dish_id')->unique()->all();
        $dishesById = \App\Models\Dish::with('ingredients')->whereIn('id', $dishIds)->get()->keyBy('id');
        $dishDetails->loadMissing('modifiers.option.group');

        foreach ($dishDetails as $detail) {
            $dish = $dishesById->get($detail->dish_id);
            if (!$dish) {
                continue;
            }

            $effectiveIngredients = $this->resolveEffectiveDishIngredients($dish, $detail);
            foreach ($effectiveIngredients as $ingData) {
                $ingredient = $ingData['product'];
                $portionToUse = (float) $ingData['portion'];
                $presentation = (float) ($ingredient->presentation ?? 1) > 0 ? (float) $ingredient->presentation : 1.0;
                $qty = round(($portionToUse * (float) $detail->quantity) / $presentation, 4);

                if ($qty <= 0) {
                    continue;
                }

                $this->returnProductQuantityToInventory(
                    $order,
                    (int) $ingredient->id,
                    $qty,
                    $ingredient,
                    null,
                    (int) $dish->id
                );
            }
        }
    }

    /**
     * Calcula los ingredientes efectivos de un detalle de plato considerando modificadores add, remove y substitute.
     *
     * @return array<int, array{product: \App\Models\Product, portion: float}>
     */
    private function resolveEffectiveDishIngredients(\App\Models\Dish $dish, OrderDetail $detail): array
    {
        $effectiveIngredients = [];
        foreach ($dish->ingredients as $ingredient) {
            $effectiveIngredients[$ingredient->id] = [
                'product' => $ingredient,
                'portion' => (float) ($ingredient->pivot->portion ?? 0),
            ];
        }

        foreach ($detail->modifiers as $mod) {
            if (!$mod->product_id) {
                continue;
            }

            $mType = $mod->modifier_type instanceof \App\Enums\ModifierTypeEnum
                ? $mod->modifier_type->value
                : (string) $mod->modifier_type;
            $baseProductId = $mod->base_product_id ?? ($mod->option?->group?->base_product_id ?? null);
            $modPortion = (float) $mod->portion;

            if ($mType === 'substitute' || (!empty($baseProductId) && isset($effectiveIngredients[$baseProductId]))) {
                $recipeBasePortion = isset($effectiveIngredients[$baseProductId])
                    ? $effectiveIngredients[$baseProductId]['portion']
                    : 0.0;
                $portionToUse = $modPortion > 0 ? $modPortion : $recipeBasePortion;

                if (!empty($baseProductId) && isset($effectiveIngredients[$baseProductId])) {
                    unset($effectiveIngredients[$baseProductId]);
                }

                if (isset($effectiveIngredients[$mod->product_id])) {
                    $effectiveIngredients[$mod->product_id]['portion'] += $portionToUse;
                } else {
                    $pObj = \App\Models\Product::find($mod->product_id);
                    if ($pObj) {
                        $effectiveIngredients[$mod->product_id] = [
                            'product' => $pObj,
                            'portion' => $portionToUse,
                        ];
                    }
                }
            } elseif ($mType === 'remove') {
                if (isset($effectiveIngredients[$mod->product_id])) {
                    if ($modPortion <= 0) {
                        unset($effectiveIngredients[$mod->product_id]);
                    } else {
                        $effectiveIngredients[$mod->product_id]['portion'] = max(0.0, $effectiveIngredients[$mod->product_id]['portion'] - $modPortion);
                        if ($effectiveIngredients[$mod->product_id]['portion'] <= 0) {
                            unset($effectiveIngredients[$mod->product_id]);
                        }
                    }
                }
            } elseif ($mType === 'add') {
                if (isset($effectiveIngredients[$mod->product_id])) {
                    $effectiveIngredients[$mod->product_id]['portion'] += $modPortion;
                } else {
                    $pObj = \App\Models\Product::find($mod->product_id);
                    if ($pObj) {
                        $effectiveIngredients[$mod->product_id] = [
                            'product' => $pObj,
                            'portion' => $modPortion,
                        ];
                    }
                }
            }
        }

        return $effectiveIngredients;
    }

    /**
     * Incrementa el lote correspondiente del producto y registra el movimiento de retorno en trazabilidad.
     */
    private function returnProductQuantityToInventory(
        Order $order,
        int $productId,
        float $qty,
        ?\App\Models\Product $product = null,
        ?int $preferredLotId = null,
        ?int $dishId = null,
        ?int $productVariantId = null
    ): void {
        if ($qty <= 0) {
            return;
        }

        $product = $product ?? \App\Models\Product::find($productId);
        $hasLotVariantCol = \Illuminate\Support\Facades\Schema::hasColumn('product_lots', 'product_variant_id');

        $productLot = $preferredLotId ? ProductLot::find($preferredLotId) : null;

        if (!$productLot) {
            $productLot = ProductLot::where('product_id', $productId)
                ->when($productVariantId && $hasLotVariantCol, fn ($q) => $q->where('product_variant_id', $productVariantId))
                ->where(function ($query) {
                    $query->whereNull('expiration_date')
                        ->orWhere('expiration_date', '>', Carbon::now());
                })
                ->orderBy('expiration_date', 'asc')
                ->orderBy('id', 'asc')
                ->first();
        }

        // Si no hay un lote activo, buscar cualquier lote previo del producto sin restringir la fecha de vencimiento
        if (!$productLot) {
            $productLot = ProductLot::where('product_id', $productId)
                ->when($productVariantId && $hasLotVariantCol, fn ($q) => $q->where('product_variant_id', $productVariantId))
                ->orderBy('id', 'desc')
                ->first();
        }

        // Si el producto no posee ningún lote registrado en la base de datos, crear un lote genérico de devolución
        if (!$productLot) {
            $lotData = [
                'product_id' => $productId,
                'lot_number' => $productVariantId ? ('LOT-RETURN-' . $productId . '-V' . $productVariantId) : ('LOT-RETURN-' . $productId),
                'quantity' => 0,
                'expiration_date' => Carbon::now()->addYears(2),
                'unit_cost' => $product?->cost_price ?? 0,
            ];
            if ($productVariantId && $hasLotVariantCol) {
                $lotData['product_variant_id'] = $productVariantId;
            }
            $productLot = ProductLot::create($lotData);
        }

        $stockBefore = round((float) ProductLot::where('product_id', $productId)->sum('quantity'), 4);
        $stockAfter = round($stockBefore + $qty, 4);

        // Activar bandera estática para que ProductLotObserver no cree un movimiento automático de 'AJUSTE'
        \App\Observers\ProductLotObserver::$isReturningLot = true;
        try {
            $productLot->increment('quantity', $qty);
        } finally {
            \App\Observers\ProductLotObserver::$isReturningLot = false;
        }

        // Sincronizar stock estático del producto
        if ($product) {
            $product->updateQuietly(['stock' => $stockAfter]);
            \App\Services\Inventory\StockoutService::syncStockout($product, $stockAfter);
        }

        // Crear el movimiento de inventario de tipo 'return' (devolución por cancelación) asociado a la orden
        $returnMovementData = [
            'product_id' => $productId,
            'product_lot_id' => $productLot->id,
            'movement_type' => 'return',
            'quantity' => $qty,
            'invoice_id' => null,
            'supplier_id' => null,
            'order_id' => $order->id,
            'dish_id' => $dishId,
            'user_id' => \Illuminate\Support\Facades\Auth::id() ?? $order->seller_id,
            'stock_before' => $stockBefore,
            'stock_after' => $stockAfter,
            'movement_date' => now(),
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('inventory_movements', 'product_variant_id')) {
            $returnMovementData['product_variant_id'] = $productVariantId;
        }
        \App\Models\InventoryMovement::create($returnMovementData);
    }

    /**
     * Aplica las promociones generales a los ítems de la orden.
     * Soporta: 2x1, 3x2, 50% en el segundo, y precio fijo por categoría.
     */
    public function applyGeneralPromotions(Order $order): void
    {
        // 1. Obtener todas las promociones generales activas
        if (!\Illuminate\Support\Facades\Schema::hasTable('general_promotions')) {
            return;
        }

        $detailRelations = ['product'];
        if (\Illuminate\Support\Facades\Schema::hasTable('dishes')) {
            $detailRelations[] = 'dish';
        }

        // Cargar los detalles de la orden
        $details = $order->details()->with($detailRelations)->get();

        // Restaurar primero los detalles que tenían descuento general viejo, para calcular sobre base limpia
        foreach ($details as $detail) {
            if ($detail->discount_type === 'general') {
                $detail->discount_percentage = null;
                $detail->discount_type = null;
                $detail->discount_source_id = null;
                $this->restoreBasePrice($order, $detail);
            }
        }

        $orderSubtotalUsd = $details->sum(fn ($d) => (float) $d->quantity * (float) $d->unit_price_usd);
        $promoResolver = app(\App\Services\Promotions\PromotionResolverService::class);
        $promotions = $promoResolver->getApplicableGeneralPromotions($order, (float) $orderSubtotalUsd);

        if ($promotions->isEmpty()) {
            foreach ($details as $detail) {
                $detail->save();
            }
            return;
        }

        // 3. Procesar Oferta General (% de descuento, sin acumular múltiples generales salvo stackable=true)
        $generalPromos = $promotions->where('type', 'general');
        if ($generalPromos->isNotEmpty()) {
            foreach ($details as $detail) {
                if ($promoResolver->isDetailExcludedFromGeneralPromotions($detail)) {
                    continue;
                }
                $categoryId = $detail->product_type === 'dish' ? ($detail->dish->category_id ?? null) : ($detail->product->category_id ?? null);

                foreach ($generalPromos as $promo) {
                    $discountPct = $promo->getEffectiveDiscountPercentage();
                    if ($discountPct <= 0) continue;

                    if (!empty($promo->categories) && is_array($promo->categories) && count($promo->categories) > 0) {
                        if (!$categoryId || !in_array($categoryId, $promo->categories)) {
                            continue;
                        }
                    }

                    $factor = (1 - ($discountPct / 100));
                    $detail->price = round(((float) $detail->price) * $factor, 2);
                    $detail->unit_price_usd = round(((float) $detail->unit_price_usd) * $factor, 4);
                    $detail->discount_percentage = $discountPct;
                    $detail->discount_type = 'general';
                    $detail->discount_source_id = $promo->id;

                    if (empty($promo->stackable)) {
                        break;
                    }
                }
            }
        }

        // 4. Procesar Precio Fijo (fixed_price)
        $fixedPricePromos = $promotions->where('type', 'fixed_price');
        if ($fixedPricePromos->isNotEmpty()) {
            foreach ($details as $detail) {
                if ($promoResolver->isDetailExcludedFromGeneralPromotions($detail) || $detail->discount_type === 'general') {
                    continue;
                }
                $categoryId = $detail->product_type === 'dish' ? ($detail->dish->category_id ?? null) : ($detail->product->category_id ?? null);
                if (!$categoryId) continue;

                foreach ($fixedPricePromos as $promo) {
                    if (is_null($promo->fixed_price)) continue;
                    if (is_array($promo->categories) && in_array($categoryId, $promo->categories)) {
                        // Aplicar el precio fijo especificado en la promoción. 
                        // El precio fijo viene en USD, hay que convertir a la moneda de la orden.
                        $priceInOrderCurrency = $promo->fixed_price;
                        $usdPrice = $promo->fixed_price;

                        if ($order->currency === 'COP') {
                            $resourceService = app(\App\Services\Resources\ResourceService::class);
                            $tasaCop = $resourceService->getExchangeRate('COP') ?: 1;
                            $priceInOrderCurrency = ceil(($promo->fixed_price * $tasaCop) / 100) * 100;
                        } elseif ($order->currency === 'BS') {
                            $resourceService = app(\App\Services\Resources\ResourceService::class);
                            $tasaBs = $resourceService->getExchangeRate('BS') ?: 1;
                            $priceInOrderCurrency = round($promo->fixed_price * $tasaBs, 2);
                        }

                        $detail->price = $priceInOrderCurrency;
                        $detail->unit_price_usd = $usdPrice;
                        // Marcar que fue afectado por promoción general
                        $detail->discount_percentage = 0; // Opcional, solo para indicar que aplica promo
                        $detail->discount_type = 'general';
                        $detail->discount_source_id = $promo->id;
                        break;
                    }
                }
            }
        }

        // 4. Agrupar los detalles por categoría
        $detailsByCategory = [];
        foreach ($details as $detail) {
            if ($promoResolver->isDetailExcludedFromGeneralPromotions($detail)) {
                continue;
            }
            $categoryId = $detail->product_type === 'dish' ? ($detail->dish->category_id ?? null) : ($detail->product->category_id ?? null);
            if (!$categoryId) continue;
            $detailsByCategory[$categoryId][] = $detail;
        }

        // 5. Procesar ofertas de volumen (2x1, 3x2, 50_second)
        $volumePromos = $promotions->whereIn('type', ['2x1', '3x2', '50_second']);

        foreach ($detailsByCategory as $categoryId => $categoryDetails) {
            // Buscar si hay una promoción aplicable a esta categoría
            $applicablePromo = null;
            foreach ($volumePromos as $promo) {
                if (is_array($promo->categories) && in_array($categoryId, $promo->categories)) {
                    $applicablePromo = $promo;
                    break;
                }
            }

            if (!$applicablePromo) continue;

            // Desglosar la cantidad de ítems a nivel individual de unidad (para poder ordenar por precio individual)
            $flatItems = [];
            foreach ($categoryDetails as $detail) {
                $qty = (int) $detail->quantity;
                // Usamos el precio unitario del ítem
                $unitPrice = (float) $detail->price;
                $unitPriceUsd = (float) $detail->unit_price_usd;

                for ($i = 0; $i < $qty; $i++) {
                    $flatItems[] = [
                        'detail' => $detail,
                        'price' => $unitPrice,
                        'unit_price_usd' => $unitPriceUsd,
                        'discount_percentage' => 0,
                    ];
                }
            }

            // Ordenar de mayor a menor precio
            usort($flatItems, function ($a, $b) {
                return $b['price'] <=> $a['price'];
            });

            $totalItemsCount = count($flatItems);

            if ($applicablePromo->type === '2x1') {
                // Paga el de mayor valor y el de menor de la misma categoría sale gratis
                // Agrupamos en pares: (1ero, 2do), (3ero, 4to), etc.
                for ($i = 0; $i < $totalItemsCount; $i += 2) {
                    if ($i + 1 < $totalItemsCount) {
                        // El segundo elemento de la pareja (menor o igual valor) sale gratis (100% descuento)
                        $flatItems[$i + 1]['discount_percentage'] = 100;
                    }
                }
            } elseif ($applicablePromo->type === '3x2') {
                // Paga los dos más caros, el tercero (más barato) sale gratis
                // Agrupamos en tríos: (1ero, 2do, 3ero), (4to, 5to, 6to), etc.
                for ($i = 0; $i < $totalItemsCount; $i += 3) {
                    if ($i + 2 < $totalItemsCount) {
                        // El tercer elemento del trío (menor valor) sale gratis (100% descuento)
                        $flatItems[$i + 2]['discount_percentage'] = 100;
                    }
                }
            } elseif ($applicablePromo->type === '50_second') {
                // Paga el más caro, el segundo (más barato) sale al 50%
                // Agrupamos en parejas: (1ero, 2do), (3ero, 4to), etc.
                for ($i = 0; $i < $totalItemsCount; $i += 2) {
                    if ($i + 1 < $totalItemsCount) {
                        // El segundo elemento de la pareja (menor valor) sale con 50% de descuento
                        $flatItems[$i + 1]['discount_percentage'] = 50;
                    }
                }
            }

            // Consolidar los descuentos de vuelta en los objetos de detalle correspondientes
            // Dado que un mismo OrderDetail puede tener cantidad > 1 y las unidades individuales pueden tener descuentos diferentes,
            // si un detalle se divide en "unidades con descuento" y "unidades sin descuento",
            // calculamos el descuento promedio ponderado para esa línea de detalle.
            $discountsByDetailId = [];
            foreach ($flatItems as $item) {
                $detailId = $item['detail']->id;
                if (!isset($discountsByDetailId[$detailId])) {
                    $discountsByDetailId[$detailId] = [];
                }
                $discountsByDetailId[$detailId][] = $item['discount_percentage'];
            }

            foreach ($categoryDetails as $detail) {
                $itemDiscounts = $discountsByDetailId[$detail->id] ?? [];
                if (empty($itemDiscounts)) continue;

                // Promedio de descuento de las unidades de este detalle
                $avgDiscount = array_sum($itemDiscounts) / count($itemDiscounts);

                if ($avgDiscount > 0) {
                    // Primero restaurar el precio original antes de aplicar el nuevo descuento promedio general
                    $this->restoreBasePrice($order, $detail);

                    $detail->discount_percentage = $avgDiscount;
                    $detail->discount_type = 'general';
                    $detail->discount_source_id = $applicablePromo->id;
                    $detail->price = $detail->price * (1 - ($avgDiscount / 100));
                    $detail->unit_price_usd = $detail->unit_price_usd * (1 - ($avgDiscount / 100));
                }
            }
        }

        // Guardar todos los detalles modificados en la BD
        foreach ($details as $detail) {
            $detail->save();
        }
    }

    /**
     * Restaura el precio original del producto o plato de un detalle de la orden.
     */
    private function restoreBasePrice(Order $order, OrderDetail $detail): void
    {
        $targetCurrency = $order->currency;
        if ($detail->product_type === 'dish') {
            $dish = $detail->dish;
            $usdPrice = $dish->designated_price ?? 0;
            if ($targetCurrency === 'USD') {
                $priceToSet = $usdPrice;
            } elseif ($targetCurrency === 'COP') {
                $designatedCop = (float)($dish->designated_price_cop ?? 0);
                if ($designatedCop > 0) {
                    $priceToSet = $designatedCop;
                } else {
                    $resourceService = app(\App\Services\Resources\ResourceService::class);
                    $tasaCop = $resourceService->getExchangeRate('COP') ?: 1;
                    $priceToSet = ceil(($usdPrice * $tasaCop) / 100) * 100;
                }
            } elseif ($targetCurrency === 'BS') {
                $resourceService = app(\App\Services\Resources\ResourceService::class);
                $tasaBs = $resourceService->getExchangeRate('BS') ?: 1;
                $priceToSet = round($usdPrice * $tasaBs, 2);
            } else {
                $priceToSet = $usdPrice;
            }
        } else {
            $product = $detail->product;
            $pricingStrategy = \App\Services\Order\Strategies\PricingStrategyFactory::make($targetCurrency);
            $priceToSet = $pricingStrategy->calculatePrice($product, $detail);
            $isCustomOrZoom = str_starts_with($product->barcode ?? '', 'ZOOM-SERVICE')
                || str_starts_with($product->name ?? '', 'SERVICIO ZOOM')
                || ((float) ($product->sale_price ?? 0) <= 0 && (float) ($detail->unit_price_usd ?? 0) > 0);
            $usdPrice = $isCustomOrZoom ? (float) $detail->unit_price_usd : $product->sale_price;
        }

        $detail->price = $priceToSet;
        $detail->unit_price_usd = $usdPrice;
    }

    /**
     * Aplica los descuentos de ofertas generales activas a una coleccion o array de productos.
     */
    public function applyGeneralPromotionsToProducts($products)
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('general_promotions')) {
            return $products;
        }
        $now = Carbon::now();
        $promotions = \App\Models\GeneralPromotion::where('is_active', true)->get()
            ->filter(fn ($p) => $p->isCurrentlyValid($now)
                && trim((string) ($p->coupon_code ?? '')) === ''
                && (float) ($p->min_order_amount ?? 0) <= 0);
        if ($promotions->isEmpty()) {
            return $products;
        }

        $generalPromos = $promotions->where('type', 'general');
        $fixedPricePromos = $promotions->where('type', 'fixed_price');

        foreach ($products as $product) {
            // Ignorar packs, productos excluidos o ítems con descuento individual/categoría/caducidad
            if (
                (isset($product->item_type) && $product->item_type === 'pack')
                || !empty($product->exclude_from_promotions)
                || in_array($product->discount_type ?? null, ['expiration', 'individual', 'category'], true)
            ) {
                continue;
            }
            $categoryId = $product->category_id ?? null;

            // 1. Aplicar descuento general (porcentaje) sin acumular múltiples generales salvo stackable=true
            if ($generalPromos->isNotEmpty()) {
                foreach ($generalPromos as $promo) {
                    $discountPct = $promo->getEffectiveDiscountPercentage();
                    if ($discountPct <= 0) continue;

                    if (!empty($promo->categories) && is_array($promo->categories) && count($promo->categories) > 0) {
                        if (!$categoryId || !in_array($categoryId, $promo->categories)) {
                            continue;
                        }
                    }

                    $factor = (1 - ($discountPct / 100));

                    $origPrice = isset($product->original_price) ? $product->original_price : $product->sale_price;
                    $origPriceCop = isset($product->original_price_cop) ? $product->original_price_cop : $product->price_cop;
                    $origPriceBs = isset($product->original_price_bs) ? $product->original_price_bs : $product->price_bs;
                    $this->setDynamicAttribute($product, 'original_price', $origPrice);
                    $this->setDynamicAttribute($product, 'original_price_cop', $origPriceCop);
                    $this->setDynamicAttribute($product, 'original_price_bs', $origPriceBs);

                    $this->setDynamicAttribute($product, 'sale_price', round(((float) $product->sale_price) * $factor, 2));
                    $this->setDynamicAttribute($product, 'price_cop', round(((float) $product->price_cop) * $factor, 2));
                    $this->setDynamicAttribute($product, 'price_bs', round(((float) $product->price_bs) * $factor, 2));
                    $this->setDynamicAttribute($product, 'discount_percentage', $discountPct);
                    $this->setDynamicAttribute($product, 'discount_type', 'general');
                    $this->setDynamicAttribute($product, 'discount_source_id', $promo->id);

                    if ($product instanceof \Illuminate\Database\Eloquent\Model && $product->relationLoaded('variants')) {
                        foreach ($product->variants as $variant) {
                            $vOrigPrice = isset($variant->original_price) ? $variant->original_price : $variant->price;
                            $this->setDynamicAttribute($variant, 'original_price', $vOrigPrice);
                            $this->setDynamicAttribute($variant, 'price', round(((float) $variant->price) * $factor, 2));
                        }
                    }

                    if (empty($promo->stackable)) {
                        break;
                    }
                }
            }

            // 2. Aplicar precio fijo (fixed_price)
            if ($fixedPricePromos->isNotEmpty()) {
                foreach ($fixedPricePromos as $promo) {
                    if (is_null($promo->fixed_price)) continue;
                    if (!empty($promo->categories) && is_array($promo->categories) && count($promo->categories) > 0) {
                        if (!$categoryId || !in_array($categoryId, $promo->categories)) {
                            continue;
                        }
                    }

                    $origPrice = isset($product->original_price) ? $product->original_price : $product->sale_price;
                    $this->setDynamicAttribute($product, 'original_price', $origPrice);

                    $this->setDynamicAttribute($product, 'sale_price', $promo->fixed_price);
                    $this->setDynamicAttribute($product, 'discount_percentage', 0);
                    $this->setDynamicAttribute($product, 'discount_type', 'fixed_price');
                    $this->setDynamicAttribute($product, 'discount_source_id', $promo->id);

                    $rateUsdToCop = 1.0;
                    $usdRateObj = \App\Models\ExchangeRate::where('currency_code', 'USD')->latest()->first();
                    if ($usdRateObj && (float) $usdRateObj->rate > 0) {
                        $rateUsdToCop = (float) $usdRateObj->rate;
                    }
                    $rateUsdToBs = 1.0;
                    $bsRateObj = \App\Models\ExchangeRate::where('currency_code', 'VES')->latest()->first();
                    if ($bsRateObj && (float) $bsRateObj->rate > 0) {
                        $rateUsdToBs = (float) $bsRateObj->rate;
                    }

                    $this->setDynamicAttribute($product, 'price_cop', round(((float) $promo->fixed_price) * $rateUsdToCop, 2));
                    $this->setDynamicAttribute($product, 'price_bs', round(((float) $promo->fixed_price) * $rateUsdToBs, 2));

                    if ($product instanceof \Illuminate\Database\Eloquent\Model && $product->relationLoaded('variants')) {
                        foreach ($product->variants as $variant) {
                            $vOrigPrice = isset($variant->original_price) ? $variant->original_price : $variant->price;
                            $this->setDynamicAttribute($variant, 'original_price', $vOrigPrice);
                            $this->setDynamicAttribute($variant, 'price', $promo->fixed_price);
                        }
                    }
                }
            }
        }

        return $products;
    }

    /**
     * Helper para asignar atributos de forma compatible con la serializacion de Eloquent y stdClass.
     */
    private function setDynamicAttribute($object, $key, $value)
    {
        if ($object instanceof \Illuminate\Database\Eloquent\Model) {
            $object->setAttribute($key, $value);
        } else {
            $object->$key = $value;
        }
    }

    /**
     * Sincroniza y guarda una orden procesada en modo contingencia offline.
     */
    public function syncContingencyOrder(array $data, int $sellerId): Order
    {
        return DB::transaction(function () use ($data, $sellerId) {
            $openCashRegisterClosing = CashClosing::where('seller_id', $sellerId)
                ->where('status', CashClosing::OPEN)
                ->first();

            if (!$openCashRegisterClosing) {
                $openCashRegisterClosing = CashClosing::create([
                    'seller_id'    => $sellerId,
                    'status'       => CashClosing::OPEN,
                    'opening_date' => Carbon::now(),
                ]);
            }

            $orderCurrency = $data['currency'] ?? 'COP';
            $totalAmount = (float) ($data['total_amount'] ?? 0);
            $totalUsd = (float) ($data['total_usd'] ?? 0);
            $moneyReturns = (float) ($data['change_amount'] ?? $data['change_amount_cop'] ?? 0);

            $order = Order::create([
                'seller_id'        => $sellerId,
                'client_id'        => $data['client_id'] ?? null,
                'cash_closing_id'  => $openCashRegisterClosing->id,
                'total_amount'     => $totalAmount,
                'total_amount_usd' => $totalUsd,
                'money_returns'    => $moneyReturns,
                'currency'         => $orderCurrency,
                'status'           => Order::COMPLETED,
                'payment_methods'  => $data['payments'] ?? [],
                'order_date'       => Carbon::now(),
            ]);

            $totalCost = 0;

            foreach ($data['items'] as $item) {
                $productId = $item['id'] ?? null;
                $quantity = (int) ($item['quantity'] ?? 1);
                if (!$productId || $quantity <= 0) {
                    continue;
                }

                $product = Product::find($productId);
                if (!$product) {
                    continue;
                }

                $unitPrice = $orderCurrency === 'COP'
                    ? ((float) ($product->price_cop ?: ($product->base_price_usd * 4100)))
                    : ($orderCurrency === 'BS' ? ((float) ($product->price_bs ?: ($product->base_price_usd * 54.5))) : (float) $product->base_price_usd);

                $unitCost = (float) ($product->unit_cost ?? 0);
                $totalCost += $unitCost * $quantity;

                $order->details()->create([
                    'product_id'     => $product->id,
                    'quantity'       => $quantity,
                    'price'          => $unitPrice,
                    'unit_cost'      => $unitCost,
                    'unit_price_usd' => (float) ($product->base_price_usd ?? 0),
                    'product_type'   => 'normal',
                ]);

                // Descontar inventario de lotes FIFO disponibles si hay lotes vendibles
                $lots = ProductLot::available()
                    ->where('product_id', $product->id)
                    ->where('quantity', '>', 0)
                    ->orderBy('expiration_date', 'asc')
                    ->get();

                $remainingToDeduct = $quantity;
                foreach ($lots as $lot) {
                    if ($remainingToDeduct <= 0) break;
                    $deduct = min($lot->quantity, $remainingToDeduct);
                    $lot->decrement('quantity', $deduct);
                    $remainingToDeduct -= $deduct;
                }
            }

            $order->total_cost = $totalCost;
            $order->save();

            return $order->load(['seller', 'client', 'details.product']);
        });
    }

    /**
     * Asigna o cambia el cliente de una orden abierta o reservada sin alterar sus ítems.
     */
    public function assignClient(Order $order, int $clientId): Order
    {
        if (!in_array($order->status, ['Pending', 'Reserved'], true)) {
            throw new \InvalidArgumentException('Solo se puede cambiar el cliente de una orden abierta o reservada.');
        }

        $order->client_id = $clientId;
        $order->save();

        return $order->fresh(['client', 'details.product', 'details.dish']);
    }

    /**
     * Determina si la moneda COP está habilitada en la configuración del TPV del tenant.
     */
    private function isCopCurrencyEnabled(): bool
    {
        $rawMethods = \App\Models\GeneralSetting::first()?->tpv_payment_methods;
        if (empty($rawMethods)) {
            return true;
        }

        $methods = is_string($rawMethods) ? json_decode($rawMethods, true) : $rawMethods;
        if (!is_array($methods)) {
            return true;
        }

        if (!array_key_exists('COP', $methods)) {
            return false;
        }

        $copConfig = $methods['COP'];
        if (!is_array($copConfig)) {
            return false;
        }

        if (($copConfig['enabled'] ?? true) === false) {
            return false;
        }

        if (isset($copConfig['methods']) && is_array($copConfig['methods']) && count($copConfig['methods']) === 0) {
            return false;
        }

        return true;
    }
}
