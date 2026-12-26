<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Contracts\Repositories\SupplierRepositoryInterface;
use App\Models\PaymentRule;
use App\Models\ProductSupplier;
use App\Models\Supplier;
use App\Models\SupplierDiscount;
use App\Models\SupplierLaboratory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SupplierActionService
{
    public function __construct(
        private SupplierRepositoryInterface $supplierRepository
    ) {}

    /**
     * Crea un nuevo proveedor y sincroniza su ficha/plantillas con tovaerp_master.
     *
     * @param array<string, mixed> $validatedData
     * @return Supplier
     */
    public function createSupplier(array $validatedData): Supplier
    {
        $masterSupplierId = !empty($validatedData['master_supplier_id'])
            ? (int) $validatedData['master_supplier_id']
            : null;
        $senderEmail = !empty($validatedData['sender_email'])
            ? trim((string) $validatedData['sender_email'])
            : null;

        $logoFile = $validatedData['logo'] ?? null;
        unset($validatedData['master_supplier_id'], $validatedData['sender_email'], $validatedData['logo']);

        $isMasterContext = request()->header('X-Master-Catalog-Context') === '1' || request()->boolean('is_master');
        if ($isMasterContext && $logoFile instanceof UploadedFile) {
            $validatedData['logo_url'] = $this->storeSupplierLogo($logoFile);
        } elseif (!$isMasterContext) {
            // En contexto tenant el logotipo siempre proviene del Master
            unset($validatedData['logo_url']);
        }

        $type = $validatedData['type'] ?? 'drogueria';
        $typeValue = $type instanceof \App\Enums\SupplierType ? $type->value : (string) $type;
        $resolvedMasterId = $masterSupplierId;

        // Solo droguerías / mercancía farmacéutica se registran y sincronizan con el Catálogo Maestro central (tovaerp_master).
        // Proveedores de gastos ('externo') son locales del tenant.
        if ($typeValue !== 'externo' && !$isMasterContext) {
            try {
                $masterClient = app(\App\Services\Catalog\MasterCatalogClientService::class);
                $masterSupplier = $masterClient->registerSupplierInMaster($validatedData);

                if (!empty($masterSupplier['id'])) {
                    $resolvedMasterId = (int) $masterSupplier['id'];
                }

                // Jalar logotipo oficial del Master hacia el tenant
                if (!empty($masterSupplier['logo_url'])) {
                    $validatedData['logo_url'] = $masterSupplier['logo_url'];
                }

                if ($resolvedMasterId && !Supplier::withTrashed()->where('id', $resolvedMasterId)->exists()) {
                    $validatedData['id'] = $resolvedMasterId;
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('No se pudo sincronizar proveedor con Master Catalog: ' . $e->getMessage());
            }
        } elseif ($typeValue === 'externo') {
            unset($validatedData['id']);
        }

        // Asegurar campos json obligatorios en esquema de proveedores
        if (!isset($validatedData['dispatch_days']) || $validatedData['dispatch_days'] === null) {
            $validatedData['dispatch_days'] = [];
        }
        if (!isset($validatedData['order_days']) || $validatedData['order_days'] === null) {
            $validatedData['order_days'] = [];
        }
        $validatedData['is_active'] = true;

        // Si el proveedor existía eliminado lógicamente en el tenant, restaurarlo en lugar de duplicar
        $trashedSupplier = $this->findTrashedLocalSupplier($resolvedMasterId, $validatedData['rif'] ?? null);
        if ($trashedSupplier) {
            $trashedSupplier->restore();
            $restoreData = $validatedData;
            unset($restoreData['id']);
            $supplier = $this->supplierRepository->update($trashedSupplier, $restoreData);
        } else {
            $supplier = $this->supplierRepository->create($validatedData);
        }

        // Clonar automáticamente plantillas técnicas (Excel, FTP, API) desde tovaerp_master si existen
        if (!$isMasterContext && $typeValue !== 'externo' && $resolvedMasterId) {
            try {
                app(SupplierMasterSyncService::class)->syncMasterConnectionsToLocalSupplier(
                    localSup: $supplier,
                    masterSupplierId: $resolvedMasterId,
                    senderEmail: $senderEmail,
                    createFallbackFileConnection: !empty($senderEmail)
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("No se pudieron clonar las conexiones del Master para el proveedor #{$supplier->id}: " . $e->getMessage());
            }
        }

        if (!$isMasterContext && Schema::hasTable('supplier_scores')) {
            try {
                app(SupplierEvaluationService::class)->evaluate($supplier);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("No se pudo calcular evaluación inicial para proveedor #{$supplier->id}: " . $e->getMessage());
            }
        }

        return $supplier->fresh('connections') ?? $supplier;
    }

    public function updateSupplier(Supplier $supplier, array $validatedData): Supplier
    {
        $logoFile = $validatedData['logo'] ?? null;
        unset($validatedData['logo']);

        $isMasterContext = request()->header('X-Master-Catalog-Context') === '1' || request()->boolean('is_master');
        if ($isMasterContext) {
            if ($logoFile instanceof UploadedFile) {
                $validatedData['logo_url'] = $this->storeSupplierLogo($logoFile, $supplier->logo_url);
            }
        } else {
            // En tenant no se sobrescribe manualmente el logo del Master
            unset($validatedData['logo_url']);

            // Bloquear únicamente los campos oficiales que ya están definidos en el Catálogo Master
            $lockedFields = $this->resolveMasterLockedFields($supplier);
            foreach ($lockedFields as $field) {
                unset($validatedData[$field]);
            }
        }

        $updated = $this->supplierRepository->update($supplier, $validatedData);

        if (
            array_key_exists('comparator_discount_mode', $validatedData)
            || array_key_exists('comparator_discount_percentage', $validatedData)
        ) {
            $mode = $updated->comparator_discount_mode ?? 'original';
            $pct = (float) ($updated->comparator_discount_percentage ?? 0);
            if ($mode === 'apply_discount' && $pct > 0) {
                $this->applyGlobalDiscount($updated, $pct);
            } elseif ($mode === 'none') {
                $this->applyGlobalDiscount($updated, 0);
            }
        }

        $isTenant = function_exists('tenancy') && tenancy()->initialized;
        $typeValue = $updated->type instanceof \App\Enums\SupplierType
            ? $updated->type->value
            : (string) ($updated->type ?? 'drogueria');

        if ($isTenant && !$isMasterContext && $typeValue !== 'externo') {
            try {
                $masterSupplier = app(\App\Services\Catalog\MasterCatalogClientService::class)->registerSupplierInMaster([
                    'name' => $updated->name,
                    'social_reason' => $updated->social_reason,
                    'rif' => $updated->rif,
                    'address' => $updated->address,
                    'sales_phone' => $updated->sales_phone,
                    'collections_phone' => $updated->collections_phone,
                    'payment_email' => $updated->payment_email,
                    'type' => $typeValue,
                    'business_types' => $updated->business_types,
                    'is_indexed' => $updated->is_indexed,
                    'is_fiscal' => $updated->is_fiscal,
                ]);

                // Sincronizar logotipo oficial desde Master si está disponible
                if (!empty($masterSupplier['logo_url']) && $updated->logo_url !== $masterSupplier['logo_url']) {
                    $updated->updateQuietly(['logo_url' => $masterSupplier['logo_url']]);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('No se pudo enriquecer proveedor en Master Catalog: ' . $e->getMessage());
            }
        }

        if ($isMasterContext) {
            try {
                app(\App\Services\Tenancy\SupplierSyncService::class)->propagateSupplierFiscalDataToTenants($updated);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("No se pudo propagar datos fiscales del proveedor #{$updated->id} a los tenants: " . $e->getMessage());
            }
        }

        if (!$isMasterContext && Schema::hasTable('supplier_scores')) {
            try {
                app(SupplierEvaluationService::class)->evaluate($updated);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("No se pudo recalcular puntaje de proveedor #{$updated->id}: " . $e->getMessage());
            }
        }

        return $updated;
    }

    /**
     * Elimina un proveedor validando que no posea deuda o facturas pendientes en el tenant.
     *
     * @param Supplier $supplier
     */
    public function deleteSupplier(Supplier $supplier): void
    {
        $isMasterContext = request()->header('X-Master-Catalog-Context') === '1' || request()->boolean('is_master');

        if (!$isMasterContext && Schema::hasTable('invoices')) {
            $hasPendingInvoices = $supplier->invoices()
                ->where('status', '!=', 'deleted')
                ->where(function ($q) {
                    $q->whereNull('status_payment')
                        ->orWhere('status_payment', '!=', 1);
                })
                ->exists();

            if ($hasPendingInvoices) {
                throw ValidationException::withMessages([
                    'supplier' => ['No se puede eliminar este proveedor porque mantiene facturas pendientes por pagar.'],
                ]);
            }
        }

        $this->supplierRepository->delete($supplier);
    }

    /**
     * Elimina múltiples proveedores validando en lote cuáles mantienen facturas pendientes por pagar.
     *
     * @param array<int, int|string> $supplierIds
     * @return array{deleted_ids: array<int, int>, deleted_count: int, failed: array<int, array{id: int, name: string, reason: string}>, failed_count: int}
     */
    public function bulkDeleteSuppliers(array $supplierIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $supplierIds)));
        $isMasterContext = request()->header('X-Master-Catalog-Context') === '1' || request()->boolean('is_master');

        $suppliers = Supplier::query()
            ->select(['id', 'name'])
            ->whereIn('id', $ids)
            ->get();

        // Consultar en una sola sentencia qué proveedores tienen facturas pendientes para evitar N+1
        $blockedSupplierIds = [];
        if (!$isMasterContext && Schema::hasTable('invoices') && $suppliers->isNotEmpty()) {
            $blockedSupplierIds = DB::table('invoices')
                ->whereIn('supplier_id', $suppliers->pluck('id')->all())
                ->where('status', '!=', 'deleted')
                ->where(function ($q) {
                    $q->whereNull('status_payment')
                        ->orWhere('status_payment', '!=', 1);
                })
                ->distinct()
                ->pluck('supplier_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $blockedMap = array_flip($blockedSupplierIds);
        $deletedIds = [];
        $failed = [];

        foreach ($suppliers as $supplier) {
            if (isset($blockedMap[(int) $supplier->id])) {
                $failed[] = [
                    'id' => (int) $supplier->id,
                    'name' => (string) ($supplier->name ?? "Proveedor #{$supplier->id}"),
                    'reason' => 'Mantiene facturas pendientes por pagar.',
                ];
                continue;
            }

            $this->supplierRepository->delete($supplier);
            $deletedIds[] = (int) $supplier->id;
        }

        return [
            'deleted_ids' => $deletedIds,
            'deleted_count' => count($deletedIds),
            'failed' => $failed,
            'failed_count' => count($failed),
        ];
    }

    /**
     * Actualiza o crea una regla de pago para un proveedor.
     *
     * @param Supplier $supplier
     * @param array $data
     * @return PaymentRule
     */
    public function createPaymentRule(Supplier $supplier, array $data): PaymentRule
    {
        if (isset($data['id']) && $data['id'] > 0) {
            return $supplier->paymentRules()->updateOrCreate(
                ['id' => $data['id']],
                [
                    'days' => $data['days'],
                    'discount_percentage' => $data['discount_percentage'],
                    'supplier_id' => $supplier->id,
                ]
            );
        }

        return $supplier->paymentRules()->create([
            'days' => $data['days'],
            'discount_percentage' => $data['discount_percentage'],
            'supplier_id' => $supplier->id,
        ]);
    }

    /**
     * Crea un enlace de laboratorio para un proveedor.
     *
     * @param Supplier $supplier
     * @param array $validatedData
     * @return SupplierLaboratory
     */
    public function attachLaboratory(Supplier $supplier, array $validatedData): SupplierLaboratory
    {
        $values = [
            'phone' => $validatedData['phone'],
            'laboratory_id' => $validatedData['laboratory_id'],
            'supplier_id' => $supplier->id, 
        ];
        $isUpdate = isset($validatedData['id']) && $validatedData['id'] > 0;
        if ($isUpdate) {
            $link = $supplier->laboratoryLinks()->findOrFail($validatedData['id']);
            $link->update($values);
            return $link;
        } else {
            return $supplier->laboratoryLinks()->create($values);
        }
    }

    public function createDiscount(Supplier $supplier, array $data): SupplierDiscount
    {
        return $supplier->discounts()->create($data);
    }

    /**
     * Sincroniza la colección completa de descuentos fijos del proveedor (crear, actualizar, eliminar).
     *
     * @param Supplier $supplier
     * @param array<int, array<string, mixed>> $discounts
     * @return array<int, SupplierDiscount>
     */
    public function syncDiscounts(Supplier $supplier, array $discounts): array
    {
        $sentIds = array_values(array_filter(
            array_map(fn ($rule) => isset($rule['id']) && is_numeric($rule['id']) ? (int) $rule['id'] : null, $discounts)
        ));

        if (!empty($sentIds)) {
            $supplier->discounts()->whereNotIn('id', $sentIds)->delete();
        } else {
            $supplier->discounts()->delete();
        }

        $synced = [];
        foreach ($discounts as $rule) {
            $payload = [
                'name' => trim((string) $rule['name']),
                'discount_percentage' => (float) $rule['discount_percentage'],
            ];

            if (!empty($rule['id']) && (int) $rule['id'] > 0) {
                $existing = $supplier->discounts()->where('id', (int) $rule['id'])->first();
                if ($existing) {
                    $existing->update($payload);
                    $synced[] = $existing->fresh();
                    continue;
                }
            }

            $synced[] = $this->createDiscount($supplier, $payload);
        }

        return $synced;
    }

    public function applyGlobalDiscount(Supplier $supplier, float $percentage)
    {
        $factor = max(0, 1 - ($percentage / 100));

        if ($percentage <= 0) {
            return DB::table('product_suppliers')
                ->where('supplier_id', $supplier->id)
                ->update([
                    'unit_cost_with_discount' => DB::raw('unit_cost'),
                    'unit_cost_usd_with_discount' => DB::raw('unit_cost_usd'),
                    'updated_at' => now(),
                ]);
        }

        return DB::table('product_suppliers')
            ->where('supplier_id', $supplier->id)
            ->update([
                'unit_cost_with_discount' => DB::raw("ROUND(unit_cost * {$factor}, 2)"),
                'unit_cost_usd_with_discount' => DB::raw("ROUND(unit_cost_usd * {$factor}, 2)"),
                'updated_at' => now(),
            ]);
    }

    public function deleteProductsOlderThan(string $date)
    {
        $baseQuery = ProductSupplier::where(function ($q) use ($date) {
                $q->whereDate('updated_at', '<', $date)
                  ->orWhereDate('created_at', '<', $date);
            });

        $deletedCount = (clone $baseQuery)
            ->whereDoesntHave('autoOrderDetails')
            ->forceDelete();

        $archivedCount = (clone $baseQuery)
            ->whereHas('autoOrderDetails')
            ->update([
                'is_active' => false,
                'deleted_at' => now(),
            ]);

        return $deletedCount + $archivedCount;
    }

    /**
     * Alterna o establece el estado activo/desactivado de un producto de proveedor.
     *
     * @param ProductSupplier $productSupplier
     * @param bool|null $status
     * @return ProductSupplier
     */
    public function toggleProductSupplierStatus(ProductSupplier $productSupplier, ?bool $status = null): ProductSupplier
    {
        $newStatus = $status !== null ? $status : !$productSupplier->is_active;
        $productSupplier->update([
            'is_active' => $newStatus,
        ]);

        return $productSupplier;
    }

    /**
     * Alterna o establece el estado activo/desactivado de un proveedor.
     *
     * @param Supplier $supplier
     * @param bool|null $status
     * @return Supplier
     */
    public function toggleSupplierStatus(Supplier $supplier, ?bool $status = null): Supplier
    {
        $newStatus = $status !== null ? $status : !($supplier->is_active ?? true);
        $supplier->update([
            'is_active' => $newStatus,
        ]);

        if (!$newStatus) {
            $baseQuery = ProductSupplier::where('supplier_id', $supplier->id);
            (clone $baseQuery)->whereDoesntHave('autoOrderDetails')->forceDelete();
            (clone $baseQuery)->whereHas('autoOrderDetails')->update([
                'is_active' => false,
                'deleted_at' => now(),
            ]);
        }

        return $supplier;
    }

    /**
     * Fusiona dos proveedores: el proveedor destino (target) absorbe toda la información y relaciones
     * del proveedor origen (source), y este último es eliminado.
     *
     * @param int $targetSupplierId
     * @param int $sourceSupplierId
     * @return Supplier
     */
    public function mergeSuppliers(int $targetSupplierId, int $sourceSupplierId): Supplier
    {
        $merged = DB::transaction(function () use ($targetSupplierId, $sourceSupplierId) {
            $target = Supplier::findOrFail($targetSupplierId);
            $source = Supplier::findOrFail($sourceSupplierId);

            // 1. Facturas y Retenciones
            if (\Illuminate\Support\Facades\Schema::hasTable('invoices') && \Illuminate\Support\Facades\Schema::hasColumn('invoices', 'supplier_id')) {
                DB::table('invoices')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('retentions') && \Illuminate\Support\Facades\Schema::hasColumn('retentions', 'supplier_id')) {
                DB::table('retentions')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }

            // 2. Órdenes automáticas y reposición
            if (\Illuminate\Support\Facades\Schema::hasTable('auto_orders') && \Illuminate\Support\Facades\Schema::hasColumn('auto_orders', 'supplier_id')) {
                DB::table('auto_orders')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('auto_replenishment_configs') && \Illuminate\Support\Facades\Schema::hasColumn('auto_replenishment_configs', 'supplier_id')) {
                DB::table('auto_replenishment_configs')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }

            // 3. Movimientos de inventario, lotes, vencimientos y psicotrópicos
            if (\Illuminate\Support\Facades\Schema::hasTable('inventory_movements') && \Illuminate\Support\Facades\Schema::hasColumn('inventory_movements', 'supplier_id')) {
                DB::table('inventory_movements')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('product_lots') && \Illuminate\Support\Facades\Schema::hasColumn('product_lots', 'supplier_id')) {
                DB::table('product_lots')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('expirations') && \Illuminate\Support\Facades\Schema::hasColumn('expirations', 'supplier_id')) {
                DB::table('expirations')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('psychotropic_controls') && \Illuminate\Support\Facades\Schema::hasColumn('psychotropic_controls', 'supplier_id')) {
                DB::table('psychotropic_controls')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }

            // 4. Productos asociados (solo si la tabla posee la columna supplier_id)
            if (\Illuminate\Support\Facades\Schema::hasTable('products') && \Illuminate\Support\Facades\Schema::hasColumn('products', 'supplier_id')) {
                DB::table('products')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }

            // 5. Ofertas de proveedor (product_suppliers)
            if (\Illuminate\Support\Facades\Schema::hasTable('product_suppliers') && \Illuminate\Support\Facades\Schema::hasColumn('product_suppliers', 'supplier_id')) {
                $targetPsMap = DB::table('product_suppliers')
                    ->where('supplier_id', $target->id)
                    ->whereNotNull('product_id')
                    ->pluck('id', 'product_id')
                    ->toArray();

                $targetProductIds = array_keys($targetPsMap);

                if (!empty($targetProductIds)) {
                    $sourcePsRows = DB::table('product_suppliers')
                        ->where('supplier_id', $source->id)
                        ->whereIn('product_id', $targetProductIds)
                        ->get(['id', 'product_id']);

                    $sourcePsToDelete = $sourcePsRows->pluck('id')->toArray();

                    if (!empty($sourcePsToDelete)) {
                        // Reasignar detalles de órdenes automáticas antes de eliminar duplicados
                        if (\Illuminate\Support\Facades\Schema::hasTable('auto_order_details') && \Illuminate\Support\Facades\Schema::hasColumn('auto_order_details', 'product_suppliers_id')) {
                            foreach ($sourcePsRows as $srcPs) {
                                $targetPsId = $targetPsMap[$srcPs->product_id] ?? null;
                                if ($targetPsId) {
                                    DB::table('auto_order_details')
                                        ->where('product_suppliers_id', $srcPs->id)
                                        ->update(['product_suppliers_id' => $targetPsId]);
                                }
                            }
                        }

                        // Eliminar rechazos de IA asociados a los que se borrarán
                        if (\Illuminate\Support\Facades\Schema::hasTable('supplier_ai_match_rejections') && \Illuminate\Support\Facades\Schema::hasColumn('supplier_ai_match_rejections', 'product_supplier_id')) {
                            DB::table('supplier_ai_match_rejections')->whereIn('product_supplier_id', $sourcePsToDelete)->delete();
                        }
                    }

                    DB::table('product_suppliers')
                        ->where('supplier_id', $source->id)
                        ->whereIn('product_id', $targetProductIds)
                        ->delete();
                }
                DB::table('product_suppliers')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }

            // 6. Laboratorios vinculados (evitar duplicados)
            if (\Illuminate\Support\Facades\Schema::hasTable('supplier_laboratories') && \Illuminate\Support\Facades\Schema::hasColumn('supplier_laboratories', 'supplier_id')) {
                $targetLabMap = DB::table('supplier_laboratories')
                    ->where('supplier_id', $target->id)
                    ->pluck('id', 'laboratory_id')
                    ->toArray();

                $existingLabIds = array_keys($targetLabMap);

                if (!empty($existingLabIds)) {
                    $sourceLabRows = DB::table('supplier_laboratories')
                        ->where('supplier_id', $source->id)
                        ->whereIn('laboratory_id', $existingLabIds)
                        ->get(['id', 'laboratory_id']);

                    if ($sourceLabRows->isNotEmpty() && \Illuminate\Support\Facades\Schema::hasTable('discount_rules') && \Illuminate\Support\Facades\Schema::hasColumn('discount_rules', 'supplier_laboratory_id')) {
                        foreach ($sourceLabRows as $srcLab) {
                            $targetSlId = $targetLabMap[$srcLab->laboratory_id] ?? null;
                            if ($targetSlId) {
                                DB::table('discount_rules')
                                    ->where('supplier_laboratory_id', $srcLab->id)
                                    ->update(['supplier_laboratory_id' => $targetSlId]);
                            }
                        }
                    }

                    DB::table('supplier_laboratories')
                        ->where('supplier_id', $source->id)
                        ->whereIn('laboratory_id', $existingLabIds)
                        ->delete();
                }
                DB::table('supplier_laboratories')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }

            // 7. Reglas de pago y descuentos
            if (\Illuminate\Support\Facades\Schema::hasTable('payment_rules') && \Illuminate\Support\Facades\Schema::hasColumn('payment_rules', 'supplier_id')) {
                DB::table('payment_rules')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('supplier_discounts') && \Illuminate\Support\Facades\Schema::hasColumn('supplier_discounts', 'supplier_id')) {
                DB::table('supplier_discounts')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('suppliers_config_products') && \Illuminate\Support\Facades\Schema::hasColumn('suppliers_config_products', 'supplier_id')) {
                DB::table('suppliers_config_products')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }

            // 8. Métodos de pago (evitar duplicados con unique ['supplier_id', 'type'])
            if (\Illuminate\Support\Facades\Schema::hasTable('supplier_payment_methods') && \Illuminate\Support\Facades\Schema::hasColumn('supplier_payment_methods', 'supplier_id')) {
                $existingPaymentTypes = DB::table('supplier_payment_methods')
                    ->where('supplier_id', $target->id)
                    ->pluck('type')
                    ->toArray();
                if (!empty($existingPaymentTypes)) {
                    DB::table('supplier_payment_methods')
                        ->where('supplier_id', $source->id)
                        ->whereIn('type', $existingPaymentTypes)
                        ->delete();
                }
                DB::table('supplier_payment_methods')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }

            // 9. Historial de conexiones
            if (\Illuminate\Support\Facades\Schema::hasTable('supplier_connection_statuses') && \Illuminate\Support\Facades\Schema::hasColumn('supplier_connection_statuses', 'supplier_id')) {
                DB::table('supplier_connection_statuses')->where('supplier_id', $source->id)->update(['supplier_id' => $target->id]);
            }

            // 10. Conexiones FTP/API: conservar credenciales y rutas no vacías del origen si faltan en el destino
            if (\Illuminate\Support\Facades\Schema::hasTable('supplier_connections') && \Illuminate\Support\Facades\Schema::hasColumn('supplier_connections', 'supplier_id')) {
                $sourceConns = DB::table('supplier_connections')->where('supplier_id', $source->id)->get();
                $targetConnsByType = DB::table('supplier_connections')
                    ->where('supplier_id', $target->id)
                    ->get()
                    ->keyBy('type');

                $mergeableConnFields = [
                    'host', 'port', 'username', 'password', 'path', 'invoice_path',
                    'structure', 'secondary_structure', 'tertiary_structure',
                    'invoice_structure', 'parse_using', 'last_connection',
                    'credit_days_email', 'credit_days_cod_col', 'credit_days_col',
                ];

                foreach ($sourceConns as $srcConn) {
                    $tgtConn = $targetConnsByType->get($srcConn->type);
                    if (!$tgtConn) {
                        DB::table('supplier_connections')
                            ->where('id', $srcConn->id)
                            ->update(['supplier_id' => $target->id, 'updated_at' => now()]);
                        continue;
                    }

                    $fillData = [];
                    foreach ($mergeableConnFields as $field) {
                        if (property_exists($tgtConn, $field) && property_exists($srcConn, $field)) {
                            $tgtEmpty = $tgtConn->$field === null || $tgtConn->$field === '' || $tgtConn->$field === '[]';
                            $srcHasValue = $srcConn->$field !== null && $srcConn->$field !== '' && $srcConn->$field !== '[]';
                            if ($tgtEmpty && $srcHasValue) {
                                $fillData[$field] = $srcConn->$field;
                            }
                        }
                    }

                    if (!empty($fillData)) {
                        $fillData['updated_at'] = now();
                        DB::table('supplier_connections')->where('id', $tgtConn->id)->update($fillData);
                    }

                    DB::table('supplier_connections')->where('id', $srcConn->id)->delete();
                }
            }

            // 10b. Scrapers financieros
            if (\Illuminate\Support\Facades\Schema::hasTable('supplier_scrapers') && \Illuminate\Support\Facades\Schema::hasColumn('supplier_scrapers', 'supplier_id')) {
                $existingKeys = DB::table('supplier_scrapers')
                    ->where('supplier_id', $target->id)
                    ->pluck('scraper_key')
                    ->toArray();
                if (!empty($existingKeys)) {
                    DB::table('supplier_scrapers')
                        ->where('supplier_id', $source->id)
                        ->whereIn('scraper_key', $existingKeys)
                        ->delete();
                }
                DB::table('supplier_scrapers')
                    ->where('supplier_id', $source->id)
                    ->update(['supplier_id' => $target->id]);
            }

            // 11. Eliminar puntuaciones del source
            if (\Illuminate\Support\Facades\Schema::hasTable('supplier_scores') && \Illuminate\Support\Facades\Schema::hasColumn('supplier_scores', 'supplier_id')) {
                DB::table('supplier_scores')->where('supplier_id', $source->id)->delete();
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('supplier_ratings') && \Illuminate\Support\Facades\Schema::hasColumn('supplier_ratings', 'supplier_id')) {
                DB::table('supplier_ratings')->where('supplier_id', $source->id)->delete();
            }

            // 12. Asegurar que el proveedor destino quede activo tras la fusión
            if (!$target->is_active) {
                DB::table('suppliers')->where('id', $target->id)->update([
                    'is_active' => true,
                    'updated_at' => now(),
                ]);
            }

            // 13. Eliminar proveedor de origen de forma definitiva
            $source->forceDelete();

            return $target->fresh();
        });

        $this->recalculateMergedScore($merged);

        return $merged;
    }

    /**
     * Propaga una fusión de proveedores (target <- source) a todas las bases de datos de tenants.
     * Permite tanto propagar fusiones nuevas del Master como reparar IDs huérfanos ya eliminados en Master.
     *
     * @param int $targetSupplierId
     * @param int $sourceSupplierId
     * @param array<string, mixed>|null $targetMasterAttributes
     * @return array{tenants_checked: int, tenants_merged: int, errors: array<int, string>}
     */
    public function propagateMergeToTenants(
        int $targetSupplierId,
        int $sourceSupplierId,
        ?array $targetMasterAttributes = null
    ): array {
        $centralConnection = config('tenancy.database.central_connection', 'mysql');
        if (!Schema::connection($centralConnection)->hasTable('tenants')) {
            return ['tenants_checked' => 0, 'tenants_merged' => 0, 'errors' => []];
        }

        $tenants = \App\Models\Tenant::all();
        $tenantsChecked = 0;
        $tenantsMerged = 0;
        $errors = [];

        foreach ($tenants as $tenant) {
            $tenantsChecked++;
            try {
                $mergedInTenant = false;

                $tenant->run(function () use ($targetSupplierId, $sourceSupplierId, $targetMasterAttributes, &$mergedInTenant) {
                    if (!Schema::hasTable('suppliers')) {
                        return;
                    }

                    $source = Supplier::withTrashed()->find($sourceSupplierId);
                    if (!$source) {
                        return;
                    }

                    if ($source->trashed()) {
                        $source->restore();
                    }

                    $target = Supplier::withTrashed()->find($targetSupplierId);
                    if ($target && $target->trashed()) {
                        $target->restore();
                    }

                    // Si el tenant solo tenía el proveedor origen (ej. 1043) y aún no tenía el destino (ej. 1032),
                    // creamos primero el registro destino con la ficha del Master para poder ejecutar la fusión.
                    if (!$target) {
                        $tenantCols = array_flip(Schema::getColumnListing('suppliers'));
                        $baseData = $targetMasterAttributes ?: [
                            'name' => $source->name,
                            'social_reason' => $source->social_reason,
                            'rif' => $source->rif,
                            'type' => $source->type instanceof \App\Enums\SupplierType ? $source->type->value : ($source->type ?? 'drogueria'),
                        ];

                        $insertData = array_intersect_key($baseData, $tenantCols);
                        $insertData['id'] = $targetSupplierId;
                        $insertData['is_active'] = true;
                        $insertData['dispatch_days'] = $insertData['dispatch_days'] ?? json_encode([]);
                        $insertData['order_days'] = $insertData['order_days'] ?? json_encode([]);
                        if (is_array($insertData['dispatch_days'])) {
                            $insertData['dispatch_days'] = json_encode($insertData['dispatch_days']);
                        }
                        if (is_array($insertData['order_days'])) {
                            $insertData['order_days'] = json_encode($insertData['order_days']);
                        }
                        if (isset($insertData['business_types']) && is_array($insertData['business_types'])) {
                            $insertData['business_types'] = json_encode($insertData['business_types']);
                        }
                        $insertData['created_at'] = now();
                        $insertData['updated_at'] = now();
                        unset($insertData['deleted_at']);

                        DB::table('suppliers')->insert($insertData);
                    }

                    $this->mergeSuppliers($targetSupplierId, $sourceSupplierId);
                    $mergedInTenant = true;
                });

                if ($mergedInTenant) {
                    $tenantsMerged++;
                }
            } catch (\Throwable $e) {
                $msg = "Tenant {$tenant->id}: " . $e->getMessage();
                $errors[] = $msg;
                \Illuminate\Support\Facades\Log::warning("Error propagando fusión de proveedor ({$sourceSupplierId} -> {$targetSupplierId}) en {$msg}");
            }
        }

        return [
            'tenants_checked' => $tenantsChecked,
            'tenants_merged' => $tenantsMerged,
            'errors' => $errors,
        ];
    }

    /**
     * Versión extendida con recálculo automático tras fusionar proveedores.
     */
    private function recalculateMergedScore(Supplier $target): void
    {
        $isMasterContext = request()->header('X-Master-Catalog-Context') === '1' || request()->boolean('is_master');
        if (!$isMasterContext && Schema::hasTable('supplier_scores')) {
            try {
                app(SupplierEvaluationService::class)->evaluate($target);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("No se pudo recalcular puntaje tras fusión #{$target->id}: " . $e->getMessage());
            }
        }
    }

    /**
     * Almacena el logotipo del proveedor en public/images/suppliers/ para disponibilidad global multi-tenant.
     */
    private function storeSupplierLogo(UploadedFile $file, ?string $previousLogoUrl = null): string
    {
        $directory = public_path('images/suppliers');
        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        // Eliminar logo local anterior si corresponde
        if (!empty($previousLogoUrl) && str_starts_with($previousLogoUrl, '/images/suppliers/')) {
            $oldFile = public_path(ltrim($previousLogoUrl, '/'));
            if (is_file($oldFile)) {
                @unlink($oldFile);
            }
        }

        $extension = $file->getClientOriginalExtension() ?: 'png';
        $filename = 'supplier_' . time() . '_' . Str::random(8) . '.' . strtolower($extension);
        $file->move($directory, $filename);

        return '/images/suppliers/' . $filename;
    }

    /**
     * Busca un proveedor eliminado lógicamente por ID oficial del Master o RIF limpio.
     */
    private function findTrashedLocalSupplier(?int $masterSupplierId, ?string $rif): ?Supplier
    {
        if ($masterSupplierId) {
            $byId = Supplier::onlyTrashed()->where('id', $masterSupplierId)->first();
            if ($byId) {
                return $byId;
            }
        }

        if (!empty($rif)) {
            $cleanRif = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($rif)));
            if ($cleanRif !== '') {
                return Supplier::onlyTrashed()
                    ->where(function ($q) use ($rif, $cleanRif) {
                        $q->where('rif', trim($rif))
                            ->orWhereRaw("UPPER(REPLACE(REPLACE(REPLACE(rif, '-', ''), ' ', ''), '.', '')) = ?", [$cleanRif]);
                    })
                    ->first();
            }
        }

        return null;
    }

    /**
     * Prueba la conectividad en tiempo real (FTP/SFTP/API) antes o después de guardar credenciales.
     */
    public function testConnectionConfig(Supplier $supplier, array $data): array
    {
        $type = strtolower(trim((string) ($data['type'] ?? 'ftp')));
        $existing = $supplier->connections()->where('type', $type)->first();

        $host = trim((string) ($data['host'] ?? $existing->host ?? ''));
        $port = (int) ($data['port'] ?? $existing->port ?? ($type === 'sftp' ? 22 : 21));
        $username = trim((string) ($data['username'] ?? $existing->username ?? ''));
        $password = !empty($data['password'])
            ? (string) $data['password']
            : (string) \App\Helpers\FtpCrypt::decrypt($existing->password ?? '');
        $pasv = array_key_exists('pasv', $data) ? (bool) $data['pasv'] : (bool) ($existing->pasv ?? true);

        if ($type === 'file' || $type === 'email') {
            return [
                'ok' => true,
                'message' => 'Canal de correo configurado correctamente.',
            ];
        }

        if ($host === '') {
            return [
                'ok' => false,
                'message' => 'No hay servidor (Host/Endpoint) configurado para probar la conexión.',
            ];
        }

        if ($type === 'ftp') {
            if (!function_exists('ftp_connect')) {
                return [
                    'ok' => false,
                    'message' => 'La extensión FTP de PHP no está habilitada en el servidor.',
                ];
            }

            $conn = @ftp_connect($host, $port ?: 21, 8);
            if (!$conn) {
                return [
                    'ok' => false,
                    'message' => "No se pudo conectar al servidor FTP {$host}:{$port}.",
                ];
            }

            try {
                if (!@ftp_login($conn, $username, $password)) {
                    return [
                        'ok' => false,
                        'message' => 'Usuario o contraseña FTP incorrectos.',
                    ];
                }
                @ftp_pasv($conn, $pasv);

                return [
                    'ok' => true,
                    'message' => 'Conexión FTP exitosa. Credenciales verificadas correctamente.',
                ];
            } finally {
                @ftp_close($conn);
            }
        }

        if ($type === 'sftp') {
            $socket = @fsockopen($host, $port ?: 22, $errno, $errstr, 6);
            if (!$socket) {
                return [
                    'ok' => false,
                    'message' => "No se pudo alcanzar el servidor SFTP {$host}:{$port} ({$errstr}).",
                ];
            }
            fclose($socket);

            return [
                'ok' => true,
                'message' => "Puerto SFTP {$host}:{$port} accesible correctamente.",
            ];
        }

        if ($type === 'api' || $type === 'http') {
            try {
                $response = \Illuminate\Support\Facades\Http::timeout(8)->get($host);

                return [
                    'ok' => $response->status() < 500,
                    'message' => $response->status() < 500
                        ? "Endpoint API accesible (HTTP {$response->status()})."
                        : "El servidor API respondió con error HTTP {$response->status()}.",
                ];
            } catch (\Throwable $e) {
                return [
                    'ok' => false,
                    'message' => 'No se pudo conectar al endpoint API: ' . $e->getMessage(),
                ];
            }
        }

        return [
            'ok' => false,
            'message' => "Protocolo {$type} no soportado para prueba directa.",
        ];
    }

    /**
     * Obtiene los campos oficiales del proveedor que ya poseen valor en el Catálogo Master
     * y que por tanto no deben sobrescribirse desde un tenant.
     *
     * @param Supplier $supplier
     * @return array<int, string>
     */
    private function resolveMasterLockedFields(Supplier $supplier): array
    {
        $typeValue = $supplier->type instanceof \App\Enums\SupplierType
            ? $supplier->type->value
            : (string) ($supplier->type ?? 'drogueria');

        if ($typeValue === 'externo') {
            return [];
        }

        $masterFields = ['name', 'rif', 'social_reason', 'address'];

        try {
            $masterConn = 'master_catalog';
            if (!Schema::connection($masterConn)->hasTable('suppliers')) {
                return [];
            }

            $masterCols = array_flip(Schema::connection($masterConn)->getColumnListing('suppliers'));
            $selectCols = ['id'];
            foreach ($masterFields as $col) {
                if (isset($masterCols[$col])) {
                    $selectCols[] = $col;
                }
            }

            $cleanRif = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim((string) ($supplier->rif ?? ''))));

            $masterRow = null;
            if ($cleanRif !== '') {
                $masterRow = DB::connection($masterConn)->table('suppliers')
                    ->select($selectCols)
                    ->whereRaw(
                        "UPPER(REPLACE(REPLACE(REPLACE(rif, '-', ''), ' ', ''), '.', '')) = ?",
                        [$cleanRif]
                    )
                    ->first();
            }

            if (!$masterRow && $supplier->id) {
                $masterRow = DB::connection($masterConn)->table('suppliers')
                    ->select($selectCols)
                    ->where('id', $supplier->id)
                    ->first();
            }

            if (!$masterRow) {
                return [];
            }

            $locked = [];
            foreach ($masterFields as $field) {
                if (isset($masterCols[$field]) && trim((string) ($masterRow->$field ?? '')) !== '') {
                    $locked[] = $field;
                }
            }

            return $locked;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::debug("No se pudo verificar campos Master para proveedor #{$supplier->id}: " . $e->getMessage());
            return [];
        }
    }
}
