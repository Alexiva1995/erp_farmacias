<?php

declare(strict_types=1);

namespace App\Services\Products;

use App\Models\GeneralSetting;
use App\Models\Product;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProductStatsService
{
    /**
     * Obtiene las estadísticas de ventas de un producto con visión competitiva.
     */
    public function getProductSalesStats(Product $product): array
    {
        // Una sola consulta para configuración general (tipo de negocio y moneda)
        $settings = GeneralSetting::query()
            ->select(['business_type', 'default_currency'])
            ->first();

        $isRestaurant = $settings?->business_type === 'restaurant';
        $defaultCurrency = $settings?->default_currency ?? 'COP';
        $isIngredient = (bool) $product->no_pvp;
        $groupId = $product->group_id ? (int) $product->group_id : null;
        $oneYearAgo = now()->subYear()->toDateTimeString();

        // Consulta agregada única para totales del producto, del grupo, año móvil, fecha mínima y competidores
        $groupRows = $this->fetchGroupSummaryRows($product->id, $groupId, $isIngredient, $oneYearAgo);

        $mainRow = $groupRows->firstWhere('id', $product->id);
        $totalUnitsSold = (float) ($mainRow->total ?? 0);
        $totalSoldLastYear = (float) ($mainRow->total_last_year ?? 0);
        $totalGroupSales = $groupId ? (float) $groupRows->sum('total') : 0.0;

        $monthlyAverage = $totalSoldLastYear / 12;
        $marketShare = ($groupId && $totalGroupSales > 0)
            ? ($totalUnitsSold / $totalGroupSales) * 100
            : 0.0;

        $minDateString = $groupRows
            ->pluck('min_date')
            ->filter()
            ->min();

        // Consulta única para la última venta/consumo registrado
        $lastSale = $this->fetchLastSale($product->id, $isIngredient);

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
            'last_sale' => $lastSale ? [
                'date' => $lastSale->order_date,
                'price' => (float) $lastSale->price,
                'quantity' => (float) $lastSale->quantity,
                'currency' => $lastSale->currency ?? $defaultCurrency,
            ] : null,
            'monthly_average' => round($monthlyAverage, 2),
            'market_share' => round($marketShare, 2),
            'trend_chart' => $chartData,
            'is_ingredient' => $isIngredient,
        ];

        // Solo en vertical restaurante se consultan los platos/sub-recetas para no sumar queries en farmacia
        if ($isRestaurant) {
            $response['used_in_dishes'] = $this->fetchUsedInDishes($product);
        }

        return $response;
    }

    /**
     * Obtiene en una sola consulta agregada las métricas del producto y de su grupo.
     */
    private function fetchGroupSummaryRows(int $productId, ?int $groupId, bool $isIngredient, string $oneYearAgo): Collection
    {
        $query = DB::table('products')
            ->leftJoin('laboratories', 'products.laboratory_id', '=', 'laboratories.id');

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
                    DB::raw("MIN(CASE WHEN inventory_movements.movement_type = 'sale' AND inventory_movements.quantity < 0 THEN inventory_movements.movement_date ELSE NULL END) as min_date"),
                ])
                ->addBinding($oneYearAgo, 'select');
        } else {
            $query->leftJoin('order_details', 'products.id', '=', 'order_details.product_id')
                ->leftJoin('orders', 'order_details.order_id', '=', 'orders.id')
                ->select([
                    'products.id',
                    'products.name',
                    'laboratories.name as lab_name',
                    DB::raw("COALESCE(SUM(CASE WHEN orders.status = 'Completed' THEN order_details.quantity ELSE 0 END), 0) as total"),
                    DB::raw("COALESCE(SUM(CASE WHEN orders.status = 'Completed' AND orders.order_date >= ? THEN order_details.quantity ELSE 0 END), 0) as total_last_year"),
                    DB::raw("MIN(CASE WHEN orders.status = 'Completed' THEN orders.order_date ELSE NULL END) as min_date"),
                ])
                ->addBinding($oneYearAgo, 'select');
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
            ->select('orders.order_date', 'order_details.price', 'order_details.quantity', 'orders.currency')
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

        // Generar periodos mensuales (máximo 24)
        $periods = [];
        $current = clone $startDate;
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
                'name' => $mainName,
                'data' => $this->mapPeriodsForProducts([$product->id], $periods, $monthlyByProduct),
                'is_main' => true,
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
                    'name' => $compName,
                    'data' => $this->mapPeriodsForProducts([(int) $competitor->id], $periods, $monthlyByProduct),
                    'is_main' => false,
                ];
            }

            $excludedIds = array_merge([$product->id], $competitors->pluck('id')->map(fn ($id) => (int) $id)->all());
            $otherProductIds = $groupRows
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->reject(fn (int $id): bool => in_array($id, $excludedIds, true))
                ->values()
                ->all();

            if (!empty($otherProductIds)) {
                $series[] = [
                    'name' => 'Otros Competidores',
                    'data' => $this->mapPeriodsForProducts($otherProductIds, $periods, $monthlyByProduct),
                    'is_main' => false,
                ];
            }
        }

        return [
            'labels' => $labels,
            'series' => $series,
        ];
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
                $query->join('products', 'inventory_movements.product_id', '=', 'products.id')
                    ->where('products.group_id', $groupId);
            } else {
                $query->where('inventory_movements.product_id', $productId);
            }
        } else {
            $query = DB::table('order_details')
                ->join('orders', 'order_details.order_id', '=', 'orders.id')
                ->where('orders.status', 'Completed')
                ->whereBetween('orders.order_date', [$rangeStart, $rangeEnd])
                ->select([
                    'order_details.product_id',
                    DB::raw('SUBSTR(orders.order_date, 1, 7) as ym'),
                    DB::raw('SUM(order_details.quantity) as total'),
                ])
                ->groupBy('order_details.product_id', DB::raw('SUBSTR(orders.order_date, 1, 7)'));

            if ($groupId !== null) {
                $query->join('products', 'order_details.product_id', '=', 'products.id')
                    ->where('products.group_id', $groupId);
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
}
