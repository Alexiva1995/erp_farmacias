<?php

declare(strict_types=1);

namespace App\Services\Products;

use App\Models\Product;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class MasterProductStatsService
{
    public function __construct(
        private ProductStatsService $productStatsService,
        private ProductQueryService $productQueryService,
    ) {
    }

    /**
     * Ejecuta un callback por cada farmacia activa (excluyendo master y demo) que posea el producto por código de barras.
     * Restaura siempre la conexión y el tenant previos al finalizar.
     *
     * @param callable(Tenant, Product): void $callback
     */
    private function forEachPharmacyProduct(string $barcode, callable $callback): int
    {
        $cleanBarcode = trim($barcode);
        if ($cleanBarcode === '') {
            return 0;
        }

        $previousConnection = DB::getDefaultConnection();
        $previousTenant = (function_exists('tenancy') && tenancy()->initialized) ? tenancy()->tenant : null;
        $matchedCount = 0;

        try {
            $tenants = Tenant::query()
                ->where(function ($query): void {
                    $query->whereNull('is_master')->orWhere('is_master', false);
                })
                ->where(function ($query): void {
                    $query->whereNull('is_demo')->orWhere('is_demo', false);
                })
                ->orderBy('id')
                ->get();

            foreach ($tenants as $tenant) {
                try {
                    tenancy()->initialize($tenant);

                    $product = Product::query()
                        ->where('barcode', $cleanBarcode)
                        ->first();

                    if (!$product) {
                        continue;
                    }

                    $callback($tenant, $product);
                    $matchedCount++;
                } catch (\Throwable $e) {
                    Log::warning('Error agregando datos de farmacia en vista master de producto', [
                        'tenant_id' => $tenant->id,
                        'barcode'   => $cleanBarcode,
                        'error'     => $e->getMessage(),
                    ]);
                } finally {
                    if (tenancy()->initialized) {
                        tenancy()->end();
                    }
                }
            }
        } finally {
            if ($previousTenant !== null) {
                tenancy()->initialize($previousTenant);
            }
            DB::setDefaultConnection($previousConnection);
        }

        return $matchedCount;
    }

    /**
     * Consolida las estadísticas de ventas de un producto maestro sumando todas las farmacias activas.
     *
     * @return array<string, mixed>
     */
    public function getAggregatedSalesStats(Product $masterProduct, bool $canViewPrice = true): array
    {
        $barcode = trim((string) ($masterProduct->barcode ?? ''));
        $cacheKey = sprintf('master:product:%s:stats:%d', md5($barcode ?: (string) $masterProduct->id), $canViewPrice ? 1 : 0);

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($masterProduct, $barcode, $canViewPrice): array {
            $totalUnitsSold = 0.0;
            $salesLast30d = 0.0;
            $salesLast90d = 0.0;
            $availableStock = 0.0;
            $monthlyAverage = 0.0;
            $marketShares = [];
            $lastSale = null;
            $allLabels = [];
            $mainDataByLabel = [];
            $competitorsByName = [];
            $fractional = [
                'boxes_sold'                => 0.0,
                'fractions_sold'            => 0,
                'fractional_box_equivalent' => 0.0,
                'total_box_equivalent'      => 0.0,
            ];
            $hasFractional = false;

            $tenantsCount = $this->forEachPharmacyProduct($barcode, function (Tenant $tenant, Product $product) use (
                $canViewPrice,
                &$totalUnitsSold,
                &$salesLast30d,
                &$salesLast90d,
                &$availableStock,
                &$monthlyAverage,
                &$marketShares,
                &$lastSale,
                &$allLabels,
                &$mainDataByLabel,
                &$competitorsByName,
                &$fractional,
                &$hasFractional
            ): void {
                $stats = $this->productStatsService->getProductSalesStats($product, $canViewPrice);

                $totalUnitsSold += (float) ($stats['total_units_sold'] ?? 0);
                $salesLast30d += (float) ($stats['sales_last_30d'] ?? 0);
                $salesLast90d += (float) ($stats['sales_last_90d'] ?? 0);
                $availableStock += (float) ($stats['available_stock'] ?? 0);
                $monthlyAverage += (float) ($stats['monthly_average'] ?? 0);

                $share = (float) ($stats['market_share'] ?? 0);
                if ($share > 0) {
                    $marketShares[] = $share;
                }

                $candidateLast = $stats['last_sale'] ?? null;
                if (is_array($candidateLast) && !empty($candidateLast['date'])) {
                    if ($lastSale === null || (string) $candidateLast['date'] > (string) $lastSale['date']) {
                        $lastSale = $candidateLast;
                    }
                }

                $trend = $stats['trend_chart'] ?? null;
                if (is_array($trend) && !empty($trend['labels']) && !empty($trend['series'])) {
                    $labels = $trend['labels'];
                    foreach ($labels as $lbl) {
                        $allLabels[(string) $lbl] = true;
                    }

                    foreach ($trend['series'] as $serie) {
                        $isMain = (bool) ($serie['is_main'] ?? false);
                        $name = (string) ($serie['name'] ?? 'Competidor');
                        $data = is_array($serie['data'] ?? null) ? $serie['data'] : [];

                        if ($isMain) {
                            foreach ($labels as $idx => $lbl) {
                                $key = (string) $lbl;
                                $mainDataByLabel[$key] = ($mainDataByLabel[$key] ?? 0.0) + (float) ($data[$idx] ?? 0);
                            }
                        } else {
                            if (!isset($competitorsByName[$name])) {
                                $competitorsByName[$name] = [
                                    'name'            => $name,
                                    'data_by_label'   => [],
                                    'monthly_average' => 0.0,
                                    'total'           => 0.0,
                                ];
                            }
                            $competitorsByName[$name]['monthly_average'] += (float) ($serie['monthly_average'] ?? 0);
                            foreach ($labels as $idx => $lbl) {
                                $key = (string) $lbl;
                                $val = (float) ($data[$idx] ?? 0);
                                $competitorsByName[$name]['data_by_label'][$key] = ($competitorsByName[$name]['data_by_label'][$key] ?? 0.0) + $val;
                                $competitorsByName[$name]['total'] += $val;
                            }
                        }
                    }
                }

                $fb = $stats['fractional_breakdown'] ?? null;
                if (is_array($fb)) {
                    $hasFractional = true;
                    $fractional['boxes_sold'] += (float) ($fb['boxes_sold'] ?? 0);
                    $fractional['fractions_sold'] += (int) ($fb['fractions_sold'] ?? 0);
                    $fractional['fractional_box_equivalent'] += (float) ($fb['fractional_box_equivalent'] ?? 0);
                    $fractional['total_box_equivalent'] += (float) ($fb['total_box_equivalent'] ?? 0);
                }
            });

            $sortedLabels = array_keys($allLabels);
            $series = [];

            if (!empty($sortedLabels)) {
                $series[] = [
                    'name'            => $masterProduct->name ?: 'Producto',
                    'data'            => array_map(fn (string $lbl) => round((float) ($mainDataByLabel[$lbl] ?? 0), 2), $sortedLabels),
                    'is_main'         => true,
                    'monthly_average' => round($monthlyAverage, 2),
                ];

                $topCompetitors = collect($competitorsByName)
                    ->sortByDesc('total')
                    ->take(5)
                    ->values();

                foreach ($topCompetitors as $comp) {
                    $series[] = [
                        'name'            => $comp['name'],
                        'data'            => array_map(fn (string $lbl) => round((float) ($comp['data_by_label'][$lbl] ?? 0), 2), $sortedLabels),
                        'is_main'         => false,
                        'monthly_average' => round((float) $comp['monthly_average'], 2),
                    ];
                }
            }

            $daysOfInventory = null;
            $estimatedStockoutDate = null;
            if ($salesLast30d > 0) {
                $dailyRate = $salesLast30d / 30;
                $daysOfInventory = round($availableStock / $dailyRate, 1);
                $estimatedStockoutDate = now()->addDays((int) ceil($daysOfInventory))->format('Y-m-d');
            }

            $response = [
                'total_units_sold'        => round($totalUnitsSold, 2),
                'sales_last_30d'          => round($salesLast30d, 2),
                'sales_last_90d'          => round($salesLast90d, 2),
                'available_stock'         => round($availableStock, 2),
                'days_of_inventory'       => $daysOfInventory,
                'estimated_stockout_date' => $estimatedStockoutDate,
                'last_sale'               => $lastSale,
                'monthly_average'         => round($monthlyAverage, 2),
                'market_share'            => !empty($marketShares) ? round(array_sum($marketShares) / count($marketShares), 2) : 0.0,
                'trend_chart'             => [
                    'labels' => $sortedLabels,
                    'series' => $series,
                ],
                'is_ingredient'           => (bool) $masterProduct->no_pvp,
                'is_master_aggregated'    => true,
                'tenants_count'           => $tenantsCount,
            ];

            if ($hasFractional && $fractional['total_box_equivalent'] > 0) {
                $totalEq = $fractional['total_box_equivalent'];
                $response['fractional_breakdown'] = [
                    'boxes_sold'                => round($fractional['boxes_sold'], 2),
                    'fractions_sold'            => $fractional['fractions_sold'],
                    'fractional_box_equivalent' => round($fractional['fractional_box_equivalent'], 2),
                    'total_box_equivalent'      => round($totalEq, 2),
                    'boxes_share_pct'           => round(($fractional['boxes_sold'] / $totalEq) * 100, 1),
                    'fractions_share_pct'       => round(($fractional['fractional_box_equivalent'] / $totalEq) * 100, 1),
                ];
            }

            return $response;
        });
    }

    /**
     * Consolida el historial de cambios de costo de todas las farmacias activas para un producto maestro.
     *
     * @return array<string, mixed>
     */
    public function getAggregatedPriceHistory(Product $masterProduct, bool $canViewCost, bool $canViewPrice): array
    {
        $barcode = trim((string) ($masterProduct->barcode ?? ''));
        $cacheKey = sprintf(
            'master:product:%s:price-history:v2:%d:%d',
            md5($barcode ?: (string) $masterProduct->id),
            $canViewCost ? 1 : 0,
            $canViewPrice ? 1 : 0
        );

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($barcode, $canViewCost, $canViewPrice): array {
            $merged = [];

            $this->forEachPharmacyProduct($barcode, function (Tenant $tenant, Product $product) use ($canViewCost, $canViewPrice, &$merged): void {
                $result = $this->productQueryService->getProductPriceHistory($product, $canViewCost, $canViewPrice);
                $rows = is_array($result['data'] ?? null) ? $result['data'] : [];

                foreach ($rows as $row) {
                    $row['id'] = $tenant->id . '-' . ($row['id'] ?? uniqid('', true));
                    $row['tenant_id'] = $tenant->id;
                    $merged[] = $row;
                }
            });

            usort($merged, fn (array $a, array $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
            $merged = array_slice($merged, 0, 50);

            $summary = null;
            if ($canViewCost && !empty($merged)) {
                $withCost = array_filter($merged, fn (array $r) => ($r['new_unit_cost'] ?? null) !== null && (float) $r['new_unit_cost'] > 0);
                if (!empty($withCost)) {
                    $lowest = collect($withCost)->sortBy('new_unit_cost')->first();
                    $highest = collect($withCost)->sortByDesc('new_unit_cost')->first();
                    $latest = $merged[0] ?? null;

                    $summary = [
                        'lowest_cost' => $lowest ? [
                            'cost'          => (float) $lowest['new_unit_cost'],
                            'supplier_name' => $lowest['supplier_name'] ?? null,
                            'created_at'    => $lowest['created_at'] ?? null,
                        ] : null,
                        'highest_cost' => $highest ? [
                            'cost'          => (float) $highest['new_unit_cost'],
                            'supplier_name' => $highest['supplier_name'] ?? null,
                            'created_at'    => $highest['created_at'] ?? null,
                        ] : null,
                        'last_cost_variation_pct' => $latest['cost_diff_pct'] ?? null,
                    ];
                }
            }

            return [
                'data'    => $merged,
                'summary' => $summary,
            ];
        });
    }

    /**
     * Consolida el resumen regulatorio (psicotrópicos, crónicos y lotes) de todas las farmacias activas.
     *
     * @return array<string, mixed>
     */
    public function getAggregatedRegulatorySummary(Product $masterProduct, bool $canViewCost = false): array
    {
        $barcode = trim((string) ($masterProduct->barcode ?? ''));
        $cacheKey = sprintf('master:product:%s:regulatory:%d', md5($barcode ?: (string) $masterProduct->id), $canViewCost ? 1 : 0);

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($barcode, $canViewCost): array {
            $hasPsychotropic = false;
            $psyBalance = 0;
            $psyTotalIn = 0;
            $psyTotalOut = 0;
            $psyMovements = [];
            $chronicCount = 0;
            $lotsEnrichment = [];
            $capitalAtRisk = 0.0;

            $this->forEachPharmacyProduct($barcode, function (Tenant $tenant, Product $product) use (
                $canViewCost,
                &$hasPsychotropic,
                &$psyBalance,
                &$psyTotalIn,
                &$psyTotalOut,
                &$psyMovements,
                &$chronicCount,
                &$lotsEnrichment,
                &$capitalAtRisk
            ): void {
                $summary = $this->productStatsService->getProductRegulatorySummary($product, $canViewCost);
                if (!($summary['is_pharmacy'] ?? false)) {
                    return;
                }

                if (is_array($summary['psychotropic'] ?? null)) {
                    $hasPsychotropic = true;
                    $psyBalance += (int) ($summary['psychotropic']['balance'] ?? 0);
                    $psyTotalIn += (int) ($summary['psychotropic']['total_in'] ?? 0);
                    $psyTotalOut += (int) ($summary['psychotropic']['total_out'] ?? 0);

                    foreach (($summary['psychotropic']['movements'] ?? []) as $mov) {
                        $mov['id'] = $tenant->id . '-' . ($mov['id'] ?? uniqid('', true));
                        $psyMovements[] = $mov;
                    }
                }

                $chronicCount += (int) ($summary['chronic_clients_count'] ?? 0);
                $capitalAtRisk += (float) ($summary['total_capital_at_risk'] ?? 0);

                foreach (($summary['lots_enrichment'] ?? []) as $lot) {
                    $lotsEnrichment[] = $lot;
                }
            });

            usort($psyMovements, fn (array $a, array $b) => strcmp((string) ($b['movement_date'] ?? ''), (string) ($a['movement_date'] ?? '')));

            return [
                'is_pharmacy'           => true,
                'psychotropic'          => $hasPsychotropic ? [
                    'balance'   => $psyBalance,
                    'total_in'  => $psyTotalIn,
                    'total_out' => $psyTotalOut,
                    'movements' => array_slice($psyMovements, 0, 20),
                ] : null,
                'chronic_clients_count' => $chronicCount,
                'lots_enrichment'       => $lotsEnrichment,
                'total_capital_at_risk' => $canViewCost ? round($capitalAtRisk, 2) : null,
            ];
        });
    }

    /**
     * Obtiene el comparativo de droguerías y tendencia semanal en USD sin descuentos por farmacia.
     *
     * @return array<string, mixed>
     */
    public function getAggregatedProfitabilityAndMarket(Product $masterProduct): array
    {
        $barcode = trim((string) ($masterProduct->barcode ?? ''));
        $cacheKey = sprintf('master:product:%s:profitability:v3', md5($barcode ?: (string) $masterProduct->id));

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($masterProduct, $barcode): array {
            return [
                'enabled'           => true,
                'profitability'     => null,
                'market_comparison' => $this->fetchMasterMarketComparison($masterProduct, $barcode),
            ];
        });
    }

    /**
     * Consulta droguerías y tendencia semanal (máx. 6 meses) usando exclusivamente unit_cost_usd sin descuentos por farmacia.
     *
     * @return array<string, mixed>
     */
    private function fetchMasterMarketComparison(Product $masterProduct, string $barcode): array
    {
        $currentUnitCost = round((float) ($masterProduct->unit_cost ?? 0), 4);
        $currentSalePrice = round((float) ($masterProduct->sale_price ?? 0), 4);
        $currentMarginPct = ($currentSalePrice > 0 && $currentUnitCost > 0)
            ? round((($currentSalePrice - $currentUnitCost) / $currentSalePrice) * 100, 2)
            : null;

        $suppliers = [];
        $bestOffer = null;
        $bestAvailableOnly = false;
        $activeSuppliersCount = 0;
        $snapshot = null;
        $marketHistory = [];
        $marketMinVariationPct = null;

        $offersByName = [];
        $weeklyByKey = [];

        if ($barcode !== '') {
            // 1. Intentar primero en la conexión actual (master_catalog)
            $this->collectMarketDataFromCurrentConnection($barcode, $offersByName, $weeklyByKey);

            // 2. Si master_catalog no tiene ofertas recientes o suficiente histórico semanal, consolidar desde farmacias activas
            if (empty($offersByName) || count($weeklyByKey) < 2) {
                $this->forEachPharmacyProduct($barcode, function () use ($barcode, &$offersByName, &$weeklyByKey): void {
                    $this->collectMarketDataFromCurrentConnection($barcode, $offersByName, $weeklyByKey);
                });
            }
        }

        $sortedOffers = collect($offersByName)
            ->sortBy('price_usd')
            ->values();

        $activeSuppliersCount = $sortedOffers->count();
        $bestRaw = $sortedOffers->first(fn (array $o): bool => $o['stock'] > 0) ?? $sortedOffers->first();
        $bestSupplierId = $bestRaw['supplier_id'] ?? null;
        $bestAvailableOnly = $bestRaw !== null && $bestRaw['stock'] > 0;

        $suppliers = $sortedOffers->map(function (array $offer) use ($currentUnitCost, $bestSupplierId): array {
            $priceUsd = round((float) $offer['price_usd'], 4);
            $gapPct = $currentUnitCost > 0
                ? round((($priceUsd - $currentUnitCost) / $currentUnitCost) * 100, 2)
                : null;

            return [
                'supplier_id'        => (int) $offer['supplier_id'],
                'supplier_name'      => (string) $offer['supplier_name'],
                'price_usd'          => $priceUsd,
                'base_price_usd'     => $priceUsd,
                'discount_price_usd' => null,
                'has_discount'       => false,
                'cost_gap_pct'       => $gapPct,
                'stock'              => (int) $offer['stock'],
                'connection_date'    => $offer['connection_date'],
                'is_best'            => $bestSupplierId !== null && (int) $offer['supplier_id'] === $bestSupplierId,
            ];
        })->all();

        if ($bestRaw !== null) {
            $bestOffer = collect($suppliers)->firstWhere('supplier_id', (int) $bestRaw['supplier_id']);
        }

        $snapshotRows = collect($weeklyByKey)
            ->sortKeysDesc()
            ->take(26)
            ->values();

        if ($snapshotRows->isNotEmpty()) {
            $snapshot = $snapshotRows->first();

            if ($snapshotRows->count() >= 2) {
                $latestMin = (float) $snapshotRows[0]->min_usd;
                $prevMin = (float) $snapshotRows[1]->min_usd;
                if ($prevMin > 0) {
                    $marketMinVariationPct = round((($latestMin - $prevMin) / $prevMin) * 100, 2);
                }
            }

            $marketHistory = $snapshotRows
                ->reverse()
                ->values()
                ->map(fn (object $row): array => [
                    'week_key'             => (string) $row->week_key,
                    'min_usd'              => round((float) $row->min_usd, 4),
                    'avg_usd'              => round((float) $row->avg_usd, 4),
                    'total_supplier_stock' => (int) $row->total_supplier_stock,
                    'suppliers_count'      => (int) $row->suppliers_count,
                ])
                ->all();
        }

        $bestPriceUsd = $bestOffer['price_usd'] ?? ($snapshot ? round((float) $snapshot->min_usd, 4) : null);
        $costGapPct = ($currentUnitCost > 0 && $bestPriceUsd !== null && $bestPriceUsd > 0)
            ? round((($bestPriceUsd - $currentUnitCost) / $currentUnitCost) * 100, 2)
            : null;

        return [
            'current_unit_cost_usd'    => $currentUnitCost,
            'current_sale_price_usd'   => $currentSalePrice,
            'current_margin_pct'       => $currentMarginPct,
            'best_supplier_price_usd'  => $bestPriceUsd,
            'best_available_only'      => $bestAvailableOnly,
            'suggested_supplier_id'    => $bestOffer['supplier_id'] ?? null,
            'suggested_supplier_name'  => $bestOffer['supplier_name'] ?? null,
            'suggested_supplier_stock' => $bestOffer['stock'] ?? null,
            'cost_gap_pct'             => $costGapPct,
            'active_suppliers_count'   => $activeSuppliersCount,
            'suppliers'                => $suppliers,
            'market_min_usd'           => $snapshot ? round((float) $snapshot->min_usd, 4) : null,
            'market_avg_usd'           => $snapshot ? round((float) $snapshot->avg_usd, 4) : null,
            'market_total_stock'       => $snapshot ? (int) $snapshot->total_supplier_stock : null,
            'market_suppliers_count'   => $snapshot ? (int) $snapshot->suppliers_count : null,
            'market_week_key'          => $snapshot ? (string) $snapshot->week_key : null,
            'market_min_variation_pct' => $marketMinVariationPct,
            'market_history'           => $marketHistory,
        ];
    }

    /**
     * Recolecta ofertas vigentes (unit_cost_usd sin descuentos por farmacia) y snapshots semanales (máx. 6 meses)
     * desde la conexión activa, combinándolos sin duplicar droguerías ni semanas.
     *
     * @param array<string, array<string, mixed>> $offersByName
     * @param array<string, object> $weeklyByKey
     */
    private function collectMarketDataFromCurrentConnection(string $barcode, array &$offersByName, array &$weeklyByKey): void
    {
        if (Schema::hasTable('product_suppliers') && Schema::hasTable('suppliers')) {
            $cutoffDate = now()->subDays(60)->toDateString();

            $offers = DB::table('product_suppliers')
                ->join('suppliers', 'product_suppliers.supplier_id', '=', 'suppliers.id')
                ->whereNull('product_suppliers.deleted_at')
                ->where('product_suppliers.is_active', true)
                ->where('suppliers.is_active', true)
                ->where('product_suppliers.barcode_match', $barcode)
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
                ->get();

            foreach ($offers as $offer) {
                $nameKey = mb_strtoupper(trim((string) $offer->supplier_name));
                if ($nameKey === '') {
                    continue;
                }
                $connDate = $offer->connection_date ? substr((string) $offer->connection_date, 0, 10) : null;
                $existing = $offersByName[$nameKey] ?? null;

                if ($existing === null || ($connDate !== null && $connDate > (string) ($existing['connection_date'] ?? ''))) {
                    $offersByName[$nameKey] = [
                        'supplier_id'     => (int) $offer->supplier_id,
                        'supplier_name'   => trim((string) $offer->supplier_name),
                        'price_usd'       => round((float) $offer->unit_cost_usd, 4),
                        'stock'           => (int) ($offer->quantity ?? 0),
                        'connection_date' => $connDate,
                    ];
                }
            }
        }

        if (Schema::hasTable('product_market_snapshots')) {
            $minWeekKey = Carbon::now()->subMonths(6)->format('o-\WW');

            $storedSnapshots = DB::table('product_market_snapshots')
                ->where('barcode', $barcode)
                ->where('week_key', '>=', $minWeekKey)
                ->orderByDesc('week_key')
                ->limit(26)
                ->select([
                    'week_key',
                    'min_usd',
                    'avg_usd',
                    'total_supplier_stock',
                    'suppliers_count',
                ])
                ->get();

            foreach ($storedSnapshots as $row) {
                $key = (string) $row->week_key;
                if (!isset($weeklyByKey[$key])) {
                    $weeklyByKey[$key] = $row;
                }
            }
        }

        if (Schema::hasTable('product_suppliers') && Schema::hasTable('suppliers')) {
            $minDate = Carbon::now()->subMonths(6)->startOfWeek();

            $liveRows = DB::table('product_suppliers')
                ->join('suppliers', 'suppliers.id', '=', 'product_suppliers.supplier_id')
                ->whereNull('product_suppliers.deleted_at')
                ->where('product_suppliers.barcode_match', $barcode)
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
                ->limit(26)
                ->get();

            foreach ($liveRows as $row) {
                $weeklyByKey[(string) $row->week_key] = $row;
            }
        }
    }
}
