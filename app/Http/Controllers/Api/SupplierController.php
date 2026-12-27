<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSupplierRequest;
use App\Http\Requests\UpdateSupplierRequest;
use App\Http\Requests\Suppliers\BulkDeleteSuppliersRequest;
use App\Http\Requests\Suppliers\MergeSuppliersRequest;
use App\Http\Requests\Suppliers\PropagateSupplierMergeRequest;
use App\Jobs\UpdateAllSuppliersJob;
use App\Models\ProductSupplier;
use App\Services\Suppliers\SupplierQueryService;
use App\Services\Suppliers\SupplierActionService;
use App\Http\Requests\GetDataFromSupplierFileRequest;
use App\Http\Requests\SaveSupplierStructureRequest;
use App\Http\Requests\StoreSupplierLaboratoryRequest;
use App\Http\Requests\UpdatePaymentRuleSupplierRequest;
use App\Http\Requests\StoreDiscountsRequest;
use App\Http\Requests\StoreProductIntoAutoOrderRequest;
use App\Http\Requests\Supplier\ApplyGlobalDiscountRequest;
use App\Http\Requests\Supplier\DeleteOldProductsRequest;
use App\Http\Requests\Supplier\SaveConnectionConfigRequest;
use App\Http\Requests\Supplier\ToggleProductSupplierStatusRequest;
use App\Jobs\ProcessSupplierConnectionJob;
use App\Models\Supplier;
use App\Http\Resources\SupplierResource;
use App\Http\Resources\SupplierConnectionResource;
use App\Http\Resources\SupplierProductResource;
use App\Http\Resources\LaboratoryResource;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Arr;
use App\Models\Product;

use App\Http\Requests\Suppliers\SupplierLookupRequest;
use App\Http\Resources\SupplierLookupResource;
class SupplierController extends Controller
{
    /**
     * Constructor to inject the services
     *
     * @param SupplierQueryService $supplierQueryService
     * @param SupplierActionService $supplierActionService
     */
    public function __construct(
        private SupplierQueryService $supplierQueryService,
        private SupplierActionService $supplierActionService,
    ) {
    }

    /**
     * Display a listing of the suppliers.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request)
    {
        $query = $this->supplierQueryService->getFilteredQuery($request);
        $perPage = $request->input("itemsPerPage", 10);

        if ($perPage < 1) {
            $suppliers = $query->get();
            $this->supplierQueryService->attachMasterMetadata($suppliers);
            return response()->json([
                "data" => SupplierResource::collection($suppliers)->resolve(),
                "total" => $suppliers->count(),
            ]);
        }

        $paginatedResult = $query->paginate($perPage);
        $this->supplierQueryService->attachMasterMetadata($paginatedResult->getCollection());
        return response()->json([
            "data" => SupplierResource::collection($paginatedResult->getCollection())->resolve(),
            "total" => $paginatedResult->total(),
        ]);
    }

    /**
     * Summary of store
     * @param \App\Http\Requests\StoreSupplierRequest $request
     * @return mixed|\Illuminate\Http\JsonResponse
     */
    
    /**
     * Consultar si un proveedor existe localmente o en el catálogo maestro por RIF.
     */
    public function lookup(SupplierLookupRequest $request): SupplierLookupResource
    {
        $data = $this->supplierQueryService->lookupByRif($request->validated('rif'));
        return new SupplierLookupResource($data);
    }

    public function store(StoreSupplierRequest $request)
    {
        try {
            $supplier = $this->supplierActionService->createSupplier($request->validated());

            return (new SupplierResource($supplier))
                ->additional(['message' => 'Proveedor creado con éxito.'])
                ->response()
                ->setStatusCode(201);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Error al registrar proveedor: ' . $e->getMessage(), [
                'exception' => $e,
                'request' => $request->all(),
            ]);

            return response()->json([
                'message' => 'Hubo un error al registrar el proveedor: ' . $e->getMessage(),
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Summary of update
     * @param \App\Http\Requests\UpdateSupplierRequest $request
     * @param \App\Models\Supplier $supplier
     * @return mixed|\Illuminate\Http\JsonResponse
     */
    public function update(UpdateSupplierRequest $request, Supplier $supplier)
    {
        $updatedSupplier = $this->supplierActionService->updateSupplier($supplier, $request->validated());
        
        return (new SupplierResource($updatedSupplier))
            ->additional(['message' => 'Proveedor actualizado con éxito.']);
    }

    /**
     * Remove the specified supplier from storage.
     *
     * @param Supplier $supplier
     * @return \Illuminate\Http\Response
     */
    public function destroy(Supplier $supplier)
    {
        $this->supplierActionService->deleteSupplier($supplier);
        return response()->noContent();
    }

    /**
     * Elimina múltiples proveedores seleccionados en una sola operación.
     *
     * @param BulkDeleteSuppliersRequest $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function bulkDestroy(BulkDeleteSuppliersRequest $request)
    {
        $result = $this->supplierActionService->bulkDeleteSuppliers(
            $request->validated('supplier_ids')
        );

        if ($result['deleted_count'] === 0 && $result['failed_count'] > 0) {
            return response()->json([
                'message' => 'No se pudo eliminar ninguno de los proveedores seleccionados porque mantienen facturas pendientes por pagar.',
                'data' => $result,
            ], 422);
        }

        $message = $result['failed_count'] > 0
            ? sprintf(
                'Se eliminaron %d proveedores. %d no pudieron eliminarse por tener facturas pendientes.',
                $result['deleted_count'],
                $result['failed_count']
            )
            : sprintf(
                'Se eliminaron %d %s con éxito.',
                $result['deleted_count'],
                $result['deleted_count'] === 1 ? 'proveedor' : 'proveedores'
            );

        return response()->json([
            'message' => $message,
            'data' => $result,
        ]);
    }

    /**
     * Summary of connectionServiceSupplier
     * @return mixed|\Illuminate\Http\JsonResponse
     */
    public function connectionServiceSupplier(Supplier $supplier, Request $request)
    {
        if ($supplier->is_active === false) {
            return response()->json([
                "message" => "El proveedor se encuentra desactivado. Active el proveedor para iniciar la sincronización de catálogos y conexiones.",
            ], 422);
        }

        if ($supplier->type && $supplier->type !== \App\Enums\SupplierType::DROGUERIA && $supplier->type !== 'drogueria') {
            return response()->json([
                "message" => "Solo los proveedores de mercancía / droguería pueden sincronizar catálogos y conexiones.",
            ], 422);
        }

        $userId = auth()->id() ?? 1;
        $priorityConn = $supplier->getPriorityConnection();

        // Cerrar estados previos que hayan quedado colgados en 'processing' para este proveedor
        \App\Models\SupplierConnectionStatus::where('supplier_id', $supplier->id)
            ->where('status', 'processing')
            ->update([
                'status' => 'failed',
                'message' => 'Proceso anterior reemplazado por una nueva sincronización.',
            ]);

        $status = \App\Models\SupplierConnectionStatus::create([
            "supplier_id" => $supplier->id,
            "user_id" => $userId,
            "method" => $priorityConn?->type ?? 'api',
            "status" => "processing",
        ]);

        // Ejecutar tras enviar la respuesta HTTP para evitar timeouts en el navegador y no depender de un demonio queue:work externo
        @set_time_limit(0);
        ProcessSupplierConnectionJob::dispatchAfterResponse($supplier, $userId, null, [], null, $status->id);

        return response()->json([
            "status" => "processing",
            "status_id" => $status->id,
        ]);
    }
    public function dispatchUpdateAllJob()
    {
        $userId = auth()->id() ?? 1;

        UpdateAllSuppliersJob::dispatch($userId);

        return response()->json([
            'message' => 'Se ha iniciado la actualización de todos los proveedores en segundo plano.'
        ]);
    }

    /**
     * Sincroniza en el tenant Demo las listas más recientes de product_suppliers desde todos los tenants.
     */
    public function syncDemoFromTenants(
        Request $request,
        \App\Services\Suppliers\DemoProductSupplierSyncService $demoSyncService
    ) {
        if (!$demoSyncService->isDemoContext($request->getHost())) {
            return response()->json([
                'message' => 'Esta acción está habilitada únicamente para el entorno Demo.',
            ], 403);
        }

        try {
            $result = $demoSyncService->syncLatestFromTenants();

            return response()->json([
                'message' => sprintf(
                    'Catálogo Demo actualizado: %d proveedores y %d productos (%d vinculados al inventario).',
                    $result['suppliers_synced'],
                    $result['products_synced'],
                    $result['matched_products']
                ),
                'data' => $result,
            ]);
        } catch (\Throwable $e) {
            \Log::error('Error en syncDemoFromTenants: ' . $e->getMessage(), [
                'exception' => $e,
            ]);

            return response()->json([
                'message' => 'No se pudo sincronizar el catálogo demo: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get the connection statuses for the authenticated user.
     * @return mixed|\Illuminate\Http\JsonResponse
     */
    public function getConnectionStatus()
    {
        $userId = auth()->id() ?? 1;
        $statuses = $this->supplierQueryService->getRecentConnectionStatusesForUser($userId);

        return response()->json(["statuses" => $statuses]);
    }

    /**
     * Update or create  payment rules for a supplier.
     *
     * @param UpdatePaymentRuleSupplierRequest $request
     * @param Supplier $supplier
     * @return \Illuminate\Http\JsonResponse
     */
    public function storePaymentRules(UpdatePaymentRuleSupplierRequest $request, Supplier $supplier)
    {
        $validated = $request->validated();

        $createdRules = [];

      
        $sentIds = Arr::pluck($validated['rules'], 'id');
        
        $sentIds = array_filter($sentIds, function($id) {
            return is_numeric($id) && $id > 0;
        });
        
        if (!empty($sentIds)) {
            $supplier->paymentRules()
            ->whereNotIn('id', $sentIds)
            ->delete();
        } else {
            $supplier->paymentRules()->delete();
        }
           
        foreach ($validated['rules'] as $rule) {
            $ruleData = [
                'days' => $rule['days'],
                'discount_percentage' => $rule['discount_percentage'],
            ];

            if (isset($rule['id']) && $rule['id'] > 0) {
                $ruleData['id'] = $rule['id'];
            }

            $createdRules[] = $this->supplierActionService->createPaymentRule($supplier, $ruleData);
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('supplier_scores')) {
            try {
                app(\App\Services\Suppliers\SupplierEvaluationService::class)->evaluate($supplier);
            } catch (\Throwable) {
                // Ignorar error de evaluación secundario
            }
        }

        return response()->json([
            'message' => 'Reglas registradas correctamente.',
            'rules' => $createdRules,
        ]);
    }

    public function getPaymentRules(Supplier $supplier)
    {
        $rules = $this->supplierQueryService->getPaymentRules($supplier);

        return response()->json(['payment_rules' => $rules]);
    }

    /**
     * Store a new laboratory link for a supplier.
     *
     * @param StoreSupplierLaboratoryRequest $request
     * @param Supplier $supplier
     * @return \Illuminate\Http\JsonResponse
     */
    public function storeLaboratory(StoreSupplierLaboratoryRequest $request, Supplier $supplier)
    {
        $validated = $request->validated();
        $createdRules = [];
        $sentIds = Arr::pluck($validated['rulesLaboratory'], 'id');
        $sentIds = array_filter($sentIds, function($id) {
            return is_numeric($id) && $id > 0;
        });

        if (!empty($sentIds)) {
            $supplier->laboratoryLinks()
            ->whereNotIn('id', $sentIds)
            ->delete();
        } else {
            $supplier->laboratoryLinks()->delete();
        }

       
        foreach ($validated['rulesLaboratory'] as $rulesLaboratory) {
            $ruleData = [
                'phone' => $rulesLaboratory['phone'],
                'laboratory_id' => $rulesLaboratory['laboratory']['id'],
            ];

            if (isset($rulesLaboratory['id']) && $rulesLaboratory['id'] > 0) {
                $ruleData['id'] = $rulesLaboratory['id'];
            }

            $createdRules[] = $this->supplierActionService->attachLaboratory($supplier, $ruleData);
        }

        return response()->json([
            'message' => 'Laboratorios vinculado con éxito.',
            'rules' => $createdRules,
        ]);
    }

    /**
     * Get the laboratory links for a supplier.
     *
     * @param Supplier $supplier
     * @return \Illuminate\Http\JsonResponse
     */
    public function getLaboratoryLinks(Supplier $supplier)
    {
        $links = $this->supplierQueryService->getLaboratories($supplier);

        return response()->json(["laboratory_links" => $links]);
    }

    /**
     * Get pending invoices for a supplier, grouped by payment date.
     *
     * @param Supplier $supplier
     * @return \Illuminate\Http\JsonResponse
     */
    public function getPendingInvoices(Supplier $supplier)
    {
        $grouped = $this->supplierQueryService->getUnpaidInvoicesByDate($supplier);
        return response()->json(["pending_invoices" => $grouped]);
    }

    public function getDiscounts(Supplier $supplier)
    {
        $discounts = $this->supplierQueryService->getDiscounts($supplier);

        return response()->json(["supplier_discount" => $discounts]);
    }

    public function storeDiscounts(StoreDiscountsRequest $request, Supplier $supplier)
    {
        $validated = $request->validated();

        $syncedDiscounts = $this->supplierActionService->syncDiscounts($supplier, $validated["discounts"]);

        if (\Illuminate\Support\Facades\Schema::hasTable('supplier_scores')) {
            try {
                app(\App\Services\Suppliers\SupplierEvaluationService::class)->evaluate($supplier);
            } catch (\Throwable) {
                // Ignorar error de evaluación secundario
            }
        }

        return response()->json([
            "message" => "Descuentos registrados correctamente.",
            "discounts" => $syncedDiscounts,
        ]);
    }

    public function getSupplierConnections(Request $request)
    {
        $results = $this->supplierQueryService->getSupplierConnections($request);

        return response()->json([
            "data" => SupplierConnectionResource::collection($results->getCollection())->resolve(),
            "total" => $results->total(),
        ]);
    }

    public function getSupplierProducts(Supplier $supplier, Request $request)
    {
        $results = $this->supplierQueryService->getSupplierProducts($supplier, $request);

        return response()->json([
            "data" => SupplierProductResource::collection($results->getCollection())->resolve(),
            "total" => $results->total(),
        ]);
    }

    public function getProducts(Request $request)
    {
        $results = $this->supplierQueryService->getProducts($request);

        return response()->json([
            "data" => SupplierProductResource::collection($results->getCollection())->resolve(),
            "total" => $results->total(),
        ]);
    }

    public function getLaboratories()
    {
        $results = $this->supplierQueryService->getAvailableLaboratories();

        return LaboratoryResource::collection($results);
    }

    public function getSuppliers()
    {
        $results = $this->supplierQueryService->getAvailableSuppliers();

        return SupplierResource::collection($results);
    }

    public function addProductToOrder(StoreProductIntoAutoOrderRequest $request)
    {
        $productId = $request->productId;
        $discount = $request->boolean("discount");
        $product = ProductSupplier::find($productId);

        if ($discount && empty($product->unit_cost_usd_with_discount)) {
            return ApiResponse::error('Este producto no posee descuentos');
        }

        $results = $this->supplierQueryService->addProductToOrder($request);

        /*return $results
            ? ApiResponse::success()
            : ApiResponse::error();*/
      if ($results['success']) {
        return ApiResponse::success(
            'Producto añadido al pedido correctamente', 
            ['warning' => $results['warning']]
        );
    }

    return ApiResponse::error($results['message'] ?? 'No se pudo procesar la solicitud');
    }

    public function importData(Supplier $supplier, GetDataFromSupplierFileRequest $request)
    {
        if ($supplier->is_active === false) {
            return response()->json([
                "message" => "El proveedor se encuentra desactivado. Active el proveedor antes de importar productos.",
            ], 422);
        }

        if ($supplier->type && $supplier->type !== \App\Enums\SupplierType::DROGUERIA && $supplier->type !== 'drogueria') {
            return response()->json([
                "message" => "Solo los proveedores de mercancía / droguería pueden importar productos.",
            ], 422);
        }

        $userId = auth()->id() ?? 1;
        $validated = $request->validated();

        $formatType = $request->input('format_type', 'primary');
        $saveAsSecondary = filter_var($request->input('save_as_secondary', false), FILTER_VALIDATE_BOOLEAN) || $formatType === 'secondary';
        $saveAsTertiary = filter_var($request->input('save_as_tertiary', false), FILTER_VALIDATE_BOOLEAN) || $formatType === 'tertiary';

        unset($validated["file"], $validated["format_type"], $validated["save_as_secondary"], $validated["save_as_tertiary"]);

        try {
            $path = $request->file("file")->store("temp", ["disk" => "local"]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to store file'], 500);
        }

        // Actualizar la estructura correspondiente en la conexión de tipo Excel ('file' o 'email') del proveedor
        $fileConnection = $this->resolveExcelConnection($supplier);

        if ($saveAsTertiary) {
            $fileConnection->update(['tertiary_structure' => $validated]);
            $formatKey = 'tertiary';
        } elseif ($saveAsSecondary) {
            $fileConnection->update(['secondary_structure' => $validated]);
            $formatKey = 'secondary';
        } else {
            $fileConnection->update(['structure' => $validated]);
            $formatKey = 'primary';
        }

        // Promover al Master si no existe plantilla allí, o crear solicitud de actualización si difiere
        $user = auth()->user();
        $masterSyncResult = app(\App\Services\Suppliers\SupplierStructureRequestService::class)
            ->submitIfChangedFromTenant(
                supplier: $supplier,
                connection: $fileConnection->fresh(),
                formatType: $formatKey,
                proposedStructure: $validated,
                userId: $user?->id,
                userName: $user?->name ?? $user?->username
            );

        // Pasar explícitamente el formato del listado para reemplazar/archivar únicamente ese formato
        // sin afectar los productos cargados desde los otros Excel del mismo proveedor.
        ProcessSupplierConnectionJob::dispatchSync(
            $supplier,
            $userId,
            $path,
            $validated,
            null,
            null,
            false,
            $formatKey
        );

        return response()->json([
            "status" => "completed",
            "master_sync_status" => $masterSyncResult['status'] ?? 'unchanged',
        ]);
    }

    /**
     * Guarda la estructura de columnas de un proveedor (Formato 1, 2 o 3) sin requerir subir un archivo Excel.
     */
    public function saveExcelStructure(SaveSupplierStructureRequest $request, Supplier $supplier)
    {
        $validated = $request->validated();
        $formatType = $validated['format_type'] ?? 'primary';
        unset($validated['format_type']);

        $fileConnection = $this->resolveExcelConnection($supplier);

        $structureColumn = match ($formatType) {
            'tertiary' => 'tertiary_structure',
            'secondary' => 'secondary_structure',
            default => 'structure',
        };

        $fileConnection->update([$structureColumn => $validated]);

        // Si se actualiza en el catálogo Master (contexto central), propagar a todos los tenants;
        // si se actualiza en un tenant, promover al Master si está vacío o generar solicitud de aprobación si difiere.
        $isTenant = function_exists('tenancy') && tenancy()->initialized;
        $masterSyncStatus = 'central';
        $message = 'Configuración de columnas guardada correctamente.';

        if (!$isTenant) {
            \App\Jobs\PropagateSupplierStructureJob::dispatch(
                $supplier->id,
                'file',
                [$structureColumn => $validated]
            );
        } else {
            $user = auth()->user();
            $syncRes = app(\App\Services\Suppliers\SupplierStructureRequestService::class)
                ->submitIfChangedFromTenant(
                    supplier: $supplier,
                    connection: $fileConnection->fresh(),
                    formatType: $formatType,
                    proposedStructure: $validated,
                    userId: $user?->id,
                    userName: $user?->name ?? $user?->username
                );
            $masterSyncStatus = $syncRes['status'] ?? 'unchanged';

            if ($masterSyncStatus === 'request_created') {
                $message = 'Configuración guardada localmente. Se envió una solicitud al Master para aprobar y propagar la plantilla.';
            } elseif ($masterSyncStatus === 'promoted') {
                $message = 'Configuración guardada y registrada en el Catálogo Maestro.';
            }
        }

        return response()->json([
            'message' => $message,
            'structure' => $validated,
            'master_sync_status' => $masterSyncStatus,
        ]);
    }

    public function deleteProducts(Supplier $supplier)
    {
        return $this->supplierQueryService->deleteProducts($supplier);
    }

    public function getSupplierFirstConnection(Supplier $supplier)
    {
        $result = $this->supplierQueryService->getSupplierFirstConnection($supplier);

        return response()->json([
            'data' => $result
        ]);
    }

    /**
     * Obtiene la conexión única de Excel/Correo ('file' o 'email') del proveedor,
     * fusionando cualquier duplicado previo entre ambas variantes o creando una si no existe.
     */
    private function resolveExcelConnection(Supplier $supplier): \App\Models\SupplierConnection
    {
        $excelConnections = $supplier->connections()
            ->whereIn('type', ['file', 'email'])
            ->orderBy('id')
            ->get();

        $connection = $excelConnections->first();

        if (!$connection) {
            return $supplier->connections()->create([
                'type' => 'file',
                'host' => $supplier->name . ' (Excel)',
                'pasv' => 0,
                'has_header' => 0,
            ]);
        }

        // Si existían filas duplicadas (file y email), consolidar datos en la única fila y eliminar sobrantes
        if ($excelConnections->count() > 1) {
            $updates = [];
            foreach ($excelConnections->slice(1) as $dupConn) {
                foreach (['username', 'host', 'structure', 'secondary_structure', 'tertiary_structure'] as $field) {
                    if (empty($connection->$field) && empty($updates[$field]) && !empty($dupConn->$field)) {
                        $updates[$field] = $dupConn->$field;
                    }
                }
                $dupConn->delete();
            }

            if (!empty($updates)) {
                $connection->update($updates);
                $connection->refresh();
            }
        }

        return $connection;
    }
    public function applyGlobalDiscount(ApplyGlobalDiscountRequest $request, Supplier $supplier)
    {
        $affectedRows = $this->supplierActionService->applyGlobalDiscount(
            $supplier,
            $request->percentage
        );

        return response()->json([
            'message' => "Descuento aplicado correctamente a {$affectedRows} productos.",
            'affected_rows' => $affectedRows
        ]);
    }
    public function deleteOldProducts(DeleteOldProductsRequest $request)
    {
        $validated = $request->validated();

        try {
            $deletedCount = $this->supplierActionService->deleteProductsOlderThan($validated['date']);

            return response()->json([
                "status" => "ok",
                "message" => "Se eliminaron {$deletedCount} productos correctamente.",
                "count" => $deletedCount
            ]);
        } catch (\Exception $e) {
            return ApiResponse::error("Error al eliminar productos antiguos: " . $e->getMessage(), 500);
        }
    }

    public function toggleOrder(Request $request, $id)
    {
        $product = Product::findOrFail($id);
        $product->update([
            'is_ordered' => false,
            'ignore_until' => now()->addDays(7),
        ]);
        return ApiResponse::success("Producto ignorado por 7 días");
    }

    public function generatePublicToken(Supplier $supplier)
    {
        $supplier->update([
            'public_token' => \Illuminate\Support\Str::random(40),
        ]);

        return ApiResponse::success($supplier->public_token, "Token generado correctamente");
    }

    public function stats()
    {
        $stats = $this->supplierQueryService->getSupplierSummaryStats();
        return response()->json($stats);
    }

    /**
     * Obtiene la configuración de conexión FTP/API/Excel de un proveedor (sin exponer la contraseña)
     * junto con los canales habilitados y plantillas desde tovaerp_master.
     */
    public function getConnectionConfig(Supplier $supplier)
    {
        $governance = $this->supplierQueryService->getMasterConnectionGovernance($supplier);

        // Excluir bots de scraping: se administran en su propia sección dedicada
        $connections = $supplier->connections()
            ->where('type', 'NOT LIKE', '%bot%')
            ->get();

        if ($connections->isEmpty()) {
            return response()->json([
                'is_master'        => $governance['is_master'],
                'allowed_types'    => $governance['allowed_types'],
                'master_templates' => $governance['master_templates'],
                'connections'      => [],
            ]);
        }

        $connectionsMap = [];
        foreach ($connections as $conn) {
            $tpl = (!$governance['is_master']) ? ($governance['master_templates'][$conn->type] ?? null) : null;
            $decryptedPassword = null;
            if (!$governance['is_master'] && !empty($conn->password)) {
                try {
                    $decryptedPassword = \App\Helpers\FtpCrypt::decrypt($conn->password);
                } catch (\Throwable) {
                    $decryptedPassword = null;
                }
            }
            $connectionsMap[$conn->type] = [
                'id'                  => $conn->id,
                'type'                => $conn->type,
                'host'                => ($tpl['host'] ?? null) ?: $conn->host,
                'port'                => ($tpl['port'] ?? null) ?: $conn->port,
                'username'            => $conn->username,
                'client_code'         => $conn->client_code ?? null,
                'has_password'        => !empty($conn->password),
                'password_plain'      => $decryptedPassword,
                'session_token'       => $conn->structure['session_token'] ?? null,
                'has_session_token'   => !empty($conn->structure['session_token']),
                'path'                => ($tpl['path'] ?? null) ?: $conn->path,
                'pasv'                => isset($tpl['pasv']) ? (bool) $tpl['pasv'] : (bool) $conn->pasv,
                'has_header'          => isset($tpl['has_header']) ? (bool) $tpl['has_header'] : (bool) $conn->has_header,
                'invoice_path'        => $conn->invoice_path ?: ($tpl['invoice_path'] ?? null),
                'credit_days_email'   => $conn->credit_days_email ?? null,
                'credit_days_cod_col' => ($tpl['credit_days_cod_col'] ?? null) ?: ($conn->credit_days_cod_col ?? null),
                'credit_days_col'     => ($tpl['credit_days_col'] ?? null) ?: ($conn->credit_days_col ?? null),
                'last_connection'     => $conn->last_connection,
            ];
        }

        // Conexión principal priorizada: 1. API/HTTP, 2. FTP/SFTP, 3. Email/File
        $connection = $connections->first(fn ($c) => in_array($c->type, ['api', 'http']))
            ?? $connections->first(fn ($c) => in_array($c->type, ['ftp', 'sftp']))
            ?? $connections->first(fn ($c) => in_array($c->type, ['email', 'file']))
            ?? $connections->first();

        // Buscar si existe una conexión FTP para pedidos
        $ftpOrdersConn = $connections
            ->whereIn('type', ['ftp', 'sftp'])
            ->first();

        $allowedTypes = $governance['allowed_types'] ?? [];
        if (!$governance['is_master'] && empty($governance['master_templates'])) {
            // Si Master no tiene plantillas explícitas, preservar los protocolos locales configurados (ej. FTP)
            $localTypes = array_keys($connectionsMap);
            if (!empty($localTypes)) {
                $allowedTypes = $localTypes;
            }
        }

        $activeMap = $connectionsMap[$connection->type] ?? [];

        return response()->json([
            'is_master'           => $governance['is_master'],
            'allowed_types'       => $allowedTypes,
            'master_templates'    => $governance['master_templates'],
            'id'                  => $connection->id,
            'type'                => $connection->type,
            'host'                => $activeMap['host'] ?? $connection->host,
            'port'                => $activeMap['port'] ?? $connection->port,
            'username'            => $connection->username,
            'client_code'         => $connection->client_code ?? null,
            'has_password'        => !empty($connection->password),
            'password_plain'      => $activeMap['password_plain'] ?? null,
            'session_token'       => $connection->structure['session_token'] ?? null,
            'has_session_token'   => !empty($connection->structure['session_token']),
            'path'                => $activeMap['path'] ?? $connection->path,
            'pasv'                => $activeMap['pasv'] ?? (bool) $connection->pasv,
            'has_header'          => $activeMap['has_header'] ?? (bool) $connection->has_header,
            'invoice_path'        => $activeMap['invoice_path'] ?? $connection->invoice_path,
            'credit_days_email'   => $connection->credit_days_email ?? null,
            'credit_days_cod_col' => $connection->credit_days_cod_col ?? null,
            'credit_days_col'     => $connection->credit_days_col ?? null,
            'last_connection'     => $connection->last_connection,
            'ftp_orders_enabled'  => $ftpOrdersConn ? true : false,
            'ftp_orders_host'     => $ftpOrdersConn?->host,
            'ftp_orders_port'     => $ftpOrdersConn?->port,
            'ftp_orders_username' => $ftpOrdersConn?->username,
            'ftp_orders_has_pass' => !empty($ftpOrdersConn?->password),
            'ftp_orders_path'     => $ftpOrdersConn?->path,
            'connections'         => $connectionsMap,
        ]);
    }

    /**
     * Guarda o actualiza la configuración de conexión FTP/API.
     * Cada tipo de conexión es independiente y no sobreescribe ni elimina los otros tipos.
     * La contraseña se cifra con AES-256 antes de persistirse.
     */
    public function saveConnectionConfig(SaveConnectionConfigRequest $request, Supplier $supplier)
    {
        try {
            $validated = $request->validated();
            $requestedType = strtolower(trim((string) ($validated['type'] ?? '')));

            // Separación estricta: los bots de scraper se administran en su propia sección
            if (str_contains($requestedType, 'bot')) {
                return response()->json([
                    'message' => 'Los bots de scraper se configuran exclusivamente desde su sección dedicada.',
                ], 422);
            }

            $governance = $this->supplierQueryService->getMasterConnectionGovernance($supplier);
            if (!$governance['is_master']) {
                $allowed = $governance['allowed_types'] ?? ['file'];
                // Considerar equivalencia semántica api/http y file/email
                $matchesAllowed = in_array($requestedType, $allowed, true)
                    || ($requestedType === 'api' && in_array('http', $allowed, true))
                    || ($requestedType === 'file' && in_array('email', $allowed, true));

                if (!$matchesAllowed) {
                    return response()->json([
                        'message' => 'El tipo de conexión seleccionado no está habilitado por el Catálogo Maestro para este proveedor.',
                    ], 422);
                }
            }

            $masterTemplate = $governance['master_templates'][$requestedType] ?? null;

            // file y email representan la misma conexión lógica de Excel/Catálogo
            $isExcelChannel = in_array($requestedType, ['file', 'email'], true);

            // Buscar si ya existe una conexión del mismo tipo (o su equivalente file/email)
            $existingConn = $isExcelChannel
                ? $supplier->connections()
                    ->whereIn('type', ['file', 'email'])
                    ->orderByRaw("CASE WHEN type = ? THEN 0 ELSE 1 END", [$requestedType])
                    ->first()
                : $supplier->connections()->where('type', $requestedType)->first();

            // En modo Master nunca persistir credenciales privadas de terceros en plantillas
            $resolvedUsername = $governance['is_master']
                ? null
                : (!empty($validated['username']) ? $validated['username'] : $existingConn?->username);

            $resolvedClientCode = $governance['is_master']
                ? null
                : (array_key_exists('client_code', $validated)
                    ? (!empty($validated['client_code']) ? trim((string) $validated['client_code']) : null)
                    : ($existingConn?->client_code ?? null));

            $masterHost = (!$governance['is_master'] && !empty($masterTemplate['host'])) ? $masterTemplate['host'] : null;
            $masterPort = (!$governance['is_master'] && !empty($masterTemplate['port'])) ? (int) $masterTemplate['port'] : null;
            $masterPath = (!$governance['is_master'] && !empty($masterTemplate['path'])) ? $masterTemplate['path'] : null;

            $resolvedInvoicePath = $validated['invoice_path'] ?? $existingConn?->invoice_path ?? ($masterTemplate['invoice_path'] ?? null);
            if (!$governance['is_master'] && !empty($masterTemplate['invoice_path'])) {
                $tplInv = trim((string) $masterTemplate['invoice_path']);
                if ($resolvedClientCode && preg_match('#^/?Facturas(?:/\d{1,6})?$#i', $tplInv)) {
                    $resolvedInvoicePath = 'Facturas/' . $resolvedClientCode;
                } elseif ($resolvedClientCode && str_contains($tplInv, '{client_code}')) {
                    $resolvedInvoicePath = str_replace('{client_code}', $resolvedClientCode, $tplInv);
                } else {
                    $resolvedInvoicePath = $tplInv;
                }
            }

            // Construir el payload: en tenant los campos técnicos heredados del Master tienen prioridad
            $data = [
                'supplier_id'  => $supplier->id,
                'type'         => $requestedType,
                'host'         => $masterHost ?? $validated['host'] ?? $existingConn?->host ?? null,
                'port'         => $masterPort ?? (!empty($validated['port']) ? (int) $validated['port'] : ($existingConn?->port ?? null)),
                'username'     => $resolvedUsername,
                'path'         => $masterPath ?? $validated['path'] ?? $existingConn?->path ?? null,
                'pasv'         => (!$governance['is_master'] && isset($masterTemplate['pasv'])) ? (bool) $masterTemplate['pasv'] : (isset($validated['pasv']) ? (bool) $validated['pasv'] : (bool) ($existingConn?->pasv ?? true)),
                'has_header'   => (!$governance['is_master'] && isset($masterTemplate['has_header'])) ? (bool) $masterTemplate['has_header'] : (isset($validated['has_header']) ? (bool) $validated['has_header'] : (bool) ($existingConn?->has_header ?? false)),
                'invoice_path' => $resolvedInvoicePath,
            ];

            if (\Illuminate\Support\Facades\Schema::hasColumn('supplier_connections', 'client_code')) {
                $data['client_code'] = $resolvedClientCode;
            }

            if (\Illuminate\Support\Facades\Schema::hasColumn('supplier_connections', 'credit_days_email')) {
                $data['credit_days_email'] = array_key_exists('credit_days_email', $validated)
                    ? (!empty($validated['credit_days_email']) ? trim($validated['credit_days_email']) : null)
                    : $existingConn?->credit_days_email;
                $data['credit_days_cod_col'] = array_key_exists('credit_days_cod_col', $validated)
                    ? (!empty($validated['credit_days_cod_col']) ? strtoupper(trim($validated['credit_days_cod_col'])) : null)
                    : $existingConn?->credit_days_cod_col;
                $data['credit_days_col'] = array_key_exists('credit_days_col', $validated)
                    ? (!empty($validated['credit_days_col']) ? strtoupper(trim($validated['credit_days_col'])) : null)
                    : $existingConn?->credit_days_col;
            }

            // Solo actualizar la contraseña si el usuario envió una nueva (en tenant)
            if (!$governance['is_master'] && !empty($validated['password'])) {
                $data['password'] = \App\Helpers\FtpCrypt::encrypt($validated['password']);
            }

            // Preservar o heredar estructura técnica desde Master
            $isContinental = stripos($supplier->name, 'CONTIN') !== false || $supplier->id === 1032;
            $masterStructureRow = null;
            if (!$governance['is_master'] && !empty($governance['master_supplier_id'])) {
                try {
                    $masterStructureQuery = \Illuminate\Support\Facades\DB::connection('master_catalog')
                        ->table('supplier_connections')
                        ->where('supplier_id', $governance['master_supplier_id']);

                    if ($isExcelChannel) {
                        $masterStructureRow = $masterStructureQuery
                            ->whereIn('type', ['file', 'email'])
                            ->orderByRaw("CASE WHEN type = ? THEN 0 ELSE 1 END", [$requestedType])
                            ->first(['structure', 'secondary_structure', 'tertiary_structure', 'invoice_structure', 'parse_using']);
                    } else {
                        $masterStructureRow = $masterStructureQuery
                            ->where('type', $requestedType)
                            ->first(['structure', 'secondary_structure', 'tertiary_structure', 'invoice_structure', 'parse_using']);
                    }
                } catch (\Throwable) {
                    $masterStructureRow = null;
                }
            }

            if ($masterStructureRow && !empty($masterStructureRow->structure)) {
                $masterSec = is_string($masterStructureRow->secondary_structure) ? json_decode($masterStructureRow->secondary_structure, true) : $masterStructureRow->secondary_structure;
                $masterTert = is_string($masterStructureRow->tertiary_structure) ? json_decode($masterStructureRow->tertiary_structure, true) : $masterStructureRow->tertiary_structure;

                $data['structure'] = is_string($masterStructureRow->structure) ? json_decode($masterStructureRow->structure, true) : $masterStructureRow->structure;
                // Preservar formatos secundario y terciario locales si el Master no los tiene definidos
                $data['secondary_structure'] = !empty($masterSec) ? $masterSec : $existingConn?->secondary_structure;
                $data['tertiary_structure'] = !empty($masterTert) ? $masterTert : $existingConn?->tertiary_structure;
                $data['invoice_structure'] = is_string($masterStructureRow->invoice_structure) ? json_decode($masterStructureRow->invoice_structure, true) : $masterStructureRow->invoice_structure;
                $data['parse_using'] = $masterStructureRow->parse_using;
            } elseif ($existingConn && !empty($existingConn->structure) && !($isContinental && empty($existingConn->invoice_structure))) {
                $data['structure'] = $existingConn->structure;
                $data['secondary_structure'] = $existingConn->secondary_structure;
                $data['tertiary_structure'] = $existingConn->tertiary_structure;
                $data['invoice_structure'] = $existingConn->invoice_structure;
                $data['parse_using'] = $existingConn->parse_using;
            } elseif (stripos($supplier->name, 'DROCERCA') !== false || $supplier->id === 1001 || $supplier->id === 1) {
                $data['structure'] = [
                    [ "type" => "string", "target" => "cod_supplier", "file_field" => "Codigo" ],
                    [ "type" => "string", "target" => "barcode_match", "file_field" => "CodBarras" ],
                    [ "type" => "string", "target" => "name", "file_field" => "Descripcion" ],
                    [ "type" => "decimal", "target" => "exisMerida", "file_field" => "exisMerida" ],
                    [ "type" => "decimal", "target" => "exisCaracas", "file_field" => "exisCaracas" ],
                    [ "type" => "decimal", "target" => "exisOriente", "file_field" => "exisOriente" ],
                    [ "type" => "string", "file_field" => "Marca" ],
                    [ "type" => "decimal", "file_field" => "Precio" ],
                    [ "type" => "decimal", "target" => "unit_cost", "file_field" => "Oferta" ],
                    [ "type" => "string", "file_field" => "Grupo" ],
                    [ "type" => "date", "target" => "expiration", "file_field" => "VenceMerida" ],
                    [ "type" => "date", "file_field" => "VenceCentro" ],
                    [ "type" => "date", "file_field" => "VenceOriente" ],
                    [ "type" => "string", "target" => "active_ingredient", "file_field" => "Principio" ],
                    [ "type" => "decimal", "file_field" => "Escala" ],
                    [ "type" => "decimal", "file_field" => "DescXEscala" ],
                    [ "type" => "decimal", "file_field" => "Bonifica" ],
                    [ "type" => "decimal", "file_field" => "CantBonifica" ],
                    [ "type" => "decimal", "file_field" => "DifPorcentaje" ]
                ];
                $data['invoice_structure'] = [
                    "mode" => "flat",
                    "separator" => ";",
                    "filter" => [ "starts_with" => "F", "ends_with" => ".txt" ],
                    "header" => [
                        "0" => [ "type" => "string", "field" => "invoice_number" ],
                        "1" => [ "type" => "date", "field" => "created_invoice_date" ],
                        "2" => [ "type" => "date", "field" => "exp_date" ],
                        "3" => [ "type" => "decimal", "field" => "exempt_amount" ],
                        "5" => [ "type" => "decimal", "field" => "tax_amount" ],
                        "6" => [ "type" => "decimal", "field" => "total_amount" ],
                        "18" => [ "type" => "decimal", "field" => "exchange_rate" ]
                    ],
                    "lines" => [
                        "7" => [ "type" => "string", "field" => "codigo_producto" ],
                        "8" => [ "type" => "string", "field" => "barcode" ],
                        "9" => [ "type" => "string", "field" => "descripcion_producto" ],
                        "10" => [ "type" => "decimal", "field" => "quantity" ],
                        "12" => [ "type" => "decimal", "field" => "unit_cost" ],
                        "13" => [ "type" => "decimal", "field" => "total_cost" ],
                        "14" => [ "type" => "decimal", "field" => "porcentaje_iva" ],
                        "16" => [ "type" => "string", "field" => "lot_number" ],
                        "17" => [ "type" => "date", "field" => "expiration_date" ]
                    ]
                ];
            } elseif (stripos($supplier->name, 'CRIST') !== false || $supplier->id === 1002 || $supplier->id === 3) {
                $data['structure'] = [
                    [ "target" => "name", "file_field" => "des_art", "type" => "string" ],
                    [ "target" => "barcode_match", "file_field" => "codigo_barra", "type" => "string" ],
                    [ "target" => "unit_cost_usd", "file_field" => "precio_con_descuento", "type" => "decimal" ],
                    [ "target" => "cod_supplier", "file_field" => "co_art", "type" => "string" ]
                ];
                $data['invoice_structure'] = [
                    "mode" => "grouped",
                    "header" => [
                        [ "field" => "invoice_number", "original_field" => "fact_num", "type" => "string" ],
                        [ "field" => "date", "original_field" => "fec_emis", "type" => "date", "format" => "Y-m-d" ],
                        [ "field" => "total_amount", "original_field" => "sub_total", "type" => "decimal" ],
                        [ "field" => "tax_amount", "original_field" => "iva16", "type" => "decimal" ],
                        [ "field" => "exempt_amount", "original_field" => "exento", "type" => "decimal" ],
                        [ "field" => "exchange_rate", "original_field" => "tasa", "type" => "decimal" ]
                    ],
                    "lines" => [
                        [ "field" => "barcode", "original_field" => "sku", "type" => "string" ],
                        [ "field" => "name", "original_field" => "descrip", "type" => "string" ],
                        [ "field" => "quantity", "original_field" => "cant", "type" => "integer" ],
                        [ "field" => "unit_cost", "original_field" => "neto_und", "type" => "decimal" ],
                        [ "field" => "total_cost", "original_field" => "total", "type" => "decimal" ]
                    ]
                ];
            } elseif (stripos($supplier->name, 'DRONENA') !== false || $supplier->id === 1014) {
                $data['structure'] = [
                    [ "type" => "string", "target" => "cod_supplier", "file_field" => "A" ],
                    [ "type" => "string", "target" => "name", "file_field" => "B" ],
                    [ "type" => "decimal", "target" => "unit_cost", "file_field" => "C" ],
                    [ "type" => "decimal", "target" => "quantity", "file_field" => "D" ],
                    [ "type" => "decimal", "target" => "discount_percentage", "file_field" => "G" ],
                    [ "type" => "string", "target" => "barcode_match", "file_field" => "J" ],
                    [ "type" => "date", "target" => "expiration", "file_field" => "N" ]
                ];
                $data['invoice_structure'] = [
                    "mode" => "grouped",
                    "separator" => "\t",
                    "filter" => [ "starts_with" => "", "ends_with" => ".txt" ],
                    "header" => [
                        [ "type" => "string", "field" => "tipo" ],
                        [ "type" => "string", "field" => "invoice_number" ],
                        [ "type" => "decimal", "field" => "total_amount", "decimals" => 2 ],
                        [ "type" => "datetime", "field" => "created_invoice_date", "format" => "d/m/Y g:i:s A" ],
                        [ "type" => "decimal", "field" => "exchange_rate", "decimals" => 2 ],
                        [ "type" => "decimal", "field" => "total_usd" ]
                    ],
                    "lines" => [
                        [ "type" => "string", "field" => "tipo" ],
                        [ "type" => "string", "field" => "invoice_number" ],
                        [ "type" => "string", "field" => "cod_supplier" ],
                        [ "type" => "string", "field" => "name" ],
                        [ "type" => "integer", "field" => "quantity" ],
                        [ "type" => "decimal", "field" => "unit_cost", "decimals" => 2 ],
                        [ "type" => "decimal", "field" => "total_cost", "decimals" => 2 ],
                        [ "type" => "string", "field" => "barcode" ],
                        [ "type" => "date", "field" => "expiration_date", "format" => "d/m/Y" ],
                        [ "type" => "string", "field" => "lot_number" ]
                    ]
                ];
            } elseif (stripos($supplier->name, 'CONTIN') !== false || $supplier->id === 1032) {
                $data['structure'] = [
                    [ "target" => "cod_supplier", "file_field" => "A", "type" => "string" ],
                    [ "target" => "barcode_match", "file_field" => "B", "type" => "string" ],
                    [ "target" => "name", "file_field" => "C", "type" => "string" ],
                    [ "target" => "expiration", "file_field" => "D", "type" => "date", "format" => "d/m/Y" ],
                    [ "target" => "unit_cost_usd", "file_field" => "G", "type" => "decimal" ],
                    [ "target" => "quantity", "file_field" => "H", "type" => "integer" ],
                    [ "target" => "laboratory", "file_field" => "I", "type" => "string" ]
                ];
                $data['invoice_structure'] = [
                    "mode" => "grouped",
                    "separator" => ";",
                    "filter" => [ "starts_with" => "F", "ends_with" => ".txt" ],
                    "header" => [
                        "0" => [ "field" => "tipo", "type" => "string" ],
                        "1" => [ "field" => "invoice_number", "type" => "string" ],
                        "2" => [ "field" => "control_number", "type" => "string" ],
                        "3" => [ "field" => "created_invoice_date", "type" => "date", "format" => "d/m/Y" ],
                        "4" => [ "field" => "exchange_rate", "type" => "decimal" ],
                        "7" => [ "field" => "subtotal_usd", "type" => "decimal" ],
                        "8" => [ "field" => "total_usd", "type" => "decimal" ],
                        "10" => [ "field" => "tax_amount_usd", "type" => "decimal" ]
                    ],
                    "lines" => [
                        "0" => [ "field" => "tipo", "type" => "string" ],
                        "1" => [ "field" => "invoice_number", "type" => "string" ],
                        "3" => [ "field" => "cod_supplier", "type" => "string" ],
                        "4" => [ "field" => "barcode", "type" => "string" ],
                        "5" => [ "field" => "descripcion_producto", "type" => "string" ],
                        "6" => [ "field" => "quantity", "type" => "integer" ],
                        "8" => [ "field" => "costo_bruto", "type" => "decimal" ],
                        "10" => [ "field" => "unit_cost", "type" => "decimal" ],
                        "11" => [ "field" => "lot_number", "type" => "string" ],
                        "12" => [ "field" => "expiration_date", "type" => "date", "format" => "d/m/Y" ],
                        "13" => [ "field" => "porcentaje_iva", "type" => "decimal" ]
                    ]
                ];
            } elseif (stripos($supplier->name, 'DROMEGA') !== false || $supplier->id === 1005 || $supplier->id === 9) {
                $data['structure'] = [
                    "0" => [ "file_field" => "codigo_producto", "type" => "string", "target" => "cod_supplier" ],
                    "1" => [ "file_field" => "codigo_barras", "type" => "string", "target" => "barcode_match" ],
                    "2" => [ "file_field" => "descripcion_producto", "type" => "string", "target" => "name" ],
                    "3" => [ "file_field" => "fecha_lote", "type" => "date", "target" => "expiration" ],
                    "4" => [ "file_field" => "precio_unitario", "type" => "decimal" ],
                    "5" => [ "file_field" => "porcentaje_oferta_vigente", "type" => "decimal" ],
                    "6" => [ "file_field" => "precio_unitario_final", "type" => "decimal", "target" => "unit_cost" ],
                    "7" => [ "file_field" => "stock_disponible", "type" => "integer", "target" => "quantity" ]
                ];
                $data['invoice_structure'] = [
                    "separator" => ";",
                    "decimal_separator" => ".",
                    "decimals" => 2,
                    "header" => [
                        "0" => [ "field" => "tipo", "type" => "string" ],
                        "1" => [ "field" => "invoice_number", "type" => "integer" ],
                        "2" => [ "field" => "control_number", "type" => "string" ],
                        "3" => [ "field" => "created_invoice_date", "type" => "date", "format" => "d/m/Y" ],
                        "8" => [ "field" => "total_amount", "type" => "decimal" ],
                        "13" => [ "field" => "tax_amount", "type" => "decimal" ]
                    ],
                    "lines" => [
                        "0" => [ "field" => "tipo", "type" => "string" ],
                        "1" => [ "field" => "fact_num", "type" => "integer" ],
                        "2" => [ "field" => "numcon", "type" => "string" ],
                        "3" => [ "field" => "codigo_producto", "type" => "string" ],
                        "4" => [ "field" => "barcode", "type" => "string" ],
                        "5" => [ "field" => "descripcion_producto", "type" => "string" ],
                        "6" => [ "field" => "quantity", "type" => "integer" ],
                        "8" => [ "field" => "total_amount", "type" => "decimal" ],
                        "10" => [ "field" => "unit_cost", "type" => "decimal" ],
                        "11" => [ "field" => "lot_number", "type" => "string" ],
                        "12" => [ "field" => "expiration_date", "type" => "date", "format" => "d/m/Y" ],
                        "13" => [ "field" => "porcentaje_iva", "type" => "decimal" ]
                    ]
                ];
            } elseif (stripos($supplier->name, 'MAFARTA') !== false || stripos($supplier->name, 'COBECA') !== false || $supplier->id === 23 || $supplier->id === 1011) {
                $data['structure'] = [
                    "12" => [ "type" => "string", "target" => "cod_supplier", "file_field" => "cod_articulo" ],
                    "13" => [ "type" => "string", "target" => "barcode_match", "file_field" => "cod_barra" ],
                    "14" => [ "type" => "string", "target" => "name", "file_field" => "desc_articulo" ],
                    "17" => [ "type" => "integer", "target" => "quantity", "file_field" => "existencia" ],
                    "20" => [ "type" => "decimal", "target" => "unit_cost", "file_field" => "monto_final" ],
                    "28" => [ "type" => "date", "target" => "expiration", "file_field" => "fecha_Expire_ned" ],
                    "29" => [ "type" => "string", "target" => "active_ingredient", "file_field" => "desc_componente_base" ],
                    "30" => [ "type" => "string", "target" => "laboratory", "file_field" => "desc_proveedor" ]
                ];
            } else {
                $data['structure'] = [];
            }

            // Si se envió un session_token (ej. para Mafarta / Cobeca bypass Cloudflare Turnstile)
            if (array_key_exists('session_token', $validated)) {
                $struct = $data['structure'] ?? ($existingConn?->structure ?? []);
                if (!is_array($struct)) {
                    $struct = [];
                }
                $struct['session_token'] = !empty($validated['session_token']) ? trim($validated['session_token']) : null;
                $data['structure'] = $struct;
            }

            if ($isExcelChannel && $existingConn) {
                // Fusionar estructuras de cualquier fila duplicada file/email previa y eliminar el duplicado
                $duplicateExcelConns = $supplier->connections()
                    ->whereIn('type', ['file', 'email'])
                    ->where('id', '!=', $existingConn->id)
                    ->get();

                foreach ($duplicateExcelConns as $dupConn) {
                    foreach (['structure', 'secondary_structure', 'tertiary_structure'] as $structCol) {
                        if (empty($data[$structCol]) && !empty($dupConn->$structCol)) {
                            $data[$structCol] = $dupConn->$structCol;
                        }
                    }
                    $dupConn->delete();
                }

                $existingConn->update($data);
                $connection = $existingConn->fresh();
            } else {
                $connection = $supplier->connections()->updateOrCreate(
                    ['supplier_id' => $supplier->id, 'type' => $requestedType],
                    $data
                );
            }

            // Gestionar conexión FTP secundaria para órdenes SOLO si la conexión principal NO es FTP/SFTP y el canal FTP está habilitado
            if (!$governance['is_master'] && $requestedType !== 'ftp' && $requestedType !== 'sftp' && $request->has('ftp_orders_enabled')) {
                if ($request->boolean('ftp_orders_enabled') && !empty($validated['ftp_orders_host'])) {
                    $ftpData = [
                        'supplier_id' => $supplier->id,
                        'type'        => 'ftp',
                        'host'        => $validated['ftp_orders_host'],
                        'port'        => !empty($validated['ftp_orders_port']) ? (int) $validated['ftp_orders_port'] : 21,
                        'username'    => $validated['ftp_orders_username'] ?? null,
                        'path'        => $validated['ftp_orders_path'] ?? null,
                        'pasv'        => true,
                        'has_header'  => false,
                    ];
                    if (!empty($validated['ftp_orders_password'])) {
                        $ftpData['password'] = \App\Helpers\FtpCrypt::encrypt($validated['ftp_orders_password']);
                    }
                    $supplier->connections()->updateOrCreate(
                        ['supplier_id' => $supplier->id, 'type' => 'ftp'],
                        $ftpData
                    );
                } elseif (!$request->boolean('ftp_orders_enabled')) {
                    // Si se desmarca explícitamente y la principal no es FTP, eliminar la conexión FTP secundaria
                    $supplier->connections()->where('type', 'ftp')->delete();
                }
            }

            // Si se configuró correo y columna de días de crédito en tenant, conectar al correo y enlazar el último listado
            $creditDaysSynced = 0;
            $creditSyncWarning = null;
            if (!$governance['is_master'] && !empty($connection->credit_days_email) && !empty($connection->credit_days_col)) {
                try {
                    $emailCatalogService = app(\App\Services\Suppliers\SupplierEmailCatalogService::class);
                    $creditDaysSynced = $emailCatalogService->syncCreditDaysFromEmailForSupplier($supplier, $connection);
                } catch (\Throwable $syncEx) {
                    \Illuminate\Support\Facades\Log::warning('Error sincronizando días de crédito al guardar conexión: ' . $syncEx->getMessage(), [
                        'supplier_id' => $supplier->id,
                    ]);
                    $creditSyncWarning = $syncEx->getMessage();
                }
            }

            if ($governance['is_master']) {
                \App\Jobs\PropagateSupplierStructureJob::dispatch(
                    $supplier->id,
                    $requestedType,
                    array_filter([
                        'host' => $connection->host,
                        'port' => $connection->port,
                        'path' => $connection->path,
                        'pasv' => $connection->pasv,
                        'has_header' => $connection->has_header,
                        'credit_days_cod_col' => $connection->credit_days_cod_col ?? null,
                        'credit_days_col' => $connection->credit_days_col ?? null,
                    ], fn ($v) => $v !== null)
                );
            }

            $responseMessage = 'Configuración guardada correctamente.';
            if ($creditDaysSynced > 0) {
                $responseMessage .= " Se enlazaron días de crédito para {$creditDaysSynced} productos desde el correo.";
            } elseif ($creditSyncWarning !== null) {
                $responseMessage .= " (Advertencia al leer correo: {$creditSyncWarning})";
            }

            return response()->json([
                'message'            => $responseMessage,
                'credit_days_synced' => $creditDaysSynced,
                'connection'         => [
                    'id'                  => $connection->id,
                    'type'                => $connection->type,
                    'host'                => $connection->host,
                    'port'                => $connection->port,
                    'username'            => $connection->username,
                    'client_code'         => $connection->client_code ?? null,
                    'path'                => $connection->path,
                    'pasv'                => (bool) $connection->pasv,
                    'has_header'          => (bool) $connection->has_header,
                    'invoice_path'        => $connection->invoice_path,
                    'credit_days_email'   => $connection->credit_days_email ?? null,
                    'credit_days_cod_col' => $connection->credit_days_cod_col ?? null,
                    'credit_days_col'     => $connection->credit_days_col ?? null,
                    'last_connection'     => $connection->last_connection,
                    'has_password'        => !empty($connection->password),
            'password_plain'      => $activeMap['password_plain'] ?? null,
                    'session_token'       => $connection->structure['session_token'] ?? null,
                    'has_session_token'   => !empty($connection->structure['session_token']),
                ],
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Error en saveConnectionConfig: ' . $e->getMessage(), [
                'supplier_id' => $supplier->id,
                'trace'       => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'Error al guardar la configuración: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Prueba la conectividad en tiempo real de una configuración de conexión.
     */
    public function testConnection(SaveConnectionConfigRequest $request, Supplier $supplier)
    {
        $result = $this->supplierActionService->testConnectionConfig($supplier, $request->validated());

        return response()->json([
            'ok'      => $result['ok'],
            'message' => $result['message'],
        ], $result['ok'] ? 200 : 422);
    }

    /**
     * Elimina una configuración de conexión específica (por tipo) de un proveedor.
     */
    public function deleteConnectionConfig(Supplier $supplier, string $type)
    {
        try {
            $deleted = $supplier->connections()->where('type', $type)->delete();

            if ($deleted) {
                return response()->json([
                    'message' => "Conexión de tipo {$type} eliminada correctamente.",
                ]);
            }

            return response()->json([
                'message' => 'No se encontró la conexión especificada.',
            ], 404);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Error al eliminar la conexión: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Valida y guarda un token de sesión de Mafarta/Cobeca para bypass de Cloudflare Turnstile.
     */
    public function testMafartaSessionToken(Request $request, Supplier $supplier)
    {
        $token = $request->input('session_token') ?: $request->input('token');
        if (empty($token)) {
            $conn = $supplier->connections()->where('type', 'mafarta_bot')->first();
            $token = $conn?->structure['session_token'] ?? null;
        }

        if (empty($token)) {
            return response()->json([
                'success' => false,
                'message' => 'No se proporcionó ningún token de sesión para validar.',
            ], 422);
        }

        $scraper = app(\App\Contracts\Suppliers\MafartaScraperServiceInterface::class);
        $clientCode = (int) (preg_replace('/\D/', '', (string) ($request->input('username') ?: '31373')) ?: 31373);
        $result = $scraper->testSessionToken($token, $clientCode);

        if ($result['valid']) {
            if ($request->boolean('save', true)) {
                $conn = $supplier->connections()->where('type', 'mafarta_bot')->first();
                if ($conn) {
                    $struct = $conn->structure ?: [];
                    $struct['session_token'] = trim($token);
                    $conn->structure = $struct;
                    $conn->save();
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Token de sesión de Cobeca validado exitosamente. Conexión establecida con el portal SIC.',
                'documents_count' => $result['documents_count'] ?? 0,
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => $result['message'] ?? 'El token de sesión no es válido o ha expirado en Cobeca.',
        ], 400);
    }

    /**
     * Endpoint público para recibir y persistir de forma desatendida el token desde la extensión de Chrome.
     */
    public function receivePublicMafartaToken(\App\Http\Requests\Supplier\ReceiveMafartaTokenRequest $request)
    {
        $validated = $request->validated();
        $token = trim($validated['token']);

        // Buscar proveedor Mafarta / Cobeca por id o por coincidencia de nombre
        $supplierId = !empty($validated['supplier_id']) ? (int) $validated['supplier_id'] : null;
        $supplier = null;
        if ($supplierId) {
            $supplier = Supplier::find($supplierId);
        }

        if (!$supplier) {
            $supplier = Supplier::where('name', 'LIKE', '%COBECA%')
                ->orWhere('name', 'LIKE', '%MAFARTA%')
                ->first();
        }

        if (!$supplier) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró el proveedor Cobeca/Mafarta en el ERP.',
            ], 404);
        }

        // Validar token contra la API de Cobeca
        $scraper = app(\App\Contracts\Suppliers\MafartaScraperServiceInterface::class);
        $result = $scraper->testSessionToken($token, 31373);

        if (!$result['valid']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'El token no fue aceptado por el portal Cobeca.',
            ], 400);
        }

        // Persistir en connection mafarta_bot
        $conn = $supplier->connections()->where('type', 'mafarta_bot')->first();
        if ($conn) {
            $struct = $conn->structure ?: [];
            $struct['session_token'] = $token;
            $struct['last_token_source'] = 'chrome_extension';
            $struct['last_token_sync_at'] = now()->toDateTimeString();
            $conn->structure = $struct;
            $conn->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Token de sesión recibido y activado en el ERP con éxito.',
            'supplier' => $supplier->name,
            'documents_count' => $result['documents_count'] ?? 0,
        ]);
    }

    /**
     * Alterna o actualiza el estado activo/desactivado de un producto de proveedor.
     */
    public function toggleProductSupplierStatus(ToggleProductSupplierStatusRequest $request, ProductSupplier $productSupplier)
    {
        $validated = $request->validated();
        $status = isset($validated['is_active']) ? (bool) $validated['is_active'] : null;

        $updated = $this->supplierActionService->toggleProductSupplierStatus($productSupplier, $status);

        return response()->json([
            'message' => $updated->is_active
                ? 'Oferta habilitada correctamente.'
                : 'Oferta desactivada correctamente.',
            'product_supplier' => new SupplierProductResource($updated),
        ]);
    }

    /**
     * Alterna o actualiza el estado activo/desactivado de un proveedor.
     */
    public function toggleSupplierStatus(Request $request, Supplier $supplier)
    {
        $status = $request->has('is_active') ? $request->boolean('is_active') : null;

        $updated = $this->supplierActionService->toggleSupplierStatus($supplier, $status);

        return response()->json([
            'message' => $updated->is_active
                ? 'Proveedor habilitado correctamente.'
                : 'Proveedor desactivado correctamente.',
            'supplier' => new SupplierResource($updated),
        ]);
    }

    /**
     * Obtiene los proveedores desactivados.
     */
    public function getDisabledSuppliers(Request $request)
    {
        $suppliers = $this->supplierQueryService->getDisabledSuppliers($request);

        return response()->json([
            'data' => SupplierResource::collection($suppliers)->resolve(),
        ]);
    }

    /**
     * Obtiene el historial de estados de conexión de un proveedor con el detalle de facturas analizadas.
     */
    public function getConnectionHistory(Supplier $supplier)
    {
        $history = \App\Models\SupplierConnectionStatus::where('supplier_id', $supplier->id)
            ->with('user:id,username')
            ->orderBy('id', 'desc')
            ->take(30)
            ->get();

        return response()->json([
            'data' => \App\Http\Resources\SupplierConnectionStatusResource::collection($history),
        ]);
    }

    /**
     * Fusiona dos proveedores, reasignando toda la información al principal y eliminando el secundario.
     *
     * @param MergeSuppliersRequest $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function merge(MergeSuppliersRequest $request)
    {
        try {
            $validated = $request->validated();
            $targetId = (int) $validated['target_supplier_id'];
            $sourceId = (int) $validated['source_supplier_id'];
            $isMasterContext = $request->header('X-Master-Catalog-Context') === '1' || $request->boolean('is_master');

            $mergedSupplier = $this->supplierActionService->mergeSuppliers($targetId, $sourceId);

            $propagation = null;
            $message = 'Proveedores fusionados exitosamente.';
            if ($isMasterContext) {
                $propagation = $this->supplierActionService->propagateMergeToTenants(
                    $targetId,
                    $sourceId,
                    $mergedSupplier->getAttributes()
                );
                $message = sprintf(
                    'Proveedores fusionados en Master y propagados en %d de %d tenant(s).',
                    $propagation['tenants_merged'],
                    $propagation['tenants_checked']
                );
            }

            return response()->json([
                'message' => $message,
                'supplier' => new SupplierResource($mergedSupplier),
                'propagation' => $propagation,
            ]);
        } catch (\Throwable $e) {
            \Log::error('Error al fusionar proveedores: ' . $e->getMessage(), [
                'exception' => $e,
                'request' => $request->all()
            ]);

            return response()->json([
                'message' => 'Error al fusionar los proveedores: ' . $e->getMessage(),
                'error' => config('app.debug') ? $e->getMessage() : null
            ], 500);
        }
    }

    /**
     * Propaga retroactivamente a todos los tenants una fusión de proveedor ya realizada en el Master.
     */
    public function propagateMergeToTenants(PropagateSupplierMergeRequest $request)
    {
        $isMasterContext = $request->header('X-Master-Catalog-Context') === '1' || $request->boolean('is_master');
        if (!$isMasterContext) {
            return response()->json([
                'message' => 'Esta acción solo está disponible en el contexto del Catálogo Master.',
            ], 403);
        }

        try {
            $validated = $request->validated();
            $target = Supplier::findOrFail((int) $validated['target_supplier_id']);

            $result = $this->supplierActionService->propagateMergeToTenants(
                (int) $target->id,
                (int) $validated['source_supplier_id'],
                $target->getAttributes()
            );

            return response()->json([
                'message' => sprintf(
                    'Fusión reparada en %d de %d tenant(s).',
                    $result['tenants_merged'],
                    $result['tenants_checked']
                ),
                'data' => $result,
            ]);
        } catch (\Throwable $e) {
            \Log::error('Error al propagar fusión de proveedores a tenants: ' . $e->getMessage(), [
                'exception' => $e,
                'request' => $request->all(),
            ]);

            return response()->json([
                'message' => 'Error al reparar fusión en tenants: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function compareProduct(
        \App\Http\Requests\Suppliers\CompareProductOffersRequest $request,
        \App\Services\Suppliers\SupplierComparatorService $comparatorService
    ) {
        return ApiResponse::success($comparatorService->compareProductOffers($request->validated()));
    }

    public function bulkQuote(
        \App\Http\Requests\Suppliers\BulkQuoteExcelRequest $request,
        \App\Services\Suppliers\SupplierComparatorService $comparatorService
    ) {
        try {
            $result = $comparatorService->bulkQuoteFromFile($request->file('file'));
            return ApiResponse::success($result);
        } catch (\Throwable $e) {
            return ApiResponse::error('Error al procesar el archivo: ' . $e->getMessage(), [], 422);
        }
    }

    public function bulkQuoteText(
        \App\Http\Requests\Suppliers\BulkQuoteTextRequest $request,
        \App\Services\Suppliers\SupplierComparatorService $comparatorService
    ) {
        return ApiResponse::success($comparatorService->bulkQuoteFromText($request->validated()['raw_text']));
    }

    public function marketHistory(
        \App\Http\Requests\Suppliers\MarketHistoryRequest $request,
        \App\Services\Suppliers\SupplierComparatorService $comparatorService
    ) {
        $validated = $request->validated();

        return ApiResponse::success($comparatorService->getMarketHistory(
            trim((string) $validated['barcode']),
            (bool) ($validated['raw_supplier_price'] ?? false),
            isset($validated['max_weeks']) ? (int) $validated['max_weeks'] : null,
            (bool) ($validated['include_offers'] ?? false)
        ));
    }

    public function rnk1Deviations(
        \Illuminate\Http\Request $request,
        \App\Services\Suppliers\SupplierComparatorService $comparatorService
    ) {
        $days = max(1, min(365, (int) $request->query('days', 30)));
        return ApiResponse::success($comparatorService->getRnk1Deviations($days));
    }

    public function rnk1Ranking(\App\Services\Suppliers\SupplierComparatorService $comparatorService)
    {
        return ApiResponse::success($comparatorService->getRnk1Ranking());
    }

    public function pendingOrdersSummary(\App\Services\Suppliers\SupplierComparatorService $comparatorService)
    {
        return ApiResponse::success($comparatorService->getPendingOrdersSummary());
    }

    public function genericEquivalents(
        \Illuminate\Http\Request $request,
        \App\Services\Suppliers\SupplierComparatorService $comparatorService
    ) {
        return ApiResponse::success($comparatorService->getGenericEquivalents($request->only(['product_id', 'barcode', 'active_ingredient', 'group_id'])));
    }
}
