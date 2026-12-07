<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Suppliers;

use App\Contracts\Suppliers\DronenaApiServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Suppliers\Dronena\DronenaQueryRequest;
use App\Http\Resources\Suppliers\DronenaApiResponseResource;
use Illuminate\Http\JsonResponse;

class DronenaApiController extends Controller
{
    public function __construct(
        protected DronenaApiServiceInterface $dronenaApiService
    ) {
    }

    /**
     * Prueba autenticación (SEG001), sedes (VNT006) e información del cliente (CLI001).
     */
    public function testConnection(DronenaQueryRequest $request): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));
        $result = $this->dronenaApiService->testConnection($connection);

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Conexión con API de Droguería Nena verificada correctamente.',
            'data' => $result,
        ]))->response();
    }

    /**
     * CLI001 - Información comercial del cliente.
     */
    public function clientInfo(DronenaQueryRequest $request): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Información de cliente obtenida.',
            'data' => $this->dronenaApiService->getClientInfo($connection),
        ]))->response();
    }

    /**
     * CLI002 - Último número de pedido del cliente.
     */
    public function lastOrder(DronenaQueryRequest $request): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Último pedido consultado.',
            'data' => $this->dronenaApiService->getLastOrderNumber($connection),
        ]))->response();
    }

    /**
     * VNT006 - Sedes disponibles para el cliente.
     */
    public function branches(DronenaQueryRequest $request): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Sedes consultadas.',
            'data' => $this->dronenaApiService->getBranches($connection),
        ]))->response();
    }

    /**
     * PRD001 - Catálogo maestro de productos.
     */
    public function catalog(DronenaQueryRequest $request): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Catálogo consultado.',
            'data' => $this->dronenaApiService->getCatalog($connection),
        ]))->response();
    }

    /**
     * PRD002 - Inventario completo con precios, descuentos, lotes y días de crédito.
     */
    public function inventory(DronenaQueryRequest $request): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Inventario consultado.',
            'data' => $this->dronenaApiService->getInventory($connection, $request->validated('branch')),
        ]))->response();
    }

    /**
     * PRD003 - Existencias y precios (consulta liviana).
     */
    public function stock(DronenaQueryRequest $request): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Existencias consultadas.',
            'data' => $this->dronenaApiService->getStock($connection, $request->validated('branch')),
        ]))->response();
    }

    /**
     * PRD004 - Entradas recientes de productos en falla.
     */
    public function recentEntries(DronenaQueryRequest $request): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Entradas recientes consultadas.',
            'data' => $this->dronenaApiService->getRecentEntries($connection, $request->validated('branch')),
        ]))->response();
    }

    /**
     * PRD005 + PRM001 + PRM002 - Promociones activas.
     */
    public function promotions(DronenaQueryRequest $request): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));
        $branch = $request->validated('branch');

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Promociones consultadas.',
            'data' => [
                'product_promotions' => $this->dronenaApiService->getProductPromotions($connection, $branch),
                'client_promotions' => $this->dronenaApiService->getPromotions($connection),
                'promotion_types' => $this->dronenaApiService->getPromotionTypes($connection),
            ],
        ]))->response();
    }

    /**
     * VNT005 - Estatus de un pedido específico.
     */
    public function orderStatus(DronenaQueryRequest $request, string $orderCode): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Estatus de pedido consultado.',
            'data' => $this->dronenaApiService->getOrderStatus($connection, $orderCode),
        ]))->response();
    }

    /**
     * VNT002 - Fallas de un pedido específico.
     */
    public function orderShortages(DronenaQueryRequest $request, string $orderCode): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Fallas de pedido consultadas.',
            'data' => $this->dronenaApiService->getOrderShortages($connection, $orderCode),
        ]))->response();
    }

    /**
     * VNT007 - Facturas generadas para un pedido específico.
     */
    public function orderInvoices(DronenaQueryRequest $request, string $orderCode): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Facturas del pedido consultadas.',
            'data' => $this->dronenaApiService->getOrderInvoices($connection, $orderCode, $request->validated('branch')),
        ]))->response();
    }

    /**
     * VNT003 - Listado de facturas del día.
     */
    public function dailyInvoices(DronenaQueryRequest $request): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Facturas del día consultadas.',
            'data' => $this->dronenaApiService->getDailyInvoices(
                $connection,
                $request->validated('date'),
                $request->validated('branch')
            ),
        ]))->response();
    }

    /**
     * VNT004 - Detalle completo de una factura.
     */
    public function invoiceDetail(DronenaQueryRequest $request, string $invoiceCode): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Detalle de factura consultado.',
            'data' => $this->dronenaApiService->getInvoiceDetail(
                $connection,
                $invoiceCode,
                $request->validated('branch')
            ),
        ]))->response();
    }

    /**
     * COB001 - Estado de cuenta y vencimientos del cliente.
     */
    public function accountStatement(DronenaQueryRequest $request): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Estado de cuenta consultado.',
            'data' => $this->dronenaApiService->getAccountStatement($connection),
        ]))->response();
    }

    /**
     * COB002 - Detalle de un documento del estado de cuenta.
     */
    public function documentDetail(DronenaQueryRequest $request, string $documentCode): JsonResponse
    {
        $connection = $this->dronenaApiService->resolveApiConnection($this->supplierId($request));

        return (new DronenaApiResponseResource([
            'success' => true,
            'message' => 'Detalle de documento consultado.',
            'data' => $this->dronenaApiService->getDocumentDetail($connection, $documentCode),
        ]))->response();
    }

    /**
     * Extrae supplier_id entero opcional desde la solicitud validada.
     */
    protected function supplierId(DronenaQueryRequest $request): ?int
    {
        $id = $request->validated('supplier_id');

        return $id !== null ? (int) $id : null;
    }
}
