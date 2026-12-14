<?php

declare(strict_types=1);

namespace App\Services\Lots;

use App\Enums\ProductLotStatusEnum;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductLotStatusLog;
use App\Models\ProductVariant;
use App\Services\Inventory\StockoutService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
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
        string $movementType = 'adjustment',
        ?string $countType = null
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
            'count_type' => $countType,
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
     * Registra en bitácora y en base de datos los cambios de estado de un lote para trazabilidad sanitaria.
     */
    private function recordStatusChange(
        ProductLot $lot,
        ?string $oldStatus,
        string $newStatus,
        ?string $reason = null,
        ?int $userId = null
    ): void {
        $resolvedUserId = $userId ?? Auth::id();

        if (Schema::hasTable('product_lot_status_logs')) {
            ProductLotStatusLog::create([
                'product_lot_id' => $lot->id,
                'user_id' => $resolvedUserId,
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'reason' => $reason,
                'quantity_snapshot' => (float) $lot->quantity,
                'created_at' => now(),
            ]);
        }

        Log::info('[LotActionService] Cambio de estado de lote', [
            'product_lot_id' => $lot->id,
            'product_id' => $lot->product_id,
            'lot_number' => $lot->lot_number,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'status_reason' => $reason,
            'quantity' => (float) $lot->quantity,
            'user_id' => $resolvedUserId,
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
            $stockBefore = round((float) ProductLot::where('product_id', $data['product_id'])
                ->sum('quantity'), 4);
            $lot = ProductLot::create($data);

            // Toda alta física de lote se registra en Kardex según el criterio físico del Observer
            $this->recordLotMovement($lot, (float) $lot->quantity, $stockBefore);

            if (!$lot->isAvailableForSale()) {
                $this->recordStatusChange($lot, null, (string) $lot->status, $lot->status_reason);
            }

            Product::whereKey($data['product_id'])->update(['lotification_completed' => true]);

            return $lot;
        });
    }

    public function updateLot(ProductLot $productLot, array $data)
    {
        return DB::transaction(function () use ($productLot, $data) {
            $oldQuantity = (float) $productLot->quantity;
            $oldStatus = (string) ($productLot->status ?: ProductLotStatusEnum::AVAILABLE->value);
            $oldReason = $productLot->status_reason;
            $stockBefore = round((float) ProductLot::where('product_id', $productLot->product_id)
                ->sum('quantity'), 4);

            $normalized = $this->normalizeStatusPayload($data, $oldStatus);
            $productLot->update($normalized);

            $newQuantity = (float) $productLot->quantity;
            $newStatus = (string) ($productLot->status ?: ProductLotStatusEnum::AVAILABLE->value);
            $newReason = $productLot->status_reason;

            $reasonChangedInBlockedState = $oldStatus === $newStatus
                && $newStatus !== ProductLotStatusEnum::AVAILABLE->value
                && $oldReason !== $newReason;

            if ($oldStatus !== $newStatus || $reasonChangedInBlockedState) {
                $this->recordStatusChange($productLot, $oldStatus, $newStatus, $newReason);
            }

            // Solo registrar en Kardex cuando cambie la cantidad física del lote
            $delta = round($newQuantity - $oldQuantity, 4);
            if (abs($delta) > 0.0001) {
                $movementType = ($oldStatus !== $newStatus && $newStatus === ProductLotStatusEnum::EXPIRED->value)
                    ? 'expired'
                    : 'adjustment';

                $this->recordLotMovement($productLot, $delta, $stockBefore, $movementType);
            }

            return $productLot;
        });
    }

    public function deleteLot(ProductLot $productLot)
    {
        DB::transaction(function () use ($productLot) {
            $oldQuantity = (float) $productLot->quantity;
            $stockBefore = round((float) ProductLot::where('product_id', $productLot->product_id)
                ->sum('quantity'), 4);

            $productLot->update(['quantity' => 0]);

            $delta = round(0.0 - $oldQuantity, 4);
            if (abs($delta) > 0.0001) {
                $this->recordLotMovement($productLot, $delta, $stockBefore);
            }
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
     * Retorna los IDs de lotes con historial auditable en Kardex, ventas, vencimientos o trazabilidad.
     *
     * @param array<int, int> $lotIds
     * @return array<int, int>
     */
    private function getProtectedAuditableLotIds(array $lotIds): array
    {
        if (empty($lotIds)) {
            return [];
        }

        $protected = [];
        $schema = DB::getSchemaBuilder();

        $tablesByColumn = [
            'product_lot_id' => [
                'inventory_movements',
                'order_details',
                'expirations',
                'product_distributions',
                'invoice_count_distributions',
                'sale_count_distributions',
                'product_counts',
            ],
            'lot_id' => [
                'expired_logs',
                'price_adjustment_logs',
                'kitchen_wastes',
            ],
            'generated_lot_id' => [
                'production_orders',
            ],
        ];

        foreach ($tablesByColumn as $column => $tables) {
            foreach ($tables as $table) {
                if (!$schema->hasTable($table)) {
                    continue;
                }
                if ($table === 'product_counts' && !$schema->hasColumn('product_counts', 'product_lot_id')) {
                    continue;
                }

                $found = DB::table($table)
                    ->whereIn($column, $lotIds)
                    ->distinct()
                    ->pluck($column)
                    ->all();

                foreach ($found as $id) {
                    $protected[(int) $id] = (int) $id;
                }
            }
        }

        return array_values($protected);
    }

    /**
     * Elimina lotes con cantidad <= 0 sin historial auditable, conservando siempre al menos un lote por producto.
     *
     * Reglas GxP/Kardex:
     * - Nunca elimina ni reasigna lotes con historial en Kardex, ventas, vencimientos o trazabilidad.
     * - Si el producto solo tiene lotes en <= 0, conserva al menos el más reciente.
     * - Si el producto solo tiene un lote, no se elimina.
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

            $hasOffersPivot = DB::getSchemaBuilder()->hasTable('expiration_offer_product_lot');

            // Procesar cada producto en una transacción separada para evitar timeouts
            foreach ($productIds as $productId) {
                try {
                    DB::beginTransaction();

                    // Obtener todos los lotes del producto ordenados por fecha de creación descendente (más reciente primero)
                    $allLots = ProductLot::where('product_id', $productId)
                        ->orderBy('created_at', 'desc')
                        ->orderBy('id', 'desc')
                        ->get();

                    $zeroLots = $allLots->filter(fn ($lot) => (float) $lot->quantity <= 0)->values();
                    $positiveLotsCount = $allLots->filter(fn ($lot) => (float) $lot->quantity > 0)->count();

                    // Si el producto solo tiene un lote o no tiene lotes en <= 0, no se elimina ninguno
                    if ($allLots->count() <= 1 || $zeroLots->isEmpty()) {
                        DB::commit();
                        continue;
                    }

                    // Si todos los lotes están en <= 0 y solo hay 1, conservarlo
                    if ($positiveLotsCount === 0 && $zeroLots->count() <= 1) {
                        DB::commit();
                        continue;
                    }

                    // Proteger lotes con historial auditable en Kardex, ventas, vencimientos o trazabilidad
                    $protectedIds = array_flip($this->getProtectedAuditableLotIds($zeroLots->pluck('id')->all()));

                    // Si todos los lotes están en <= 0, garantizar que al menos el más reciente se conserve
                    if ($positiveLotsCount === 0) {
                        $mostRecentLot = $zeroLots->first();
                        $protectedIds[$mostRecentLot->id] = true;
                    }

                    foreach ($zeroLots as $lot) {
                        if (isset($protectedIds[$lot->id])) {
                            continue;
                        }

                        try {
                            $lotId = $lot->id;

                            if ($hasOffersPivot) {
                                DB::table('expiration_offer_product_lot')
                                    ->where('product_lot_id', $lotId)
                                    ->delete();
                            }

                            // Eliminar físicamente solo lotes sin historial auditable
                            ProductLot::withoutEvents(function () use ($lotId) {
                                DB::table('product_lots')->where('id', $lotId)->delete();
                            });

                            $deletedCount++;
                        } catch (\Exception $lotException) {
                            $errors[] = "Producto ID {$productId}, Lote ID {$lot->id}: " . $lotException->getMessage();
                        }
                    }

                    DB::commit();
                } catch (\Exception $e) {
                    DB::rollBack();
                    $errors[] = "Producto ID {$productId}: " . $e->getMessage();
                }
            }

            if (!empty($errors) && $deletedCount === 0) {
                throw new \Exception(
                    "No se pudieron eliminar lotes. Errores: " . implode("; ", array_slice($errors, 0, 5)) .
                    (count($errors) > 5 ? " (y " . (count($errors) - 5) . " más)" : "")
                );
            } elseif (!empty($errors)) {
                Log::warning('Algunos lotes no se pudieron eliminar', ['errors' => $errors]);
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
        $isPhysicalAdjustment = !empty($data['is_physical_adjustment']);
        $adjustmentReason = isset($data['adjustment_reason']) ? trim((string) $data['adjustment_reason']) : null;
        $countType = $isPhysicalAdjustment ? 'physical_adjustment' : null;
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
            // Precargar lotes existentes del producto en una sola consulta para evitar N+1
            $existingLots = ProductLot::where('product_id', $productId)->get()->keyBy('id');

            // Calcular valores predeterminados en memoria
            $lotsWithCost = $existingLots->filter(fn ($l) => (float) $l->unit_cost > 0);
            $averageCost = $lotsWithCost->isNotEmpty() ? $lotsWithCost->avg('unit_cost') : ($product->unit_cost ?? 0);

            $defaultLocation = collect($lotsData)->first(fn ($l) => !empty($l['location']))['location']
                ?? $existingLots->first(fn ($l) => !empty($l->location))?->location;

            // Saldo acumulado de stock físico total para mantener consistencia secuencial con InventoryMovementObserver
            $initialPhysicalStock = round((float) $existingLots->sum('quantity'), 4);
            $runningStock = $initialPhysicalStock;
            $touchedVariantIds = [];

            ProductLot::withoutEvents(function () use (
                $lotsToDelete,
                $lotsToUpdate,
                $lotsToCreate,
                $existingLots,
                $productId,
                $averageCost,
                $defaultLocation,
                $countType,
                &$runningStock,
                &$touchedVariantIds
            ) {
                foreach ($lotsToDelete as $lotItem) {
                    $lotData = $lotItem['data'];
                    $productLot = $existingLots->get($lotData['id']);
                    if ($productLot) {
                        if ($productLot->product_variant_id) {
                            $touchedVariantIds[] = (int) $productLot->product_variant_id;
                        }
                        $oldQuantity = (float) $productLot->quantity;
                        $productLot->update([
                            'quantity' => 0,
                        ]);

                        $delta = round(0.0 - $oldQuantity, 4);
                        if (abs($delta) > 0.0001) {
                            $this->recordLotMovement($productLot, $delta, $runningStock, 'adjustment', $countType);
                            $runningStock = round($runningStock + $delta, 4);
                        }
                    }
                }

                foreach ($lotsToUpdate as $lotItem) {
                    $lotData = $lotItem['data'];
                    $productLot = $existingLots->get($lotData['id']);
                    if ($productLot) {
                        if ($productLot->product_variant_id) {
                            $touchedVariantIds[] = (int) $productLot->product_variant_id;
                        }
                        $oldQuantity = (float) $productLot->quantity;
                        $oldStatus = (string) ($productLot->status ?: ProductLotStatusEnum::AVAILABLE->value);
                        $oldReason = $productLot->status_reason;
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
                        $newReason = $productLot->status_reason;
                        $reasonChangedInBlockedState = $oldStatus === $newStatus
                            && $newStatus !== ProductLotStatusEnum::AVAILABLE->value
                            && $oldReason !== $newReason;

                        if ($oldStatus !== $newStatus || $reasonChangedInBlockedState) {
                            $this->recordStatusChange($productLot, $oldStatus, $newStatus, $newReason);
                        }

                        // Solo registrar en Kardex si existe variación neta en la cantidad física del lote
                        $delta = round((float) $productLot->quantity - $oldQuantity, 4);
                        if (abs($delta) > 0.0001) {
                            $movementType = ($oldStatus !== $newStatus && $newStatus === ProductLotStatusEnum::EXPIRED->value)
                                ? 'expired'
                                : 'adjustment';
                            $this->recordLotMovement($productLot, $delta, $runningStock, $movementType, $countType);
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

                    if ($createdLot->product_variant_id) {
                        $touchedVariantIds[] = (int) $createdLot->product_variant_id;
                    }

                    $delta = round((float) $createdLot->quantity, 4);
                    if (abs($delta) > 0.0001) {
                        $this->recordLotMovement($createdLot, $delta, $runningStock, 'adjustment', $countType);
                        $runningStock = round($runningStock + $delta, 4);
                    }

                    if (!$createdLot->isAvailableForSale()) {
                        $this->recordStatusChange($createdLot, null, (string) $createdLot->status, $createdLot->status_reason);
                    }
                }
            });

            $netDelta = round($runningStock - $initialPhysicalStock, 4);
            if (($isPhysicalAdjustment || ($adjustmentReason !== null && $adjustmentReason !== '')) && abs($netDelta) > 0.0001) {
                Log::info('[LotActionService] Ajuste físico registrado en Kardex', [
                    'product_id' => $productId,
                    'is_physical_adjustment' => $isPhysicalAdjustment,
                    'adjustment_reason' => $adjustmentReason,
                    'net_delta' => $netDelta,
                    'stock_before' => $initialPhysicalStock,
                    'stock_after' => $runningStock,
                    'user_id' => Auth::id(),
                ]);
            }

            // Única sincronización de stock de producto, variantes y quiebres al cerrar la transacción
            $totalStock = (float) ProductLot::available()
                ->where('product_id', $productId)
                ->where('quantity', '>', 0)
                ->sum('quantity');

            $product->updateQuietly([
                'stock' => $totalStock,
                'lotification_completed' => true,
            ]);
            StockoutService::syncStockout($product, $totalStock);

            foreach (array_unique(array_filter($touchedVariantIds)) as $variantId) {
                $variantStock = (int) round((float) ProductLot::available()
                    ->where('product_variant_id', $variantId)
                    ->where('quantity', '>', 0)
                    ->sum('quantity'));
                ProductVariant::where('id', $variantId)->update(['stock' => max(0, $variantStock)]);
            }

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
