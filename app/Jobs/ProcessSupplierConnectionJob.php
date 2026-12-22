<?php

namespace App\Jobs;

use App\Models\Supplier;
use App\Models\SupplierConnectionStatus;
use App\Services\Suppliers\SupplierConnectionService;
use App\Services\Suppliers\SupplierQueryService;
use App\Exports\SupplierImport;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class ProcessSupplierConnectionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public Supplier $supplier,
        public ?int $userId,
        public string|array|null $filePath = null,
        public array $columnMap = [],
        public ?float $exchangeRate = null,
        public ?int $statusId = null,
        public bool $preserveExistingProducts = false,
        public ?string $catalogFormat = null,
    ) {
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
     * Execute the job.
     */
    public function handle(SupplierConnectionService $connectionService, SupplierQueryService $queryService): void
    {
        @ignore_user_abort(true);
        @set_time_limit(0);

        // Log INMEDIATO al inicio del Job
        $hasFiles = !empty($this->filePath);
        $tipo = $hasFiles ? 'EXCEL' : 'FTP/API';
        $logMessage = "[" . date('Y-m-d H:i:s') . "] 🔧 [JOB] INICIO handle() - Tipo: {$tipo}\n";
        $logMessage .= "[" . date('Y-m-d H:i:s') . "] 📦 Supplier ID: {$this->supplier->id}, Name: {$this->supplier->name}\n";
        $logMessage .= "[" . date('Y-m-d H:i:s') . "] 👤 User ID: " . ($this->userId ?? 'NULL') . "\n";
        $logMessage .= "[" . date('Y-m-d H:i:s') . "] 📁 File Path: " . json_encode($this->filePath) . "\n";
        $logMessage .= "[" . date('Y-m-d H:i:s') . "] 🗺️ Column Map: " . json_encode($this->columnMap) . "\n";
        $this->writeDebugLog($logMessage);
        Log::info("🔧 [JOB] INICIO handle()", [
            'supplier_id' => $this->supplier->id,
            'supplier_name' => $this->supplier->name,
            'tipo' => $tipo,
            'file_path' => $this->filePath
        ]);
        
        $validUserId = $this->userId;
        if (!$validUserId || !\App\Models\User::where('id', $validUserId)->exists()) {
            $validUserId = \App\Models\User::first()?->id;
        }

        if ($this->supplier->is_active === false) {
            Log::info("ProcessSupplierConnectionJob: El proveedor {$this->supplier->id} ({$this->supplier->name}) está inactivo. Omitiendo.");
            if ($this->statusId) {
                SupplierConnectionStatus::where('id', $this->statusId)->update([
                    'status' => 'failed',
                    'message' => 'El proveedor se encuentra desactivado.',
                ]);
            }
            return;
        }

        if ($this->supplier->type && $this->supplier->type !== \App\Enums\SupplierType::DROGUERIA && $this->supplier->type !== 'drogueria') {
            Log::info("ProcessSupplierConnectionJob: El proveedor {$this->supplier->id} ({$this->supplier->name}) no es de tipo mercancía/droguería. Omitiendo.");
            if ($this->statusId) {
                SupplierConnectionStatus::where('id', $this->statusId)->update([
                    'status' => 'failed',
                    'message' => 'El proveedor no es de tipo mercancía/droguería.',
                ]);
            }
            return;
        }

        $supplierConnection = $hasFiles
            ? ($this->supplier->connections()
                ->whereIn('type', ['file', 'email'])
                ->orderByRaw("CASE WHEN type = 'file' THEN 0 ELSE 1 END")
                ->first() ?? $this->supplier->getPriorityConnection())
            : $this->supplier->getPriorityConnection();
        if ($supplierConnection && !$hasFiles) {
            app(\App\Services\Suppliers\SupplierConnectionService::class)->resolveEffectiveConnection($supplierConnection);
        }
        $status = $this->statusId ? SupplierConnectionStatus::find($this->statusId) : null;
        if (!$status) {
            $status = SupplierConnectionStatus::create([
                "supplier_id" => $this->supplier->id,
                "user_id" => $validUserId,
                "method" => $supplierConnection?->type ?? 'api',
                "status" => "processing",
            ]);
        }
        
        $logMessage = "[" . date('Y-m-d H:i:s') . "] ✅ [JOB] Status activo - ID: {$status->id}, Status: processing\n";
        $this->writeDebugLog($logMessage);

        if (is_null($supplierConnection) && !$hasFiles) {
            $status->update([
                "status" => "failed",
                "message" => "Este proveedor no posee una conexión registrada",
            ]);
            return;
        }

        $structure = $supplierConnection->structure ?? null;

        try {
            $results = [];
            $incomingFormats = [];

            if ($hasFiles) {
                // Solo actualizar la estructura principal por defecto si no existen múltiples formatos configurados
                $hasMultipleFormats = !empty($supplierConnection?->secondary_structure) || !empty($supplierConnection?->tertiary_structure);
                if ((!$supplierConnection || $structure !== $this->columnMap) && !$hasMultipleFormats) {
                    $data = [
                        'supplier_id' => $this->supplier->id,
                        'type' => $supplierConnection->type ?? 'file',
                        'host' => $supplierConnection->host ?? "{$this->supplier->name} (Excel)",
                        'pasv' => $supplierConnection->pasv ?? 0,
                        'has_header' => $supplierConnection->has_header ?? 0,
                        'last_connection' => now()->format('Y-m-d'),
                        'structure' => $this->columnMap
                    ];
                    $queryService->storeConnection($data);
                    $supplierConnection = \App\Models\SupplierConnection::where('supplier_id', $this->supplier->id)->first();
                }

                $fileItems = [];
                if (is_array($this->filePath)) {
                    if (!empty($this->filePath) && isset($this->filePath[0]) && is_array($this->filePath[0])) {
                        $fileItems = $this->filePath;
                    } else {
                        foreach ($this->filePath as $singlePath) {
                            $fileItems[] = [
                                'path' => $singlePath,
                                'column_map' => $this->columnMap
                            ];
                        }
                    }
                } elseif (!empty($this->filePath)) {
                    $fileItems[] = [
                        'path' => $this->filePath,
                        'column_map' => $this->columnMap
                    ];
                }

                $allProducts = [];

                foreach ($fileItems as $item) {
                    $singlePath = $item['path'] ?? null;
                    $map = (!empty($item['column_map']) && is_array($item['column_map'])) ? $item['column_map'] : $this->columnMap;
                    $itemFormat = $item['format_type'] ?? $this->catalogFormat ?? 'primary';

                    if (empty($singlePath)) {
                        continue;
                    }

                    if (!Storage::disk('local')->exists($singlePath)) {
                        Log::warning("Archivo subido no encontrado: {$singlePath}");
                        continue;
                    }

                    $absolutePath = Storage::disk('local')->path($singlePath);

                    $import = new SupplierImport(
                        supplierId: (int) $this->supplier->id,
                        startRow: (int) ($map["start_row"] ?? 1),
                        codSupplierCol: $map["cod_supplier"] ?? null,
                        nameCol: $map["name"] ?? 'B',
                        barcodeCol: $map["barcode_match"] ?? null,
                        qtyCol: $map["quantity"] ?? null,
                        costBsCol: $map["unit_cost"] ?? null,
                        costUsdCol: $map["unit_cost_usd"] ?? null,
                        activeIngredientCol: $map["active_ingredient"] ?? null,
                        expirationCol: $map["expiration"] ?? null,
                        laboratoryCol: $map["laboratory"] ?? null,
                        creditDaysCol: $map["credit_days"] ?? null,
                        currencyCol: $this->exchangeRate ?? ($map["currency"] ?? null),
                        defaultCreditDays: isset($map["fixed_credit_days"]) && $map["fixed_credit_days"] !== ''
                            ? (int) $map["fixed_credit_days"]
                            : ($this->supplier->credit_days !== null ? (int) $this->supplier->credit_days : null),
                        cost2Col: !empty($map["unit_cost_usd_with_discount"]) ? $map["unit_cost_usd_with_discount"] : null,
                    );

                    $logMessage = "[" . date('Y-m-d H:i:s') . "] 🚨 [JOB] ANTES Excel::import - Path: {$absolutePath}, Mapeo: " . json_encode($map) . "\n";
                    $this->writeDebugLog($logMessage);
                    
                    Excel::import($import, $absolutePath);

                    $products = $import->getRows();
                    if ($products->isNotEmpty()) {
                        $taggedProducts = $products->map(function (array $row) use ($itemFormat) {
                            $row['catalog_format'] = $itemFormat;
                            return $row;
                        })->toArray();
                        $allProducts = array_merge($allProducts, $taggedProducts);
                        $incomingFormats[] = $itemFormat;
                    }

                    Storage::disk('local')->delete($singlePath);
                }

                $productsCount = count($allProducts);
                
                $logMessage = "[" . date('Y-m-d H:i:s') . "] 🚨 [JOB] DESPUÉS Excel::import - Total productos combinados: {$productsCount}\n";
                $this->writeDebugLog($logMessage);
                Log::info("🚨 [JOB] Productos importados combinados", ['count' => $productsCount]);
                
                $results = [
                    "products" => $allProducts,
                    "invoices" => []
                ];
            } else {
                // Procesando conexión FTP/API
                $logMessage = "[" . date('Y-m-d H:i:s') . "] 🌐 [JOB] Procesando conexión FTP/API\n";
                $this->writeDebugLog($logMessage);
                
                $supplierConnection = $supplierConnection ?? $this->supplier->getPriorityConnection();
                if (!$supplierConnection) {
                    $logMessage = "[" . date('Y-m-d H:i:s') . "] ⚠️ [JOB] No se encontró conexión configurada para {$this->supplier->name}\n";
                    $this->writeDebugLog($logMessage);
                    throw new \Exception("El proveedor {$this->supplier->name} no tiene una conexión configurada.");
                }

                $logMessage = "[" . date('Y-m-d H:i:s') . "] 🔗 [JOB] Conexión encontrada - Host: {$supplierConnection->host}\n";
                $this->writeDebugLog($logMessage);
                
                $logMessage = "[" . date('Y-m-d H:i:s') . "] 📡 [JOB] Ejecutando fetchData()...\n";
                $this->writeDebugLog($logMessage);
                
                $results = $connectionService->fetchData($supplierConnection);

                $invoiceCount = isset($results['invoices']) ? count($results['invoices']) : 0;
                $productCount = isset($results['products']) ? count($results['products']) : 0;

                $logMessage = "[" . date('Y-m-d H:i:s') . "] ✅ [JOB] fetchData() completado\n";
                $logMessage .= "[" . date('Y-m-d H:i:s') . "] 📊 Resultados: {$invoiceCount} facturas, {$productCount} productos\n";
                $this->writeDebugLog($logMessage);
                

                if ($invoiceCount === 0) {
                    $logMessage = "[" . date('Y-m-d H:i:s') . "] ⚠️ [JOB] ADVERTENCIA: API retornó 0 facturas\n";
                    $this->writeDebugLog($logMessage);
                    Log::warning("⚠️ API retornó 0 facturas para proveedor {$this->supplier->id}. Posible problema con la respuesta de la API o no hay facturas pendientes.");
                }
            }

            if (!empty($results['already_synced'])) {
                $syncedCount = (int) ($results['synced_products_count'] ?? 0);
                $status->update([
                    "status" => "completed",
                    "message" => $results['message'] ?? "Catálogo sincronizado por correo ({$syncedCount} productos).",
                    "count_product" => $syncedCount,
                    "count_invoice" => 0,
                    "details" => [
                        "invoices" => [],
                        "inserted_products" => $syncedCount,
                        "total_products" => $syncedCount,
                        "processed_invoices" => 0,
                    ],
                ]);
                return;
            }

            if (isset($results['invoices']) && is_array($results['invoices'])) {
                foreach ($results['invoices'] as &$invoice) {
                    $invoice['status'] = 'pending';
                }
                unset($invoice);
            }

            // Log ANTES de llamar a storeSupplierConnectionData
            Log::info("🚨 [JOB] ANTES de llamar storeSupplierConnectionData", [
                'supplier_id' => $this->supplier->id,
                'products_count' => count($results["products"] ?? []),
                'invoices_count' => count($results["invoices"] ?? []),
            ]);
            
            $logMessage = "[" . date('Y-m-d H:i:s') . "] 🚨 [JOB] ANTES de llamar storeSupplierConnectionData - Supplier ID: {$this->supplier->id}, Products: " . count($results["products"] ?? []) . "\n";
            $this->writeDebugLog($logMessage);
            
            $formatsToReplace = !empty($incomingFormats)
                ? array_values(array_unique($incomingFormats))
                : [$this->catalogFormat ?? 'primary'];

            $saveResult = $queryService->storeSupplierConnectionData(
                $this->supplier,
                $results,
                $this->preserveExistingProducts,
                $formatsToReplace
            );
            
            // Log DESPUÉS de llamar a storeSupplierConnectionData
            Log::info("🚨 [JOB] DESPUÉS de llamar storeSupplierConnectionData", [
                'supplier_id' => $this->supplier->id,
                'save_result' => $saveResult,
            ]);
            
            $logMessage = "[" . date('Y-m-d H:i:s') . "] 🚨 [JOB] DESPUÉS de llamar storeSupplierConnectionData - Supplier ID: {$this->supplier->id}, Insertados: " . ($saveResult['inserted_products'] ?? 0) . "\n";
            $this->writeDebugLog($logMessage);

            $queryService->addDiscountsToProducts($this->supplier);

            // Si la conexión FTP/API tiene configurado el enlace de días de crédito por correo, aplicarlo
            if (!$hasFiles) {
                try {
                    $emailCatalogService = app(\App\Services\Suppliers\SupplierEmailCatalogService::class);
                    $emailCatalogService->syncCreditDaysFromEmailForSupplier($this->supplier, $supplierConnection);
                } catch (\Throwable $creditEx) {
                    Log::warning("[ProcessSupplierConnectionJob] No se pudieron enlazar días de crédito desde correo para {$this->supplier->name}: " . $creditEx->getMessage());
                }
            }

            \Illuminate\Support\Facades\DB::table('supplier_connections')
                ->where('supplier_id', $this->supplier->id)
                ->update(['last_connection' => now()->toDateString()]);

            $insertedProducts = $saveResult['inserted_products'] ?? count($results["products"] ?? []);
            $totalFoundProducts = $saveResult['total_products'] ?? count($results["products"] ?? []);
            $errorsCount = $saveResult['errors_count'] ?? 0;
            $invoicesCount = $saveResult['invoices_count'] ?? count($results["invoices"] ?? []);

            $invoicesSummary = $saveResult['invoices_summary'] ?? [];

            if ($totalFoundProducts > 0 && $insertedProducts === 0) {
                $status->update([
                    "status" => "failed",
                    "message" => "Se descargaron {$totalFoundProducts} productos pero ninguno pudo ser guardado en la base de datos.",
                    "count_product" => 0,
                    "count_invoice" => count($results["invoices"] ?? []),
                    "details" => [
                        "invoices" => $invoicesSummary,
                        "inserted_products" => 0,
                        "total_products" => $totalFoundProducts,
                    ],
                ]);
            } else {
                $msg = "Conexión procesada correctamente";
                if ($errorsCount > 0) {
                    $msg .= " ({$insertedProducts} de {$totalFoundProducts} productos guardados, {$errorsCount} fallaron)";
                }

                $status->update([
                    "status" => "completed",
                    "message" => $msg,
                    "count_product" => $insertedProducts,
                    "count_invoice" => count($results["invoices"] ?? []),
                    "details" => [
                        "invoices" => $invoicesSummary,
                        "inserted_products" => $insertedProducts,
                        "total_products" => $totalFoundProducts,
                        "processed_invoices" => $invoicesCount,
                    ],
                ]);

                // Actualizar snapshot semanal del mercado tras sincronización individual
                if ($insertedProducts > 0) {
                    try {
                        app(\App\Services\Suppliers\SupplierComparatorService::class)->recordWeeklyMarketSnapshots();
                    } catch (\Throwable $e) {
                        Log::warning('No se pudo actualizar snapshot semanal en ProcessSupplierConnectionJob: ' . $e->getMessage());
                    }
                }
            }

        } catch (\Throwable $e) {
            // ... (Manejo de errores existente) ...
            Log::error('Supplier import failed', [
                'supplier_id' => $this->supplier->id,
                'file' => $this->filePath ?? 'none',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            $status->update([
                "status" => "failed",
                "message" => $e->getMessage(),
            ]);

            //throw $e;
        }
    }
}
