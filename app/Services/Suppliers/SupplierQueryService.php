<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Models\AutoOrder;
use App\Models\Laboratory;
use App\Models\Product;
use App\Models\ProductSupplier;
use App\Models\Supplier;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Http\Requests\StoreProductIntoautoOrderRequest;
use App\Models\SupplierConnection;
use App\Models\SupplierConnectionStatus;
use App\Models\User;
use App\Models\ExchangeRate;
use App\Enums\AutoOrderStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Contracts\Repositories\SupplierRepositoryInterface;
use PhpOffice\PhpSpreadsheet\Calculation\Statistical\Distributions\F;

class SupplierQueryService
{
    public function __construct(
        private SupplierRepositoryInterface $supplierRepository
    ) {}

    /**
     * Prepares the base query for suppliers.
     */
    private function getBaseQuery(): Builder
    {
        $isMaster = request()->header('X-Master-Catalog-Context') === '1' || request()->boolean('is_master');
        if ($isMaster) {
            $query = $this->supplierRepository->getMasterQuery();
            $schema = \Illuminate\Support\Facades\Schema::connection($query->getConnection()->getName());

            // Cargar solo relaciones cuya tabla exista realmente en master_catalog.
            $masterRelations = [];
            if ($schema->hasTable('supplier_connections')) {
                $masterRelations[] = 'connections';
                $masterRelations[] = 'connection';
            }
            if ($schema->hasTable('supplier_scores')) {
                $masterRelations[] = 'latestScore';
            }
            if ($schema->hasTable('payment_rules')) {
                $masterRelations[] = 'paymentRules';
            }
            if ($schema->hasTable('supplier_payment_methods')) {
                $masterRelations[] = 'paymentDate';
            }
            if (!empty($masterRelations)) {
                $query->with($masterRelations);
            }
            if ($schema->hasTable('product_suppliers')) {
                $query->withCount('productSuppliers');
            }

            return $query
                ->where(function ($q) {
                    $q->where('type', '!=', 'externo')
                      ->orWhereNull('type');
                })
                ->where(function ($q) {
                    $q->where('type', 'drogueria')
                      ->orWhere('type', 'inventory')
                      ->orWhereNull('type');
                });
        }

        $currentYearStart = \Carbon\Carbon::now()->startOfYear();

        return $this->supplierRepository->getQuery()
            ->with(['connections', 'latestScore', 'latestConnectionStatus', 'paymentRules', 'discounts'])
            ->withCount('productSuppliers')
            ->withSum(['invoices as invoices_sum_total_usd' => function ($q) use ($currentYearStart) {
                $q->where(function ($sq) {
                    $sq->whereNull('status_payment')
                        ->orWhere('status_payment', '!=', 1);
                })->whereDate('payment_date', '>=', $currentYearStart);
            }], 'total_usd');
    }

    /**
     * Applies filters to the supplier query.
     */
    private function applyFilters(Builder $query, array $filters): Builder
    {
        $searchVal = $filters["q"] ?? $filters["search"] ?? null;
        if (!empty($searchVal)) {
            $searchTerm = "%{$searchVal}%";
            $query->where(function ($subQuery) use ($searchTerm) {
                $subQuery
                    ->where("suppliers.name", "like", $searchTerm)
                    ->orWhere("suppliers.rif", "like", $searchTerm)
                    ->orWhere("suppliers.sales_phone", "like", $searchTerm)
                    ->orWhere("suppliers.collections_phone", "like", $searchTerm)
                    ->orWhere("suppliers.id", "like", $searchTerm);
            });
        }

        if (!empty($filters["type"])) {
            $query->where("suppliers.type", $filters["type"]);
        }

        if (!empty($filters["business_type"])) {
            $bt = $filters["business_type"];
            if ($bt === "all" || $bt === "todos") {
                // Sin filtro por tipo de negocio
            } elseif ($bt === "pharmacy") {
                $query->where(function ($q) {
                    $q->whereJsonContains("suppliers.business_types", "pharmacy")
                      ->orWhereNull("suppliers.business_types")
                      ->orWhere("suppliers.business_types", "[]");
                });
            } else {
                $query->where(function ($q) use ($bt) {
                    $q->whereJsonContains("suppliers.business_types", $bt);
                });
            }
        }

        if (!empty($filters["debtStatus"])) {
            $currentYearStart = \Carbon\Carbon::now()->startOfYear();
            if ($filters["debtStatus"] === "with_debt") {
                $query->whereHas("invoices", function ($q) use ($currentYearStart) {
                    $q->where(function ($sq) {
                        $sq->whereNull("status_payment")
                            ->orWhere("status_payment", "!=", 1);
                    })->whereDate("payment_date", ">=", $currentYearStart);
                });
            } elseif ($filters["debtStatus"] === "no_debt") {
                $query->whereDoesntHave("invoices", function ($q) use ($currentYearStart) {
                    $q->where(function ($sq) {
                        $sq->whereNull("status_payment")
                            ->orWhere("status_payment", "!=", 1);
                    })->whereDate("payment_date", ">=", $currentYearStart);
                });
            }
        }

        if ($filters["minScore"] !== null && $filters["minScore"] !== "" && is_numeric($filters["minScore"])) {
            $minScoreVal = (float) $filters["minScore"];
            $query->whereRaw("COALESCE((
                SELECT ss.score
                FROM supplier_scores ss
                WHERE ss.supplier_id = suppliers.id
                ORDER BY ss.evaluated_on DESC, ss.id DESC
                LIMIT 1
            ), 0) >= ?", [$minScoreVal]);
        }

        return $query;
    }

    private function applySorting(Builder $query, ?string $sortBy, string $orderBy = 'asc'): Builder
    {
        $direction = strtolower($orderBy) === 'desc' ? 'desc' : 'asc';

        // Proveedores activos primero (1), inactivos siempre al final (0)
        $query->orderByRaw('COALESCE(suppliers.is_active, 1) DESC');

        if (empty($sortBy)) {
            return $query->orderBy("suppliers.name", "asc");
        }

        switch ($sortBy) {
            case "latest_score_value":
            case "latestScore.score":
            case "score":
            case "rating":
            case "calificacion":
                $subScore = DB::raw("(
                    SELECT COALESCE(ss.score, 0)
                    FROM supplier_scores ss 
                    WHERE ss.supplier_id = suppliers.id 
                    ORDER BY ss.evaluated_on DESC, ss.id DESC 
                    LIMIT 1
                )");
                return $query->orderBy($subScore, $direction);

            case "last_sync_at":
            case "last_connection":
                $subSync = DB::raw("(
                    SELECT sc.last_connection 
                    FROM supplier_connections sc 
                    WHERE sc.supplier_id = suppliers.id 
                    AND sc.type NOT LIKE '%bot%'
                    ORDER BY sc.last_connection DESC 
                    LIMIT 1
                )");
                return $query->orderBy($subSync, $direction);

            case "debt":
                $currentYearStart = \Carbon\Carbon::now()->startOfYear()->toDateString();
                $subDebt = DB::raw("(
                    SELECT SUM(COALESCE(i.total_usd, 0)) 
                    FROM invoices i
                    WHERE i.supplier_id = suppliers.id
                    AND (i.status_payment IS NULL OR i.status_payment != 1)
                    AND DATE(i.payment_date) >= '{$currentYearStart}'
                )");
                return $query->orderBy($subDebt, $direction);

            case "id":
            case "name":
            case "rif":
            case "created_at":
            case "updated_at":
                return $query->orderBy("suppliers.{$sortBy}", $direction);

            default:
                return $query->orderBy("suppliers.name", "asc");
        }
    }

    /**
     * Returns a filtered query for suppliers.
     */
    public function getFilteredQuery(Request $request): Builder
    {
        $query = $this->getBaseQuery();

        $filters = [
            "q" => $request->q,
            "type" => $request->type,
            "business_type" => $request->business_type,
            "debtStatus" => $request->debtStatus,
            "minScore" => $request->minScore,
        ];

        $this->applyFilters($query, $filters);
        $this->applySorting($query, $request->input("sortBy"), $request->input("orderBy", "asc"));

        return $query;
    }

    /**
     * Retrieves the laboratories associated with a supplier.
     */
    public function getLaboratories(Supplier $supplier): Collection
    {
        return $supplier->laboratoryLinks()->with("laboratory")->get();
    }

    /**
     * Retrieves unpaid invoices grouped by payment date for a given supplier.
     */
    public function getUnpaidInvoicesByDate(Supplier $supplier): SupportCollection
    {
        return Invoice::query()
            ->where("supplier_id", $supplier->id)
            ->whereHas("payments", fn($q) => $q->where("status", "unpaid"))
            ->with(["payments" => fn($q) => $q->where("status", "unpaid")])
            ->get()
            ->flatMap(function ($invoice) {
                return $invoice->payments->map(function ($payment) use ($invoice) {
                    return [
                        "id" => $invoice->id,
                        "invoice_number" => $invoice->invoice_number,
                        "total_amount" => $invoice->total_amount,
                        "payment_date" => $payment->payment_date,
                    ];
                });
            })
            ->groupBy("payment_date");
    }

    public function getPaymentRules(Supplier $supplier): Collection
    {
        return $supplier->paymentRules()->get();
    }

    public function getDiscounts(Supplier $supplier): Collection
    {
        return $supplier->discounts()->get();
    }

    /**
     * Escribe un mensaje de depuración asegurando que el directorio de logs del tenant exista.
     */
    private function writeDebugLog(string $message): void
    {
        try {
            $logDir = storage_path('logs');
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0755, true);
            }
            $logFile = $logDir . DIRECTORY_SEPARATOR . 'supplier_debug_' . date('Y-m-d') . '.log';
            @file_put_contents($logFile, $message, FILE_APPEND);
        } catch (\Throwable) {
        }
    }

    /**
     * Filtra ítems con código de barras válido y despacha Jobs asíncronos para registrarlos en el Master
     * y actualizar el consolidado del último catálogo por proveedor y formato.
     *
     * @param array<int, array<string, mixed>> $batchRows
     * @param array<int, string> $catalogFormats
     */
    private function dispatchMasterCatalogSync(array $batchRows, ?Supplier $supplier = null, array $catalogFormats = []): void
    {
        try {
            $syncService = app(\App\Services\Catalog\SyncProductSuppliersToMasterService::class);
            $masterItems = [];
            $detectedFormats = [];
            $latestCatalogDate = null;

            foreach ($batchRows as $row) {
                $fmt = !empty($row['catalog_format']) ? (string) $row['catalog_format'] : 'primary';
                $detectedFormats[$fmt] = true;

                if (!empty($row['connection_date'])) {
                    $connDate = (string) $row['connection_date'];
                    if ($latestCatalogDate === null || $connDate > $latestCatalogDate) {
                        $latestCatalogDate = $connDate;
                    }
                }

                $barcode = $syncService->normalizeBarcode($row['barcode_match'] ?? null);
                $name = trim((string) ($row['name'] ?? ''));

                if ($barcode === null || $name === '' || $name === '.') {
                    continue;
                }

                if (!isset($masterItems[$barcode])) {
                    $masterItems[$barcode] = [
                        'barcode' => $barcode,
                        'name' => $name,
                        'laboratory' => !empty($row['laboratory']) ? (string) $row['laboratory'] : null,
                        'active_ingredient' => !empty($row['active_ingredient']) ? (string) $row['active_ingredient'] : null,
                    ];
                }
            }

            if (!empty($masterItems)) {
                foreach (array_chunk(array_values($masterItems), 500) as $chunk) {
                    \App\Jobs\SyncProductSuppliersToMasterJob::dispatch($chunk);
                }
            }

            // Despachar actualización consolidada del último catálogo de ofertas hacia tovaerp_master
            $formatsToSync = !empty($catalogFormats)
                ? array_values(array_unique(array_filter($catalogFormats)))
                : array_keys($detectedFormats);

            if ($supplier && !empty($formatsToSync)) {
                $tenantId = function_exists('tenant') && tenant() ? (string) tenant('id') : null;
                $sourceBranch = $tenantId ?: (string) config('database.connections.' . config('database.default') . '.database', '');

                \App\Jobs\SyncSupplierOffersToMasterJob::dispatch(
                    localSupplierId: (int) $supplier->id,
                    catalogFormats: $formatsToSync,
                    catalogDate: $latestCatalogDate ?: now()->toDateTimeString(),
                    sourceBranch: $sourceBranch,
                    tenantId: $tenantId
                );
            }
        } catch (\Throwable $e) {
            Log::warning("No se pudo despachar sincronización al Master Catalog: " . $e->getMessage());
        }
    }

    public function storeSupplierConnectionData(Supplier $supplier, array $data, bool $preserveExistingProducts = false, ?array $formatsToReplace = null)
    {
        // Logs DIRECTO a archivo para asegurar que se escriban SIEMPRE
        $logMessage = "[" . date('Y-m-d H:i:s') . "] 🚨 storeSupplierConnectionData INICIADO - Supplier ID: {$supplier->id}, Name: {$supplier->name}, Products: " . count($data["products"] ?? []) . ", Invoices: " . count($data["invoices"] ?? []) . ", PreserveExisting: " . ($preserveExistingProducts ? 'YES' : 'NO') . "\n";
        $this->writeDebugLog($logMessage);
        error_log($logMessage);

        try {
            $products = $data["products"] ?? [];
            $invoices = $data["invoices"] ?? [];

            $hasCreditDaysColumn = \Illuminate\Support\Facades\Schema::hasColumn('product_suppliers', 'credit_days');
            $preservedCreditDays = [];

            if ($hasCreditDaysColumn) {
                $existingWithCredit = DB::table('product_suppliers')
                    ->where('supplier_id', $supplier->id)
                    ->whereNotNull('cod_supplier')
                    ->whereNotNull('credit_days')
                    ->select(['cod_supplier', 'credit_days'])
                    ->get();

                foreach ($existingWithCredit as $exItem) {
                    $cCode = strtoupper(trim((string) $exItem->cod_supplier));
                    if ($cCode !== '') {
                        $preservedCreditDays[$cCode] = (int) $exItem->credit_days;
                        $noZ = ltrim($cCode, '0');
                        if ($noZ !== '') {
                            $preservedCreditDays[$noZ] = (int) $exItem->credit_days;
                        }
                    }
                }
            }

            // Determinar qué formatos de listado serán reemplazados/archivados en esta sincronización
            $incomingFormats = !empty($formatsToReplace)
                ? array_values(array_unique(array_filter($formatsToReplace)))
                : collect($products)
                    ->pluck('catalog_format')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

            if (empty($incomingFormats)) {
                $incomingFormats = ['primary'];
            }

            // Limpieza selectiva por formato de listado:
            // 1) Eliminar físicamente los productos previos del mismo formato sin auto-orden.
            // 2) Archivar (SoftDelete + is_active = false) los que sí están referenciados en auto-orden.
            if (!$preserveExistingProducts) {
                $formatsLabel = implode(', ', $incomingFormats);
                $logMessage = "[" . date('Y-m-d H:i:s') . "] 🧹 Iniciando limpieza selectiva de productos para el proveedor: {$supplier->id} (formatos: {$formatsLabel})\n";
                $this->writeDebugLog($logMessage);

                $cleanupBase = ProductSupplier::where('supplier_id', $supplier->id)
                    ->whereIn('catalog_format', $incomingFormats);

                $deletedCount = (clone $cleanupBase)
                    ->whereDoesntHave('autoOrderDetails')
                    ->forceDelete();

                $archivedCount = (clone $cleanupBase)
                    ->whereHas('autoOrderDetails')
                    ->update([
                        'is_active' => false,
                        'deleted_at' => now(),
                    ]);

                $logMessage = "[" . date('Y-m-d H:i:s') . "] ✅ Limpieza completada. Eliminados: {$deletedCount}, Archivados (en auto-orden): {$archivedCount}\n";
                $this->writeDebugLog($logMessage);
            } else {
                $logMessage = "[" . date('Y-m-d H:i:s') . "] 🛡️ Conservando productos existentes (solicitud explícita).\n";
                $this->writeDebugLog($logMessage);
            }


            // No filtramos por grupo para permitir que suban todos los registros (duplicados incluidos si no tienen ID)
            $uniqueProducts = $products;

            $logMessage = "[" . date('Y-m-d H:i:s') . "] 🚨 Productos después de asignación - Total: " . count($uniqueProducts) . "\n";
            $this->writeDebugLog($logMessage);
            error_log($logMessage);


            // Cargar todas las facturas existentes para este proveedor y evitar duplicados o sobreescrituras
            // Si una factura está en estado pendiente y NO tiene renglones (0 detalles) o tiene renglones sin lote, permitir procesarla para insertar/actualizar sus productos
            $existingSupplierInvoices = Invoice::where('supplier_id', $supplier->id)
                ->withCount([
                    'details as total_details_count',
                    'details as missing_lots_count' => function ($q) {
                        $q->whereNull('lot_number')->orWhere('lot_number', '')->orWhere('lot_number', 'Sin Lote');
                    }
                ])
                ->get(['id', 'invoice_number', 'control_number', 'status', 'status_payment']);

            $existingSupplierNumbers = [];

            foreach ($existingSupplierInvoices as $inv) {
                // Si la factura no está finalizada/aprobada y (no tiene renglones o tiene renglones sin lote), permitir re-procesarla
                if (!in_array($inv->status, ['approved', 'completed', 'paid', 'ordered', 'received'])) {
                    if ($inv->total_details_count === 0 || $inv->missing_lots_count > 0) {
                        continue;
                    }
                }

                $rawNum = strtoupper(trim((string)$inv->invoice_number));
                if (!empty($rawNum)) {
                    $existingSupplierNumbers[$rawNum] = true;
                    $cleanDigits = preg_replace('/\D/', '', $rawNum);
                    $cleanNoZeroes = ltrim($cleanDigits ?: $rawNum, '0');
                    if (!empty($cleanDigits)) {
                        $existingSupplierNumbers[$cleanDigits] = true;
                    }
                    if (!empty($cleanNoZeroes)) {
                        $existingSupplierNumbers[$cleanNoZeroes] = true;
                        $existingSupplierNumbers['F' . $cleanNoZeroes] = true;
                        $existingSupplierNumbers['FC' . $cleanNoZeroes] = true;
                        $existingSupplierNumbers['FA' . $cleanNoZeroes] = true;
                        $existingSupplierNumbers['F' . str_pad($cleanNoZeroes, 8, '0', STR_PAD_LEFT)] = true;
                        $existingSupplierNumbers['FC' . str_pad($cleanNoZeroes, 8, '0', STR_PAD_LEFT)] = true;
                        $existingSupplierNumbers['FA' . str_pad($cleanNoZeroes, 8, '0', STR_PAD_LEFT)] = true;
                    }
                }
            }

            $filteredInvoices = collect($invoices)
                ->filter(function ($invoice) use ($existingSupplierNumbers) {
                    $number = strtoupper(trim((string)($invoice['header']['invoice_number'] ?? '')));

                    if (empty($number)) {
                        return false;
                    }

                    $cleanDigits = preg_replace('/\D/', '', $number);
                    $cleanNoZeroes = ltrim($cleanDigits ?: $number, '0');

                    // Validar si ya existe en la base de datos para este proveedor por número de factura
                    if (
                        isset($existingSupplierNumbers[$number]) ||
                        (!empty($cleanDigits) && isset($existingSupplierNumbers[$cleanDigits])) ||
                        (!empty($cleanNoZeroes) && isset($existingSupplierNumbers[$cleanNoZeroes]))
                    ) {
                        return false;
                    }

                    return true;
                })->values()->toArray();


            // Procesar productos FUERA de la transacción para evitar rollback si uno falla
            // NO eliminar ningún producto existente
            // NO actualizar ningún producto existente
            // SOLO crear nuevos registros con todos los productos del archivo

            // Procesar CADA producto del archivo individualmente
            // SIEMPRE crear nuevos registros, NUNCA actualizar ni eliminar existentes
            $totalProductos = count($uniqueProducts);
            $insertados = 0;
            $errores = 0;

            $logMessage = "[" . date('Y-m-d H:i:s') . "] 🚨 Iniciando inserción de productos - Total: {$totalProductos}\n";
            $this->writeDebugLog($logMessage);

            $nowStr = now()->toDateTimeString();
            $todayStr = now()->toDateString();

            $templateRow = [
                'supplier_id' => $supplier->id,
                'catalog_format' => 'primary',
                'product_id' => null,
                'cod_supplier' => null,
                'barcode_match' => null,
                'name' => null,
                'laboratory' => null,
                'active_ingredient' => null,
                'discount_percentage' => 0,
                'is_ai_matched' => false,
                'is_active' => true,
                'expiration' => null,
                'quantity' => 1000,
                'unit_cost' => 0,
                'unit_cost_usd' => 0,
                'unit_cost_with_discount' => 0,
                'unit_cost_usd_with_discount' => 0,
                'connection_date' => $todayStr,
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
                'deleted_at' => null,
            ];

            if ($hasCreditDaysColumn) {
                $templateRow['credit_days'] = null;
            }

            $batchRows = [];
            foreach ($uniqueProducts as $productData) {
                $row = $templateRow;
                foreach (array_keys($templateRow) as $key) {
                    if (array_key_exists($key, $productData) && $productData[$key] !== null) {
                        $row[$key] = $productData[$key];
                    }
                }

                if ($hasCreditDaysColumn) {
                    if ($row['credit_days'] !== null && is_numeric($row['credit_days'])) {
                        $row['credit_days'] = (int) $row['credit_days'];
                    } elseif (!empty($row['cod_supplier'])) {
                        $cCode = strtoupper(trim((string) $row['cod_supplier']));
                        $noZ = ltrim($cCode, '0');
                        $row['credit_days'] = $preservedCreditDays[$cCode]
                            ?? ($noZ !== '' ? ($preservedCreditDays[$noZ] ?? null) : null);
                    } else {
                        $row['credit_days'] = null;
                    }
                }

                $cost1 = is_numeric($row['unit_cost_usd']) ? (float)$row['unit_cost_usd'] : ((is_numeric($row['unit_cost']) ? (float)$row['unit_cost'] : 0));
                $cost2 = is_numeric($row['unit_cost_usd_with_discount']) ? (float)$row['unit_cost_usd_with_discount'] : ((is_numeric($row['unit_cost_with_discount']) ? (float)$row['unit_cost_with_discount'] : 0));

                if ($cost2 <= 0 && $cost1 > 0) {
                    $cost2 = $cost1;
                } elseif ($cost1 <= 0 && $cost2 > 0) {
                    $cost1 = $cost2;
                }

                $row['supplier_id'] = $supplier->id;
                $row['catalog_format'] = !empty($row['catalog_format']) ? (string) $row['catalog_format'] : 'primary';
                $row['deleted_at'] = null;
                $row['unit_cost'] = $cost1;
                $row['unit_cost_usd'] = $cost1;
                $row['unit_cost_with_discount'] = $cost2;
                $row['unit_cost_usd_with_discount'] = $cost2;
                $row['discount_percentage'] = is_numeric($row['discount_percentage']) ? (float)$row['discount_percentage'] : 0;
                $row['is_ai_matched'] = (bool)($row['is_ai_matched'] ?? false);
                $row['is_active'] = (bool)($row['is_active'] ?? true);

                if (empty($row['quantity']) || !is_numeric($row['quantity']) || (float)$row['quantity'] <= 0) {
                    $row['quantity'] = 1000;
                } else {
                    $row['quantity'] = (float)$row['quantity'];
                }

                if (empty($row['connection_date'])) {
                    $row['connection_date'] = $todayStr;
                }

                $batchRows[] = $row;
            }

            foreach (array_chunk($batchRows, 500) as $chunk) {
                try {
                    DB::table('product_suppliers')->insertOrIgnore($chunk);
                    $insertados += count($chunk);
                } catch (\Throwable $e) {
                    $errores += count($chunk);
                    Log::error("Error insertando lote de productos", ['error' => $e->getMessage()]);
                }
            }

            $logMessage = "[" . date('Y-m-d H:i:s') . "] 🟢 Finalizada inserción - Total: {$totalProductos}, Insertados: {$insertados}, Errores: {$errores}\n";
            $this->writeDebugLog($logMessage);
            error_log($logMessage);

            // Despachar en segundo plano al Catálogo Maestro los ítems con código de barras válido y sus ofertas
            $this->dispatchMasterCatalogSync($batchRows, $supplier, $incomingFormats);


            // Procesar facturas de forma segura e individual
            $invoiceErrors = [];
            foreach ($filteredInvoices as $invoice) {
                // Si la factura ya fue procesada por un bot scraper especializado (posee 'action' o no tiene 'header')
                if (isset($invoice['action']) && !isset($invoice['header'])) {
                    continue;
                }

                $header = $invoice['header'] ?? $invoice;
                $currentInvNumber = strtoupper(trim((string)($header['invoice_number'] ?? '')));
                if (!$currentInvNumber) {
                    continue;
                }
                try {
                    DB::transaction(function () use ($supplier, $invoice) {
                        $header = $invoice['header'] ?? $invoice;
                        $lines = $invoice['lines'] ?? $invoice['details'] ?? [];

                        $totalAmount = $header['total_amount'] ?? null;
                        $totalUsd = isset($header['total_usd']) && $header['total_usd'] !== '' ? floatval($header['total_usd']) : 0;
                        $createdInvoiceDate = $this->sanitizeDate($header['created_invoice_date'] ?? $header['created_at'] ?? null) ?? now()->toDateString();
                        $expDate = $this->sanitizeDate($header['exp_date'] ?? null);
                        $paymentDate = $this->sanitizeDate($header['payment_date'] ?? null) ?? $expDate;
                        $receivedDate = $this->sanitizeDate($header['received_date'] ?? null);

                        $rate = floatval($header['exchange_rate'] ?? 0);
                        if ($rate <= 0) {
                            $invDateTime = \Carbon\Carbon::parse($createdInvoiceDate)->endOfDay();
                            $rate = floatval(ExchangeRate::whereIn('currency_code', ['BS', 'VES'])
                                ->where('created_at', '<=', $invDateTime)
                                ->orderByDesc('created_at')
                                ->value('rate') ?? 0);

                            if ($rate <= 0) {
                                $rate = floatval(ExchangeRate::whereIn('currency_code', ['BS', 'VES'])->orderByDesc('created_at')->value('rate') ?? 1);
                            }
                        }

                        if ($totalAmount === null || $totalAmount === '') {
                            $totalAmount = round($totalUsd * $rate, 2);
                        } else {
                            $totalAmount = floatval($totalAmount);
                        }

                        if ($totalUsd <= 0 && $totalAmount > 0 && $rate > 0) {
                            $totalUsd = round($totalAmount / $rate, 2);
                        }

                        $invoiceNumber = $header['invoice_number'] ?? null;
                        if (!$invoiceNumber) {
                            return;
                        }

                        $cleanNum = ltrim((string)$invoiceNumber, '0');
                        $controlNumber = !empty($header['control_number']) 
                            ? trim((string)$header['control_number']) 
                            : ('00-' . str_pad((string)ltrim((string)$invoiceNumber, '0'), 7, '0', STR_PAD_LEFT));

                        // Buscar si la factura ya existe en el proveedor únicamente por número de factura
                        $existingInvoice = Invoice::where('supplier_id', $supplier->id)
                            ->where(function ($sub) use ($invoiceNumber, $cleanNum) {
                                $sub->where('invoice_number', $invoiceNumber)
                                    ->orWhere('invoice_number', $cleanNum)
                                    ->orWhere('invoice_number', 'A' . $cleanNum)
                                    ->orWhere('invoice_number', '00' . $cleanNum)
                                    ->orWhere('invoice_number', '0' . $cleanNum);
                            })
                            ->first();

                        $userId = auth()->id() ?? User::value('id') ?? 1;
                        $currency = $header['currency'] ?? 'Bs';
                        $isIndexed = isset($header['is_indexed']) ? (bool)$header['is_indexed'] : (bool)($supplier->is_indexed ?? false);

                        $invoiceData = [
                            'supplier_id'           => $supplier->id,
                            'invoice_number'        => $invoiceNumber,
                            'control_number'        => $controlNumber,
                            'created_invoice_date'  => $createdInvoiceDate,
                            'exp_date'              => $expDate,
                            'payment_date'          => $paymentDate,
                            'received_date'         => $receivedDate,
                            'currency'              => $currency,
                            'is_indexed'            => $isIndexed,
                            'total_amount'          => $totalAmount,
                            'total_usd'             => $totalUsd,
                            'exchange_rate'         => $rate,
                            'taxable_base'          => floatval($header['taxable_base'] ?? 0),
                            'tax_amount'            => floatval($header['tax_amount'] ?? 0),
                            'exempt_amount'         => floatval($header['exempt_amount'] ?? 0),
                            'net_payable_amount'    => floatval($header['net_payable_amount'] ?? $totalAmount),
                        ];

                        if ($existingInvoice) {
                            // Si la factura ya fue aprobada o procesada, NO tocarla para no alterar compras/lotes
                            if (in_array($existingInvoice->status, ['approved', 'completed', 'paid', 'ordered', 'received'])) {
                                return;
                            }
                            $invoiceModel = $existingInvoice;
                            // Actualizar cabecera con datos frescos del archivo
                            $invoiceModel->update($invoiceData);
                        } else {
                            // Evitar error 1062 si el número de factura ya existe bajo otro proveedor (índice único global)
                            $conflictingSupplierId = Invoice::where('invoice_number', $invoiceNumber)
                                ->where('supplier_id', '!=', $supplier->id)
                                ->value('supplier_id');

                            if ($conflictingSupplierId !== null) {
                                Log::warning('Factura omitida: número ya registrado en otro proveedor', [
                                    'supplier_id' => $supplier->id,
                                    'existing_supplier_id' => $conflictingSupplierId,
                                    'invoice_number' => $invoiceNumber,
                                ]);
                                return;
                            }

                            $invoiceData['status'] = $invoice['status'] ?? 'pending';
                            $invoiceData['status_payment'] = intval($header['status_payment'] ?? 0);
                            $invoiceData['uploaded_by'] = $userId;
                            $invoiceData['registered_by'] = $userId;
                            $invoiceData['loaded_by'] = $userId;
                            $invoiceModel = $supplier->invoices()->create($invoiceData);
                        }

                        // ✅ Obtener exchange_rate del header
                        $exchangeRate = floatval($header['exchange_rate'] ?? 1);
                        $isVitaclinics = str_contains(strtolower($supplier->name ?? ''), 'vitalclinic')
                            || str_contains(strtolower($supplier->name ?? ''), 'vitaclinic')
                            || in_array($supplier->id, [15, 1009]);

                        $details = [];
                        foreach ($lines as $line) {
                            $lineData = Arr::only($line, InvoiceDetail::FILLABLEDETAILS);

                            // Vincular producto por barcode normalizado si no tiene product_id
                            $normalizedBarcode = !empty($line['barcode']) ? trim((string) $line['barcode']) : '';
                            if (empty($lineData['product_id']) && $normalizedBarcode !== '') {
                                try {
                                    $product = Product::withoutGlobalScopes()
                                        ->withTrashed()
                                        ->where('barcode', $normalizedBarcode)
                                        ->first();

                                    if (!$product && \Illuminate\Support\Facades\Schema::hasTable('product_variants')) {
                                        $variant = \App\Models\ProductVariant::where('barcode', $normalizedBarcode)->first();
                                        if ($variant && $variant->product_id) {
                                            $product = Product::withoutGlobalScopes()
                                                ->withTrashed()
                                                ->find($variant->product_id);
                                        }
                                    }

                                    if (!$product && \Illuminate\Support\Facades\Schema::hasTable('product_barcodes')) {
                                        $altBarcode = \App\Models\ProductBarcode::where('barcode', $normalizedBarcode)->first();
                                        if ($altBarcode && $altBarcode->product_id) {
                                            $product = Product::withoutGlobalScopes()
                                                ->withTrashed()
                                                ->find($altBarcode->product_id);
                                        }
                                    }

                                    if ($product) {
                                        if ($product->trashed()) {
                                            $product->restore();
                                        }
                                    } elseif (!empty($line['name']) || !empty($line['descripcion_producto'])) {
                                        $productName = $line['name'] ?? $line['descripcion_producto'] ?? 'PRODUCTO';
                                        $activeIngredient = 'N/A';

                                        // Intentar pre-poblar desde catálogo maestro si está disponible
                                        try {
                                            if (\Illuminate\Support\Facades\Schema::connection('master_catalog')->hasTable('products')) {
                                                $masterProduct = \Illuminate\Support\Facades\DB::connection('master_catalog')
                                                    ->table('products')
                                                    ->select(['name', 'active_ingredient'])
                                                    ->where('barcode', $normalizedBarcode)
                                                    ->first();
                                                if ($masterProduct) {
                                                    if (!empty($masterProduct->name) && $productName === 'PRODUCTO') {
                                                        $productName = $masterProduct->name;
                                                    }
                                                    if (!empty($masterProduct->active_ingredient)) {
                                                        $activeIngredient = $masterProduct->active_ingredient;
                                                    }
                                                }
                                            }
                                        } catch (\Throwable) {
                                            // Ignorar si no existe conexión master_catalog
                                        }

                                        // Crear producto en cuarentena pendiente de aprobación
                                        $product = Product::create([
                                            'name' => $productName,
                                            'active_ingredient' => $activeIngredient,
                                            'barcode' => $normalizedBarcode,
                                            'unit_cost' => floatval($line['unit_cost'] ?? 0),
                                            'sale_price' => floatval($line['unit_cost'] ?? 0),
                                            'is_pending_approval' => true,
                                        ]);
                                    }

                                    if ($product) {
                                        $lineData['product_id'] = $product->id;
                                    }
                                } catch (\Throwable) {
                                    // Ignorar error al vincular producto individual
                                }
                            }

                            if (!isset($lineData['total_cost']) && isset($line['total_amount'])) {
                                $lineData['total_cost'] = floatval($line['total_amount']);
                            }

                            // ✅ Si es Vitaclinics y tiene exchange_rate, multiplicar unit_cost
                            if ($isVitaclinics && $exchangeRate > 1) {
                                $unitCost = floatval($lineData['unit_cost'] ?? 0);
                                $lineData['unit_cost'] = number_format($unitCost * $exchangeRate, 2, '.', '');

                                // Recalcular total_cost también
                                $quantity = floatval($lineData['quantity'] ?? 0);
                                $lineData['total_cost'] = number_format($lineData['unit_cost'] * $quantity, 2, '.', '');
                            }

                            if (isset($lineData['expiration_date'])) {
                                $lineData['expiration_date'] = $this->sanitizeDate($lineData['expiration_date']);
                            }

                            $details[] = [
                                ...$lineData,
                                'invoice_id' => $invoiceModel->id,
                            ];
                        }

                        if ($existingInvoice) {
                            $existingDetails = $invoiceModel->details()->get();
                            if ($existingDetails->isEmpty()) {
                                $invoiceModel->details()->createMany($details);
                            } else {
                                $existingByProduct = $existingDetails->keyBy('product_id');
                                $hasMismatch = false;

                                foreach ($details as $det) {
                                    $pId = $det['product_id'] ?? null;
                                    if ($pId && $existingByProduct->has($pId)) {
                                        $targetDetail = $existingByProduct->get($pId);
                                        $updateFields = [];
                                        if (!empty($det['expiration_date']) && (empty($targetDetail->expiration_date) || $targetDetail->expiration_date === 'Sin Lote')) {
                                            $updateFields['expiration_date'] = $det['expiration_date'];
                                        }
                                        if (!empty($det['lot_number']) && (empty($targetDetail->lot_number) || $targetDetail->lot_number === 'Sin Lote')) {
                                            $updateFields['lot_number'] = $det['lot_number'];
                                        }
                                        if (!empty($updateFields)) {
                                            $targetDetail->update($updateFields);
                                        }
                                    } else {
                                        $hasMismatch = true;
                                    }
                                }

                                // Si hay renglones que no coincidían y la factura está pendiente, sincronizar con la lista oficial del archivo
                                if ($hasMismatch && $invoiceModel->status === 'pending') {
                                    $invoiceModel->details()->delete();
                                    $invoiceModel->details()->createMany($details);
                                }
                            }
                        } else {
                            $invoiceModel->details()->createMany($details);
                        }
                    });
                } catch (\Throwable $invError) {
                    $invoiceErrors[$currentInvNumber] = $invError->getMessage();
                    Log::error("Error guardando factura individual", [
                        'supplier_id' => $supplier->id,
                        'invoice' => $invoice['header']['invoice_number'] ?? null,
                        'error' => $invError->getMessage(),
                    ]);
                }
            }

            $invoicesAudit = [];
            foreach ($invoices as $rawInv) {
                $h = $rawInv['header'] ?? $rawInv;
                $num = strtoupper(trim((string)($h['invoice_number'] ?? $rawInv['invoice_number'] ?? '')));
                $ctrl = strtoupper(trim((string)($h['control_number'] ?? $rawInv['control_number'] ?? '')));
                $totalUsd = floatval($h['total_usd'] ?? $rawInv['total_usd'] ?? 0);
                $totalBs = floatval($h['total_amount'] ?? $rawInv['total_amount'] ?? 0);
                $date = $h['created_invoice_date'] ?? $h['created_at'] ?? $h['exp_date'] ?? $rawInv['date'] ?? now()->toDateString();

                $invInDb = null;
                if ($num) {
                    $cleanNum = ltrim($num, '0');
                    $cleanNumA = ltrim($cleanNum, 'A');
                    $invInDb = $supplier->invoices()
                        ->where(function ($q) use ($num, $cleanNum, $cleanNumA) {
                            $q->where('invoice_number', $num)
                              ->orWhere('invoice_number', $cleanNum)
                              ->orWhere('invoice_number', 'A' . $cleanNumA);
                        })
                        ->first();
                }

                if ($invInDb) {
                    if ($totalBs <= 0) {
                        $totalBs = floatval($invInDb->total_amount ?? 0);
                    }
                    if ($totalUsd <= 0) {
                        $totalUsd = floatval($invInDb->total_usd ?? 0);
                    }
                    if (!$ctrl || $ctrl === 'S/N') {
                        $ctrl = $invInDb->control_number ?: 'S/N';
                    }
                }

                $isAlreadyComplete = isset($existingSupplierNumbers[$num]);

                if (isset($rawInv['action']) && in_array($rawInv['action'], ['created', 'updated', 'skipped'])) {
                    $action = $rawInv['action'];
                    $actionLabel = match($action) {
                        'created' => 'Nueva en Pendientes',
                        'updated' => 'Actualizada',
                        default => 'Ya Registrada',
                    };
                } elseif ($invInDb) {
                    if ($invInDb->status === 'pending') {
                        $action = 'created';
                        $actionLabel = 'Nueva en Pendientes';
                    } else {
                        $action = 'updated';
                        $actionLabel = 'Actualizada';
                    }
                } elseif ($isAlreadyComplete) {
                    $action = 'skipped';
                    $actionLabel = 'Ya Registrada';
                } else {
                    $action = 'failed';
                    $actionLabel = 'Error al Guardar';
                }

                $invoicesAudit[] = [
                    'invoice_number' => $num ?: 'S/N',
                    'control_number' => $ctrl ?: 'S/N',
                    'date' => $date,
                    'total_usd' => $totalUsd,
                    'total_amount' => $totalBs,
                    'action' => $action,
                    'action_label' => $actionLabel,
                    'error_message' => $invoiceErrors[$num] ?? null,
                ];
            }

            return [
                'success' => true,
                'inserted_products' => $insertados,
                'total_products' => $totalProductos,
                'errors_count' => $errores,
                'invoices_count' => count($filteredInvoices),
                'invoices_summary' => $invoicesAudit,
            ];
        } catch (\Throwable $e) {
            Log::error("Error in storeSupplierConnectionData: " . $e->getMessage());
            report($e);
            throw new \Exception("Error al guardar los datos del proveedor en base de datos: " . $e->getMessage(), 0, $e);
        }
    }

    public function getSupplierConnections(Request $request)
    {
        $filters = $request->query();
        $perPage = (int) ($filters["perPage"] ?? $filters["itemsPerPage"] ?? $filters["per_page"] ?? 10);
        if ($perPage <= 0) {
            $perPage = 1000;
        }
        $page = (int) ($filters["page"] ?? $request->query("page", 1));

        // Buscamos el parámetro 'search' (enviado desde el frontend)
        // O mantenemos compatibilidad si enviasen 'selectedSupplier' como texto
        $searchTerm = $filters["search"] ?? $filters["selectedSupplier"] ?? null;

        $priorityConnections = DB::table("supplier_connections")
            ->where("type", "NOT LIKE", "%bot%")
            ->select(
                "supplier_connections.*",
                DB::raw("ROW_NUMBER() OVER (
                    PARTITION BY supplier_id 
                    ORDER BY CASE 
                        WHEN type IN ('api', 'http') THEN 1
                        WHEN type IN ('ftp', 'sftp') THEN 2
                        WHEN type IN ('email', 'file') THEN 3
                        ELSE 4 
                    END ASC,
                    id DESC
                ) as rn")
            );

        $paginated = DB::table("suppliers")
            ->select(
                "suppliers.name as name",
                "suppliers.id",
                "suppliers.rif",
                "suppliers.public_token",
                "suppliers.logo_url",
                DB::raw("COALESCE(suppliers.is_active, 1) as is_active"),
                DB::raw(
                    "COALESCE(sc.last_connection, 'No se ha establecido conexión') as last_connection",
                ),
                DB::raw("UPPER(COALESCE(CASE WHEN sc.type = 'file' THEN 'Archivo Excel' ELSE sc.type END, 'No registrado')) as type"),
            )
            ->leftJoinSub($priorityConnections, "sc", function ($join) {
                $join->on("sc.supplier_id", "=", "suppliers.id")
                     ->where("sc.rn", "=", 1);
            })
            ->whereNull("suppliers.deleted_at")
            ->where(function ($query) {
                $query->where("suppliers.type", "drogueria")
                      ->orWhereNull("suppliers.type");
            })
            ->where("suppliers.type", "!=", "externo")
            ->when($searchTerm, function ($query) use ($searchTerm) {
                // Buscamos coincidencia parcial en el nombre
                $query->where("suppliers.name", "LIKE", "%{$searchTerm}%");
            })
            ->orderBy("suppliers.is_active", "desc")
            ->orderBy("suppliers.name", "asc")
            ->paginate($perPage, ["*"], "page", $page);

        $this->attachMasterMetadata($paginated->getCollection());

        return $paginated;
    }

    public function getSupplierProducts(Supplier $supplier, Request $request)
    {
        $filters = $request->query();
        $perPage = $filters["perPage"] ?? 10;
        $hasCreditDaysColumn = \Illuminate\Support\Facades\Schema::hasColumn('product_suppliers', 'credit_days');

        $selectColumns = [
            DB::raw("COALESCE(product_suppliers.product_id, 'N/A') as product_id"),
            "product_suppliers.cod_supplier",
            "product_suppliers.barcode_match",
            DB::raw("COALESCE(NULLIF(product_suppliers.laboratory, ''), 'N/A') as laboratory"),
            "product_suppliers.id",
            "product_suppliers.unit_cost",
            "product_suppliers.unit_cost_usd",
            DB::raw("COALESCE(NULLIF(product_suppliers.unit_cost_with_discount, 0), product_suppliers.unit_cost, 0) as unit_cost_with_discount"),
            DB::raw("COALESCE(NULLIF(product_suppliers.unit_cost_usd_with_discount, 0), product_suppliers.unit_cost_usd, 0) as unit_cost_usd_with_discount"),
            DB::raw("ROUND(CASE WHEN product_suppliers.unit_cost > 0 AND product_suppliers.unit_cost_with_discount > 0 AND product_suppliers.unit_cost_with_discount < product_suppliers.unit_cost THEN (1 - (product_suppliers.unit_cost_with_discount / product_suppliers.unit_cost)) * 100 ELSE 0 END, 2) as discount_percentage"),
            "product_suppliers.quantity",
            "product_suppliers.expiration",
            DB::raw("COALESCE(NULLIF(product_suppliers.name, ''), products.name, 'N/A') as name"),
        ];

        if ($hasCreditDaysColumn) {
            $selectColumns[] = "product_suppliers.credit_days";
        }

        $query = DB::table("product_suppliers")
            ->select($selectColumns)
            ->leftJoin("products", "products.id", "=", "product_suppliers.product_id")
            ->where("product_suppliers.supplier_id", "=", $supplier->id)
            ->whereNull("product_suppliers.deleted_at");

        $search = trim($filters["search"] ?? $filters["q"] ?? "");
        if ($search !== "") {
            if (is_numeric($search)) {
                $query->where(function ($q) use ($search) {
                    $q->where("product_suppliers.barcode_match", "like", "%{$search}%")
                        ->orWhere("product_suppliers.cod_supplier", "like", "%{$search}%")
                        ->orWhere("product_suppliers.id", "=", $search)
                        ->orWhere("product_suppliers.product_id", "=", $search)
                        ->orWhere("product_suppliers.name", "like", "%{$search}%");
                });
            } else {
                $words = array_filter(explode(" ", $search));
                foreach ($words as $word) {
                    $query->where(function ($wordQuery) use ($word) {
                        $wordQuery->where("product_suppliers.name", "like", "%{$word}%")
                            ->orWhere("products.name", "like", "%{$word}%")
                            ->orWhere("product_suppliers.active_ingredient", "like", "%{$word}%")
                            ->orWhere("product_suppliers.laboratory", "like", "%{$word}%")
                            ->orWhere("product_suppliers.barcode_match", "like", "%{$word}%")
                            ->orWhere("product_suppliers.cod_supplier", "like", "%{$word}%");
                    });
                }
            }
        }

        $paginated = $query
            ->orderBy("product_suppliers.name", "asc")
            ->paginate($perPage);

        return $paginated;
    }

    /**
     * Enlaza masivamente los días de crédito extraídos de un archivo Excel a los productos existentes
     * del proveedor mediante el código de producto del proveedor (cod_supplier).
     *
     * @param Supplier $supplier
     * @param array<string, int> $creditDaysMap
     * @return int Cantidad de productos actualizados
     */
    public function applyCreditDaysMapToSupplierProducts(Supplier $supplier, array $creditDaysMap): int
    {
        if (empty($creditDaysMap) || !\Illuminate\Support\Facades\Schema::hasColumn('product_suppliers', 'credit_days')) {
            return 0;
        }

        $existingProducts = DB::table('product_suppliers')
            ->leftJoin('products', 'product_suppliers.product_id', '=', 'products.id')
            ->where('product_suppliers.supplier_id', $supplier->id)
            ->select([
                'product_suppliers.id',
                'product_suppliers.cod_supplier',
                'product_suppliers.barcode_match',
                'product_suppliers.credit_days',
                'products.barcode as product_barcode',
            ])
            ->get();

        if ($existingProducts->isEmpty()) {
            return 0;
        }

        $idsByCreditDays = [];
        $updatedCount = 0;

        foreach ($existingProducts as $prod) {
            // Priorizar enlace por código de barra (barcode_match / products.barcode) y respaldar con cod_supplier
            $candidates = [
                strtoupper(trim((string) ($prod->barcode_match ?? ''))),
                strtoupper(trim((string) ($prod->product_barcode ?? ''))),
                strtoupper(trim((string) ($prod->cod_supplier ?? ''))),
            ];

            $matchedDays = null;
            foreach ($candidates as $rawCode) {
                if ($rawCode === '') {
                    continue;
                }
                $noZeroCod = ltrim($rawCode, '0');
                $matchedDays = $creditDaysMap[$rawCode]
                    ?? ($noZeroCod !== '' ? ($creditDaysMap[$noZeroCod] ?? null) : null);
                if ($matchedDays !== null) {
                    break;
                }
            }

            if ($matchedDays === null) {
                continue;
            }

            $updatedCount++;
            if ($prod->credit_days === null || (int) $prod->credit_days !== $matchedDays) {
                $idsByCreditDays[$matchedDays][] = (int) $prod->id;
            }
        }

        foreach ($idsByCreditDays as $days => $ids) {
            foreach (array_chunk($ids, 1000) as $idChunk) {
                DB::table('product_suppliers')
                    ->whereIn('id', $idChunk)
                    ->update(['credit_days' => (int) $days]);
            }
        }

        return $updatedCount;
    }

    public function addDiscountsToProducts(Supplier $supplier): void
    {
        // Se preserva Costo 2 (unit_cost_usd_with_discount) mapeado directamente de los catálogos de droguerías.
        return;
    }

    public function getProducts(Request $request)
    {
        $laboratoryId = $request->query("laboratoryId");
        $supplierId = $request->query("supplierId");
        $perPage = $request->query("perPage", 10) ?? 10;

        $search = trim($request->query('q') ?? '');

        $originId = $request->query("originId");

        $hasStock = $request->has('hasStock')
            ? filter_var($request->query("hasStock"), FILTER_VALIDATE_BOOLEAN)
            : null;

        $isStrictSearch = filter_var($request->query("isStrictSearch"), FILTER_VALIDATE_BOOLEAN);

        $sortBy = $request->query("sortBy", "unit_cost_usd") ?: "unit_cost_usd";
        $sortOrder = strtolower((string) $request->query("order", "asc")) === "desc" ? "desc" : "asc";

        $enableDiscounts = filter_var($request->query("enableDiscounts", false), FILTER_VALIDATE_BOOLEAN);

        $hasCreditDaysColumn = \Illuminate\Support\Facades\Schema::hasColumn('product_suppliers', 'credit_days');

        $sortableColumns = [
            'name' => 'product_suppliers.name',
            'unit_cost' => $enableDiscounts 
                ? DB::raw("CASE WHEN product_suppliers.unit_cost_usd_with_discount > 0 THEN product_suppliers.unit_cost_usd_with_discount ELSE product_suppliers.unit_cost_usd END")
                : 'product_suppliers.unit_cost_usd',
            'unit_cost_bs' => $enableDiscounts 
                ? DB::raw("CASE WHEN product_suppliers.unit_cost_with_discount > 0 THEN product_suppliers.unit_cost_with_discount ELSE product_suppliers.unit_cost END")
                : 'product_suppliers.unit_cost',
            'unit_cost_usd' => $enableDiscounts 
                ? DB::raw("CASE WHEN product_suppliers.unit_cost_usd_with_discount > 0 THEN product_suppliers.unit_cost_usd_with_discount ELSE product_suppliers.unit_cost_usd END")
                : 'product_suppliers.unit_cost_usd',
            'final_cost_bs' => DB::raw("CASE WHEN product_suppliers.unit_cost_with_discount > 0 THEN product_suppliers.unit_cost_with_discount ELSE product_suppliers.unit_cost END"),
            'final_cost_usd' => DB::raw("CASE WHEN product_suppliers.unit_cost_usd_with_discount > 0 THEN product_suppliers.unit_cost_usd_with_discount ELSE product_suppliers.unit_cost_usd END"),
            'expiration' => 'product_suppliers.expiration',
            'credit_days' => $hasCreditDaysColumn ? 'product_suppliers.credit_days' : 'product_suppliers.name',
        ];

        $sortColumn = $sortableColumns[$sortBy] ?? $sortableColumns['unit_cost_usd'];

        $selectColumns = [
            "product_suppliers.id as id",
            "product_suppliers.product_id as product_id",
            "product_suppliers.cod_supplier as cod_supplier",
            "product_suppliers.barcode_match as barcode_match",
            DB::raw("COALESCE(NULLIF(products.barcode, ''), product_suppliers.barcode_match) as barcode"),
            "product_suppliers.name as name",
            DB::raw("COALESCE(NULLIF(product_suppliers.laboratory, ''), laboratories.name, 'N/A') as laboratory_name"),
            "suppliers.name as supplier_name",
            "product_suppliers.unit_cost as unit_cost_bs",
            "product_suppliers.unit_cost_usd as unit_cost_usd",
            DB::raw("COALESCE(NULLIF(product_suppliers.unit_cost_with_discount, 0), product_suppliers.unit_cost, 0) as final_cost_bs"),
            DB::raw("COALESCE(NULLIF(product_suppliers.unit_cost_usd_with_discount, 0), product_suppliers.unit_cost_usd, 0) as final_cost_usd"),
            DB::raw("COALESCE(products.unit_cost, 0) as our_unit_cost_usd"),
            "product_suppliers.expiration as expiration",
            "product_suppliers.active_ingredient as active_ingredient",
            "product_suppliers.is_active as is_active",
            "product_suppliers.quantity as supplier_stock",
            "product_suppliers.supplier_id as supplier_id",
            DB::raw("COALESCE(products.psychotropic, 0) as is_psychotropic"),
        ];

        if ($hasCreditDaysColumn) {
            $selectColumns[] = "product_suppliers.credit_days as credit_days";
        }

        $groupByColumns = [
            'product_suppliers.id',
            'product_suppliers.product_id',
            'product_suppliers.cod_supplier',
            'product_suppliers.barcode_match',
            'products.barcode',
            'product_suppliers.name',
            'suppliers.name',
            'product_suppliers.unit_cost',
            'product_suppliers.unit_cost_usd',
            'product_suppliers.unit_cost_with_discount',
            'product_suppliers.unit_cost_usd_with_discount',
            'product_suppliers.expiration',
            'product_suppliers.active_ingredient',
            'product_suppliers.is_active',
            'product_suppliers.quantity',
            'product_suppliers.supplier_id',
            'products.psychotropic',
            'product_suppliers.laboratory',
            'laboratories.name',
            'products.id',
        ];

        if ($hasCreditDaysColumn) {
            $groupByColumns[] = 'product_suppliers.credit_days';
        }

        // Subconsulta para obtener la fecha de catálogo más reciente por proveedor y formato (máximo 60 días)
        $latestSupplierDatesSubquery = DB::table('product_suppliers')
            ->select('supplier_id', 'catalog_format', DB::raw('MAX(DATE(created_at)) as max_date'))
            ->whereNull('deleted_at')
            ->where('created_at', '>=', now()->subDays(60))
            ->groupBy('supplier_id', 'catalog_format');

        if ($supplierId) {
            $latestSupplierDatesSubquery->where('supplier_id', $supplierId);
        }

        $groupByProduct = filter_var($request->query('groupByProduct', false), FILTER_VALIDATE_BOOLEAN);

        $baseQuery = ProductSupplier::query()
            ->joinSub($latestSupplierDatesSubquery, 'latest_supp', function ($join) {
                $join->on('latest_supp.supplier_id', '=', 'product_suppliers.supplier_id')
                     ->on('latest_supp.catalog_format', '=', 'product_suppliers.catalog_format')
                     ->whereRaw('DATE(product_suppliers.created_at) = latest_supp.max_date');
            })
            ->where(function ($q) {
                $q->where('product_suppliers.updated_at', '>=', now()->subDays(60))
                  ->orWhere('product_suppliers.created_at', '>=', now()->subDays(60));
            })
            ->where(function ($q) {
                $q->where('product_suppliers.unit_cost_usd', '>', 0)
                  ->orWhere('product_suppliers.unit_cost', '>', 0);
            })
            ->with([
                'product.laboratory:id,name',
                'supplier:id,name'
            ])
            ->select($selectColumns)
            ->leftJoin("products", "products.id", "=", "product_suppliers.product_id")
            ->leftJoin("laboratories", "laboratories.id", "=", "products.laboratory_id")
            ->leftJoin("suppliers", "suppliers.id", "=", "product_suppliers.supplier_id")
            ->where(function ($q) {
                $q->where('suppliers.is_active', true)
                  ->orWhereNull('suppliers.is_active');
            })
            ->where(function ($q) {
                $q->where('suppliers.type', 'drogueria')
                  ->orWhereNull('suppliers.type');
            })
            ->where('suppliers.type', '!=', 'externo')
            ->whereNull('suppliers.deleted_at')
            ->when($hasStock !== null, function ($query) use ($groupByColumns) {
                $query->leftJoin('product_lots', function ($join) {
                    $join->on('product_lots.product_id', '=', 'products.id')
                         ->where('product_lots.expiration_date', '>=', DB::raw('CURDATE()'))
                         ->where('product_lots.quantity', '>', 0);
                })
                ->groupBy($groupByColumns);
            })
            ->when(!empty($search), function ($query) use ($search, $isStrictSearch) {
                if ($isStrictSearch) {
                    $query->where(function ($q) use ($search) {
                        // Coincidencia estricta por palabra independiente compatible con MySQL 8+ / MariaDB
                        $escapedSearch = preg_quote($search, '/');
                        $q->whereRaw("product_suppliers.name REGEXP ?", ['(^|[[:space:][:punct:]])' . $escapedSearch . '([[:space:][:punct:]]|$)'])
                            ->orWhereRaw("product_suppliers.active_ingredient REGEXP ?", ['(^|[[:space:][:punct:]])' . $escapedSearch . '([[:space:][:punct:]]|$)'])
                            ->orWhereRaw("product_suppliers.laboratory REGEXP ?", ['(^|[[:space:][:punct:]])' . $escapedSearch . '([[:space:][:punct:]]|$)'])
                            ->orWhereRaw("laboratories.name REGEXP ?", ['(^|[[:space:][:punct:]])' . $escapedSearch . '([[:space:][:punct:]]|$)'])
                            ->orWhereRaw("suppliers.name REGEXP ?", ['(^|[[:space:][:punct:]])' . $escapedSearch . '([[:space:][:punct:]]|$)'])
                            ->orWhere('product_suppliers.barcode_match', '=', $search)
                            ->orWhere('product_suppliers.id', '=', $search)
                            ->orWhere('product_suppliers.product_id', '=', $search);
                    });
                } else {
                    $words = array_filter(explode(' ', $search));
                    foreach ($words as $word) {
                        $query->where(function ($wordQuery) use ($word) {
                            $wordQuery->where('product_suppliers.name', 'like', "%{$word}%")
                                ->orWhere('product_suppliers.active_ingredient', 'like', "%{$word}%")
                                ->orWhere('product_suppliers.laboratory', 'like', "%{$word}%")
                                ->orWhere('laboratories.name', 'like', "%{$word}%")
                                ->orWhere('suppliers.name', 'like', "%{$word}%")
                                ->orWhere('product_suppliers.barcode_match', 'like', "%{$word}%");
                        });
                    }
                }
            })
            ->when(!empty($originId), function ($query) use ($originId) {
                $query->where('products.origin_id', $originId);
            })
            ->when($supplierId, function ($query) use ($supplierId) {
                $query->where("product_suppliers.supplier_id", $supplierId);
            })
            ->when(!empty($request->query('laboratoryId')), function ($query) use ($request) {
                $labs = Arr::wrap($request->query('laboratoryId'));
                $query->whereIn("products.laboratory_id", $labs);
            })
            ->when(!empty($request->query('groupId')), function ($query) use ($request) {
                $groups = Arr::wrap($request->query('groupId'));
                $query->whereIn("products.group_id", $groups);
            })
            ->when($hasStock !== null, function ($query) use ($hasStock) {
                $query->havingRaw($hasStock ? "COALESCE(SUM(product_lots.quantity), 0) > 0" : "COALESCE(SUM(product_lots.quantity), 0) = 0");
            })
            ->when(filter_var($request->query('onlySavings', false), FILTER_VALIDATE_BOOLEAN), function ($query) use ($enableDiscounts) {
                $costExpr = $enableDiscounts
                    ? 'COALESCE(NULLIF(product_suppliers.unit_cost_usd_with_discount, 0), product_suppliers.unit_cost_usd)'
                    : 'product_suppliers.unit_cost_usd';
                $query->where('products.unit_cost', '>', 0)
                      ->whereRaw("{$costExpr} > 0 AND {$costExpr} < products.unit_cost");
            })
            ->when(filter_var($request->query('onlyWithCredit', false), FILTER_VALIDATE_BOOLEAN) && $hasCreditDaysColumn, function ($query) {
                $query->where('product_suppliers.credit_days', '>', 0);
            });

        // En Vista Maestra agrupar en SQL calculando el precio mínimo real del grupo (min_group_cost) para ordenar globalmente en todas las páginas
        $isPriceSort = in_array($sortBy, ['unit_cost', 'unit_cost_usd', 'final_cost_usd', 'unit_cost_bs', 'final_cost_bs'], true);

        if ($groupByProduct) {
            $activeCostSql = $enableDiscounts
                ? "CASE WHEN product_suppliers.unit_cost_usd_with_discount > 0 AND product_suppliers.unit_cost_usd_with_discount < product_suppliers.unit_cost_usd THEN product_suppliers.unit_cost_usd_with_discount WHEN product_suppliers.unit_cost_usd > 0 THEN product_suppliers.unit_cost_usd ELSE product_suppliers.unit_cost_usd_with_discount END"
                : "CASE WHEN product_suppliers.unit_cost_usd > 0 THEN product_suppliers.unit_cost_usd ELSE product_suppliers.unit_cost_usd_with_discount END";

            $dedupQuery = (clone $baseQuery)
                ->setEagerLoads([])
                ->reorder();
            $dedupQuery->getQuery()->columns = [
                DB::raw('MIN(product_suppliers.id) as rep_id'),
                DB::raw("MIN(CASE WHEN (products.unit_cost > 0 AND ({$activeCostSql}) < products.unit_cost * 0.15) THEN 999999 ELSE ({$activeCostSql}) END) as min_group_cost"),
            ];
            $dedupQuery->getQuery()->groups = null;
            $dedupQuery->groupByRaw("COALESCE(NULLIF(products.barcode, ''), NULLIF(product_suppliers.barcode_match, ''), CONCAT('ps_', product_suppliers.id))");

            $baseQuery->joinSub($dedupQuery, 'dedup_reps', function ($join) {
                $join->on('dedup_reps.rep_id', '=', 'product_suppliers.id');
            });

            if ($isPriceSort) {
                $sortColumn = $hasStock !== null
                    ? DB::raw('MIN(dedup_reps.min_group_cost)')
                    : 'dedup_reps.min_group_cost';
            }
        }

        $results = $baseQuery
            ->orderBy('product_suppliers.is_active', 'desc')
            ->orderBy($sortColumn, $sortOrder)
            ->paginate($perPage);

        $this->attachMasterComparatorContext($results, $groupByProduct, $enableDiscounts, $sortBy, $sortOrder);
        $this->attachProductPhotos($results);

        return $results;
    }

    /**
     * Adjunta stock propio, tránsito, stock consolidado, ofertas alternativas (anti-outliers) y señales 8s en batch.
     */
    private function attachMasterComparatorContext(
        $paginated,
        bool $groupByProduct = false,
        bool $enableDiscounts = false,
        string $sortBy = 'unit_cost_usd',
        string $sortOrder = 'asc'
    ): void
    {
        $collection = $paginated->getCollection();
        if ($collection->isEmpty()) {
            return;
        }

        $productIds = $collection->pluck('product_id')->filter()->unique()->values()->all();
        $barcodes = $collection->pluck('barcode')->filter()->unique()->values()->all();

        // 1. Stock propio en lotes vigentes
        $ownStocks = !empty($productIds)
            ? DB::table('product_lots')
                ->whereIn('product_id', $productIds)
                ->where('quantity', '>', 0)
                ->where(fn ($q) => $q->whereNull('expiration_date')->orWhere('expiration_date', '>=', DB::raw('CURDATE()')))
                ->groupBy('product_id')
                ->select('product_id', DB::raw('SUM(quantity) as total_qty'))
                ->pluck('total_qty', 'product_id')
            : collect();

        // 2. Unidades en tránsito (AutoOrders activas)
        $inTransit = !empty($productIds)
            ? DB::table('auto_order_details as d')
                ->join('auto_orders as o', 'o.id', '=', 'd.order_id')
                ->whereIn('d.product_id', $productIds)
                ->whereIn('o.status', [0, 1])
                ->where('d.status', 0)
                ->whereNull('d.deleted_at')
                ->whereNull('o.deleted_at')
                ->groupBy('d.product_id')
                ->select('d.product_id', DB::raw('SUM(d.quantity) as total_qty'))
                ->pluck('total_qty', 'd.product_id')
            : collect();

        // 3. Ofertas alternativas activas para estos códigos de barras
        $offersByBarcode = !empty($barcodes)
            ? ProductSupplier::query()
                ->with('supplier')
                ->whereIn('barcode_match', $barcodes)
                ->where('is_active', true)
                ->where('connection_date', '>=', now()->subDays(60))
                ->whereHas('supplier', fn ($q) => $q->where('is_active', true))
                ->orderByDesc('connection_date')
                ->get()
                ->groupBy('barcode_match')
            : collect();

        // 4. Señales rápidas de 8 semanas (si existe la tabla product_market_snapshots)
        $snapshotsByBarcode = collect();
        if (!empty($barcodes) && \Illuminate\Support\Facades\Schema::hasTable('product_market_snapshots')) {
            $snapshotsByBarcode = DB::table('product_market_snapshots')
                ->whereIn('barcode', $barcodes)
                ->orderByDesc('week_key')
                ->get()
                ->groupBy('barcode');
        }

        // 5. Demanda promedio, grupo y alerta de lotes propios por vencer (<= 120 días)
        $productMeta = !empty($productIds)
            ? DB::table('products')
                ->whereIn('id', $productIds)
                ->get(['id', 'sales_average', 'group_id'])
                ->keyBy('id')
            : collect();

        $expiringProductIds = !empty($productIds)
            ? DB::table('product_lots')
                ->whereIn('product_id', $productIds)
                ->where('quantity', '>', 0)
                ->whereNotNull('expiration_date')
                ->whereBetween('expiration_date', [now()->toDateString(), now()->addDays(120)->toDateString()])
                ->distinct()
                ->pluck('product_id')
                ->flip()
            : collect();

        foreach ($collection as $row) {
            $pid = $row->product_id;
            $bc = $row->barcode;
            $row->own_stock = $pid ? (int) ($ownStocks[$pid] ?? 0) : 0;
            $row->in_transit = $pid ? (int) ($inTransit[$pid] ?? 0) : 0;

            $meta = $pid ? $productMeta->get($pid) : null;
            $salesAvg = (float) ($meta->sales_average ?? 0);
            $row->sales_average = round($salesAvg, 2);
            $row->group_id = $meta->group_id ?? null;
            $row->has_expiring_lots = $pid ? $expiringProductIds->has($pid) : false;
            $row->coverage_days = $salesAvg > 0 ? (int) round($row->own_stock / ($salesAvg / 30)) : null;

            $refCost = (float) ($row->our_unit_cost_usd ?? 0);

            $rawAlts = ($bc && $offersByBarcode->has($bc))
                ? $offersByBarcode->get($bc)->unique('supplier_id')->map(function (ProductSupplier $o) use ($enableDiscounts, $row) {
                    $base = (float) ($o->unit_cost_usd ?? 0);
                    $disc = (float) ($o->unit_cost_usd_with_discount ?? 0);
                    $eff = ($disc > 0 && $disc < $base) ? $disc : ($base > 0 ? $base : $disc);
                    // Respetar el modo elegido en el comparador: Costo 1 (Full) vs Costo 2 (Desc.)
                    $activeCost = $enableDiscounts ? $eff : ($base > 0 ? $base : $eff);
                    return [
                        'id'                  => $o->id,
                        'name'                => $o->name ?: $row->name,
                        'laboratory_name'     => $o->laboratory ?: ($row->laboratory_name ?? 'N/A'),
                        'active_ingredient'   => $o->active_ingredient ?: ($row->active_ingredient ?? null),
                        'supplier_id'         => $o->supplier_id,
                        'supplier_name'       => $o->supplier?->name ?? 'Proveedor',
                        'supplier_logo'       => $o->supplier?->logo_url,
                        'unit_cost_usd'       => round($base, 2),
                        'effective_usd'       => round($eff, 2),
                        'active_cost_usd'     => round($activeCost, 2),
                        'discount_percentage' => round((float) ($o->discount_percentage ?? 0), 2),
                        'stock'               => (int) ($o->quantity ?? 0),
                        'credit_days'         => (int) ($o->credit_days ?? $o->supplier?->credit_days ?? 0),
                        'expiration'          => $o->expiration,
                    ];
                })->filter(fn ($a) => $a['active_cost_usd'] > 0)->values()
                : collect();

            if ($refCost <= 0 && $rawAlts->count() >= 2) {
                $sortedCosts = $rawAlts->pluck('active_cost_usd')->sort()->values();
                $refCost = (float) $sortedCosts[intdiv($sortedCosts->count(), 2)];
            }

            $altOffers = $rawAlts->map(function ($a) use ($refCost) {
                $a['is_outlier_price'] = $refCost > 0 && $a['active_cost_usd'] < ($refCost * 0.15);
                return $a;
            })->sortBy(fn ($a) => [$a['is_outlier_price'] ? 1 : 0, $a['active_cost_usd']])->values();

            $row->consolidated_stock = (int) $altOffers->sum('stock');
            $row->alternative_offers = $altOffers->all();

            // En Vista Maestra promover la oferta RNK-1 válida (no outlier) con el nombre real de ese proveedor
            $bestValid = $altOffers->first(fn ($a) => !$a['is_outlier_price']) ?? $altOffers->first();
            if ($groupByProduct && $bestValid) {
                $row->id = $bestValid['id'];
                $row->name = $bestValid['name'];
                $row->laboratory_name = $bestValid['laboratory_name'];
                $row->active_ingredient = $bestValid['active_ingredient'];
                $row->supplier_id = $bestValid['supplier_id'];
                $row->supplier_name = $bestValid['supplier_name'];
                $row->supplier_logo = $bestValid['supplier_logo'];
                $row->unit_cost_usd = $bestValid['unit_cost_usd'];
                $row->final_cost_usd = $bestValid['effective_usd'];
                $row->discount_percentage = $bestValid['discount_percentage'];
                $row->supplier_stock = $bestValid['stock'];
                $row->credit_days = $bestValid['credit_days'];
                $row->expiration = $bestValid['expiration'];
                $row->is_outlier_price = $bestValid['is_outlier_price'];
            } else {
                $rowEff = (float) ($enableDiscounts
                    ? (($row->final_cost_usd ?? 0) > 0 ? $row->final_cost_usd : ($row->unit_cost_usd ?? 0))
                    : (($row->unit_cost_usd ?? 0) > 0 ? $row->unit_cost_usd : ($row->final_cost_usd ?? 0)));
                $row->is_outlier_price = $refCost > 0 && $rowEff > 0 && $rowEff < ($refCost * 0.15);
            }

            // Señales rápidas de tendencia 8 semanas
            $signals = [];
            if ($bc && $snapshotsByBarcode->has($bc)) {
                $snaps = $snapshotsByBarcode->get($bc)->take(8)->reverse()->values();
                if ($snaps->count() >= 2) {
                    $first = $snaps->first();
                    $last = $snaps->last();
                    $minP = $snaps->min('min_usd');
                    if ((float) $last->min_usd <= (float) $minP) {
                        $signals[] = 'Mínimo 8s';
                    }
                    if ((float) $first->avg_usd > 0) {
                        $pct = (((float) $last->avg_usd - (float) $first->avg_usd) / (float) $first->avg_usd) * 100;
                        if ($pct <= -5) {
                            $signals[] = 'P. Baja';
                        } elseif ($pct >= 5) {
                            $signals[] = 'P. Alza';
                        }
                    }
                }
            }
            if ($row->consolidated_stock > 0 && $row->consolidated_stock <= 10) {
                $signals[] = 'Escasez';
            }
            $row->market_signals = $signals;
        }

        // Asegurar ordenamiento estricto por precio activo promovido cuando se ordena por precio
        if (in_array($sortBy, ['unit_cost', 'unit_cost_usd', 'final_cost_usd', 'unit_cost_bs', 'final_cost_bs'], true)) {
            $sorted = $collection->sortBy(function ($r) use ($enableDiscounts, $sortOrder) {
                $active = (float) ($enableDiscounts
                    ? (($r->final_cost_usd ?? 0) > 0 ? $r->final_cost_usd : ($r->unit_cost_usd ?? 0))
                    : (($r->unit_cost_usd ?? 0) > 0 ? $r->unit_cost_usd : ($r->final_cost_usd ?? 0)));
                $priceKey = $sortOrder === 'desc' ? -$active : $active;
                return [$r->is_outlier_price ? 1 : 0, $priceKey];
            })->values();
            $paginated->setCollection($sorted);
        }
    }

    /**
     * Adjunta photo_url a cada producto paginado buscando primero en el sistema local y luego en master_catalog.
     */
    private function attachProductPhotos($paginator): void
    {
        $collection = $paginator->getCollection();
        $barcodes = $collection->pluck('barcode')->filter(fn ($b) => is_string($b) && trim($b) !== '')->map(fn ($b) => trim($b))->unique()->values()->all();

        if (empty($barcodes)) {
            return;
        }

        $localPhotos = Product::query()
            ->select(['barcode', 'photo_url'])
            ->whereIn('barcode', $barcodes)
            ->whereNotNull('photo_url')
            ->where('photo_url', '!=', '')
            ->get()
            ->keyBy(fn ($p) => trim((string) $p->barcode));

        $masterProducts = collect();

        try {
            $masterSchema = \Illuminate\Support\Facades\Schema::connection('master_catalog');
            if ($masterSchema->hasTable('products')) {
                $masterBaseUrl = Supplier::resolveMasterAssetBaseUrl() ?: rtrim((string) config('app.url'), '/');
                $hasMasterLabs = $masterSchema->hasTable('laboratories') && $masterSchema->hasColumn('products', 'laboratory_id');
                $hasMasterActive = $masterSchema->hasColumn('products', 'active_ingredient');

                $masterQuery = \Illuminate\Support\Facades\DB::connection('master_catalog')
                    ->table('products')
                    ->whereIn('products.barcode', $barcodes);

                $selectCols = ['products.barcode', 'products.photo_url'];
                if ($hasMasterActive) {
                    $selectCols[] = 'products.active_ingredient as master_active_ingredient';
                }
                if ($hasMasterLabs) {
                    $masterQuery->leftJoin('laboratories as mlab', 'mlab.id', '=', 'products.laboratory_id');
                    $selectCols[] = 'mlab.name as master_laboratory_name';
                }

                $masterProducts = $masterQuery
                    ->select($selectCols)
                    ->get()
                    ->map(function ($p) use ($masterBaseUrl) {
                        $url = trim((string) ($p->photo_url ?? ''));
                        if ($url !== '' && !str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')) {
                            $cleanPath = ltrim($url, '/');
                            if (str_starts_with($cleanPath, 'storage/')) {
                                $cleanPath = substr($cleanPath, 8);
                            }
                            $url = $masterBaseUrl . '/storage/' . $cleanPath;
                        }
                        $p->photo_url = $url !== '' ? $url : null;
                        $p->master_active_ingredient = trim((string) ($p->master_active_ingredient ?? ''));
                        $p->master_laboratory_name = trim((string) ($p->master_laboratory_name ?? ''));

                        return $p;
                    })
                    ->keyBy(fn ($p) => trim((string) $p->barcode));
            }
        } catch (\Throwable) {
            // Ignorar si no existe conexión master_catalog
        }

        $isMissing = fn ($val) => $val === null || trim((string) $val) === '' || strtoupper(trim((string) $val)) === 'N/A';

        $collection->transform(function ($item) use ($localPhotos, $masterProducts, $isMissing) {
            $bc = trim((string) ($item->barcode ?? ''));
            $masterRow = $masterProducts->get($bc);

            // Conservar el nombre del proveedor; usar master_catalog como respaldo de foto, principio activo y laboratorio
            $item->photo_url = $localPhotos->get($bc)?->photo_url
                ?? $masterRow?->photo_url
                ?? null;

            $masterActive = $masterRow?->master_active_ingredient ?? '';
            $masterLab = $masterRow?->master_laboratory_name ?? '';

            if ($isMissing($item->active_ingredient ?? null) && $masterActive !== '') {
                $item->active_ingredient = $masterActive;
            }
            if ($isMissing($item->laboratory_name ?? null) && $masterLab !== '') {
                $item->laboratory_name = $masterLab;
            }

            // Aplicar también como respaldo en ofertas alternativas si la droguería no trajo principio activo o laboratorio
            if (!empty($item->alternative_offers) && is_array($item->alternative_offers) && ($masterActive !== '' || $masterLab !== '')) {
                $item->alternative_offers = array_map(function ($alt) use ($masterActive, $masterLab, $isMissing) {
                    if ($isMissing($alt['active_ingredient'] ?? null) && $masterActive !== '') {
                        $alt['active_ingredient'] = $masterActive;
                    }
                    if ($isMissing($alt['laboratory_name'] ?? null) && $masterLab !== '') {
                        $alt['laboratory_name'] = $masterLab;
                    }
                    return $alt;
                }, $item->alternative_offers);
            }

            return $item;
        });
    }

    public function getAvailableLaboratories()
    {
        $results = Laboratory::query()
            ->select(["id", "name"])
            ->orderBy("name", "asc")
            ->get();

        return $results;
    }

    /**
     * Obtiene los proveedores activos disponibles en el sistema.
     */
    public function getAvailableSuppliers(): Collection
    {
        return Supplier::query()
            ->where(function ($q) {
                $q->whereNull('is_deleted')
                  ->orWhere('is_deleted', false);
            })
            ->where(function ($q) {
                $q->where('is_active', true)
                  ->orWhereNull('is_active');
            })
            ->where(function ($q) {
                $q->where('type', 'drogueria')
                  ->orWhereNull('type');
            })
            ->where('type', '!=', 'externo')
            ->select(["id", "name", "rif", "type", "social_reason", "is_active"])
            ->orderBy("name", "asc")
            ->get();
    }

    public function addProductToOrder(\Illuminate\Http\Request $request)
    {
        $productId = $request->productId;
        $mainProductId = $request->main_product_id;
        if ($mainProductId === 'null' || $mainProductId === 'undefined' || !$mainProductId) {
            $mainProductId = null;
        }
        $quantity = $request->quantity;
        $discount = $request->boolean("discount");
        $product = ProductSupplier::find($productId);

        if (!$product) {
            return [
                'success' => false,
                'message' => 'Producto de proveedor no encontrado.',
            ];
        }

        if ($product->is_active === false) {
            return [
                'success' => false,
                'message' => 'Este producto se encuentra desactivado. Debe habilitarlo antes de añadirlo al pedido.',
            ];
        }

        $barcodeWarning = null;
        $mainProduct = $mainProductId ? Product::find($mainProductId) : null;
        // Si el producto principal no tiene barcode válido, ignorarlo en el asistente
        // hasta que el usuario le asigne uno manualmente (ignore_until = +1 año)
        if ($mainProduct && (empty($mainProduct->barcode) || strlen($mainProduct->barcode) < 6)) {
            if (empty($mainProduct->ignore_until) || \Carbon\Carbon::parse($mainProduct->ignore_until)->isPast()) {
                $mainProduct->update(['ignore_until' => now()->addDays(7)]);
            }
            $barcodeWarning = "Producto añadido al pedido. No se muestra en el asistente hasta que se le asigne un código de barras.";
        }

        if ($product && $mainProductId && $product->product_id != $mainProductId) {
            $product->update([
                'product_id' => $mainProductId
            ]);
        }

        $targetProductId = $mainProductId ?: ($product ? $product->product_id : null);

        $order = AutoOrder::where('supplier_id', $product->supplier_id)
            ->where('status', \App\Enums\AutoOrderStatus::PENDING)
            ->orderByDesc("created_at")
            ->first();

        $unitCost = $discount ? $product->unit_cost_usd_with_discount : $product->unit_cost_usd;
        $subtotal = $unitCost * $quantity;

        $detailPayload = [
            "product_id" => $mainProductId ?: ($product ? $product->product_id : null),
            "product_suppliers_id" => $productId,
            "quantity" => $quantity,
            "unit_cost" => $unitCost,
            "subtotal" => $subtotal
        ];


        if (isset($order)) {
            $existingDetail = $order->details()->where('product_suppliers_id', $productId)->first();
            if ($existingDetail) {
                $existingDetail->increment('quantity', $quantity);
                $existingDetail->increment('subtotal', $subtotal);
            } else {
                $order->details()->create($detailPayload);
                $order->increment("total_items", 1);
            }

            $order->increment("total_quantity", $quantity);
            $order->increment("total_amount", $subtotal);
        } else {
            // Calcular fecha de entrega tentativa basada en dispatch_days del proveedor
            $tentativeDate = null;
            $supplier = $product->supplier;
            $dispatchDays = $supplier->dispatch_days; // Ej: [1, 3, 5] o ["Monday", ...]
            
            if (!empty($dispatchDays) && is_array($dispatchDays)) {
                $today = now();
                $minDiff = 8; // Más de una semana
                foreach ($dispatchDays as $day) {
                    // Normalizar el día (pueden venir como nombres o números de ISO-8601 1=Mon, 7=Sun)
                    $targetDay = is_numeric($day) ? (int)$day : date('N', strtotime($day));
                    $currentDay = (int)$today->format('N');
                    
                    $diff = $targetDay - $currentDay;
                    if ($diff <= 0) $diff += 7; // Próxima semana
                    
                    if ($diff < $minDiff) {
                        $minDiff = $diff;
                    }
                }
                if ($minDiff < 8) {
                    $tentativeDate = $today->copy()->addDays($minDiff);
                }
            }

            $payload = [
                "supplier_id" => $product->supplier_id,
                "order_date" => now()->today(),
                "total_items" => 1,
                "total_quantity" => $quantity,
                "total_amount" => $subtotal,
                "tentative_delivery_date" => $tentativeDate,
            ];
            $order = AutoOrder::create($payload);
            $order->details()->create($detailPayload);
        }


        /*  if (isset($order)) {
              $order->details()->create([
                  "product_id" => $mainProduct->id,
                  "product_suppliers_id" => $productId,
                  "quantity" => $quantity,
                  "unit_cost" => $unitCost,
                  "subtotal" => $subtotal
              ]);

              $order->increment("total_items", 1);
              $order->increment("total_quantity", $quantity);
              $order->increment("total_amount", $subtotal);
          } else {
              $payload = [
                  "supplier_id" => $product->supplier_id,
                  "order_date" => now()->today(),
                  "total_items" => 1,
                  "total_quantity" => $quantity,
                  "total_amount" => $subtotal,
              ];
              $order = AutoOrder::create($payload);

              $order->details()->create([
                  "product_id" => $mainProduct->id,
                  "product_suppliers_id" => $productId,
                  "quantity" => $quantity,
                  "unit_cost" => $unitCost,
                  "subtotal" => $subtotal
              ]);
          }*/

        if ($mainProduct) {
            $updateData = ['is_ordered' => false];
            if (empty($product->barcode_match) || strlen(trim($product->barcode_match)) < 6) {
                $updateData['ignore_until'] = now()->addDays(7);
            }
            $mainProduct->update($updateData);
        }
        $product->decrement("quantity", $quantity);

        //return true;
        return [
            'success' => true,
            'warning' => $barcodeWarning
        ];


    }

    public function deleteProducts(Supplier $supplier)
    {
        // Eliminar físicamente los productos que no tienen órdenes activas/pendientes
        // y archivar los que aún son referenciados por órdenes no completadas.
        $baseQuery = ProductSupplier::where('supplier_id', $supplier->id);

        (clone $baseQuery)
            ->whereDoesntHave('autoOrderDetails')
            ->forceDelete();

        (clone $baseQuery)
            ->whereHas('autoOrderDetails')
            ->update([
                'is_active' => false,
                'deleted_at' => now(),
            ]);

        return response()->json(["status" => "ok"]);
    }

    public function getRecentConnectionStatusesForUser(int $userId, int $minutes = 15): Collection
    {
        // Limpiar registros huérfanos que lleven más de 10 minutos bloqueados en 'processing'
        SupplierConnectionStatus::where('status', 'processing')
            ->where('updated_at', '<', now()->subMinutes(10))
            ->update([
                'status' => 'failed',
                'message' => 'Tiempo de espera agotado o proceso en segundo plano interrumpido.',
            ]);

        return SupplierConnectionStatus::with('supplier')
            ->where('user_id', $userId)
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->latest('id')
            ->get();
    }



    public function storeConnection(array $data)
    {
        SupplierConnection::updateOrCreate(['supplier_id' => $data['supplier_id']], $data);
        return true;
    }

    public function getSupplierFirstConnection(Supplier $supplier)
    {
        return $supplier->connections()
            ->whereIn('type', ['file', 'email'])
            ->orderByRaw("CASE WHEN type = 'file' THEN 0 ELSE 1 END")
            ->first()
            ?? $supplier->connections()->where('type', 'NOT LIKE', '%bot%')->first();
    }

    /**
     * Obtiene el resumen estadístico de proveedores
     */
    public function getSupplierSummaryStats(): array
    {
        $isMaster = request()->header('X-Master-Catalog-Context') === '1' || request()->boolean('is_master');
        if ($isMaster) {
            $masterSuppliersQuery = Supplier::where(function ($q) {
                $q->where('type', '!=', 'externo')->orWhereNull('type');
            })->where(function ($q) {
                $q->where('type', 'drogueria')->orWhere('type', 'inventory')->orWhereNull('type');
            });
            $totalSuppliers = $masterSuppliersQuery->count();
            $masterSupplierIds = $masterSuppliersQuery->pluck('id');
            $connections = SupplierConnection::whereIn('supplier_id', $masterSupplierIds)
                ->where('type', 'NOT LIKE', '%bot%')
                ->get();
            $withExcel = $connections->filter(fn($c) => in_array($c->type, ['file', 'email']) && !empty($c->structure))->pluck('supplier_id')->unique()->count();
            $withApiOrFtp = $connections->filter(fn($c) => in_array($c->type, ['ftp', 'sftp', 'api', 'http']))->pluck('supplier_id')->unique()->count();
            $withoutStructure = max(0, $totalSuppliers - $connections->filter(fn($c) => !empty($c->structure) || in_array($c->type, ['ftp', 'api', 'http']))->pluck('supplier_id')->unique()->count());

            $allMasterSuppliers = $masterSuppliersQuery->get(['id', 'business_types']);
            $pharmacyCount = 0;
            $restaurantCount = 0;
            $minimarketCount = 0;
            foreach ($allMasterSuppliers as $sup) {
                $bts = is_string($sup->business_types) ? json_decode($sup->business_types, true) : ($sup->business_types ?? []);
                if (empty($bts) || in_array('pharmacy', (array) $bts)) {
                    $pharmacyCount++;
                }
                if (in_array('restaurant', (array) $bts)) {
                    $restaurantCount++;
                }
                if (in_array('minimarket', (array) $bts)) {
                    $minimarketCount++;
                }
            }

            return [
                'is_master' => true,
                'total_suppliers' => $totalSuppliers,
                'with_excel_count' => $withExcel,
                'with_direct_conn_count' => $withApiOrFtp,
                'pending_mapping_count' => $withoutStructure,
                'total_debt' => 0,
                'active_suppliers_count' => $totalSuppliers,
                'connection_success_rate' => 100,
                'business_type_counts' => [
                    'all' => $totalSuppliers,
                    'pharmacy' => $pharmacyCount,
                    'restaurant' => $restaurantCount,
                    'minimarket' => $minimarketCount,
                ],
            ];
        }

        // 1. Deuda Total y Vencida (Facturas que salen exactamente en la vista Por Pagar)
        $pendingPaymentsService = app(\App\Services\PendingPayments\PendingPaymentsService::class);
        $pendingInvoices = $pendingPaymentsService->getPendingInvoices();
        $totalDebt = (float) $pendingInvoices->sum('total_usd');
        $debtSuppliersCount = $pendingInvoices->pluck('supplier_id')->filter()->unique()->count();
        $today = \Carbon\Carbon::today();
        $overdueDebt = (float) $pendingInvoices->filter(function ($inv) use ($today) {
            $due = $inv->payment_date ?? $inv->exp_date;
            return !empty($due) && \Carbon\Carbon::parse($due)->lt($today);
        })->sum('total_usd');

        // 2. Proveedores Activos y Catálogos al Día (24h)
        $activeSuppliersCount = Supplier::count();
        $commercialSuppliersCount = Supplier::where(function ($q) {
            $q->where('type', '!=', 'externo')->orWhereNull('type');
        })->count();

        $last24Hours = now()->subDay();
        $totalConnections = SupplierConnectionStatus::where('created_at', '>=', $last24Hours)->count();
        $successfulConnections = SupplierConnectionStatus::where('created_at', '>=', $last24Hours)
            ->where('status', 'completed')
            ->count();

        $connectionSuccessRate = $totalConnections > 0
            ? round(($successfulConnections / $totalConnections) * 100, 1)
            : 100;

        $syncedTodayCount = SupplierConnection::where('type', 'NOT LIKE', '%bot%')
            ->where('last_connection', '>=', $last24Hours)
            ->distinct('supplier_id')
            ->count('supplier_id');

        $failedConnections24h = SupplierConnectionStatus::where('created_at', '>=', $last24Hours)
            ->where('status', 'failed')
            ->distinct('supplier_id')
            ->count('supplier_id');

        // 3. Calificación Promedio SRM (90 días)
        $scoreStats = DB::table('suppliers')
            ->join('supplier_scores', 'supplier_scores.supplier_id', '=', 'suppliers.id')
            ->whereNull('suppliers.deleted_at')
            ->where(function ($q) {
                $q->where('suppliers.type', '!=', 'externo')->orWhereNull('suppliers.type');
            })
            ->whereRaw('supplier_scores.id = (SELECT MAX(ss2.id) FROM supplier_scores ss2 WHERE ss2.supplier_id = suppliers.id)')
            ->selectRaw('AVG(supplier_scores.score) as avg_score, SUM(CASE WHEN supplier_scores.score < 60 THEN 1 ELSE 0 END) as low_score_count, SUM(CASE WHEN supplier_scores.score >= 60 THEN 1 ELSE 0 END) as optimal_score_count, COUNT(*) as scored_count')
            ->first();

        $avgScore = ($scoreStats && (int) $scoreStats->scored_count > 0)
            ? round((float) $scoreStats->avg_score, 1)
            : null;
        $lowScoreCount = (int) ($scoreStats->low_score_count ?? 0);
        $optimalScoreCount = (int) ($scoreStats->optimal_score_count ?? 0);

        // 4. SKUs Únicos Ofertados en Catálogos (sin duplicar por código de barras)
        $uniqueSkusCount = 0;
        if (\Illuminate\Support\Facades\Schema::hasTable('product_suppliers')) {
            $uniqueSkusCount = (int) DB::table('product_suppliers as ps')
                ->join('suppliers as s', 'ps.supplier_id', '=', 's.id')
                ->leftJoin('products as p', 'ps.product_id', '=', 'p.id')
                ->whereNull('ps.deleted_at')
                ->whereNull('s.deleted_at')
                ->where(function ($q) {
                    $q->where('s.type', '!=', 'externo')->orWhereNull('s.type');
                })
                ->selectRaw("COUNT(DISTINCT COALESCE(NULLIF(TRIM(ps.barcode_match), ''), NULLIF(TRIM(p.barcode), ''), CONCAT('ps_', ps.id))) as unique_skus")
                ->value('unique_skus');
        }

        return [
            'total_debt' => $totalDebt,
            'overdue_debt' => $overdueDebt,
            'debt_suppliers_count' => $debtSuppliersCount,
            'active_suppliers_count' => $activeSuppliersCount,
            'commercial_suppliers_count' => $commercialSuppliersCount,
            'synced_today_count' => $syncedTodayCount,
            'failed_connections_24h' => $failedConnections24h,
            'connection_success_rate' => $connectionSuccessRate,
            'successful_connections' => $successfulConnections,
            'total_connections_24h' => $totalConnections,
            'avg_score' => $avgScore,
            'low_score_count' => $lowScoreCount,
            'optimal_score_count' => $optimalScoreCount,
            'unique_skus_count' => $uniqueSkusCount,
        ];
    }

    /**
     * Obtiene los proveedores desactivados.
     */
    public function getDisabledSuppliers(Request $request)
    {
        $search = trim($request->query('search', ''));

        return Supplier::query()
            ->where('is_active', false)
            ->where(function ($q) {
                $q->where('type', 'drogueria')
                  ->orWhereNull('type');
            })
            ->when(!empty($search), function ($q) use ($search) {
                $q->where(function ($sq) use ($search) {
                    $sq->where('name', 'like', "%{$search}%")
                      ->orWhere('id', 'like', "%{$search}%");
                });
            })
            ->with(['connections:id,supplier_id,type,last_connection'])
            ->orderBy('name', 'asc')
            ->get();
    }

    /**
     * Sanitiza y normaliza cualquier formato de fecha a YYYY-MM-DD.
     */
    private function sanitizeDate(?string $date): ?string
    {
        if (empty($date) || trim($date) === '' || in_array(trim($date), ['0000-00-00', '00/00/0000', 'N/A', 'null'])) {
            return null;
        }

        $date = trim($date);

        // Si ya viene en formato YYYY-MM-DD
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $date)) {
            return substr($date, 0, 10);
        }

        // Si viene en formato DD/MM/YYYY o DD-MM-YYYY
        if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})/', $date, $matches)) {
            return sprintf('%04d-%02d-%02d', (int)$matches[3], (int)$matches[2], (int)$matches[1]);
        }

        // Si viene en formato YYYY/MM/DD
        if (preg_match('/^(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2})/', $date, $matches)) {
            return sprintf('%04d-%02d-%02d', (int)$matches[1], (int)$matches[2], (int)$matches[3]);
        }

        try {
            return \Carbon\Carbon::parse($date)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Buscar proveedor local o en el catálogo maestro por RIF.
     */
    public function lookupByRif(string $rif): array
    {
        $rif = trim($rif);
        if (empty($rif)) {
            return [
                'exists_locally'  => false,
                'found_in_master' => false,
                'supplier'        => null,
            ];
        }

        $cleanRif = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $rif));

        // 1. Buscar en la base de datos local del tenant
        $local = Supplier::where(function ($q) use ($rif, $cleanRif) {
            $q->where('rif', $rif)
              ->orWhereRaw("UPPER(REPLACE(REPLACE(REPLACE(rif, '-', ''), ' ', ''), '.', '')) = ?", [$cleanRif]);
        })->first();

        if ($local) {
            return [
                'exists_locally'  => true,
                'found_in_master' => false,
                'supplier'        => [
                    'id'            => $local->id,
                    'name'          => $local->name,
                    'logo_url'      => $local->logo_url,
                    'rif'           => $local->rif,
                    'social_reason' => $local->social_reason,
                    'address'       => $local->address,
                    'sales_phone'   => $local->sales_phone,
                    'collections_phone' => $local->collections_phone,
                    'payment_email' => $local->payment_email,
                    'credit_days'   => $local->credit_days,
                    'is_indexed'    => (bool) $local->is_indexed,
                    'type'          => $local->type instanceof \App\Enums\SupplierType ? $local->type->value : $local->type,
                ],
            ];
        }

        // 2. Buscar en el Catálogo Maestro
        try {
            $masterClient = app(\App\Services\Catalog\MasterCatalogClientService::class);
            $masterSup = $masterClient->findMasterSupplierByRif($rif);
            if ($masterSup) {
                return [
                    'exists_locally'  => false,
                    'found_in_master' => true,
                    'supplier'        => [
                        'id'            => (int) $masterSup['id'],
                        'master_id'     => (int) $masterSup['id'],
                        'name'          => $masterSup['name'] ?? null,
                        'logo_url'      => $masterSup['logo_url'] ?? null,
                        'rif'           => $masterSup['rif'] ?? $rif,
                        'social_reason' => $masterSup['social_reason'] ?? $masterSup['name'] ?? null,
                        'address'       => $masterSup['address'] ?? null,
                        'sales_phone'   => $masterSup['sales_phone'] ?? null,
                        'collections_phone' => $masterSup['collections_phone'] ?? null,
                        'payment_email' => $masterSup['payment_email'] ?? null,
                        'credit_days'   => isset($masterSup['credit_days']) ? (int) $masterSup['credit_days'] : 0,
                        'is_indexed'    => (bool) ($masterSup['is_indexed'] ?? false),
                        'is_fiscal'     => isset($masterSup['is_fiscal']) ? (bool) $masterSup['is_fiscal'] : true,
                        'type'          => $masterSup['type'] ?? 'drogueria',
                        'business_types' => $masterSup['business_types'] ?? [],
                    ],
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('Error en lookupByRif consultando Master Catalog: ' . $e->getMessage());
        }

        return [
            'exists_locally'  => false,
            'found_in_master' => false,
            'supplier'        => null,
        ];
    }

    /**
     * Adjunta en lote logotipo oficial y tipos de conexión habilitados desde tovaerp_master
     * evitando consultas N+1 durante el listado paginado de proveedores.
     *
     * @param iterable<int, Supplier> $suppliers
     */
    public function attachMasterMetadata(iterable $suppliers): void
    {
        $isMaster = request()->header('X-Master-Catalog-Context') === '1' || request()->boolean('is_master');
        $items = collect($suppliers)->values();
        if ($isMaster || $items->isEmpty()) {
            return;
        }

        $ids = $items->pluck('id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();

        // Adjuntar conteos operativos por lote (OC enviadas y facturas impagas/vencidas) sin N+1
        if (!empty($ids)) {
            try {
                $today = \Carbon\Carbon::today()->toDateString();
                $orderStats = [];
                if (\Illuminate\Support\Facades\Schema::hasTable('auto_orders')) {
                    $orderStats = DB::table('auto_orders')
                        ->whereIn('supplier_id', $ids)
                        ->where('status', \App\Enums\AutoOrderStatus::SENT->value)
                        ->groupBy('supplier_id')
                        ->selectRaw('supplier_id, COUNT(*) as total, MIN(COALESCE(tentative_delivery_date, sent_at, order_date)) as next_date')
                        ->get()
                        ->keyBy('supplier_id');
                }

                $invoiceCounts = [];
                if (\Illuminate\Support\Facades\Schema::hasTable('invoices')) {
                    $currentYearStart = \Carbon\Carbon::now()->startOfYear()->toDateString();
                    $hasDeletedAt = \Illuminate\Support\Facades\Schema::hasColumn('invoices', 'deleted_at');
                    $hasExpDate = \Illuminate\Support\Facades\Schema::hasColumn('invoices', 'exp_date');
                    $dueExpr = $hasExpDate ? 'COALESCE(payment_date, exp_date)' : 'payment_date';

                    $invoiceQuery = DB::table('invoices')
                        ->whereIn('supplier_id', $ids)
                        ->where(function ($q) {
                            $q->whereNull('status_payment')->orWhere('status_payment', '!=', 1);
                        })
                        ->whereDate('payment_date', '>=', $currentYearStart);

                    if ($hasDeletedAt) {
                        $invoiceQuery->whereNull('deleted_at');
                    }

                    $invoiceCounts = $invoiceQuery
                        ->groupBy('supplier_id')
                        ->selectRaw(
                            "supplier_id, COUNT(*) as unpaid_count, SUM(CASE WHEN {$dueExpr} < ? THEN 1 ELSE 0 END) as overdue_count, SUM(CASE WHEN {$dueExpr} < ? THEN COALESCE(total_usd, 0) ELSE 0 END) as overdue_debt",
                            [$today, $today]
                        )
                        ->get()
                        ->keyBy('supplier_id');
                }

                foreach ($items as $sup) {
                    $orderRow = $orderStats[$sup->id] ?? null;
                    $sup->sent_orders_count = (int) ($orderRow->total ?? 0);
                    $sup->pending_orders_count = $sup->sent_orders_count;
                    if (!empty($orderRow?->next_date)) {
                        $nextDate = \Carbon\Carbon::parse($orderRow->next_date);
                        $sup->sent_order_date = $nextDate->format('d/m');
                        $sup->is_order_overdue = $nextDate->lt(\Carbon\Carbon::today());
                    } else {
                        $sup->sent_order_date = null;
                        $sup->is_order_overdue = false;
                    }

                    $invRow = $invoiceCounts[$sup->id] ?? null;
                    $sup->unpaid_invoices_count = (int) ($invRow->unpaid_count ?? 0);
                    $sup->overdue_invoices_count = (int) ($invRow->overdue_count ?? 0);
                    $sup->overdue_debt = (float) ($invRow->overdue_debt ?? 0);
                }
            } catch (\Throwable $e) {
                Log::warning("Error adjuntando conteos operativos en proveedores: " . $e->getMessage());
            }
        }

        try {
            $masterConn = 'master_catalog';
            if (!\Illuminate\Support\Facades\Schema::connection($masterConn)->hasTable('suppliers')) {
                return;
            }

            $cleanRifs = $items->map(function ($sup) {
                return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim((string) ($sup->rif ?? ''))));
            })->filter()->unique()->values()->all();

            $masterCols = array_flip(\Illuminate\Support\Facades\Schema::connection($masterConn)->getColumnListing('suppliers'));
            $hasLogoCol = isset($masterCols['logo_url']);
            $masterFieldCandidates = ['name', 'rif', 'social_reason', 'address'];
            $selectCols = ['id', 'rif'];
            if ($hasLogoCol) {
                $selectCols[] = 'logo_url';
            }
            foreach ($masterFieldCandidates as $col) {
                if (isset($masterCols[$col]) && !in_array($col, $selectCols, true)) {
                    $selectCols[] = $col;
                }
            }

            $masterSups = DB::connection($masterConn)->table('suppliers')
                ->select($selectCols)
                ->where(function ($q) use ($ids, $cleanRifs) {
                    if (!empty($ids)) {
                        $q->whereIn('id', $ids);
                    }
                    if (!empty($cleanRifs)) {
                        $placeholders = implode(',', array_fill(0, count($cleanRifs), '?'));
                        $q->orWhereRaw(
                            "UPPER(REPLACE(REPLACE(REPLACE(rif, '-', ''), ' ', ''), '.', '')) IN ({$placeholders})",
                            $cleanRifs
                        );
                    }
                })
                ->get();

            $byId = $masterSups->keyBy('id');
            $byCleanRif = [];
            foreach ($masterSups as $m) {
                $k = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim((string) ($m->rif ?? ''))));
                if ($k !== '') {
                    $byCleanRif[$k] = $m;
                }
            }

            $masterIds = $masterSups->pluck('id')->filter()->unique()->values()->all();
            $connsByMasterId = collect();
            if (!empty($masterIds) && \Illuminate\Support\Facades\Schema::connection($masterConn)->hasTable('supplier_connections')) {
                $connsByMasterId = DB::connection($masterConn)->table('supplier_connections')
                    ->whereIn('supplier_id', $masterIds)
                    ->where('type', 'NOT LIKE', '%bot%')
                    ->select(['supplier_id', 'type'])
                    ->get()
                    ->groupBy('supplier_id');
            }

            $assignAttr = static function (object $target, string $key, mixed $value): void {
                if (method_exists($target, 'setAttribute')) {
                    $target->setAttribute($key, $value);
                } else {
                    $target->{$key} = $value;
                }
            };

            foreach ($items as $sup) {
                $supType = $sup->type instanceof \App\Enums\SupplierType
                    ? $sup->type->value
                    : (string) ($sup->type ?? 'drogueria');

                if ($supType === 'externo') {
                    $assignAttr($sup, 'master_locked_fields', []);
                    continue;
                }

                $k = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim((string) ($sup->rif ?? ''))));
                $m = ($k !== '' && isset($byCleanRif[$k])) ? $byCleanRif[$k] : $byId->get($sup->id);
                if (!$m) {
                    $assignAttr($sup, 'master_locked_fields', []);
                    continue;
                }

                // Determinar qué campos oficiales ya están definidos en el Master y sincronizar diferencias locales
                $lockedFields = [];
                $localUpdates = [];
                foreach ($masterFieldCandidates as $field) {
                    if (isset($masterCols[$field]) && trim((string) ($m->$field ?? '')) !== '') {
                        $lockedFields[] = $field;
                        $masterVal = (string) $m->$field;
                        $localVal = (string) ($sup->$field ?? '');
                        if ($masterVal !== $localVal) {
                            $assignAttr($sup, $field, $masterVal);
                            $localUpdates[$field] = $masterVal;
                        }
                    }
                }
                $assignAttr($sup, 'master_locked_fields', $lockedFields);

                if ($hasLogoCol && !empty($m->logo_url)) {
                    $assignAttr($sup, 'master_logo_url', $m->logo_url);
                    if ((string) ($sup->logo_url ?? '') !== (string) $m->logo_url) {
                        $assignAttr($sup, 'logo_url', $m->logo_url);
                        $localUpdates['logo_url'] = $m->logo_url;
                    }
                }

                if (!empty($localUpdates) && !empty($sup->id)) {
                    try {
                        $localUpdates['updated_at'] = now();
                        DB::table('suppliers')->where('id', $sup->id)->update($localUpdates);
                    } catch (\Throwable $e) {
                        Log::warning("No se pudo sincronizar campos Master en proveedor local #{$sup->id}: " . $e->getMessage());
                    }
                }

                $allowed = $connsByMasterId->get($m->id, collect())
                    ->pluck('type')
                    ->map(fn ($t) => strtolower(trim((string) $t)))
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                if (!empty($allowed)) {
                    $assignAttr($sup, 'master_allowed_connection_types', $allowed);
                }
            }
        } catch (\Throwable $e) {
            Log::debug('No se pudo adjuntar metadata del Master en listado de proveedores: ' . $e->getMessage());
        }
    }

    /**
     * Obtiene los canales de conexión permitidos y plantillas técnicas oficiales desde tovaerp_master
     * para un proveedor dado (nunca expone credenciales privadas de terceros).
     *
     * @return array{is_master: bool, master_supplier_id: int|null, allowed_types: array<int, string>, master_templates: array<string, array<string, mixed>>}
     */
    public function getMasterConnectionGovernance(Supplier $supplier): array
    {
        $isMaster = request()->header('X-Master-Catalog-Context') === '1' || request()->boolean('is_master');
        $defaultAllTypes = ['api', 'ftp', 'sftp', 'file'];

        $typeVal = $supplier->type instanceof \App\Enums\SupplierType
            ? $supplier->type->value
            : (string) ($supplier->type ?? 'drogueria');

        if ($typeVal === 'externo') {
            return [
                'is_master' => $isMaster,
                'master_supplier_id' => null,
                'allowed_types' => [],
                'master_templates' => [],
            ];
        }

        if ($isMaster) {
            return [
                'is_master' => true,
                'master_supplier_id' => (int) $supplier->id,
                'allowed_types' => $defaultAllTypes,
                'master_templates' => [],
            ];
        }

        try {
            $masterConn = 'master_catalog';
            if (
                !\Illuminate\Support\Facades\Schema::connection($masterConn)->hasTable('suppliers')
                || !\Illuminate\Support\Facades\Schema::connection($masterConn)->hasTable('supplier_connections')
            ) {
                return [
                    'is_master' => false,
                    'master_supplier_id' => null,
                    'allowed_types' => ['file'],
                    'master_templates' => [],
                ];
            }

            $cleanRif = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim((string) ($supplier->rif ?? ''))));
            $masterSup = DB::connection($masterConn)->table('suppliers')
                ->where(function ($q) use ($supplier, $cleanRif) {
                    $q->where('id', $supplier->id);
                    if ($cleanRif !== '') {
                        $q->orWhereRaw("UPPER(REPLACE(REPLACE(REPLACE(rif, '-', ''), ' ', ''), '.', '')) = ?", [$cleanRif]);
                    }
                })
                ->first(['id', 'name']);

            if (!$masterSup) {
                return [
                    'is_master' => false,
                    'master_supplier_id' => null,
                    'allowed_types' => ['file'],
                    'master_templates' => [],
                ];
            }

            $masterConns = DB::connection($masterConn)->table('supplier_connections')
                ->where('supplier_id', $masterSup->id)
                ->where('type', 'NOT LIKE', '%bot%')
                ->get();

            if ($masterConns->isEmpty()) {
                return [
                    'is_master' => false,
                    'master_supplier_id' => (int) $masterSup->id,
                    'allowed_types' => ['file'],
                    'master_templates' => [],
                ];
            }

            $allowedTypes = [];
            $templates = [];

            foreach ($masterConns as $conn) {
                $t = strtolower(trim((string) ($conn->type ?? 'file')));
                if ($t === '' || str_contains($t, 'bot')) {
                    continue;
                }
                if (!in_array($t, $allowedTypes, true)) {
                    $allowedTypes[] = $t;
                }

                $templates[$t] = [
                    'type'                => $t,
                    'host'                => $conn->host,
                    'port'                => $conn->port,
                    'path'                => $conn->path,
                    'invoice_path'        => $conn->invoice_path,
                    'pasv'                => (bool) ($conn->pasv ?? true),
                    'has_header'          => (bool) ($conn->has_header ?? false),
                    'has_structure'       => !empty($conn->structure),
                    'credit_days_cod_col' => $conn->credit_days_cod_col ?? null,
                    'credit_days_col'     => $conn->credit_days_col ?? null,
                ];
            }

            if (empty($allowedTypes)) {
                $allowedTypes = ['file'];
            }

            return [
                'is_master' => false,
                'master_supplier_id' => (int) $masterSup->id,
                'allowed_types' => $allowedTypes,
                'master_templates' => $templates,
            ];
        } catch (\Throwable $e) {
            Log::warning("Error consultando gobernanza de conexiones en Master para proveedor #{$supplier->id}: " . $e->getMessage());
            return [
                'is_master' => false,
                'master_supplier_id' => null,
                'allowed_types' => ['file'],
                'master_templates' => [],
            ];
        }
    }
}

