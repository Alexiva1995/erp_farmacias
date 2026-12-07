<?php

declare(strict_types=1);

namespace App\Contracts\Suppliers;

use App\Models\AutoOrder;
use App\Models\SupplierConnection;

interface DronenaApiServiceInterface
{
    /**
     * SEG001 - Obtiene el token GUID de sesión autenticando con Basic Auth.
     *
     * @return array{id_usuario: mixed, clase_usuario: mixed, guid: string}
     */
    public function authenticate(SupplierConnection $connection, bool $forceRefresh = false): array;

    /**
     * Prueba conectividad, autenticación y datos básicos del cliente/sedes.
     */
    public function testConnection(SupplierConnection $connection): array;

    /**
     * CLI001 - Obtiene información comercial y de crédito del cliente.
     */
    public function getClientInfo(SupplierConnection $connection): array;

    /**
     * CLI002 - Obtiene el último número de pedido colocado por el cliente.
     */
    public function getLastOrderNumber(SupplierConnection $connection): array;

    /**
     * PRD001 - Obtiene el catálogo maestro de productos.
     */
    public function getCatalog(SupplierConnection $connection): array;

    /**
     * PRD002 (v2) - Obtiene inventario, precios, descuentos, lote, vencimiento y promoción de días.
     */
    public function getInventory(SupplierConnection $connection, ?string $branchCode = null): array;

    /**
     * PRD003 - Obtiene existencias y precios (consulta liviana).
     */
    public function getStock(SupplierConnection $connection, ?string $branchCode = null): array;

    /**
     * PRD004 - Obtiene entradas recientes de productos que estaban en falla.
     */
    public function getRecentEntries(SupplierConnection $connection, ?string $branchCode = null): array;

    /**
     * PRD005 - Obtiene productos en promoción vigentes para la fecha.
     */
    public function getProductPromotions(SupplierConnection $connection, ?string $branchCode = null): array;

    /**
     * PRD006 - Obtiene el catálogo de clases de productos.
     */
    public function getProductClasses(SupplierConnection $connection): array;

    /**
     * PRD007 - Obtiene el catálogo de tipos de droga (principios activos).
     */
    public function getDrugTypes(SupplierConnection $connection): array;

    /**
     * PRV001 - Obtiene el listado de laboratorios/proveedores.
     */
    public function getLaboratories(SupplierConnection $connection): array;

    /**
     * PRM001 - Obtiene promociones configuradas para el cliente.
     */
    public function getPromotions(SupplierConnection $connection): array;

    /**
     * PRM002 - Obtiene los tipos de promociones configuradas para el cliente.
     */
    public function getPromotionTypes(SupplierConnection $connection): array;

    /**
     * VNT001 (v2) - Coloca un pedido automático en Droguería Nena vía API REST (PUT).
     */
    public function sendOrderApi(AutoOrder $autoOrder): array;

    /**
     * VNT002 - Obtiene fallas (unidades no suplidas) de un pedido.
     */
    public function getOrderShortages(SupplierConnection $connection, string $orderCode): array;

    /**
     * VNT003 - Obtiene listado de facturas generadas en una fecha (YYYY-MM-DD o YYYYMMDD).
     */
    public function getDailyInvoices(SupplierConnection $connection, ?string $date = null, ?string $branchCode = null): array;

    /**
     * VNT004 (v2) - Obtiene cabecera y detalle completo de una factura (incluye totales USD y tasa).
     */
    public function getInvoiceDetail(SupplierConnection $connection, string $invoiceCode, ?string $branchCode = null): array;

    /**
     * VNT005 - Obtiene el estatus actual de un pedido.
     */
    public function getOrderStatus(SupplierConnection $connection, string $orderCode): array;

    /**
     * VNT006 - Obtiene las sedes válidas de Droguería Nena para el cliente.
     */
    public function getBranches(SupplierConnection $connection): array;

    /**
     * VNT007 - Obtiene las facturas generadas para un número de pedido específico.
     */
    public function getOrderInvoices(SupplierConnection $connection, string $orderCode, ?string $branchCode = null): array;

    /**
     * COB001 - Obtiene estado de cuenta, vencimientos y movimientos del cliente.
     */
    public function getAccountStatement(SupplierConnection $connection): array;

    /**
     * COB002 - Obtiene el detalle de un documento del estado de cuenta.
     */
    public function getDocumentDetail(SupplierConnection $connection, string $documentCode): array;

    /**
     * Orquesta sincronización de catálogo, inventario y facturas normalizados para SupplierQueryService.
     *
     * @return array{products: array<int, array<string, mixed>>, invoices: array<int, array<string, mixed>>}
     */
    public function syncCatalogAndInvoices(SupplierConnection $connection, ?string $invoiceDate = null, ?string $branchCode = null): array;

    /**
     * Resuelve la conexión API/HTTP activa para Droguería Nena (opcionalmente por supplier_id).
     */
    public function resolveApiConnection(?int $supplierId = null): SupplierConnection;
}
