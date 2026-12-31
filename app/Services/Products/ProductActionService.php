<?php

declare(strict_types=1);

namespace App\Services\Products;

use App\Models\Product;
use App\Models\ProfitabilitySetting;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ProductActionService
{
    /**
     * 
     *
     * @param array $data 
     * @param Product|null $product 
     * @return string|null 
     */
    private function handlePhotoUpload(array $data, ?Product $product = null): ?string
    {
        if (isset($data['photo_url']) && is_a($data['photo_url'], \Illuminate\Http\UploadedFile::class)) {
            if ($product && $product->photo_url) {
                Storage::disk('public')->delete($product->photo_url);
            }

            return $data['photo_url']->store('products', 'public');
        }

        return null;
    }

    /**
     *
     *
     * @param array $validatedData 
     * @return Product 
     */
    public function createProduct(array $validatedData): Product
    {
        $newPath = $this->handlePhotoUpload($validatedData);
        if ($newPath) {
            $validatedData['photo_url'] = $newPath;
        }
        
        // Asignar valores por defecto si no están presentes (el frontend no los envía)
        // unit_cost siempre debe tener un valor (0 por defecto) para evitar errores de BD
        if (!isset($validatedData['unit_cost']) || 
            $validatedData['unit_cost'] === null || 
            $validatedData['unit_cost'] === '') {
            $validatedData['unit_cost'] = 0;
        }
        
        $isRestaurant = \Illuminate\Support\Facades\Schema::hasTable('general_settings')
            && \App\Models\GeneralSetting::first()?->business_type === 'restaurant';
        if ($isRestaurant) {
            if (!isset($validatedData['origin_id'])) {
                $validatedData['origin_id'] = null;
            }
            if (!isset($validatedData['active_ingredient'])) {
                $validatedData['active_ingredient'] = null;
            }
        }
        
        // Sincronizar purchase_cost y unit_cost en base a units_per_inner_pack
        $innerUnits = isset($validatedData['units_per_inner_pack']) && (float)$validatedData['units_per_inner_pack'] > 0
            ? (float)$validatedData['units_per_inner_pack']
            : 1.0;

        if (isset($validatedData['purchase_cost']) && $validatedData['purchase_cost'] !== null && (float)$validatedData['purchase_cost'] > 0) {
            $validatedData['purchase_cost'] = (float)$validatedData['purchase_cost'];
            if (!isset($validatedData['unit_cost']) || (float)$validatedData['unit_cost'] <= 0) {
                $validatedData['unit_cost'] = round($validatedData['purchase_cost'] / $innerUnits, 4);
            }
        } elseif (isset($validatedData['unit_cost']) && (float)$validatedData['unit_cost'] > 0 && (!isset($validatedData['purchase_cost']) || (float)$validatedData['purchase_cost'] <= 0)) {
            $validatedData['purchase_cost'] = round((float)$validatedData['unit_cost'] * $innerUnits, 4);
        }

        // Asegurar que unit_cost sea numérico
        $validatedData['unit_cost'] = (float)($validatedData['unit_cost'] ?? 0);
        
        // Si no se proporcionó sale_price o viene en 0 teniendo un costo mayor a 0, calcularlo según rentabilidad
        $salePriceProvided = isset($validatedData['sale_price']) && 
            $validatedData['sale_price'] !== null && 
            $validatedData['sale_price'] !== '' && 
            (float)$validatedData['sale_price'] > 0;

        $isNoPvp = !empty($validatedData['no_pvp']);

        if ($isNoPvp) {
            $validatedData['sale_price'] = 0;
        } elseif (!$salePriceProvided) {
            if ($validatedData['unit_cost'] > 0) {
                $draftProduct = new Product([
                    'category_id' => $validatedData['category_id'] ?? null,
                ]);
                $validatedData['sale_price'] = $this->calculateSalePrice((float) $validatedData['unit_cost'], $draftProduct);
            } else {
                $validatedData['sale_price'] = 0;
            }
        }
        
        // Asegurar que sale_price sea numérico
        $validatedData['sale_price'] = (float)($validatedData['sale_price'] ?? 0);
        
        if (!empty($validatedData['barcode'])) {
            $candidateBarcode = trim((string) $validatedData['barcode']);
            $validatedData['barcode'] = $candidateBarcode;

            // Limpiar colisión previa con registros eliminados (SoftDeletes)
            $duplicateProducts = Product::withoutGlobalScope('not_pending')
                ->onlyTrashed()
                ->where('barcode', $candidateBarcode)
                ->get();

            foreach ($duplicateProducts as $dup) {
                $dup->barcode = null;
                $dup->save();
            }
        }

        $supplierIds = $validatedData['supplier_ids'] ?? [];
        if (isset($validatedData['supplier_ids'])) {
            unset($validatedData['supplier_ids']);
        }

        if (isset($validatedData['supplier_id']) && $validatedData['supplier_id']) {
            $singleSupplierId = (int) $validatedData['supplier_id'];
            $supplierIds[] = $singleSupplierId;
            $supplierIds = array_unique($supplierIds);
        }
        // Eliminar supplier_id de los datos a guardar (no existe como columna directa)
        if (isset($validatedData['supplier_id'])) {
            unset($validatedData['supplier_id']);
        }

        $masterId = $validatedData['master_id'] ?? null;
        if (isset($validatedData['master_id'])) {
            unset($validatedData['master_id']);
        }

        $isMasterConnection = DB::getDefaultConnection() === 'master_catalog';

        if (!$isMasterConnection) {
            $candidateId = !empty($masterId) ? (int) $masterId : 0;

            if ($candidateId <= 0) {
                if (!config('database.connections.master_catalog') || !\Illuminate\Support\Facades\Schema::connection('master_catalog')->hasTable('products')) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'barcode' => ['El Catálogo Maestro no está disponible. No se permite crear productos huérfanos únicamente en el tenant.'],
                    ]);
                }

                $masterClient = app(\App\Services\Catalog\MasterCatalogClientService::class);
                $barcodeLookup = !empty($validatedData['barcode'])
                    ? $masterClient->lookupByBarcode((string) $validatedData['barcode'])
                    : ['found' => false, 'product' => null];

                if (!empty($barcodeLookup['found']) && !empty($barcodeLookup['product']['id'])) {
                    $candidateId = (int) $barcodeLookup['product']['id'];
                } else {
                    // Registrar en el diccionario global oficial; si falla, propagar error sin crear producto definitivo local
                    $masterProduct = $masterClient->registerProductInMaster($this->buildMasterProductPayload($validatedData));
                    $candidateId = (int) ($masterProduct['id'] ?? 0);
                }

                if ($candidateId <= 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'barcode' => ['No se pudo homologar el producto con el Catálogo Maestro. Operación cancelada para evitar productos huérfanos.'],
                    ]);
                }
            }

            if ($candidateId > 0) {
                $occupant = Product::withoutGlobalScope('not_pending')->withTrashed()->where('id', $candidateId)->first();
                if (!$occupant) {
                    $validatedData['id'] = $candidateId;
                } else {
                    $newBarcode = trim((string) ($validatedData['barcode'] ?? ''));
                    $occBarcode = trim((string) ($occupant->barcode ?? ''));
                    // Si el ID del Master está ocupado por otro producto distinto, reubicar al ocupante conservando su trazabilidad
                    if ($newBarcode === '' || $occBarcode !== $newBarcode) {
                        try {
                            $homologation = app(\App\Services\Catalog\ProductIdHomologationService::class);
                            $conn = DB::getDefaultConnection();
                            $safeId = $homologation->findNextSafeFreeId($conn);
                            if ($homologation->relocateProductId($conn, $candidateId, $safeId)) {
                                $validatedData['id'] = $candidateId;
                            }
                        } catch (\Throwable $e) {
                            Log::warning("No se pudo reubicar ocupante #{$candidateId}: " . $e->getMessage());
                        }
                    }
                }
            }
        }

        $alternateBarcodes = $validatedData['alternate_barcodes'] ?? null;
        if (array_key_exists('alternate_barcodes', $validatedData)) {
            unset($validatedData['alternate_barcodes']);
        }

        if (array_key_exists('allow_fractional_sale', $validatedData) && !$validatedData['allow_fractional_sale']) {
            $validatedData['fraction_unit_name'] = null;
            $validatedData['fractions_per_box'] = null;
            $validatedData['fraction_sale_price'] = null;
        }

        $initialStock = (float) ($validatedData['initial_stock'] ?? $validatedData['stock'] ?? 0);
        $initialLotNumber = !empty($validatedData['initial_lot_number'])
            ? trim((string) $validatedData['initial_lot_number'])
            : 'LOTE-INICIAL';
        $initialExpirationDate = !empty($validatedData['initial_expiration_date'])
            ? \Carbon\Carbon::parse($validatedData['initial_expiration_date'])->format('Y-m-d')
            : now()->addYears(5)->format('Y-m-d');
        unset($validatedData['stock'], $validatedData['initial_stock'], $validatedData['initial_lot_number'], $validatedData['initial_expiration_date']);

        // Evitar duplicación por doble envío concurrente (idéntica solicitud en ventana de 2 segundos)
        $recentDuplicate = Product::withoutGlobalScopes()
            ->where('name', $validatedData['name'])
            ->where('created_at', '>=', now()->subSeconds(2))
            ->when(!empty($validatedData['barcode']), function ($q) use ($validatedData) {
                return $q->where('barcode', $validatedData['barcode']);
            })
            ->when(!empty($validatedData['laboratory_id']), function ($q) use ($validatedData) {
                return $q->where('laboratory_id', $validatedData['laboratory_id']);
            })
            ->latest('id')
            ->first();

        if ($recentDuplicate) {
            Log::info("Petición de creación duplicada concurrente evitada para '{$validatedData['name']}' (ID #{$recentDuplicate->id}).");

            // Si el duplicado detectado no tiene lotes y se envió stock inicial, crear el lote correspondiente
            if ($initialStock > 0 && !$recentDuplicate->lots()->exists()) {
                $lot = $recentDuplicate->lots()->create([
                    'lot_number'      => $initialLotNumber,
                    'quantity'        => $initialStock,
                    'unit_cost'       => $recentDuplicate->unit_cost ?? 0,
                    'expiration_date' => $initialExpirationDate,
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ]);

                \App\Models\InventoryMovement::create([
                    'product_id'     => $recentDuplicate->id,
                    'product_lot_id' => $lot->id,
                    'movement_type'  => 'adjustment',
                    'quantity'       => $initialStock,
                    'invoice_id'     => null,
                    'supplier_id'    => null,
                    'order_id'       => null,
                    'user_id'        => \Illuminate\Support\Facades\Auth::id(),
                    'stock_before'   => 0,
                    'stock_after'    => $initialStock,
                    'movement_date'  => now(),
                ]);
            }

            // Sincronizar variantes en caso de duplicado si se recibieron
            $variantsInput = $validatedData['variants'] ?? request()->input('variants');
            if (!empty($variantsInput)) {
                $variantsData = is_string($variantsInput) ? json_decode($variantsInput, true) : $variantsInput;
                $variantsData = is_array($variantsData) ? $variantsData : [];
                foreach ($variantsData as $index => $v) {
                    $photoPath = null;
                    if (request()->hasFile("variant_photos.{$index}")) {
                        $photoPath = request()->file("variant_photos.{$index}")->store('product_variants', 'public');
                    } elseif (request()->hasFile("variant_photos_{$index}")) {
                        $photoPath = request()->file("variant_photos_{$index}")->store('product_variants', 'public');
                    }

                    $colorHex = trim($v['color_hex'] ?? '#E20074');
                    if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $colorHex)) {
                        $colorHex = preg_match('/^[0-9A-Fa-f]{6}$/', $colorHex) ? '#' . $colorHex : '#E20074';
                    }

                    $recentDuplicate->variants()->updateOrCreate(
                        ['attribute_value' => $v['attribute_value'] ?? ''],
                        [
                            'attribute_type' => 'shade',
                            'color_hex' => $colorHex,
                            'photo_url' => $photoPath,
                            'price_modifier' => (float)($v['price_modifier'] ?? 0),
                            'stock' => (int)($v['stock'] ?? 0)
                        ]
                    );
                }
            }

            $recentDuplicate->load($this->resolveProductRelationsForLoad($recentDuplicate));

            return $recentDuplicate;
        }

        $createdWithCandidateId = !empty($validatedData['id']);
        try {
            $product = Product::create($validatedData);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // Si la colisión fue de clave primaria al intentar sincronizar con un ID del Master, reintentar sin forzar ID
            if ($createdWithCandidateId && str_contains($e->getMessage(), 'products.PRIMARY')) {
                unset($validatedData['id']);
                $product = Product::create($validatedData);
            } elseif (str_contains(strtolower($e->getMessage()), 'barcode') || str_contains(strtolower($e->getMessage()), 'products_barcode_unique')) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'barcode' => ["El código de barras ya está asignado a otro producto."],
                ]);
            } else {
                throw $e;
            }
        }

        if (!empty($validatedData['barcode'])) {
            $this->resolveBarcodeConflict($validatedData['barcode'], $product->id);
        }

        $variantsInput = $validatedData['variants'] ?? (request()->has('variants') ? request()->input('variants') : null);
        $variantsData = [];
        $variantsHaveInitialStock = false;
        if (!empty($variantsInput)) {
            $decodedVariants = is_string($variantsInput) ? json_decode($variantsInput, true) : $variantsInput;
            $variantsData = is_array($decodedVariants) ? $decodedVariants : [];
            foreach ($variantsData as $v) {
                if ((int) ($v['initial_stock'] ?? $v['stock'] ?? 0) > 0) {
                    $variantsHaveInitialStock = true;
                    break;
                }
            }
        }

        if ($initialStock > 0 && !$variantsHaveInitialStock) {
            $lot = $product->lots()->create([
                'lot_number'      => $initialLotNumber,
                'quantity'        => $initialStock,
                'unit_cost'       => $product->unit_cost ?? 0,
                'expiration_date' => $initialExpirationDate,
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);

            \App\Models\InventoryMovement::create([
                'product_id'     => $product->id,
                'product_lot_id' => $lot->id,
                'movement_type'  => 'adjustment',
                'quantity'       => $initialStock,
                'invoice_id'     => null,
                'supplier_id'    => null,
                'order_id'       => null,
                'user_id'        => \Illuminate\Support\Facades\Auth::id(),
                'stock_before'   => 0,
                'stock_after'    => $initialStock,
                'movement_date'  => now(),
            ]);
        }

        if (!empty($supplierIds)) {
            foreach ($supplierIds as $supplierId) {
                $product->productSuppliers()->create([
                    'supplier_id' => $supplierId,
                    'connection_date' => now(),
                    'unit_cost' => $product->unit_cost ?? 0,
                    'unit_cost_usd' => $product->unit_cost ?? 0,
                ]);
            }
        }

        // Crear/Guardar las variantes y asignar stock inicial por lote si aplica
        if (!empty($variantsData)) {
            $variantStockService = app(\App\Services\Inventory\VariantStockService::class);

            foreach ($variantsData as $index => $v) {
                $photoPath = null;
                if (request()->hasFile("variant_photos.{$index}")) {
                    $photoPath = request()->file("variant_photos.{$index}")->store('product_variants', 'public');
                } elseif (request()->hasFile("variant_photos_{$index}")) {
                    $photoPath = request()->file("variant_photos_{$index}")->store('product_variants', 'public');
                }

                $colorHex = trim($v['color_hex'] ?? '#E20074');
                if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $colorHex)) {
                    $colorHex = preg_match('/^[0-9A-Fa-f]{6}$/', $colorHex) ? '#' . $colorHex : '#E20074';
                }

                $varInitialStock = max(0, (int) ($v['initial_stock'] ?? $v['stock'] ?? 0));

                $variant = $product->variants()->create([
                    'sku' => !empty($v['sku']) ? trim((string) $v['sku']) : null,
                    'barcode' => !empty($v['barcode']) ? trim((string) $v['barcode']) : null,
                    'attribute_type' => $v['attribute_type'] ?? 'shade',
                    'attribute_value' => $v['attribute_value'] ?? '',
                    'color_hex' => $colorHex,
                    'photo_url' => $photoPath,
                    'price_modifier' => (float) ($v['price_modifier'] ?? 0),
                    'stock' => 0,
                    'is_active' => $v['is_active'] ?? true,
                ]);

                if ($varInitialStock > 0) {
                    $variantStockService->allocateInitialVariantStock($product, $variant, $varInitialStock);
                }
            }
        }

        if ($alternateBarcodes !== null) {
            $this->syncAlternateBarcodes($product, $alternateBarcodes);
        }

        $product->load($this->resolveProductRelationsForLoad($product));

        return $product;
    }

    /**
     * 
     *
     * @param Product $product
     * @param array $validatedData
     * @return Product
     */
    public function updateProduct(Product $product, array $validatedData): Product
    {
        $permissionService = app(\App\Services\Products\ProductPermissionService::class);
        $canEdit = !auth()->check() || $permissionService->hasCapability(auth()->user(), 'products.edit');
        $canEditPrice = !auth()->check() || $permissionService->hasCapability(auth()->user(), 'products.edit_price');

        $newPath = null;
        if ($canEdit) {
            $newPath = $this->handlePhotoUpload($validatedData, $product);
            if ($newPath) {
                $validatedData['photo_url'] = $newPath;
            } else {
                unset($validatedData['photo_url']);
            }
        } else {
            // Si el usuario solo tiene products.edit_price, limitar actualización estrictamente a campos financieros
            $validatedData = array_intersect_key(
                $validatedData,
                array_flip(['sale_price', 'unit_cost', 'purchase_cost', 'iva', 'no_pvp'])
            );
        }

        if ($canEditPrice) {
            // Si no se proporcionó sale_price o viene en 0 teniendo costo mayor a 0, calcularlo según rentabilidad
            $salePriceProvided = isset($validatedData['sale_price']) &&
                $validatedData['sale_price'] !== null &&
                $validatedData['sale_price'] !== '' &&
                (float)$validatedData['sale_price'] > 0;

            $innerUnits = isset($validatedData['units_per_inner_pack']) && (float)$validatedData['units_per_inner_pack'] > 0
                ? (float)$validatedData['units_per_inner_pack']
                : ((float)$product->units_per_inner_pack > 0 ? (float)$product->units_per_inner_pack : 1.0);

            if (isset($validatedData['purchase_cost']) && $validatedData['purchase_cost'] !== null && (float)$validatedData['purchase_cost'] > 0) {
                $validatedData['purchase_cost'] = (float)$validatedData['purchase_cost'];
                if (!isset($validatedData['unit_cost']) || (float)$validatedData['unit_cost'] <= 0) {
                    $validatedData['unit_cost'] = round($validatedData['purchase_cost'] / $innerUnits, 4);
                }
            } elseif (isset($validatedData['unit_cost']) && (float)$validatedData['unit_cost'] > 0 && (!isset($validatedData['purchase_cost']) || (float)$validatedData['purchase_cost'] <= 0)) {
                $validatedData['purchase_cost'] = round((float)$validatedData['unit_cost'] * $innerUnits, 4);
            }

            $unitCost = isset($validatedData['unit_cost']) && $validatedData['unit_cost'] !== null
                ? (float)$validatedData['unit_cost']
                : (float)$product->unit_cost;

            $costOrPriceSent = array_key_exists('sale_price', $validatedData)
                || array_key_exists('unit_cost', $validatedData)
                || array_key_exists('purchase_cost', $validatedData);

            $isNoPvp = array_key_exists('no_pvp', $validatedData)
                ? (bool) $validatedData['no_pvp']
                : (bool) $product->no_pvp;

            if ($isNoPvp) {
                if (array_key_exists('no_pvp', $validatedData) || array_key_exists('sale_price', $validatedData)) {
                    $validatedData['sale_price'] = 0;
                }
            } elseif ($costOrPriceSent && !$salePriceProvided && $unitCost > 0) {
                $validatedData['sale_price'] = $this->calculateSalePrice($unitCost, $product);
            }
        } else {
            unset(
                $validatedData['sale_price'],
                $validatedData['unit_cost'],
                $validatedData['purchase_cost'],
                $validatedData['iva'],
                $validatedData['no_pvp']
            );
        }
        
        if (!empty($validatedData['barcode'])) {
            $this->resolveBarcodeConflict($validatedData['barcode'], $product->id);
        }

        $supplierIds = $validatedData['supplier_ids'] ?? null;
        if (isset($validatedData['supplier_ids'])) {
            unset($validatedData['supplier_ids']);
        }

        if (isset($validatedData['supplier_id']) && $validatedData['supplier_id']) {
            $singleSupplierId = (int) $validatedData['supplier_id'];
            if ($supplierIds === null) {
                $supplierIds = [$singleSupplierId];
            } else {
                $supplierIds[] = $singleSupplierId;
                $supplierIds = array_unique($supplierIds);
            }
        }

        $alternateBarcodes = null;
        if ($canEdit && array_key_exists('alternate_barcodes', $validatedData)) {
            $alternateBarcodes = $validatedData['alternate_barcodes'] ?? [];
            unset($validatedData['alternate_barcodes']);
        }

        if ($canEdit && array_key_exists('allow_fractional_sale', $validatedData) && !$validatedData['allow_fractional_sale']) {
            $validatedData['fraction_unit_name'] = null;
            $validatedData['fractions_per_box'] = null;
            $validatedData['fraction_sale_price'] = null;
        }

        // Capturar snapshot maestro antes de actualizar para detectar cambios que requieren aprobación
        $previousMasterSnapshot = [
            'name' => $product->name,
            'barcode' => $product->barcode,
            'active_ingredient' => $product->active_ingredient,
            'laboratory_id' => $product->laboratory_id,
            'category_id' => $product->category_id,
            'origin_id' => $product->origin_id,
            'presentation' => $product->presentation,
            'unit_of_measure' => $product->unit_of_measure,
            'photo_url' => $product->getRawOriginal('photo_url'),
        ];

        $isMasterContext = DB::getDefaultConnection() === 'master_catalog';
        $proposedMasterChanges = [];
        if (!$isMasterContext) {
            $masterFields = \App\Services\Catalog\MasterProductChangeRequestService::MASTER_FIELDS;
            foreach ($masterFields as $field) {
                if (array_key_exists($field, $validatedData)) {
                    $newVal = $field === 'photo_url'
                        ? $this->resolvePublicPhotoUrl($validatedData[$field])
                        : $validatedData[$field];
                    $oldVal = $previousMasterSnapshot[$field] ?? null;
                    if ((string) ($newVal ?? '') !== (string) ($oldVal ?? '')) {
                        $proposedMasterChanges[$field] = $newVal;
                    }
                }
            }

            // En contexto tenant aplicamos el cambio de nombre de inmediato localmente;
            // los demás campos maestros siguen protegidos y se envían como solicitud pendiente al Master.
            foreach (array_keys($proposedMasterChanges) as $field) {
                if ($field === 'name') {
                    continue;
                }
                unset($validatedData[$field]);
            }
        }

        // Extraer variantes antes de actualizar
        $variantsData = request()->input('variants') ? json_decode(request()->input('variants'), true) : [];

        $product->update($validatedData);

        // Si cambió el costo o presentación del producto, sincronizar recetas vinculadas
        if ($product->wasChanged('unit_cost') || $product->wasChanged('presentation')) {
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

        if ($supplierIds !== null) {
            $currentSupplierIds = $product->productSuppliers()->pluck('supplier_id')->toArray();
            
            // Eliminar los no seleccionados
            $toDelete = array_diff($currentSupplierIds, $supplierIds);
            if (!empty($toDelete)) {
                $product->productSuppliers()->whereIn('supplier_id', $toDelete)->delete();
            }
            
            // Crear los nuevos
            $toCreate = array_diff($supplierIds, $currentSupplierIds);
            foreach ($toCreate as $supplierId) {
                $product->productSuppliers()->create([
                    'supplier_id' => $supplierId,
                    'connection_date' => now(),
                    'unit_cost' => $product->unit_cost ?? 0,
                    'unit_cost_usd' => $product->unit_cost ?? 0,
                ]);
            }
        }

        // Sincronizar las variantes solo si el usuario tiene permiso de edición y están presentes en la request
        $variantsInput = $canEdit
            ? ($validatedData['variants'] ?? (request()->has('variants') ? request()->input('variants') : null))
            : null;
        if ($variantsInput !== null) {
            $variantsData = is_string($variantsInput) ? json_decode($variantsInput, true) : $variantsInput;
            $variantsData = is_array($variantsData) ? $variantsData : [];

            $keepVariantIds = [];
            foreach ($variantsData as $index => $v) {
                $colorHex = trim($v['color_hex'] ?? '#E20074');
                if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $colorHex)) {
                    if (preg_match('/^[0-9A-Fa-f]{6}$/', $colorHex)) {
                        $colorHex = '#' . $colorHex;
                    } else {
                        $colorHex = '#E20074';
                    }
                }

                // Manejo de archivo nuevo
                $newPhoto = null;
                if (request()->hasFile("variant_photos.{$index}")) {
                    $newPhoto = request()->file("variant_photos.{$index}");
                } elseif (request()->hasFile("variant_photos_{$index}")) {
                    $newPhoto = request()->file("variant_photos_{$index}");
                }

                if (!empty($v['id'])) {
                    $variant = $product->variants()->find($v['id']);
                    if ($variant) {
                        $updateData = [
                            'sku' => !empty($v['sku']) ? trim((string) $v['sku']) : null,
                            'barcode' => !empty($v['barcode']) ? trim((string) $v['barcode']) : null,
                            'attribute_type' => $v['attribute_type'] ?? $variant->attribute_type ?? 'shade',
                            'attribute_value' => $v['attribute_value'] ?? '',
                            'color_hex' => $colorHex,
                            'price_modifier' => (float) ($v['price_modifier'] ?? 0),
                            'is_active' => $v['is_active'] ?? true,
                        ];

                        if ($newPhoto) {
                            if ($variant->getRawOriginal('photo_url')) {
                                Storage::disk('public')->delete($variant->getRawOriginal('photo_url'));
                            }
                            $updateData['photo_url'] = $newPhoto->store('product_variants', 'public');
                        } elseif (!empty($v['remove_photo'])) {
                            if ($variant->getRawOriginal('photo_url')) {
                                Storage::disk('public')->delete($variant->getRawOriginal('photo_url'));
                            }
                            $updateData['photo_url'] = null;
                        }

                        $variant->update($updateData);
                        $keepVariantIds[] = $variant->id;
                    }
                } else {
                    $photoPath = null;
                    if ($newPhoto) {
                        $photoPath = $newPhoto->store('product_variants', 'public');
                    }

                    $varInitialStock = max(0, (int) ($v['initial_stock'] ?? $v['stock'] ?? 0));

                    $newVariant = $product->variants()->create([
                        'sku' => !empty($v['sku']) ? trim((string) $v['sku']) : null,
                        'barcode' => !empty($v['barcode']) ? trim((string) $v['barcode']) : null,
                        'attribute_type' => $v['attribute_type'] ?? 'shade',
                        'attribute_value' => $v['attribute_value'] ?? '',
                        'color_hex' => $colorHex,
                        'photo_url' => $photoPath,
                        'price_modifier' => (float) ($v['price_modifier'] ?? 0),
                        'stock' => 0,
                        'is_active' => $v['is_active'] ?? true,
                    ]);

                    if ($varInitialStock > 0) {
                        app(\App\Services\Inventory\VariantStockService::class)
                            ->allocateInitialVariantStock($product, $newVariant, $varInitialStock);
                    }

                    $keepVariantIds[] = $newVariant->id;
                }
            }
            // Eliminar o desactivar variantes viejas de forma segura
            $oldVariantsToDelete = $product->variants()->whereNotIn('id', $keepVariantIds)->get();
            foreach ($oldVariantsToDelete as $oldVar) {
                if ((int) $oldVar->stock > 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'variants' => ["No se puede eliminar la variante '{$oldVar->attribute_value}' porque aún posee {$oldVar->stock} unidades en inventario."],
                    ]);
                }

                $hasHistory = \App\Models\ProductLot::where('product_variant_id', $oldVar->id)->exists()
                    || \App\Models\EcommerceOrderItem::where('product_variant_id', $oldVar->id)->exists()
                    || (\Illuminate\Support\Facades\Schema::hasColumn('order_details', 'product_variant_id')
                        && \App\Models\OrderDetail::where('product_variant_id', $oldVar->id)->exists())
                    || (\Illuminate\Support\Facades\Schema::hasColumn('invoice_details', 'product_variant_id')
                        && \App\Models\InvoiceDetail::where('product_variant_id', $oldVar->id)->exists());

                if ($hasHistory) {
                    $oldVar->update(['is_active' => false]);
                    $oldVar->delete();
                } else {
                    if ($oldVar->getRawOriginal('photo_url')) {
                        Storage::disk('public')->delete($oldVar->getRawOriginal('photo_url'));
                    }
                    $oldVar->forceDelete();
                }
            }
        }

        if ($canEdit && $alternateBarcodes !== null) {
            $this->syncAlternateBarcodes($product, $alternateBarcodes);
        }

        $product = $this->syncUpdatedProductWithMaster(
            $product,
            $newPath !== null,
            $previousMasterSnapshot,
            $proposedMasterChanges,
            request()->input('change_reason')
        );

        $product->load($this->resolveProductRelationsForLoad($product));

        return $product;
    }

    /**
     * Determina las relaciones seguras a cargar según las tablas existentes en la conexión del producto
     * (evita errores en master_catalog donde no existen tablas operativas como product_lots).
     *
     * @return array<int, string>
     */
    private function resolveProductRelationsForLoad(Product $product): array
    {
        $conn = $product->getConnectionName() ?: DB::getDefaultConnection();
        $schema = Schema::connection($conn);
        $tableToRelation = [
            'categories' => 'category',
            'laboratories' => 'laboratory',
            'origins' => 'origin',
            'product_lots' => 'lots',
            'groups' => 'group',
            'product_suppliers' => 'productSuppliers',
            'product_variants' => 'variants',
            'product_barcodes' => 'barcodes',
        ];

        $relations = [];
        foreach ($tableToRelation as $table => $relation) {
            if ($schema->hasTable($table)) {
                $relations[] = $relation;
            }
        }

        return $relations;
    }

    /**
     * Sincroniza los códigos de barras alternos de un producto sin duplicados.
     */
    private function syncAlternateBarcodes(Product $product, array $barcodes): void
    {
        if (!Schema::hasTable('product_barcodes')) {
            return;
        }

        $normalized = [];
        foreach ($barcodes as $entry) {
            $code = is_array($entry) ? trim((string) ($entry['barcode'] ?? '')) : trim((string) $entry);
            if ($code === '' || $code === $product->barcode) {
                continue;
            }
            $label = is_array($entry) && isset($entry['label']) ? trim((string) $entry['label']) : null;
            $normalized[$code] = ($label === '' || $label === 'null') ? null : $label;
        }

        $codes = array_keys($normalized);
        if (empty($codes)) {
            $product->barcodes()->delete();
            return;
        }

        $product->barcodes()->whereNotIn('barcode', $codes)->delete();

        foreach ($normalized as $code => $label) {
            $product->barcodes()->updateOrCreate(
                ['barcode' => $code],
                ['label' => $label]
            );
        }
    }

    /**
     * Construye el payload homologado (con nombres de catálogos y URL de foto completa) para registrar en Master.
     */
    private function buildMasterProductPayload(array $data): array
    {
        $payload = $data;

        if (!empty($data['laboratory_id']) && empty($data['laboratory_name'])) {
            $payload['laboratory_name'] = DB::table('laboratories')->where('id', $data['laboratory_id'])->value('name');
        }
        if (!empty($data['category_id']) && empty($data['category_name'])) {
            $payload['category_name'] = DB::table('categories')->where('id', $data['category_id'])->value('name');
        }
        if (!empty($data['origin_id']) && empty($data['origin_name'])) {
            $payload['origin_name'] = DB::table('origins')->where('id', $data['origin_id'])->value('name');
        }
        if (!empty($data['photo_url']) && is_string($data['photo_url'])) {
            $payload['photo_url'] = $this->resolvePublicPhotoUrl($data['photo_url']);
        }

        return $payload;
    }

    /**
     * Convierte una ruta de storage local en URL pública completa para que cualquier tenant pueda cargarla.
     */
    private function resolvePublicPhotoUrl(?string $rawPhotoUrl): ?string
    {
        $url = trim((string) ($rawPhotoUrl ?? ''));
        if ($url === '') {
            return null;
        }
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }

        $cleanPath = ltrim($url, '/');
        if (str_starts_with($cleanPath, 'storage/')) {
            $cleanPath = substr($cleanPath, 8);
        }

        if (DB::getDefaultConnection() !== 'master_catalog' && function_exists('tenancy') && tenancy()->initialized && function_exists('tenant_asset')) {
            return tenant_asset($cleanPath);
        }

        $base = rtrim((string) config('app.url'), '/');
        return $base !== '' ? ($base . '/storage/' . $cleanPath) : Storage::url($cleanPath);
    }

    /**
     * Sincroniza cambios desde Master hacia Tenants (vía Job encolado) o registra una solicitud pendiente
     * cuando un tenant propone cambios sobre campos maestros. Nunca sobrescribe tovaerp_master desde un tenant.
     *
     * @param array<string, mixed> $previousMasterSnapshot
     * @param array<string, mixed> $proposedMasterChanges
     */
    private function syncUpdatedProductWithMaster(
        Product $product,
        bool $photoWasUpdated,
        array $previousMasterSnapshot = [],
        array $proposedMasterChanges = [],
        ?string $changeReason = null
    ): Product {
        $isMasterContext = DB::getDefaultConnection() === 'master_catalog';

        try {
            if (!\Illuminate\Support\Facades\Schema::connection('master_catalog')->hasTable('products')) {
                return $product;
            }

            $publicPhoto = $this->resolvePublicPhotoUrl($product->getRawOriginal('photo_url'));

            if ($isMasterContext) {
                $masterUpdate = [];
                if ($photoWasUpdated && $publicPhoto && $product->getRawOriginal('photo_url') !== $publicPhoto) {
                    $masterUpdate['photo_url'] = $publicPhoto;
                }

                $nameChanged = ($previousMasterSnapshot['name'] ?? null) !== null
                    && (string) $previousMasterSnapshot['name'] !== (string) $product->name;

                // Un nombre editado oficialmente en Master queda protegido ante scripts automáticos de estandarización
                if ($nameChanged && \Illuminate\Support\Facades\Schema::connection('master_catalog')->hasColumn('products', 'is_name_locked')) {
                    $masterUpdate['is_name_locked'] = true;
                }

                if (!empty($masterUpdate)) {
                    DB::connection('master_catalog')->table('products')
                        ->where('id', $product->id)
                        ->update($masterUpdate);
                }

                $propagatePayload = [
                    'name'              => $product->name,
                    'barcode'           => $product->barcode,
                    'active_ingredient' => $product->active_ingredient,
                    'laboratory_id'     => $product->laboratory_id,
                    'category_id'       => $product->category_id,
                    'origin_id'         => $product->origin_id,
                    'presentation'      => $product->presentation,
                    'unit_of_measure'   => $product->unit_of_measure,
                    'photo_url'         => $publicPhoto,
                ];
                if ($nameChanged) {
                    $propagatePayload['is_name_locked'] = true;
                }

                app(\App\Services\Catalog\MasterCatalogService::class)->propagateProductToTenants($product->id, $propagatePayload);

                return $product;
            }

            // En Tenant: NO mutar master_catalog directamente ni usar force_photo_update.
            // Si hay cambios propuestos sobre campos maestros, crear solicitud pendiente de aprobación.
            if (!empty($proposedMasterChanges)) {
                $tenantId = (function_exists('tenancy') && tenancy()->initialized && tenancy()->tenant)
                    ? (string) tenancy()->tenant->getTenantKey()
                    : null;

                $user = auth()->user();

                app(\App\Services\Catalog\MasterProductChangeRequestService::class)->submitChangeRequest(
                    tenantId: $tenantId,
                    masterProductId: (int) $product->id,
                    tenantProductId: (int) $product->id,
                    barcode: $product->barcode,
                    previousValues: $previousMasterSnapshot,
                    proposedChanges: $proposedMasterChanges,
                    reason: $changeReason,
                    requestedByUserId: $user?->id ? (int) $user->id : null,
                    requestedByName: $user?->name ? (string) $user->name : null
                );

                Log::info("Solicitud de cambio maestro creada para producto #{$product->id} desde tenant {$tenantId}.");
            }
        } catch (\Throwable $e) {
            Log::warning('Error procesando sincronización/solicitud con Master Catalog: ' . $e->getMessage());
        }

        return $product;
    }

    public function updateIncompleteFields(Product $product, array $data): bool
    {
        try {
            $isMasterContext = DB::getDefaultConnection() === 'master_catalog';

            // Snapshot previo de campos maestros para trazabilidad de solicitud
            $previousMasterSnapshot = [
                'name' => $product->name,
                'barcode' => $product->barcode,
                'active_ingredient' => $product->active_ingredient,
                'laboratory_id' => $product->laboratory_id,
                'category_id' => $product->category_id,
                'origin_id' => $product->origin_id,
                'presentation' => $product->presentation,
                'unit_of_measure' => $product->unit_of_measure,
                'photo_url' => $product->getRawOriginal('photo_url'),
            ];

            $updateData = [];
            $proposedMasterChanges = [];

            // Campos maestros (barcode, laboratory_id, origin_id)
            foreach (['barcode', 'laboratory_id', 'origin_id'] as $masterField) {
                if (!isset($data[$masterField])) {
                    continue;
                }
                if ($isMasterContext) {
                    if ($masterField === 'barcode' && !empty($data['barcode'])) {
                        $this->resolveBarcodeConflict($data['barcode'], $product->id);
                    }
                    $updateData[$masterField] = $data[$masterField];
                } elseif ((string) ($data[$masterField] ?? '') !== (string) ($previousMasterSnapshot[$masterField] ?? '')) {
                    $proposedValue = $data[$masterField];
                    // Homologar origin_id del tenant al ID equivalente en master_catalog por nombre
                    if (
                        $masterField === 'origin_id'
                        && !empty($proposedValue)
                        && is_numeric($proposedValue)
                        && \Illuminate\Support\Facades\Schema::hasTable('origins')
                        && \Illuminate\Support\Facades\Schema::connection('master_catalog')->hasTable('origins')
                    ) {
                        $tenantOriginName = DB::table('origins')->where('id', (int) $proposedValue)->value('name');
                        if ($tenantOriginName !== null && trim((string) $tenantOriginName) !== '') {
                            $masterOriginId = DB::connection('master_catalog')
                                ->table('origins')
                                ->whereRaw('UPPER(TRIM(name)) = ?', [mb_strtoupper(trim((string) $tenantOriginName))])
                                ->value('id');
                            if ($masterOriginId !== null) {
                                $proposedValue = (int) $masterOriginId;
                            }
                        }
                    }
                    $proposedMasterChanges[$masterField] = $proposedValue;
                }
            }

            // Campos operativos locales (siempre editables en el tenant)
            if (array_key_exists('sale_price', $data) && $data['sale_price'] !== null) {
                $updateData['sale_price'] = (float) $data['sale_price'];
            }
            if (array_key_exists('unit_cost', $data) && $data['unit_cost'] !== null) {
                $updateData['unit_cost'] = (float) $data['unit_cost'];
            }
            if (array_key_exists('iva', $data)) {
                $updateData['iva'] = (bool) $data['iva'];
            }
            if (array_key_exists('no_pvp', $data)) {
                $updateData['no_pvp'] = (bool) $data['no_pvp'];
            }

            if (!empty($updateData)) {
                $product->update($updateData);
            }

            if ($isMasterContext && !empty($updateData)) {
                $this->syncUpdatedProductWithMaster($product, false, $previousMasterSnapshot, []);
            } elseif (!$isMasterContext && !empty($proposedMasterChanges)) {
                $this->syncUpdatedProductWithMaster(
                    $product,
                    false,
                    $previousMasterSnapshot,
                    $proposedMasterChanges,
                    'Actualización desde productos incompletos'
                );
            }

            return true;
        } catch (\Exception $e) {
            \Log::error('Error en updateIncompleteFields: ' . $e->getMessage());
            throw $e;
        }
    }

    public function updateProductGroup(Product $product, ?int $groupId): bool
    {
        \DB::beginTransaction();
        try {
            $previousGroupId = $product->group_id !== null ? (int) $product->group_id : null;
            $normalizedGroupId = ($groupId && $groupId > 0) ? $groupId : null;
            $product->update(['group_id' => $normalizedGroupId]);
            \DB::commit();
        } catch (\Exception $e) {
            \Log::error($e);
            \DB::rollback();
            return false;
        }

        // Sincronizar cambio de grupo entre Master y Tenants
        if ($previousGroupId !== $normalizedGroupId && $normalizedGroupId !== null) {
            try {
                $isMasterConnection = \DB::getDefaultConnection() === 'master_catalog'
                    || !function_exists('tenancy')
                    || !tenancy()->initialized
                    || (bool) (tenancy()->tenant?->is_master ?? false);

                if ($isMasterConnection) {
                    app(\App\Services\Catalog\MasterCatalogService::class)->propagateProductToTenants(
                        (int) $product->id,
                        [
                            'group_id' => $normalizedGroupId,
                            'barcode' => $product->barcode,
                        ]
                    );
                } else {
                    $tenantId = tenancy()->tenant ? (string) tenancy()->tenant->getTenantKey() : null;
                    $user = auth()->user();

                    app(\App\Services\Catalog\MasterProductChangeRequestService::class)->submitChangeRequest(
                        tenantId: $tenantId,
                        masterProductId: (int) $product->id,
                        tenantProductId: (int) $product->id,
                        barcode: $product->barcode,
                        previousValues: ['group_id' => $previousGroupId],
                        proposedChanges: ['group_id' => $normalizedGroupId],
                        reason: 'Asignación de grupo desde tenant',
                        requestedByUserId: $user?->id ? (int) $user->id : null,
                        requestedByName: $user?->name ? (string) $user->name : null
                    );
                }
            } catch (\Throwable $e) {
                \Log::warning('Error procesando sincronización/solicitud de grupo con Master Catalog: ' . $e->getMessage());
            }
        }

        return true;
    }

    /**
     * Desasigna un producto de su grupo.
     *
     * @param Product $product
     * @return bool Devuelve true si el producto fue desasignado, false si no tenía grupo.
     */
    public function unassignFromGroup(Product $product): bool
    {
        if (is_null($product->group_id)) {
            return false;
        }

        $product->group_id = null;
        $product->save();

        return true;
    }

    /**
     * Elimina lógicamente un producto.
     *
     * @param Product $product
     */
    public function deleteProduct(Product $product): void
    {
        $product->delete(); // SoftDeletes nativo de Laravel
    }

    /**
     * Restaura un producto eliminado lógicamente.
     *
     * @param int $productId
     * @return Product
     */
    public function restoreProduct(int $productId): Product
    {
        $product = Product::withoutGlobalScope('not_pending')
            ->withTrashed()
            ->findOrFail($productId);

        $product->restore();

        return $product;
    }

    /**
     * Alterna el estado de producto escaso (is_scarce).
     *
     * @param Product $product
     * @return Product
     */
    public function toggleScarceProduct(\App\Models\Product $product)
    {
        $product->is_scarce = !$product->is_scarce;
        $product->save();

        // Invalidación acotada a las claves de caché de productos/catálogo del tenant actual
        $this->clearProductCatalogCache();

        return $product;
    }

    /**
     * Invalida únicamente las claves de caché asociadas al catálogo de productos del tenant/conexión actual.
     */
    private function clearProductCatalogCache(): void
    {
        $conn = DB::getDefaultConnection();
        $tenantId = (function_exists('tenancy') && tenancy()->initialized && tenancy()->tenant)
            ? (string) tenancy()->tenant->getTenantKey()
            : 'central';

        $keys = [
            'all_products_id_name_name_ASC',
            'all_products_id_name_name_DESC',
            'all_products_id_name_id_ASC',
            'all_products_id_name_id_DESC',
            "products.scarce.{$tenantId}",
            "products.catalog.{$conn}",
            "products.catalog.{$tenantId}",
        ];

        foreach ($keys as $key) {
            \Illuminate\Support\Facades\Cache::forget($key);
        }
    }

    /**
     * Marca un producto para ser ignorado en las sugerencias por un tiempo determinado.
     *
     * @param Product $product
     * @param int $days
     * @return Product
     */
    public function ignoreProduct(Product $product, int $days = 7): Product
    {
        $product->ignore_until = now()->addDays($days);
        $product->save();
        return $product;
    }

    /**
     * Limpia el estado de ignorado para todos los productos, volviéndolos a mostrar en los reportes.
     *
     * @return int Cantidad de productos restaurados
     */
    public function clearIgnoredProducts(): int
    {
        return Product::whereNotNull('ignore_until')
            ->update(['ignore_until' => null]);
    }

    
    /**
     * Fusiona dos productos, actualizando todas las referencias del producto que se elimina
     * al producto que se mantiene.
     *
     * @param int $productId1
     * @param int $productId2
     * @param int $keepProductId El ID del producto que se mantiene
     * @return array
     * @throws \Exception
     */
    public function mergeProducts(int $productId1, int $productId2, int $keepProductId): array
    {
        if ($productId1 === $productId2) {
            throw new \InvalidArgumentException('No se puede fusionar un producto consigo mismo.');
        }

        if ($keepProductId !== $productId1 && $keepProductId !== $productId2) {
            throw new \Exception('El ID del producto a mantener debe ser uno de los dos productos proporcionados.');
        }

        $productToKeepId = $keepProductId;
        $productToDeleteId = ($keepProductId === $productId1) ? $productId2 : $productId1;

        $productToKeep = Product::withoutGlobalScopes()->withTrashed()->find($productToKeepId);
        $productToDelete = Product::withoutGlobalScopes()->withTrashed()->find($productToDeleteId);

        if (!$productToKeep || !$productToDelete) {
            throw new \Exception('Uno o ambos productos no existen.');
        }

        $currentConn = DB::getDefaultConnection();
        $isMasterContext = $currentConn === 'master_catalog';

        try {
            $this->mergeProductInConnection($currentConn, $productToDeleteId, $productToKeepId);

            // Si la fusión se realizó en el Catálogo Maestro, propagar la fusión y unificación de ID a central y todos los tenants
            if ($isMasterContext) {
                $this->propagateMergeToTenants($productToDeleteId, $productToKeepId);
            }

            return [
                'success' => true,
                'message' => "Productos fusionados exitosamente. El producto ID {$productToDeleteId} ha sido fusionado con el producto ID {$productToKeepId}.",
                'merged_product_id' => $productToKeepId,
                'deleted_product_id' => $productToDeleteId,
            ];
        } catch (\Throwable $e) {
            Log::error('Error al fusionar productos: ' . $e->getMessage());
            throw new \Exception('Error al fusionar productos: ' . $e->getMessage());
        }
    }

    /**
     * Ejecuta la fusión de $productToDeleteId hacia $productToKeepId verificando existencia física de cada tabla en $conn.
     */
    private function mergeProductInConnection(string $conn, int $productToDeleteId, int $productToKeepId): void
    {
        if (!\Illuminate\Support\Facades\Schema::connection($conn)->hasTable('products')) {
            return;
        }

        $toKeep = DB::connection($conn)->table('products')->where('id', $productToKeepId)->first();
        $toDelete = DB::connection($conn)->table('products')->where('id', $productToDeleteId)->first();

        if (!$toDelete) {
            return;
        }

        $homologation = app(\App\Services\Catalog\ProductIdHomologationService::class);

        // Si en este tenant solo existe el producto que se va a fusionar y no el ganador, reubicar su ID directamente al ganador
        if (!$toKeep) {
            $homologation->relocateProductId($conn, $productToDeleteId, $productToKeepId);
            return;
        }

        Schema::connection($conn)->disableForeignKeyConstraints();

        try {
            DB::connection($conn)->transaction(function () use ($conn, $productToDeleteId, $productToKeepId, $toKeep, $toDelete, $homologation) {
                $schema = Schema::connection($conn);

                // 1. Enriquecer el producto ganador con atributos básicos vacíos
                $enrichUpdates = [];
                foreach (['barcode', 'photo_url', 'laboratory_id', 'category_id', 'origin_id', 'active_ingredient', 'presentation', 'unit_of_measure', 'description'] as $field) {
                    if (property_exists($toKeep, $field) && empty($toKeep->$field) && !empty($toDelete->$field)) {
                        $enrichUpdates[$field] = $toDelete->$field;
                    }
                }

                // Transferir flags farmacéuticos si el destino no los tenía activos
                foreach (['psychotropic', 'requires_cold_chain', 'exclude_from_promotions', 'is_chronic'] as $boolFlag) {
                    if (property_exists($toKeep, $boolFlag) && empty($toKeep->$boolFlag) && !empty($toDelete->$boolFlag)) {
                        $enrichUpdates[$boolFlag] = 1;
                    }
                }
                if (
                    property_exists($toKeep, 'treatment_duration_days')
                    && empty($toKeep->treatment_duration_days)
                    && !empty($toDelete->treatment_duration_days)
                ) {
                    $enrichUpdates['treatment_duration_days'] = (int) $toDelete->treatment_duration_days;
                }

                // Transferir umbrales de stock si están nulos en el destino
                foreach (['min_stock', 'reorder_point', 'max_stock'] as $thresholdField) {
                    if (
                        property_exists($toKeep, $thresholdField)
                        && $toKeep->$thresholdField === null
                        && property_exists($toDelete, $thresholdField)
                        && $toDelete->$thresholdField !== null
                    ) {
                        $enrichUpdates[$thresholdField] = $toDelete->$thresholdField;
                    }
                }

                // Conservar barcode del origen como alterno si el destino ya tiene otro código principal
                $originBarcodeToKeepAsAlt = null;
                $originBarcode = property_exists($toDelete, 'barcode') ? trim((string) ($toDelete->barcode ?? '')) : '';
                $destBarcode = property_exists($toKeep, 'barcode') ? trim((string) ($toKeep->barcode ?? '')) : '';

                if ($originBarcode !== '') {
                    if ($destBarcode !== '' && $originBarcode !== $destBarcode) {
                        $originBarcodeToKeepAsAlt = $originBarcode;
                    }
                    // Liberar barcode del producto que se elimina antes de asignarlo al ganador o a product_barcodes
                    DB::connection($conn)->table('products')
                        ->where('id', $productToDeleteId)
                        ->update(['barcode' => null]);
                }

                if (!empty($enrichUpdates)) {
                    $enrichUpdates['updated_at'] = now();
                    DB::connection($conn)->table('products')
                        ->where('id', $productToKeepId)
                        ->update($enrichUpdates);
                }

                // 2. Actualizar en cascada todas las tablas que existan físicamente en esta base de datos
                $relations = $homologation->discoverProductForeignRelations($conn);
                $driver = DB::connection($conn)->getDriverName();
                foreach ($relations as $rel) {
                    $table = $rel['table'];
                    $col = $rel['column'];

                    $updateSql = $driver === 'sqlite'
                        ? "UPDATE OR IGNORE \"{$table}\" SET \"{$col}\" = ? WHERE \"{$col}\" = ?"
                        : "UPDATE IGNORE `{$table}` SET `{$col}` = ? WHERE `{$col}` = ?";

                    DB::connection($conn)->update($updateSql, [$productToKeepId, $productToDeleteId]);

                    // Limpiar remanentes que colisionaron por restricción UNIQUE
                    DB::connection($conn)->table($table)->where($col, $productToDeleteId)->delete();
                }

                // Transferir ofertas de proveedores en el Catálogo Maestro si la tabla existe
                if ($schema->hasTable('master_supplier_offers') && $schema->hasColumn('master_supplier_offers', 'master_product_id')) {
                    $updateOfferSql = $driver === 'sqlite'
                        ? 'UPDATE OR IGNORE "master_supplier_offers" SET "master_product_id" = ? WHERE "master_product_id" = ?'
                        : 'UPDATE IGNORE `master_supplier_offers` SET `master_product_id` = ? WHERE `master_product_id` = ?';

                    DB::connection($conn)->update($updateOfferSql, [$productToKeepId, $productToDeleteId]);
                    DB::connection($conn)->table('master_supplier_offers')
                        ->where('master_product_id', $productToDeleteId)
                        ->delete();
                }

                // Registrar el barcode principal del origen como código alterno en el destino si quedó libre
                if ($originBarcodeToKeepAsAlt !== null && $schema->hasTable('product_barcodes')) {
                    $existsInProducts = DB::connection($conn)->table('products')
                        ->where('barcode', $originBarcodeToKeepAsAlt)
                        ->exists();
                    $existsInAlt = DB::connection($conn)->table('product_barcodes')
                        ->where('barcode', $originBarcodeToKeepAsAlt)
                        ->exists();

                    if (!$existsInProducts && !$existsInAlt) {
                        DB::connection($conn)->table('product_barcodes')->insert([
                            'product_id' => $productToKeepId,
                            'barcode' => $originBarcodeToKeepAsAlt,
                            'label' => 'Fusión #' . $productToDeleteId,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }

                // 3. Actualizar JSON en product_packs si la tabla existe en esta conexión
                if ($schema->hasTable('product_packs')) {
                    $packs = DB::connection($conn)->table('product_packs')->whereNotNull('pack_config')->get();
                    foreach ($packs as $pack) {
                        $packConfig = json_decode((string) $pack->pack_config, true);
                        if (is_array($packConfig) && isset($packConfig[$productToDeleteId])) {
                            if (isset($packConfig[$productToKeepId])) {
                                if (is_array($packConfig[$productToDeleteId]) && is_array($packConfig[$productToKeepId])) {
                                    $packConfig[$productToKeepId]['quantity'] = ($packConfig[$productToKeepId]['quantity'] ?? 0) + ($packConfig[$productToDeleteId]['quantity'] ?? 0);
                                } elseif (is_numeric($packConfig[$productToDeleteId]) && is_numeric($packConfig[$productToKeepId])) {
                                    $packConfig[$productToKeepId] += $packConfig[$productToDeleteId];
                                }
                            } else {
                                $packConfig[$productToKeepId] = $packConfig[$productToDeleteId];
                            }
                            unset($packConfig[$productToDeleteId]);
                            DB::connection($conn)->table('product_packs')
                                ->where('id', $pack->id)
                                ->update(['pack_config' => json_encode($packConfig)]);
                        }
                    }
                }

                // 4. Actualizar JSON en prescription_offers si la tabla existe en esta conexión
                if ($schema->hasTable('prescription_offers')) {
                    $offers = DB::connection($conn)->table('prescription_offers')->whereNotNull('products')->get();
                    foreach ($offers as $offer) {
                        $products = json_decode((string) $offer->products, true);
                        if (is_array($products) && isset($products[$productToDeleteId])) {
                            if (isset($products[$productToKeepId])) {
                                if (is_array($products[$productToDeleteId]) && is_array($products[$productToKeepId])) {
                                    $products[$productToKeepId]['quantity'] = ($products[$productToKeepId]['quantity'] ?? 0) + ($products[$productToDeleteId]['quantity'] ?? 0);
                                }
                            } else {
                                $products[$productToKeepId] = $products[$productToDeleteId];
                            }
                            unset($products[$productToDeleteId]);
                            DB::connection($conn)->table('prescription_offers')
                                ->where('id', $offer->id)
                                ->update(['products' => json_encode($products)]);
                        }
                    }
                }

                // Recalcular stock desnormalizado del producto ganador
                if ($schema->hasTable('product_lots') && $schema->hasColumn('products', 'stock')) {
                    $totalLotStock = (float) DB::connection($conn)->table('product_lots')
                        ->where('product_id', $productToKeepId)
                        ->sum('quantity');
                    DB::connection($conn)->table('products')
                        ->where('id', $productToKeepId)
                        ->update(['stock' => $totalLotStock, 'updated_at' => now()]);
                }

                // 5. Marcar el producto fusionado como eliminado mediante SoftDeletes (deleted_at)
                if ($schema->hasColumn('products', 'deleted_at')) {
                    DB::connection($conn)->table('products')
                        ->where('id', $productToDeleteId)
                        ->update(['deleted_at' => now(), 'updated_at' => now()]);
                } else {
                    DB::connection($conn)->table('products')->where('id', $productToDeleteId)->delete();
                }
            });
        } finally {
            Schema::connection($conn)->enableForeignKeyConstraints();
        }
    }

    /**
     * Propaga la fusión de dos productos realizada en el Master hacia la base central y todos los tenants.
     */
    private function propagateMergeToTenants(int $productToDeleteId, int $productToKeepId): void
    {
        $centralConn = config('tenancy.database.central_connection', 'mysql');
        $previousDefault = DB::getDefaultConnection();

        try {
            try {
                $this->mergeProductInConnection($centralConn, $productToDeleteId, $productToKeepId);
            } catch (\Throwable $e) {
                Log::warning("Error propagando fusión a base central ({$centralConn}): " . $e->getMessage());
            }

            if (\Illuminate\Support\Facades\Schema::connection($centralConn)->hasTable('tenants')) {
                $tenants = \App\Models\Tenant::all();
                foreach ($tenants as $tenant) {
                    try {
                        $tenant->run(function () use ($productToDeleteId, $productToKeepId) {
                            $this->mergeProductInConnection(DB::getDefaultConnection(), $productToDeleteId, $productToKeepId);
                        });
                    } catch (\Throwable $e) {
                        Log::warning("Error propagando fusión a tenant {$tenant->id}: " . $e->getMessage());
                    }
                }
            }
        } finally {
            DB::setDefaultConnection($previousDefault);
        }
    }

    /**
     * Resuelve conflictos de código de barras duplicado si el producto que lo posee está eliminado,
     * realizando una fusión completa hacia el producto activo.
     */
    private function resolveBarcodeConflict(string $barcode, ?int $excludeProductId = null): void
    {
        if (!$excludeProductId) {
            return;
        }

        $duplicateProduct = Product::withoutGlobalScope('not_pending')
            ->withTrashed()
            ->where('barcode', $barcode)
            ->where('id', '!=', $excludeProductId)
            ->first();

        if ($duplicateProduct && $duplicateProduct->trashed()) {
            // Liberar el código de barras del producto eliminado para evitar colisión de índice único
            $duplicateProduct->barcode = null;
            $duplicateProduct->save();

            // Fusionar todas las relaciones e historial del producto eliminado hacia el producto activo
            $this->mergeProducts($duplicateProduct->id, $excludeProductId, $excludeProductId);
        }
    }

    /**
     * Calcula el precio de venta considerando la configuración global de rentabilidad (simple o compuesta).
     */
    private function calculateSalePrice(float $unitCost, ?Product $product = null): float
    {
        if ($unitCost <= 0) {
            return 0.0;
        }

        if (!\Illuminate\Support\Facades\Schema::hasTable('general_settings') || !\Illuminate\Support\Facades\Schema::hasTable('profitability_settings')) {
            return round($unitCost * 1.30, 2);
        }

        return app(\App\Services\ProfitabilityServices::class)
            ->calculateSalePriceForProduct($product ?? new Product(), $unitCost);
    }

    /**
     * Ejecuta acciones masivas sobre una lista de productos.
     *
     * @throws \InvalidArgumentException
     */
    public function executeBulkAction(array $ids, string $action, mixed $value = null): string
    {
        return match ($action) {
            'delete' => DB::transaction(function () use ($ids) {
                $products = Product::whereIn('id', $ids)->get();
                foreach ($products as $product) {
                    $this->deleteProduct($product);
                }

                return 'Productos eliminados en lote correctamente.';
            }),
            'change-category' => DB::transaction(function () use ($ids, $value) {
                Product::whereIn('id', $ids)->update(['category_id' => $value]);

                return 'Categoría de productos actualizada en lote correctamente.';
            }),
            'change-laboratory' => DB::transaction(function () use ($ids, $value) {
                Product::whereIn('id', $ids)->update(['laboratory_id' => $value]);

                return 'Marca/Laboratorio de productos actualizada en lote correctamente.';
            }),
            'change-group' => DB::transaction(function () use ($ids, $value) {
                Product::whereIn('id', $ids)->update(['group_id' => $value ?: null]);

                return 'Grupo de productos actualizado en lote correctamente.';
            }),
            'toggle-active' => DB::transaction(function () use ($ids) {
                $productsToToggle = Product::whereIn('id', $ids)->get();
                foreach ($productsToToggle as $product) {
                    $product->update(['is_active' => !$product->is_active]);
                }

                return 'Estado de productos alternado correctamente.';
            }),
            'set-active' => DB::transaction(function () use ($ids, $value) {
                Product::whereIn('id', $ids)->update(['is_active' => (bool) $value]);

                return (bool) $value
                    ? 'Productos habilitados en e-commerce correctamente.'
                    : 'Productos inhabilitados en e-commerce correctamente.';
            }),
            'set-cold-chain' => DB::transaction(function () use ($ids, $value) {
                Product::whereIn('id', $ids)->update(['requires_cold_chain' => (bool) $value]);

                return 'Cadena de frío actualizada en lote correctamente.';
            }),
            'set-exclude-promotions' => DB::transaction(function () use ($ids, $value) {
                Product::whereIn('id', $ids)->update(['exclude_from_promotions' => (bool) $value]);

                return 'Exclusión de promociones actualizada en lote correctamente.';
            }),
            'set-no-pvp' => DB::transaction(function () use ($ids, $value) {
                $isNoPvp = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                $payload = ['no_pvp' => $isNoPvp];
                if ($isNoPvp) {
                    $payload['is_active'] = false;
                }
                Product::whereIn('id', $ids)->update($payload);

                return $isNoPvp
                    ? 'Productos marcados como Insumo (NO PVP) correctamente.'
                    : 'Productos marcados como PVP correctamente.';
            }),
            default => throw new \InvalidArgumentException('Acción masiva no soportada.'),
        };
    }

    /**
     * Alterna el estado activo (e-commerce) de un producto.
     */
    public function toggleActiveProduct(Product $product): Product
    {
        $product->update(['is_active' => !$product->is_active]);

        return $product;
    }
}

