<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\AutoOrder;
use App\Models\AutoOrder as ModelsAutoOrder;
use App\Models\Supplier;
use App\Repositories\AutoOrderDetailsRepository;
use App\Repositories\AutoOrdersRepository;
use DateTime;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Product;

class AutoOrderServices implements AutoOrder
{
    public function __construct(
        protected AutoOrdersRepository $autoOrdersRepository,
        protected AutoOrderDetailsRepository $autoOrderDetailsRepository,
    ) {}

    private function enrichDetailWithRnk1(array $detail): array
    {
        if (!isset($detail['best_supplier_id']) || !isset($detail['best_unit_cost_usd'])) {
            $psId = isset($detail['product_suppliers_id']) ? (int) $detail['product_suppliers_id'] : null;
            $productId = isset($detail['product_id']) ? (int) $detail['product_id'] : null;
            if ($psId || $productId) {
                $comparison = app(\App\Services\Suppliers\SupplierComparatorService::class)->compareProductOffers([
                    'product_supplier_id' => $psId,
                    'product_id'          => $productId,
                ]);
                $first = $comparison['offers'][0] ?? null;
                if ($first) {
                    $detail['best_supplier_id'] = $first['supplier_id'];
                    $detail['best_unit_cost_usd'] = $first['effective_cost_usd'];
                }
            }
        }

        return $detail;
    }

    public function create(array $order): ModelsAutoOrder
    {
        $today = new DateTime("now");
        $order["order_date"] = $today->format("Y-m-d");

        $existingOrder = ModelsAutoOrder::where('supplier_id', $order['supplier_id'])
            ->where('status', \App\Enums\AutoOrderStatus::PENDING)
            ->orderByDesc("created_at")
            ->first();

        if ($existingOrder) {
            foreach ($order["details"] as $detail) {
                $productId = $detail["product_suppliers_id"];
                $quantity = $detail["quantity"];
                $subtotal = $detail["subtotal"] ?? ($quantity * $detail["unit_cost"]);

                $existingDetail = $existingOrder->details()->where('product_suppliers_id', $productId)->first();
                
                if ($existingDetail) {
                    $existingDetail->increment('quantity', $quantity);
                    $existingDetail->increment('subtotal', $subtotal);
                } else {
                    $detail["order_id"] = $existingOrder->id;
                    $this->autoOrderDetailsRepository->create($this->enrichDetailWithRnk1($detail));
                    $existingOrder->increment("total_items", 1);
                }
                
                $existingOrder->increment("total_quantity", $quantity);
                $existingOrder->increment("total_amount", $subtotal);
            }
            $existingOrder->details;
            return $existingOrder;
        }

        $autoOrder = $this->autoOrdersRepository->create($order);
        foreach ($order["details"] as $key => $detail) {
            # code...
            $detail["order_id"] = $autoOrder->id;
            // $detail["final_cost"] = 0;
            $autoOrderDetail = $this->autoOrderDetailsRepository->create($this->enrichDetailWithRnk1($detail));
        }
        $autoOrder->details;
        return $autoOrder;
    }

    public function createMultiple(array $orders, array $withoutSupplierIds = []): array
    {
        /*$listAutoOrders = [];

        foreach ($orders as $key => $order) {
            $details = $order['details'] ?? [];
            if (count($details) <= 1) {
                $listAutoOrders[] = $this->create($order);
                continue;
            }
            $productIds = collect($details)->pluck('product_id')->filter()->unique()->all();
            $flags = !empty($productIds)
                ? Product::whereIn('id', $productIds)->get(['id', 'psychotropic', 'requires_cold_chain'])->keyBy('id')
                : collect();
            $buckets = [];
            foreach ($details as $d) {
                $p = isset($d['product_id']) ? $flags->get($d['product_id']) : null;
                $bucketKey = $p?->psychotropic ? 'psychotropic' : ($p?->requires_cold_chain ? 'cold_chain' : 'normal');
                $buckets[$bucketKey][] = $d;
            }
            foreach ($buckets as $bucketDetails) {
                $subOrder = $order;
                $subOrder['details'] = $bucketDetails;
                $subOrder['total_items'] = count($bucketDetails);
                $subOrder['total_quantity'] = (int) collect($bucketDetails)->sum('quantity');
                $subOrder['total_amount'] = round((float) collect($bucketDetails)->sum('subtotal'), 2);
                $listAutoOrders[] = $this->create($subOrder);
            }
        }

        return $listAutoOrders;*/
        return DB::transaction(function () use ($orders, $withoutSupplierIds) {
        
        $listAutoOrders = [];

        // 1. Crear las órdenes normales
        foreach ($orders as $order) {
            $details = $order['details'] ?? [];
            if (count($details) <= 1) {
                $listAutoOrders[] = $this->create($order);
                continue;
            }
            $productIds = collect($details)->pluck('product_id')->filter()->unique()->all();
            $flags = !empty($productIds)
                ? Product::whereIn('id', $productIds)->get(['id', 'psychotropic', 'requires_cold_chain'])->keyBy('id')
                : collect();
            $buckets = [];
            foreach ($details as $d) {
                $p = isset($d['product_id']) ? $flags->get($d['product_id']) : null;
                $bucketKey = $p?->psychotropic ? 'psychotropic' : ($p?->requires_cold_chain ? 'cold_chain' : 'normal');
                $buckets[$bucketKey][] = $d;
            }
            foreach ($buckets as $bucketDetails) {
                $subOrder = $order;
                $subOrder['details'] = $bucketDetails;
                $subOrder['total_items'] = count($bucketDetails);
                $subOrder['total_quantity'] = (int) collect($bucketDetails)->sum('quantity');
                $subOrder['total_amount'] = round((float) collect($bucketDetails)->sum('subtotal'), 2);
                $listAutoOrders[] = $this->create($subOrder);
            }
        }

        // 2. MARCAR SOLO LOS QUE NO TIENEN PROVEEDOR
        if (!empty($withoutSupplierIds)) {
            Product::whereIn('id', $withoutSupplierIds)
                ->update(['is_ordered' => true]);
        }

        return $listAutoOrders;
        });
    }


    public function getMarkedProductsWithoutSupplier(int $perPage = 10, string $sortBy = 'id', string $order = 'desc')
    {
        return Product::select([
            'products.*', 
            // Subconsulta para sumar la cantidad total en todos los lotes del producto
            DB::raw('(SELECT COALESCE(SUM(quantity), 0) 
                      FROM product_lots 
                      WHERE product_id = products.id) AS lote_quantity')
        ])
        ->where('is_ordered', true)
        ->with('laboratory:id,name')
        ->orderBy($sortBy, $order)
        ->paginate($perPage);
    }
}
