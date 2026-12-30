<?php

declare(strict_types=1);

namespace App\Services\Products;

use App\Models\GeneralSetting;
use App\Models\Product;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProductStatsService
{
    private const LOT_RISK_WINDOW_DAYS = 90;

    /**
     * Caché en memoria de existencia de tablas indexada por conexión y tenant.
     *
     * @var array<string, bool>
     */
    private static array $tableExistsCache = [];

    /**
     * Caché en memoria de existencia de columnas indexada por conexión y tenant.
     *
     * @var array<string, bool>
     */
    private static array $columnExistsCache = [];

    /**
     * Obtiene las estadísticas de ventas de un producto con visión competitiva.
     */
    public function getProductSalesStats(Product $product, bool $canViewPrice = true): array
    {
        $tenantId = $this->getTenantId();
        $cacheKey = sprintf(
            'tenant:%s:product:%d:stats:%d',
            $tenantId,
            $product->id,
            $canViewPrice ? 1 : 0
        );

        $stats = Cache::remember($cacheKey, now()->addMinutes(5), function () use ($product, $canViewPrice, $tenantId): array {
            $settings = $this->getGeneralSettings($tenantId);
            $isRestaurant = $this->resolveBusinessType($tenantId) === 'restaurant';
            $defaultCurrency = $settings?->default_currency ?? 'COP';
            $isIngredient = (bool) $product->no_pvp;
            $groupId = $product->group_id ? (int) $product->group_id : null;
            $oneYearAgo = now()->subYear()->toDateTimeString();
            $thirtyDaysAgo = now()->subDays(30)->toDateTimeString();
            $ninetyDaysAgo = now()->subDays(90)->toDateTimeString();

            // Consulta agregada única para totales del producto, grupo, ventanas móviles, fecha mínima y competidores
            $groupRows = $this->fetchGroupSummaryRows(
                $product->id,
                $groupId,
                $isIngredient,
                $oneYearAgo,
                $thirtyDaysAgo,
                $ninetyDaysAgo
            );

            $mainRow = $groupRows->firstWhere('id', $product->id);
            $totalUnitsSold = (float) ($mainRow->total ?? 0);
            $totalSoldLastYear = (float) ($mainRow->total_last_year ?? 0);
            $salesLast30d = (float) ($mainRow->total_last_30d ?? 0);
            $salesLast90d = (float) ($mainRow->total_last_90d ?? 0);
            $totalGroupSales = $groupId ? (float) $groupRows->sum('total') : 0.0;

            // Promedio mensual real sobre meses activos desde la primera venta (tope de 12 meses)
            $monthlyAverage = $this->calculateMonthlyAverage($totalSoldLastYear, $mainRow?->min_date);

            $marketShare = ($groupId && $totalGroupSales > 0)
                ? ($totalUnitsSold / $totalGroupSales) * 100
                : 0.0;

            $minDateString = $groupRows
                ->pluck('min_date')
                ->filter()
                ->min();

            // Consulta única para la última venta/consumo registrado
            $lastSale = $this->fetchLastSale($product->id, $isIngredient);
            $lastSalePayload = null;
            if ($lastSale) {
                if ($isIngredient) {
                    $lastSalePayload = [
                        'date' => $lastSale->order_date,
                        'price' => $canViewPrice ? 0.0 : null,
                        'quantity' => (float) $lastSale->quantity,
                        'currency' => $defaultCurrency,
                        'is_unit_price' => false,
                    ];
                } else {
                    $hasUnitPriceUsd = (float) ($lastSale->unit_price_usd ?? 0) > 0;
                    $resolvedPrice = $hasUnitPriceUsd
                        ? round((float) $lastSale->unit_price_usd, 4)
                        : ($lastSale->resolved_unit_price !== null ? round((float) $lastSale->resolved_unit_price, 4) : null);
                    $resolvedCurrency = $hasUnitPriceUsd
                        ? 'USD'
                        : ($lastSale->currency ?? $defaultCurrency);

                    $lastSalePayload = [
                        'date' => $lastSale->order_date,
                        'price' => $canViewPrice ? $resolvedPrice : null,
                        'quantity' => (float) $lastSale->quantity,
                        'currency' => $resolvedCurrency,
                        'is_unit_price' => $resolvedPrice !== null,
                    ];
                }
            }

            // Tendencia histórica consolidada en una sola consulta mensual
            $chartData = $this->buildHistoricalGroupTrend(
                $product,
                $groupId,
                $isIngredient,
                $groupRows,
                $mainRow,
                $minDateString
            );

            $response = [
                'total_units_sold' => $totalUnitsSold,
                'sales_last_30d' => round($salesLast30d, 2),
                'sales_last_90d' => round($salesLast90d, 2),
                'last_sale' => $lastSalePayload,
                'monthly_average' => round($monthlyAverage, 2),
                'market_share' => round($marketShare, 2),
                'trend_chart' => $chartData,
                'is_ingredient' => $isIngredient,
            ];

            // Solo en vertical restaurante se consultan los platos/sub-recetas para no sumar queries en farmacia
            if ($isRestaurant) {
                $response['used_in_dishes'] = $this->fetchUsedInDishes($product);
            }

            // Desglose de venta fraccionada cuando el producto permite venta por fracción/blíster
            if ((bool) $product->allow_fractional_sale && !$isIngredient) {
                $response['fractional_breakdown'] = $this->fetchFractionalBreakdown($product);
            }

            return $response;
        });

        // Stock disponible en vivo y cálculo dinámico de días de cobertura (DOH) para evitar desincronización post-venta
        $availableStock = $this->fetchAvailableStock($product->id);
        $salesLast30d = (float) ($stats['sales_last_30d'] ?? 0);
        $daysOfInventory = null;
        $estimatedStockoutDate = null;
        if ($salesLast30d > 0) {
            $dailyRate = $salesLast30d / 30;
            $daysOfInventory = round($availableStock / $dailyRate, 1);
            $estimatedStockoutDate = now()->addDays((int) ceil($daysOfInventory))->format('Y-m-d');
        }

        $stats['available_stock'] = round($availableStock, 2);
        $stats['days_of_inventory'] = $daysOfInventory;
        $stats['estimated_stockout_date'] = $estimatedStockoutDate;

        return $stats;
    }

    /**
     * Obtiene bajo demanda el resumen regulatorio (psicotrópicos, crónicos y riesgo de lotes) para farmacia.
     *
     * @return array<string, mixed>
     */
    public function getProductRegulatorySummary(Product $product, bool $canViewCost = false): array
    {
        $tenantId = $this->getTenantId();
        $isPharmacy = $this->resolveBusinessType($tenantId) === 'pharmacy';

        if (!$isPharmacy) {
            return [
                'is_pharmacy' => false,
                'psychotropic' => null,
                'chronic_clients_count' => null,
                'lots_enrichment' => [],
                'total_capital_at_risk' => null,
            ];
        }

        $cacheKey = sprintf(
            'tenant:%s:product:%d:regulatory:%d',
            $tenantId,
            $product->id,
            $canViewCost ? 1 : 0
        );

        return Cache::remember($cacheKey, now()->addMinutes(3), function () use ($product, $canViewCost): array {
            $psychotropicData = null;
            if ((bool) $product->psychotropic && $this->hasTable('psychotropic_controls')) {
                $balanceRow = DB::table('psychotropic_controls')
                    ->where('product_id', $product->id)
                    ->select([
                        DB::raw("COALESCE(SUM(CASE WHEN movement_type = 'purchase' THEN ABS(quantity) ELSE 0 END), 0) as total_in"),
                        DB::raw("COALESCE(SUM(CASE WHEN movement_type = 'sale' THEN ABS(quantity) ELSE 0 END), 0) as total_out"),
                    ])
                    ->first();

                $balance = (int) ($balanceRow->total_in ?? 0) - (int) ($balanceRow->total_out ?? 0);

                $movements = DB::table('psychotropic_controls')
                    ->leftJoin('suppliers', 'psychotropic_controls.supplier_id', '=', 'suppliers.id')
                    ->leftJoin('users', 'psychotropic_controls.user_id', '=', 'users.id')
                    ->where('psychotropic_controls.product_id', $product->id)
                    ->select([
                        'psychotropic_controls.id',
                        'psychotropic_controls.movement_date',
                        'psychotropic_controls.movement_type',
                        'psychotropic_controls.quantity',
                        'psychotropic_controls.order_id',
                        'psychotropic_controls.invoice_id',
                        'suppliers.name as supplier_name',
                        'users.name as user_name',
                    ])
                    ->orderByDesc('psychotropic_controls.movement_date')
                    ->orderByDesc('psychotropic_controls.id')
                    ->limit(5)
                    ->get()
                    ->map(fn (object $row): array => [
                        'id' => (int) $row->id,
                        'movement_date' => $row->movement_date,
                        'movement_type' => (string) $row->movement_type,
                        'quantity' => (int) $row->quantity,
                        'order_id' => $row->order_id !== null ? (int) $row->order_id : null,
                        'invoice_id' => $row->invoice_id !== null ? (int) $row->invoice_id : null,
                        'supplier_name' => $row->supplier_name,
                        'user_name' => $row->user_name,
                    ])
                    ->values()
                    ->all();

                $psychotropicData = [
                    'balance' => $balance,
                    'movements' => $movements,
                    'book_url' => '/inventory/psychotropics',
                ];
            }

            $chronicClientsCount = null;
            if ((bool) $product->is_chronic) {
                $chronicClientsCount = (int) DB::table('orders')
                    ->join('order_details', 'order_details.order_id', '=', 'orders.id')
                    ->join('clients', 'clients.id', '=', 'orders.client_id')
                    ->where('order_details.product_id', $product->id)
                    ->where('orders.status', 'Completed')
                    ->whereNotNull('orders.client_id')
                    ->whereNull('clients.deleted_at')
                    ->distinct()
                    ->count('orders.client_id');
            }

            $lotsEnrichment = [];
            $totalCapitalAtRisk = $canViewCost ? 0.0 : null;
            $riskCutoffDate = now()->addDays(self::LOT_RISK_WINDOW_DAYS)->toDateString();

            if ($this->hasTable('product_lots')) {
                $lots = DB::table('product_lots')
                    ->where('product_id', $product->id)
                    ->where('quantity', '>', 0)
                    ->select([
                        'id',
                        'lot_number',
                        'expiration_date',
                        'location',
                        'status',
                        'quantity',
                        'unit_cost',
                    ])
                    ->get();

                $activeOffersByLot = [];
                if (
                    $lots->isNotEmpty()
                    && $this->hasTable('expiration_offers')
                    && $this->hasTable('expiration_offer_product_lot')
                ) {
                    $lotIds = $lots->pluck('id')->all();
                    $offerRows = DB::table('expiration_offer_product_lot')
                        ->join('expiration_offers', 'expiration_offers.id', '=', 'expiration_offer_product_lot.expiration_offer_id')
                        ->whereIn('expiration_offer_product_lot.product_lot_id', $lotIds)
                        ->where('expiration_offers.is_active', true)
                        ->select([
                            'expiration_offer_product_lot.product_lot_id',
                            'expiration_offers.id as offer_id',
                            'expiration_offers.discount_percentage',
                            'expiration_offers.months_to_expiration',
                        ])
                        ->get();

                    foreach ($offerRows as $offerRow) {
                        $activeOffersByLot[(int) $offerRow->product_lot_id] = [
                            'offer_id' => (int) $offerRow->offer_id,
                            'discount_percentage' => (float) $offerRow->discount_percentage,
                            'months_to_expiration' => (int) $offerRow->months_to_expiration,
                        ];
                    }
                }

                foreach ($lots as $lot) {
                    $offer = $activeOffersByLot[(int) $lot->id] ?? null;
                    $status = (string) ($lot->status ?? 'available');
                    $expirationDate = $lot->expiration_date ? substr((string) $lot->expiration_date, 0, 10) : null;
                    $isAtRisk = $status !== 'available'
                        || ($expirationDate !== null && $expirationDate <= $riskCutoffDate);

                    $unitCost = $canViewCost
                        ? (float) ($lot->unit_cost ?? $product->unit_cost ?? 0)
                        : null;
                    $lotValue = $canViewCost
                        ? round((float) $lot->quantity * $unitCost, 2)
                        : null;
                    $capitalAtRisk = $canViewCost
                        ? ($isAtRisk ? $lotValue : 0.0)
                        : null;

                    if ($canViewCost && $isAtRisk && $lotValue !== null) {
                        $totalCapitalAtRisk += $lotValue;
                    }

                    $lotsEnrichment[] = [
                        'lot_id' => (int) $lot->id,
                        'lot_number' => (string) $lot->lot_number,
                        'expiration_date' => $expirationDate,
                        'location' => $lot->location,
                        'status' => $status,
                        'is_at_risk' => $isAtRisk,
                        'has_active_offer' => $offer !== null,
                        'offer_discount_percentage' => $offer['discount_percentage'] ?? null,
                        'unit_cost' => $unitCost,
                        'lot_value' => $lotValue,
                        'capital_at_risk' => $capitalAtRisk,
                    ];
                }
            }

            return [
                'is_pharmacy' => true,
                'psychotropic' => $psychotropicData,
                'chronic_clients_count' => $chronicClientsCount,
                'lots_enrichment' => $lotsEnrichment,
                'total_capital_at_risk' => $canViewCost && $totalCapitalAtRisk !== null
                    ? round($totalCapitalAtRisk, 2)
                    : null,
            ];
        });
    }

    /**
     * Obtiene la configuración general cacheada del tenant activo.
     */
    private function getGeneralSettings(string $tenantId): ?object
    {
        return Cache::remember(
            "tenant:{$tenantId}:general_settings:stats",
            now()->addMinutes(10),
            static fn () => GeneralSetting::query()
                ->select(['business_type', 'default_currency'])
                ->first()
        );
    }

    /**
     * Resuelve el tipo de negocio del tenant, tratando null o cadena vacía como pharmacy.
     */
    private function resolveBusinessType(string $tenantId): string
    {
        $raw = $this->getGeneralSettings($tenantId)?->business_type;
        $normalized = is_string($raw) ? trim($raw) : '';

        return $normalized !== '' ? $normalized : 'pharmacy';
    }

    /**
     * Verifica con caché en memoria por conexión y tenant si una tabla existe.
     */
    private function hasTable(string $table): bool
    {
        $key = $this->getSchemaCachePrefix() . ':table:' . $table;

        return self::$tableExistsCache[$key] ??= Schema::hasTable($table);
    }

    /**
     * Verifica con caché en memoria por conexión y tenant si una columna existe.
     */
    private function hasColumn(string $table, string $column): bool
    {
        $key = $this->getSchemaCachePrefix() . ':col:' . $table . '.' . $column;

        return self::$columnExistsCache[$key] ??= Schema::hasColumn($table, $column);
    }

    /**
     * Construye el prefijo de conexión y tenant para aislar la caché de esquema en memoria.
     */
    private function getSchemaCachePrefix(): string
    {
        return DB::getDefaultConnection() . ':' . $this->getTenantId();
    }

    /**
     * Obtiene el identificador del tenant activo para aislar claves de caché.
     */
    private function getTenantId(): string
    {
        if (function_exists('tenancy') && tenancy()->initialized && tenancy()->tenant) {
            return (string) tenancy()->tenant->id;
        }

        return 'central';
    }

    /**
     * Obtiene el stock disponible sumando únicamente lotes con estado available.
     */
    private function fetchAvailableStock(int $productId): float
    {
        try {
            $sum = DB::table('product_lots')
                ->where('product_id', $productId)
                ->where('status', 'available')
                ->sum('quantity');

            return max(0.0, (float) $sum);
        } catch (\Throwable) {
            $sum = DB::table('product_lots')
                ->where('product_id', $productId)
                ->sum('quantity');

            return max(0.0, (float) $sum);
        }
    }

    /**
     * Obtiene en una sola consulta agregada las métricas del producto y de su grupo.
     */
    private function fetchGroupSummaryRows(
        int $productId,
        ?int $groupId,
        bool $isIngredient,
        string $oneYearAgo,
        string $thirtyDaysAgo,
        string $ninetyDaysAgo
    ): Collection {
        $query = DB::table('products')
            ->leftJoin('laboratories', 'products.laboratory_id', '=', 'laboratories.id')
            ->whereNull('products.deleted_at')
            ->where('products.is_pending_approval', false);

        if ($groupId !== null) {
            $query->where('products.group_id', $groupId);
        } else {
            $query->where('products.id', $productId);
        }

        if ($isIngredient) {
            $query->leftJoin('inventory_movements', 'products.id', '=', 'inventory_movements.product_id')
                ->select([
                    'products.id',
                    'products.name',
                    'laboratories.name as lab_name',
                    DB::raw("COALESCE(SUM(CASE WHEN inventory_movements.movement_type = 'sale' AND inventory_movements.quantity < 0 THEN ABS(inventory_movements.quantity) ELSE 0 END), 0) as total"),
                    DB::raw("COALESCE(SUM(CASE WHEN inventory_movements.movement_type = 'sale' AND inventory_movements.quantity < 0 AND inventory_movements.movement_date >= ? THEN ABS(inventory_movements.quantity) ELSE 0 END), 0) as total_last_year"),
                    DB::raw("COALESCE(SUM(CASE WHEN inventory_movements.movement_type = 'sale' AND inventory_movements.quantity < 0 AND inventory_movements.movement_date >= ? THEN ABS(inventory_movements.quantity) ELSE 0 END), 0) as total_last_30d"),
                    DB::raw("COALESCE(SUM(CASE WHEN inventory_movements.movement_type = 'sale' AND inventory_movements.quantity < 0 AND inventory_movements.movement_date >= ? THEN ABS(inventory_movements.quantity) ELSE 0 END), 0) as total_last_90d"),
                    DB::raw("MIN(CASE WHEN inventory_movements.movement_type = 'sale' AND inventory_movements.quantity < 0 THEN inventory_movements.movement_date ELSE NULL END) as min_date"),
                ])
                ->addBinding([$oneYearAgo, $thirtyDaysAgo, $ninetyDaysAgo], 'select');
        } else {
            $query->leftJoin('order_details', 'products.id', '=', 'order_details.product_id')
                ->leftJoin('orders', 'order_details.order_id', '=', 'orders.id')
                ->select([
                    'products.id',
                    'products.name',
                    'laboratories.name as lab_name',
                    DB::raw("COALESCE(SUM(CASE WHEN orders.status = 'Completed' THEN order_details.quantity ELSE 0 END), 0) as total"),
                    DB::raw("COALESCE(SUM(CASE WHEN orders.status = 'Completed' AND orders.order_date >= ? THEN order_details.quantity ELSE 0 END), 0) as total_last_year"),
                    DB::raw("COALESCE(SUM(CASE WHEN orders.status = 'Completed' AND orders.order_date >= ? THEN order_details.quantity ELSE 0 END), 0) as total_last_30d"),
                    DB::raw("COALESCE(SUM(CASE WHEN orders.status = 'Completed' AND orders.order_date >= ? THEN order_details.quantity ELSE 0 END), 0) as total_last_90d"),
                    DB::raw("MIN(CASE WHEN orders.status = 'Completed' THEN orders.order_date ELSE NULL END) as min_date"),
                ])
                ->addBinding([$oneYearAgo, $thirtyDaysAgo, $ninetyDaysAgo], 'select');
        }

        return $query
            ->groupBy('products.id', 'products.name', 'laboratories.name')
            ->orderBy('total', 'desc')
            ->get();
    }

    /**
     * Obtiene el último movimiento de venta o consumo del producto.
     */
    private function fetchLastSale(int $productId, bool $isIngredient): ?object
    {
        if ($isIngredient) {
            return DB::table('inventory_movements')
                ->where('product_id', $productId)
                ->where('movement_type', 'sale')
                ->where('quantity', '<', 0)
                ->select('movement_date as order_date', DB::raw('0 as price'), DB::raw('ABS(quantity) as quantity'))
                ->orderBy('movement_date', 'desc')
                ->first();
        }

        return DB::table('order_details')
            ->join('orders', 'order_details.order_id', '=', 'orders.id')
            ->where('order_details.product_id', $productId)
            ->where('orders.status', 'Completed')
            ->select([
                'orders.order_date',
                'order_details.unit_price_usd',
                'order_details.price',
                'order_details.quantity',
                'orders.currency',
                DB::raw('CASE WHEN COALESCE(order_details.unit_price_usd, 0) > 0 THEN order_details.unit_price_usd ELSE (order_details.price / NULLIF(order_details.quantity, 0)) END as resolved_unit_price'),
            ])
            ->orderBy('orders.order_date', 'desc')
            ->first();
    }

    /**
     * Construye la tendencia histórica del producto y su competencia en una sola consulta mensual.
     */
    private function buildHistoricalGroupTrend(
        Product $product,
        ?int $groupId,
        bool $isIngredient,
        Collection $groupRows,
        ?object $mainRow,
        ?string $minDateString
    ): array {
        $startDate = $minDateString
            ? Carbon::parse($minDateString)->startOfMonth()
            : now()->subMonths(6)->startOfMonth();
        $endDate = now()->startOfMonth();

        // Generar periodos mensuales (máximo 24) en español
        $periods = [];
        $current = (clone $startDate)->locale('es');
        while ($current <= $endDate) {
            $periods[] = [
                'month' => $current->month,
                'year' => $current->year,
                'ym' => $current->format('Y-m'),
                'label' => $current->translatedFormat('M y'),
            ];
            $current->addMonth();
        }

        if (count($periods) > 24) {
            $periods = array_slice($periods, -24);
        }

        $labels = array_column($periods, 'label');
        $monthlyByProduct = $this->fetchMonthlyAggregates($product->id, $groupId, $periods, $isIngredient);

        // 1. Serie del Producto Principal
        if ($mainRow) {
            $mainName = $mainRow->lab_name ? "{$mainRow->name} ({$mainRow->lab_name})" : $mainRow->name;
        } else {
            $product->loadMissing('laboratory');
            $mainName = $product->laboratory ? "{$product->name} ({$product->laboratory->name})" : $product->name;
        }

        $series = [
            [
                'id' => (int) $product->id,
                'name' => $mainName,
                'data' => $this->mapPeriodsForProducts([$product->id], $periods, $monthlyByProduct),
                'is_main' => true,
                'monthly_average' => $this->calculateMonthlyAverage(
                    (float) ($mainRow->total_last_year ?? 0),
                    $mainRow?->min_date
                ),
            ],
        ];

        // 2. Competidores y "Otros Competidores" cuando pertenece a un grupo
        if ($groupId !== null) {
            $competitors = $groupRows
                ->filter(fn (object $row): bool => (int) $row->id !== (int) $product->id && (float) $row->total > 0)
                ->take(5)
                ->values();

            foreach ($competitors as $competitor) {
                $compName = $competitor->lab_name
                    ? "{$competitor->name} ({$competitor->lab_name})"
                    : $competitor->name;

                $series[] = [
                    'id' => (int) $competitor->id,
                    'name' => $compName,
                    'data' => $this->mapPeriodsForProducts([(int) $competitor->id], $periods, $monthlyByProduct),
                    'is_main' => false,
                    'monthly_average' => $this->calculateMonthlyAverage(
                        (float) ($competitor->total_last_year ?? 0),
                        $competitor->min_date ?? null
                    ),
                ];
            }

            $excludedIds = array_merge([$product->id], $competitors->pluck('id')->map(fn ($id) => (int) $id)->all());
            $otherRows = $groupRows
                ->filter(fn (object $row): bool => (float) $row->total > 0 && !in_array((int) $row->id, $excludedIds, true))
                ->values();
            $otherProductIds = $otherRows
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if (!empty($otherProductIds)) {
                $otherTotalLastYear = (float) $otherRows->sum('total_last_year');
                $otherMinDate = $otherRows->pluck('min_date')->filter()->min();

                $series[] = [
                    'name' => 'Otros Competidores',
                    'data' => $this->mapPeriodsForProducts($otherProductIds, $periods, $monthlyByProduct),
                    'is_main' => false,
                    'monthly_average' => $this->calculateMonthlyAverage(
                        $otherTotalLastYear,
                        is_string($otherMinDate) ? $otherMinDate : null
                    ),
                ];
            }
        }

        return [
            'labels' => $labels,
            'series' => $series,
        ];
    }

    /**
     * Calcula el promedio mensual sobre meses activos desde la primera venta (tope de 12 meses).
     */
    private function calculateMonthlyAverage(float $totalLastYear, ?string $minDate): float
    {
        $activeMonths = 1;
        if ($minDate) {
            $firstSaleMonth = Carbon::parse($minDate)->startOfMonth();
            $currentMonth = now()->startOfMonth();
            $activeMonths = max(1, min(12, (int) $firstSaleMonth->diffInMonths($currentMonth) + 1));
        }

        return round($totalLastYear / $activeMonths, 2);
    }

    /**
     * Obtiene los totales mensuales agrupados por producto y mes (YYYY-MM) compatible con MySQL y SQLite.
     *
     * @return array<int, array<string, float>>
     */
    private function fetchMonthlyAggregates(int $productId, ?int $groupId, array $periods, bool $isIngredient): array
    {
        if (empty($periods)) {
            return [];
        }

        $firstPeriod = $periods[0];
        $lastPeriod = $periods[count($periods) - 1];
        $rangeStart = Carbon::createFromDate($firstPeriod['year'], $firstPeriod['month'], 1)->startOfMonth()->toDateTimeString();
        $rangeEnd = Carbon::createFromDate($lastPeriod['year'], $lastPeriod['month'], 1)->endOfMonth()->toDateTimeString();

        if ($isIngredient) {
            $query = DB::table('inventory_movements')
                ->join('products', 'inventory_movements.product_id', '=', 'products.id')
                ->whereNull('products.deleted_at')
                ->where('products.is_pending_approval', false)
                ->where('inventory_movements.movement_type', 'sale')
                ->where('inventory_movements.quantity', '<', 0)
                ->whereBetween('inventory_movements.movement_date', [$rangeStart, $rangeEnd])
                ->select([
                    'inventory_movements.product_id',
                    DB::raw('SUBSTR(inventory_movements.movement_date, 1, 7) as ym'),
                    DB::raw('SUM(ABS(inventory_movements.quantity)) as total'),
                ])
                ->groupBy('inventory_movements.product_id', DB::raw('SUBSTR(inventory_movements.movement_date, 1, 7)'));

            if ($groupId !== null) {
                $query->where('products.group_id', $groupId);
            } else {
                $query->where('inventory_movements.product_id', $productId);
            }
        } else {
            $query = DB::table('order_details')
                ->join('orders', 'order_details.order_id', '=', 'orders.id')
                ->join('products', 'order_details.product_id', '=', 'products.id')
                ->whereNull('products.deleted_at')
                ->where('products.is_pending_approval', false)
                ->where('orders.status', 'Completed')
                ->whereBetween('orders.order_date', [$rangeStart, $rangeEnd])
                ->select([
                    'order_details.product_id',
                    DB::raw('SUBSTR(orders.order_date, 1, 7) as ym'),
                    DB::raw('SUM(order_details.quantity) as total'),
                ])
                ->groupBy('order_details.product_id', DB::raw('SUBSTR(orders.order_date, 1, 7)'));

            if ($groupId !== null) {
                $query->where('products.group_id', $groupId);
            } else {
                $query->where('order_details.product_id', $productId);
            }
        }

        $rows = $query->get();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row->product_id][(string) $row->ym] = (float) $row->total;
        }

        return $grouped;
    }

    /**
     * Mapea los totales mensuales en memoria para uno o varios productos sin ejecutar consultas adicionales.
     *
     * @param  array<int, int>  $productIds
     * @param  array<int, array{month: int, year: int, ym: string, label: string}>  $periods
     * @param  array<int, array<string, float>>  $monthlyByProduct
     * @return array<int, float>
     */
    private function mapPeriodsForProducts(array $productIds, array $periods, array $monthlyByProduct): array
    {
        $data = [];
        foreach ($periods as $period) {
            $sum = 0.0;
            $ym = $period['ym'];
            foreach ($productIds as $pid) {
                $sum += $monthlyByProduct[$pid][$ym] ?? 0.0;
            }
            $data[] = $sum;
        }

        return $data;
    }

    /**
     * Obtiene en una sola consulta ligera los platos y sub-recetas donde participa el producto.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchUsedInDishes(Product $product): array
    {
        return DB::table('dish_ingredients')
            ->join('dishes', 'dish_ingredients.dish_id', '=', 'dishes.id')
            ->where('dish_ingredients.product_id', $product->id)
            ->select([
                'dishes.id as dish_id',
                'dishes.name as dish_name',
                'dish_ingredients.portion as quantity',
                'dishes.status',
                'dishes.suggested_price',
                'dishes.designated_price',
                'dishes.output_product_id',
            ])
            ->orderBy('dishes.name')
            ->get()
            ->map(function (object $row) use ($product): array {
                $status = (int) ($row->status ?? 1);
                $isSubRecipe = $status === 3 || !empty($row->output_product_id);
                $suggestedPrice = (float) ($row->suggested_price ?? 0);
                $designatedPrice = (float) ($row->designated_price ?? 0);
                $profitabilityAlert = $status === 2
                    || (!$isSubRecipe && $suggestedPrice > 0 && $designatedPrice < $suggestedPrice);

                return [
                    'dish_id' => (int) $row->dish_id,
                    'dish_name' => (string) $row->dish_name,
                    'quantity' => (float) $row->quantity,
                    'unit' => $product->unit_of_measure,
                    'unit_of_measure' => $product->unit_of_measure,
                    'is_sub_recipe' => $isSubRecipe,
                    'profitability_alert' => $profitabilityAlert,
                    'status' => $status,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Obtiene métricas de rentabilidad (30d/90d/total, descuentos) y comparativo de droguerías (solo farmacia).
     */
    public function getProfitabilityAndMarket(Product $product): array
    {
        $tenantId = $this->getTenantId();
        if ($this->resolveBusinessType($tenantId) !== 'pharmacy') {
            return [
                'enabled' => false,
                'profitability' => null,
                'market_comparison' => null,
            ];
        }

        $cacheKey = sprintf('tenant:%s:product:%d:profitability:v2', $tenantId, $product->id);

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($product): array {
            return [
                'enabled' => true,
                'profitability' => null,
                'market_comparison' => $this->fetchSupplierMarketComparison($product),
            ];
        });
    }

    /**
     * Calcula ingresos totales, utilidad bruta (total, 30d, 90d) y % de volumen vendido con descuento.
     *
     * @return array<string, float>
     */
    private function fetchProfitabilityMetrics(Product $product): array
    {
        $empty = [
            'total_revenue_usd' => 0.0,
            'total_gross_profit_usd' => 0.0,
            'total_margin_pct' => 0.0,
            'revenue_30d_usd' => 0.0,
            'gross_profit_30d_usd' => 0.0,
            'revenue_90d_usd' => 0.0,
            'gross_profit_90d_usd' => 0.0,
            'discount_volume_pct' => 0.0,
            'total_units_sold' => 0.0,
            'discounted_units_sold' => 0.0,
            'excluded_unpriced_units' => 0.0,
        ];

        if (!$this->hasTable('order_details') || !$this->hasTable('orders')) {
            return $empty;
        }

        $thirtyDaysAgo = now()->subDays(30)->toDateTimeString();
        $ninetyDaysAgo = now()->subDays(90)->toDateTimeString();
        $fallbackCost = max(0.0, (float) ($product->unit_cost ?? 0));
        $hasDiscountCol = $this->hasColumn('order_details', 'discount_percentage');

        $revenueExpr = "CASE WHEN COALESCE(order_details.unit_price_usd, 0) > 0 THEN (order_details.quantity * order_details.unit_price_usd) WHEN orders.currency = 'USD' THEN order_details.price ELSE 0 END";
        // Evitar mezcla de moneda cuando registros históricos guardaron order_details.unit_cost en COP/BS en vez de USD
        $unitPriceUsdExpr = "CASE WHEN COALESCE(order_details.unit_price_usd, 0) > 0 THEN order_details.unit_price_usd WHEN orders.currency = 'USD' AND order_details.quantity > 0 THEN (order_details.price / order_details.quantity) ELSE 0 END";
        $safeUnitCostExpr = "CASE WHEN COALESCE(order_details.unit_cost, 0) <= 0 THEN ? WHEN ({$unitPriceUsdExpr}) > 0 AND order_details.unit_cost > (({$unitPriceUsdExpr}) * 10) THEN ? ELSE order_details.unit_cost END";
        $costExpr = "CASE WHEN COALESCE(order_details.unit_price_usd, 0) > 0 OR orders.currency = 'USD' THEN (order_details.quantity * ({$safeUnitCostExpr})) ELSE 0 END";
        $profitExpr = "(({$revenueExpr}) - ({$costExpr}))";
        $discountExpr = $hasDiscountCol
            ? 'COALESCE(SUM(CASE WHEN COALESCE(order_details.discount_percentage, 0) > 0 THEN order_details.quantity ELSE 0 END), 0)'
            : '0';

        $row = DB::table('order_details')
            ->join('orders', 'order_details.order_id', '=', 'orders.id')
            ->where('order_details.product_id', $product->id)
            ->where('orders.status', 'Completed')
            ->select([
                DB::raw('COALESCE(SUM(order_details.quantity), 0) as total_units'),
                DB::raw("{$discountExpr} as discounted_units"),
                DB::raw("COALESCE(SUM(CASE WHEN COALESCE(order_details.unit_price_usd, 0) > 0 OR orders.currency = 'USD' THEN 0 ELSE order_details.quantity END), 0) as excluded_unpriced_units"),
                DB::raw("COALESCE(SUM({$revenueExpr}), 0) as total_revenue_usd"),
                DB::raw("COALESCE(SUM({$profitExpr}), 0) as total_profit_usd"),
                DB::raw("COALESCE(SUM(CASE WHEN orders.order_date >= ? THEN ({$revenueExpr}) ELSE 0 END), 0) as revenue_30d_usd"),
                DB::raw("COALESCE(SUM(CASE WHEN orders.order_date >= ? THEN ({$profitExpr}) ELSE 0 END), 0) as profit_30d_usd"),
                DB::raw("COALESCE(SUM(CASE WHEN orders.order_date >= ? THEN ({$revenueExpr}) ELSE 0 END), 0) as revenue_90d_usd"),
                DB::raw("COALESCE(SUM(CASE WHEN orders.order_date >= ? THEN ({$profitExpr}) ELSE 0 END), 0) as profit_90d_usd"),
            ])
            ->addBinding([
                $fallbackCost,
                $fallbackCost,
                $thirtyDaysAgo,
                $thirtyDaysAgo,
                $fallbackCost,
                $fallbackCost,
                $ninetyDaysAgo,
                $ninetyDaysAgo,
                $fallbackCost,
                $fallbackCost,
            ], 'select')
            ->first();

        if (!$row) {
            return $empty;
        }

        $totalUnits = (float) ($row->total_units ?? 0);
        $discountedUnits = (float) ($row->discounted_units ?? 0);
        $excludedUnpricedUnits = (float) ($row->excluded_unpriced_units ?? 0);
        $totalRevenue = (float) ($row->total_revenue_usd ?? 0);
        $totalProfit = (float) ($row->total_profit_usd ?? 0);

        $totalMarginPct = $totalRevenue > 0
            ? round(($totalProfit / $totalRevenue) * 100, 2)
            : 0.0;

        $discountVolumePct = $totalUnits > 0
            ? round(($discountedUnits / $totalUnits) * 100, 2)
            : 0.0;

        return [
            'total_revenue_usd' => round($totalRevenue, 2),
            'total_gross_profit_usd' => round($totalProfit, 2),
            'total_margin_pct' => $totalMarginPct,
            'revenue_30d_usd' => round((float) ($row->revenue_30d_usd ?? 0), 2),
            'gross_profit_30d_usd' => round((float) ($row->profit_30d_usd ?? 0), 2),
            'revenue_90d_usd' => round((float) ($row->revenue_90d_usd ?? 0), 2),
            'gross_profit_90d_usd' => round((float) ($row->profit_90d_usd ?? 0), 2),
            'discount_volume_pct' => $discountVolumePct,
            'total_units_sold' => round($totalUnits, 2),
            'discounted_units_sold' => round($discountedUnits, 2),
            'excluded_unpriced_units' => round($excludedUnpricedUnits, 2),
        ];
    }

    /**
     * Consulta product_suppliers y product_market_snapshots para comparar costos actuales contra droguerías.
     *
     * @return array<string, mixed>
     */
    private function fetchSupplierMarketComparison(Product $product): array
    {
        $currentUnitCost = round((float) ($product->unit_cost ?? 0), 4);
        $currentSalePrice = round((float) ($product->sale_price ?? 0), 4);
        $currentMarginPct = ($currentSalePrice > 0 && $currentUnitCost > 0)
            ? round((($currentSalePrice - $currentUnitCost) / $currentSalePrice) * 100, 2)
            : null;
        $barcode = trim((string) ($product->barcode ?? ''));

        $suppliers = [];
        $bestOffer = null;
        $bestAvailableOnly = false;
        $activeSuppliersCount = 0;

        if ($this->hasTable('product_suppliers') && $this->hasTable('suppliers')) {
            $cutoffDate = now()->subDays(60)->toDateString();

            $offers = DB::table('product_suppliers')
                ->join('suppliers', 'product_suppliers.supplier_id', '=', 'suppliers.id')
                ->whereNull('product_suppliers.deleted_at')
                ->where('product_suppliers.is_active', true)
                ->where('suppliers.is_active', true)
                ->where(function ($query) use ($cutoffDate): void {
                    $query->whereNull('product_suppliers.connection_date')
                        ->orWhere('product_suppliers.connection_date', '>=', $cutoffDate);
                })
                ->where(function ($query) use ($product, $barcode): void {
                    $query->where('product_suppliers.product_id', $product->id);
                    if ($barcode !== '') {
                        $query->orWhere('product_suppliers.barcode_match', $barcode);
                    }
                })
                ->select([
                    'product_suppliers.supplier_id',
                    'suppliers.name as supplier_name',
                    'product_suppliers.unit_cost_usd',
                    'product_suppliers.unit_cost_usd_with_discount',
                    'product_suppliers.quantity',
                    'product_suppliers.connection_date',
                ])
                ->get()
                ->map(function (object $offer) use ($currentUnitCost): ?array {
                    $base = (float) ($offer->unit_cost_usd ?? 0);
                    $disc = (float) ($offer->unit_cost_usd_with_discount ?? 0);
                    $hasDiscount = $disc > 0 && ($base <= 0 || $disc < $base);
                    $effective = $hasDiscount ? $disc : ($base > 0 ? $base : $disc);

                    if ($effective <= 0) {
                        return null;
                    }

                    $priceUsd = round($effective, 4);
                    $gapPct = $currentUnitCost > 0
                        ? round((($priceUsd - $currentUnitCost) / $currentUnitCost) * 100, 2)
                        : null;

                    return [
                        'supplier_id' => (int) $offer->supplier_id,
                        'supplier_name' => (string) $offer->supplier_name,
                        'price_usd' => $priceUsd,
                        'base_price_usd' => round($base > 0 ? $base : $effective, 4),
                        'discount_price_usd' => $hasDiscount ? round($disc, 4) : null,
                        'has_discount' => $hasDiscount,
                        'cost_gap_pct' => $gapPct,
                        'stock' => (int) ($offer->quantity ?? 0),
                        'connection_date' => $offer->connection_date ? substr((string) $offer->connection_date, 0, 10) : null,
                        'is_best' => false,
                    ];
                })
                ->filter()
                ->sortBy('price_usd')
                ->unique('supplier_id')
                ->values();

            $activeSuppliersCount = $offers->count();
            $inStockBest = $offers->first(fn (array $offer): bool => $offer['stock'] > 0);
            if ($inStockBest !== null) {
                $bestOffer = $inStockBest;
                $bestAvailableOnly = true;
            } else {
                $bestOffer = $offers->first();
            }

            $bestSupplierId = $bestOffer['supplier_id'] ?? null;
            $suppliers = $offers
                ->map(function (array $offer) use ($bestSupplierId): array {
                    $offer['is_best'] = $bestSupplierId !== null && $offer['supplier_id'] === $bestSupplierId;

                    return $offer;
                })
                ->all();
        }

        $snapshot = null;
        $marketHistory = [];
        $marketMinVariationPct = null;

        // Combinar snapshots históricos con precios actuales de droguería (sin descuentos por farmacia), máx. 6 meses
        $weeklyByKey = [];

        if ($barcode !== '' && $this->hasTable('product_market_snapshots')) {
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
                $weeklyByKey[(string) $row->week_key] = $row;
            }
        }

        if ($barcode !== '' && $this->hasTable('product_suppliers') && $this->hasTable('suppliers')) {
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
                    'week_key' => (string) $row->week_key,
                    'min_usd' => round((float) $row->min_usd, 4),
                    'avg_usd' => round((float) $row->avg_usd, 4),
                    'total_supplier_stock' => (int) $row->total_supplier_stock,
                    'suppliers_count' => (int) $row->suppliers_count,
                ])
                ->all();
        }

        $bestPriceUsd = $bestOffer['price_usd'] ?? ($snapshot ? round((float) $snapshot->min_usd, 4) : null);
        $costGapPct = ($currentUnitCost > 0 && $bestPriceUsd !== null && $bestPriceUsd > 0)
            ? round((($bestPriceUsd - $currentUnitCost) / $currentUnitCost) * 100, 2)
            : null;

        return [
            'current_unit_cost_usd' => $currentUnitCost,
            'current_sale_price_usd' => $currentSalePrice,
            'current_margin_pct' => $currentMarginPct,
            'best_supplier_price_usd' => $bestPriceUsd,
            'best_available_only' => $bestAvailableOnly,
            'suggested_supplier_id' => $bestOffer['supplier_id'] ?? null,
            'suggested_supplier_name' => $bestOffer['supplier_name'] ?? null,
            'suggested_supplier_stock' => $bestOffer['stock'] ?? null,
            'cost_gap_pct' => $costGapPct,
            'active_suppliers_count' => $activeSuppliersCount,
            'suppliers' => $suppliers,
            'market_min_usd' => $snapshot ? round((float) $snapshot->min_usd, 4) : null,
            'market_avg_usd' => $snapshot ? round((float) $snapshot->avg_usd, 4) : null,
            'market_total_stock' => $snapshot ? (int) $snapshot->total_supplier_stock : null,
            'market_suppliers_count' => $snapshot ? (int) $snapshot->suppliers_count : null,
            'market_week_key' => $snapshot ? (string) $snapshot->week_key : null,
            'market_min_variation_pct' => $marketMinVariationPct,
            'market_history' => $marketHistory,
        ];
    }

    /**
     * Obtiene el desglose de ventas en cajas completas vs. fracciones/blísteres y su participación porcentual.
     *
     * @return array<string, mixed>
     */
    private function fetchFractionalBreakdown(Product $product): array
    {
        if (
            !$this->hasColumn('order_details', 'is_fractional')
            || !$this->hasColumn('order_details', 'fractions_sold')
            || !$this->hasColumn('order_details', 'box_equivalent_qty')
        ) {
            return [
                'boxes_sold' => 0.0,
                'fractions_sold' => 0,
                'fractional_box_equivalent' => 0.0,
                'total_box_equivalent' => 0.0,
                'boxes_share_pct' => 0.0,
                'fractions_share_pct' => 0.0,
                'fraction_unit_name' => $product->fraction_unit_name ?: 'Fracción',
                'fractions_per_box' => $product->fractions_per_box !== null ? (int) $product->fractions_per_box : null,
            ];
        }

        $row = DB::table('order_details')
            ->join('orders', 'order_details.order_id', '=', 'orders.id')
            ->where('order_details.product_id', $product->id)
            ->where('orders.status', 'Completed')
            ->select([
                DB::raw('COALESCE(SUM(CASE WHEN COALESCE(order_details.is_fractional, 0) = 0 THEN order_details.quantity ELSE 0 END), 0) as boxes_sold'),
                DB::raw('COALESCE(SUM(CASE WHEN order_details.is_fractional = 1 THEN COALESCE(order_details.fractions_sold, 0) ELSE 0 END), 0) as fractions_sold'),
                DB::raw('COALESCE(SUM(CASE WHEN order_details.is_fractional = 1 THEN COALESCE(order_details.box_equivalent_qty, order_details.quantity) ELSE 0 END), 0) as fractional_box_equivalent'),
            ])
            ->first();

        $boxesSold = round((float) ($row->boxes_sold ?? 0), 4);
        $fractionsSold = (int) ($row->fractions_sold ?? 0);
        $fractionalBoxEquivalent = round((float) ($row->fractional_box_equivalent ?? 0), 4);
        $totalBoxEquivalent = round($boxesSold + $fractionalBoxEquivalent, 4);

        $boxesSharePct = $totalBoxEquivalent > 0
            ? round(($boxesSold / $totalBoxEquivalent) * 100, 2)
            : 0.0;
        $fractionsSharePct = $totalBoxEquivalent > 0
            ? round(100 - $boxesSharePct, 2)
            : 0.0;

        return [
            'boxes_sold' => $boxesSold,
            'fractions_sold' => $fractionsSold,
            'fractional_box_equivalent' => $fractionalBoxEquivalent,
            'total_box_equivalent' => $totalBoxEquivalent,
            'boxes_share_pct' => $boxesSharePct,
            'fractions_share_pct' => $fractionsSharePct,
            'fraction_unit_name' => $product->fraction_unit_name ?: 'Fracción',
            'fractions_per_box' => $product->fractions_per_box !== null ? (int) $product->fractions_per_box : null,
        ];
    }
}
