<?php

declare(strict_types=1);

namespace App\Services\Invoices;

use App\Models\Invoice;
use App\Models\Product;
use App\Models\SuppliersConfigProduct;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InvoiceQueryService
{
    public function getInvoicesQuery(Request $request): Builder
    {
        // IMPORTANTE: Las facturas se muestran a TODOS los usuarios sin filtrar por usuario
        // No se aplica ningún filtro por uploaded_by, registered_by, ordered_by, etc.
        $query = Invoice::query()->with([
            'supplier:id,name,social_reason,rif',
            'orderedBy:id,username'
        ]);

        if ($request->filled('status')) {
            $statuses = is_array($request->status) ? $request->status : [$request->status];
            $query->whereIn('status', $statuses);

            // Las Notas de Débito (ND) no son facturas de compra para carga de inventario; no deben aparecer en pendientes
            if (in_array('pending', $statuses)) {
                $query->where('invoice_number', 'NOT LIKE', 'ND%');
            }
        } else {
            $query->where('status', '!=', 'deleted');
        }

        if ($request->filled('q')) {
            $query->where(function ($q) use ($request) {
                $q->where('invoice_number', 'like', '%' . $request->q . '%')
                    ->orWhere('control_number', 'like', '%' . $request->q . '%')
                    ->orWhereHas('supplier', function ($supplierQuery) use ($request) {
                        $supplierQuery->where('name', 'like', '%' . $request->q . '%');
                    });
            });
        }

        if ($request->filled('supplierId')) {
            $query->where('supplier_id', $request->supplierId);
        }

        $dateColumn = 'created_invoice_date';
        if ($request->input('status') && in_array('pending', (array) $request->input('status'))) {
            $dateColumn = 'received_date';
        }

        if ($request->filled('startDate')) {
            $query->whereDate($dateColumn, '>=', $request->startDate);
        }
        if ($request->filled('endDate')) {
            $query->whereDate($dateColumn, '<=', $request->endDate);
        }

        if ($request->filled('sortBy') && $request->filled('orderBy')) {
            if ($request->sortBy === 'supplier.name') {
                $query->join('suppliers', 'invoices.supplier_id', '=', 'suppliers.id')
                    ->orderBy('suppliers.name', $request->orderBy)
                    ->select('invoices.*');
            } else {
                $query->select('invoices.*')->orderBy($request->sortBy, $request->orderBy);
            }
        } else {
            $query->select('invoices.*')->orderBy('invoices.id', 'desc');
        }

        // Si estamos buscando facturas por ordenar, incluir un resumen de las localizaciones
        if ($request->input('status') === 'to_order' || (is_array($request->input('status')) && in_array('to_order', $request->input('status')))) {
            $query->leftJoin('invoice_details', function ($join) {
                    $join->on('invoices.id', '=', 'invoice_details.invoice_id')
                         ->whereNotIn('invoice_details.location', ['N/A', 'Por Asignar']);
                })
                ->groupBy('invoices.id')
                ->selectRaw('GROUP_CONCAT(DISTINCT invoice_details.location SEPARATOR ", ") as locations_summary');
        }

        return $query;
    }

    public function getInvoiceDetails(Invoice $invoice): Collection
    {
        // 1. Cargar detalles normales y devoluciones con relaciones esenciales
        $normalDetails = $invoice->details()
            ->with(['product.laboratory:id,name', 'product.variants', 'variant'])
            ->orderBy('display_order', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $returnDetails = $invoice->returns()
            ->with(['product.laboratory:id,name', 'product.variants', 'variant'])
            ->get()
            ->map(function ($returnItem) {
                $unitCostUSD = ($returnItem->quantity > 0)
                    ? ($returnItem->amount_refunded / $returnItem->quantity)
                    : 0;

                return (object) [
                    'id' => 'return_' . $returnItem->id,
                    'product_id' => $returnItem->product_id,
                    'product' => $returnItem->product,
                    'quantity' => $returnItem->quantity,
                    'unit_cost' => $unitCostUSD,
                    'total_cost' => $returnItem->amount_refunded,
                    'lot_number' => $returnItem->lot_number,
                    'expiration_date' => $returnItem->expiration_date,
                    'location' => 'N/A',
                    'tax_enabled' => (bool) ($returnItem->product?->iva ?? false),
                    'is_return' => true,
                    'auto_order_unit_cost_usd' => null,
                ];
            });

        // 2. Si no hay detalles registrados, intentar cargar de autoórdenes activas (fallback)
        if ($normalDetails->isEmpty() && $returnDetails->isEmpty()) {
            $autoOrderDetails = collect();

            $selectableAutoOrders = $invoice->supplier ? $invoice->supplier->autoOrders()
                ->where('status', 0)
                ->with(['details' => function ($query) {
                    $query->where('status', 0)->with('productSupplier.product.laboratory:id,name');
                }])
                ->get() : collect();

            foreach ($selectableAutoOrders as $autoOrder) {
                foreach ($autoOrder->details as $autoOrderDetail) {
                    if ($autoOrderDetail->productSupplier && $autoOrderDetail->productSupplier->product) {
                        $product = $autoOrderDetail->productSupplier->product;

                        $autoOrderDetails->push((object) [
                            'id' => 'auto_' . $autoOrderDetail->id,
                            'product_id' => $product->id,
                            'product' => $product,
                            'quantity' => $autoOrderDetail->quantity,
                            'unit_cost' => $autoOrderDetail->unit_cost,
                            'total_cost' => $autoOrderDetail->subtotal,
                            'lot_number' => '',
                            'location' => 'Por Asignar',
                            'tax_enabled' => (bool) ($product->iva ?? false),
                            'is_return' => false,
                            'expiration_date' => $autoOrderDetail->productSupplier->expiration,
                            'auto_order_detail_id' => $autoOrderDetail->id,
                            'auto_order_unit_cost_usd' => (float) $autoOrderDetail->unit_cost,
                        ]);
                    }
                }
            }

            return $autoOrderDetails;
        }

        // 3. Obtener precios de autoórdenes activas SOLO para los productos presentes en la factura (sin subconsultas correlacionadas masivas)
        $productIds = $normalDetails->pluck('product_id')->filter()->unique()->values()->all();
        $autoOrderPrices = collect();

        if (!empty($productIds) && $invoice->supplier_id) {
            $autoOrderPrices = DB::table('auto_order_details as aod')
                ->join('auto_orders as ao', 'aod.order_id', '=', 'ao.id')
                ->join('product_suppliers as ps', 'aod.product_suppliers_id', '=', 'ps.id')
                ->where('ao.supplier_id', $invoice->supplier_id)
                ->whereIn('ao.status', [0, 1]) // PENDING o SENT
                ->whereNull('ao.deleted_at')
                ->whereNull('aod.deleted_at')
                ->whereIn('ps.product_id', $productIds)
                ->select('ps.product_id', 'aod.unit_cost', 'aod.id')
                ->orderBy('aod.id', 'desc')
                ->get()
                ->unique('product_id')
                ->keyBy('product_id');
        }

        $normalDetails = $normalDetails->map(function ($detail) use ($autoOrderPrices) {
            $detail->is_return = false;
            $autoOrderRef = $autoOrderPrices->get($detail->product_id);
            $detail->auto_order_unit_cost_usd = $autoOrderRef
                ? (float) $autoOrderRef->unit_cost
                : null;

            return $detail;
        });

        return collect(array_merge($normalDetails->all(), $returnDetails->all()));
    }

    public function getSuggestedAndExistingDetails(Invoice $invoice): Collection
    {
        if ($invoice->details()->exists()) {
            return $invoice->details()->with(['product.laboratory'])->get();
        } else {
            $configuredProducts = SuppliersConfigProduct::query()
                ->where('supplier_id', $invoice->supplier_id)
                ->join('products', 'suppliers_config_products.barcode', '=', 'products.barcode')
                ->select(
                    'products.id as product_id',
                    'products.name as product_name',
                    'products.is_deleted',
                    'products.is_pending_approval',
                    'suppliers_config_products.price as supplier_price'
                )
                ->get();

            return $configuredProducts->map(function ($productData) {
                return [
                    'id' => 'new-' . $productData->product_id,
                    'invoice_id' => null,
                    'product' => [
                        'id' => $productData->product_id,
                        'name' => $productData->product_name,
                        'is_deleted' => (bool) $productData->is_deleted,
                        'is_pending_approval' => (bool) $productData->is_pending_approval,
                    ],
                    'quantity' => 1,
                    'unit_cost' => $productData->supplier_price,
                    'lot_number' => null,
                    'expiration_date' => null,
                    'location' => null,
                    'total_cost' => $productData->supplier_price,
                ];
            });
        }
    }

    public function getInvoiceById(Invoice $invoice): Invoice
    {
        $invoice->load(['supplier', 'discountRule', 'uploadedBy', 'registeredBy', 'loadedBy', 'orderedBy']);

        return $invoice;
    }

    public function calculateSupplierDebts(): float
    {
        $totalDebts = Invoice::where(function ($query) {
            $query->where('status_payment', 0)
                ->orWhereNull('status_payment');
        })
            ->where('status', '!=', 'deleted')  // Excluir facturas eliminadas lógicamente
            ->where('total_usd', '>', 0)
            ->sum('total_usd');

        return (float) ($totalDebts ?? 0);
    }

    public function matchBarcodeWithAutoOrder(string $barcode, int $supplierId, ?int $autoOrderId = null): ?object
    {
        // 1. Buscar el producto por barcode
        $product = Product::with(['laboratory'])->where('barcode', $barcode)->first();

        if (!$product) {
            return null;
        }

        // 2. Si hay autoOrderId, buscar si el producto pertenece a la orden
        $autoOrderDetail = null;
        if ($autoOrderId) {
            $autoOrderDetail = DB::table('auto_order_details')
                ->join('product_suppliers', 'auto_order_details.product_suppliers_id', '=', 'product_suppliers.id')
                ->where('auto_order_details.order_id', $autoOrderId)
                ->where('product_suppliers.product_id', $product->id)
                ->where('product_suppliers.supplier_id', $supplierId)
                ->select(
                    'auto_order_details.id as auto_order_detail_id',
                    'auto_order_details.quantity',
                    'auto_order_details.unit_cost',
                    'auto_order_details.subtotal',
                    'product_suppliers.expiration',
                    'product_suppliers.price as supplier_price'
                )
                ->first();
        }

        if (!$autoOrderDetail) {
            return (object) [
                'status' => 'warning',
                'message' => $autoOrderId ? 'El producto no está en la Auto-Orden.' : 'No hay Auto-Orden vinculada.',
                'data' => [
                    'id' => 'new_' . time(),
                    'product_id' => $product->id,
                    'product' => $product,
                    'quantity' => 0,
                    'unit_cost' => $product->unit_cost ?? 0,
                    'total_cost' => 0,
                    'lot_number' => '',
                    'location' => 'Por Asignar',
                    'tax_enabled' => $product->iva ?? false,
                    'is_return' => false,
                    'expiration_date' => null,
                ]
            ];
        }

        return (object) [
            'id' => 'auto_' . $autoOrderDetail->auto_order_detail_id,
            'product_id' => $product->id,
            'product' => $product,
            'quantity' => $autoOrderDetail->quantity,
            'unit_cost' => $autoOrderDetail->unit_cost,
            'total_cost' => $autoOrderDetail->subtotal,
            'lot_number' => '',
            'location' => 'Por Asignar',
            'tax_enabled' => $product->iva ?? false,
            'is_return' => false,
            'expiration_date' => $autoOrderDetail->expiration,
            'auto_order_detail_id' => $autoOrderDetail->auto_order_detail_id,
        ];
    }
}
