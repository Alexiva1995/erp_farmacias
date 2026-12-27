<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Enums\AutoOrderStatus;
use App\Models\AutoOrder;
use App\Models\AutoOrderDetail;
use App\Models\Product;
use App\Models\ProductMarketSnapshot;
use App\Models\ProductSupplier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

class SupplierComparatorService
{
    /**
     * Calcula el costo efectivo en USD considerando el modo de descuento del proveedor.
     */
    public function resolveEffectiveUsdCost(ProductSupplier $offer): float
    {
        $base = (float) ($offer->unit_cost_usd ?? 0);
        $discounted = (float) ($offer->unit_cost_usd_with_discount ?? 0);
        $mode = $offer->supplier?->comparator_discount_mode ?? 'original';

        if ($mode === 'none') {
            return $base;
        }

        if ($discounted > 0 && $discounted < $base) {
            return $discounted;
        }

        return $base > 0 ? $base : $discounted;
    }

    /**
     * Obtiene las ofertas vigentes (últimos 60 días, activas y sin vencimiento corto) para un SKU.
     */
    public function getValidOffersForProduct(?int $productId, ?string $barcode, ?int $fallbackPsId = null): Collection
    {
        $minExpiration = now()->addMonths(6)->toDateString();
        $minDate = now()->subDays(60);

        $query = ProductSupplier::query()
            ->with('supplier')
            ->where('is_active', true)
            ->where('connection_date', '>=', $minDate)
            ->whereHas('supplier', fn ($q) => $q->where('is_active', true))
            ->where(function ($q) use ($minExpiration) {
                $q->whereNull('expiration')->orWhere('expiration', '>', $minExpiration);
            });

        $cleanBarcode = $barcode ? trim($barcode) : null;

        if ($productId || $cleanBarcode) {
            $query->where(function ($q) use ($productId, $cleanBarcode) {
                if ($productId) {
                    $q->orWhere('product_id', $productId);
                }
                if ($cleanBarcode) {
                    $q->orWhere('barcode_match', $cleanBarcode);
                }
            });
        } elseif ($fallbackPsId) {
            $query->where('id', $fallbackPsId);
        } else {
            return collect();
        }

        // Conservar únicamente la oferta más reciente por proveedor
        return $query->orderByDesc('connection_date')
            ->get()
            ->unique('supplier_id')
            ->values();
    }

    /**
     * Comparativa lado a lado (1 producto -> N droguerías) ordenada por costo efectivo.
     */
    public function compareProductOffers(array $params): array
    {
        $productId = isset($params['product_id']) ? (int) $params['product_id'] : null;
        $barcode = $params['barcode'] ?? null;
        $psId = isset($params['product_supplier_id']) ? (int) $params['product_supplier_id'] : null;

        if (!$productId && !$barcode && $psId) {
            $ref = ProductSupplier::find($psId);
            if ($ref) {
                $productId = $ref->product_id ? (int) $ref->product_id : null;
                $barcode = $ref->barcode_match ?: null;
            }
        }

        if ($productId && !$barcode) {
            $barcode = Product::where('id', $productId)->value('barcode');
        }

        $offers = $this->getValidOffersForProduct($productId, $barcode, $psId);

        if ($offers->isEmpty()) {
            return [
                'consolidated_stock' => 0,
                'best_cost_usd'      => 0,
                'offers'             => [],
            ];
        }

        $referenceCost = 0.0;
        if ($productId) {
            $referenceCost = (float) (Product::where('id', $productId)->value('unit_cost') ?? 0);
        }

        $enableDiscounts = array_key_exists('enable_discounts', $params)
            ? filter_var($params['enable_discounts'], FILTER_VALIDATE_BOOLEAN)
            : true;

        $mappedRaw = $offers->map(function (ProductSupplier $offer) use ($enableDiscounts) {
            $base = (float) ($offer->unit_cost_usd ?? 0);
            $effective = $enableDiscounts
                ? $this->resolveEffectiveUsdCost($offer)
                : ($base > 0 ? $base : $this->resolveEffectiveUsdCost($offer));
            return [
                'model'          => $offer,
                'effective_cost' => $effective,
            ];
        })->filter(fn ($row) => $row['effective_cost'] > 0)->values();

        // Si no hay costo propio, usar la mediana de ofertas como referencia anti-outliers
        if ($referenceCost <= 0 && $mappedRaw->count() >= 2) {
            $costs = $mappedRaw->pluck('effective_cost')->sort()->values();
            $mid = intdiv($costs->count(), 2);
            $referenceCost = (float) $costs[$mid];
        }

        $sorted = $mappedRaw->map(function ($row) use ($referenceCost) {
            $row['is_outlier'] = $referenceCost > 0 && $row['effective_cost'] < ($referenceCost * 0.15);
            return $row;
        })->sortBy(fn ($row) => [$row['is_outlier'] ? 1 : 0, $row['effective_cost']])
          ->values();

        $bestValid = $sorted->first(fn ($row) => !$row['is_outlier']) ?? $sorted->first();
        $bestCost = (float) ($bestValid['effective_cost'] ?? 0);
        $totalOffers = $sorted->count();
        $consolidatedStock = (int) $sorted->sum(fn ($row) => max(0, (int) ($row['model']->quantity ?? 0)));

        $mapped = $sorted->map(function ($row, int $idx) use ($bestCost, $totalOffers) {
            /** @var ProductSupplier $m */
            $m = $row['model'];
            $effective = (float) $row['effective_cost'];
            $isOutlier = (bool) $row['is_outlier'];
            $deltaUsd = ($bestCost > 0 && !$isOutlier) ? round($effective - $bestCost, 4) : 0.0;
            $deltaPct = ($bestCost > 0 && !$isOutlier) ? round((($effective - $bestCost) / $bestCost) * 100, 2) : 0.0;

            return [
                'id'                      => $m->id,
                'supplier_id'             => $m->supplier_id,
                'supplier_name'           => $m->supplier?->name ?? 'Proveedor',
                'supplier_image'          => $m->supplier?->logo_url,
                'ranking'                 => $isOutlier ? 'ATÍPICO' : (($idx + 1) . '-' . $totalOffers),
                'rank_index'              => $isOutlier ? 999 : ($idx + 1),
                'is_outlier_price'        => $isOutlier,
                'name'                    => $m->name,
                'cod_supplier'            => $m->cod_supplier,
                'barcode_match'           => $m->barcode_match,
                'quantity'                => (int) ($m->quantity ?? 0),
                'lot_number'              => $m->lot_number ?? null,
                'expiration'              => $m->expiration ? Carbon::parse($m->expiration)->format('Y-m-d') : null,
                'credit_days'             => (int) ($m->credit_days ?? $m->supplier?->credit_days ?? 0),
                'unit_cost_usd'           => round((float) ($m->unit_cost_usd ?? 0), 4),
                'effective_cost_usd'      => round($effective, 4),
                'discount_percentage'     => round((float) ($m->discount_percentage ?? 0), 2),
                'delta_usd'               => $deltaUsd,
                'delta_pct'               => $deltaPct,
                'connection_date'         => $m->connection_date ? Carbon::parse($m->connection_date)->format('Y-m-d H:i') : null,
            ];
        })->values()->all();

        return [
            'consolidated_stock' => $consolidatedStock,
            'best_cost_usd'      => round($bestCost, 4),
            'offers'             => $mapped,
        ];
    }

    /**
     * Cotizador masivo desde Excel/CSV con columnas BARRA y CANTIDAD (con split automático por stock).
     */
    public function bulkQuoteFromFile(UploadedFile $file): array
    {
        $spreadsheet = IOFactory::load($file->getRealPath());
        $sheet = $spreadsheet->getActiveSheet();
        $rawRows = $sheet->toArray(null, true, true, false);

        if (count($rawRows) < 2) {
            return ['items' => [], 'not_found' => [], 'summary' => ['total_lines' => 0, 'quoted_lines' => 0, 'total_usd' => 0]];
        }

        // Detectar índices de columnas BARRA y CANTIDAD en la fila 1
        $headers = array_map(fn ($h) => mb_strtoupper(trim((string) $h)), $rawRows[0]);
        $barcodeIdx = null;
        $qtyIdx = null;

        foreach ($headers as $idx => $h) {
            if (in_array($h, ['BARRA', 'CODIGO', 'CODIGO DE BARRA', 'BARCODE', 'EAN'], true)) {
                $barcodeIdx = $idx;
            }
            if (in_array($h, ['CANTIDAD', 'CANT', 'QTY', 'SOLICITAR', 'PEDIR'], true)) {
                $qtyIdx = $idx;
            }
        }

        if ($barcodeIdx === null) {
            $barcodeIdx = 0;
        }
        if ($qtyIdx === null) {
            $qtyIdx = 1;
        }

        $quoted = [];
        $notFound = [];
        $totalUsd = 0.0;

        foreach (array_slice($rawRows, 1) as $row) {
            $barcode = trim((string) ($row[$barcodeIdx] ?? ''));
            $qty = (int) round((float) ($row[$qtyIdx] ?? 0));

            if ($barcode === '' || $qty <= 0) {
                continue;
            }

            $product = Product::where('barcode', $barcode)->first(['id', 'name', 'barcode', 'unit_cost']);
            $offers = $this->getValidOffersForProduct($product?->id, $barcode)
                ->map(fn (ProductSupplier $o) => [
                    'model'          => $o,
                    'effective_cost' => $this->resolveEffectiveUsdCost($o),
                ])
                ->filter(fn ($r) => $r['effective_cost'] > 0 && (int) ($r['model']->quantity ?? 0) > 0)
                ->sortBy('effective_cost')
                ->values();

            if ($offers->isEmpty()) {
                $notFound[] = [
                    'barcode'  => $barcode,
                    'quantity' => $qty,
                    'name'     => $product?->name ?? 'No encontrado en catálogo',
                ];
                continue;
            }

            // Asignar y dividir por stock disponible entre proveedores si hace falta
            $remaining = $qty;
            foreach ($offers as $offerRow) {
                if ($remaining <= 0) {
                    break;
                }
                /** @var ProductSupplier $m */
                $m = $offerRow['model'];
                $avail = (int) ($m->quantity ?? 0);
                $take = min($remaining, $avail);
                if ($take <= 0) {
                    continue;
                }

                $cost = (float) $offerRow['effective_cost'];
                $subtotal = round($take * $cost, 4);
                $totalUsd += $subtotal;

                $quoted[] = [
                    'product_supplier_id' => $m->id,
                    'supplier_id'         => $m->supplier_id,
                    'supplier_name'       => $m->supplier?->name ?? 'Proveedor',
                    'barcode'             => $barcode,
                    'name'                => $m->name,
                    'requested_qty'       => $take,
                    'available_stock'     => $avail,
                    'unit_cost_usd'       => round($cost, 4),
                    'subtotal_usd'        => $subtotal,
                    'credit_days'         => (int) ($m->credit_days ?? $m->supplier?->credit_days ?? 0),
                    'expiration'          => $m->expiration ? Carbon::parse($m->expiration)->format('Y-m-d') : null,
                ];

                $remaining -= $take;
            }

            if ($remaining > 0) {
                $notFound[] = [
                    'barcode'  => $barcode,
                    'quantity' => $remaining,
                    'name'     => ($product?->name ?? $barcode) . ' (Stock insuficiente en droguerías)',
                ];
            }
        }

        return [
            'items'     => $quoted,
            'not_found' => $notFound,
            'summary'   => [
                'total_lines'  => count($quoted) + count($notFound),
                'quoted_lines' => count($quoted),
                'total_usd'    => round($totalUsd, 2),
            ],
        ];
    }

    /**
     * Revisa una AutoOrder pendiente buscando mejores precios en otras droguerías ("Revisar mejor precio").
     */
    public function checkBestPricesForOrder(AutoOrder $autoOrder): array
    {
        $autoOrder->loadMissing('details.productSupplier.supplier', 'details.product');

        $opportunities = [];
        $totalSavingsUsd = 0.0;

        foreach ($autoOrder->details as $detail) {
            if ((int) $detail->status !== 0 || !$detail->productSupplier) {
                continue;
            }

            $ps = $detail->productSupplier;
            $productId = $detail->product_id ?: $ps->product_id;
            $barcode = $ps->barcode_match ?: $detail->product?->barcode;

            $offers = $this->getValidOffersForProduct($productId ? (int) $productId : null, $barcode, $ps->id)
                ->map(fn (ProductSupplier $o) => [
                    'model'          => $o,
                    'effective_cost' => $this->resolveEffectiveUsdCost($o),
                ])
                ->filter(fn ($r) => $r['effective_cost'] > 0 && (int) ($r['model']->quantity ?? 0) >= (int) $detail->quantity)
                ->sortBy('effective_cost')
                ->values();

            if ($offers->isEmpty()) {
                continue;
            }

            $best = $offers->first();
            /** @var ProductSupplier $bestModel */
            $bestModel = $best['model'];
            $bestCost = (float) $best['effective_cost'];
            $currentCost = (float) $detail->unit_cost;

            // Solo reportar ahorro significativo (>= $0.01 y proveedor distinto)
            if ($bestModel->supplier_id !== $autoOrder->supplier_id && ($currentCost - $bestCost) >= 0.01) {
                $savingsUsd = round(($currentCost - $bestCost) * (int) $detail->quantity, 2);
                $savingsPct = $currentCost > 0 ? round((($currentCost - $bestCost) / $currentCost) * 100, 2) : 0.0;
                $totalSavingsUsd += $savingsUsd;

                $opportunities[] = [
                    'detail_id'                => $detail->id,
                    'product_name'             => $ps->name ?? $detail->product?->name ?? 'Producto',
                    'quantity'                 => (int) $detail->quantity,
                    'current_supplier'         => $autoOrder->supplier?->name ?? 'Actual',
                    'current_cost_usd'         => round($currentCost, 4),
                    'best_product_supplier_id' => $bestModel->id,
                    'best_supplier_id'         => $bestModel->supplier_id,
                    'best_supplier'            => $bestModel->supplier?->name ?? 'Mejor',
                    'best_cost_usd'            => round($bestCost, 4),
                    'savings_usd'              => $savingsUsd,
                    'savings_pct'              => $savingsPct,
                ];
            }
        }

        return [
            'count'             => count($opportunities),
            'total_savings_usd' => round($totalSavingsUsd, 2),
            'items'             => $opportunities,
        ];
    }

    /**
     * Reasigna los detalles seleccionados de una orden pendiente hacia su mejor proveedor vigente.
     */
    public function applyBestPricesToOrder(AutoOrder $autoOrder, array $detailIds): array
    {
        if ($autoOrder->status !== AutoOrderStatus::PENDING) {
            throw new \RuntimeException('Solo se pueden optimizar órdenes en estado Pendiente.');
        }

        $check = $this->checkBestPricesForOrder($autoOrder);
        $byDetailId = collect($check['items'])->keyBy('detail_id');

        $movedCount = 0;
        $affectedOrderIds = [$autoOrder->id];

        DB::transaction(function () use ($autoOrder, $detailIds, $byDetailId, &$movedCount, &$affectedOrderIds) {
            foreach ($detailIds as $detailId) {
                $opp = $byDetailId->get((int) $detailId);
                if (!$opp) {
                    continue;
                }

                $detail = AutoOrderDetail::where('id', $detailId)->where('order_id', $autoOrder->id)->first();
                if (!$detail) {
                    continue;
                }

                $targetOrder = AutoOrder::firstOrCreate(
                    [
                        'supplier_id' => $opp['best_supplier_id'],
                        'status'      => AutoOrderStatus::PENDING,
                    ],
                    [
                        'order_date'     => now()->toDateString(),
                        'total_items'    => 0,
                        'total_quantity' => 0,
                        'total_amount'   => 0,
                    ]
                );

                $affectedOrderIds[] = $targetOrder->id;

                $newCost = (float) $opp['best_cost_usd'];
                $qty = (int) $detail->quantity;
                $newSubtotal = round($newCost * $qty, 4);

                $existingTargetDetail = AutoOrderDetail::where('order_id', $targetOrder->id)
                    ->where('product_suppliers_id', $opp['best_product_supplier_id'])
                    ->first();

                if ($existingTargetDetail) {
                    $existingTargetDetail->increment('quantity', $qty);
                    $existingTargetDetail->increment('subtotal', $newSubtotal);
                    $detail->delete();
                } else {
                    $detail->update([
                        'order_id'             => $targetOrder->id,
                        'product_suppliers_id' => $opp['best_product_supplier_id'],
                        'best_supplier_id'     => $opp['best_supplier_id'],
                        'best_unit_cost_usd'   => $newCost,
                        'unit_cost'            => $newCost,
                        'subtotal'             => $newSubtotal,
                    ]);
                }

                $movedCount++;
            }

            // Recalcular totales de todas las órdenes afectadas
            foreach (array_unique($affectedOrderIds) as $orderId) {
                $order = AutoOrder::with('details')->find($orderId);
                if (!$order) {
                    continue;
                }
                if ($order->details->isEmpty()) {
                    $order->delete();
                    continue;
                }
                $order->update([
                    'total_items'    => $order->details->count(),
                    'total_quantity' => (int) $order->details->sum('quantity'),
                    'total_amount'   => round((float) $order->details->sum('subtotal'), 2),
                ]);
            }
        });

        return [
            'moved_count' => $movedCount,
        ];
    }

    /**
     * Registra snapshot semanal (últimas 8 semanas) de precios USD y stock en droguerías.
     */
    public function recordWeeklyMarketSnapshots(): int
    {
        $weekKey = now()->format('o-\WW');
        $minDate = now()->subDays(30);

        $rows = DB::table('product_suppliers')
            ->join('suppliers', 'suppliers.id', '=', 'product_suppliers.supplier_id')
            ->whereNull('product_suppliers.deleted_at')
            ->where('product_suppliers.is_active', true)
            ->where('product_suppliers.connection_date', '>=', $minDate)
            ->where('suppliers.is_active', true)
            ->whereNotNull('product_suppliers.barcode_match')
            ->where('product_suppliers.barcode_match', '!=', '')
            ->where('product_suppliers.unit_cost_usd', '>', 0)
            ->select([
                'product_suppliers.barcode_match as barcode',
                // Precio de droguería sin aplicar descuentos por farmacia
                DB::raw('MIN(product_suppliers.unit_cost_usd) as min_usd'),
                DB::raw('AVG(product_suppliers.unit_cost_usd) as avg_usd'),
                DB::raw('SUM(GREATEST(COALESCE(product_suppliers.quantity, 0), 0)) as total_supplier_stock'),
                DB::raw('COUNT(DISTINCT product_suppliers.supplier_id) as suppliers_count'),
            ])
            ->groupBy('product_suppliers.barcode_match')
            ->get();

        if ($rows->isEmpty()) {
            return 0;
        }

        $now = now();
        $upsertData = $rows->map(fn ($r) => [
            'barcode'              => trim((string) $r->barcode),
            'week_key'             => $weekKey,
            'min_usd'              => round((float) $r->min_usd, 4),
            'avg_usd'              => round((float) $r->avg_usd, 4),
            'total_supplier_stock' => (int) $r->total_supplier_stock,
            'suppliers_count'      => (int) $r->suppliers_count,
            'created_at'           => $now,
            'updated_at'           => $now,
        ])->all();

        foreach (array_chunk($upsertData, 500) as $chunk) {
            ProductMarketSnapshot::upsert(
                $chunk,
                ['barcode', 'week_key'],
                ['min_usd', 'avg_usd', 'total_supplier_stock', 'suppliers_count', 'updated_at']
            );
        }

        return count($upsertData);
    }

    /**
     * Obtiene el histórico semanal de precios de mercado y señales tempranas para un código de barras.
     */
    public function getMarketHistory(
        string $barcode,
        bool $rawSupplierPrice = false,
        ?int $maxWeeks = null,
        bool $includeOffers = false
    ): array {
        $cleanBarcode = trim($barcode);
        $limit = $maxWeeks !== null ? max(1, min(26, $maxWeeks)) : 8;
        $minWeekKey = $limit > 8 ? now()->subMonths(6)->format('o-\WW') : null;

        if ($rawSupplierPrice && \Illuminate\Support\Facades\Schema::hasTable('product_suppliers')) {
            // Combinar snapshots históricos con precios actuales de droguería (sin descuentos por farmacia)
            $weeklyByKey = [];

            if (\Illuminate\Support\Facades\Schema::hasTable('product_market_snapshots')) {
                $storedQuery = ProductMarketSnapshot::where('barcode', $cleanBarcode)
                    ->orderByDesc('week_key')
                    ->limit($limit);
                if ($minWeekKey !== null) {
                    $storedQuery->where('week_key', '>=', $minWeekKey);
                }
                foreach ($storedQuery->get() as $s) {
                    $weeklyByKey[(string) $s->week_key] = [
                        'week_key'             => (string) $s->week_key,
                        'min_usd'              => round((float) $s->min_usd, 4),
                        'avg_usd'              => round((float) $s->avg_usd, 4),
                        'total_supplier_stock' => (int) $s->total_supplier_stock,
                        'suppliers_count'      => (int) $s->suppliers_count,
                    ];
                }
            }

            $minDate = now()->subMonths(6)->startOfWeek();

            $weeklyQuery = DB::table('product_suppliers')
                ->join('suppliers', 'suppliers.id', '=', 'product_suppliers.supplier_id')
                ->whereNull('product_suppliers.deleted_at')
                ->where('product_suppliers.barcode_match', $cleanBarcode)
                ->where('product_suppliers.unit_cost_usd', '>', 0)
                ->where('product_suppliers.connection_date', '>=', $minDate)
                ->select([
                    DB::raw("DATE_FORMAT(product_suppliers.connection_date, '%x-W%v') as week_key"),
                    DB::raw('MIN(product_suppliers.unit_cost_usd) as min_usd'),
                    DB::raw('AVG(product_suppliers.unit_cost_usd) as avg_usd'),
                    DB::raw('SUM(GREATEST(COALESCE(product_suppliers.quantity, 0), 0)) as total_supplier_stock'),
                    DB::raw('COUNT(DISTINCT product_suppliers.supplier_id) as suppliers_count'),
                ])
                ->groupBy(DB::raw("DATE_FORMAT(product_suppliers.connection_date, '%x-W%v')"))
                ->orderByDesc('week_key')
                ->limit($limit)
                ->get();

            foreach ($weeklyQuery as $r) {
                $weeklyByKey[(string) $r->week_key] = [
                    'week_key'             => (string) $r->week_key,
                    'min_usd'              => round((float) $r->min_usd, 4),
                    'avg_usd'              => round((float) $r->avg_usd, 4),
                    'total_supplier_stock' => (int) $r->total_supplier_stock,
                    'suppliers_count'      => (int) $r->suppliers_count,
                ];
            }

            $snapshots = collect($weeklyByKey)
                ->sortKeysDesc()
                ->take($limit)
                ->reverse()
                ->values();
        } else {
            $snapshotQuery = ProductMarketSnapshot::where('barcode', $cleanBarcode)
                ->orderByDesc('week_key')
                ->limit($limit);

            if ($minWeekKey !== null) {
                $snapshotQuery->where('week_key', '>=', $minWeekKey);
            }

            $snapshots = $snapshotQuery
                ->get()
                ->reverse()
                ->values()
                ->map(fn (ProductMarketSnapshot $s) => [
                    'week_key'             => (string) $s->week_key,
                    'min_usd'              => round((float) $s->min_usd, 4),
                    'avg_usd'              => round((float) $s->avg_usd, 4),
                    'total_supplier_stock' => (int) $s->total_supplier_stock,
                    'suppliers_count'      => (int) $s->suppliers_count,
                ]);
        }

        $signals = [];
        $variationPct = null;
        if ($snapshots->count() >= 2) {
            $first = $snapshots->first();
            $last = $snapshots->last();
            $prev = $snapshots->get($snapshots->count() - 2);
            $minPrice = $snapshots->min('min_usd');

            if ((float) $last['min_usd'] <= (float) $minPrice) {
                $signals[] = $limit > 8 ? 'Mínimo ' . $snapshots->count() . 's' : 'Mínimo 8s';
            }
            if ((float) $first['avg_usd'] > 0) {
                $pctChange = (((float) $last['avg_usd'] - (float) $first['avg_usd']) / (float) $first['avg_usd']) * 100;
                if ($pctChange <= -5) {
                    $signals[] = 'P. Baja';
                } elseif ($pctChange >= 5) {
                    $signals[] = 'P. Alza';
                }
            }
            if ((int) $last['total_supplier_stock'] <= 10 || (int) $last['suppliers_count'] <= 1) {
                $signals[] = 'Escasez';
            }
            if ($prev && (float) $prev['min_usd'] > 0) {
                $variationPct = round((((float) $last['min_usd'] - (float) $prev['min_usd']) / (float) $prev['min_usd']) * 100, 2);
            }
        }

        $response = [
            'barcode'          => $cleanBarcode,
            'signals'          => $signals,
            'min_variation_pct' => $variationPct,
            'snapshots'        => $snapshots->all(),
        ];

        if ($includeOffers && \Illuminate\Support\Facades\Schema::hasTable('product_suppliers')) {
            $cutoffDate = now()->subDays(60)->toDateString();

            $offersRaw = DB::table('product_suppliers')
                ->join('suppliers', 'suppliers.id', '=', 'product_suppliers.supplier_id')
                ->whereNull('product_suppliers.deleted_at')
                ->where('product_suppliers.is_active', true)
                ->where('suppliers.is_active', true)
                ->where('product_suppliers.barcode_match', $cleanBarcode)
                ->where('product_suppliers.unit_cost_usd', '>', 0)
                ->where(function ($query) use ($cutoffDate): void {
                    $query->whereNull('product_suppliers.connection_date')
                        ->orWhere('product_suppliers.connection_date', '>=', $cutoffDate);
                })
                ->select([
                    'product_suppliers.supplier_id',
                    'suppliers.name as supplier_name',
                    'product_suppliers.unit_cost_usd',
                    'product_suppliers.quantity',
                    'product_suppliers.connection_date',
                ])
                ->orderByDesc('product_suppliers.connection_date')
                ->get()
                ->unique('supplier_id')
                ->sortBy('unit_cost_usd')
                ->values();

            $bestOffer = $offersRaw->first(fn (object $o) => (int) ($o->quantity ?? 0) > 0) ?? $offersRaw->first();
            $bestSupplierId = $bestOffer ? (int) $bestOffer->supplier_id : null;

            $response['offers'] = $offersRaw->map(fn (object $o) => [
                'supplier_id'     => (int) $o->supplier_id,
                'supplier_name'   => (string) $o->supplier_name,
                'price_usd'       => round((float) $o->unit_cost_usd, 4),
                'stock'           => (int) ($o->quantity ?? 0),
                'connection_date' => $o->connection_date ? substr((string) $o->connection_date, 0, 10) : null,
                'is_best'         => $bestSupplierId !== null && (int) $o->supplier_id === $bestSupplierId,
            ])->all();
        }

        return $response;
    }

    /**
     * Reporte de auditoría de desvíos de compra respecto al RNK-1.
     */
    public function getRnk1Deviations(int $days = 30): array
    {
        $rows = DB::table('auto_order_details as d')
            ->join('auto_orders as o', 'o.id', '=', 'd.order_id')
            ->join('suppliers as chosen', 'chosen.id', '=', 'o.supplier_id')
            ->join('suppliers as best', 'best.id', '=', 'd.best_supplier_id')
            ->leftJoin('product_suppliers as ps', 'ps.id', '=', 'd.product_suppliers_id')
            ->leftJoin('products as p', 'p.id', '=', 'd.product_id')
            ->whereNull('d.deleted_at')
            ->whereNull('o.deleted_at')
            ->where('o.created_at', '>=', now()->subDays($days))
            ->whereNotNull('d.best_supplier_id')
            ->whereColumn('o.supplier_id', '!=', 'd.best_supplier_id')
            ->whereColumn('d.unit_cost', '>', 'd.best_unit_cost_usd')
            ->select([
                'd.id',
                'o.id as order_id',
                'o.order_date',
                DB::raw("COALESCE(p.name, ps.name, 'Producto') as product_name"),
                'd.quantity',
                'chosen.name as chosen_supplier',
                'd.unit_cost as chosen_cost_usd',
                'best.name as best_supplier',
                'd.best_unit_cost_usd',
            ])
            ->orderByDesc('o.created_at')
            ->limit(200)
            ->get()
            ->map(function ($r) {
                $diffUnit = (float) $r->chosen_cost_usd - (float) $r->best_unit_cost_usd;
                $overcost = round($diffUnit * (int) $r->quantity, 2);
                $pct = (float) $r->best_unit_cost_usd > 0
                    ? round(($diffUnit / (float) $r->best_unit_cost_usd) * 100, 2)
                    : 0.0;
                return [
                    'detail_id'       => $r->id,
                    'order_id'        => $r->order_id,
                    'order_date'      => $r->order_date,
                    'product_name'    => $r->product_name,
                    'quantity'        => (int) $r->quantity,
                    'chosen_supplier' => $r->chosen_supplier,
                    'chosen_cost_usd' => round((float) $r->chosen_cost_usd, 2),
                    'best_supplier'   => $r->best_supplier,
                    'best_cost_usd'   => round((float) $r->best_unit_cost_usd, 2),
                    'overcost_usd'    => $overcost,
                    'overcost_pct'    => $pct,
                ];
            });

        return [
            'total_overcost_usd' => round((float) $rows->sum('overcost_usd'), 2),
            'count'              => $rows->count(),
            'items'              => $rows->values()->all(),
        ];
    }

    /**
     * Ranking de proveedores que más veces ocupan el #1 (RNK-1) en el catálogo vigente.
     */
    public function getRnk1Ranking(): array
    {
        $minDate = now()->subDays(30);

        $offers = DB::table('product_suppliers as ps')
            ->join('suppliers as s', 's.id', '=', 'ps.supplier_id')
            ->whereNull('ps.deleted_at')
            ->where('ps.is_active', true)
            ->where('ps.connection_date', '>=', $minDate)
            ->where('s.is_active', true)
            ->whereNotNull('ps.barcode_match')
            ->where('ps.barcode_match', '!=', '')
            ->where('ps.unit_cost_usd', '>', 0)
            ->select([
                'ps.barcode_match',
                'ps.supplier_id',
                's.name as supplier_name',
                DB::raw('CASE WHEN ps.unit_cost_usd_with_discount > 0 THEN ps.unit_cost_usd_with_discount ELSE ps.unit_cost_usd END as eff_cost'),
            ])
            ->get()
            ->groupBy('barcode_match');

        $wins = [];
        foreach ($offers as $group) {
            $winner = $group->sortBy('eff_cost')->first();
            if (!$winner) {
                continue;
            }
            $sid = (int) $winner->supplier_id;
            if (!isset($wins[$sid])) {
                $wins[$sid] = [
                    'supplier_id'   => $sid,
                    'supplier_name' => $winner->supplier_name,
                    'rnk1_count'    => 0,
                ];
            }
            $wins[$sid]['rnk1_count']++;
        }

        $total = array_sum(array_column($wins, 'rnk1_count'));
        $ranking = collect($wins)
            ->sortByDesc('rnk1_count')
            ->values()
            ->map(function ($row) use ($total) {
                $row['share_pct'] = $total > 0 ? round(($row['rnk1_count'] / $total) * 100, 1) : 0;
                return $row;
            })
            ->all();

        return [
            'total_skus' => $total,
            'ranking'    => $ranking,
        ];
    }

    /**
     * Optimizador de mínimos de compra sobre órdenes pendientes (status = 0).
     */
    public function optimizePendingOrdersMinimums(float $maxIncreasePct = 15.0): array
    {
        $pendingOrders = AutoOrder::with(['supplier', 'details.productSupplier'])
            ->where('status', AutoOrderStatus::PENDING)
            ->get();

        $underMin = $pendingOrders->filter(function (AutoOrder $o) {
            $min = (float) ($o->supplier?->min_order_amount ?? 0);
            return $min > 0 && (float) $o->total_amount < $min;
        });

        if ($underMin->isEmpty()) {
            return ['reassigned_count' => 0, 'message' => 'Todas las órdenes pendientes cumplen su pedido mínimo.'];
        }

        $reassigned = 0;
        $affectedIds = [];

        DB::transaction(function () use ($underMin, $maxIncreasePct, &$reassigned, &$affectedIds) {
            foreach ($underMin as $order) {
                $affectedIds[] = $order->id;
                foreach ($order->details as $detail) {
                    $ps = $detail->productSupplier;
                    if (!$ps) {
                        continue;
                    }
                    $offers = $this->getValidOffersForProduct(
                        $detail->product_id ? (int) $detail->product_id : null,
                        $ps->barcode_match,
                        $ps->id
                    )->filter(fn (ProductSupplier $o) => $o->supplier_id !== $order->supplier_id && (int) ($o->quantity ?? 0) >= (int) $detail->quantity);

                    $currentCost = (float) $detail->unit_cost;
                    $candidate = $offers->map(fn (ProductSupplier $o) => [
                        'model' => $o,
                        'cost'  => $this->resolveEffectiveUsdCost($o),
                    ])->filter(function ($r) use ($currentCost, $maxIncreasePct) {
                        if ($r['cost'] <= 0) {
                            return false;
                        }
                        if ($currentCost <= 0) {
                            return true;
                        }
                        return (($r['cost'] - $currentCost) / $currentCost) * 100 <= $maxIncreasePct;
                    })->sortBy('cost')->first();

                    if (!$candidate) {
                        continue;
                    }

                    /** @var ProductSupplier $targetPs */
                    $targetPs = $candidate['model'];
                    $targetOrder = AutoOrder::firstOrCreate(
                        ['supplier_id' => $targetPs->supplier_id, 'status' => AutoOrderStatus::PENDING],
                        ['order_date' => now()->toDateString(), 'total_items' => 0, 'total_quantity' => 0, 'total_amount' => 0]
                    );
                    $affectedIds[] = $targetOrder->id;

                    $newCost = (float) $candidate['cost'];
                    $detail->update([
                        'order_id'             => $targetOrder->id,
                        'product_suppliers_id' => $targetPs->id,
                        'unit_cost'            => $newCost,
                        'subtotal'             => round($newCost * (int) $detail->quantity, 4),
                    ]);
                    $reassigned++;
                }
            }

            foreach (array_unique($affectedIds) as $oid) {
                $o = AutoOrder::with('details')->find($oid);
                if (!$o) {
                    continue;
                }
                if ($o->details->isEmpty()) {
                    $o->delete();
                    continue;
                }
                $o->update([
                    'total_items'    => $o->details->count(),
                    'total_quantity' => (int) $o->details->sum('quantity'),
                    'total_amount'   => round((float) $o->details->sum('subtotal'), 2),
                ]);
            }
        });

        return [
            'reassigned_count' => $reassigned,
            'message'          => $reassigned > 0
                ? "Se reasignaron {$reassigned} producto(s) para consolidar pedidos mínimos."
                : 'No se encontraron alternativas dentro de la tolerancia de precio.',
        ];
    }

    /**
     * Cotizador rápido desde texto libre pegado desde portapapeles (BARRA/NOMBRE + CANTIDAD).
     */
    public function bulkQuoteFromText(string $rawText): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($rawText));
        $quoted = [];
        $notFound = [];
        $totalUsd = 0.0;

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            // Extraer cantidad al final (ej: "759123456 5" o "ACETAMINOFEN 500MG\t10")
            if (preg_match('/^(.+?)[\s,;|\t]+(\d+)$/', $line, $m)) {
                $term = trim($m[1]);
                $qty = max(1, (int) $m[2]);
            } else {
                $term = $line;
                $qty = 1;
            }

            $product = Product::where('barcode', $term)
                ->orWhere('name', 'LIKE', "%{$term}%")
                ->first(['id', 'name', 'barcode']);

            $offers = $this->getValidOffersForProduct($product?->id, $product?->barcode ?: $term)
                ->map(fn (ProductSupplier $o) => [
                    'model'          => $o,
                    'effective_cost' => $this->resolveEffectiveUsdCost($o),
                ])
                ->filter(fn ($r) => $r['effective_cost'] > 0 && (int) ($r['model']->quantity ?? 0) > 0)
                ->sortBy('effective_cost')
                ->values();

            if ($offers->isEmpty()) {
                $notFound[] = ['barcode' => $term, 'quantity' => $qty, 'name' => $product?->name ?? $term];
                continue;
            }

            $remaining = $qty;
            foreach ($offers as $offerRow) {
                if ($remaining <= 0) {
                    break;
                }
                /** @var ProductSupplier $m */
                $m = $offerRow['model'];
                $avail = (int) ($m->quantity ?? 0);
                $take = min($remaining, $avail);
                if ($take <= 0) {
                    continue;
                }
                $cost = (float) $offerRow['effective_cost'];
                $subtotal = round($take * $cost, 4);
                $totalUsd += $subtotal;

                $quoted[] = [
                    'product_supplier_id' => $m->id,
                    'supplier_id'         => $m->supplier_id,
                    'supplier_name'       => $m->supplier?->name ?? 'Proveedor',
                    'barcode'             => $m->barcode_match ?: $term,
                    'name'                => $m->name,
                    'requested_qty'       => $take,
                    'available_stock'     => $avail,
                    'unit_cost_usd'       => round($cost, 4),
                    'subtotal_usd'        => $subtotal,
                    'credit_days'         => (int) ($m->credit_days ?? $m->supplier?->credit_days ?? 0),
                    'expiration'          => $m->expiration ? Carbon::parse($m->expiration)->format('Y-m-d') : null,
                ];
                $remaining -= $take;
            }
        }

        return [
            'items'     => $quoted,
            'not_found' => $notFound,
            'summary'   => [
                'total_lines'  => count($quoted) + count($notFound),
                'quoted_lines' => count($quoted),
                'total_usd'    => round($totalUsd, 2),
            ],
        ];
    }

    /**
     * Pobla retrospectivamente las últimas N semanas desde registros históricos de product_suppliers.
     */
    public function backfillMarketSnapshots(int $weeks = 8): int
    {
        $minDate = now()->subWeeks($weeks)->startOfWeek();

        $rows = DB::table('product_suppliers')
            ->join('suppliers', 'suppliers.id', '=', 'product_suppliers.supplier_id')
            ->where('product_suppliers.connection_date', '>=', $minDate)
            ->whereNotNull('product_suppliers.barcode_match')
            ->where('product_suppliers.barcode_match', '!=', '')
            ->where('product_suppliers.unit_cost_usd', '>', 0)
            ->select([
                'product_suppliers.barcode_match as barcode',
                DB::raw("DATE_FORMAT(product_suppliers.connection_date, '%x-W%v') as week_key"),
                // Precio de droguería sin aplicar descuentos por farmacia
                DB::raw('MIN(product_suppliers.unit_cost_usd) as min_usd'),
                DB::raw('AVG(product_suppliers.unit_cost_usd) as avg_usd'),
                DB::raw('SUM(GREATEST(COALESCE(product_suppliers.quantity, 0), 0)) as total_supplier_stock'),
                DB::raw('COUNT(DISTINCT product_suppliers.supplier_id) as suppliers_count'),
            ])
            ->groupBy('product_suppliers.barcode_match', DB::raw("DATE_FORMAT(product_suppliers.connection_date, '%x-W%v')"))
            ->get();

        if ($rows->isEmpty()) {
            return 0;
        }

        $now = now();
        $upsertData = $rows->map(fn ($r) => [
            'barcode'              => trim((string) $r->barcode),
            'week_key'             => (string) $r->week_key,
            'min_usd'              => round((float) $r->min_usd, 4),
            'avg_usd'              => round((float) $r->avg_usd, 4),
            'total_supplier_stock' => (int) $r->total_supplier_stock,
            'suppliers_count'      => (int) $r->suppliers_count,
            'created_at'           => $now,
            'updated_at'           => $now,
        ])->all();

        foreach (array_chunk($upsertData, 500) as $chunk) {
            ProductMarketSnapshot::upsert(
                $chunk,
                ['barcode', 'week_key'],
                ['min_usd', 'avg_usd', 'total_supplier_stock', 'suppliers_count', 'updated_at']
            );
        }

        return count($upsertData);
    }

    /**
     * Resumen en vivo de órdenes pendientes por droguería con progreso hacia pedido mínimo.
     */
    public function getPendingOrdersSummary(): array
    {
        $orders = AutoOrder::with('supplier:id,name,min_order_amount')
            ->where('status', AutoOrderStatus::PENDING)
            ->orderByDesc('updated_at')
            ->get();

        $totalUsd = 0.0;
        $totalItems = 0;

        $items = $orders->map(function (AutoOrder $order) use (&$totalUsd, &$totalItems) {
            $amount = round((float) ($order->total_amount ?? 0), 2);
            $minOrder = round((float) ($order->supplier?->min_order_amount ?? 0), 2);
            $pct = $minOrder > 0 ? min(100, round(($amount / $minOrder) * 100, 1)) : 100;
            $totalUsd += $amount;
            $totalItems += (int) ($order->total_items ?? 0);

            return [
                'order_id'         => $order->id,
                'supplier_id'      => $order->supplier_id,
                'supplier_name'    => $order->supplier?->name ?? 'Proveedor',
                'total_items'      => (int) ($order->total_items ?? 0),
                'total_quantity'   => (int) ($order->total_quantity ?? 0),
                'total_amount'     => $amount,
                'min_order_amount' => $minOrder,
                'meets_minimum'    => $minOrder <= 0 || $amount >= $minOrder,
                'progress_pct'     => $pct,
            ];
        })->values()->all();

        return [
            'orders_count' => count($items),
            'total_items'  => $totalItems,
            'total_usd'    => round($totalUsd, 2),
            'orders'       => $items,
        ];
    }

    /**
     * Busca ofertas vigentes de equivalentes genéricos (mismo group_id o mismo principio activo).
     */
    public function getGenericEquivalents(array $params): array
    {
        $productId = isset($params['product_id']) ? (int) $params['product_id'] : null;
        $barcode = trim((string) ($params['barcode'] ?? ''));
        $activeIngredient = trim((string) ($params['active_ingredient'] ?? ''));
        $groupId = isset($params['group_id']) ? (int) $params['group_id'] : null;

        if ($productId && (!$groupId || $activeIngredient === '')) {
            $prod = Product::find($productId, ['id', 'group_id', 'active_ingredient', 'barcode']);
            if ($prod) {
                $groupId = $groupId ?: ($prod->group_id ? (int) $prod->group_id : null);
                $activeIngredient = $activeIngredient !== '' ? $activeIngredient : trim((string) ($prod->active_ingredient ?? ''));
                $barcode = $barcode !== '' ? $barcode : trim((string) ($prod->barcode ?? ''));
            }
        }

        if (!$groupId && mb_strlen($activeIngredient) < 4) {
            return ['equivalents' => []];
        }

        $minDate = now()->subDays(60);
        $query = ProductSupplier::query()
            ->with('supplier')
            ->leftJoin('products', 'products.id', '=', 'product_suppliers.product_id')
            ->where('product_suppliers.is_active', true)
            ->where('product_suppliers.connection_date', '>=', $minDate)
            ->where('product_suppliers.quantity', '>', 0)
            ->where('product_suppliers.unit_cost_usd', '>', 0)
            ->whereHas('supplier', fn ($q) => $q->where('is_active', true))
            ->select('product_suppliers.*');

        if ($barcode !== '') {
            $query->where(fn ($q) => $q->whereNull('product_suppliers.barcode_match')->orWhere('product_suppliers.barcode_match', '!=', $barcode));
        }
        if ($productId) {
            $query->where(fn ($q) => $q->whereNull('product_suppliers.product_id')->orWhere('product_suppliers.product_id', '!=', $productId));
        }

        $query->where(function ($q) use ($groupId, $activeIngredient) {
            if ($groupId) {
                $q->orWhere('products.group_id', $groupId);
            }
            if (mb_strlen($activeIngredient) >= 4) {
                $needle = mb_substr($activeIngredient, 0, 18);
                $q->orWhere('product_suppliers.active_ingredient', 'LIKE', "%{$needle}%");
            }
        });

        $equivalents = $query->orderByDesc('product_suppliers.connection_date')
            ->limit(60)
            ->get()
            ->unique(fn (ProductSupplier $o) => ($o->barcode_match ?: $o->name) . '_' . $o->supplier_id)
            ->map(function (ProductSupplier $o) {
                $eff = $this->resolveEffectiveUsdCost($o);
                return [
                    'id'                 => $o->id,
                    'name'               => $o->name,
                    'laboratory'         => $o->laboratory ?: 'N/A',
                    'active_ingredient'  => $o->active_ingredient,
                    'supplier_id'        => $o->supplier_id,
                    'supplier_name'      => $o->supplier?->name ?? 'Proveedor',
                    'quantity'           => (int) ($o->quantity ?? 0),
                    'credit_days'        => (int) ($o->credit_days ?? $o->supplier?->credit_days ?? 0),
                    'expiration'         => $o->expiration ? Carbon::parse($o->expiration)->format('Y-m-d') : null,
                    'effective_cost_usd' => round($eff, 2),
                ];
            })
            ->filter(fn ($r) => $r['effective_cost_usd'] > 0)
            ->sortBy('effective_cost_usd')
            ->take(15)
            ->values()
            ->all();

        return ['equivalents' => $equivalents];
    }
}
