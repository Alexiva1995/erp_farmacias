<?php

namespace App\Http\Controllers\Api;

use App\Exports\ProductLotsExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Lots\BatchUpdateLotRequest;
use App\Http\Requests\Lots\StoreLotRequest;
use App\Http\Requests\Lots\UpdateLotRequest;
use App\Http\Resources\ProductLotResource;
use App\Models\GeneralSetting;
use App\Models\Product;
use App\Models\ProductLot;
use App\Services\Lots\LotActionService;
use App\Services\Lots\LotQueryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;

class LotController extends Controller
{
    public function __construct(
        private LotQueryService $lotQueryService,
        private LotActionService $lotActionService
    ) {
    }

    /**
     * Verifica que el módulo de lotes esté habilitado para la vertical actual usando caché tenant-aware.
     */
    private function ensureLotsEnabled(): void
    {
        $isTenant = function_exists('tenancy') && tenancy()->initialized;
        $isMaster = !$isTenant || (bool) (tenancy()->tenant?->is_master ?? false);

        // En contexto Master permitir siempre el acceso al módulo de lotes y optimización
        if ($isMaster) {
            return;
        }

        $tenantId = (string) tenancy()->tenant?->id;

        $config = Cache::remember("lots_enabled_guard:{$tenantId}", 60, function () {
            $setting = GeneralSetting::query()->select(['enable_lots', 'business_type'])->first();
            $businessType = $setting?->business_type
                ?? (function_exists('tenancy') ? tenancy()->tenant?->vertical : null);

            return [
                'enable_lots' => $setting?->enable_lots ?? true,
                'business_type' => $businessType,
            ];
        });

        if ($config['enable_lots'] === false || in_array($config['business_type'], ['sports_rental', 'saas_admin'], true)) {
            abort(403, 'El módulo de lotes está deshabilitado para esta vertical.');
        }
    }

    public function index(Request $request)
    {
        $this->ensureLotsEnabled();
        Gate::authorize('viewAny', ProductLot::class);

        $query = $this->lotQueryService->getFilteredQuery($request);

        $perPage = (int) $request->get('itemsPerPage', 10);

        if ($perPage < 1) {
            $items = ProductLotResource::collection($query->get())->resolve($request);

            return response()->json([
                'data' => [
                    'data' => $items,
                    'total' => count($items),
                ],
            ]);
        }

        $paginated = $query->paginate($perPage);

        return response()->json([
            'data' => [
                'data' => ProductLotResource::collection($paginated->items())->resolve($request),
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ]);
    }

    /**
     * Devuelve los KPIs del cintillo de lotes calculados en una sola consulta agregada.
     */
    public function kpis()
    {
        $this->ensureLotsEnabled();
        Gate::authorize('viewAny', ProductLot::class);

        return response()->json([
            'data' => $this->lotQueryService->getKpis(),
        ]);
    }

    /**
     * Exporta los lotes filtrados en formato Excel (xlsx/csv) o PDF con columnas dinámicas y blindaje de costos.
     */
    public function export(Request $request)
    {
        $this->ensureLotsEnabled();
        Gate::authorize('export', ProductLot::class);

        ini_set('memory_limit', '512M');
        set_time_limit(300);

        if (!$request->filled('sortBy')) {
            $request->merge([
                'sortBy' => 'expiration_date',
                'orderBy' => 'asc',
            ]);
        }

        $canViewCost = $request->user()?->can('viewCost', Product::class) ?? false;

        $setting = GeneralSetting::query()
            ->select(['app_name', 'business_type', 'enable_locations', 'enable_expirations', 'enable_variations'])
            ->first();

        $businessType = $setting?->business_type
            ?? (function_exists('tenancy') ? tenancy()->tenant?->vertical : null)
            ?? 'pharmacy';

        $isRestaurant = $businessType === 'restaurant';
        $isMiniMarket = $businessType === 'minimarket';
        $labLabel = in_array($businessType, ['minimarket', 'restaurant', 'sports_rental'], true)
            ? 'Marca'
            : 'Laboratorio';
        $showVariant = $isMiniMarket || (bool) ($setting?->enable_variations ?? false);
        $showLocation = ($setting?->enable_locations ?? true) && !$isMiniMarket;
        $showExpiration = $setting?->enable_expirations ?? true;

        $verticalNames = [
            'pharmacy' => 'Farmacia',
            'restaurant' => 'Restaurante',
            'minimarket' => 'Minimarket',
            'sports_rental' => 'Alquiler Deportivo',
            'saas_admin' => 'Administración SaaS',
        ];
        $companyFallback = $setting?->app_name ?: ($verticalNames[$businessType] ?? 'Tova ERP');

        $query = $this->lotQueryService->getFilteredQuery($request);
        $format = strtolower((string) $request->input('format', 'xlsx'));

        if ($format === 'pdf') {
            $pdfLimit = 2000;
            $lots = (clone $query)->limit($pdfLimit + 1)->get();
            $reachedPdfLimit = $lots->count() > $pdfLimit;

            if ($reachedPdfLimit) {
                $lots = $lots->take($pdfLimit);
            }

            $reportTitle = 'Reporte de Lotes (FEFO)';

            $pdfContent = Pdf::loadView('exports.product-lots-pdf', compact(
                'lots',
                'reportTitle',
                'canViewCost',
                'labLabel',
                'showVariant',
                'showLocation',
                'showExpiration',
                'isRestaurant',
                'companyFallback',
                'reachedPdfLimit',
                'pdfLimit'
            ))->setPaper('a4', 'landscape');

            return $pdfContent->download('reporte-lotes-' . now()->format('Y-m-d') . '.pdf');
        }

        $allowedFormat = $format === 'csv' ? 'csv' : 'xlsx';
        $fileName = 'reporte-lotes-' . now()->format('Y-m-d') . '.' . $allowedFormat;

        return Excel::download(
            new ProductLotsExport(
                query: $query,
                canViewCost: $canViewCost,
                labLabel: $labLabel,
                showVariant: $showVariant,
                showLocation: $showLocation,
                showExpiration: $showExpiration,
                isRestaurant: $isRestaurant
            ),
            $fileName
        );
    }

    public function store(StoreLotRequest $request)
    {
        $this->ensureLotsEnabled();
        Gate::authorize('create', ProductLot::class);

        try {
            $lot = $this->lotActionService->createLot($request->validated());
            $lot->loadMissing(['product.laboratory', 'product.origin', 'supplier', 'variant']);

            return response()->json([
                'message' => 'Lote creado correctamente',
                'data' => (new ProductLotResource($lot))->resolve($request),
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'Error de validación al crear el lote.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error interno del servidor al crear el lote.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function update(UpdateLotRequest $request, ProductLot $productLot)
    {
        $this->ensureLotsEnabled();
        Gate::authorize('update', $productLot);

        try {
            $updatedLot = $this->lotActionService->updateLot($productLot, $request->validated());
            $updatedLot->loadMissing(['product.laboratory', 'product.origin', 'supplier', 'variant']);

            return response()->json([
                'message' => 'Lote actualizado correctamente',
                'data' => (new ProductLotResource($updatedLot))->resolve($request),
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => 'Error de validación al actualizar el lote.',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error interno del servidor al actualizar el lote.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function destroy(ProductLot $productLot)
    {
        $this->ensureLotsEnabled();
        Gate::authorize('delete', $productLot);

        try {
            $this->lotActionService->deleteLot($productLot);

            return response()->json([
                'message' => 'Lote eliminado correctamente',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error interno del servidor al eliminar el lote.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function batchUpdate(BatchUpdateLotRequest $request)
    {
        $this->ensureLotsEnabled();
        Gate::authorize('update', ProductLot::class);

        try {
            $result = $this->lotActionService->batchUpdateLots($request->validated());

            if (isset($result['errors'])) {
                return response()->json([
                    'message' => 'Algunos lotes tienen errores de validación.',
                    'errors' => $result['errors'],
                ], 422);
            }

            return response()->json([
                'message' => 'Lotes procesados correctamente.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error interno del servidor al procesar los lotes.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function getProductsPendingLotification(Request $request)
    {
        $this->ensureLotsEnabled();
        Gate::authorize('viewAny', ProductLot::class);

        $query = $this->lotQueryService->getProductsPendingLotificationQuery($request);
        $perPage = (int) $request->input('itemsPerPage', 10);

        if ($perPage < 1) {
            $items = $query->get();

            return response()->json([
                'data' => $items,
                'total' => $items->count(),
            ]);
        }

        $paginatedResult = $query->paginate($perPage);

        return response()->json([
            'data' => $paginatedResult->items(),
            'total' => $paginatedResult->total(),
        ]);
    }

    public function availableSuppliers()
    {
        $this->ensureLotsEnabled();
        Gate::authorize('viewAny', ProductLot::class);

        $suppliers = $this->lotQueryService->getAvailableSuppliers();

        return response()->json([
            'data' => $suppliers,
        ]);
    }

    /**
     * Obtener todos los lotes de un producto específico.
     */
    public function getProductLots(Request $request, $productId)
    {
        $this->ensureLotsEnabled();
        Gate::authorize('viewAny', ProductLot::class);

        try {
            $product = Product::query()
                ->select([
                    'id',
                    'name',
                    'active_ingredient',
                    'presentation',
                    'unit_of_measure',
                    'stock',
                    'laboratory_id',
                    'origin_id',
                ])
                ->where('id', $productId)
                ->where(function ($q) {
                    $q->where('is_sub_recipe', false)->orWhereNull('is_sub_recipe');
                })
                ->first();
            if (!$product) {
                return response()->json([
                    'message' => 'Producto no encontrado.',
                ], 404);
            }

            $lots = ProductLot::with(['product.laboratory', 'product.origin', 'supplier', 'variant'])
                ->where('product_id', $productId)
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'data' => [
                    'data' => ProductLotResource::collection($lots)->resolve($request),
                    'product' => [
                        'id' => $product->id,
                        'name' => $product->name,
                        'active_ingredient' => $product->active_ingredient,
                        'presentation' => $product->presentation,
                        'unit_of_measure' => $product->unit_of_measure,
                        'stock' => (float) $product->stock,
                        'laboratory_id' => $product->laboratory_id,
                        'origin_id' => $product->origin_id,
                    ],
                    'total' => $lots->count(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al obtener los lotes del producto.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Método adicional para obtener información de stock disponible para un producto.
     */
    public function getAvailableStock(Request $request, $productId)
    {
        $this->ensureLotsEnabled();
        Gate::authorize('viewAny', ProductLot::class);

        try {
            $product = Product::query()
                ->select(['id', 'stock'])
                ->where('id', $productId)
                ->where(function ($q) {
                    $q->where('is_sub_recipe', false)->orWhereNull('is_sub_recipe');
                })
                ->first();
            if (!$product) {
                return response()->json([
                    'message' => 'Producto no encontrado.',
                ], 404);
            }

            $currentLotsSum = ProductLot::where('product_id', $productId)->sum('quantity');
            $availableStock = max(0, $product->stock - $currentLotsSum);

            return response()->json([
                'data' => [
                    'product_id' => $productId,
                    'product_stock' => $product->stock,
                    'lots_sum' => $currentLotsSum,
                    'available_stock' => $availableStock,
                    'has_discrepancy' => $currentLotsSum != $product->stock,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al obtener información de stock.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function deleteLotsWithZeroQuantity()
    {
        $this->ensureLotsEnabled();
        Gate::authorize('delete', ProductLot::class);

        try {
            $deletedCount = $this->lotActionService->deleteLotsWithZeroQuantity();

            return response()->json([
                'message' => "Se eliminaron {$deletedCount} lotes con cantidad 0.",
                'deleted_count' => $deletedCount,
            ]);
        } catch (\Exception $e) {
            $errorDetails = [
                'message' => $e->getMessage(),
                'code' => $e->getCode(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ];

            // Si hay una excepción previa, agregar sus detalles
            if ($e->getPrevious()) {
                $previous = $e->getPrevious();
                $errorDetails['previous'] = [
                    'message' => $previous->getMessage(),
                    'code' => $previous->getCode(),
                    'file' => $previous->getFile(),
                    'line' => $previous->getLine(),
                ];
            }

            Log::error('Error al eliminar lotes con cantidad 0', $errorDetails);

            // Construir mensaje de error más descriptivo
            $errorMessage = 'Error al eliminar los lotes con cantidad 0.';
            if (str_contains($e->getMessage(), 'foreign key constraint')) {
                $errorMessage .= ' El lote está siendo referenciado por otros registros (expirations, inventory_movements, etc.).';
            } elseif (str_contains($e->getMessage(), 'SQLSTATE')) {
                $errorMessage .= ' Error de base de datos: ' . $e->getMessage();
            } else {
                $errorMessage .= ' ' . $e->getMessage();
            }

            return response()->json([
                'message' => $errorMessage,
                'error' => $e->getMessage(),
                'details' => config('app.debug') ? $errorDetails : null,
            ], 500);
        }
    }

    public function lotsWithoutLocation(Request $request)
    {
        $this->ensureLotsEnabled();
        Gate::authorize('viewAny', ProductLot::class);

        $query = $this->lotQueryService->getLotsWithoutLocationQuery($request);
        $perPage = $request->input('itemsPerPage', 10);

        if ($perPage < 1) {
            $items = $query->get();
            $data = $items->map(fn ($lot) => $this->mapLotWithoutLocationToProductId($lot, $request));

            return response()->json(['data' => ['data' => $data, 'total' => $data->count()]]);
        }

        $paginatedResult = $query->paginate($perPage);
        $data = collect($paginatedResult->items())->map(fn ($lot) => $this->mapLotWithoutLocationToProductId($lot, $request));

        return response()->json([
            'data' => ['data' => $data->values()->all(), 'total' => $paginatedResult->total()],
        ]);
    }

    /**
     * Devuelve el historial sanitario de cambios de estado de un lote y su factura de origen.
     */
    public function statusLogs(ProductLot $productLot)
    {
        $this->ensureLotsEnabled();
        Gate::authorize('viewAny', ProductLot::class);

        $productLot->load([
            'product:id,name',
            'invoice:id,invoice_number,control_number,received_date',
        ]);

        $logs = $productLot->statusLogs()
            ->with('user:id,username')
            ->get()
            ->map(function ($log) {
                return [
                    'id' => $log->id,
                    'old_status' => $log->old_status,
                    'new_status' => $log->new_status,
                    'reason' => $log->reason,
                    'quantity_snapshot' => (float) $log->quantity_snapshot,
                    'user_name' => $log->user?->name ?? 'Sistema',
                    'created_at' => $log->created_at?->format('Y-m-d H:i:s'),
                ];
            })
            ->values();

        $invoice = $productLot->invoice;

        return response()->json([
            'data' => [
                'lot' => [
                    'id' => $productLot->id,
                    'lot_number' => $productLot->lot_number,
                    'product_name' => $productLot->product?->name,
                    'status' => $productLot->status ?? 'available',
                    'status_reason' => $productLot->status_reason,
                    'quantity' => (float) $productLot->quantity,
                    'invoice_id' => $productLot->invoice_id,
                    'invoice_reference' => $invoice
                        ? ($invoice->invoice_number ?: $invoice->control_number ?: "#{$invoice->id}")
                        : null,
                ],
                'logs' => $logs,
            ],
        ]);
    }

    /**
     * Expone id como product_id y el id del lote como lot_id para la vista lotes sin ubicación.
     */
    private function mapLotWithoutLocationToProductId(ProductLot $lot, Request $request): array
    {
        $arr = (new ProductLotResource($lot))->resolve($request);
        $arr['lot_id'] = $arr['id'];
        $arr['id'] = $lot->product_id;

        return $arr;
    }
}
