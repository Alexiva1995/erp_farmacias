<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\InsufficientStockException;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Quotation;
use App\Services\Quotation\QuotationActionService;
use App\Services\Quotation\QuotationQueryService;
use App\Services\Order\OrderQueryService;
use App\Services\Order\OrderActionService;
use App\Models\Product;
use App\Http\Requests\StoreQuotationRequest;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class QuotationController extends Controller
{
    public function __construct(
        private QuotationQueryService $quotationQueryService,
        private QuotationActionService $quotationActionService,
        private OrderQueryService $orderQueryService,
        private OrderActionService $orderActionService,
    ) {
    }

    public function index(Request $request)
    {
        $perPage = (int) $request->input('itemsPerPage', 10);
        $page    = max(1, (int) $request->input('page', 1));

        $countQuery = $this->orderQueryService->getCountQueryProduct($request);
        $total = $countQuery->count();

        $dataQuery = $this->orderQueryService->getFilteredQueryProduct($request);

        if ($perPage < 1) {
            $items = $dataQuery->get();
            $this->orderActionService->applyGeneralPromotionsToProducts($items);
            return response()->json(['data' => $items, 'total' => $items->count()]);
        }

        $offset = ($page - 1) * $perPage;
        $items = $dataQuery->skip($offset)->take($perPage)->get();

        // Aplicar promociones generales activas
        $this->orderActionService->applyGeneralPromotionsToProducts($items);

        return response()->json([
            'data'  => $items,
            'total' => $total,
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreQuotationRequest $request)
    {
        try {
            $quotation = $this->quotationActionService->createQuotation($request->validated());
            return response()->json([
                'message'   => 'Cotización guardada exitosamente.',
                'quotation' => new \App\Http\Resources\QuotationResource($quotation),
            ], 201);
        } catch (InsufficientStockException $e) {
            return $e->render($request);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Exception $e) {
            Log::error('Error al procesar solicitud de creación de cotización en el controlador: ' . $e->getMessage(), [
                'request_data' => $request->validated(),
                'trace'        => $e->getTraceAsString(),
            ]);
            return response()->json([
                'message' => 'Ocurrió un error al guardar la cotización. Por favor, inténtalo de nuevo.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show($productId)
    {
        try {
            $product = Product::find($productId);

            if (!$product) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Producto no encontrado.',
                ], 404);
            }

            $detailedProduct = $this->quotationActionService->loadProductDetails($product);

            if (!$detailedProduct) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Error al cargar los detalles del producto.',
                ], 500);
            }

            $productArray = $detailedProduct->toArray();

            if (!isset($productArray['valid_stock_sum'])) {
                $productArray['valid_stock_sum'] = $detailedProduct->getAttribute('valid_stock_sum') ?? 0;
            }

            return response()->json($productArray);
        } catch (\Exception $e) {
            Log::error('Error loading product details: ' . $e->getMessage(), [
                'product_id' => $productId,
                'trace'      => $e->getTraceAsString(),
            ]);
            return response()->json([
                'status'  => 'error',
                'message' => 'Error al cargar los detalles del producto: ' . $e->getMessage(),
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function showProducts(int|string $quotationId)
    {
        $rawId = trim((string) $quotationId);
        if (!ctype_digit($rawId) || (int) $rawId <= 0) {
            return response()->json(['message' => 'Quotation not found'], 404);
        }

        $quotationId = (int) $rawId;
        $quotation = $this->quotationActionService->getProducts($quotationId);

        if (!$quotation) {
            return response()->json(['message' => 'Quotation not found'], 404);
        }

        $quotation->load(['client', 'creator', 'lockedBy', 'products.product', 'products.dish']);

        $status = $quotation->status instanceof \App\Enums\QuotationStatus
            ? $quotation->status
            : (\App\Enums\QuotationStatus::tryFrom((string) ($quotation->status ?? 'open')) ?? \App\Enums\QuotationStatus::OPEN);

        return response()->json([
            'quotation_id' => $quotation->id,
            'currency'     => Quotation::normalizeCurrencyForApi($quotation->currency),
            'status'       => $status->value,
            'status_label' => $status->label(),
            'notes'        => $quotation->notes,
            'products'     => \App\Http\Resources\QuotationProductResource::collection($quotation->products),
            'client'       => $quotation->client,
        ]);
    }

    /**
     * Actualizar una precotización existente (solo si no está cobrada).
     */
    public function update(StoreQuotationRequest $request, int|string $id)
    {
        $rawId = trim((string) $id);
        if (!ctype_digit($rawId) || (int) $rawId <= 0) {
            return response()->json(['message' => 'Cotización no encontrada.'], 404);
        }

        try {
            $quotation = $this->quotationActionService->updateQuotation((int) $rawId, $request->validated());

            return response()->json([
                'message'   => 'Precotización actualizada exitosamente.',
                'quotation' => new \App\Http\Resources\QuotationResource($quotation),
            ]);
        } catch (InsufficientStockException $e) {
            return $e->render($request);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            Log::error('Error al actualizar precotización: ' . $e->getMessage(), [
                'quotation_id' => $rawId,
                'trace'        => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'Ocurrió un error al actualizar la precotización.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Bandeja de precotizaciones de las últimas 48 horas con contadores por estado.
     */
    public function today(Request $request)
    {
        $status = $request->input('status');
        $search = $request->input('q');
        $perPage = (int) $request->input('itemsPerPage', 20);

        $result = $this->quotationActionService->getTodayQuotations($status, $search, $perPage);
        $paginator = $result['paginator'];

        return response()->json([
            'data'   => \App\Http\Resources\QuotationResource::collection($paginator->items()),
            'total'  => $paginator->total(),
            'counts' => $result['counts'],
        ]);
    }

    /**
     * Toma una precotización de forma atómica y la abre como orden activa en TPV con su moneda original.
     */
    public function checkout(int|string $quotationId)
    {
        $rawId = trim((string) $quotationId);
        if (!ctype_digit($rawId) || (int) $rawId <= 0) {
            return response()->json(['message' => 'Precotización no encontrada.'], 404);
        }

        try {
            $result = $this->quotationActionService->startCheckout((int) $rawId, (int) auth()->id());

            return response()->json([
                'message'   => 'Precotización cargada en caja.',
                'currency'  => $result['currency'],
                'warnings'  => $result['warnings'],
                'order'     => $result['order'],
                'quotation' => new \App\Http\Resources\QuotationResource($result['quotation']),
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            Log::error('Error al pasar precotización a caja: ' . $e->getMessage(), [
                'quotation_id' => $rawId,
                'trace'        => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'No se pudo cargar la precotización en caja.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Reabre una precotización (en caja → abierta, o cobrada → crea complemento).
     */
    public function reopen(int|string $quotationId)
    {
        $rawId = trim((string) $quotationId);
        if (!ctype_digit($rawId) || (int) $rawId <= 0) {
            return response()->json(['message' => 'Precotización no encontrada.'], 404);
        }

        try {
            $result = $this->quotationActionService->reopenQuotation((int) $rawId, (int) auth()->id());

            return response()->json([
                'mode'      => $result['mode'],
                'message'   => $result['message'],
                'quotation' => new \App\Http\Resources\QuotationResource($result['quotation']),
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            Log::error('Error al reabrir precotización: ' . $e->getMessage(), [
                'quotation_id' => $rawId,
                'trace'        => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'No se pudo reabrir la precotización.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Anula una precotización que aún no ha sido cobrada.
     */
    public function cancel(int|string $quotationId)
    {
        $rawId = trim((string) $quotationId);
        if (!ctype_digit($rawId) || (int) $rawId <= 0) {
            return response()->json(['message' => 'Precotización no encontrada.'], 404);
        }

        try {
            $quotation = $this->quotationActionService->cancelQuotation((int) $rawId, (int) auth()->id());

            return response()->json([
                'message'   => "Precotización #{$quotation->id} anulada.",
                'quotation' => new \App\Http\Resources\QuotationResource($quotation),
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            Log::error('Error al anular precotización: ' . $e->getMessage(), [
                'quotation_id' => $rawId,
                'trace'        => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'No se pudo anular la precotización.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    public function getLastNumber()
    {
        $quotation = $this->quotationActionService->getLastNumber();

        if (!$quotation) {
            return response()->json(['message' => 'Quotation not found'], 404);
        }
        return response()->json([
            'quotation_id' => $quotation->id,
        ]);
    }

    /**
     * Listado de cotizaciones realizadas (para TPV orderGeneral).
     */
    public function list(Request $request)
    {
        $query = Quotation::query()
            ->with(['client:id,name,last_name,identification', 'creator:id,username', 'lockedBy:id,username'])
            ->withCount('products');

        $sortBy = $request->input('sortBy');
        $orderBy = strtolower($request->input('orderBy', 'desc')) === 'asc' ? 'asc' : 'desc';

        if (!empty($sortBy)) {
            switch ($sortBy) {
                case 'id':
                    $query->orderBy('id', $orderBy);
                    break;
                case 'total':
                    $query->orderBy('total', $orderBy);
                    break;
                case 'currency':
                    $query->orderBy('currency', $orderBy);
                    break;
                case 'created_at':
                    $query->orderBy('created_at', $orderBy);
                    break;
                default:
                    $query->orderBy('id', 'desc');
                    break;
            }
        } else {
            $query->orderBy('id', 'desc');
        }

        if ($request->filled('start_date')) {
            $start = Carbon::parse($request->start_date)->startOfDay();
            $query->where('created_at', '>=', $start);
        }
        if ($request->filled('end_date')) {
            $end = Carbon::parse($request->end_date)->endOfDay();
            $query->where('created_at', '<=', $end);
        }
        if ($request->filled('q')) {
            $term = '%' . $request->q . '%';
            $query->where(function ($q) use ($term) {
                $q->where('id', 'like', $term)
                    ->orWhereHas('client', fn ($c) => $c->where('name', 'like', $term)->orWhere('identification', 'like', $term))
                    ->orWhereHas('creator', fn ($u) => $u->where('username', 'like', $term));
            });
        }

        $perPage = (int) $request->input('itemsPerPage', 10);
        $page = (int) $request->input('page', 1);

        if ($perPage < 1) {
            $items = $query->get();
            return response()->json([
                'data'  => \App\Http\Resources\QuotationResource::collection($items),
                'total' => $items->count(),
            ]);
        }
        $paginated = $query->paginate($perPage, ['*'], 'page', $page);
        return response()->json([
            'data'  => \App\Http\Resources\QuotationResource::collection($paginated->items()),
            'total' => $paginated->total(),
        ]);
    }
}
