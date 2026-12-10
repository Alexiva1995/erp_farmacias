<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\InventoryBookContract;
use App\Enums\PurchaseBookPeriodType;
use App\Enums\PurchaseBookStatus;
use App\Models\GeneralSetting;
use App\Models\InventoryBook;
use App\Models\InventoryBookEntry;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\Product;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class InventoryBookRepository implements InventoryBookContract
{
    public function getBooks(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = InventoryBook::with(['closedByUser:id,name'])
            ->orderBy('year', 'desc')
            ->orderBy('month', 'desc')
            ->orderBy('fortnight', 'desc');

        if (!empty($filters['year'])) {
            $query->where('year', (int) $filters['year']);
        }

        if (!empty($filters['month'])) {
            $query->where('month', (int) $filters['month']);
        }

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->paginate($perPage);
    }

    public function findOrCreateBook(int $year, int $month, ?int $fortnight = null): InventoryBook
    {
        $generalSetting = GeneralSetting::first();
        $isSpecialTaxpayer = $generalSetting && (
            $generalSetting->special_taxpayer_status === 'activada' ||
            (bool) $generalSetting->enable_ce
        );

        $periodType = $isSpecialTaxpayer ? PurchaseBookPeriodType::FORTNIGHTLY : PurchaseBookPeriodType::MONTHLY;

        if ($periodType === PurchaseBookPeriodType::FORTNIGHTLY) {
            $fortnight = $fortnight ?? (now()->day <= 15 ? 1 : 2);
            $startDate = Carbon::create($year, $month, $fortnight === 1 ? 1 : 16)->startOfDay();
            $endDate = $fortnight === 1
                ? Carbon::create($year, $month, 15)->endOfDay()
                : Carbon::create($year, $month, 1)->endOfMonth()->endOfDay();
        } else {
            $fortnight = null;
            $startDate = Carbon::create($year, $month, 1)->startOfDay();
            $endDate = Carbon::create($year, $month, 1)->endOfMonth()->endOfDay();
        }

        $query = InventoryBook::where('year', $year)->where('month', $month);
        if ($fortnight !== null) {
            $query->where('fortnight', $fortnight);
        } else {
            $query->whereNull('fortnight');
        }

        $book = $query->first();

        if (!$book) {
            $book = InventoryBook::create([
                'period_type' => $periodType,
                'year' => $year,
                'month' => $month,
                'fortnight' => $fortnight,
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'status' => PurchaseBookStatus::OPEN,
                'include_negative_adjustments_as_withdrawals' => true,
            ]);

            $this->syncTransactions($book);
        }

        return $book->fresh(['entries', 'closedByUser']);
    }

    public function getBookById(int $id): InventoryBook
    {
        return InventoryBook::with([
            'entries' => fn($query) => $query->orderBy('operation_number', 'asc'),
            'closedByUser:id,name',
        ])->findOrFail($id);
    }

    public function syncTransactions(InventoryBook $book): InventoryBook
    {
        if ($book->isClosed()) {
            return $book;
        }

        $startDateStr = Carbon::parse($book->start_date)->startOfDay()->toDateTimeString();
        $endDateStr = Carbon::parse($book->end_date)->endOfDay()->toDateTimeString();
        $startDateOnly = Carbon::parse($book->start_date)->toDateString();
        $endDateOnly = Carbon::parse($book->end_date)->toDateString();

        // 1. Obtener existencias iniciales desde el libro inmediatamente anterior por fecha de cierre
        $previousBook = InventoryBook::where('end_date', '<', $startDateOnly)
            ->whereHas('entries')
            ->orderBy('end_date', 'desc')
            ->orderBy('id', 'desc')
            ->first();

        $previousFinalStocks = [];
        $previousCostsBs = [];
        if ($previousBook) {
            $prevEntries = InventoryBookEntry::where('inventory_book_id', $previousBook->id)->get();
            foreach ($prevEntries as $pe) {
                $previousFinalStocks[$pe->product_id] = (float) $pe->final_stock;
                $previousCostsBs[$pe->product_id] = (float) $pe->unit_cost_bs;
            }
        }

        // Obtener tasa BCV oficial vigente para conversiones de respaldo
        $resourceService = app(\App\Services\Resources\ResourceService::class);
        $bcvRate = (float) $resourceService->getExchangeRate('BS');
        if ($bcvRate <= 0) {
            $bcvRate = (float) $resourceService->getExchangeRate('BCV');
        }
        if ($bcvRate <= 0) {
            $generalSetting = GeneralSetting::first();
            $bcvRate = (float) ($generalSetting?->exchange_rate ?? 1.0);
        }
        if ($bcvRate <= 0) {
            $bcvRate = 1.0;
        }

        // 2. Entradas por compras en el período (InvoiceDetail de facturas del período según fecha de recibo)
        $purchaseDetails = DB::table('invoice_details')
            ->join('invoices', 'invoice_details.invoice_id', '=', 'invoices.id')
            ->whereRaw('COALESCE(invoices.received_date, invoices.created_invoice_date) BETWEEN ? AND ?', [$startDateOnly, $endDateOnly])
            ->where('invoices.status', '!=', 'cancelled')
            ->where('invoices.is_expense', false)
            ->whereNotNull('invoice_details.product_id')
            ->select(
                'invoice_details.product_id',
                'invoice_details.quantity',
                'invoice_details.unit_cost',
                'invoices.currency',
                'invoices.exchange_rate',
                'invoices.received_date',
                'invoice_details.id as detail_id'
            )
            ->orderByRaw('COALESCE(invoices.received_date, invoices.created_invoice_date) asc')
            ->orderBy('invoice_details.id', 'asc')
            ->get();

        $purchaseTotals = [];
        $purchaseCostTotalsBs = [];
        $lastPurchaseCostBs = [];
        foreach ($purchaseDetails as $pd) {
            $pid = (int) $pd->product_id;
            $qty = (float) $pd->quantity;
            $purchaseTotals[$pid] = ($purchaseTotals[$pid] ?? 0) + $qty;

            // Determinar costo en Bs solo multiplicando por tasa cuando la factura está en USD
            $invRate = (float) $pd->exchange_rate;
            if ($invRate <= 0) {
                $invRate = $bcvRate;
            }

            $costBs = strtoupper((string) $pd->currency) === 'USD'
                ? ((float) $pd->unit_cost * $invRate)
                : (float) $pd->unit_cost;

            $purchaseCostTotalsBs[$pid] = ($purchaseCostTotalsBs[$pid] ?? 0) + ($qty * $costBs);
            $lastPurchaseCostBs[$pid] = $costBs;
        }

        // Últimas compras históricas registradas en facturas anteriores al inicio del período
        $historicalPurchasesBeforeStart = DB::table('invoice_details')
            ->join('invoices', 'invoice_details.invoice_id', '=', 'invoices.id')
            ->where('invoices.status', '!=', 'cancelled')
            ->where('invoices.is_expense', false)
            ->whereNotNull('invoice_details.product_id')
            ->whereRaw('COALESCE(invoices.received_date, invoices.created_invoice_date) < ?', [$startDateOnly])
            ->select(
                'invoice_details.product_id',
                'invoice_details.unit_cost',
                'invoices.currency',
                'invoices.exchange_rate',
                'invoices.received_date'
            )
            ->orderByRaw('COALESCE(invoices.received_date, invoices.created_invoice_date) desc')
            ->orderBy('invoice_details.id', 'desc')
            ->get()
            ->unique('product_id')
            ->keyBy('product_id');

        // 3. Salidas por ventas en el período:
        // A) Fuente primaria: order_details + orders (órdenes completadas o cerradas en el período)
        $orderSales = DB::table('order_details')
            ->join('orders', 'orders.id', '=', 'order_details.order_id')
            ->whereIn('orders.status', ['Completed', 'completed', 'closed', 'Closed'])
            ->whereNotNull('order_details.product_id')
            ->whereRaw('COALESCE(orders.order_date, orders.created_at) BETWEEN ? AND ?', [$startDateStr, $endDateStr])
            ->groupBy('order_details.product_id')
            ->select('order_details.product_id')
            ->selectRaw('SUM(order_details.quantity) as total_sold')
            ->pluck('total_sold', 'order_details.product_id')
            ->all();

        // B) Fuente secundaria: inventory_movements con ABS() para ventas registradas por movimientos
        $movementSales = DB::table('inventory_movements')
            ->whereBetween('movement_date', [$startDateStr, $endDateStr])
            ->whereIn('movement_type', ['sale', 'Venta'])
            ->groupBy('product_id')
            ->select('product_id')
            ->selectRaw('SUM(ABS(quantity)) as total_movement_sales')
            ->pluck('total_movement_sales', 'product_id')
            ->all();

        $salesTotals = [];
        foreach ($orderSales as $pid => $qty) {
            $salesTotals[(int) $pid] = (float) $qty;
        }
        foreach ($movementSales as $pid => $qty) {
            $pidInt = (int) $pid;
            $salesTotals[$pidInt] = max((float) ($salesTotals[$pidInt] ?? 0), (float) $qty);
        }

        // C) Descontar devoluciones de venta
        $returnSales = DB::table('inventory_movements')
            ->whereBetween('movement_date', [$startDateStr, $endDateStr])
            ->whereIn('movement_type', ['return', 'Devolución'])
            ->groupBy('product_id')
            ->select('product_id')
            ->selectRaw('SUM(ABS(quantity)) as total_returns')
            ->pluck('total_returns', 'product_id')
            ->all();

        foreach ($returnSales as $pid => $retQty) {
            $pidInt = (int) $pid;
            if (isset($salesTotals[$pidInt])) {
                $salesTotals[$pidInt] = max(0, $salesTotals[$pidInt] - (float) $retQty);
            }
        }

        // 4. Retiros (ajustes negativos, pérdidas, vencidos) agrupados en SQL
        $withdrawalTotals = [];
        if ($book->include_negative_adjustments_as_withdrawals) {
            $withdrawalTotals = DB::table('inventory_movements')
                ->whereBetween('movement_date', [$startDateStr, $endDateStr])
                ->whereIn('movement_type', ['loss', 'expired', 'adjustment', 'Pérdida', 'Caducado', 'Ajuste'])
                ->groupBy('product_id')
                ->select('product_id')
                ->selectRaw("
                    SUM(
                        CASE 
                            WHEN LOWER(movement_type) IN ('adjustment', 'ajuste') THEN 
                                CASE WHEN stock_before > stock_after THEN (stock_before - stock_after)
                                     WHEN quantity < 0 THEN ABS(quantity)
                                     ELSE 0 END
                            ELSE ABS(quantity)
                        END
                    ) as total_withdrawals
                ")
                ->pluck('total_withdrawals', 'product_id')
                ->all();
        }

        // 5. Autoconsumos agrupados en SQL
        $selfConsumptionTotals = DB::table('inventory_movements')
            ->whereBetween('movement_date', [$startDateStr, $endDateStr])
            ->whereIn('movement_type', ['consumption', 'autoconsumo', 'Autoconsumo'])
            ->groupBy('product_id')
            ->select('product_id')
            ->selectRaw('SUM(ABS(quantity)) as total_consumption')
            ->pluck('total_consumption', 'product_id')
            ->all();

        // 5.1 Si no existe libro previo cerrado, reconstruir movimientos desde start_date hasta hoy
        // para retroceder desde el stock actual al inventario inicial real al inicio del período
        $purchasesSinceStart = [];
        $salesSinceStart = [];
        $withdrawalsSinceStart = [];
        $selfConsumptionsSinceStart = [];
        $positiveAdjustmentsSinceStart = [];

        if (!$previousBook) {
            $nowDateStr = now()->endOfDay()->toDateTimeString();
            $nowDateOnly = now()->toDateString();

            $purchasesSinceStart = DB::table('invoice_details')
                ->join('invoices', 'invoice_details.invoice_id', '=', 'invoices.id')
                ->whereRaw('COALESCE(invoices.received_date, invoices.created_invoice_date) BETWEEN ? AND ?', [$startDateOnly, $nowDateOnly])
                ->where('invoices.status', '!=', 'cancelled')
                ->where('invoices.is_expense', false)
                ->whereNotNull('invoice_details.product_id')
                ->groupBy('invoice_details.product_id')
                ->select('invoice_details.product_id')
                ->selectRaw('SUM(invoice_details.quantity) as total_qty')
                ->pluck('total_qty', 'invoice_details.product_id')
                ->all();

            $orderSalesSinceStart = DB::table('order_details')
                ->join('orders', 'orders.id', '=', 'order_details.order_id')
                ->whereIn('orders.status', ['Completed', 'completed', 'closed', 'Closed'])
                ->whereNotNull('order_details.product_id')
                ->whereRaw('COALESCE(orders.order_date, orders.created_at) BETWEEN ? AND ?', [$startDateStr, $nowDateStr])
                ->groupBy('order_details.product_id')
                ->select('order_details.product_id')
                ->selectRaw('SUM(order_details.quantity) as total_sold')
                ->pluck('total_sold', 'order_details.product_id')
                ->all();

            $movementSalesSinceStart = DB::table('inventory_movements')
                ->whereBetween('movement_date', [$startDateStr, $nowDateStr])
                ->whereIn('movement_type', ['sale', 'Venta'])
                ->groupBy('product_id')
                ->select('product_id')
                ->selectRaw('SUM(ABS(quantity)) as total_movement_sales')
                ->pluck('total_movement_sales', 'product_id')
                ->all();

            foreach ($orderSalesSinceStart as $pid => $qty) {
                $salesSinceStart[(int) $pid] = (float) $qty;
            }
            foreach ($movementSalesSinceStart as $pid => $qty) {
                $pidInt = (int) $pid;
                $salesSinceStart[$pidInt] = max((float) ($salesSinceStart[$pidInt] ?? 0), (float) $qty);
            }

            $returnSalesSinceStart = DB::table('inventory_movements')
                ->whereBetween('movement_date', [$startDateStr, $nowDateStr])
                ->whereIn('movement_type', ['return', 'Devolución'])
                ->groupBy('product_id')
                ->select('product_id')
                ->selectRaw('SUM(ABS(quantity)) as total_returns')
                ->pluck('total_returns', 'product_id')
                ->all();

            foreach ($returnSalesSinceStart as $pid => $retQty) {
                $pidInt = (int) $pid;
                if (isset($salesSinceStart[$pidInt])) {
                    $salesSinceStart[$pidInt] = max(0, $salesSinceStart[$pidInt] - (float) $retQty);
                }
            }

            $withdrawalsSinceStart = DB::table('inventory_movements')
                ->whereBetween('movement_date', [$startDateStr, $nowDateStr])
                ->whereIn('movement_type', ['loss', 'expired', 'adjustment', 'Pérdida', 'Caducado', 'Ajuste'])
                ->groupBy('product_id')
                ->select('product_id')
                ->selectRaw("
                    SUM(
                        CASE 
                            WHEN LOWER(movement_type) IN ('adjustment', 'ajuste') THEN 
                                CASE WHEN stock_before > stock_after THEN (stock_before - stock_after)
                                     WHEN quantity < 0 THEN ABS(quantity)
                                     ELSE 0 END
                            ELSE ABS(quantity)
                        END
                    ) as total_withdrawals
                ")
                ->pluck('total_withdrawals', 'product_id')
                ->all();

            $positiveAdjustmentsSinceStart = DB::table('inventory_movements')
                ->whereBetween('movement_date', [$startDateStr, $nowDateStr])
                ->whereIn('movement_type', ['adjustment', 'Ajuste'])
                ->groupBy('product_id')
                ->select('product_id')
                ->selectRaw("
                    SUM(
                        CASE WHEN stock_after > stock_before THEN (stock_after - stock_before)
                             WHEN quantity > 0 THEN quantity
                             ELSE 0 END
                    ) as total_pos_adj
                ")
                ->pluck('total_pos_adj', 'product_id')
                ->all();

            $selfConsumptionsSinceStart = DB::table('inventory_movements')
                ->whereBetween('movement_date', [$startDateStr, $nowDateStr])
                ->whereIn('movement_type', ['consumption', 'autoconsumo', 'Autoconsumo'])
                ->groupBy('product_id')
                ->select('product_id')
                ->selectRaw('SUM(ABS(quantity)) as total_consumption')
                ->pluck('total_consumption', 'product_id')
                ->all();
        }

        // 6. Cargar productos activos sin sobrecarga de hidratación Eloquent (toBase)
        // EXCLUSIÓN ESTRICTA: Servicios, Zoom, fletes o códigos virtuales no inventariables
        $products = DB::table('products')
            ->whereNull('deleted_at')
            ->where('is_pending_approval', false)
            ->where(function ($q) {
                $q->whereNull('barcode')
                  ->orWhere(function ($q2) {
                      $q2->where('barcode', '!=', 'ZOOM-SERVICE')
                         ->where('barcode', 'NOT LIKE', 'ZOOM%');
                  });
            })
            ->where('name', 'NOT LIKE', '%SERVICIO ZOOM%')
            ->where('name', 'NOT LIKE', '%ZOOM-SERVICE%')
            ->where('name', 'NOT LIKE', 'SERVICIO %')
            ->where('stock', '<', 500000)
            ->select('id', 'name', 'presentation', 'stock', 'unit_cost', 'iva', 'barcode')
            ->get();

        // Entradas manuales previas que la contadora pudo haber modificado en este libro
        $existingManualOverrides = InventoryBookEntry::where('inventory_book_id', $book->id)
            ->where('is_manual_override', true)
            ->get()
            ->keyBy('product_id');

        $entriesToInsert = [];
        $opNumber = 1;

        foreach ($products as $product) {
            $pid = (int) $product->id;

            // Filtro de seguridad adicional contra ítems de servicio o virtuales
            $nameUpper = mb_strtoupper($product->name, 'UTF-8');
            if (
                str_contains($nameUpper, 'SERVICIO ZOOM') ||
                str_contains($nameUpper, 'ZOOM-SERVICE') ||
                str_starts_with($product->barcode ?? '', 'ZOOM-SERVICE') ||
                (float) $product->stock >= 500000
            ) {
                continue;
            }

            // Determinar existencia inicial real al comienzo del período
            if ($previousBook) {
                // Con libro previo existente: heredar final_stock del período anterior o 0 si es producto nuevo
                $initialStock = (float) ($previousFinalStocks[$pid] ?? 0.0);
            } else {
                // Sin libro previo: retroceder desde stock actual revirtiendo movimientos desde start_date
                $reconstructedInitial = (float) $product->stock
                    - (float) ($purchasesSinceStart[$pid] ?? 0)
                    - (float) ($positiveAdjustmentsSinceStart[$pid] ?? 0)
                    + (float) ($salesSinceStart[$pid] ?? 0)
                    + (float) ($withdrawalsSinceStart[$pid] ?? 0)
                    + (float) ($selfConsumptionsSinceStart[$pid] ?? 0);
                $initialStock = max(0.0, $reconstructedInitial);
            }

            $purchases = (float) ($purchaseTotals[$pid] ?? 0);
            $sales = max(0, (float) ($salesTotals[$pid] ?? 0));
            $withdrawals = (float) ($withdrawalTotals[$pid] ?? 0);
            $selfConsumptions = (float) ($selfConsumptionTotals[$pid] ?? 0);

            // Costo real acumulado de las compras del período (suma de cantidad x costo Bs de cada factura)
            $purchasesCostBs = (float) ($purchaseCostTotalsBs[$pid] ?? 0);

            // Costo unitario de referencia del inventario inicial (histórico, sin revalorización retroactiva)
            if (isset($previousCostsBs[$pid]) && $previousCostsBs[$pid] > 0) {
                $initialUnitCostBs = (float) $previousCostsBs[$pid];
            } elseif (isset($historicalPurchasesBeforeStart[$pid])) {
                $hp = $historicalPurchasesBeforeStart[$pid];
                $hpRate = (float) $hp->exchange_rate > 0 ? (float) $hp->exchange_rate : $bcvRate;
                $initialUnitCostBs = strtoupper((string) $hp->currency) === 'USD'
                    ? ((float) $hp->unit_cost * $hpRate)
                    : (float) $hp->unit_cost;
            } elseif (isset($lastPurchaseCostBs[$pid]) && $lastPurchaseCostBs[$pid] > 0) {
                $initialUnitCostBs = (float) $lastPurchaseCostBs[$pid];
            } else {
                $initialUnitCostBs = (float) $product->unit_cost * $bcvRate;
            }

            // Si hay override manual previo, respetar lo que configuró la contadora
            if (isset($existingManualOverrides[$pid])) {
                $override = $existingManualOverrides[$pid];
                $initialStock = (float) $override->initial_stock;
                $withdrawals = (float) $override->withdrawals;
                $selfConsumptions = (float) $override->self_consumptions;
                $unitCostBs = (float) $override->unit_cost_bs;
                $previousValueBs = $initialStock * $unitCostBs;
                if ($purchasesCostBs <= 0 && $purchases > 0) {
                    $purchasesCostBs = $purchases * $unitCostBs;
                }
            } else {
                // Costo Promedio Ponderado (Art. 177 RLISLR):
                // Valor Inicial al costo anterior + Costo real de compras / Unidades disponibles
                $previousValueBs = $initialStock * $initialUnitCostBs;
                $availableUnits = $initialStock + $purchases;

                if ($availableUnits > 0) {
                    $unitCostBs = ($previousValueBs + $purchasesCostBs) / $availableUnits;
                } else {
                    $unitCostBs = $lastPurchaseCostBs[$pid] ?? $initialUnitCostBs;
                }
            }

            $finalStock = $initialStock + $purchases - $sales - $withdrawals - $selfConsumptions;

            // Criterio del usuario: listar productos con existencia > 0 o con movimientos en el período
            $hasActivity = ($initialStock > 0 || $purchases > 0 || $sales > 0 || $withdrawals > 0 || $selfConsumptions > 0 || $finalStock != 0.0);
            if (!$hasActivity) {
                continue;
            }

            // Cálculo en Bolívares por fila bajo Costo Promedio Ponderado
            $salesCostBs = $sales * $unitCostBs;
            $withdrawalsCostBs = $withdrawals * $unitCostBs;
            $selfConsumptionsCostBs = $selfConsumptions * $unitCostBs;
            $finalInventoryValueBs = $finalStock * $unitCostBs;

            // Tratamiento de IVA para desincorporaciones, retiros y autoconsumos (Art. 4 Ley de IVA)
            $rawIva = (float) ($product->iva ?? 0);
            $ivaRate = $rawIva > 1
                ? ($rawIva / 100)
                : ($rawIva > 0 && $rawIva < 1 ? $rawIva : ($rawIva == 1.0 ? 0.16 : 0.00));
            $withdrawalVatBs = ($withdrawalsCostBs + $selfConsumptionsCostBs) * $ivaRate;

            $description = trim($product->name . ' ' . ($product->presentation ?? ''));

            $entriesToInsert[] = [
                'inventory_book_id' => $book->id,
                'product_id' => $pid,
                'operation_number' => $opNumber++,
                'product_code' => (string) $pid,
                'product_description' => $description,
                'unit_cost_bs' => round($unitCostBs, 4),
                'initial_stock' => round($initialStock, 2),
                'purchase_entries' => round($purchases, 2),
                'sales_exits' => round($sales, 2),
                'withdrawals' => round($withdrawals, 2),
                'self_consumptions' => round($selfConsumptions, 2),
                'final_stock' => round($finalStock, 2),
                'previous_value_bs' => round($previousValueBs, 4),
                'purchase_entries_cost_bs' => round($purchasesCostBs, 4),
                'sales_exits_cost_bs' => round($salesCostBs, 4),
                'withdrawals_cost_bs' => round($withdrawalsCostBs, 4),
                'self_consumptions_cost_bs' => round($selfConsumptionsCostBs, 4),
                'final_inventory_value_bs' => round($finalInventoryValueBs, 4),
                'iva_rate' => $ivaRate,
                'withdrawal_vat_bs' => round($withdrawalVatBs, 4),
                'withdrawal_reason' => $withdrawals > 0 ? 'Desincorporación por faltante/deterioro' : null,
                'is_manual_override' => isset($existingManualOverrides[$pid]),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        // Reemplazar entradas existentes no manuales o refrescar todas
        InventoryBookEntry::where('inventory_book_id', $book->id)->delete();

        // Inserción en bloques de 500 para alto rendimiento
        foreach (array_chunk($entriesToInsert, 500) as $chunk) {
            InventoryBookEntry::insert($chunk);
        }

        $this->recalculateTotals($book);

        return $book->fresh(['entries', 'closedByUser']);
    }

    public function updateEntry(InventoryBook $book, int $entryId, array $data): InventoryBookEntry
    {
        $entry = InventoryBookEntry::where('inventory_book_id', $book->id)->findOrFail($entryId);

        $unitCostBs = isset($data['unit_cost_bs']) ? (float) $data['unit_cost_bs'] : (float) $entry->unit_cost_bs;
        $initialStock = isset($data['initial_stock']) ? (float) $data['initial_stock'] : (float) $entry->initial_stock;
        $purchases = isset($data['purchase_entries']) ? (float) $data['purchase_entries'] : (float) $entry->purchase_entries;
        $sales = isset($data['sales_exits']) ? (float) $data['sales_exits'] : (float) $entry->sales_exits;
        $withdrawals = isset($data['withdrawals']) ? (float) $data['withdrawals'] : (float) $entry->withdrawals;
        $selfConsumptions = isset($data['self_consumptions']) ? (float) $data['self_consumptions'] : (float) $entry->self_consumptions;
        $ivaRate = isset($data['iva_rate']) ? (float) $data['iva_rate'] : (float) $entry->iva_rate;

        $finalStock = $initialStock + $purchases - $sales - $withdrawals - $selfConsumptions;

        $previousValueBs = $initialStock * $unitCostBs;
        $purchasesCostBs = $purchases * $unitCostBs;
        $salesCostBs = $sales * $unitCostBs;
        $withdrawalsCostBs = $withdrawals * $unitCostBs;
        $selfConsumptionsCostBs = $selfConsumptions * $unitCostBs;
        $finalInventoryValueBs = $finalStock * $unitCostBs;
        $withdrawalVatBs = ($withdrawalsCostBs + $selfConsumptionsCostBs) * $ivaRate;

        $entry->update([
            'unit_cost_bs' => round($unitCostBs, 4),
            'initial_stock' => round($initialStock, 2),
            'purchase_entries' => round($purchases, 2),
            'sales_exits' => round($sales, 2),
            'withdrawals' => round($withdrawals, 2),
            'self_consumptions' => round($selfConsumptions, 2),
            'final_stock' => round($finalStock, 2),
            'previous_value_bs' => round($previousValueBs, 4),
            'purchase_entries_cost_bs' => round($purchasesCostBs, 4),
            'sales_exits_cost_bs' => round($salesCostBs, 4),
            'withdrawals_cost_bs' => round($withdrawalsCostBs, 4),
            'self_consumptions_cost_bs' => round($selfConsumptionsCostBs, 4),
            'final_inventory_value_bs' => round($finalInventoryValueBs, 4),
            'iva_rate' => $ivaRate,
            'withdrawal_vat_bs' => round($withdrawalVatBs, 4),
            'withdrawal_reason' => $data['withdrawal_reason'] ?? $entry->withdrawal_reason,
            'is_manual_override' => true,
        ]);

        $this->recalculateTotals($book);

        return $entry;
    }

    public function toggleAdjustmentsAsWithdrawals(InventoryBook $book, bool $include): InventoryBook
    {
        $book->update(['include_negative_adjustments_as_withdrawals' => $include]);
        return $this->syncTransactions($book);
    }

    public function closeBook(InventoryBook $book, int $userId): InventoryBook
    {
        $this->recalculateTotals($book);

        $book->update([
            'status' => PurchaseBookStatus::CLOSED,
            'closed_at' => now(),
            'closed_by' => $userId,
        ]);

        return $book->fresh(['entries', 'closedByUser']);
    }

    public function reopenBook(InventoryBook $book): InventoryBook
    {
        $book->update([
            'status' => PurchaseBookStatus::OPEN,
            'closed_at' => null,
            'closed_by' => null,
        ]);

        return $book->fresh(['entries', 'closedByUser']);
    }

    public function recalculateTotals(InventoryBook $book): void
    {
        $totals = InventoryBookEntry::where('inventory_book_id', $book->id)
            ->selectRaw('
                COALESCE(SUM(initial_stock), 0) as total_initial_units,
                COALESCE(SUM(purchase_entries), 0) as total_purchase_units,
                COALESCE(SUM(sales_exits), 0) as total_sales_units,
                COALESCE(SUM(withdrawals), 0) as total_withdrawal_units,
                COALESCE(SUM(self_consumptions), 0) as total_self_consumption_units,
                COALESCE(SUM(final_stock), 0) as total_final_units,
                COALESCE(SUM(previous_value_bs), 0) as total_previous_value_bs,
                COALESCE(SUM(purchase_entries_cost_bs), 0) as total_purchase_cost_bs,
                COALESCE(SUM(sales_exits_cost_bs), 0) as total_sales_cost_bs,
                COALESCE(SUM(withdrawals_cost_bs), 0) as total_withdrawal_cost_bs,
                COALESCE(SUM(self_consumptions_cost_bs), 0) as total_self_consumption_cost_bs,
                COALESCE(SUM(final_inventory_value_bs), 0) as total_final_inventory_value_bs,
                COALESCE(SUM(CASE WHEN iva_rate = 0 THEN (withdrawals_cost_bs + self_consumptions_cost_bs) ELSE 0 END), 0) as total_withdrawal_exempt_bs,
                COALESCE(SUM(CASE WHEN iva_rate > 0 THEN (withdrawals_cost_bs + self_consumptions_cost_bs) ELSE 0 END), 0) as total_withdrawal_taxable_bs,
                COALESCE(SUM(withdrawal_vat_bs), 0) as total_withdrawal_vat_bs
            ')
            ->first();

        $book->update([
            'total_initial_units' => $totals->total_initial_units ?? 0,
            'total_purchase_units' => $totals->total_purchase_units ?? 0,
            'total_sales_units' => $totals->total_sales_units ?? 0,
            'total_withdrawal_units' => $totals->total_withdrawal_units ?? 0,
            'total_self_consumption_units' => $totals->total_self_consumption_units ?? 0,
            'total_final_units' => $totals->total_final_units ?? 0,
            'total_previous_value_bs' => $totals->total_previous_value_bs ?? 0,
            'total_purchase_cost_bs' => $totals->total_purchase_cost_bs ?? 0,
            'total_sales_cost_bs' => $totals->total_sales_cost_bs ?? 0,
            'total_withdrawal_cost_bs' => $totals->total_withdrawal_cost_bs ?? 0,
            'total_self_consumption_cost_bs' => $totals->total_self_consumption_cost_bs ?? 0,
            'total_final_inventory_value_bs' => $totals->total_final_inventory_value_bs ?? 0,
            'total_withdrawal_exempt_bs' => $totals->total_withdrawal_exempt_bs ?? 0,
            'total_withdrawal_taxable_bs' => $totals->total_withdrawal_taxable_bs ?? 0,
            'total_withdrawal_vat_bs' => $totals->total_withdrawal_vat_bs ?? 0,
        ]);
    }

    public function deleteBook(InventoryBook $book): bool
    {
        if ($book->isClosed()) {
            throw new \DomainException("No se puede eliminar un libro de inventario cerrado. Reábrelo primero si deseas eliminarlo.");
        }

        return DB::transaction(function () use ($book): bool {
            return (bool) $book->delete();
        });
    }

    public function recalculateCascade(): int
    {
        $firstBook = InventoryBook::orderBy('start_date', 'asc')
            ->orderBy('id', 'asc')
            ->first();

        if ($firstBook) {
            $generalSetting = GeneralSetting::first();
            $isSpecialTaxpayer = $generalSetting && (
                $generalSetting->special_taxpayer_status === 'activada' ||
                (bool) $generalSetting->enable_ce
            );

            $latestBook = InventoryBook::orderBy('end_date', 'desc')->first();
            $targetEnd = now()->startOfMonth();
            if ($latestBook) {
                $latestMonth = Carbon::create($latestBook->year, $latestBook->month, 1)->startOfMonth();
                if ($latestMonth->greaterThan($targetEnd)) {
                    $targetEnd = $latestMonth;
                }
            }

            $cursor = Carbon::create($firstBook->year, $firstBook->month, 1)->startOfMonth();
            while ($cursor->lessThanOrEqualTo($targetEnd)) {
                if ($isSpecialTaxpayer) {
                    $this->findOrCreateBook($cursor->year, $cursor->month, 1);
                    if ($cursor->lessThan($targetEnd) || now()->day > 15) {
                        $this->findOrCreateBook($cursor->year, $cursor->month, 2);
                    }
                } else {
                    $this->findOrCreateBook($cursor->year, $cursor->month, null);
                }
                $cursor->addMonth();
            }
        }

        $openBooks = InventoryBook::where('status', PurchaseBookStatus::OPEN->value)
            ->orderBy('start_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $count = 0;
        foreach ($openBooks as $book) {
            $this->syncTransactions($book);
            $count++;
        }

        return $count;
    }

    public function importBaseBook(int $year, int $month, ?int $fortnight, array $rows): array
    {
        $periodType = $fortnight !== null
            ? PurchaseBookPeriodType::FORTNIGHTLY
            : PurchaseBookPeriodType::MONTHLY;

        if ($periodType === PurchaseBookPeriodType::FORTNIGHTLY) {
            $startDate = Carbon::create($year, $month, $fortnight === 1 ? 1 : 16)->startOfDay();
            $endDate = $fortnight === 1
                ? Carbon::create($year, $month, 15)->endOfDay()
                : Carbon::create($year, $month, 1)->endOfMonth()->endOfDay();
        } else {
            $startDate = Carbon::create($year, $month, 1)->startOfDay();
            $endDate = Carbon::create($year, $month, 1)->endOfMonth()->endOfDay();
        }

        // Indexar productos por código de barras normalizado y por ID
        $products = DB::table('products')
            ->select('id', 'name', 'presentation', 'barcode', 'iva')
            ->get();

        $productsByBarcode = [];
        $productsById = [];
        foreach ($products as $p) {
            $productsById[(int) $p->id] = $p;
            if (!empty($p->barcode)) {
                $cleanCode = $this->normalizeProductCode((string) $p->barcode);
                if ($cleanCode !== '') {
                    $productsByBarcode[$cleanCode] = $p;
                }
            }
        }

        return DB::transaction(function () use ($year, $month, $fortnight, $periodType, $startDate, $endDate, $rows, $productsByBarcode, $productsById): array {
            $query = InventoryBook::where('year', $year)->where('month', $month);
            if ($fortnight !== null) {
                $query->where('fortnight', $fortnight);
            } else {
                $query->whereNull('fortnight');
            }

            $book = $query->first();
            if ($book) {
                InventoryBookEntry::where('inventory_book_id', $book->id)->delete();
                $book->update([
                    'period_type' => $periodType,
                    'start_date' => $startDate->toDateString(),
                    'end_date' => $endDate->toDateString(),
                    'status' => PurchaseBookStatus::CLOSED,
                    'closed_at' => now(),
                ]);
            } else {
                $book = InventoryBook::create([
                    'period_type' => $periodType,
                    'year' => $year,
                    'month' => $month,
                    'fortnight' => $fortnight,
                    'start_date' => $startDate->toDateString(),
                    'end_date' => $endDate->toDateString(),
                    'status' => PurchaseBookStatus::CLOSED,
                    'include_negative_adjustments_as_withdrawals' => true,
                    'closed_at' => now(),
                ]);
            }

            $entriesToInsert = [];
            $matchedCount = 0;
            $unmatchedCodes = [];
            $aggregatedByProduct = [];

            foreach ($rows as $row) {
                $rawCode = trim((string) ($row['code'] ?? ''));
                if ($rawCode === '') {
                    continue;
                }

                $normCode = $this->normalizeProductCode($rawCode);
                $product = $productsByBarcode[$normCode] ?? null;

                // Respaldo si el código en el archivo corresponde al ID numérico del producto
                if (!$product && ctype_digit($normCode) && isset($productsById[(int) $normCode])) {
                    $product = $productsById[(int) $normCode];
                }

                if (!$product) {
                    $unmatchedCodes[] = [
                        'code' => $rawCode,
                        'description' => (string) ($row['description'] ?? ''),
                        'final_stock' => (float) ($row['final_stock'] ?? 0),
                    ];
                    continue;
                }

                $pid = (int) $product->id;
                $unitCost = max(0.0, (float) ($row['unit_cost_bs'] ?? 0));
                $initialStock = (float) ($row['initial_stock'] ?? 0);
                $purchases = (float) ($row['purchase_entries'] ?? 0);
                $sales = (float) ($row['sales_exits'] ?? 0);
                $withdrawals = (float) ($row['withdrawals'] ?? 0);
                $selfConsumptions = (float) ($row['self_consumptions'] ?? 0);
                $finalStock = (float) ($row['final_stock'] ?? 0);

                // Si hubiera filas repetidas para el mismo producto, consolidar cantidades
                if (isset($aggregatedByProduct[$pid])) {
                    $agg = &$aggregatedByProduct[$pid];
                    $agg['initial_stock'] += $initialStock;
                    $agg['purchase_entries'] += $purchases;
                    $agg['sales_exits'] += $sales;
                    $agg['withdrawals'] += $withdrawals;
                    $agg['self_consumptions'] += $selfConsumptions;
                    $agg['final_stock'] += $finalStock;
                    if ($unitCost > 0) {
                        $agg['unit_cost_bs'] = $unitCost;
                    }
                    continue;
                }

                $aggregatedByProduct[$pid] = [
                    'product' => $product,
                    'unit_cost_bs' => $unitCost,
                    'initial_stock' => $initialStock,
                    'purchase_entries' => $purchases,
                    'sales_exits' => $sales,
                    'withdrawals' => $withdrawals,
                    'self_consumptions' => $selfConsumptions,
                    'final_stock' => $finalStock,
                    'previous_value_bs' => (float) ($row['previous_value_bs'] ?? ($initialStock * $unitCost)),
                    'purchase_entries_cost_bs' => (float) ($row['purchase_entries_cost_bs'] ?? ($purchases * $unitCost)),
                    'sales_exits_cost_bs' => (float) ($row['sales_exits_cost_bs'] ?? ($sales * $unitCost)),
                    'withdrawals_cost_bs' => (float) ($row['withdrawals_cost_bs'] ?? ($withdrawals * $unitCost)),
                    'self_consumptions_cost_bs' => (float) ($row['self_consumptions_cost_bs'] ?? ($selfConsumptions * $unitCost)),
                    'final_inventory_value_bs' => (float) ($row['final_inventory_value_bs'] ?? ($finalStock * $unitCost)),
                ];
                $matchedCount++;
            }

            $opNumber = 1;
            $now = now();
            foreach ($aggregatedByProduct as $pid => $item) {
                $product = $item['product'];
                $unitCost = $item['unit_cost_bs'];
                $rawIva = (float) ($product->iva ?? 0);
                $ivaRate = $rawIva > 1
                    ? ($rawIva / 100)
                    : ($rawIva > 0 && $rawIva < 1 ? $rawIva : ($rawIva == 1.0 ? 0.16 : 0.00));

                $description = trim($product->name . ' ' . ($product->presentation ?? ''));
                $withdrawalsCost = $item['withdrawals_cost_bs'];
                $selfConsumptionsCost = $item['self_consumptions_cost_bs'];

                $entriesToInsert[] = [
                    'inventory_book_id' => $book->id,
                    'product_id' => $pid,
                    'operation_number' => $opNumber++,
                    'product_code' => (string) $pid,
                    'product_description' => $description,
                    'unit_cost_bs' => round($unitCost, 4),
                    'initial_stock' => round($item['initial_stock'], 2),
                    'purchase_entries' => round($item['purchase_entries'], 2),
                    'sales_exits' => round($item['sales_exits'], 2),
                    'withdrawals' => round($item['withdrawals'], 2),
                    'self_consumptions' => round($item['self_consumptions'], 2),
                    'final_stock' => round($item['final_stock'], 2),
                    'previous_value_bs' => round($item['previous_value_bs'], 4),
                    'purchase_entries_cost_bs' => round($item['purchase_entries_cost_bs'], 4),
                    'sales_exits_cost_bs' => round($item['sales_exits_cost_bs'], 4),
                    'withdrawals_cost_bs' => round($withdrawalsCost, 4),
                    'self_consumptions_cost_bs' => round($selfConsumptionsCost, 4),
                    'final_inventory_value_bs' => round($item['final_inventory_value_bs'], 4),
                    'iva_rate' => $ivaRate,
                    'withdrawal_vat_bs' => round(($withdrawalsCost + $selfConsumptionsCost) * $ivaRate, 4),
                    'withdrawal_reason' => null,
                    'is_manual_override' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($entriesToInsert, 500) as $chunk) {
                InventoryBookEntry::insert($chunk);
            }

            $this->recalculateTotals($book);

            return [
                'book' => $book->fresh(['entries', 'closedByUser']),
                'matched_count' => $matchedCount,
                'unmatched_count' => count($unmatchedCodes),
                'unmatched_samples' => array_slice($unmatchedCodes, 0, 20),
            ];
        });
    }

    private function normalizeProductCode(string $code): string
    {
        $clean = trim($code);
        $clean = trim($clean, "| \t\n\r\0\x0B");
        return ltrim($clean, '|');
    }
}
