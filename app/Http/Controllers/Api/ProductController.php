<?php

namespace App\Http\Controllers\Api;

use App\Exports\ProductsExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Product\ApproveProductGroupsAiRequest;
use App\Http\Requests\Product\ProposeProductGroupsAiRequest;
use App\Http\Requests\Product\StoreProductRequest;
use App\Http\Requests\Product\UpdateIncompleteProductRequest;
use App\Http\Requests\Product\UpdateProductRequest;
use App\Http\Requests\Product\UpdateProductGroupRequest;
use App\Http\Requests\Product\BulkActionsProductRequest;
use App\Http\Requests\Product\SearchBarcodeProductRequest;
use App\Http\Requests\Product\MergeProductsRequest;
use App\Http\Resources\IncompleteProductResource;
use App\Http\Resources\ProductGroupAiProposalResource;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\Catalog\MasterCatalogBranchService;
use App\Services\Catalog\MasterCatalogSupplierService;
use App\Services\Catalog\ProductGroupAiProposalService;
use App\Services\Products\MasterProductStatsService;
use App\Services\Products\ProductActionService;
use App\Services\Products\ProductPermissionService;
use App\Services\Products\ProductQueryService;
use App\Services\Products\ProductStatsService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

class ProductController extends Controller
{
    public const MAX_ITEMS_PER_PAGE = 500;

    public function __construct(
        private ProductQueryService $productQueryService,
        private ProductActionService $productActionService,
        private ProductStatsService $productStatsService,
        private MasterProductStatsService $masterProductStatsService,
        private MasterCatalogBranchService $masterCatalogBranchService,
        private MasterCatalogSupplierService $masterCatalogSupplierService,
        private ProductPermissionService $productPermissionService,
        private ProductGroupAiProposalService $productGroupAiProposalService
    ) {
    }

    public function index(Request $request)
    {
        $isMasterContext = $request->header('X-Master-Catalog-Context') === '1'
            || $request->boolean('is_master')
            || config('database.default') === 'master_catalog';

        // Búsqueda directa por ID: evita filtros (q, hasStock, etc.)
        $productId = $request->input('product_id') ?? $request->input('productId') ?? $request->input('id');
        if ($productId && is_numeric($productId)) {
            $product = $this->productQueryService->findByIdForListing(
                (int) $productId,
                $request->boolean('include_sub_recipes'),
                $isMasterContext
            );

            return $product
                ? response()->json(['data' => [new ProductResource($product)], 'total' => 1])
                : response()->json(['data' => [], 'total' => 0]);
        }

        $query = $this->productQueryService->getFilteredQuery($request);
        $perPage = (int) $request->input('itemsPerPage', 10);

        $isLightweight = $request->boolean('lightweight');

        if ($perPage < 1) {
            // Limitar resultados sin paginación a un tope seguro para evitar descargas masivas sin control
            $items = $query->limit(self::MAX_ITEMS_PER_PAGE)->get();
            if ($isMasterContext) {
                $this->masterCatalogBranchService->attachActiveBranches($items);
                $this->masterCatalogSupplierService->attachSupplierAvailability($items);
            } elseif (!$isLightweight) {
                ProductQueryService::attachMasterPhotos($items);
            }
            return response()->json(['data' => ProductResource::collection($items), 'total' => $items->count()]);
        }

        $perPage = min($perPage, self::MAX_ITEMS_PER_PAGE);
        $paginatedResult = $query->paginate($perPage);
        if ($isMasterContext) {
            $this->masterCatalogBranchService->attachActiveBranches($paginatedResult->items());
            $this->masterCatalogSupplierService->attachSupplierAvailability($paginatedResult->items());
        } elseif (!$isLightweight) {
            ProductQueryService::attachMasterPhotos($paginatedResult->items());
        }

        return response()->json([
            'data' => ProductResource::collection($paginatedResult->items()),
            'total' => $paginatedResult->total(),
        ]);
    }

    public function incomplete(Request $request)
    {
        $query = $this->productQueryService->getIncompleteProductsQuery($request);
        $perPage = $request->input('itemsPerPage', 10);

        if ($perPage < 1) {
            $items = $query->get();
            return response()->json([
                'data' => IncompleteProductResource::collection($items),
                'total' => $items->count(),
            ]);
        }
        $paginatedResult = $query->paginate($perPage);
        return response()->json([
            'data' => IncompleteProductResource::collection($paginatedResult->items()),
            'total' => $paginatedResult->total(),
        ]);
    }

    public function withoutGroup(Request $request)
    {
        $query = $this->productQueryService->getProductsWithoutGroupQuery($request);
        $perPage = $request->input('itemsPerPage', 10);

        if ($perPage < 1) {
            $items = $query->get();
            return response()->json([
                'data' => ProductResource::collection($items),
                'total' => $items->count(),
            ]);
        }
        $paginatedResult = $query->paginate($perPage);
        return response()->json([
            'data' => ProductResource::collection($paginatedResult->items()),
            'total' => $paginatedResult->total(),
        ]);
    }

    public function store(StoreProductRequest $request)
    {
        $product = $this->productActionService->createProduct($request->validated());

        return response()->json([
            'message' => 'Producto creado con éxito.',
            'product' => new ProductResource($product),
        ], 201);
    }

    public function updateProducts(UpdateProductRequest $request, Product $product)
    {
        $updatedProduct = $this->productActionService->updateProduct($product, $request->validated());

        return response()->json([
            'message' => 'Producto actualizado con éxito.',
            'product' => new ProductResource($updatedProduct),
        ], 200);
    }

    public function updateIncomplete(UpdateIncompleteProductRequest $request, Product $product)
    {
        $validated = $request->validated();

        $this->productActionService->updateIncompleteFields($product, $validated);

        return response()->json([
            'message' => 'Producto actualizado con éxito.',
        ], 200);
    }

    public function updateProductGroup(UpdateProductGroupRequest $request, Product $product)
    {
        $this->productActionService->updateProductGroup($product, $request->integer('group_id'));

        return response()->json([
            'message' => 'Grupo asignado con éxito.',
        ], 200);
    }

    /**
     * Analiza un lote de productos sin grupo con IA y genera solicitudes de cambio.
     */
    public function proposeGroupsAi(ProposeProductGroupsAiRequest $request): JsonResponse
    {
        $user = $request->user();
        $result = $this->productGroupAiProposalService->proposeForProductsWithoutGroup(
            productIds: (array) ($request->validated('product_ids') ?? []),
            limit: (int) ($request->validated('limit') ?? 20),
            requestedByUserId: $user?->id ? (int) $user->id : null,
            requestedByName: $user?->name ? (string) $user->name : null
        );

        return response()->json([
            'data' => ProductGroupAiProposalResource::collection($result['proposals']),
            'meta' => $result['meta'],
        ]);
    }

    /**
     * Aprueba en lote las propuestas de asignación de grupo desde el modal.
     */
    public function approveGroupsAi(ApproveProductGroupsAiRequest $request): JsonResponse
    {
        $user = $request->user();
        $result = $this->productGroupAiProposalService->approveProposals(
            approvals: (array) $request->validated('approvals'),
            userId: $user?->id ? (int) $user->id : null,
            userName: $user?->name ? (string) $user->name : null
        );

        return response()->json([
            'message' => "Aprobados: {$result['processed']} | Fallidos: {$result['failed']}.",
            'data' => $result,
        ]);
    }

    public function bulkActions(BulkActionsProductRequest $request): JsonResponse
    {
        try {
            $message = $this->productActionService->executeBulkAction(
                $request->input('ids'),
                $request->input('action'),
                $request->input('value')
            );

            return response()->json(['message' => $message]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    public function toggleActive(Product $product): JsonResponse
    {
        $updatedProduct = $this->productActionService->toggleActiveProduct($product);

        return response()->json([
            'message' => 'Estado del producto actualizado con éxito.',
            'is_active' => $updatedProduct->is_active,
        ]);
    }

    public function destroy(Product $product)
    {
        $this->productActionService->deleteProduct($product);
        return response()->noContent();
    }

    public function restore(int $id)
    {
        $product = $this->productActionService->restoreProduct($id);
        return response()->json([
            'message' => 'Producto restaurado con éxito.',
            'product' => new ProductResource($product),
        ]);
    }

    public function toggleScarce(Product $product): JsonResponse
    {
        $updatedProduct = $this->productActionService->toggleScarceProduct($product);
        return response()->json([
            'message' => 'Estado de escasez actualizado con éxito.',
            'is_scarce' => $updatedProduct->is_scarce
        ]);
    }

    public function unassignProductFromGroup(Product $product)
    {
        $wasUnassigned = $this->productActionService->unassignFromGroup($product);

        if (!$wasUnassigned) {
            return response()->json(['message' => 'Este producto no está asignado a ningún grupo.'], 400);
        }

        return response()->noContent();
    }

    public function export(Request $request)
    {
        // Aumentar límites significativamente para reportes grandes
        ini_set('memory_limit', '1024M');
        set_time_limit(600);

        $format = $request->input('format', 'xlsx');
        $canViewCost = $this->productPermissionService->hasCapability($request->user(), 'products.view_cost');
        $canViewPrice = $this->productPermissionService->hasCapability($request->user(), 'products.view_price');
        $businessType = \Illuminate\Support\Facades\Schema::hasTable('general_settings')
            ? strtolower((string) (\App\Models\GeneralSetting::first()?->business_type ?? ''))
            : '';
        $isRestaurant = ($businessType === 'restaurant');
        $isMiniMarket = ($businessType === 'minimarket');
        $isSportsRental = ($businessType === 'sports_rental');
        $isSaasAdmin = ($businessType === 'saas_admin');
        $query = $this->productQueryService->getExportQuery($request, $canViewCost, $canViewPrice);

        if ($format === 'pdf') {
            $products = $query->get();

            $pdf = Pdf::loadView('exports.products-pdf', compact('products', 'canViewCost', 'canViewPrice', 'isRestaurant', 'isMiniMarket', 'isSportsRental', 'isSaasAdmin'))
                ->setPaper('a4', 'landscape')
                ->setOption('isPhpEnabled', false)
                ->setOption('isRemoteEnabled', false);

            return $pdf->download('productos-' . now()->format('Y-m-d') . '.pdf');
        }

        $fileName = 'productos-' . now()->format('Y-m-d') . '.' . $format;
        return Excel::download(new ProductsExport($query, $canViewCost, $canViewPrice, $businessType), $fileName);
    }

    /**
     * Genera habladores de anaquel / etiquetas PDF para los productos seleccionados.
     */
    public function shelfLabels(Request $request)
    {
        if (!$request->user() || !$request->user()->can('viewPrice', Product::class)) {
            abort(403, 'No tienes permiso para ver precios.');
        }

        $validated = $request->validate([
            'product_ids' => ['required', 'array', 'min:1', 'max:200'],
            'product_ids.*' => ['integer', 'exists:products,id'],
            'format' => ['nullable', 'string', 'in:letter,thermal'],
            'currency' => ['nullable', 'string', 'in:USD,COP,BS'],
        ]);

        $format = $validated['format'] ?? 'letter';
        $currency = $validated['currency'] ?? (\App\Models\GeneralSetting::first()?->default_currency ?? 'USD');
        $currency = in_array($currency, ['USD', 'COP', 'BS'], true) ? $currency : 'USD';

        $productsById = Product::with('laboratory:id,name')
            ->whereIn('id', $validated['product_ids'])
            ->get()
            ->keyBy('id');

        $labels = [];
        foreach ($validated['product_ids'] as $id) {
            $product = $productsById->get($id);
            if (!$product || (bool) $product->no_pvp) {
                continue;
            }

            $basePrice = (float) ($product->sale_price ?? 0);
            if ($currency === 'COP' && (float) ($product->price_cop ?? 0) > 0) {
                $basePrice = (float) $product->price_cop;
            } elseif ($currency === 'BS' && (float) ($product->price_bs ?? 0) > 0) {
                $basePrice = (float) $product->price_bs;
            }

            $hasIva = (bool) $product->iva;
            $finalPrice = $hasIva ? ($basePrice * 1.16) : $basePrice;

            $labels[] = [
                'id' => $product->id,
                'name' => $product->name,
                'subtitle' => $product->laboratory?->name ?: ($product->active_ingredient ?: ''),
                'barcode' => $product->barcode ?: ('#' . $product->id),
                'has_iva' => $hasIva,
                'currency' => $currency,
                'formatted_price' => $currency === 'COP'
                    ? 'COP ' . number_format($finalPrice, 0, ',', '.')
                    : ($currency === 'BS'
                        ? 'Bs. ' . number_format($finalPrice, 2, ',', '.')
                        : '$' . number_format($finalPrice, 2, '.', ',')),
            ];
        }

        if (empty($labels)) {
            return response()->json([
                'message' => 'Los insumos marcados como NO PVP no tienen precio de venta para habladores.',
            ], 422);
        }

        $pdf = Pdf::loadView('pdf.shelf_labels', [
            'labels' => $labels,
            'format' => $format,
            'currency' => $currency,
        ]);

        if ($format === 'thermal') {
            $pdf->setPaper([0, 0, 226.77, 841.89], 'portrait');
        } else {
            $pdf->setPaper('letter', 'portrait');
        }

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="habladores-anaquel-' . $format . '.pdf"',
        ]);
    }

    public function getStock(Product $product): JsonResponse
    {
        return response()->json($this->productQueryService->getPhysicalStockSummary($product));
    }

    public function getProductAll(Request $request)
    {
        $query = Product::query();
        if ($request->filled('sortBy') && $request->filled('orderBy')) {
            $query->orderBy($request->sortBy, $request->orderBy);
        } else {
            $query->orderBy('name', 'asc');
        }
        $perPage = $request->input('itemsPerPage', 10);
        $paginatedResult = $query->paginate($perPage);
        return response()->json(['data' => $paginatedResult->items(), 'total' => $paginatedResult->total()]);
    }

    public function searchByBarcode(SearchBarcodeProductRequest $request)
    {
        $product = $this->productQueryService->searchBarcodeProduct($request);
        if ($product) {
            return response()->json([
                'data' => new ProductResource($product),
                'message' => 'Producto encontrado',
            ]);
        }

        return response()->json([
            'data' => null,
            'message' => 'Producto no encontrado',
        ]);
    }

    public function getProducts(): JsonResponse
    {
        try {
            $formattedProducts = $this->productQueryService->getProductsForPos();

            return response()->json([
                'success' => true,
                'data' => $formattedProducts,
                'total' => $formattedProducts->count(),
                'message' => 'Productos obtenidos exitosamente',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener los productos: ' . $e->getMessage(),
                'data' => [],
            ], 500);
        }
    }

    /**
     * Obtener productos para autocomplete (para usar en packs).
     */
    public function forAutocomplete(): JsonResponse
    {
        try {
            $filteredProducts = $this->productQueryService->getAutocompleteProducts(
                request()->query('q'),
                request()->boolean('include_sub_recipes')
            );

            return response()->json([
                'success' => true,
                'data' => $filteredProducts,
                'total' => $filteredProducts->count(),
                'message' => 'Productos para autocomplete obtenidos exitosamente',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener productos para autocomplete: ' . $e->getMessage(),
                'data' => [],
            ], 500);
        }
    }

    /**
     * Obtener productos próximos a expirar (sin parámetros).
     */
    public function expiringSoon(): JsonResponse
    {
        try {
            $formattedProducts = $this->productQueryService->getExpiringSoonProducts();

            return response()->json([
                'success' => true,
                'data' => $formattedProducts,
                'total' => $formattedProducts->count(),
                'message' => 'Productos próximos a expirar obtenidos exitosamente',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener productos próximos a expirar: ' . $e->getMessage(),
                'data' => [],
            ], 500);
        }
    }

    public function getInventoryValue(Request $request)
    {
        $inventoryValue = $this->productQueryService->calculateInventoryValue();

        return response()->json([
            'data' => [
                'total_value' => $inventoryValue,
                'currency' => 'USD',
                'calculated_at' => now()->toISOString()
            ],
            'message' => 'Valor del inventario calculado con éxito.'
        ], 200);
    }

    public function kpis(Request $request): JsonResponse
    {
        $canViewCost = $request->user()?->can('viewCost', Product::class) ?? false;
        $isMasterContext = $request->header('X-Master-Catalog-Context') === '1'
            || $request->boolean('is_master')
            || config('database.default') === 'master_catalog';

        return response()->json([
            'data' => $this->productQueryService->getInventoryKpis($canViewCost, $isMasterContext),
        ]);
    }

    public function merge(MergeProductsRequest $request)
    {
        try {
            $result = $this->productActionService->mergeProducts(
                $request->integer('product_id_1'),
                $request->integer('product_id_2'),
                $request->integer('keep_product_id')
            );

            return response()->json($result, 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Obtener estadísticas de ventas del producto.
     */
    public function getStats(Request $request, Product $product): JsonResponse
    {
        try {
            $canViewPrice = $request->user()?->can('viewPrice', Product::class) ?? false;
            $isMasterContext = $request->header('X-Master-Catalog-Context') === '1'
                || $request->boolean('is_master')
                || \Illuminate\Support\Facades\DB::getDefaultConnection() === 'master_catalog';

            $stats = $isMasterContext
                ? $this->masterProductStatsService->getAggregatedSalesStats($product, $canViewPrice)
                : $this->productStatsService->getProductSalesStats($product, $canViewPrice);

            return response()->json([
                'success' => true,
                'data' => $stats,
                'message' => 'Estadísticas obtenidas exitosamente'
            ]);
        } catch (\Throwable $e) {
            Log::error('Error al obtener estadísticas del producto', [
                'product_id' => $product->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error interno al obtener estadísticas del producto.'
            ], 500);
        }
    }

    /**
     * Obtiene el historial de cambios de costo y precio de venta con blindaje por permisos.
     */
    public function priceHistory(Request $request, Product $product): JsonResponse
    {
        $canViewCost = $request->user()?->can('viewCost', Product::class) ?? false;
        $canViewPrice = $request->user()?->can('viewPrice', Product::class) ?? false;
        $isMasterContext = $request->header('X-Master-Catalog-Context') === '1'
            || $request->boolean('is_master')
            || \Illuminate\Support\Facades\DB::getDefaultConnection() === 'master_catalog';

        $result = $isMasterContext
            ? $this->masterProductStatsService->getAggregatedPriceHistory($product, $canViewCost, $canViewPrice)
            : $this->productQueryService->getProductPriceHistory($product, $canViewCost, $canViewPrice);

        return response()->json([
            'success' => true,
            'data' => $result['data'],
            'summary' => $result['summary'],
        ]);
    }

    /**
     * Obtiene bajo demanda el resumen regulatorio y de riesgo de lotes del producto.
     */
    public function regulatorySummary(Request $request, Product $product): JsonResponse
    {
        $canViewCost = $request->user()?->can('viewCost', Product::class) ?? false;
        $isMasterContext = $request->header('X-Master-Catalog-Context') === '1'
            || $request->boolean('is_master')
            || \Illuminate\Support\Facades\DB::getDefaultConnection() === 'master_catalog';

        $summary = $isMasterContext
            ? $this->masterProductStatsService->getAggregatedRegulatorySummary($product, $canViewCost)
            : $this->productStatsService->getProductRegulatorySummary($product, $canViewCost);

        return response()->json([
            'success' => true,
            'data' => $summary,
        ]);
    }

    /**
     * Obtiene rentabilidad y comparativo de droguerías del producto (solo farmacia y con permiso de costo).
     */
    public function profitability(Request $request, Product $product): JsonResponse
    {
        $canViewCost = $request->user()?->can('viewCost', Product::class) ?? false;

        if (!$canViewCost) {
            return response()->json([
                'success' => false,
                'message' => 'No autorizado para visualizar costos.',
            ], 403);
        }

        $isMasterContext = $request->header('X-Master-Catalog-Context') === '1'
            || $request->boolean('is_master')
            || \Illuminate\Support\Facades\DB::getDefaultConnection() === 'master_catalog';

        $data = $isMasterContext
            ? $this->masterProductStatsService->getAggregatedProfitabilityAndMarket($product)
            : $this->productStatsService->getProfitabilityAndMarket($product);

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Obtener el número correlativo siguiente para el lote de un producto.
     */
    public function getNextLotNumber(Product $product): JsonResponse
    {
        try {
            return response()->json([
                'success' => true,
                'next_lot_number' => $this->productQueryService->getNextLotNumber($product),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al calcular el siguiente número de lote: ' . $e->getMessage(),
            ], 500);
        }
    }
}

