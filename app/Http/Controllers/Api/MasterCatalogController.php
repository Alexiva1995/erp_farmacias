<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Catalog\MasterCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MasterCatalogController extends Controller
{
    public function __construct(
        protected MasterCatalogService $masterCatalogService
    ) {}

    /**
     * Buscar producto en el catálogo maestro por código de barra.
     */
    public function lookup(Request $request): JsonResponse
    {
        $barcode = (string) $request->query('barcode', '');
        $result = $this->masterCatalogService->lookupByBarcode($barcode);

        return response()->json($result);
    }

    /**
     * Buscar múltiples productos en el catálogo maestro por lista de códigos de barra (Bulk Lookup).
     */
    public function lookupBulk(Request $request): JsonResponse
    {
        $barcodes = (array) ($request->input('barcodes') ?? []);
        $results = $this->masterCatalogService->lookupBulk($barcodes);

        return response()->json([
            'success' => true,
            'data'    => $results,
        ]);
    }

    /**
     * Exportar en lote laboratorios, categorías, orígenes, grupos y proveedores hacia farmacias esclavas.
     */
    public function bulkExport(Request $request): JsonResponse
    {
        $entities = explode(',', (string) $request->query('entities', 'laboratories,origins,groups,categories,suppliers'));
        $data = $this->masterCatalogService->exportEntities($entities);

        return response()->json([
            'success' => true,
            'data'    => $data,
        ]);
    }

    /**
     * Registrar un producto nuevo en el catálogo maestro y obtener ID oficial.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name'              => 'required|string|max:255',
            'barcode'           => 'nullable|string|max:100',
            'active_ingredient' => 'nullable|string|max:255',
            'laboratory_name'   => 'nullable|string|max:255',
            'laboratory_id'     => 'nullable|integer',
            'origin_name'       => 'nullable|string|max:255',
            'origin_id'         => 'nullable|integer',
            'category_name'     => 'nullable|string|max:255',
            'category_id'       => 'nullable|integer',
            'description'       => 'nullable|string',
            'presentation'      => 'nullable|string|max:255',
            'unit_of_measure'   => 'nullable|string|max:100',
            'photo_url'         => 'nullable|string',
            'unit_cost'         => 'nullable|numeric',
            'sale_price'        => 'nullable|numeric',
            'psychotropic'      => 'nullable|boolean',
            'iva'               => 'nullable',
        ]);

        $result = $this->masterCatalogService->registerMasterProduct($data);

        return response()->json($result, $result['created'] ? 201 : 200);
    }

    /**
     * Registrar o asegurar un laboratorio en el catálogo maestro.
     */
    public function storeLaboratory(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name'      => 'required|string|max:255',
            'group_id'  => 'nullable|integer',
            'parent_id' => 'nullable|integer',
        ]);

        $result = $this->masterCatalogService->registerMasterLaboratory($data);

        return response()->json($result, $result['created'] ? 201 : 200);
    }

    /**
     * Registrar o asegurar un grupo en el catálogo maestro.
     */
    public function storeGroup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
        ]);

        $result = $this->masterCatalogService->registerMasterGroup($data);

        return response()->json($result, $result['created'] ? 201 : 200);
    }

    /**
     * Registrar o asegurar un proveedor en el catálogo maestro.
     */
    public function storeSupplier(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name'             => 'required|string|max:255',
            'social_reason'    => 'nullable|string|max:255',
            'rif'              => 'nullable|string|max:50',
            'sales_phone'      => 'nullable|string|max:50',
            'collections_phone'=> 'nullable|string|max:50',
            'credit_days'      => 'nullable|integer',
            'dispatch_days'    => 'nullable|array',
            'order_days'       => 'nullable|array',
            'payment_method'   => 'nullable|string|max:50',
            'cash_payment'     => 'nullable|boolean',
            'charges_igtf'     => 'nullable|boolean',
        ]);

        $result = $this->masterCatalogService->registerMasterSupplier($data);

        return response()->json($result, $result['created'] ? 201 : 200);
    }

    /**
     * Registrar o asegurar un origen en el catálogo maestro.
     */
    public function storeOrigin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
        ]);

        $result = $this->masterCatalogService->registerMasterOrigin($data);

        return response()->json($result, $result['created'] ? 201 : 200);
    }

    /**
     * Registrar o asegurar una categoría en el catálogo maestro.
     */
    public function storeCategory(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
        ]);

        $result = $this->masterCatalogService->registerMasterCategory($data);

        return response()->json($result, $result['created'] ? 201 : 200);
    }

    /**
     * Sincronizar un lote de imágenes de productos master desde Farmatodo por código de barras.
     */
    public function syncFarmatodoImages(\App\Services\Products\FarmatodoImageSyncService $syncService): JsonResponse
    {
        set_time_limit(120);

        try {
            $stats = $syncService->syncMissingImages(limit: 20, force: false, dryRun: false);
        } catch (\RuntimeException $e) {
            \Illuminate\Support\Facades\Log::warning('MasterCatalogController::syncFarmatodoImages: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Catálogo Maestro no disponible para sincronizar imágenes.',
            ], 503);
        }

        return response()->json([
            'message' => $stats['aborted']
                ? 'Sincronización pausada por límite de peticiones en origen.'
                : 'Lote de imágenes sincronizado.',
            'data' => $stats,
        ]);
    }

    /**
     * Despacha en cola la consolidación de catálogos hacia tovaerp_master y la homologación de IDs en cascada.
     */
    public function consolidateHomologate(): JsonResponse
    {
        $cacheKey = \App\Jobs\ConsolidateHomologateMasterCatalogJob::STATUS_CACHE_KEY;
        $current = \Illuminate\Support\Facades\Cache::get($cacheKey, []);
        $currentStatus = $current['status'] ?? 'idle';

        if (in_array($currentStatus, ['queued', 'running'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Ya hay una consolidación y homologación en curso.',
                'data'    => $current,
            ], 409);
        }

        $queuedState = [
            'status'      => 'queued',
            'started_at'  => now()->toIso8601String(),
            'finished_at' => null,
            'message'     => 'Consolidación y homologación encolada. Procesando en segundo plano...',
            'report'      => [],
            'log'         => '',
        ];

        \Illuminate\Support\Facades\Cache::put($cacheKey, $queuedState, now()->addHours(2));
        \App\Jobs\ConsolidateHomologateMasterCatalogJob::dispatch();

        return response()->json([
            'success' => true,
            'message' => $queuedState['message'],
            'data'    => $queuedState,
        ], 202);
    }

    /**
     * Consulta el estado y último reporte del proceso de consolidación y homologación global.
     */
    public function consolidateHomologateStatus(): JsonResponse
    {
        $state = \Illuminate\Support\Facades\Cache::get(
            \App\Jobs\ConsolidateHomologateMasterCatalogJob::STATUS_CACHE_KEY,
            [
                'status'      => 'idle',
                'started_at'  => null,
                'finished_at' => null,
                'message'     => '',
                'report'      => [],
                'log'         => '',
            ]
        );

        return response()->json([
            'success' => true,
            'data'    => $state,
        ]);
    }
}

