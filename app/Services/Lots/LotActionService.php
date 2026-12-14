<?php

declare(strict_types=1);

namespace App\Services\Lots;

use App\Enums\ProductLotStatusEnum;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductLot;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class LotActionService
{
    /**
     * Registra un movimiento en Kardex cuando existe variación neta de stock disponible en un lote.
     */
    private function recordLotMovement(
        ProductLot $lot,
        float $delta,
        float $stockBefore,
        string $movementType = 'adjustment'
    ): void {
        $roundedDelta = round($delta, 4);
        if (abs($roundedDelta) <= 0.0001) {
            return;
        }

        $roundedBefore = round($stockBefore, 4);

        InventoryMovement::create([
            'product_id' => $lot->product_id,
            'product_lot_id' => $lot->id,
            'product_variant_id' => $lot->product_variant_id ?? null,
            'movement_type' => $movementType,
            'quantity' => $roundedDelta,
            'invoice_id' => null,
            'supplier_id' => $lot->supplier_id ?? null,
            'order_id' => null,
            'user_id' => Auth::id(),
            'stock_before' => $roundedBefore,
            'stock_after' => round($roundedBefore + $roundedDelta, 4),
            'movement_date' => now(),
        ]);
    }

    /**
     * Normaliza el estado y motivo de un lote antes de persistirlo.
     */
    private function normalizeStatusPayload(array $data, ?string $fallbackStatus = null): array
    {
        $status = $data['status'] ?? $fallbackStatus ?? ProductLotStatusEnum::AVAILABLE->value;
        $data['status'] = $status;

        if ($status === ProductLotStatusEnum::AVAILABLE->value) {
            $data['status_reason'] = null;
        } elseif (array_key_exists('status_reason', $data)) {
            $trimmed = trim((string) ($data['status_reason'] ?? ''));
            $data['status_reason'] = $trimmed !== '' ? $trimmed : null;
        }

        return $data;
    }

    /**
     * Registra en bitácora los cambios de estado de un lote para trazabilidad.
     */
    private function logLotStatusChange(ProductLot $lot, string $oldStatus, string $newStatus, ?string $reason): void
    {
        Log::info('[LotActionService] Cambio de estado de lote', [
            'product_lot_id' => $lot->id,
            'product_id' => $lot->product_id,
            'lot_number' => $lot->lot_number,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'status_reason' => $reason,
            'quantity' => (float) $lot->quantity,
            'user_id' => Auth::id(),
        ]);
    }

    public function createLot(array $data)
    {
        if ((float) ($data['quantity'] ?? 0) <= 0) {
            throw ValidationException::withMessages([
                'quantity' => ['La cantidad del lote debe ser mayor a 0.'],
            ]);
        }

        $data = $this->normalizeStatusPayload($data);

        return DB::transaction(function () use ($data) {
            $stockBefore = (float) ProductLot::available()
                ->where('product_id', $data['product_id'])
                ->sum('quantity');
            $lot = ProductLot::create($data);

            if ($lot->isAvailableForSale()) {
                $this->recordLotMovement($lot, (float) $lot->quantity, $stockBefore);
            } else {
                $this->logLotStatusChange($lot, 'new', (string) $lot->status, $lot->status_reason);
            }

            return $lot;
        });
    }

    public function updateLot(ProductLot $productLot, array $data)
    {
        return DB::transaction(function () use ($productLot, $data) {
            $oldQuantity = (float) $productLot->quantity;
            $oldStatus = (string) ($productLot->status ?: ProductLotStatusEnum::AVAILABLE->value);
            $stockBefore = (float) ProductLot::available()
                ->where('product_id', $productLot->product_id)
                ->sum('quantity');

            $normalized = $this->normalizeStatusPayload($data, $oldStatus);
            $productLot->update($normalized);

            $newQuantity = (float) $productLot->quantity;
            $newStatus = (string) ($productLot->status ?: ProductLotStatusEnum::AVAILABLE->value);

            $wasSellable = $oldStatus === ProductLotStatusEnum::AVAILABLE->value ? $oldQuantity : 0.0;
            $isSellable = $newStatus === ProductLotStatusEnum::AVAILABLE->value ? $newQuantity : 0.0;
            $delta = round($isSellable - $wasSellable, 4);

            if ($oldStatus !== $newStatus) {
                $this->logLotStatusChange($productLot, $oldStatus, $newStatus, $productLot->status_reason);
            }

            $movementType = ($oldStatus !== $newStatus && $newStatus === ProductLotStatusEnum::EXPIRED->value)
                ? 'expired'
                : 'adjustment';

            $this->recordLotMovement($productLot, $delta, $stockBefore, $movementType);

            return $productLot;
        });
    }

    public function deleteLot(ProductLot $productLot)
    {
        DB::transaction(function () use ($productLot) {
            $oldQuantity = (float) $productLot->quantity;
            $stockBefore = (float) ProductLot::where('product_id', $productLot->product_id)->sum('quantity');

            $productLot->update(['quantity' => 0]);

            $this->recordLotMovement($productLot, -$oldQuantity, $stockBefore);
        });
    }

    /**
     * Transfiere todas las referencias de un lote a otro lote antes de eliminarlo.
     *
     * @param int $lotToDeleteId ID del lote que se va a eliminar
     * @param int $lotToKeepId ID del lote que se mantiene
     * @return void
     * @throws \Exception Si ocurre un error durante la transferencia
     */
    private function transferLotReferences(int $lotToDeleteId, int $lotToKeepId): void
    {
        $isMysql = DB::getDriverName() === 'mysql';

        try {
            // Deshabilitar temporalmente las verificaciones de foreign key en MySQL para permitir actualizaciones
            if ($isMysql) {
                DB::statement('SET FOREIGN_KEY_CHECKS=0');
            }

            // Transferir todas las referencias usando actualizaciones directas (más rápido que contar primero)
            // Usar update con whereExists para evitar actualizaciones innecesarias
            DB::table('expirations')
                ->where('product_lot_id', $lotToDeleteId)
                ->update(['product_lot_id' => $lotToKeepId]);

            DB::table('inventory_movements')
                ->where('product_lot_id', $lotToDeleteId)
                ->update(['product_lot_id' => $lotToKeepId]);

            DB::table('expired_logs')
                ->where('lot_id', $lotToDeleteId)
                ->update(['lot_id' => $lotToKeepId]);

            DB::table('price_adjustment_logs')
                ->where('lot_id', $lotToDeleteId)
                ->update(['lot_id' => $lotToKeepId]);

            DB::table('product_distributions')
                ->where('product_lot_id', $lotToDeleteId)
                ->update(['product_lot_id' => $lotToKeepId]);

            // Transferir product_counts (si todavía tiene la columna)
            if (DB::getSchemaBuilder()->hasColumn('product_counts', 'product_lot_id')) {
                DB::table('product_counts')
                    ->where('product_lot_id', $lotToDeleteId)
                    ->update(['product_lot_id' => $lotToKeepId]);
            }

            // Transferir expiration_offer_product_lot (tabla pivot)
            // Primero verificar si ya existe la relación para evitar duplicados
            $existingOffers = DB::table('expiration_offer_product_lot')
                ->where('product_lot_id', $lotToKeepId)
                ->pluck('expiration_offer_id')
                ->toArray();

            $offersToTransfer = DB::table('expiration_offer_product_lot')
                ->where('product_lot_id', $lotToDeleteId)
                ->get();

            foreach ($offersToTransfer as $offer) {
                // Solo transferir si no existe ya la relación
                if (!in_array($offer->expiration_offer_id, $existingOffers)) {
                    DB::table('expiration_offer_product_lot')
                        ->where('id', $offer->id)
                        ->update(['product_lot_id' => $lotToKeepId]);
                } else {
                    // Si ya existe, eliminar el duplicado
                    DB::table('expiration_offer_product_lot')
                        ->where('id', $offer->id)
                        ->delete();
                }
            }

            DB::table('invoice_count_distributions')
                ->where('product_lot_id', $lotToDeleteId)
                ->update(['product_lot_id' => $lotToKeepId]);

            // Transferir sale_count_distributions (si existe)
            if (DB::getSchemaBuilder()->hasTable('sale_count_distributions')) {
                DB::table('sale_count_distributions')
                    ->where('product_lot_id', $lotToDeleteId)
                    ->update(['product_lot_id' => $lotToKeepId]);
            }

            // Rehabilitar las verificaciones de foreign key en MySQL
            if ($isMysql) {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }

        } catch (\Exception $e) {
            // Asegurarse de rehabilitar las verificaciones de foreign key incluso si hay error
            if ($isMysql) {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }
            throw new \Exception(
                "Error al transferir referencias del lote ID {$lotToDeleteId} al lote ID {$lotToKeepId}: " . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * Elimina todos los lotes con cantidad 0, pero siempre deja al menos un lote por producto.
     * 
     * Reglas:
     * - Si el producto tiene otro lote con unidades (>0), elimina TODOS los lotes en 0 de ese producto.
     * - Si el producto solo tiene lotes en 0, deja el lote en 0 más actual (más reciente) y elimina los demás.
     * - Si el producto solo tiene un lote (aunque esté en 0), no se elimina.
     * - Antes de eliminar un lote, transfiere todas sus referencias al lote que se mantiene.
     *
     * @return int Número de lotes eliminados
     * @throws \Exception Si ocurre un error durante la eliminación
     */
    public function deleteLotsWithZeroQuantity(): int
    {
        $deletedCount = 0;
        $errors = [];
        
        try {
            // Obtener solo productos activos (excluye cuarentena is_pending_approval = true y SoftDeletes)
            $productIds = ProductLot::where('quantity', '<=', 0)
                ->whereHas('product', function ($q) {
                    $q->where(function ($sub) {
                        $sub->where('is_pending_approval', false)
                            ->orWhereNull('is_pending_approval');
                    })->whereNull('deleted_at');
                })
                ->distinct()
                ->pluck('product_id')
                ->toArray();
            
            if (empty($productIds)) {
                return 0;
            }
            
            // Procesar cada producto en una transacción separada para evitar timeouts
            foreach ($productIds as $productId) {
                try {
                    DB::beginTransaction();
                    
                    // Obtener todos los lotes del producto ordenados por fecha de creación descendente (más reciente primero)
                    // No usar lockForUpdate para evitar timeouts de bloqueo
                    $allLots = ProductLot::where('product_id', $productId)
                        ->orderBy('created_at', 'desc')
                        ->orderBy('id', 'desc')
                        ->get();
                    
                    // Separar lotes en 0 y lotes con cantidad > 0
                    $zeroLots = $allLots->filter(function ($lot) {
                        return (float) $lot->quantity <= 0;
                    })->values();
                    
                    $positiveLots = $allLots->filter(function ($lot) {
                        return (float) $lot->quantity > 0;
                    });
                    
                    $totalLots = $allLots->count();
                    $zeroLotsCount = $zeroLots->count();
                    $positiveLotsCount = $positiveLots->count();
                    
                    // Si el producto solo tiene un lote, no lo eliminamos (aunque esté en 0)
                    if ($totalLots === 1) {
                        DB::commit();
                        continue;
                    }
                    
                    // Determinar qué lote se mantiene
                    $lotToKeep = null;
                    
                    // Si el producto tiene lotes con cantidad > 0, usar el primero de esos
                    if ($positiveLotsCount > 0) {
                        $lotToKeep = $positiveLots->first();
                    } 
                    // Si el producto solo tiene lotes en 0, usar el más reciente
                    else if ($zeroLotsCount === $totalLots && $zeroLotsCount > 1) {
                        $lotToKeep = $zeroLots->first();
                    }
                    
                    // Si el producto tiene lotes con cantidad > 0, eliminar TODOS los lotes en 0
                    if ($positiveLotsCount > 0 && $lotToKeep) {
                        foreach ($zeroLots as $lot) {
                            try {
                                $lotId = $lot->id;
                                
                                // Transferir todas las referencias antes de eliminar
                                $this->transferLotReferences($lotId, $lotToKeep->id);
                                
                                // Eliminar el lote usando SQL directo para evitar el Observer
                                ProductLot::withoutEvents(function () use ($lotId) {
                                    DB::table('product_lots')->where('id', $lotId)->delete();
                                });
                                
                                $deletedCount++;
                            } catch (\Exception $lotException) {
                                $errors[] = "Producto ID {$productId}, Lote ID {$lotId}: " . $lotException->getMessage();
                                // Continuar con el siguiente lote en lugar de hacer rollback completo
                            }
                        }
                    } 
                    // Si el producto solo tiene lotes en 0, dejar el más actual (más reciente) y eliminar los demás
                    else if ($zeroLotsCount === $totalLots && $zeroLotsCount > 1 && $lotToKeep) {
                        // El primer lote es el más reciente (ordenado por created_at DESC)
                        $mostRecentLot = $zeroLots->first();
                        
                        foreach ($zeroLots as $lot) {
                            if ($lot->id !== $mostRecentLot->id) {
                                try {
                                    $lotId = $lot->id;
                                    
                                    // Transferir todas las referencias antes de eliminar
                                    $this->transferLotReferences($lotId, $mostRecentLot->id);
                                    
                                    // Eliminar el lote usando SQL directo para evitar el Observer
                                    ProductLot::withoutEvents(function () use ($lotId) {
                                        DB::table('product_lots')->where('id', $lotId)->delete();
                                    });
                                    
                                    $deletedCount++;
                                } catch (\Exception $lotException) {
                                    $errors[] = "Producto ID {$productId}, Lote ID {$lotId}: " . $lotException->getMessage();
                                    // Continuar con el siguiente lote
                                }
                            }
                        }
                    }
                    
                    DB::commit();
                    
                } catch (\Exception $e) {
                    // Si hay error con un producto específico, hacer rollback solo de ese producto
                    DB::rollBack();
                    $errors[] = "Producto ID {$productId}: " . $e->getMessage();
                    // Continuar con el siguiente producto en lugar de detener todo el proceso
                }
            }
            
            // Si hubo errores pero se procesaron algunos lotes, lanzar excepción con detalles
            if (!empty($errors) && $deletedCount === 0) {
                throw new \Exception(
                    "No se pudieron eliminar lotes. Errores: " . implode("; ", array_slice($errors, 0, 5)) . 
                    (count($errors) > 5 ? " (y " . (count($errors) - 5) . " más)" : "")
                );
            } elseif (!empty($errors)) {
                // Si hubo errores pero se eliminaron algunos, solo loguear
                \Log::warning('Algunos lotes no se pudieron eliminar', ['errors' => $errors]);
            }
            
            return $deletedCount;
            
        } catch (\Exception $e) {
            throw new \Exception(
                "Error al eliminar lotes con cantidad 0: " . $e->getMessage() . 
                ($deletedCount > 0 ? " (Se eliminaron {$deletedCount} lotes antes del error)" : ""),
                0,
                $e
            );
        }
    }

    public function batchUpdateLots(array $data)
    {
        $productId = $data['product_id'];
        $lotsData = $data['lots'];
        $errors = [];

        DB::beginTransaction();

        try {
            $product = Product::find($productId);
            if (!$product) {
                DB::rollBack();
                return ['errors' => ['product' => 'Producto no encontrado.']];
            }

            $lotsToUpdate = [];
            $lotsToCreate = [];
            $lotsToDelete = [];

            foreach ($lotsData as $index => $lotData) {
                $isNew = !isset($lotData['id']) || $lotData['id'] <= 0;
                $isMarkedForDeletion = isset($lotData['quantity']) && (float) $lotData['quantity'] <= 0;

                if ($isNew && !$isMarkedForDeletion) {
                    $lotsToCreate[] = ['index' => $index, 'data' => $lotData];
                } elseif (!$isNew && $isMarkedForDeletion) {
                    $lotsToDelete[] = ['index' => $index, 'data' => $lotData];
                } elseif (!$isNew && !$isMarkedForDeletion) {
                    $lotsToUpdate[] = ['index' => $index, 'data' => $lotData];
                }
            }
            $currentExistingLotsSum = ProductLot::where('product_id', $productId)->sum('quantity');
            $deletedQuantity = 0;
            foreach ($lotsToDelete as $lot) {
                $existingLot = ProductLot::find($lot['data']['id']);
                if ($existingLot) {
                    $deletedQuantity += $existingLot->quantity;
                }
            }
            $newTotalQuantity = $currentExistingLotsSum - $deletedQuantity;
            foreach ($lotsToUpdate as $lot) {
                $existingLot = ProductLot::find($lot['data']['id']);
                if ($existingLot) {
                    $newTotalQuantity = $newTotalQuantity - $existingLot->quantity + (float) $lot['data']['quantity'];
                }
            }
            foreach ($lotsToCreate as $lot) {
                $newTotalQuantity += (float) $lot['data']['quantity'];
            }
            /* 
               Validación de stock omitida según requerimiento del usuario:
               "aquí no tiene nada que ver el stock de la tabla productos debe ser igual que por ejemplo lotes"
            */
            // if ($newTotalQuantity !== $product->stock) {
            //     $errors['stock'] = "La cantidad total de lotes ({$newTotalQuantity}) debe ser igual al stock del producto ({$product->stock}).";
            // }
            // La validación de estructura y cantidades decimales se realiza en BatchUpdateLotRequest

            // Calcular valores predeterminados para agilizar el trabajo
            $averageCost = ProductLot::where('product_id', $productId)
                ->where('unit_cost', '>', 0)
                ->avg('unit_cost') ?? $product->unit_cost ?? 0;

            // Buscar la primera ubicación disponible para usarla como predeterminada
            $defaultLocation = collect($lotsData)->first(fn($l) => !empty($l['location']))['location'] 
                ?? ProductLot::where('product_id', $productId)
                    ->whereNotNull('location')
                    ->where('location', '!=', '')
                    ->value('location');

            // Saldo acumulado de stock disponible para mantener consistencia secuencial en Kardex
            $runningStock = round((float) ProductLot::available()->where('product_id', $productId)->sum('quantity'), 4);

            foreach ($lotsToDelete as $lotItem) {
                $lotData = $lotItem['data'];
                $productLot = ProductLot::find($lotData['id']);
                if ($productLot) {
                    $oldQuantity = (float) $productLot->quantity;
                    $wasAvailable = $productLot->isAvailableForSale();
                    $productLot->update([
                        'quantity' => 0,
                    ]);

                    $delta = $wasAvailable ? round(-$oldQuantity, 4) : 0.0;
                    if (abs($delta) > 0.0001) {
                        $this->recordLotMovement($productLot, $delta, $runningStock);
                        $runningStock = round($runningStock + $delta, 4);
                    }
                }
            }

            foreach ($lotsToUpdate as $lotItem) {
                $lotData = $lotItem['data'];
                $productLot = ProductLot::find($lotData['id']);
                if ($productLot) {
                    $oldQuantity = (float) $productLot->quantity;
                    $oldStatus = (string) ($productLot->status ?: ProductLotStatusEnum::AVAILABLE->value);
                    $normalizedStatus = $this->normalizeStatusPayload($lotData, $oldStatus);

                    $productLot->update([
                        'lot_number' => $lotData['lot_number'],
                        'quantity' => $lotData['quantity'],
                        'expiration_date' => $lotData['expiration_date'],
                        'unit_cost' => $lotData['unit_cost'] ?? $averageCost,
                        'location' => $lotData['location'] ?? $defaultLocation,
                        'status' => $normalizedStatus['status'],
                        'status_reason' => $normalizedStatus['status_reason'] ?? $productLot->status_reason,
                    ]);

                    $newStatus = (string) ($productLot->status ?: ProductLotStatusEnum::AVAILABLE->value);
                    if ($oldStatus !== $newStatus) {
                        $this->logLotStatusChange($productLot, $oldStatus, $newStatus, $productLot->status_reason);
                    }

                    $wasSellable = $oldStatus === ProductLotStatusEnum::AVAILABLE->value ? $oldQuantity : 0.0;
                    $isSellable = $newStatus === ProductLotStatusEnum::AVAILABLE->value ? (float) $productLot->quantity : 0.0;
                    $delta = round($isSellable - $wasSellable, 4);

                    if (abs($delta) > 0.0001) {
                        $movementType = ($oldStatus !== $newStatus && $newStatus === ProductLotStatusEnum::EXPIRED->value)
                            ? 'expired'
                            : 'adjustment';
                        $this->recordLotMovement($productLot, $delta, $runningStock, $movementType);
                        $runningStock = round($runningStock + $delta, 4);
                    }
                }
            }

            foreach ($lotsToCreate as $lotItem) {
                $lotData = $lotItem['data'];
                $normalizedStatus = $this->normalizeStatusPayload($lotData);

                $createdLot = ProductLot::create([
                    'product_id' => $productId,
                    'product_variant_id' => $lotData['product_variant_id'] ?? null,
                    'lot_number' => $lotData['lot_number'],
                    'quantity' => $lotData['quantity'],
                    'expiration_date' => $lotData['expiration_date'],
                    'unit_cost' => $lotData['unit_cost'] ?? $averageCost,
                    'location' => $lotData['location'] ?? $defaultLocation,
                    'status' => $normalizedStatus['status'],
                    'status_reason' => $normalizedStatus['status_reason'] ?? null,
                ]);

                if ($createdLot->isAvailableForSale()) {
                    $delta = round((float) $createdLot->quantity, 4);
                    if (abs($delta) > 0.0001) {
                        $this->recordLotMovement($createdLot, $delta, $runningStock);
                        $runningStock = round($runningStock + $delta, 4);
                    }
                } else {
                    $this->logLotStatusChange($createdLot, 'new', (string) $createdLot->status, $createdLot->status_reason);
                }
            }

            $product->update(['lotification_completed' => true]);

            DB::commit();
            return ['success' => true];

        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * Consolida lotes duplicados que pertenezcan al mismo producto, tengan el mismo número de lote,
     * la misma fecha de expiración y la misma ubicación, concentrando la existencia en el último
     * lote creado y marcando los anteriores con cantidad 0 (sin existencia).
     *
     * @param int|null $productId Si se especifica, solo procesa ese producto
     * @return array Resumen de la consolidación
     */
    public function consolidateDuplicateLots(?int $productId = null): array
    {
        $query = DB::table('product_lots')
            ->select(
                'product_id',
                'lot_number',
                DB::raw('DATE(expiration_date) as exp_date'),
                DB::raw("COALESCE(location, '') as loc"),
                DB::raw('COUNT(*) as total_count')
            )
            ->whereNotNull('lot_number')
            ->where('lot_number', '!=', '');

        if ($productId) {
            $query->where('product_id', $productId);
        }

        $duplicates = $query->groupBy('product_id', 'lot_number', DB::raw('DATE(expiration_date)'), DB::raw("COALESCE(location, '')"))
            ->having('total_count', '>', 1)
            ->get();

        $consolidatedGroups = 0;
        $duplicatesZeroed = 0;
        $productsAffected = [];

        foreach ($duplicates as $dup) {
            try {
                DB::beginTransaction();

                $lotQuery = ProductLot::where('product_id', $dup->product_id)
                    ->where('lot_number', $dup->lot_number)
                    ->whereRaw('DATE(expiration_date) = ?', [$dup->exp_date]);

                if ($dup->loc === '') {
                    $lotQuery->where(function ($q) {
                        $q->whereNull('location')->orWhere('location', '');
                    });
                } else {
                    $lotQuery->where('location', $dup->loc);
                }

                // Ordenar por más reciente primero (último lote creado)
                $lots = $lotQuery->orderBy('created_at', 'desc')
                    ->orderBy('id', 'desc')
                    ->get();

                if ($lots->count() <= 1) {
                    DB::commit();
                    continue;
                }

                // El último lote creado es el que mantiene la existencia total
                $latestLot = $lots->first();
                $totalQuantity = $lots->sum('quantity');

                // Actualizar cantidad acumulada en el último lote creado
                ProductLot::withoutEvents(function () use ($latestLot, $totalQuantity) {
                    $latestLot->update(['quantity' => $totalQuantity]);
                });

                // Marcar los lotes anteriores con cantidad 0 y transferir sus referencias
                foreach ($lots->slice(1) as $olderLot) {
                    $this->transferLotReferences($olderLot->id, $latestLot->id);

                    ProductLot::withoutEvents(function () use ($olderLot) {
                        $olderLot->update(['quantity' => 0]);
                    });

                    $duplicatesZeroed++;
                }

                $productsAffected[$dup->product_id] = true;
                $consolidatedGroups++;

                DB::commit();
            } catch (\Exception $e) {
                DB::rollBack();
                \Log::warning("[LotActionService] Error consolidando lote {$dup->lot_number} del producto {$dup->product_id}: " . $e->getMessage());
            }
        }

        return [
            'products_affected_count' => count($productsAffected),
            'groups_consolidated' => $consolidatedGroups,
            'duplicates_zeroed' => $duplicatesZeroed,
        ];
    }
}
