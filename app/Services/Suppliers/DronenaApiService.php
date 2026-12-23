<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Contracts\Suppliers\DronenaApiServiceInterface;
use App\Enums\DronenaBranch;
use App\Helpers\FtpCrypt;
use App\Models\AutoOrder;
use App\Models\ExchangeRate;
use App\Models\ProductSupplier;
use App\Models\Supplier;
use App\Models\SupplierConnection;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DronenaApiService implements DronenaApiServiceInterface
{
    /**
     * SEG001 - Obtiene el token GUID de sesión autenticando con Basic Auth.
     */
    public function authenticate(SupplierConnection $connection, bool $forceRefresh = false): array
    {
        $baseUrl = $this->resolveBaseUrl($connection);
        [$username, $password] = $this->resolveCredentials($connection);

        $cacheKey = $this->buildTokenCacheKey($connection, $baseUrl, $username);

        if (!$forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && !empty($cached['guid'])) {
                return $cached;
            }
        }

        $url = "{$baseUrl}/REST/Cloud/Seguridad/Autenticacion";
        $basicToken = base64_encode("{$username}:{$password}");

        $response = Http::withHeaders([
            'Authorization' => "Basic {$basicToken}",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ])
            ->withoutVerifying()
            ->timeout($this->resolveTimeout())
            ->get($url);

        if (!$response->successful()) {
            Log::error('[DRONENA API] Fallo autenticación SEG001', [
                'url' => $url,
                'status' => $response->status(),
                'body' => substr($response->body(), 0, 500),
            ]);
            throw new Exception("Error autenticando en API de Droguería Nena (HTTP {$response->status()}): " . $this->extractErrorMessage($response));
        }

        $data = $response->json();
        $guid = is_array($data) ? ($data['Guid'] ?? $data['guid'] ?? null) : null;

        if (empty($guid) || !is_string($guid)) {
            throw new Exception('La API de Droguería Nena no retornó un GUID válido en SEG001.');
        }

        $tokenPayload = [
            'id_usuario' => $data['IdUsuario'] ?? $data['idUsuario'] ?? null,
            'clase_usuario' => $data['ClaseUsuario'] ?? $data['claseUsuario'] ?? null,
            'guid' => trim($guid),
        ];

        Cache::put($cacheKey, $tokenPayload, max(60, (int) config('dronena.token_ttl', 1800)));

        return $tokenPayload;
    }

    /**
     * Prueba conectividad, autenticación y datos básicos del cliente/sedes.
     */
    public function testConnection(SupplierConnection $connection): array
    {
        $auth = $this->authenticate($connection, true);
        $branches = [];
        $clientInfo = [];

        try {
            $branches = $this->getBranches($connection);
        } catch (\Throwable $e) {
            Log::warning('[DRONENA API] No se pudieron consultar sedes en testConnection: ' . $e->getMessage());
        }

        try {
            $clientInfo = $this->getClientInfo($connection);
        } catch (\Throwable $e) {
            Log::warning('[DRONENA API] No se pudo consultar info de cliente en testConnection: ' . $e->getMessage());
        }

        return [
            'authenticated' => true,
            'base_url' => $this->resolveBaseUrl($connection),
            'client_code' => $this->resolveClientCode($connection),
            'default_branch' => $this->resolveBranchCode($connection),
            'user_id' => $auth['id_usuario'],
            'user_class' => $auth['clase_usuario'],
            'branches' => $branches,
            'client' => $clientInfo,
        ];
    }

    /**
     * CLI001 - Obtiene información comercial y de crédito del cliente.
     */
    public function getClientInfo(SupplierConnection $connection): array
    {
        $clientCode = $this->resolveClientCode($connection);
        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Cliente/{$clientCode}");
        $client = $raw['Cliente'] ?? $raw;

        return [
            'codigo' => (string) ($client['Codigo'] ?? $clientCode),
            'nombre' => (string) ($client['Nombre'] ?? ''),
            'rif' => (string) ($client['RIF'] ?? ''),
            'codigo_bancario' => (string) ($client['CodigoBancario'] ?? ''),
            'dias_credito' => (int) ($client['DiasCredito'] ?? 0),
            'limite_credito' => $this->fromCents($client['LimiteCredito'] ?? 0),
            'dia_corte' => (int) ($client['DiaCorte'] ?? 0),
            'fecha_corte' => $this->parseDronenaDate($client['FechaCorte'] ?? null),
            'descuento_internet' => $this->fromCents($client['DescuentoInternet'] ?? 0),
            'raw' => $client,
        ];
    }

    /**
     * CLI002 - Obtiene el último número de pedido colocado por el cliente.
     */
    public function getLastOrderNumber(SupplierConnection $connection): array
    {
        $clientCode = $this->resolveClientCode($connection);
        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Cliente/{$clientCode}/Pedido/Ultimo");

        return [
            'numero_pedido' => (string) ($raw['NumeroPedido'] ?? ''),
            'raw' => $raw,
        ];
    }

    /**
     * PRD001 - Obtiene el catálogo maestro de productos.
     */
    public function getCatalog(SupplierConnection $connection): array
    {
        $clientCode = $this->resolveClientCode($connection);
        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Producto/Catalogo/Cliente/{$clientCode}");
        $items = $this->extractList($raw, ['Catalogo.Producto', 'Catalogos.CatalogoProducto', 'Producto', 'Catalogos']);

        return array_map(fn (array $item): array => [
            'codigo' => trim((string) ($item['Codigo'] ?? '')),
            'codigo_barra' => trim((string) ($item['CodigoBarra'] ?? $item['CodigoBarras'] ?? '')),
            'codigo_laboratorio' => trim((string) ($item['CodigoLaboratorio'] ?? '')),
            'nombre' => trim((string) ($item['Nombre'] ?? '')),
            'tipo' => trim((string) ($item['Tipo'] ?? '')),
            'condicion' => trim((string) ($item['Condicion'] ?? '')),
            'grava_impuesto' => $this->toBool($item['GravaImpuesto'] ?? false),
            'fragil' => $this->toBool($item['Fragil'] ?? false),
            'refrigerado' => $this->toBool($item['Refrigerado'] ?? false),
            'toxico' => $this->toBool($item['Toxico'] ?? false),
            'principio_activo' => trim((string) ($item['PrincipioActivo'] ?? '')),
            'clase' => trim((string) ($item['Clase'] ?? '')),
            'nuevo' => $this->toBool($item['Nuevo'] ?? false),
            'marca' => $this->toBool($item['Marca'] ?? false),
            'isv' => $this->fromCents($item['ISV'] ?? 0),
            'umf' => (int) ($item['UMF'] ?? 1),
            'porcentaje_umf' => (int) ($item['PorcentajeUMF'] ?? 0),
            'ingreso' => $this->parseDronenaDate($item['Ingreso'] ?? null),
            'administrado' => $this->toBool($item['Administrado'] ?? false),
        ], $items);
    }

    /**
     * PRD002 (v2) - Obtiene inventario, precios, descuentos, lote, vencimiento y promoción de días.
     */
    public function getInventory(SupplierConnection $connection, ?string $branchCode = null): array
    {
        $sede = $this->resolveBranchCode($connection, $branchCode);
        $clientCode = $this->resolveClientCode($connection);
        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Producto/V2/2021/Inventario/{$sede}/Cliente/{$clientCode}");
        $items = $this->extractList($raw, ['Inventario.Producto', 'Inventarios.InventarioProducto', 'Producto', 'Inventarios']);

        return array_map(fn (array $item): array => [
            'codigo' => trim((string) ($item['Codigo'] ?? '')),
            'codigo_barra' => trim((string) ($item['CodigoBarra'] ?? $item['CodigoBarras'] ?? '')),
            'precio' => $this->fromCents($item['Precio'] ?? 0),
            'descuento' => $this->fromCents($item['Descuento'] ?? 0),
            'existencia' => (int) ($item['Existencia'] ?? 0),
            'descuento_ufi' => $this->fromCents($item['DescuentoUfi'] ?? $item['DescuentoUFI'] ?? 0),
            'descuento_empaque' => $this->fromCents($item['DescuentoEmpaque'] ?? 0),
            'unidad_empaque' => (int) ($item['UnidadEmpaque'] ?? 0),
            'descuento_comercial' => $this->fromCents($item['DescuentoComercial'] ?? 0),
            'descuento_pronto_pago' => $this->fromCents($item['DescuentoProntoPago'] ?? $item['DescuentoPPago'] ?? 0),
            'lote' => trim((string) ($item['Lote'] ?? '')),
            'fecha_vencimiento' => $this->parseDronenaDate($item['FechaVencimiento'] ?? null),
            'unidad_manejo' => (int) ($item['UnidadManejo'] ?? 1),
            'dias' => isset($item['Dias']) ? (int) $item['Dias'] : (isset($item['DIAS']) ? (int) $item['DIAS'] : null),
            'id_promo_dias' => isset($item['IDPromoDias']) ? (int) $item['IDPromoDias'] : (isset($item['IDPROMODIAS']) ? (int) $item['IDPROMODIAS'] : null),
            'cantidad_dias' => isset($item['CantidadDias']) ? (int) $item['CantidadDias'] : (isset($item['CANTIDADDIAS']) ? (int) $item['CANTIDADDIAS'] : null),
        ], $items);
    }

    /**
     * PRD003 - Obtiene existencias y precios (consulta liviana).
     */
    public function getStock(SupplierConnection $connection, ?string $branchCode = null): array
    {
        $sede = $this->resolveBranchCode($connection, $branchCode);
        $clientCode = $this->resolveClientCode($connection);
        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Producto/Existencias/{$sede}/Cliente/{$clientCode}");
        $items = $this->extractList($raw, ['Existencias.Producto', 'Existencias.ExistenciaProducto', 'Producto', 'Existencias']);

        return array_map(fn (array $item): array => [
            'codigo' => trim((string) ($item['Codigo'] ?? '')),
            'codigo_barra' => trim((string) ($item['CodigoBarra'] ?? $item['CodigoBarras'] ?? '')),
            'precio' => $this->fromCents($item['Precio'] ?? 0),
            'descuento' => $this->fromCents($item['Descuento'] ?? 0),
            'existencia' => (int) ($item['Existencia'] ?? 0),
        ], $items);
    }

    /**
     * PRD004 - Obtiene entradas recientes de productos que estaban en falla.
     */
    public function getRecentEntries(SupplierConnection $connection, ?string $branchCode = null): array
    {
        $sede = $this->resolveBranchCode($connection, $branchCode);
        $clientCode = $this->resolveClientCode($connection);
        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Producto/Entradas/{$sede}/Cliente/{$clientCode}");
        $items = $this->extractList($raw, ['Entradas.Producto', 'Entradas.EntradaProducto', 'Producto', 'Entradas']);

        return array_map(fn (array $item): array => [
            'codigo' => trim((string) ($item['Codigo'] ?? '')),
            'codigo_barra' => trim((string) ($item['CodigoBarra'] ?? $item['CodigoBarras'] ?? '')),
            'precio' => $this->fromCents($item['Precio'] ?? 0),
            'descuento' => $this->fromCents($item['Descuento'] ?? 0),
            'existencia' => (int) ($item['Existencia'] ?? 0),
            'lote' => trim((string) ($item['Lote'] ?? '')),
            'fecha_vencimiento' => $this->parseDronenaDate($item['FechaVencimiento'] ?? $item['Vencimiento'] ?? null),
            'unidad_manejo' => (int) ($item['UnidadManejo'] ?? $item['UnidManejo'] ?? 1),
        ], $items);
    }

    /**
     * PRD005 - Obtiene productos en promoción vigentes para la fecha.
     */
    public function getProductPromotions(SupplierConnection $connection, ?string $branchCode = null): array
    {
        $sede = $this->resolveBranchCode($connection, $branchCode);
        $clientCode = $this->resolveClientCode($connection);
        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Producto/Promociones/{$sede}/Cliente/{$clientCode}");
        $items = $this->extractList($raw, ['Promociones.Producto', 'Promociones.Promocion', 'Producto', 'Promociones']);

        return array_map(fn (array $item): array => [
            'codigo' => trim((string) ($item['Codigo'] ?? $item['CodigoProducto'] ?? '')),
            'codigo_promocion' => (string) ($item['CodigoPromocion'] ?? ''),
            'descuento_ufi' => $this->fromCents($item['DescuentoUfi'] ?? $item['DescuentoUFI'] ?? 0),
            'descuento_empaque' => $this->fromCents($item['DescuentoEmpaque'] ?? 0),
            'unidad_empaque' => (int) ($item['UnidadEmpaque'] ?? $item['UnidadesEmpaque'] ?? 0),
        ], $items);
    }

    /**
     * PRD006 - Obtiene el catálogo de clases de productos.
     */
    public function getProductClasses(SupplierConnection $connection): array
    {
        $raw = $this->requestJson($connection, 'GET', '/REST/Cloud/Producto/Clase');
        $items = $this->extractList($raw, ['ClasesProductos.ClaseProducto', 'ClasesProductos.ListClaseProd', 'ClaseProducto']);

        return array_map(static fn (array $item): array => [
            'codigo' => trim((string) ($item['Codigo'] ?? '')),
            'nombre' => trim((string) ($item['Nombre'] ?? '')),
        ], $items);
    }

    /**
     * PRD007 - Obtiene el catálogo de tipos de droga (principios activos).
     */
    public function getDrugTypes(SupplierConnection $connection): array
    {
        $raw = $this->requestJson($connection, 'GET', '/REST/Cloud/Producto/Droga');
        $items = $this->extractList($raw, ['Drogas.Droga', 'Drogas.ListaDroga', 'Droga']);

        return array_map(static fn (array $item): array => [
            'codigo' => trim((string) ($item['Codigo'] ?? '')),
            'nombre' => trim((string) ($item['Nombre'] ?? '')),
        ], $items);
    }

    /**
     * PRV001 - Obtiene el listado de laboratorios/proveedores.
     */
    public function getLaboratories(SupplierConnection $connection): array
    {
        $raw = $this->requestJson($connection, 'GET', '/REST/Cloud/Proveedor/Listado');
        $items = $this->extractList($raw, ['Proveedores.Proveedor', 'Proveedor']);

        return array_map(static fn (array $item): array => [
            'codigo' => trim((string) ($item['Codigo'] ?? '')),
            'nombre' => trim((string) ($item['Nombre'] ?? '')),
        ], $items);
    }

    /**
     * PRM001 - Obtiene promociones configuradas para el cliente.
     */
    public function getPromotions(SupplierConnection $connection): array
    {
        $clientCode = $this->resolveClientCode($connection);
        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Promocion/Cliente/{$clientCode}");
        $items = $this->extractList($raw, ['Promociones.Promocion', 'Promocion']);

        return array_map(fn (array $item): array => [
            'codigo' => (string) ($item['Codigo'] ?? $item['CodigoPromocion'] ?? ''),
            'tipo' => trim((string) ($item['Tipo'] ?? $item['TipoPromocion'] ?? '')),
            'fecha_inicio' => $this->parseDronenaDate($item['FechaInicio'] ?? null),
            'fecha_fin' => $this->parseDronenaDate($item['FechaFin'] ?? null),
        ], $items);
    }

    /**
     * PRM002 - Obtiene los tipos de promociones configuradas para el cliente.
     */
    public function getPromotionTypes(SupplierConnection $connection): array
    {
        $clientCode = $this->resolveClientCode($connection);
        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Promocion/Tipo/Cliente/{$clientCode}");
        $items = $this->extractList($raw, ['TipoPromociones.Tipo', 'TipoPromocion.Tipo', 'Tipo']);

        return array_map(static fn (array $item): array => [
            'tipo' => trim((string) ($item['Tipo'] ?? '')),
            'descripcion' => trim((string) ($item['Descripcion'] ?? '')),
        ], $items);
    }

    /**
     * VNT001 (v2) - Coloca un pedido automático en Droguería Nena vía API REST (PUT).
     */
    public function sendOrderApi(AutoOrder $autoOrder): array
    {
        $autoOrder->loadMissing(['details.productSupplier', 'details.product']);

        $connection = $this->resolveApiConnection((int) $autoOrder->supplier_id);
        $clientCode = $this->resolveClientCode($connection);
        $branchCode = $this->resolveBranchCode($connection);

        $orderNumber = substr((string) $autoOrder->id, -10);
        $details = [];

        foreach ($autoOrder->details as $detail) {
            $productCode = $this->resolveOrderItemCode($autoOrder, $detail);
            $quantity = max(1, (int) round((float) ($detail->quantity ?? 1)));

            $details[] = [
                'CodigoProducto' => $productCode,
                'Cantidad' => (string) $quantity,
                'DescuentoNegociado' => '000',
            ];
        }

        if (empty($details)) {
            throw new Exception("La orden #{$autoOrder->id} no contiene renglones válidos para transmitir a Droguería Nena.");
        }

        $payload = [
            'NumeroPedido' => $orderNumber,
            'CodigoCliente' => $clientCode,
            'DescuentoNegociado' => '0',
            'CodigoSede' => $branchCode,
            'NOMBREAPP' => (string) config('dronena.app_name', 'TOVA ERP'),
            'VERSIONAPP' => (string) config('dronena.app_version', '1.0.0'),
            'Detalles' => $details,
        ];

        Log::info("[DRONENA API PEDIDO] Transmitiendo orden #{$autoOrder->id}", [
            'supplier_id' => $autoOrder->supplier_id,
            'branch' => $branchCode,
            'client_code' => $clientCode,
            'items_count' => count($details),
        ]);

        $responseData = $this->requestJson($connection, 'PUT', '/REST/Cloud/Venta/Pedido', $payload);

        $status = (string) ($responseData['ESTATUS'] ?? '');
        $orderIdReturned = (string) ($responseData['NROORDEN'] ?? '');
        $observations = $responseData['OBSERVACIONES'] ?? null;
        $observationText = '';

        if (is_array($observations)) {
            $observationText = (string) ($observations['OBSERVACION'] ?? json_encode($observations));
        } elseif (is_string($observations)) {
            $observationText = $observations;
        }

        Log::info("[DRONENA API PEDIDO] Respuesta recibida para orden #{$autoOrder->id}", [
            'estatus' => $status,
            'nro_orden' => $orderIdReturned,
            'observaciones' => $observationText,
        ]);

        // VRF099 indica rechazo general según ejemplo oficial de VNT001
        if (strtoupper($status) === 'VRF099' || ($orderIdReturned === '' && $observationText !== '' && stripos($status, 'ERR') !== false)) {
            throw new Exception("Droguería Nena rechazó el pedido #{$autoOrder->id} ({$status}): {$observationText}");
        }

        return [
            'success' => true,
            'status' => $status,
            'order_number' => $orderNumber,
            'dronena_order_id' => $orderIdReturned,
            'observations' => $observationText,
            'details' => $responseData['DETALLE'] ?? [],
            'raw' => $responseData,
            'message' => "Pedido #{$autoOrder->id} transmitido exitosamente a Droguería Nena vía API REST.",
        ];
    }

    /**
     * VNT002 - Obtiene fallas (unidades no suplidas) de un pedido.
     */
    public function getOrderShortages(SupplierConnection $connection, string $orderCode): array
    {
        $clientCode = $this->resolveClientCode($connection);
        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Venta/Pedido/{$orderCode}/Cliente/{$clientCode}/Fallas");
        $falla = $raw['FallaPedido'] ?? $raw;
        $items = $this->extractList($falla, ['FallaDetalles', 'FallaDetalle']);

        return [
            'codigo_cliente' => (string) ($falla['CodigoCliente'] ?? $clientCode),
            'codigo_pedido' => (string) ($falla['CodigoPedido'] ?? $orderCode),
            'detalles' => array_map(static fn (array $item): array => [
                'codigo' => trim((string) ($item['Codigo'] ?? '')),
                'codigo_barra' => trim((string) ($item['CodigoBarra'] ?? '')),
                'cantidad_solicitada' => (int) ($item['CantidadSolicitada'] ?? 0),
            ], $items),
            'raw' => $raw,
        ];
    }

    /**
     * VNT003 - Obtiene listado de facturas generadas en una fecha (YYYY-MM-DD o YYYYMMDD).
     */
    public function getDailyInvoices(SupplierConnection $connection, ?string $date = null, ?string $branchCode = null): array
    {
        $sede = $this->resolveBranchCode($connection, $branchCode);
        $clientCode = $this->resolveClientCode($connection);
        $formattedDate = $this->formatDronenaDate($date);

        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Venta/{$sede}/{$formattedDate}/Facturas/Cliente/{$clientCode}");
        $items = $this->extractList($raw, ['Facturas.Factura', 'Factura', 'Facturas']);

        return array_map(fn (array $item): array => [
            'codigo' => trim((string) ($item['Codigo'] ?? $item['NumeroFactura'] ?? '')),
            'numero_pedido' => trim((string) ($item['NumeroPedido'] ?? $item['NumeroOrden'] ?? '')),
            'fecha' => $this->parseDronenaDate($item['Fecha'] ?? $item['FechaEmision'] ?? null),
            'total' => $this->fromCents($item['Total'] ?? 0),
        ], $items);
    }

    /**
     * VNT004 (v2) - Obtiene cabecera y detalle completo de una factura (incluye totales USD y tasa).
     */
    public function getInvoiceDetail(SupplierConnection $connection, string $invoiceCode, ?string $branchCode = null): array
    {
        $sede = $this->resolveBranchCode($connection, $branchCode);
        $clientCode = $this->resolveClientCode($connection);

        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Venta/{$sede}/Factura/{$invoiceCode}/Cliente/{$clientCode}");
        $invoice = $raw['Factura'] ?? $raw;
        $detailsRaw = $this->extractList($invoice, ['DetalleFactura.Detalle', 'DetallesFactura.DetalleFactura', 'DetalleFactura', 'DetallesFactura']);

        return [
            'numero_factura' => trim((string) ($invoice['NumeroFactura'] ?? $invoiceCode)),
            'fecha_emision' => $this->parseDronenaDate($invoice['FechaEmision'] ?? null),
            'fecha_vencimiento' => $this->parseDronenaDate($invoice['FechaVencimiento'] ?? null),
            'total_medicinas' => $this->fromCents($invoice['TotalMedicinas'] ?? 0),
            'total_miscelaneos' => $this->fromCents($invoice['TotalMiscelaneos'] ?? 0),
            'pronto_pago_medicinas' => $this->fromCents($invoice['ProntoPagoMedicinas'] ?? 0),
            'pronto_pago_miscelaneos' => $this->fromCents($invoice['ProntoPagoMiscelaneos'] ?? 0),
            'impuesto' => $this->fromCents($invoice['Impuesto'] ?? 0),
            'total' => $this->fromCents($invoice['Total'] ?? 0),
            'dcto_pp_medicinas' => $this->fromCents($invoice['DctoPPMedicinas'] ?? 0),
            'dcto_pp_miscelaneos' => $this->fromCents($invoice['DctoPPMiscelaneos'] ?? 0),
            'dcto_comercial' => $this->fromCents($invoice['DctoComercial'] ?? 0),
            'dcto_internet' => $this->fromCents($invoice['DctoInternet'] ?? 0),
            'dcto_especial' => $this->fromCents($invoice['DctoEspecial'] ?? 0),
            'dcto_volumen' => $this->fromCents($invoice['DctoVolumen'] ?? 0),
            'total_renglones' => (int) ($invoice['TotalRenglones'] ?? count($detailsRaw)),
            'total_unidades' => (int) ($invoice['TotalUnidades'] ?? 0),
            'guiasicm' => (string) ($invoice['Guiasicm'] ?? ''),
            'gravado_externo' => $this->fromCents($invoice['GravadoExterno'] ?? 0),
            'monto_iva_externo' => $this->fromCents($invoice['MontoIVAExterno'] ?? 0),
            'exento_externo' => $this->fromCents($invoice['ExentoExterno'] ?? $invoice['MontoExentoExterno'] ?? 0),
            'total_externo' => $this->fromCents($invoice['TotalExterno'] ?? 0),
            'tasa' => $this->fromCents($invoice['Tasa'] ?? 0),
            'detalles' => array_map(fn (array $det): array => [
                'codigo_producto' => trim((string) ($det['CodigoProducto'] ?? '')),
                'codigo_barra' => trim((string) ($det['CodigoBarra'] ?? '')),
                'precio' => $this->fromCents($det['Precio'] ?? 0),
                'cantidad' => (int) ($det['Cantidad'] ?? 0),
                'descuento' => $this->fromCents($det['Descuento'] ?? 0),
                'descuento_ufi' => $this->fromCents($det['DescuentoUFI'] ?? $det['DescuentoUfi'] ?? 0),
                'descuento_empaque' => $this->fromCents($det['DescuentoEmpaque'] ?? 0),
                'descuento_comercial' => $this->fromCents($det['DescuentoComercial'] ?? 0),
                'numero_orden' => trim((string) ($det['NumeroOrden'] ?? '')),
                'monto_descuento' => $this->fromCents($det['MontoDescuento'] ?? 0),
                'monto_neto' => $this->fromCents($det['MontoNeto'] ?? 0),
                'impuesto' => $this->fromCents($det['Impuesto'] ?? 0),
                'bulto' => trim((string) ($det['Bulto'] ?? '')),
                'codigo_bulto' => trim((string) ($det['CodigoBulto'] ?? '')),
                'dcto_pronto_pago' => $this->fromCents($det['DctoProntoPago'] ?? 0),
                'regulado' => $this->toBool($det['Regulado'] ?? false),
                'lote' => trim((string) ($det['Lote'] ?? '')),
                'fecha_expira' => $this->parseDronenaDate($det['FechaExpira'] ?? null),
                'recibe_dcto_pp' => $this->toBool($det['RecibeDctoPP'] ?? false),
            ], $detailsRaw),
            'raw' => $invoice,
        ];
    }

    /**
     * VNT005 - Obtiene el estatus actual de un pedido (con fallback de ruta documentada).
     */
    public function getOrderStatus(SupplierConnection $connection, string $orderCode): array
    {
        $clientCode = $this->resolveClientCode($connection);

        try {
            $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Venta/Pedido/{$orderCode}/Cliente/{$clientCode}/Estatus");
        } catch (Exception $e) {
            // La URL de prueba de VNT005 omite el segmento /Venta/
            $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Pedido/{$orderCode}/Cliente/{$clientCode}/Estatus");
        }

        $statusObj = $raw['EstatusPedido'] ?? $raw;

        return [
            'codigo_cliente' => (string) ($statusObj['CodigoCliente'] ?? $clientCode),
            'codigo_pedido' => (string) ($statusObj['CodigoPedido'] ?? $orderCode),
            'estatus' => (string) ($statusObj['Estatus'] ?? ''),
            'raw' => $raw,
        ];
    }

    /**
     * VNT006 - Obtiene las sedes válidas de Droguería Nena para el cliente.
     */
    public function getBranches(SupplierConnection $connection): array
    {
        $clientCode = $this->resolveClientCode($connection);
        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Venta/Sedes/Cliente/{$clientCode}");
        $items = $this->extractList($raw, ['Sedes.Sede', 'Sedes.ListaSedes', 'Sede']);

        return array_map(fn (array $item): array => [
            'codigo' => trim((string) ($item['Codigo'] ?? '')),
            'nombre' => trim((string) ($item['Nombre'] ?? '')),
            'principal' => $this->toBool($item['Principal'] ?? false),
        ], $items);
    }

    /**
     * VNT007 - Obtiene las facturas generadas para un número de pedido específico.
     */
    public function getOrderInvoices(SupplierConnection $connection, string $orderCode, ?string $branchCode = null): array
    {
        $sede = $this->resolveBranchCode($connection, $branchCode);
        $clientCode = $this->resolveClientCode($connection);
        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Venta/{$sede}/Pedido/{$orderCode}/Cliente/{$clientCode}/Facturas");
        $items = $this->extractList($raw, ['Facturas.Factura', 'Factura', 'Facturas']);

        return array_map(fn (array $item): array => [
            'numero_factura' => trim((string) ($item['NumeroFactura'] ?? $item['Codigo'] ?? '')),
            'numero_orden' => trim((string) ($item['NumeroOrden'] ?? $orderCode)),
            'fecha_emision' => $this->parseDronenaDate($item['FechaEmision'] ?? $item['Fecha'] ?? null),
            'total' => $this->fromCents($item['Total'] ?? 0),
        ], $items);
    }

    /**
     * COB001 - Obtiene estado de cuenta, vencimientos y movimientos del cliente.
     */
    public function getAccountStatement(SupplierConnection $connection): array
    {
        $clientCode = $this->resolveClientCode($connection);
        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Cobranza/Cuenta/Cliente/{$clientCode}");
        $statement = $raw['EdoCuenta'] ?? $raw['EstadoCuenta'] ?? $raw;

        $dueDates = $this->extractList($statement, ['Vencimientos.Vencimiento', 'Vencimientos']);
        $movements = $this->extractList($statement, ['Movimientos.Movimiento', 'Movimientos']);

        return [
            'saldo' => $this->fromCents($statement['Saldo'] ?? 0),
            'saldo_vencido' => $this->fromCents($statement['SaldoVencido'] ?? 0),
            'vencimientos' => array_map(fn (array $v): array => [
                'dias' => (int) ($v['Dias'] ?? 0),
                'fecha' => $this->parseDronenaDate($v['Fecha'] ?? null),
                'monto' => $this->fromCents($v['Monto'] ?? 0),
            ], $dueDates),
            'movimientos' => array_map(fn (array $m): array => [
                'numero' => trim((string) ($m['Numero'] ?? '')),
                'tipo' => trim((string) ($m['Tipo'] ?? '')),
                'referencia' => trim((string) ($m['Referencia'] ?? '')),
                'emision' => $this->parseDronenaDate($m['Emision'] ?? null),
                'vencimiento' => $this->parseDronenaDate($m['Vencimiento'] ?? null),
                'monto' => $this->fromCents($m['Monto'] ?? 0),
                'monto_isv' => $this->fromCents($m['MontoISV'] ?? 0),
                'saldo' => $this->fromCents($m['Saldo'] ?? 0),
                'concepto' => trim((string) ($m['Concepto'] ?? '')),
            ], $movements),
            'raw' => $statement,
        ];
    }

    /**
     * COB002 - Obtiene el detalle de un documento del estado de cuenta.
     */
    public function getDocumentDetail(SupplierConnection $connection, string $documentCode): array
    {
        $clientCode = $this->resolveClientCode($connection);
        $raw = $this->requestJson($connection, 'GET', "/REST/Cloud/Cobranza/Cuenta/Documento/{$documentCode}/Cliente/{$clientCode}");
        $items = $this->extractList($raw, ['DetalleDocumento.Movimiento', 'Documento', 'Movimiento']);

        return [
            'documento' => $documentCode,
            'movimientos' => array_map(fn (array $m): array => [
                'numero' => trim((string) ($m['Numero'] ?? '')),
                'tipo' => trim((string) ($m['Tipo'] ?? '')),
                'referencia' => trim((string) ($m['Referencia'] ?? '')),
                'emision' => $this->parseDronenaDate($m['Emision'] ?? null),
                'vencimiento' => $this->parseDronenaDate($m['Vencimiento'] ?? null),
                'monto' => $this->fromCents($m['Monto'] ?? 0),
                'monto_isv' => $this->fromCents($m['MontoISV'] ?? 0),
                'saldo' => $this->fromCents($m['Saldo'] ?? 0),
                'concepto' => trim((string) ($m['Concepto'] ?? '')),
            ], $items),
            'raw' => $raw,
        ];
    }

    /**
     * Orquesta sincronización de catálogo, inventario y facturas normalizados para SupplierQueryService.
     */
    public function syncCatalogAndInvoices(SupplierConnection $connection, ?string $invoiceDate = null, ?string $branchCode = null): array
    {
        $sede = $this->resolveBranchCode($connection, $branchCode);

        // 1. Descargar catálogo maestro (PRD001), inventario con ofertas (PRD002) y tablas auxiliares
        $catalog = $this->getCatalog($connection);
        $inventory = $this->getInventory($connection, $sede);

        $labsByCode = [];
        try {
            foreach ($this->getLaboratories($connection) as $lab) {
                if ($lab['codigo'] !== '') {
                    $labsByCode[$lab['codigo']] = $lab['nombre'];
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[DRONENA API] No se pudieron cargar laboratorios PRV001: ' . $e->getMessage());
        }

        $drugsByCode = [];
        try {
            foreach ($this->getDrugTypes($connection) as $drug) {
                if ($drug['codigo'] !== '') {
                    $drugsByCode[$drug['codigo']] = $drug['nombre'];
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[DRONENA API] No se pudieron cargar principios activos PRD007: ' . $e->getMessage());
        }

        $catalogByCode = [];
        foreach ($catalog as $catItem) {
            if ($catItem['codigo'] !== '') {
                $catalogByCode[$catItem['codigo']] = $catItem;
            }
        }

        // Tasa BCV actual para convertir precios de inventario si vienen en Bs.
        $bcvRate = $this->resolveCurrentExchangeRate();
        $pricesInUsd = $this->toBool($connection->structure['prices_in_usd'] ?? false);

        $normalizedProducts = [];
        foreach ($inventory as $invItem) {
            $code = $invItem['codigo'];
            if ($code === '') {
                continue;
            }

            $cat = $catalogByCode[$code] ?? [];
            $rawPrice = (float) $invItem['precio'];
            $priceUsd = $pricesInUsd ? $rawPrice : ($bcvRate > 0 ? round($rawPrice / $bcvRate, 4) : $rawPrice);

            // Descuento total aplicable (lineal + comercial + UFI; pronto pago aparte si aplica)
            $discountPct = max(
                (float) $invItem['descuento'],
                (float) $invItem['descuento_comercial'],
                (float) $invItem['descuento_ufi']
            );
            $priceUsdWithDiscount = $discountPct > 0
                ? round($priceUsd * (1 - ($discountPct / 100)), 4)
                : $priceUsd;

            $labCode = $cat['codigo_laboratorio'] ?? '';
            $drugCode = $cat['principio_activo'] ?? '';

            $normalizedProducts[] = [
                'cod_supplier' => $code,
                'barcode_match' => $invItem['codigo_barra'] !== '' ? $invItem['codigo_barra'] : ($cat['codigo_barra'] ?? null),
                'name' => $cat['nombre'] ?? $code,
                'laboratory' => $labsByCode[$labCode] ?? ($labCode !== '' ? $labCode : null),
                'active_ingredient' => $drugsByCode[$drugCode] ?? ($drugCode !== '' && $drugCode !== '0' ? $drugCode : null),
                'discount_percentage' => $discountPct,
                'expiration' => $invItem['fecha_vencimiento'],
                'quantity' => max(0, (int) $invItem['existencia']),
                'unit_cost' => $priceUsd,
                'unit_cost_usd' => $priceUsd,
                'unit_cost_with_discount' => $priceUsdWithDiscount,
                'unit_cost_usd_with_discount' => $priceUsdWithDiscount,
                'credit_days' => $invItem['dias'],
                'is_active' => (int) $invItem['existencia'] > 0,
            ];
        }

        // 2. Descargar facturas del día o ventana configurada (VNT003 + VNT004)
        $normalizedInvoices = [];
        $datesToQuery = [];

        if (!empty($invoiceDate)) {
            $datesToQuery[] = $invoiceDate;
        } else {
            $lookback = max(1, (int) config('dronena.invoice_lookback_days', 3));
            for ($i = 0; $i < $lookback; $i++) {
                $datesToQuery[] = Carbon::now()->subDays($i)->format('Y-m-d');
            }
        }

        $processedInvoiceCodes = [];
        foreach ($datesToQuery as $queryDate) {
            try {
                $dailyList = $this->getDailyInvoices($connection, $queryDate, $sede);
            } catch (\Throwable $e) {
                Log::warning("[DRONENA API] Error consultando VNT003 para fecha {$queryDate}: " . $e->getMessage());
                continue;
            }

            foreach ($dailyList as $summary) {
                $invCode = $summary['codigo'] ?? '';
                if ($invCode === '' || isset($processedInvoiceCodes[$invCode])) {
                    continue;
                }
                $processedInvoiceCodes[$invCode] = true;

                try {
                    $detail = $this->getInvoiceDetail($connection, $invCode, $sede);
                    $normalizedInvoices[] = $this->mapInvoiceToErpFormat($detail, $catalogByCode);
                } catch (\Throwable $e) {
                    Log::warning("[DRONENA API] Error descargando factura VNT004 #{$invCode}: " . $e->getMessage());
                }
            }
        }

        return [
            'products' => $normalizedProducts,
            'invoices' => $normalizedInvoices,
        ];
    }

    /**
     * Resuelve la conexión API/HTTP activa para Droguería Nena (opcionalmente por supplier_id).
     */
    public function resolveApiConnection(?int $supplierId = null): SupplierConnection
    {
        $query = SupplierConnection::with('supplier')
            ->whereIn('type', ['api', 'http']);

        if ($supplierId !== null) {
            $connection = (clone $query)->where('supplier_id', $supplierId)->first();
            if ($connection) {
                return $connection;
            }
        }

        $connection = (clone $query)
            ->where(function ($q) {
                $q->where('host', 'LIKE', '%dronena%')
                    ->orWhereHas('supplier', function ($sq) {
                        $sq->where('name', 'LIKE', '%DRONENA%')
                            ->orWhere('name', 'LIKE', '%NENA%');
                    });
            })
            ->first();

        if (!$connection) {
            throw new Exception('No se encontró una conexión de tipo API/HTTP configurada para Droguería Nena.');
        }

        return $connection;
    }

    /**
     * Ejecuta una petición HTTP autenticada con GUID (reintenta 1 vez si el token expiró).
     */
    protected function requestJson(SupplierConnection $connection, string $method, string $endpoint, array $payload = []): array
    {
        $baseUrl = $this->resolveBaseUrl($connection);
        $url = rtrim($baseUrl, '/') . '/' . ltrim($endpoint, '/');

        $response = $this->sendAuthenticatedRequest($connection, $method, $url, $payload, false);

        if (in_array($response->status(), [401, 403], true)) {
            $response = $this->sendAuthenticatedRequest($connection, $method, $url, $payload, true);
        }

        if (!$response->successful()) {
            Log::error('[DRONENA API] Error en petición HTTP', [
                'method' => $method,
                'url' => $url,
                'status' => $response->status(),
                'body' => substr($response->body(), 0, 500),
            ]);
            throw new Exception("Error en API Droguería Nena ({$method} {$endpoint}, HTTP {$response->status()}): " . $this->extractErrorMessage($response));
        }

        $decoded = $response->json();

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Envía la petición HTTP con cabecera Authorization: Guid <GUID>.
     */
    protected function sendAuthenticatedRequest(
        SupplierConnection $connection,
        string $method,
        string $url,
        array $payload,
        bool $forceRefreshToken
    ): Response {
        $auth = $this->authenticate($connection, $forceRefreshToken);

        $request = Http::withHeaders([
            'Authorization' => 'Guid ' . $auth['guid'],
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ])
            ->withoutVerifying()
            ->timeout($this->resolveTimeout());

        return match (strtoupper($method)) {
            'PUT' => $request->put($url, $payload),
            'POST' => $request->post($url, $payload),
            default => $request->get($url, $payload),
        };
    }

    /**
     * Mapea una factura normalizada de VNT004 al formato esperado por SupplierQueryService::storeSupplierConnectionData.
     */
    protected function mapInvoiceToErpFormat(array $invoice, array $catalogByCode): array
    {
        $rate = (float) ($invoice['tasa'] ?? 0);
        if ($rate <= 0) {
            $rate = $this->resolveCurrentExchangeRate();
        }

        $totalBs = (float) ($invoice['total'] ?? 0);
        $totalUsd = (float) ($invoice['total_externo'] ?? 0);
        if ($totalUsd <= 0 && $totalBs > 0 && $rate > 0) {
            $totalUsd = round($totalBs / $rate, 2);
        }

        $lines = [];
        foreach ($invoice['detalles'] ?? [] as $det) {
            $prodCode = $det['codigo_producto'] ?? '';
            $cat = $catalogByCode[$prodCode] ?? [];
            $qty = max(1, (int) ($det['cantidad'] ?? 1));
            $unitCost = (float) ($det['precio'] ?? 0);
            $lineTotal = (float) ($det['monto_neto'] ?? round($unitCost * $qty, 2));

            $lines[] = [
                'barcode' => $det['codigo_barra'] ?: ($cat['codigo_barra'] ?? null),
                'name' => $cat['nombre'] ?? $prodCode,
                'quantity' => $qty,
                'unit_cost' => $unitCost,
                'total_cost' => $lineTotal,
                'lot_number' => $det['lote'] !== '' ? $det['lote'] : null,
                'expiration_date' => $det['fecha_expira'],
                'tax_enabled' => ((float) ($det['impuesto'] ?? 0)) > 0,
            ];
        }

        $taxableBase = (float) ($invoice['gravado_externo'] ?? 0);
        $exemptAmount = (float) ($invoice['exento_externo'] ?? 0);
        $taxAmount = (float) ($invoice['impuesto'] ?? 0);

        return [
            'status' => 'pending',
            'header' => [
                'invoice_number' => $invoice['numero_factura'],
                'control_number' => null,
                'created_invoice_date' => $invoice['fecha_emision'] ?? now()->toDateString(),
                'exp_date' => $invoice['fecha_vencimiento'],
                'payment_date' => $invoice['fecha_vencimiento'],
                'currency' => 'Bs',
                'total_amount' => $totalBs,
                'total_usd' => $totalUsd,
                'exchange_rate' => $rate,
                'taxable_base' => $taxableBase > 0 && $rate > 0 ? round($taxableBase * $rate, 2) : 0,
                'tax_amount' => $taxAmount,
                'exempt_amount' => $exemptAmount > 0 && $rate > 0 ? round($exemptAmount * $rate, 2) : 0,
                'net_payable_amount' => $totalBs,
            ],
            'lines' => $lines,
        ];
    }

    /**
     * Resuelve el código de producto de Droguería Nena para un renglón de AutoOrder.
     */
    protected function resolveOrderItemCode(AutoOrder $autoOrder, mixed $detail): string
    {
        $code = $detail->productSupplier?->cod_supplier;
        if ($code === '0' || $code === 0) {
            $code = null;
        }

        if (empty($code) && !empty($detail->product_suppliers_id)) {
            $psDirect = ProductSupplier::withTrashed()->find($detail->product_suppliers_id);
            $code = $psDirect?->cod_supplier;
            if ($code === '0' || $code === 0) {
                $code = null;
            }
        }

        if (empty($code)) {
            $barcode = $detail->product?->barcode ?? $detail->productSupplier?->barcode_match;
            $nenaPs = ProductSupplier::where('supplier_id', $autoOrder->supplier_id)
                ->where(function ($q) use ($detail, $barcode) {
                    if (!empty($detail->product_id)) {
                        $q->where('product_id', $detail->product_id);
                    }
                    if (!empty($barcode)) {
                        $q->orWhere('barcode_match', $barcode);
                    }
                })
                ->whereNotNull('cod_supplier')
                ->whereNotIn('cod_supplier', ['0', '', 'NULL'])
                ->first();

            $code = $nenaPs?->cod_supplier;
        }

        if (empty($code) || $code === '0' || $code === 0) {
            $code = $detail->productSupplier?->barcode_match
                ?? $detail->product?->barcode
                ?? (string) ($detail->product_id ?? $detail->id);
        }

        return trim((string) $code);
    }

    /**
     * Resuelve la URL base de la API desde la conexión o configuración.
     */
    protected function resolveBaseUrl(SupplierConnection $connection): string
    {
        $host = trim((string) ($connection->host ?? ''));
        if ($host === '') {
            return rtrim((string) config('dronena.base_url', 'http://test.dronena.com:8083'), '/');
        }

        if (!preg_match('#^https?://#i', $host)) {
            $host = 'http://' . $host;
        }

        $parsed = parse_url($host);
        $scheme = $parsed['scheme'] ?? 'http';
        $hostname = $parsed['host'] ?? '';
        $port = $parsed['port'] ?? (!empty($connection->port) ? (int) $connection->port : null);

        if ($hostname === '') {
            return rtrim((string) config('dronena.base_url', 'http://test.dronena.com:8083'), '/');
        }

        return $port ? "{$scheme}://{$hostname}:{$port}" : "{$scheme}://{$hostname}";
    }

    /**
     * Resuelve usuario y contraseña desencriptada de la conexión API.
     *
     * @return array{0: string, 1: string}
     */
    protected function resolveCredentials(SupplierConnection $connection): array
    {
        $username = trim((string) ($connection->username ?? ''));
        $rawPassword = (string) ($connection->password ?? '');
        $password = $rawPassword;

        if ($rawPassword !== '') {
            try {
                $decrypted = FtpCrypt::decrypt($rawPassword);
                if (!empty($decrypted)) {
                    $password = $decrypted;
                }
            } catch (\Throwable) {
                $password = $rawPassword;
            }
        }

        if ($username === '' || $password === '') {
            throw new Exception('Faltan usuario o contraseña en la conexión API de Droguería Nena.');
        }

        return [$username, $password];
    }

    /**
     * Resuelve el código de cliente asignado por Droguería Nena.
     */
    protected function resolveClientCode(SupplierConnection $connection): string
    {
        $candidates = [
            $connection->client_code ?? null,
            $connection->structure['client_code'] ?? null,
            $connection->structure['codigo_cliente'] ?? null,
            $connection->structure['codigoCliente'] ?? null,
            $connection->username ?? null,
        ];

        foreach ($candidates as $candidate) {
            $value = trim((string) $candidate);
            if ($value !== '') {
                return $value;
            }
        }

        throw new Exception('No se ha configurado el código de cliente (client_code) para la API de Droguería Nena.');
    }

    /**
     * Resuelve el código de sede (DN o DC).
     */
    protected function resolveBranchCode(SupplierConnection $connection, ?string $override = null): string
    {
        $raw = $override
            ?? ($connection->structure['branch_code'] ?? null)
            ?? ($connection->structure['sede'] ?? null)
            ?? ($connection->structure['codigoSede'] ?? null)
            ?? config('dronena.default_branch', DronenaBranch::BARQUISIMETO->value);

        $code = strtoupper(trim((string) $raw));

        return in_array($code, DronenaBranch::codes(), true)
            ? $code
            : DronenaBranch::BARQUISIMETO->value;
    }

    /**
     * Convierte enteros con 2 decimales implícitos (división entre 100 según especificación).
     */
    protected function fromCents(mixed $value): float
    {
        if (!is_numeric($value)) {
            return 0.0;
        }

        return round(((float) $value) / 100, 2);
    }

    /**
     * Convierte fecha AAAAMMDD de Droguería Nena a YYYY-MM-DD.
     */
    protected function parseDronenaDate(mixed $value): ?string
    {
        $clean = preg_replace('/\D/', '', (string) $value);
        if (!$clean || strlen($clean) !== 8) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Ymd', $clean)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Formatea una fecha cualquiera a AAAAMMDD para consultas a Droguería Nena.
     */
    protected function formatDronenaDate(?string $date = null): string
    {
        if (empty($date)) {
            return Carbon::now()->format('Ymd');
        }

        $digits = preg_replace('/\D/', '', $date);
        if ($digits && strlen($digits) === 8) {
            return $digits;
        }

        return Carbon::parse($date)->format('Ymd');
    }

    /**
     * Normaliza booleanos inconsistentes (1, 0, true, false, "True", "False").
     */
    protected function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        $str = strtolower(trim((string) $value));

        return in_array($str, ['1', 'true', 'si', 'yes'], true);
    }

    /**
     * Extrae listas anidadas tolerando variaciones de claves entre tabla y ejemplos JSON.
     *
     * @param array<int, string> $paths
     * @return array<int, array<string, mixed>>
     */
    protected function extractList(array $data, array $paths): array
    {
        foreach ($paths as $path) {
            $current = $data;
            $found = true;

            foreach (explode('.', $path) as $segment) {
                if (is_array($current) && array_key_exists($segment, $current)) {
                    $current = $current[$segment];
                } else {
                    $found = false;
                    break;
                }
            }

            if ($found && is_array($current)) {
                if (array_is_list($current)) {
                    return array_values(array_filter($current, 'is_array'));
                }

                // Caso de un único objeto retornado sin envolver en lista
                return [$current];
            }
        }

        return array_is_list($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    /**
     * Obtiene la tasa de cambio vigente en Bs.
     */
    protected function resolveCurrentExchangeRate(): float
    {
        $rate = (float) (ExchangeRate::whereIn('currency_code', ['BS', 'VES'])
            ->orderByDesc('created_at')
            ->value('rate') ?? 0);

        return $rate > 0 ? $rate : 1.0;
    }

    /**
     * Construye clave única de caché para el token GUID.
     */
    protected function buildTokenCacheKey(SupplierConnection $connection, string $baseUrl, string $username): string
    {
        $tenantPrefix = function_exists('tenant') && tenant('id') ? tenant('id') : 'central';

        return 'dronena_api_guid_' . $tenantPrefix . '_' . ($connection->id ?? 0) . '_' . md5($baseUrl . '|' . $username);
    }

    /**
     * Timeout configurado en segundos.
     */
    protected function resolveTimeout(): int
    {
        return max(10, (int) config('dronena.timeout', 90));
    }

    /**
     * Extrae mensaje legible de una respuesta HTTP fallida.
     */
    protected function extractErrorMessage(Response $response): string
    {
        $json = $response->json();
        if (is_array($json)) {
            $msg = $json['message'] ?? $json['Message'] ?? $json['error'] ?? $json['Error'] ?? null;
            if (is_string($msg) && $msg !== '') {
                return $msg;
            }
        }

        $body = trim($response->body());
        if ($body !== '') {
            return substr($body, 0, 300);
        }

        $reason = trim($response->reason());

        return $reason !== '' ? $reason : 'Sin detalle de error del servidor';
    }
}
