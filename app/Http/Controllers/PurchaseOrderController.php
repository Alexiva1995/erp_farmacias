<?php

namespace App\Http\Controllers;

use App\Contracts\PurchaseOrder;
use App\Helpers\ApiResponse;
use App\Http\Requests\GetPurchaseOrdersRequest;
use App\Http\Requests\PurchaseOrder\ConfirmSentPurchaseOrderRequest;
use App\Http\Requests\UpdateAutoOrderDetailsRequest;
use App\Http\Resources\AutoOrderResource;
use App\Models\AutoOrder;
use Illuminate\Http\Request;

class PurchaseOrderController extends Controller
{
    public function __construct(protected PurchaseOrder $purchaseOrder)
    {
    }

    public function getPurchaseOrders(GetPurchaseOrdersRequest $request)
    {
        $filters = $request->validated();
        $paginated = $this->purchaseOrder->getAll($filters);

        return ApiResponse::success([
            "data" => AutoOrderResource::collection($paginated->items()),
            "total" => $paginated->total(),
        ]);
    }

    public function getStats(GetPurchaseOrdersRequest $request)
    {
        $filters = $request->validated();
        $stats = $this->purchaseOrder->getStats($filters);

        return ApiResponse::success($stats);
    }

    public function destroy(AutoOrder $autoOrder)
    {
        $result = $this->purchaseOrder->delete($autoOrder);

        return $result
            ? ApiResponse::success(['status' => 'ok'])
            : ApiResponse::error(['status' => 'error']);
    }

    public function updateDetails(AutoOrder $autoOrder, UpdateAutoOrderDetailsRequest $request)
    {
        $data = $request->validated();
        if (empty($data)) {
            return ApiResponse::error(["status" => "error"], 'No hay datos proporcionados', 200);
        }

        $result = $this->purchaseOrder->update($autoOrder, $data);

        return response()->json($result);
    }

    public function getPurchaseOrderHistory(Request $request)
    {
        $filters = $request->query();
        $paginated = $this->purchaseOrder->getHistory($filters);

        return response()->json([
            "data" => AutoOrderResource::collection($paginated->items()),
            "total" => $paginated->total(),
        ]);
    }

    public function getExportData(AutoOrder $autoOrder)
    {
        $data = $this->purchaseOrder->getExportableData($autoOrder);

        return ApiResponse::success(["data" => $data]);
    }

    public function confirmSent(AutoOrder $autoOrder, ConfirmSentPurchaseOrderRequest $request)
    {
        try {
            $force = (bool) $request->boolean('force', false);
            $result = $this->purchaseOrder->confirmSent($autoOrder, $force);
            return response()->json([
                'success' => true,
                'data' => $result,
                'message' => $force
                    ? 'Orden de compra marcada como enviada manualmente.'
                    : 'Orden transmitida y marcada como enviada exitosamente.'
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error("[PURCHASE ORDER] Error en confirmSent #{$autoOrder->id}: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'can_force' => true,
                'message' => $e->getMessage()
            ], 400);
        }
    }

    public function finish(AutoOrder $autoOrder)
    {
        try {
            return response()->json([
                'success' => true,
                'data' => $this->purchaseOrder->finish($autoOrder),
                'message' => 'Orden finalizada correctamente.'
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 400);
        }
    }

    public function finishAll(\App\Http\Requests\PurchaseOrder\FinishAllPurchaseOrdersRequest $request)
    {
        try {
            $count = $this->purchaseOrder->finishAll($request->validated());
            return response()->json([
                'success' => true,
                'data'    => ['finished_count' => $count],
                'message' => $count > 0
                    ? "Se finalizaron {$count} orden(es) de compra correctamente."
                    : 'No había órdenes para finalizar con los filtros seleccionados.',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    public function rejectPendingDetails(AutoOrder $autoOrder)
    {
        $this->purchaseOrder->rejectPendingDetails($autoOrder);
        return response()->json(['status' => 'ok', 'message' => 'Productos pendientes marcados como rechazados.']);
    }

    public function revertToSent(AutoOrder $autoOrder)
    {
        return response()->json(['success' => $this->purchaseOrder->revertToSent($autoOrder)]);
    }

    public function resendFtp(AutoOrder $autoOrder, ConfirmSentPurchaseOrderRequest $request)
    {
        try {
            $force = (bool) $request->boolean('force', false);
            $this->purchaseOrder->confirmSent($autoOrder, $force);
            return response()->json([
                'success' => true,
                'message' => 'Pedido reenviado exitosamente.'
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'can_force' => true,
                'message' => $e->getMessage()
            ], 400);
        }
    }

    public function checkBestPrices(AutoOrder $autoOrder, \App\Services\Suppliers\SupplierComparatorService $comparatorService)
    {
        return ApiResponse::success($comparatorService->checkBestPricesForOrder($autoOrder));
    }

    public function applyBestPrices(
        AutoOrder $autoOrder,
        \App\Http\Requests\Suppliers\ApplyBestPricesRequest $request,
        \App\Services\Suppliers\SupplierComparatorService $comparatorService
    ) {
        try {
            $result = $comparatorService->applyBestPricesToOrder($autoOrder, $request->validated()['detail_ids']);
            return ApiResponse::success($result, 'Productos reasignados al mejor proveedor.');
        } catch (\Throwable $e) {
            return ApiResponse::error($e->getMessage(), [], 400);
        }
    }

    public function optimizeMinimums(\App\Services\Suppliers\SupplierComparatorService $comparatorService)
    {
        return ApiResponse::success($comparatorService->optimizePendingOrdersMinimums());
    }
}
