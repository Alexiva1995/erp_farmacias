<?php

declare(strict_types=1);

namespace App\Services\InventoryCycle;

use App\Models\InventoryCycle;
use App\Models\InventoryMovement;
use App\Models\InvoiceCount;
use App\Models\InvoiceCountDistribution;
use App\Models\Product;
use App\Models\ProductCount;
use App\Models\ProductDistribution;
use App\Models\ProductLot;
use App\Models\ProductVariant;
use App\Models\SaleCount;
use App\Models\SaleCountDistribution;
use App\Models\UserCyclicQuota;
use App\Observers\ProductLotObserver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class InventoryCycleActionService
{
    public function createProductCount(int $productId, array $data): array
    {
        return DB::transaction(function () use ($productId, $data) {
            try {
                $product = Product::findOrFail($productId);

                $activeCycle = $this->getActiveCycle();
                if (!$activeCycle) {
                    return [
                        'success' => false,
                        'message' => 'No existe un ciclo de inventario activo. Contacte al administrador.',
                        'data' => null
                    ];
                }

                // Sanear deudas virtuales / lotes negativos antes de evaluar conteo físico
                ProductLot::where('product_id', $productId)->where('quantity', '<', 0)->update(['quantity' => 0]);

                $systemStock = max(0.0, (float) $data['system_quantity']);
                $data['system_quantity'] = $systemStock;
                $rawBarcode = $product->barcode ? trim((string) $product->barcode) : '';
                $rawId = trim((string) $product->id);
                $hasRealBarcode = !empty($rawBarcode) && $rawBarcode !== $rawId;
                $allowWithoutBarcode = (bool) ($data['allow_without_barcode'] ?? false);

                // Verificar si la configuración global exige código de barras
                $barcodeRequiredGlobal = \App\Models\GeneralSetting::first()?->cyclic_inventory_barcode_required ?? true;

                // Si el producto tiene código de barras real, la configuración global lo exige Y tiene stock > 0, el escaneo es obligatorio
                // Si la configuración global no lo exige, o si el stock en sistema es 0 o menor, se permite el ingreso manual
                $isSubRecipe = (bool) ($product->is_sub_recipe ?? false) || str_starts_with(strtoupper($rawBarcode), 'SUB-');
                $requiresStrictBarcode = $barcodeRequiredGlobal && $hasRealBarcode && $systemStock > 0 && !$isSubRecipe;

                if ($requiresStrictBarcode) {
                    $scannedBarcode = isset($data['barcode']) ? trim((string) $data['barcode']) : '';
                    if (empty($scannedBarcode) || $scannedBarcode !== $rawBarcode) {
                        return [
                            'success' => false,
                            'message' => 'El código de barras no coincide con el producto seleccionado.',
                            'data' => null
                        ];
                    }
                } elseif (!$allowWithoutBarcode && $barcodeRequiredGlobal && !empty($rawBarcode)) {
                    $scannedBarcode = isset($data['barcode']) ? trim((string) $data['barcode']) : '';
                    if (!empty($scannedBarcode) && $scannedBarcode !== $rawBarcode) {
                        return [
                            'success' => false,
                            'message' => 'El código de barras no coincide con el producto seleccionado.',
                            'data' => null
                        ];
                    }
                }

                $expectedDiscrepancy = round((float) $data['counted_quantity'] - (float) $systemStock, 3);
                if (abs($expectedDiscrepancy - (float) ($data['discrepancy'] ?? 0)) > 0.001) {
                    Log::warning('Discrepancia no coincide con el cálculo del backend', [
                        'product_id' => $productId,
                        'frontend_system_stock' => $systemStock,
                        'counted_quantity' => $data['counted_quantity'],
                        'frontend_discrepancy' => $data['discrepancy'] ?? null,
                        'backend_discrepancy' => $expectedDiscrepancy
                    ]);

                    $data['discrepancy'] = $expectedDiscrepancy;
                }

                // Si no hay discrepancia y no es simple, aprobar automáticamente sin supervisor
                $generalSetting = \App\Models\GeneralSetting::first();
                $isSimple = $generalSetting?->cyclic_inventory_mode === 'simple';
                $isRestaurant = ($generalSetting?->business_type === 'restaurant') || (bool) ($generalSetting?->enable_dishes ?? false);
                $finalDiscrepancy = round((float) ($data['discrepancy'] ?? 0), 3);

                // Margen de tolerancia para mermas culinarias en restaurante (peso/volumen/fracciones)
                $tolerance = 0.0001;
                if ($isRestaurant && $systemStock > 0) {
                    $uom = strtolower(trim((string) ($product->unit_of_measure ?? '')));
                    $isFractionable = $isSubRecipe
                        || in_array($uom, ['kg', 'g', 'gr', 'l', 'ml', 'lt', 'kg.', 'lt.', 'porción', 'porcion'])
                        || ((float) ($product->presentation ?? 0) > 0);
                    if ($isFractionable) {
                        $tolerance = max(0.05, round($systemStock * 0.015, 3));
                    }
                }

                $isWithinTolerance = abs($finalDiscrepancy) <= $tolerance;
                $status = ($isWithinTolerance && !$isSimple) ? 'approved' : 'pending';
                $userId = Auth::id();
                $today = now()->toDateString();
                
                // Calcular total de productos contados hoy por el usuario en el ciclo activo (todas las secciones)
                $todayProductCounts = ProductCount::where('user_id', $userId)
                    ->where('cycle_id', $activeCycle->id)
                    ->whereDate('created_at', $today)
                    ->count();

                $todaySaleCounts = SaleCount::where('user_id', $userId)
                    ->where('cycle_id', $activeCycle->id)
                    ->whereDate('created_at', $today)
                    ->count();

                $todayInvoiceCounts = InvoiceCount::where('user_id', $userId)
                    ->where('cycle_id', $activeCycle->id)
                    ->whereDate('created_at', $today)
                    ->count();

                $todayTotalCounted = $todayProductCounts + $todaySaleCounts + $todayInvoiceCounts;
                $currentCountIndex = $todayTotalCounted + 1;

                // Escala de puntos progresivos: 1-60 (1 pt), 61-120 (1.5 pts), 121-180 (2 pts), 181-240 (2.5 pts), 241+ (3 pts)
                $quotaTier = match (true) {
                    $currentCountIndex > 240 => 5,
                    $currentCountIndex > 180 => 4,
                    $currentCountIndex > 120 => 3,
                    $currentCountIndex > 60  => 2,
                    default                  => 1,
                };

                $pointsEarned = match (true) {
                    $currentCountIndex > 240 => 3.0,
                    $currentCountIndex > 180 => 2.5,
                    $currentCountIndex > 120 => 2.0,
                    $currentCountIndex > 60  => 1.5,
                    default                  => 1.0,
                };
                $supervisorId = null;

                $productCount = ProductCount::create([
                    'product_id' => $product->id,
                    'user_id' => $userId,
                    'cycle_id' => $activeCycle->id,
                    'barcode_scanned' => $allowWithoutBarcode ? null : ($data['barcode'] ?? null),
                    'system_quantity' => $systemStock,
                    'counted_quantity' => $data['counted_quantity'],
                    'discrepancy' => $finalDiscrepancy,
                    'status' => $status,
                    'supervisor_id' => $supervisorId,
                    'product_lot_id' => null,
                    'quota_tier' => $quotaTier,
                    'points_earned' => $pointsEarned,
                ]);

                $productCount->load(['product', 'user', 'cycle']);

                // Registrar desglose por lotes si fue auditado en farmacia
                if (!empty($data['lots_breakdown']) && is_array($data['lots_breakdown'])) {
                    foreach ($data['lots_breakdown'] as $lotItem) {
                        if (!empty($lotItem['lot_id'])) {
                            ProductDistribution::create([
                                'product_count_id' => $productCount->id,
                                'product_lot_id'   => $lotItem['lot_id'],
                                'quantity'         => max(0, (float) ($lotItem['quantity'] ?? 0)),
                            ]);

                            if ($status === 'approved') {
                                ProductLot::where('id', $lotItem['lot_id'])
                                    ->where('product_id', $product->id)
                                    ->update(['quantity' => max(0, (float) ($lotItem['quantity'] ?? 0))]);
                            }
                        }
                    }
                }

                // Crear nuevos lotes físicos reportados durante el conteo
                if (!empty($data['new_lots']) && is_array($data['new_lots'])) {
                    $this->persistNewLotsForCount(
                        $product,
                        $data['new_lots'],
                        ProductDistribution::class,
                        'product_count_id',
                        $productCount->id,
                        $status === 'approved'
                    );
                }

                // Registrar desglose por variaciones (colores/tallas) si aplica
                if (!empty($data['variants_breakdown']) && is_array($data['variants_breakdown'])) {
                    foreach ($data['variants_breakdown'] as $variantItem) {
                        if (!empty($variantItem['variant_id'])) {
                            $variantQty = max(0, (int) ($variantItem['quantity'] ?? 0));
                            ProductDistribution::create([
                                'product_count_id'   => $productCount->id,
                                'product_lot_id'     => null,
                                'product_variant_id' => $variantItem['variant_id'],
                                'quantity'           => $variantQty,
                            ]);

                            if ($status === 'approved') {
                                ProductVariant::where('id', $variantItem['variant_id'])
                                    ->where('product_id', $product->id)
                                    ->update(['stock' => $variantQty]);
                            }
                        }
                    }
                }

                if ($status === 'approved') {
                    $this->createVerificationMovement($product, $systemStock, $productCount->created_at, $productCount->id, 'product_count');
                }

                $message = $status === 'approved' 
                    ? "Conteo registrado y aprobado automáticamente (sin discrepancia)."
                    : "Conteo registrado exitosamente.";

                return [
                    'success' => true,
                    'message' => $message,
                    'data' => $productCount
                ];

            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
                return [
                    'success' => false,
                    'message' => 'Producto no encontrado.',
                    'data' => null
                ];
            } catch (\Exception $e) {
                Log::error('Error al registrar conteo de inventario', [
                    'product_id' => $productId,
                    'user_id' => Auth::id(),
                    'data' => $data,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString()
                ]);

                return [
                    'success' => false,
                    'message' => 'Error interno del servidor al registrar el conteo: ' . $e->getMessage(),
                    'data' => null
                ];
            }
        });
    }

    public function getActiveCycle(): ?InventoryCycle
    {
        return InventoryCycle::where('status', 'active')->first();
    }

    public function getActiveCycleInfo(): ?InventoryCycle
    {
        return $this->getActiveCycle();
    }

    /**
     * Sanea lotes con saldo negativo y alinea la sumatoria de lotes para que coincida exactamente con la cantidad física contada.
     */
    private function ensureLotsMatchStock(Product $product, float $targetQuantity): ProductLot
    {
        // 1. Sanear cualquier lote con cantidad negativa (anomalía física)
        ProductLot::where('product_id', $product->id)
            ->where('quantity', '<', 0)
            ->update(['quantity' => 0]);

        $existingLots = ProductLot::where('product_id', $product->id)->get();

        if ($existingLots->isEmpty()) {
            return ProductLot::create([
                'product_id'      => $product->id,
                'lot_number'      => 'LOTE-AJUSTE',
                'expiration_date' => now()->addYears(2)->toDateString(),
                'quantity'        => max(0, $targetQuantity),
                'unit_cost'       => $product->unit_cost ?? 0,
            ]);
        }

        $currentSum = round((float) $existingLots->sum('quantity'), 4);
        $diff = round($targetQuantity - $currentSum, 4);

        if (abs($diff) > 0.0001) {
            if ($diff > 0) {
                // Aumentar stock: agregar la diferencia al lote activo más reciente
                $targetLot = $existingLots->where('quantity', '>', 0)->sortByDesc('id')->first()
                    ?? $existingLots->sortByDesc('id')->first();
                $targetLot->quantity = round($targetLot->quantity + $diff, 4);
                $targetLot->saveQuietly();
            } else {
                // Reducir stock: descontar secuencialmente con criterio FEFO (vencimiento más cercano / más antiguo primero)
                $remainingToReduce = abs($diff);
                $lotsWithStock = $existingLots->where('quantity', '>', 0)
                    ->sortBy(function ($lot) {
                        return [$lot->expiration_date ?? '9999-12-31', $lot->id];
                    });

                foreach ($lotsWithStock as $lot) {
                    if ($remainingToReduce <= 0) {
                        break;
                    }
                    $reduction = min($lot->quantity, $remainingToReduce);
                    $lot->quantity = round($lot->quantity - $reduction, 4);
                    $lot->saveQuietly();
                    $remainingToReduce = round($remainingToReduce - $reduction, 4);
                }

                $targetLot = $lotsWithStock->first() ?? $existingLots->sortByDesc('id')->first();
            }
        } else {
            $targetLot = $existingLots->where('quantity', '>', 0)->sortByDesc('id')->first()
                ?? $existingLots->sortByDesc('id')->first();
        }

        return $targetLot;
    }

    /**
     * Crea un movimiento de inventario tipo verificación cuando el conteo físico coincide con el stock en sistema.
     */
    private function createVerificationMovement(Product $product, float|int $stockQuantity, \DateTimeInterface $movementDate, ?int $productCountId = null, ?string $countType = null): void
    {
        $hasLots = ProductLot::where('product_id', $product->id)->exists();
        if ($hasLots) {
            $this->ensureLotsMatchStock($product, (float) $stockQuantity);
        }

        InventoryMovement::create([
            'product_id' => $product->id,
            'product_lot_id' => null,
            'movement_type' => 'verification',
            'quantity' => 0,
            'user_id' => Auth::id(),
            'product_count_id' => $productCountId,
            'count_type' => $countType,
            'stock_before' => $stockQuantity,
            'stock_after' => $stockQuantity,
            'movement_date' => $movementDate,
        ]);
    }

    public function calculateCurrentStock(Product $product): int
    {
        if (!$product->lots || $product->lots->isEmpty()) {
            return 0;
        }

        return (int) $product->lots
            ->filter(function ($lot) {
                return $lot->quantity > 0;
            })
            ->sum('quantity');
    }

    public function processAction(ProductCount $productCount, string $action, array $data = []): array
    {
        if ($productCount->status !== 'pending') {
            return [
                'success' => false,
                'message' => "Este conteo ya fue procesado. Estado actual: {$productCount->status}",
                'data' => null
            ];
        }

        return DB::transaction(function () use ($productCount, $action, $data) {
            try {
                if ($action === 'approve' || ($action === 'reject' && isset($data['corrected_quantity']))) {
                    return $this->approveOrCorrectCount($productCount, $data);
                } elseif ($action === 'reject') {
                    return $this->rejectCount($productCount);
                }

                return ['success' => false, 'message' => 'Acción no válida.', 'data' => null];

            } catch (\Exception $e) {
                Log::error('Error procesando acción de conteo', [
                    'product_count_id' => $productCount->id,
                    'action' => $action,
                    'data' => $data,
                    'error' => $e->getMessage()
                ]);

                return ['success' => false, 'message' => 'Error al procesar la acción: ' . $e->getMessage(), 'data' => null];
            }
        });
    }

    private function approveOrCorrectCount(ProductCount $productCount, array $data): array
    {
        $isCorrection = isset($data['corrected_quantity']);
        $finalQuantity = $isCorrection ? (float) $data['corrected_quantity'] : (float) $productCount->counted_quantity;

        $product = $productCount->product;
        
        // Sanear previamente cualquier lote con cantidad negativa para garantizar consistencia física
        ProductLot::where('product_id', $product->id)->where('quantity', '<', 0)->update(['quantity' => 0]);

        // Stock actual real antes de cualquier modificación (base física no negativa)
        $stockBefore = max(0.0, (float) $product->lots()->where('quantity', '>', 0)->sum('quantity'));
        $finalDiscrepancy = $finalQuantity - $stockBefore;
        
        // Sincronizar system_quantity con el stock al momento de la verificación
        $productCount->system_quantity = $stockBefore;

        $distributionsCreated = false;

        // Desactivar temporalmente el observer para evitar que genere movimientos duplicados
        ProductLotObserver::$skipMovementCreation = true;
        try {
            $enableLots = \App\Models\GeneralSetting::first()?->enable_lots ?? true;
            if (!$enableLots) {
                $uniqueLot = ProductLot::where('product_id', $product->id)
                    ->where('lot_number', 'LOTE-UNICO')
                    ->first();

                if (!$uniqueLot) {
                    $uniqueLot = ProductLot::create([
                        'product_id'      => $product->id,
                        'lot_number'      => 'LOTE-UNICO',
                        'expiration_date' => '2050-12-31',
                        'quantity'        => $finalQuantity,
                        'unit_cost'       => $product->unit_cost ?? 0,
                        'location'        => 'PRINCIPAL',
                        'supplier_id'     => null,
                    ]);
                } else {
                    $uniqueLot->update(['quantity' => $finalQuantity]);
                }

                ProductDistribution::create([
                    'product_count_id' => $productCount->id,
                    'product_lot_id'   => $uniqueLot->id,
                    'quantity'         => $finalQuantity,
                ]);
                $distributionsCreated = true;
            }

            if (!empty($data['updated_lots'])) {
                foreach ($data['updated_lots'] as $lotData) {
                    $lotToUpdate = ProductLot::find($lotData['id']);

                    if ($lotToUpdate && $lotToUpdate->product_id === $product->id) {
                        $updateData = ['quantity' => max(0, $lotData['quantity'])];
                        
                        if (isset($lotData['lot_number'])) {
                            $updateData['lot_number'] = $lotData['lot_number'];
                        }
                        if (isset($lotData['expiration_date'])) {
                            $updateData['expiration_date'] = $lotData['expiration_date'];
                        }
                        if (isset($lotData['location'])) {
                            $updateData['location'] = $lotData['location'];
                        }
                        
                        $lotToUpdate->update($updateData);

                        ProductDistribution::create([
                            'product_count_id' => $productCount->id,
                            'product_lot_id'   => $lotToUpdate->id,
                            'quantity'         => $updateData['quantity'],
                        ]);
                        $distributionsCreated = true;
                    } else {
                        Log::warning('Se intentó actualizar un lote no encontrado o no perteneciente al producto.', [
                            'lot_data'   => $lotData,
                            'product_id' => $product->id,
                        ]);
                    }
                }
            } elseif (!empty($data['lots_breakdown']) && is_array($data['lots_breakdown'])) {
                // Aplicar las cantidades contadas de lotes existentes cuando no viene updated_lots (ej. modo simple)
                foreach ($data['lots_breakdown'] as $lotData) {
                    if (empty($lotData['lot_id'])) {
                        continue;
                    }

                    $lotToUpdate = ProductLot::where('id', $lotData['lot_id'])
                        ->where('product_id', $product->id)
                        ->first();

                    if ($lotToUpdate) {
                        $lotQty = max(0, (float) ($lotData['quantity'] ?? 0));
                        $lotToUpdate->update(['quantity' => $lotQty]);

                        ProductDistribution::updateOrCreate(
                            [
                                'product_count_id' => $productCount->id,
                                'product_lot_id'   => $lotToUpdate->id,
                            ],
                            [
                                'quantity' => $lotQty,
                            ]
                        );
                        $distributionsCreated = true;
                    }
                }
            }

            if (!empty($data['new_lots'])) {
                $existingLotsWithCost = ProductLot::where('product_id', $product->id)
                    ->where('unit_cost', '>', 0)
                    ->get();

                $newLotUnitCost = $existingLotsWithCost->isNotEmpty()
                    ? round($existingLotsWithCost->avg('unit_cost'), 2)
                    : ($product->unit_price ?? 0);

                foreach ($data['new_lots'] as $lotData) {
                    $lotQty = max(0, (float) ($lotData['quantity'] ?? 0));
                    $lotNumber = trim((string) $lotData['lot_number']);
                    $existingLot = ProductLot::where('product_id', $product->id)
                        ->where('lot_number', $lotNumber)
                        ->first();

                    if ($existingLot) {
                        $existingLot->update([
                            'expiration_date' => $lotData['expiration_date'],
                            'location'        => $lotData['location'] ?? $existingLot->location,
                            'quantity'        => $lotQty,
                        ]);
                        $newLot = $existingLot;
                    } else {
                        $newLot = ProductLot::create([
                            'product_id'      => $product->id,
                            'lot_number'      => $lotNumber,
                            'expiration_date' => $lotData['expiration_date'],
                            'location'        => $lotData['location'] ?? null,
                            'quantity'        => $lotQty,
                            'unit_cost'       => $newLotUnitCost,
                            'supplier_id'     => null,
                        ]);
                    }

                    ProductDistribution::updateOrCreate(
                        [
                            'product_count_id' => $productCount->id,
                            'product_lot_id'   => $newLot->id,
                        ],
                        [
                            'quantity' => $newLot->quantity,
                        ]
                    );
                    $distributionsCreated = true;
                }
            }

            // Actualizar lotes y stock individual de variaciones si el conteo incluye desglose por variantes
            if (!empty($data['variants_breakdown']) && is_array($data['variants_breakdown'])) {
                foreach ($data['variants_breakdown'] as $variantItem) {
                    if (!empty($variantItem['variant_id'])) {
                        $this->syncVariantLotQuantity(
                            $product,
                            (int) $variantItem['variant_id'],
                            max(0, (int) ($variantItem['quantity'] ?? 0))
                        );
                        $distributionsCreated = true;
                    }
                }
            } else {
                if ($this->syncVariantDistributionsIfSupported($productCount, $product)) {
                    $distributionsCreated = true;
                }
            }

            // Si se crearon distribuciones manuales (por lotes actualizados o nuevos):
            if ($distributionsCreated) {
                $stockAfter = (float) $product->lots()->sum('quantity');
                $product->updateQuietly(['stock' => $stockAfter]);
                $diff = round($stockAfter - $stockBefore, 4);

                if (abs($diff) > 0.0001) {
                    $targetLot = $product->lots()->where('quantity', '>', 0)->first() ?? $product->lots()->first();
                    InventoryMovement::create([
                        'product_id'       => $product->id,
                        'product_lot_id'   => $targetLot?->id,
                        'movement_type'    => $diff > 0 ? 'adjustment' : 'loss',
                        'quantity'         => $diff,
                        'invoice_id'       => null,
                        'supplier_id'      => null,
                        'order_id'         => null,
                        'user_id'          => Auth::id(),
                        'product_count_id' => $productCount->id,
                        'count_type'       => 'product_count',
                        'stock_before'     => $stockBefore,
                        'stock_after'      => $stockAfter,
                        'movement_date'    => now(),
                    ]);
                } else {
                    $this->createVerificationMovement($product, $stockAfter, now(), $productCount->id, 'product_count');
                }
            } else {
                // Si no se creó ninguna distribución manual (Modo Simple / sin doble verificación):
                $targetLot = $this->ensureLotsMatchStock($product, $finalQuantity);

                ProductDistribution::create([
                    'product_count_id' => $productCount->id,
                    'product_lot_id'   => $targetLot->id,
                    'quantity'         => $targetLot->quantity,
                ]);

                $stockAfter = (float) $product->lots()->sum('quantity');
                $product->updateQuietly(['stock' => $stockAfter]);
                $diff = round($stockAfter - $stockBefore, 4);

                if (abs($diff) > 0.0001) {
                    InventoryMovement::create([
                        'product_id'       => $product->id,
                        'product_lot_id'   => $targetLot->id,
                        'movement_type'    => $diff > 0 ? 'adjustment' : 'loss',
                        'quantity'         => $diff,
                        'invoice_id'       => null,
                        'supplier_id'      => null,
                        'order_id'         => null,
                        'user_id'          => Auth::id(),
                        'product_count_id' => $productCount->id,
                        'count_type'       => 'product_count',
                        'stock_before'     => $stockBefore,
                        'stock_after'      => $stockAfter,
                        'movement_date'    => now(),
                    ]);
                } else {
                    $this->createVerificationMovement($product, $stockAfter, now(), $productCount->id, 'product_count');
                }
            }
        } finally {
            ProductLotObserver::$skipMovementCreation = false;
        }

        // Evaluación de penalizaciones para el operador que reportó el conteo inicial
        $originalCounted = (float) $productCount->getOriginal('counted_quantity');
        $correctionDiff = $isCorrection ? abs($originalCounted - $finalQuantity) : 0;
        
        $errorPenaltyType = null;
        $penaltyPoints = 0;

        // Si el operador original reportó discrepancia pero en la verificación física el stock del sistema estaba exacto: Falsa Discrepancia (-5 pts)
        if ($finalDiscrepancy == 0 && abs($originalCounted - $stockBefore) > 0.0001) {
            $errorPenaltyType = 'false_discrepancy';
            $penaltyPoints = 5;
        } elseif ($isCorrection && $correctionDiff > 0.0001) {
            // Si la discrepancia reportada por el operador fue incorrecta/variable a la real: Discrepancia Errónea (-3 pts)
            $errorPenaltyType = 'wrong_discrepancy';
            $penaltyPoints = 3;
        }

        $productCount->counted_quantity      = $finalQuantity;
        $productCount->discrepancy           = $finalDiscrepancy;
        $productCount->status                = 'approved';
        $productCount->supervisor_id         = Auth::id();
        $productCount->correction_difference = $correctionDiff;
        $productCount->error_penalty_type    = $errorPenaltyType;
        $productCount->penalty_points        = $penaltyPoints;
        $productCount->save();

        $productCount->load(['product', 'user', 'distributions.productLot']);

        $message = $finalDiscrepancy == 0
            ? "Conteo verificado: lo contado coincide con el sistema para '{$productCount->product->name}'. No se realizó ajuste."
            : "Ajuste de inventario aplicado exitosamente a '{$productCount->product->name}'.";

        return [
            'success' => true,
            'message' => $message,
            'data'    => $productCount
        ];
    }

    private function rejectCount(ProductCount $productCount): array
    {
        $productCount->update([
            'status' => 'rejected',
            'supervisor_id' => Auth::id()
        ]);

        $productCount->load(['product', 'user']);

        return [
            'success' => true,
            'message' => "Conteo rechazado. No se realizaron cambios en el inventario de '{$productCount->product->name}'.",
            'data' => $productCount
        ];
    }

    public function createInvoiceCount(int $productId, array $data): array
    {
        return DB::transaction(function () use ($productId, $data) {
            try {
                $product = Product::findOrFail($productId);
                $activeCycle = $this->getActiveCycle();

                if (!$activeCycle) {
                    return ['success' => false, 'message' => 'No existe un ciclo activo.', 'data' => null];
                }

                $barcodeRequiredGlobal = \App\Models\GeneralSetting::first()?->cyclic_inventory_barcode_required ?? true;
                $allowWithoutBarcode = (bool) ($data['allow_without_barcode'] ?? false);
                if ($barcodeRequiredGlobal && !$allowWithoutBarcode) {
                    if ($product->barcode && isset($data['barcode']) && $product->barcode !== $data['barcode']) {
                        return ['success' => false, 'message' => 'El código de barras no coincide.', 'data' => null];
                    }
                }

                // Sanear deudas virtuales / lotes negativos antes de evaluar conteo físico
                ProductLot::where('product_id', $productId)->where('quantity', '<', 0)->update(['quantity' => 0]);
                $data['system_quantity'] = max(0.0, (float) ($data['system_quantity'] ?? 0));

                $expectedDiscrepancy = round((float) $data['counted_quantity'] - (float) $data['system_quantity'], 3);
                if (abs($expectedDiscrepancy - (float) ($data['discrepancy'] ?? 0)) > 0.001) {
                    $data['discrepancy'] = $expectedDiscrepancy;
                }

                $finalDiscrepancy = round((float) ($data['discrepancy'] ?? 0), 3);
                $status = (abs($finalDiscrepancy) < 0.0001) ? 'approved' : 'pending';
                $supervisorId = null;
                $userId = Auth::id();
                $today = now()->toDateString();

                // Calcular total de productos contados hoy por el usuario en el ciclo activo (todas las secciones)
                $todayProductCounts = ProductCount::where('user_id', $userId)
                    ->where('cycle_id', $activeCycle->id)
                    ->whereDate('created_at', $today)
                    ->count();

                $todaySaleCounts = SaleCount::where('user_id', $userId)
                    ->where('cycle_id', $activeCycle->id)
                    ->whereDate('created_at', $today)
                    ->count();

                $todayInvoiceCounts = InvoiceCount::where('user_id', $userId)
                    ->where('cycle_id', $activeCycle->id)
                    ->whereDate('created_at', $today)
                    ->count();

                $todayTotalCounted = $todayProductCounts + $todaySaleCounts + $todayInvoiceCounts;
                $currentCountIndex = $todayTotalCounted + 1;

                // Escala de puntos progresivos: 1-60 (1 pt), 61-120 (1.5 pts), 121-180 (2 pts), 181-240 (2.5 pts), 241+ (3 pts)
                $pointsEarned = match (true) {
                    $currentCountIndex > 240 => 3.0,
                    $currentCountIndex > 180 => 2.5,
                    $currentCountIndex > 120 => 2.0,
                    $currentCountIndex > 60  => 1.5,
                    default                  => 1.0,
                };

                $invoiceCount = InvoiceCount::create([
                    'product_id'       => $product->id,
                    'user_id'          => $userId,
                    'cycle_id'         => $activeCycle->id,
                    'system_quantity'  => $data['system_quantity'],
                    'counted_quantity' => $data['counted_quantity'],
                    'discrepancy'      => $finalDiscrepancy,
                    'status'           => $status,
                    'supervisor_id'    => $supervisorId,
                    'type'             => $data['type'] ?? 'invoice',
                    'invoice_id'       => $data['invoice_id'] ?? null,
                    'points_earned'    => $pointsEarned,
                ]);

                $invoiceCount->load(['product', 'user', 'cycle']);

                // Registrar desglose por lotes si fue auditado en farmacia
                if (!empty($data['lots_breakdown']) && is_array($data['lots_breakdown'])) {
                    foreach ($data['lots_breakdown'] as $lotItem) {
                        if (!empty($lotItem['lot_id'])) {
                            \App\Models\InvoiceCountDistribution::create([
                                'invoice_count_id' => $invoiceCount->id,
                                'product_lot_id'   => $lotItem['lot_id'],
                                'quantity'         => max(0, (float) ($lotItem['quantity'] ?? 0)),
                            ]);

                            if ($status === 'approved') {
                                ProductLot::where('id', $lotItem['lot_id'])
                                    ->where('product_id', $product->id)
                                    ->update(['quantity' => max(0, (float) ($lotItem['quantity'] ?? 0))]);
                            }
                        }
                    }
                }

                // Crear nuevos lotes físicos reportados durante el conteo de factura
                if (!empty($data['new_lots']) && is_array($data['new_lots'])) {
                    $this->persistNewLotsForCount(
                        $product,
                        $data['new_lots'],
                        \App\Models\InvoiceCountDistribution::class,
                        'invoice_count_id',
                        $invoiceCount->id,
                        $status === 'approved'
                    );
                }

                if ($status === 'approved') {
                    $this->createVerificationMovement($product, $data['system_quantity'], $invoiceCount->created_at, $invoiceCount->id, 'invoice_count');
                }

                $message = $status === 'approved' 
                    ? "Conteo de factura verificado y aprobado automáticamente."
                    : "Conteo de factura registrado.";

                return ['success' => true, 'message' => $message, 'data' => $invoiceCount];

            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
                return ['success' => false, 'message' => 'Producto no encontrado.', 'data' => null];
            } catch (\Exception $e) {
                Log::error('Error al registrar conteo de factura', ['error' => $e->getMessage()]);
                return ['success' => false, 'message' => 'Error interno: ' . $e->getMessage(), 'data' => null];
            }
        });
    }

    public function processInvoiceCountAction(InvoiceCount $invoiceCount, string $action, array $data = []): array
    {
        if ($invoiceCount->status !== 'pending') {
            return ['success' => false, 'message' => "Este conteo de factura ya fue procesado. Estado actual: {$invoiceCount->status}", 'data' => null];
        }

        return DB::transaction(function () use ($invoiceCount, $action, $data) {
            try {
                if ($action === 'approve' || ($action === 'reject' && isset($data['corrected_quantity']))) {
                    return $this->approveOrCorrectInvoiceCount($invoiceCount, $data);
                } elseif ($action === 'reject') {
                    return $this->rejectInvoiceCount($invoiceCount);
                }
                return ['success' => false, 'message' => 'Acción no válida.', 'data' => null];
            } catch (\Exception $e) {
                Log::error('Error procesando acción de conteo de factura', ['invoice_count_id' => $invoiceCount->id, 'error' => $e->getMessage()]);
                return ['success' => false, 'message' => 'Error al procesar la acción: ' . $e->getMessage(), 'data' => null];
            }
        });
    }

    private function approveOrCorrectInvoiceCount(InvoiceCount $invoiceCount, array $data): array
    {
        $isCorrection = isset($data['corrected_quantity']);
        $finalQuantity = $isCorrection ? (float) $data['corrected_quantity'] : (float) $invoiceCount->counted_quantity;
        
        $product = $invoiceCount->product;

        // Sanear previamente cualquier lote con cantidad negativa para garantizar consistencia física
        ProductLot::where('product_id', $product->id)->where('quantity', '<', 0)->update(['quantity' => 0]);

        // Stock actual real antes de cualquier modificación (base física no negativa)
        $stockBefore = max(0.0, (float) $product->lots()->where('quantity', '>', 0)->sum('quantity'));
        $finalDiscrepancy = $finalQuantity - $stockBefore;
        
        // Sincronizar system_quantity con el stock al momento de la verificación
        $invoiceCount->system_quantity = $stockBefore;

        $distributionsCreated = false;

        ProductLotObserver::$skipMovementCreation = true;
        try {
            if (!empty($data['updated_lots'])) {
                foreach ($data['updated_lots'] as $lotData) {
                    $lotToUpdate = ProductLot::find($lotData['id']);
                    if ($lotToUpdate && $lotToUpdate->product_id === $product->id) {
                        $updateData = ['quantity' => max(0, $lotData['quantity'])];
                        if (isset($lotData['lot_number'])) $updateData['lot_number'] = $lotData['lot_number'];
                        if (isset($lotData['expiration_date'])) $updateData['expiration_date'] = $lotData['expiration_date'];
                        if (isset($lotData['location'])) $updateData['location'] = $lotData['location'];
                        $lotToUpdate->update($updateData);
                        InvoiceCountDistribution::create([
                            'invoice_count_id' => $invoiceCount->id,
                            'product_lot_id'   => $lotToUpdate->id,
                            'quantity'         => $updateData['quantity'],
                        ]);
                        $distributionsCreated = true;
                    }
                }
            }

            if (!empty($data['new_lots'])) {
                $existingLotsWithCost = ProductLot::where('product_id', $product->id)->where('unit_cost', '>', 0)->get();
                $newLotUnitCost = $existingLotsWithCost->isNotEmpty() ? round($existingLotsWithCost->avg('unit_cost'), 2) : ($product->unit_price ?? 0);

                foreach ($data['new_lots'] as $lotData) {
                    $newLot = ProductLot::create([
                        'product_id'      => $product->id,
                        'lot_number'      => $lotData['lot_number'],
                        'expiration_date' => $lotData['expiration_date'],
                        'location'        => $lotData['location'] ?? null,
                        'quantity'        => max(0, $lotData['quantity']),
                        'unit_cost'       => $newLotUnitCost,
                        'supplier_id'     => null,
                    ]);
                    InvoiceCountDistribution::create([
                        'invoice_count_id' => $invoiceCount->id,
                        'product_lot_id'   => $newLot->id,
                        'quantity'         => $newLot->quantity,
                    ]);
                    $distributionsCreated = true;
                }
            }

            // Actualizar stock individual de variaciones si el conteo incluye desglose por variantes
            if (!empty($data['variants_breakdown']) && is_array($data['variants_breakdown'])) {
                foreach ($data['variants_breakdown'] as $variantItem) {
                    if (!empty($variantItem['variant_id'])) {
                        ProductVariant::where('id', $variantItem['variant_id'])
                            ->where('product_id', $product->id)
                            ->update(['stock' => max(0, (int) ($variantItem['quantity'] ?? 0))]);
                    }
                }
            } else {
                $this->syncVariantDistributionsIfSupported($invoiceCount, $product);
            }

            // Si se crearon distribuciones manuales (por lotes actualizados o nuevos):
            if ($distributionsCreated) {
                $stockAfter = (float) $product->lots()->sum('quantity');
                $product->updateQuietly(['stock' => $stockAfter]);
                $diff = round($stockAfter - $stockBefore, 4);

                if (abs($diff) > 0.0001) {
                    $targetLot = $product->lots()->where('quantity', '>', 0)->first() ?? $product->lots()->first();
                    InventoryMovement::create([
                        'product_id'       => $product->id,
                        'product_lot_id'   => $targetLot?->id,
                        'movement_type'    => $diff > 0 ? 'adjustment' : 'loss',
                        'quantity'         => $diff,
                        'invoice_id'       => null,
                        'supplier_id'      => null,
                        'order_id'         => null,
                        'user_id'          => Auth::id(),
                        'product_count_id' => $invoiceCount->id,
                        'count_type'       => 'invoice_count',
                        'stock_before'     => $stockBefore,
                        'stock_after'      => $stockAfter,
                        'movement_date'    => now(),
                    ]);
                } else {
                    $this->createVerificationMovement($product, $stockAfter, now(), $invoiceCount->id, 'invoice_count');
                }
            } else {
                // Si no se creó ninguna distribución manual (Modo Simple / sin doble verificación):
                $targetLot = $this->ensureLotsMatchStock($product, $finalQuantity);

                InvoiceCountDistribution::create([
                    'invoice_count_id' => $invoiceCount->id,
                    'product_lot_id'   => $targetLot->id,
                    'quantity'         => $targetLot->quantity,
                ]);

                $stockAfter = (float) $product->lots()->sum('quantity');
                $product->updateQuietly(['stock' => $stockAfter]);
                $diff = round($stockAfter - $stockBefore, 4);

                if (abs($diff) > 0.0001) {
                    InventoryMovement::create([
                        'product_id'       => $product->id,
                        'product_lot_id'   => $targetLot->id,
                        'movement_type'    => $diff > 0 ? 'adjustment' : 'loss',
                        'quantity'         => $diff,
                        'invoice_id'       => null,
                        'supplier_id'      => null,
                        'order_id'         => null,
                        'user_id'          => Auth::id(),
                        'product_count_id' => $invoiceCount->id,
                        'count_type'       => 'invoice_count',
                        'stock_before'     => $stockBefore,
                        'stock_after'      => $stockAfter,
                        'movement_date'    => now(),
                    ]);
                } else {
                    $this->createVerificationMovement($product, $stockAfter, now(), $invoiceCount->id, 'invoice_count');
                }
            }
        } finally {
            ProductLotObserver::$skipMovementCreation = false;
        }

        $originalCounted = (float) $invoiceCount->getOriginal('counted_quantity');
        $correctionDiff = $isCorrection ? abs($originalCounted - $finalQuantity) : 0;
        
        $errorPenaltyType = null;
        $penaltyPoints = 0;

        if ($finalDiscrepancy == 0 && abs($originalCounted - $stockBefore) > 0.0001) {
            $errorPenaltyType = 'false_discrepancy';
            $penaltyPoints = 5;
        } elseif ($isCorrection && $correctionDiff > 0.0001) {
            $errorPenaltyType = 'wrong_discrepancy';
            $penaltyPoints = 3;
        }

        $invoiceCount->counted_quantity      = $finalQuantity;
        $invoiceCount->discrepancy           = $finalDiscrepancy;
        $invoiceCount->status                = 'approved';
        $invoiceCount->supervisor_id         = Auth::id();
        $invoiceCount->correction_difference = $correctionDiff;
        $invoiceCount->error_penalty_type    = $errorPenaltyType;
        $invoiceCount->penalty_points        = $penaltyPoints;
        $invoiceCount->save();

        $invoiceCount->load(['product', 'user', 'distributions.productLot']);
        $message = $finalDiscrepancy == 0
            ? "Conteo de factura verificado: coincide con sistema para '{$product->name}'. No se realizó ajuste."
            : "Ajuste de factura para '{$product->name}' aplicado.";
        return ['success' => true, 'message' => $message, 'data' => $invoiceCount];
    }

    private function rejectInvoiceCount(InvoiceCount $invoiceCount): array
    {
        $invoiceCount->update(['status' => 'rejected', 'supervisor_id' => Auth::id()]);
        $invoiceCount->load(['product', 'user']);
        return ['success' => true, 'message' => "Conteo de factura para '{$invoiceCount->product->name}' rechazado.", 'data' => $invoiceCount];
    }

    public function closeActiveCycle(bool $rejectPending = false): array
    {
        return DB::transaction(function () use ($rejectPending) {
            $activeCycle = $this->getActiveCycle();

            if (!$activeCycle) {
                return ['success' => false, 'message' => 'No se encontró ningún ciclo de inventario activo para cerrar.'];
            }

            if ($rejectPending) {
                ProductCount::where('cycle_id', $activeCycle->id)
                    ->where('status', 'pending')
                    ->update(['status' => 'rejected']);

                InvoiceCount::where('cycle_id', $activeCycle->id)
                    ->where('status', 'pending')
                    ->update(['status' => 'rejected']);

                SaleCount::where('cycle_id', $activeCycle->id)
                    ->where('status', 'pending')
                    ->update(['status' => 'rejected']);
            } else {
                $hasPendingProductCounts = ProductCount::where('cycle_id', $activeCycle->id)
                    ->where('status', 'pending')
                    ->exists();

                $hasPendingInvoiceCounts = InvoiceCount::where('cycle_id', $activeCycle->id)
                    ->where('status', 'pending')
                    ->exists();

                $hasPendingSaleCounts = SaleCount::where('cycle_id', $activeCycle->id)
                    ->where('status', 'pending')
                    ->exists();

                if ($hasPendingProductCounts || $hasPendingInvoiceCounts || $hasPendingSaleCounts) {
                    return [
                        'success' => false,
                        'message' => 'No se puede cerrar el ciclo. Aún existen conteos pendientes de aprobación o rechazo.'
                    ];
                }
            }

            $activeCycle->status = 'closed';
            $activeCycle->end_date = now();
            $activeCycle->save();

            return ['success' => true, 'message' => 'El ciclo de inventario ha sido cerrado exitosamente.'];
        });
    }

    public function createNewCycle(): array
    {
        if ($this->hasActiveCycle()) {
            return ['success' => false, 'message' => 'Ya existe un ciclo de inventario activo.'];
        }

        InventoryCycle::create([
            'start_date' => now(),
            'end_date' => null,
            'status' => 'active',
            'created_by_id' => Auth::id(),
        ]);

        return ['success' => true, 'message' => 'Nuevo ciclo de inventario creado y activado.'];
    }

    public function hasActiveCycle(): bool
    {
        return InventoryCycle::where('status', 'active')->exists();
    }

    public function createSaleCount(int $productId, array $data): array
    {
        return DB::transaction(function () use ($productId, $data) {
            try {
                $product = Product::findOrFail($productId);
                $activeCycle = $this->getActiveCycle();

                if (!$activeCycle) {
                    return ['success' => false, 'message' => 'No existe un ciclo de inventario activo.', 'data' => null];
                }

                $barcodeRequiredGlobal = \App\Models\GeneralSetting::first()?->cyclic_inventory_barcode_required ?? true;
                $allowWithoutBarcode = (bool) ($data['allow_without_barcode'] ?? false);

                // Solo validar código de barras si la configuración global lo exige y no se permite sin código de barras
                if ($barcodeRequiredGlobal && !$allowWithoutBarcode) {
                    if ($product->barcode && isset($data['barcode']) && $product->barcode !== $data['barcode']) {
                        return ['success' => false, 'message' => 'El código de barras no coincide con el producto.', 'data' => null];
                    }
                }

                // Sanear deudas virtuales / lotes negativos antes de evaluar conteo físico
                ProductLot::where('product_id', $productId)->where('quantity', '<', 0)->update(['quantity' => 0]);
                $data['system_quantity'] = max(0.0, (float) ($data['system_quantity'] ?? 0));

                $expectedDiscrepancy = round((float) $data['counted_quantity'] - (float) $data['system_quantity'], 3);
                if (abs($expectedDiscrepancy - (float) ($data['discrepancy'] ?? 0)) > 0.001) {
                    $data['discrepancy'] = $expectedDiscrepancy;
                }

                // Si no hay discrepancia, aprobar automáticamente sin supervisor
                $finalDiscrepancy = round((float) ($data['discrepancy'] ?? 0), 3);
                $status = (abs($finalDiscrepancy) < 0.0001) ? 'approved' : 'pending';
                $supervisorId = null; // No hay supervisor cuando se aprueba automáticamente
                $userId = Auth::id();
                $today = now()->toDateString();

                // Calcular total de productos contados hoy por el usuario en el ciclo activo (todas las secciones)
                $todayProductCounts = ProductCount::where('user_id', $userId)
                    ->where('cycle_id', $activeCycle->id)
                    ->whereDate('created_at', $today)
                    ->count();

                $todaySaleCounts = SaleCount::where('user_id', $userId)
                    ->where('cycle_id', $activeCycle->id)
                    ->whereDate('created_at', $today)
                    ->count();

                $todayInvoiceCounts = InvoiceCount::where('user_id', $userId)
                    ->where('cycle_id', $activeCycle->id)
                    ->whereDate('created_at', $today)
                    ->count();

                $todayTotalCounted = $todayProductCounts + $todaySaleCounts + $todayInvoiceCounts;
                $currentCountIndex = $todayTotalCounted + 1;

                // Escala de puntos progresivos: 1-60 (1 pt), 61-120 (1.5 pts), 121-180 (2 pts), 181-240 (2.5 pts), 241+ (3 pts)
                $pointsEarned = match (true) {
                    $currentCountIndex > 240 => 3.0,
                    $currentCountIndex > 180 => 2.5,
                    $currentCountIndex > 120 => 2.0,
                    $currentCountIndex > 60  => 1.5,
                    default                  => 1.0,
                };

                $saleCount = SaleCount::create([
                    'product_id'       => $product->id,
                    'user_id'          => $userId,
                    'cycle_id'         => $activeCycle->id,
                    'system_quantity'  => $data['system_quantity'],
                    'counted_quantity' => $data['counted_quantity'],
                    'discrepancy'      => $finalDiscrepancy,
                    'status'           => $status,
                    'supervisor_id'    => $supervisorId,
                    'type'             => 'sale',
                    'points_earned'    => $pointsEarned,
                ]);

                $saleCount->load(['product', 'user', 'cycle']);

                // Registrar desglose por lotes si fue auditado en farmacia
                if (!empty($data['lots_breakdown']) && is_array($data['lots_breakdown'])) {
                    foreach ($data['lots_breakdown'] as $lotItem) {
                        if (!empty($lotItem['lot_id'])) {
                            \App\Models\SaleCountDistribution::create([
                                'sale_count_id'  => $saleCount->id,
                                'product_lot_id' => $lotItem['lot_id'],
                                'quantity'       => max(0, (float) ($lotItem['quantity'] ?? 0)),
                            ]);

                            if ($status === 'approved') {
                                ProductLot::where('id', $lotItem['lot_id'])
                                    ->where('product_id', $product->id)
                                    ->update(['quantity' => max(0, (float) ($lotItem['quantity'] ?? 0))]);
                            }
                        }
                    }
                }

                // Crear nuevos lotes físicos reportados durante el conteo de venta
                if (!empty($data['new_lots']) && is_array($data['new_lots'])) {
                    $this->persistNewLotsForCount(
                        $product,
                        $data['new_lots'],
                        \App\Models\SaleCountDistribution::class,
                        'sale_count_id',
                        $saleCount->id,
                        $status === 'approved'
                    );
                }

                if ($status === 'approved') {
                    $this->createVerificationMovement($product, $data['system_quantity'], $saleCount->created_at, $saleCount->id, 'sale_count');
                }

                $message = $status === 'approved' 
                    ? "Conteo de punto de venta registrado y aprobado automáticamente (sin discrepancia)."
                    : "Conteo de punto de venta registrado.";

                return ['success' => true, 'message' => $message, 'data' => $saleCount];

            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
                return ['success' => false, 'message' => 'Producto no encontrado.', 'data' => null];
            } catch (\Exception $e) {
                Log::error('Error al registrar conteo de punto de venta', ['error' => $e->getMessage()]);
                return ['success' => false, 'message' => 'Error interno: ' . $e->getMessage(), 'data' => null];
            }
        });
    }

    private function approveOrCorrectSaleCount(SaleCount $saleCount, array $data): array
    {
        $isCorrection = isset($data['corrected_quantity']);
        $finalQuantity = $isCorrection ? (float) $data['corrected_quantity'] : (float) $saleCount->counted_quantity;
        
        $product = $saleCount->product;

        // Sanear previamente cualquier lote con cantidad negativa para garantizar consistencia física
        ProductLot::where('product_id', $product->id)->where('quantity', '<', 0)->update(['quantity' => 0]);

        // Stock actual real antes de cualquier modificación (base física no negativa)
        $stockBefore = max(0.0, (float) $product->lots()->where('quantity', '>', 0)->sum('quantity'));
        $finalDiscrepancy = $finalQuantity - $stockBefore;
        
        // Sincronizar system_quantity con el stock al momento de la verificación
        $saleCount->system_quantity = $stockBefore;

        $distributionsCreated = false;

        ProductLotObserver::$skipMovementCreation = true;
        try {
            if (!empty($data['updated_lots'])) {
                foreach ($data['updated_lots'] as $lotData) {
                    $lotToUpdate = ProductLot::find($lotData['id']);
                    if ($lotToUpdate && $lotToUpdate->product_id === $product->id) {
                        $updateData = ['quantity' => $lotData['quantity']];
                        if (isset($lotData['lot_number'])) $updateData['lot_number'] = $lotData['lot_number'];
                        if (isset($lotData['expiration_date'])) $updateData['expiration_date'] = $lotData['expiration_date'];
                        if (isset($lotData['location'])) $updateData['location'] = $lotData['location'];
                        $lotToUpdate->update($updateData);
                        SaleCountDistribution::create([
                            'sale_count_id'  => $saleCount->id,
                            'product_lot_id' => $lotToUpdate->id,
                            'quantity'       => $lotData['quantity'],
                        ]);
                        $distributionsCreated = true;
                    }
                }
            }

            if (!empty($data['new_lots'])) {
                $existingLotsWithCost = ProductLot::where('product_id', $product->id)->where('unit_cost', '>', 0)->get();
                $newLotUnitCost = $existingLotsWithCost->isNotEmpty() ? round($existingLotsWithCost->avg('unit_cost'), 2) : ($product->unit_price ?? 0);

                foreach ($data['new_lots'] as $lotData) {
                    $newLot = ProductLot::create([
                        'product_id'      => $product->id,
                        'lot_number'      => $lotData['lot_number'],
                        'expiration_date' => $lotData['expiration_date'],
                        'location'        => $lotData['location'] ?? null,
                        'quantity'        => $lotData['quantity'],
                        'unit_cost'       => $newLotUnitCost,
                        'supplier_id'     => null,
                    ]);
                    SaleCountDistribution::create([
                        'sale_count_id'  => $saleCount->id,
                        'product_lot_id' => $newLot->id,
                        'quantity'       => $newLot->quantity,
                    ]);
                    $distributionsCreated = true;
                }
            }

            // Actualizar stock individual de variaciones si el conteo incluye desglose por variantes
            if (!empty($data['variants_breakdown']) && is_array($data['variants_breakdown'])) {
                foreach ($data['variants_breakdown'] as $variantItem) {
                    if (!empty($variantItem['variant_id'])) {
                        ProductVariant::where('id', $variantItem['variant_id'])
                            ->where('product_id', $product->id)
                            ->update(['stock' => max(0, (int) ($variantItem['quantity'] ?? 0))]);
                    }
                }
            } else {
                $this->syncVariantDistributionsIfSupported($saleCount, $product);
            }

            // Si se crearon distribuciones manuales (por lotes actualizados o nuevos):
            if ($distributionsCreated) {
                $stockAfter = (float) $product->lots()->sum('quantity');
                $product->updateQuietly(['stock' => $stockAfter]);
                $diff = round($stockAfter - $stockBefore, 4);

                if (abs($diff) > 0.0001) {
                    $targetLot = $product->lots()->where('quantity', '>', 0)->first() ?? $product->lots()->first();
                    InventoryMovement::create([
                        'product_id'       => $product->id,
                        'product_lot_id'   => $targetLot?->id,
                        'movement_type'    => $diff > 0 ? 'adjustment' : 'loss',
                        'quantity'         => $diff,
                        'invoice_id'       => null,
                        'supplier_id'      => null,
                        'order_id'         => null,
                        'user_id'          => Auth::id(),
                        'product_count_id' => $saleCount->id,
                        'count_type'       => 'sale_count',
                        'stock_before'     => $stockBefore,
                        'stock_after'      => $stockAfter,
                        'movement_date'    => now(),
                    ]);
                } else {
                    $this->createVerificationMovement($product, $stockAfter, now(), $saleCount->id, 'sale_count');
                }
            } else {
                // Si no se creó ninguna distribución manual (Modo Simple / sin doble verificación):
                $targetLot = $this->ensureLotsMatchStock($product, $finalQuantity);

                SaleCountDistribution::create([
                    'sale_count_id'  => $saleCount->id,
                    'product_lot_id' => $targetLot->id,
                    'quantity'       => $targetLot->quantity,
                ]);

                $stockAfter = (float) $product->lots()->sum('quantity');
                $product->updateQuietly(['stock' => $stockAfter]);
                $diff = round($stockAfter - $stockBefore, 4);

                if (abs($diff) > 0.0001) {
                    InventoryMovement::create([
                        'product_id'       => $product->id,
                        'product_lot_id'   => $targetLot->id,
                        'movement_type'    => $diff > 0 ? 'adjustment' : 'loss',
                        'quantity'         => $diff,
                        'invoice_id'       => null,
                        'supplier_id'      => null,
                        'order_id'         => null,
                        'user_id'          => Auth::id(),
                        'product_count_id' => $saleCount->id,
                        'count_type'       => 'sale_count',
                        'stock_before'     => $stockBefore,
                        'stock_after'      => $stockAfter,
                        'movement_date'    => now(),
                    ]);
                } else {
                    $this->createVerificationMovement($product, $stockAfter, now(), $saleCount->id, 'sale_count');
                }
            }
        } finally {
            ProductLotObserver::$skipMovementCreation = false;
        }

        $originalCounted = (float) $saleCount->getOriginal('counted_quantity');
        $correctionDiff = $isCorrection ? abs($originalCounted - $finalQuantity) : 0;
        
        $errorPenaltyType = null;
        $penaltyPoints = 0;

        if ($finalDiscrepancy == 0 && abs($originalCounted - $stockBefore) > 0.0001) {
            $errorPenaltyType = 'false_discrepancy';
            $penaltyPoints = 5;
        } elseif ($isCorrection && $correctionDiff > 0.0001) {
            $errorPenaltyType = 'wrong_discrepancy';
            $penaltyPoints = 3;
        }

        $saleCount->counted_quantity      = $finalQuantity;
        $saleCount->discrepancy           = $finalDiscrepancy;
        $saleCount->status                = 'approved';
        $saleCount->supervisor_id         = Auth::id();
        $saleCount->correction_difference = $correctionDiff;
        $saleCount->error_penalty_type    = $errorPenaltyType;
        $saleCount->penalty_points        = $penaltyPoints;
        $saleCount->save();

        $saleCount->load(['product', 'user', 'distributions.productLot']);
        $message = $finalDiscrepancy == 0
            ? "Conteo de punto de venta verificado: coincide con sistema para '{$product->name}'. No se realizó ajuste."
            : "Ajuste de punto de venta para '{$product->name}' aplicado.";
        return ['success' => true, 'message' => $message, 'data' => $saleCount];
    }

    private function rejectSaleCount(SaleCount $saleCount): array
    {
        $saleCount->update(['status' => 'rejected', 'supervisor_id' => Auth::id()]);
        $saleCount->load(['product', 'user']);
        return ['success' => true, 'message' => "Conteo de punto de venta para '{$saleCount->product->name}' rechazado.", 'data' => $saleCount];
    }

    public function processSaleCountAction(SaleCount $saleCount, string $action, array $data = []): array
    {
        if ($saleCount->status !== 'pending') {
            return ['success' => false, 'message' => "Este conteo de punto de venta ya fue procesado. Estado actual: {$saleCount->status}", 'data' => null];
        }

        return DB::transaction(function () use ($saleCount, $action, $data) {
            try {
                if ($action === 'approve' || ($action === 'reject' && isset($data['corrected_quantity']))) {
                    return $this->approveOrCorrectSaleCount($saleCount, $data);
                } elseif ($action === 'reject') {
                    return $this->rejectSaleCount($saleCount);
                }
                return ['success' => false, 'message' => 'Acción no válida.', 'data' => null];
            } catch (\Exception $e) {
                Log::error('Error procesando acción de conteo de punto de venta', ['sale_count_id' => $saleCount->id, 'error' => $e->getMessage()]);
                return ['success' => false, 'message' => 'Error al procesar la acción: ' . $e->getMessage(), 'data' => null];
            }
        });
    }

    public function updateDiscrepancy($model, $newDiscrepancy): array
    {
        return DB::transaction(function () use ($model, $newDiscrepancy) {
            try {
                $settings = \App\Models\GeneralSetting::first();
                $isRestaurant = ($settings?->business_type === 'restaurant') || (bool) ($settings?->enable_dishes ?? false);
                $newDiscrepancy = $isRestaurant ? round((float) $newDiscrepancy, 4) : (int) round((float) $newDiscrepancy);

                $oldDiscrepancy = (float) $model->discrepancy;
                $difference = (float) $newDiscrepancy - $oldDiscrepancy;

                if ($difference === 0.0) {
                    return [
                        'success' => true,
                        'message' => 'No hay cambios en la discrepancia.',
                        'data' => $model
                    ];
                }

                // Actualizar el registro del conteo
                $model->discrepancy = $newDiscrepancy;
                $model->counted_quantity = (float) $model->system_quantity + (float) $newDiscrepancy;
                $model->save();

                $product = $model->product;
                if ($product) {
                    // Si el conteo ya está aprobado, sincronizar el lote y registrar movimiento en Kardex
                    if ($model->status === 'approved') {
                        $targetLot = null;
                        
                        // Buscar si existe un lote asociado en distribuciones
                        if ($model->relationLoaded('distributions') && $model->distributions->isNotEmpty()) {
                            $targetLot = $model->distributions->first()->productLot;
                        } elseif (method_exists($model, 'distributions') && $model->distributions()->exists()) {
                            $dist = $model->distributions()->with('productLot')->first();
                            $targetLot = $dist?->productLot;
                        }
                        
                        if (!$targetLot) {
                            $targetLot = $product->lots()->where('quantity', '>', 0)->orderBy('id', 'desc')->first()
                                ?? $product->lots()->orderBy('id', 'desc')->first();
                        }

                        // Sanear previamente lotes negativos para consistencia física
                        ProductLot::where('product_id', $product->id)->where('quantity', '<', 0)->update(['quantity' => 0]);
                        $stockBefore = max(0.0, (float) $product->lots()->where('quantity', '>', 0)->sum('quantity'));

                        if ($targetLot) {
                            $targetLot->quantity = max(0, $targetLot->quantity + $difference);
                            ProductLot::withoutEvents(function () use ($targetLot) {
                                $targetLot->save();
                            });
                        } else {
                            $targetLot = ProductLot::create([
                                'product_id'      => $product->id,
                                'lot_number'      => 'LOTE-AJUSTE',
                                'expiration_date' => now()->addYears(2)->toDateString(),
                                'quantity'        => max(0, (int) $difference),
                                'unit_cost'       => $product->unit_cost ?? 0,
                            ]);
                        }

                        $stockAfter = (float) $product->lots()->sum('quantity');
                        $movementQty = round($stockAfter - $stockBefore, 4);

                        Product::withoutEvents(function () use ($product, $stockAfter) {
                            $product->update(['stock' => $stockAfter]);
                        });

                        $countType = match (get_class($model)) {
                            \App\Models\InvoiceCount::class => 'invoice_count',
                            \App\Models\SaleCount::class    => 'sale_count',
                            default                         => 'product_count',
                        };

                        // Registrar movimiento de ajuste en trazabilidad garantizando el balance exacto
                        if ($movementQty != 0.0) {
                            InventoryMovement::create([
                                'product_id'       => $product->id,
                                'product_lot_id'   => $targetLot?->id,
                                'movement_type'    => $movementQty > 0 ? 'adjustment' : 'loss',
                                'quantity'         => $movementQty,
                                'invoice_id'       => null,
                                'supplier_id'      => null,
                                'order_id'         => null,
                                'user_id'          => Auth::id(),
                                'product_count_id' => $model->id,
                                'count_type'       => $countType,
                                'stock_before'     => $stockBefore,
                                'stock_after'      => $stockAfter,
                                'movement_date'    => now(),
                            ]);
                        }
                    }
                }

                return [
                    'success' => true,
                    'message' => 'Discrepancia y trazabilidad de inventario actualizadas correctamente.',
                    'data' => $model
                ];

            } catch (\Exception $e) {
                Log::error('Error en updateDiscrepancy', [
                    'model_id' => $model->id,
                    'new_discrepancy' => $newDiscrepancy,
                    'error' => $e->getMessage()
                ]);
                throw $e;
            }
        });
    }

    public function updateExemption($model, float|int $exemptQuantity, ?string $reason = null): array
    {
        return DB::transaction(function () use ($model, $exemptQuantity, $reason) {
            try {
                $settings = \App\Models\GeneralSetting::first();
                $isRestaurant = $settings?->business_type === 'restaurant'
                    || (bool) ($settings?->enable_dishes ?? false);
                $maxExempt = abs((float) $model->discrepancy);
                $hasDecimals = $isRestaurant || abs($maxExempt - round($maxExempt)) > 0.00001;
                $exemptQuantity = $hasDecimals ? round((float) $exemptQuantity, 4) : (int) round((float) $exemptQuantity);

                if ($exemptQuantity > $maxExempt) {
                    $exemptQuantity = $maxExempt;
                }
                if ($exemptQuantity < 0) {
                    $exemptQuantity = 0;
                }

                $model->exempt_quantity = $exemptQuantity;
                $model->exemption_reason = $reason;
                $model->exempted_by_id = Auth::id();
                $model->save();

                return [
                    'success' => true,
                    'message' => 'Exoneración actualizada correctamente.',
                    'data' => $model
                ];
            } catch (\Exception $e) {
                Log::error('Error en updateExemption', [
                    'model_id' => $model->id,
                    'exempt_quantity' => $exemptQuantity,
                    'error' => $e->getMessage()
                ]);
                throw $e;
            }
        });
    }

    /**
     * Sincroniza el stock por variante si la tabla de distribuciones del conteo soporta product_variant_id.
     */
    private function syncVariantDistributionsIfSupported(\Illuminate\Database\Eloquent\Model $countRecord, Product $product): bool
    {
        $relatedModel = $countRecord->distributions()->getRelated();
        if (!$relatedModel->isFillable('product_variant_id')) {
            return false;
        }

        $distributionTable = $relatedModel->getTable();
        $connectionName = $relatedModel->getConnection()->getName();

        if (!\Illuminate\Support\Facades\Schema::connection($connectionName)->hasColumn($distributionTable, 'product_variant_id')) {
            return false;
        }

        $variantDistributions = $countRecord->distributions()->whereNotNull('product_variant_id')->get();
        if ($variantDistributions->isEmpty()) {
            return false;
        }

        foreach ($variantDistributions as $dist) {
            $this->syncVariantLotQuantity($product, (int) $dist->product_variant_id, max(0, (int) $dist->quantity));
        }

        return true;
    }

    /**
     * Ajusta los lotes vinculados a una variante para que su suma coincida con la cantidad contada.
     */
    private function syncVariantLotQuantity(Product $product, int $variantId, int $targetQuantity): void
    {
        $hasLotVariantCol = \Illuminate\Support\Facades\Schema::hasColumn('product_lots', 'product_variant_id');

        if (!$hasLotVariantCol) {
            ProductVariant::where('id', $variantId)
                ->where('product_id', $product->id)
                ->update(['stock' => $targetQuantity]);
            return;
        }

        $variantLots = ProductLot::where('product_id', $product->id)
            ->where('product_variant_id', $variantId)
            ->orderBy('expiration_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        if ($variantLots->isEmpty()) {
            ProductLot::create([
                'product_id' => $product->id,
                'product_variant_id' => $variantId,
                'lot_number' => 'LOTE-VAR-' . $variantId,
                'quantity' => $targetQuantity,
                'unit_cost' => $product->unit_cost ?? 0,
                'expiration_date' => now()->addYears(5)->format('Y-m-d'),
                'location' => 'PRINCIPAL',
            ]);
            return;
        }

        // Dejar la cantidad total contada en el lote principal de la variante y vaciar los excedentes
        $first = true;
        foreach ($variantLots as $lot) {
            $lot->update(['quantity' => $first ? $targetQuantity : 0]);
            $first = false;
        }
    }

    /**
     * Registra nuevos lotes físicos agregados durante un conteo y su distribución asociada.
     */
    private function persistNewLotsForCount(
        Product $product,
        array $newLots,
        string $distributionClass,
        string $foreignKey,
        int $countId,
        bool $isApproved
    ): void {
        $existingLotsWithCost = ProductLot::where('product_id', $product->id)
            ->where('unit_cost', '>', 0)
            ->get();

        $newLotUnitCost = $existingLotsWithCost->isNotEmpty()
            ? round($existingLotsWithCost->avg('unit_cost'), 2)
            : ($product->unit_price ?? 0);

        $previousSkipFlag = ProductLotObserver::$skipMovementCreation;
        ProductLotObserver::$skipMovementCreation = true;
        try {
            foreach ($newLots as $lotData) {
                $lotNumber = trim((string) ($lotData['lot_number'] ?? ''));
                $expirationDate = $lotData['expiration_date'] ?? null;
                if ($lotNumber === '' || empty($expirationDate)) {
                    continue;
                }

                $countedQty = max(0, (float) ($lotData['quantity'] ?? 0));
                $location = isset($lotData['location']) && trim((string) $lotData['location']) !== ''
                    ? trim((string) $lotData['location'])
                    : null;

                $lot = ProductLot::where('product_id', $product->id)
                    ->where('lot_number', $lotNumber)
                    ->first();

                if (!$lot) {
                    $lot = ProductLot::create([
                        'product_id'      => $product->id,
                        'lot_number'      => $lotNumber,
                        'expiration_date' => $expirationDate,
                        'location'        => $location,
                        'quantity'        => $isApproved ? $countedQty : 0,
                        'unit_cost'       => $newLotUnitCost,
                        'supplier_id'     => null,
                    ]);
                } elseif ($isApproved) {
                    $lot->update([
                        'expiration_date' => $expirationDate,
                        'location'        => $location ?? $lot->location,
                        'quantity'        => $countedQty,
                    ]);
                }

                $distributionClass::updateOrCreate(
                    [
                        $foreignKey      => $countId,
                        'product_lot_id' => $lot->id,
                    ],
                    [
                        'quantity' => $countedQty,
                    ]
                );
            }
        } finally {
            ProductLotObserver::$skipMovementCreation = $previousSkipFlag;
        }
    }
}
