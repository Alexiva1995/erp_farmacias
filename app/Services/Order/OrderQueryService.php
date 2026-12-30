<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Models\Order;
use App\Models\Product;
use App\Models\ExchangeRate;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Query\Builder as QueryBuilder;

class OrderQueryService
{
    public function getForeignOrdersCount(): int
    {
        return Order::where('orders.status', Order::COMPLETED)
            ->where('orders.currency', '!=', 'BS')
            ->count();
    }

    private function getBaseQuery($valor, ?string $startDate = null, ?string $endDate = null): Builder
    {
        $relations = ['client', 'seller', 'fiscalHistory', 'diningTable', 'cashClosing:id,status,daily_closure_id'];
        $query = Order::query()
            ->with($relations)
            ->withCount(['returns', 'psychotropicControls']);

        if ($valor === 'Completed') {
            $query->where('orders.status', $valor);
            // Si no hay rango de fechas, usar solo el día actual (comportamiento por defecto)
            if (empty($startDate) && empty($endDate)) {
                return $query->whereBetween('orders.order_date', [now()->startOfDay(), now()->endOfDay()]);
            }
            return $query;
        }

        if ($valor === 'open') {
            return $query->whereIn('orders.status', [Order::PENDING, Order::RESERVED]);
        }

        if ($valor === 'all') {
            return $query;
        }

        return $query->where('orders.status', $valor);
    }

    private function applyFilters(Builder $query, array $filters): Builder
    {
        if (!empty($filters['id'])) {
            $query->where('orders.id', $filters['id']);
        }

        if (!empty($filters['q'])) {
            $rawQ = trim((string) $filters['q']);
            $searchTerm = "%{$rawQ}%";

            $query->where(function ($subQuery) use ($searchTerm, $rawQ) {
                if (ctype_digit($rawQ)) {
                    $subQuery->orWhere('orders.id', (int) $rawQ);
                }

                // Búsqueda en cliente (identificación, nombre y apellido)
                $subQuery->orWhereHas('client', function ($clientQuery) use ($searchTerm) {
                    $clientQuery->where('identification', 'like', $searchTerm)
                        ->orWhere('name', 'like', $searchTerm)
                        ->orWhere('last_name', 'like', $searchTerm)
                        ->orWhereRaw("CONCAT(COALESCE(name, ''), ' ', COALESCE(last_name, '')) LIKE ?", [$searchTerm]);
                });

                // Búsqueda en vendedor / mesero por username
                $subQuery->orWhereHas('seller', function ($sellerQuery) use ($searchTerm) {
                    $sellerQuery->where('username', 'like', $searchTerm);
                });

                // Búsqueda por número de factura fiscal
                $subQuery->orWhereHas('fiscalHistory', function ($fiscalQuery) use ($searchTerm) {
                    $fiscalQuery->where('invoice_number', 'like', $searchTerm);
                });

                // Búsqueda por nombre de mesa (restaurante)
                $subQuery->orWhereHas('diningTable', function ($tableQuery) use ($searchTerm) {
                    $tableQuery->where('name', 'like', $searchTerm);
                });
            });
        }

        if (!empty($filters['currency'])) {
            $query->where('orders.currency', $filters['currency']);
        }

        if (!empty($filters['state']) && $filters['state'] !== 'all') {
            if ($filters['state'] === 'open') {
                $query->whereIn('orders.status', [Order::PENDING, Order::RESERVED]);
            } else {
                $query->where('orders.status', $filters['state']);
            }
        }

        if (!empty($filters['seller_id'])) {
            $query->where('orders.seller_id', $filters['seller_id']);
        }

        if (!empty($filters['dining_table_id'])) {
            $query->where('orders.dining_table_id', $filters['dining_table_id']);
        }

        if (!empty($filters['has_fiscal'])) {
            if ($filters['has_fiscal'] === 'yes') {
                $query->whereHas('fiscalHistory', function ($q) {
                    $q->whereNotNull('invoice_number')->where('invoice_number', '!=', '');
                });
            } elseif ($filters['has_fiscal'] === 'pending') {
                $query->where(function ($q) {
                    $q->whereDoesntHave('fiscalHistory')
                        ->orWhereHas('fiscalHistory', function ($fh) {
                            $fh->whereNull('invoice_number')->orWhere('invoice_number', '');
                        });
                });
            }
        }

        if (!empty($filters['only_psychotropic'])) {
            $query->whereHas('psychotropicControls');
        }

        if (!empty($filters['discount_type'])) {
            $discountType = $filters['discount_type'];
            $query->whereHas('details', function ($q) use ($discountType) {
                $q->where('discount_type', $discountType);
            });
        }

        if (!empty($filters['payment_method'])) {
            $method = $filters['payment_method'];
            $query->where('orders.payment_methods', 'like', '%"method":"' . $method . '"%');
        }

        if (!empty($filters['start_date']) || !empty($filters['end_date'])) {
            $startDate = !empty($filters['start_date']) ? Carbon::parse($filters['start_date'])->startOfDay() : null;
            $endDate = !empty($filters['end_date']) ? Carbon::parse($filters['end_date'])->endOfDay() : null;

            if ($startDate && $endDate) {
                $query->whereBetween('orders.order_date', [$startDate, $endDate]);
            } elseif ($startDate) {
                $query->where('orders.order_date', '>=', $startDate);
            } elseif ($endDate) {
                $query->where('orders.order_date', '<=', $endDate);
            }
        }

        return $query;
    }

    public function getFilteredQuery(Request $request, $valor): Builder
    {
        $query = $this->getBaseQuery(
            $valor,
            $request->input('start_date'),
            $request->input('end_date')
        );
        $filters = [
            'id' => $request->input('id'),
            'q' => $request->input('q'),
            'currency' => $request->input('currency'),
            'start_date' => $request->input('start_date'),
            'end_date' => $request->input('end_date'),
            'state' => $request->input('state'),
            'seller_id' => $request->input('seller_id'),
            'has_fiscal' => $request->input('has_fiscal'),
            'only_psychotropic' => $request->boolean('only_psychotropic'),
            'discount_type' => $request->input('discount_type'),
            'dining_table_id' => $request->input('dining_table_id'),
            'payment_method' => $request->input('payment_method'),
        ];
        $this->applyFilters($query, $filters);
        $this->applyOrderSorting(
            $query,
            $request->input('sortBy'),
            $request->input('orderBy', 'desc')
        );
        return $query;
    }

    /**
     * Obtiene en una sola agregación los contadores de pestañas y KPIs del rango filtrado.
     *
     * @return array<string, mixed>
     */
    public function getOrdersSummary(Request $request): array
    {
        $baseQuery = Order::query();

        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');

        if (empty($startDate) && empty($endDate)) {
            $baseQuery->whereBetween('orders.order_date', [now()->startOfDay(), now()->endOfDay()]);
        }

        $filters = [
            'id' => $request->input('id'),
            'q' => $request->input('q'),
            'currency' => $request->input('currency'),
            'start_date' => $startDate,
            'end_date' => $endDate,
            'seller_id' => $request->input('seller_id'),
            'has_fiscal' => $request->input('has_fiscal'),
            'only_psychotropic' => $request->boolean('only_psychotropic'),
            'discount_type' => $request->input('discount_type'),
            'dining_table_id' => $request->input('dining_table_id'),
            'payment_method' => $request->input('payment_method'),
        ];

        $this->applyFilters($baseQuery, $filters);

        $statusRows = (clone $baseQuery)
            ->select('orders.status', DB::raw('COUNT(*) as total_count'))
            ->groupBy('orders.status')
            ->pluck('total_count', 'status');

        $completedCount = (int) ($statusRows[Order::COMPLETED] ?? 0);
        $cancelledCount = (int) ($statusRows[Order::CANCELLED] ?? 0);
        $abandonedCount = (int) ($statusRows[Order::ABANDONED] ?? 0);
        $openCount = (int) ($statusRows[Order::PENDING] ?? 0) + (int) ($statusRows[Order::RESERVED] ?? 0);
        $allCount = (int) $statusRows->sum();

        $completedQuery = (clone $baseQuery)->where('orders.status', Order::COMPLETED);

        $currencyTotals = (clone $completedQuery)
            ->select(
                DB::raw('UPPER(orders.currency) as curr'),
                DB::raw('SUM(orders.total_amount) as total_amount'),
                DB::raw('SUM(COALESCE(orders.total_amount_usd, 0)) as total_usd'),
                DB::raw('SUM(COALESCE(orders.service_charge_amount_usd, 0)) as total_service_usd'),
                DB::raw('COUNT(*) as orders_count')
            )
            ->groupBy(DB::raw('UPPER(orders.currency)'))
            ->get();

        $salesByCurrency = ['BS' => 0.0, 'USD' => 0.0, 'COP' => 0.0];
        $totalUsd = 0.0;
        $totalServiceUsd = 0.0;

        foreach ($currencyTotals as $row) {
            $curr = strtoupper((string) $row->curr);
            if (array_key_exists($curr, $salesByCurrency)) {
                $salesByCurrency[$curr] = round((float) $row->total_amount, 2);
            }
            $totalUsd += (float) $row->total_usd;
            $totalServiceUsd += (float) $row->total_service_usd;
        }

        $fiscalizedCount = (clone $completedQuery)
            ->whereHas('fiscalHistory', function ($q) {
                $q->whereNotNull('invoice_number')->where('invoice_number', '!=', '');
            })
            ->count();

        $quotationsQuery = \App\Models\Quotation::query();
        if (!empty($startDate)) {
            $quotationsQuery->where('created_at', '>=', Carbon::parse($startDate)->startOfDay());
        }
        if (!empty($endDate)) {
            $quotationsQuery->where('created_at', '<=', Carbon::parse($endDate)->endOfDay());
        }
        if (empty($startDate) && empty($endDate)) {
            $quotationsQuery->whereBetween('created_at', [now()->startOfDay(), now()->endOfDay()]);
        }
        if (!empty($filters['q'])) {
            $term = '%' . $filters['q'] . '%';
            $quotationsQuery->where(function ($q) use ($term) {
                $q->where('id', 'like', $term)
                    ->orWhereHas('client', fn ($c) => $c->where('name', 'like', $term)->orWhere('identification', 'like', $term))
                    ->orWhereHas('creator', fn ($u) => $u->where('username', 'like', $term));
            });
        }
        $quotationsCount = $quotationsQuery->count();

        return [
            'counts' => [
                'completed' => $completedCount,
                'all' => $allCount,
                'cancelled' => $cancelledCount,
                'abandoned' => $abandonedCount,
                'open' => $openCount,
                'quotations' => $quotationsCount,
            ],
            'kpis' => [
                'completed_count' => $completedCount,
                'fiscalized_count' => $fiscalizedCount,
                'pending_fiscal_count' => max(0, $completedCount - $fiscalizedCount),
                'sales_by_currency' => $salesByCurrency,
                'total_usd' => round($totalUsd, 2),
                'avg_ticket_usd' => $completedCount > 0 ? round($totalUsd / $completedCount, 2) : 0.0,
                'total_service_usd' => round($totalServiceUsd, 2),
            ],
        ];
    }

    private function applyOrderSorting(Builder $query, ?string $sortBy, string $orderBy): Builder
    {
        if (empty($sortBy)) {
            return $query->orderBy('orders.id', 'desc');
        }

        $sortDir = strtolower($orderBy) === 'asc' ? 'asc' : 'desc';

        $directColumns = [
            'id' => 'orders.id',
            'total_amount' => 'orders.total_amount',
            'currency' => 'orders.currency',
            'date' => 'orders.order_date',
            'status' => 'orders.status',
        ];

        if (isset($directColumns[$sortBy])) {
            return $query->orderBy($directColumns[$sortBy], $sortDir);
        }

        switch ($sortBy) {
            case 'identification':
                return $query->leftJoin('clients', 'orders.client_id', '=', 'clients.id')
                    ->orderBy('clients.identification', $sortDir)
                    ->select('orders.*');
            case 'client_full_name':
                return $query->leftJoin('clients', 'orders.client_id', '=', 'clients.id')
                    ->orderBy('clients.name', $sortDir)
                    ->orderBy('clients.last_name', $sortDir)
                    ->select('orders.*');
            case 'seller.username':
                return $query->leftJoin('users', 'orders.seller_id', '=', 'users.id')
                    ->orderBy('users.username', $sortDir)
                    ->select('orders.*');
            default:
                return $query->orderBy('orders.id', 'desc');
        }
    }


    private function getBaseQueryProduct(array $filters = []): QueryBuilder
    {
        $resourceService = app(\App\Services\Resources\ResourceService::class);
        $tasaBs = $resourceService->getExchangeRate('BS') ?: 1;
        $tasaCop = $resourceService->getExchangeRate('COP') ?: 1;

        $generalSettings = DB::table('general_settings')->first();
        $isRestaurant = $generalSettings && $generalSettings->business_type === 'restaurant';

        // Subconsulta agregada de lotes para stock, vencimiento y ubicaciones sin correlación por fila en SELECT
        $lotsAggregate = DB::table('product_lots')
            ->select(
                'product_id',
                DB::raw('SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END) as valid_stock_sum'),
                DB::raw('MIN(CASE WHEN quantity > 0 THEN expiration_date ELSE NULL END) as next_expiration'),
                DB::raw("GROUP_CONCAT(DISTINCT NULLIF(TRIM(location), '') ORDER BY location SEPARATOR ', ') as lot_locations_str")
            )
            ->groupBy('product_id');

        // Subconsulta agregada para ofertas individuales activas
        $indOffersAggregate = DB::table('individual_offers')
            ->select('product_id', DB::raw('MAX(discount_percent) as max_discount'))
            ->where('start_date', '<=', DB::raw('CURDATE()'))
            ->where('end_date', '>=', DB::raw('CURDATE()'))
            ->groupBy('product_id');

        // Subconsulta agregada para ofertas de categoría activas
        $catOffersAggregate = DB::table('category_offers')
            ->select('category_id', DB::raw('MAX(discount_percentage) as max_discount'))
            ->where('is_active', 1)
            ->where('start_date', '<=', DB::raw('CURDATE()'))
            ->where('end_date', '>=', DB::raw('CURDATE()'))
            ->groupBy('category_id');

        // Subconsulta agregada para ofertas de caducidad activas por producto (excluyendo productos configurados)
        $expOffersAggregate = DB::table('expiration_offers as eo')
            ->join('product_lots as pl', function ($join) {
                $join->on(DB::raw('(TIMESTAMPDIFF(MONTH, CURDATE(), pl.expiration_date) + 1)'), '<=', 'eo.months_to_expiration')
                     ->where('pl.quantity', '>', 0);
            })
            ->when(\Illuminate\Support\Facades\Schema::hasTable('expiration_offer_excluded_products'), function ($q) {
                $q->leftJoin('expiration_offer_excluded_products as eoep', function ($join) {
                    $join->on('eo.id', '=', 'eoep.expiration_offer_id')
                         ->on('pl.product_id', '=', 'eoep.product_id');
                })->whereNull('eoep.id');
            })
            ->select('pl.product_id', DB::raw('MAX(eo.discount_percentage) as max_discount'))
            ->where('eo.is_active', 1)
            ->groupBy('pl.product_id');

        // 1. Consulta de PRODUCTOS
        \App\Models\Product::ensureDesignatedPriceSchema();
        $hasProdDesignatedUsd = Schema::hasColumn('products', 'designated_price');
        $hasProdDesignatedCop = Schema::hasColumn('products', 'designated_price_cop');
        $prodSalePriceExpr = $hasProdDesignatedUsd ? 'COALESCE(products.designated_price, products.sale_price)' : 'products.sale_price';
        $prodPriceCopExpr = $hasProdDesignatedCop ? "COALESCE(products.designated_price_cop, CEIL(ROUND({$prodSalePriceExpr} * {$tasaCop}, 2) / 100) * 100)" : "CEIL(ROUND({$prodSalePriceExpr} * {$tasaCop}, 2) / 100) * 100";

        $productsQuery = DB::table('products')
            ->leftJoin('laboratories', 'products.laboratory_id', '=', 'laboratories.id')
            ->leftJoinSub($lotsAggregate, 'lots_agg', function ($join) {
                $join->on('products.id', '=', 'lots_agg.product_id');
            })
            ->leftJoinSub($indOffersAggregate, 'ind_offers', function ($join) {
                $join->on('products.id', '=', 'ind_offers.product_id');
            })
            ->leftJoinSub($catOffersAggregate, 'cat_offers', function ($join) {
                $join->on('products.category_id', '=', 'cat_offers.category_id');
            })
            ->leftJoinSub($expOffersAggregate, 'exp_offers', function ($join) {
                $join->on('products.id', '=', 'exp_offers.product_id');
            })
            ->select([
                'products.id',
                'products.name',
                'products.photo_url',
                DB::raw("{$prodSalePriceExpr} as sale_price"),
                DB::raw("ROUND({$prodSalePriceExpr} * {$tasaBs}, 2) as price_bs"),
                DB::raw("{$prodPriceCopExpr} as price_cop"),
                'products.active_ingredient',
                'products.laboratory_id',
                'products.category_id',
                'products.group_id',
                'products.origin_id',
                'products.sales_average',
                'products.iva',
                'products.is_colombian_origin',
                'products.psychotropic',
                'laboratories.name as laboratory_name',
                DB::raw('NULL as pack_config'),
                DB::raw("'product' as item_type"),
                DB::raw('lots_agg.next_expiration as next_expiration'),
                DB::raw('COALESCE(lots_agg.valid_stock_sum, 0) as valid_stock_sum'),
                DB::raw('lots_agg.lot_locations_str as location'),
                DB::raw("GREATEST(COALESCE(exp_offers.max_discount, 0), COALESCE(ind_offers.max_discount, 0), COALESCE(cat_offers.max_discount, 0)) as discount_percentage"),
                DB::raw("(CASE WHEN COALESCE(exp_offers.max_discount, 0) >= GREATEST(COALESCE(ind_offers.max_discount, 0), COALESCE(cat_offers.max_discount, 0)) AND COALESCE(exp_offers.max_discount, 0) > 0 THEN 'expiration' WHEN COALESCE(ind_offers.max_discount, 0) >= COALESCE(cat_offers.max_discount, 0) AND COALESCE(ind_offers.max_discount, 0) > 0 THEN 'individual' WHEN COALESCE(cat_offers.max_discount, 0) > 0 THEN 'category' ELSE NULL END) as discount_type"),
                $hasProdDesignatedCop ? 'products.designated_price_cop' : DB::raw('NULL as designated_price_cop'),
            ])
            ->where(function ($q) {
                $q->whereNull('products.deleted_at')->where('products.is_pending_approval', false);
            })
            ->whereNotNull('products.name')
            ->whereRaw("TRIM(products.name) NOT IN ('', '.')");
        if (\Illuminate\Support\Facades\Schema::hasColumn('products', 'no_pvp')) {
            $productsQuery->where('products.no_pvp', 0);
        }

        // 2. Consulta de PACKS
        $packsQuery = DB::table('product_packs')
            ->select([
                'product_packs.id',
                'product_packs.name',
                DB::raw('NULL as photo_url'),
                'product_packs.total_price as sale_price',
                DB::raw("ROUND(product_packs.total_price * {$tasaBs}, 2) as price_bs"),
                DB::raw("ROUND(product_packs.total_price * {$tasaCop}, 2) as price_cop"),
                DB::raw("(SELECT GROUP_CONCAT(CONCAT(p.name, ' [', COALESCE(p.active_ingredient, 'S/I'), ' - ', COALESCE(l.name, 'S/L'), ']') SEPARATOR ' ') FROM products p LEFT JOIN laboratories l ON p.laboratory_id = l.id WHERE JSON_CONTAINS(JSON_KEYS(product_packs.pack_config), CAST(JSON_QUOTE(CAST(p.id AS CHAR)) AS JSON))) as active_ingredient"),
                DB::raw('NULL as laboratory_id'),
                DB::raw('NULL as category_id'),
                DB::raw('NULL as group_id'),
                DB::raw('NULL as origin_id'),
                DB::raw('NULL as sales_average'),
                DB::raw('0 as iva'),
                DB::raw('0 as is_colombian_origin'),
                DB::raw('0 as psychotropic'),
                DB::raw("'' as laboratory_name"),
                DB::raw("product_packs.pack_config as pack_config"),
                DB::raw("'pack' as item_type"),
                'product_packs.max_sale_date as next_expiration',
                'product_packs.max_quantity as valid_stock_sum',
                DB::raw('NULL as location'),
                DB::raw('NULL as discount_percentage'),
                DB::raw('NULL as discount_type'),
                DB::raw('NULL as designated_price_cop'),
            ])->where('product_packs.is_active', true);
        if (\Illuminate\Support\Facades\Schema::hasColumn('product_packs', 'deleted_at')) {
            $packsQuery->whereNull('product_packs.deleted_at');
        }
        $packsQuery = $packsQuery
            ->where(function ($q) {
                $q->whereNull('product_packs.max_sale_date')
                    ->orWhere('product_packs.max_sale_date', '>=', DB::raw("'" . now()->toDateString() . "'"));
            });

        // 3. Consulta de PLATILLOS (Solo para restaurantes)
        $dishesQuery = null;
        if ($isRestaurant) {
            \App\Models\Dish::ensureRestaurantSchema();
            $hasDesignatedCop = Schema::hasColumn('dishes', 'designated_price_cop');
            $priceCopExpr = $hasDesignatedCop
                ? "COALESCE(dishes.designated_price_cop, ROUND(dishes.designated_price * {$tasaCop}, 2))"
                : "ROUND(dishes.designated_price * {$tasaCop}, 2)";

            $dishesQuery = DB::table('dishes')
                ->select([
                    'dishes.id',
                    'dishes.name',
                    DB::raw('NULL as photo_url'),
                    'dishes.designated_price as sale_price',
                    DB::raw("ROUND(dishes.designated_price * {$tasaBs}, 2) as price_bs"),
                    DB::raw("{$priceCopExpr} as price_cop"),
                    DB::raw("'PLATILLO' as active_ingredient"),
                    DB::raw('NULL as laboratory_id'),
                    'dishes.category_id',
                    DB::raw('NULL as group_id'),
                    DB::raw('NULL as origin_id'),
                    DB::raw('NULL as sales_average'),
                    DB::raw('0 as iva'),
                    DB::raw('0 as is_colombian_origin'),
                    DB::raw('0 as psychotropic'),
                    DB::raw("'MEN├Ü' as laboratory_name"),
                    DB::raw('NULL as pack_config'),
                    DB::raw("'dish' as item_type"),
                    DB::raw('NULL as next_expiration'),
                    DB::raw('9999 as valid_stock_sum'),
                    DB::raw('NULL as location'),
                    DB::raw('NULL as discount_percentage'),
                    DB::raw('NULL as discount_type'),
                    $hasDesignatedCop ? 'dishes.designated_price_cop' : DB::raw('NULL as designated_price_cop'),
                ])->whereIn('dishes.status', ['1', '2']);
        }

        // APLICAR BUSCADOR 'Q' A AMBOS LADOS
        if (!empty($filters['q'])) {
            $searchTerm = $filters['q'];
            $searchTermLower = strtolower(trim($searchTerm));
            $isStrictSearch = $filters['isStrictSearch'] ?? false;

            // Detectar b├║squedas especiales por "col" o "(g)"
            $isColombianSearch = in_array($searchTermLower, ['col', '(col)', 'colombiano', 'colombianos']);
            $isIvaSearch = in_array($searchTermLower, ['g', '(g)', 'iva', 'gravado']);

            // Si es b├║squeda especial por "col" o "(g)", excluir packs y platos
            if ($isColombianSearch || $isIvaSearch) {
                $packsQuery->whereRaw('1 = 0');
                if ($dishesQuery) {
                    $dishesQuery->whereRaw('1 = 0');
                }
            }

            // Filtro para PRODUCTOS
            $productsQuery->where(function ($subQuery) use ($searchTerm, $isStrictSearch, $isColombianSearch, $isIvaSearch) {
                // Si es b├║squeda por colombianos
                if ($isColombianSearch) {
                    $subQuery->where('products.is_colombian_origin', 1);
                }
                // Si es b├║squeda por IVA
                elseif ($isIvaSearch) {
                    $subQuery->where('products.iva', 1);
                }
                // B├║squeda normal
                else {
                    if ($isStrictSearch) {
                        $escapedTerm = preg_quote($searchTerm, '/');
                        $pattern = "(^|[^a-zA-Z0-9]){$escapedTerm}([^a-zA-Z0-9]|$)";
                        $subQuery->whereRaw("products.name REGEXP ?", [$pattern])
                            ->orWhereRaw("products.active_ingredient REGEXP ?", [$pattern]);
                    } else {
                        $words = explode(' ', $searchTerm);
                        foreach ($words as $word) {
                            $subQuery->where(function ($wordQuery) use ($word) {
                                $wordQuery->where('products.name', 'like', "%{$word}%")
                                    ->orWhere('products.active_ingredient', 'like', "%{$word}%")
                                    ->orWhere('laboratories.name', 'like', "%{$word}%");
                            });
                        }
                    }
                }
            });

            // Filtro para PACKS (solo si no es b├║squeda especial)
            if (!$isColombianSearch && !$isIvaSearch) {
                $packsQuery->where(function ($subQuery) use ($searchTerm, $isStrictSearch) {
                    if ($isStrictSearch) {
                        $escapedTerm = preg_quote($searchTerm, '/');
                        $pattern = "(^|[^a-zA-Z0-9]){$escapedTerm}([^a-zA-Z0-9]|$)";
                        $subQuery->whereRaw("product_packs.name REGEXP ?", [$pattern]);
                    } else {
                        $words = explode(' ', $searchTerm);
                        foreach ($words as $word) {
                            $subQuery->where('product_packs.name', 'like', "%{$word}%");
                        }
                    }
                });
            }

            // Filtro para PLATILLOS (solo si no es b├║squeda especial)
            if ($dishesQuery && !$isColombianSearch && !$isIvaSearch) {
                $dishesQuery->where(function ($subQuery) use ($searchTerm, $isStrictSearch) {
                    if ($isStrictSearch) {
                        $escapedTerm = preg_quote($searchTerm, '/');
                        $pattern = "(^|[^a-zA-Z0-9]){$escapedTerm}([^a-zA-Z0-9]|$)";
                        $subQuery->whereRaw("dishes.name REGEXP ?", [$pattern]);
                    } else {
                        $words = explode(' ', $searchTerm);
                        foreach ($words as $word) {
                            $subQuery->where('dishes.name', 'like', "%{$word}%");
                        }
                    }
                });
            }
        }

        // APLICAR OTROS FILTROS (Solo a productos)
        if (!empty($filters['categoryId'])) {
            $productsQuery->where('products.category_id', $filters['categoryId']);
            $packsQuery->whereRaw('1 = 0');
            if ($dishesQuery) {
                $dishesQuery->where('dishes.category_id', $filters['categoryId']);
            }
        }

        if (!empty($filters['laboratoryId'])) {
            $productsQuery->where('products.laboratory_id', $filters['laboratoryId']);
            $packsQuery->whereRaw('1 = 0');
            if ($dishesQuery) {
                $dishesQuery->whereRaw('1 = 0');
            }
        }

        if (!empty($filters['originId'])) {
            $productsQuery->where('origin_id', $filters['originId']);
            $packsQuery->whereRaw('1 = 0');
            if ($dishesQuery) {
                $dishesQuery->whereRaw('1 = 0');
            }
        }

        if (!empty($filters['groupId'])) {
            $productsQuery->where('products.group_id', $filters['groupId']);
            $packsQuery->whereRaw('1 = 0');
            if ($dishesQuery) {
                $dishesQuery->whereRaw('1 = 0');
            }
        }


        $hasStock = $filters['hasStock'] ?? null;
        if ($hasStock === true) {
            $productsQuery->whereRaw('COALESCE(lots_agg.valid_stock_sum, 0) > 0');
            $packsQuery->where('product_packs.max_quantity', '>', 0);
            if ($dishesQuery) {
                $dishesQuery->whereRaw('1 = 1');
            }
        } elseif ($hasStock === false) {
            $productsQuery->whereRaw('COALESCE(lots_agg.valid_stock_sum, 0) = 0');
            $packsQuery->where('product_packs.max_quantity', '=', 0);
            if ($dishesQuery) {
                $dishesQuery->whereRaw('1 = 0');
            }
        }

        if ($dishesQuery) {
            return $productsQuery->unionAll($packsQuery)->unionAll($dishesQuery);
        }
        return $productsQuery->unionAll($packsQuery);
    }

    /* private function getBaseQueryProduct(): QueryBuilder
     {
         $resourceService = app(\App\Services\Resources\ResourceService::class);
         $tasaBs = $resourceService->getExchangeRate('BS') ?: 1;
         $tasaCop = $resourceService->getExchangeRate('COP') ?: 1;

         // 1. Definimos la consulta de PRODUCTOS
     $productsQuery = DB::table('products')
         ->select([
             'products.id',
             'products.name',
                'products.photo_url',
             'products.sale_price',
             DB::raw("ROUND(products.sale_price * {$tasaBs}, 2) as price_bs"),
             DB::raw("ROUND(products.sale_price * {$tasaCop}, 2) as price_cop"),
             'products.active_ingredient',
             'products.laboratory_id',                          
             'products.group_id',
             'laboratories.name as laboratory_name', // Join manual para evitar el 'with' que rompe el union
             DB::raw("'product' as item_type"), // Diferenciador
             DB::raw('COALESCE((SELECT SUM(pl.quantity) FROM product_lots pl WHERE pl.product_id = products.id AND pl.expiration_date >= CURDATE() AND pl.quantity > 0), 0) as valid_stock_sum')
         ])
         ->leftJoin('laboratories', 'products.laboratory_id', '=', 'laboratories.id')
         ->whereNull('products.deleted_at');

     // 2. Definimos la consulta de PACKS
     $packsQuery = DB::table('product_packs')
         ->select([
             'product_packs.id',
             'product_packs.name',
                DB::raw('NULL as photo_url'),
             'product_packs.total_price as sale_price',
             DB::raw("ROUND(product_packs.total_price * {$tasaBs}, 2) as price_bs"),
             DB::raw("ROUND(product_packs.total_price * {$tasaCop}, 2) as price_cop"),
             DB::raw("'' as active_ingredient"), // Los packs no suelen tener este campo, lo enviamos vac├¡o
             DB::raw('NULL as laboratory_id'),
             DB::raw('NULL as group_id'),
             DB::raw("'Pack Promocional' as laboratory_name"),
             DB::raw("'pack' as item_type"), // Diferenciador
             DB::raw('999 as valid_stock_sum') // Stock ficticio o l├│gica de stock de packs
         ])
         ->whereNull('product_packs.max_sale_date');

     // 3. Unificamos
     return $productsQuery->union($packsQuery);

        /* return Product::query()->select(
             'products.*'
         )
             ->with([
                 'laboratory',
                 'origin',
                 'group',
             ])
             ->addSelect(DB::raw('COALESCE((SELECT SUM(pl.quantity) FROM product_lots pl WHERE pl.product_id = products.id AND pl.expiration_date >= CURDATE() AND pl.quantity > 0), 0) as valid_stock_sum'));*/
    /* }*/

    /* private function applyFiltersProduct(Builder $query, array $filters): Builder
     {
         if (!empty($filters['q'])) {
             $searchTerm = "%{$filters['q']}%";
             $isStrictSearch = $filters['isStrictSearch'] ?? false;

             $query->where(function ($subQuery) use ($searchTerm, $isStrictSearch) {

                 if ($isStrictSearch) {
                     $subQuery->where('name', 'like', "%{$searchTerm}%")
                         ->orWhere('active_ingredient', 'like', "%{$searchTerm}%")
                         ->orWhere('barcode', 'like', $searchTerm)
                         ->orWhere('id', 'like', $searchTerm);
                 } else {
                     $words = explode(' ', $searchTerm);
                     foreach ($words as $word) {
                         $subQuery->where(function ($wordQuery) use ($word) {
                             $wordQuery->where('name', 'like', "%{$word}%")
                                 ->orWhere('active_ingredient', 'like', "%{$word}%")
                                 ->orWhereHas('laboratory', function ($labQuery) use ($word) {
                                     $labQuery->where('name', 'like', "%{$word}%");
                                 });
                         });
                     }
                 }
             });
         }

         if (!empty($filters['laboratoryId'])) {
             $query->where('laboratory_id', $filters['laboratoryId']);
         }

         if (!empty($filters['originId'])) {
             $query->where('origin_id', $filters['originId']);
         }

         if (!empty($filters['groupId'])) {
             $query->where('group_id', $filters['groupId']);
         }

         $hasStock = $filters['hasStock'] ?? null;
         if ($hasStock === true) {
             $query->groupBy('products.id')
                 ->havingRaw('valid_stock_sum > 0');
         } elseif ($hasStock === false) {
             $query->groupBy('products.id')
                 ->havingRaw('valid_stock_sum <= 0');
         }

         if (!empty($filters['groupId'])) {
             $query->where('group_id', $filters['groupId']);
         }

         return $query;
     }*/

    private function applyFiltersProduct($query, array $filters)
    {
        if (!empty($filters['q'])) {
            $searchTerm = $filters['q'];
            $isStrictSearch = $filters['isStrictSearch'] ?? false;

            $query->where(function ($subQuery) use ($searchTerm, $isStrictSearch) {
                if ($isStrictSearch) {
                    $escapedTerm = preg_quote($searchTerm, '/');
                    $pattern = "(^|[^a-zA-Z0-9]){$escapedTerm}([^a-zA-Z0-9]|$)";
                    $subQuery->whereRaw("products.name REGEXP ?", [$pattern])
                        ->orWhereRaw("products.active_ingredient REGEXP ?", [$pattern]);
                } else {
                    $words = explode(' ', $searchTerm);
                    foreach ($words as $word) {
                        $subQuery->where(function ($wordQuery) use ($word) {
                            $wordQuery->where('products.name', 'like', "%{$word}%")
                                ->orWhere('products.active_ingredient', 'like', "%{$word}%")
                                // Como usamos UNION, laboratory_name ya debe venir calculado en el select
                                ->orWhere('laboratories.name', 'like', "%{$word}%");
                        });
                    }
                }
            });
        }

        // Filtros que solo afectan a productos (evitamos que rompan los packs)
        if (!empty($filters['laboratoryId'])) {
            $query->where(function ($q) use ($filters) {
                $q->where('laboratory_id', $filters['laboratoryId'])
                    ->orWhere('item_type', 'pack'); // Permitimos que los packs sigan pasando
            });
        }

        // L├│gica de Stock
        $hasStock = $filters['hasStock'] ?? null;
        if ($hasStock === true) {
            $query->where('valid_stock_sum', '>', 0);
        } elseif ($hasStock === false) {
            $query->where('valid_stock_sum', '<=', 0);
        }

        if (!empty($filters['groupId'])) {
            $query->where(function ($q) use ($filters) {
                $q->where('group_id', $filters['groupId']);
                // Si quieres que los packs desaparezcan al filtrar grupos, quita la l├¡nea de abajo
                //->orWhere('item_type', 'pack'); 
            });
        }

        return $query;
    }

    private function applySortingProduct($query, ?string $sortBy, string $orderBy)
    {
        $orderBy = in_array(strtolower($orderBy), ['asc', 'desc']) ? strtolower($orderBy) : 'asc';

        // Si no hay orden especificado por el usuario, aplicar orden de negocio por defecto:
        // Prioridad de visualización: Packs > Productos con Oferta > Resto
        if (empty($sortBy)) {
            $query->orderByRaw("CASE 
                WHEN item_type = 'pack' THEN 0 
                WHEN discount_percentage > 0 THEN 1 
                ELSE 2 
            END ASC");
            $query->orderBy('discount_percentage', 'desc');
            return $query->orderBy('name', 'asc');
        }

        switch ($sortBy) {
            case 'laboratory.name':
            case 'laboratory_name':
                return $query->orderBy('laboratory_name', $orderBy)->orderBy('name', 'asc');
            case 'valid_stock':
            case 'lots_sum_quantity':
            case 'valid_stock_sum':
                return $query->orderByRaw("CAST(valid_stock_sum AS DECIMAL(10,2)) " . strtoupper($orderBy))->orderBy('name', 'asc');
            case 'name':
                return $query->orderBy('name', $orderBy);
            case 'sale_price':
            case 'price':
            case 'unit_price_usd':
                return $query->orderByRaw("CAST(sale_price AS DECIMAL(10,2)) " . strtoupper($orderBy))->orderBy('name', 'asc');
            case 'sales_average':
                return $query->orderByRaw("CAST(sales_average AS DECIMAL(10,2)) " . strtoupper($orderBy))->orderBy('name', 'asc');
            case 'next_expiration':
                return $query->orderByRaw("next_expiration IS NULL, next_expiration {$orderBy}")->orderBy('name', 'asc');
            default:
                return $query->orderBy('name', 'asc');
        }
    }

    /*   private function applySortingProduct(Builder $query, ?string $sortBy, string $orderBy): Builder
       {
           if (empty($sortBy)) {
               return $query->orderBy('products.name', 'asc');
           }

           switch ($sortBy) {
               case 'laboratory.name':
                   return $query->join('laboratories', 'products.laboratory_id', '=', 'laboratories.id')
                       ->orderBy('laboratories.name', $orderBy);

               case 'valid_stock':
               case 'lots_sum_quantity':
               case 'valid_stock_sum':
                   return $query->orderBy('valid_stock_sum', $orderBy);

               case 'next_expiration':
                   $subQuery = DB::raw('(SELECT MIN(expiration_date) FROM product_lots WHERE product_lots.product_id = products.id AND product_lots.expiration_date >= CURDATE() AND product_lots.quantity > 0)');
                   return $query->orderBy($subQuery, $orderBy);

               case 'sales_average':
                   return $query->orderBy('products.sales_average', $orderBy);

               case 'id':
               case 'name':
               case 'cost_price':
               case 'sale_price':
                   return $query->orderBy("products.{$sortBy}", $orderBy);
           }

           return $query;
       }*/

    /**
     * Retorna el query UNION base (sin ORDER BY) para ser usado en el conteo de paginaci├│n.
     * El UNION puro sin ORDER BY es compatible con COUNT(*) de MySQL.
     */
    public function getCountQueryProduct(Request $request): QueryBuilder
    {
        $filters = [
            'q' => $request->q,
            'categoryId' => $request->categoryId,
            'laboratoryId' => $request->laboratoryId,
            'originId' => $request->originId,
            'hasStock' => $request->has('hasStock') ? filter_var($request->hasStock, FILTER_VALIDATE_BOOLEAN) : null,
            'groupId' => $request->get('groupId'),
            'isStrictSearch' => filter_var($request->get('isStrictSearch'), FILTER_VALIDATE_BOOLEAN)
        ];

        // MySQL requiere alias en la subquery del FROM para COUNT sobre UNION multi-parte.
        // Se usa fromSub para generar: SELECT COUNT(*) FROM (...UNION...) AS tpv_count
        $unionQuery = $this->getBaseQueryProduct($filters);
        $sql = $unionQuery->toSql();
        $bindings = $unionQuery->getBindings();

        return DB::table(DB::raw("($sql) as tpv_count"))
            ->setBindings($bindings);
    }

    public function getFilteredQueryProduct(Request $request): QueryBuilder
    {
        $filters = [
            'q' => $request->q,
            'categoryId' => $request->categoryId,
            'laboratoryId' => $request->laboratoryId,
            'originId' => $request->originId,
            'hasStock' => $request->has('hasStock') ? filter_var($request->hasStock, FILTER_VALIDATE_BOOLEAN) : null,
            'groupId' => $request->get('groupId'),
            'isStrictSearch' => filter_var($request->get('isStrictSearch'), FILTER_VALIDATE_BOOLEAN)
        ];

        // Construye el UNION de productos + packs [+ platos]
        $unionQuery = $this->getBaseQueryProduct($filters);

        // En MySQL, aplicar ORDER BY con CASE WHEN sobre columnas alias de un UNION multi-parte
        // genera SQL inv├ílido. Soluci├│n: envolver el UNION en un subquery (fromSub) y ordenar el wrapper.
        $query = DB::table(DB::raw("({$unionQuery->toSql()}) as tpv_items"))
            ->mergeBindings($unionQuery)
            ->select('*');

        $this->applySortingProduct($query, $request->input('sortBy'), $request->input('orderBy', 'asc'));

        return $query;
    }

    /**
     * Adjunta las variantes activas con su stock real por lote a los productos del catálogo TPV sin N+1.
     */
    public function attachActiveVariantsToProducts($items): void
    {
        if (!$items || $items->isEmpty() || !Schema::hasTable('product_variants')) {
            return;
        }

        $productIds = $items
            ->filter(fn ($item) => !in_array($item->item_type ?? 'product', ['pack', 'dish', 'court'], true))
            ->pluck('id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($productIds)) {
            return;
        }

        $variants = \App\Models\ProductVariant::query()
            ->select([
                'id',
                'product_id',
                'sku',
                'barcode',
                'attribute_type',
                'attribute_value',
                'color_hex',
                'photo_url',
                'price_modifier',
                'stock',
                'is_active',
            ])
            ->whereIn('product_id', $productIds)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        $lotStockByVariant = [];
        $hasLotVariantCol = Schema::hasColumn('product_lots', 'product_variant_id');

        if ($hasLotVariantCol && $variants->isNotEmpty()) {
            $variantIds = $variants->pluck('id')->all();
            $lotStockByVariant = \App\Models\ProductLot::query()
                ->available()
                ->select('product_variant_id', DB::raw('SUM(quantity) as total_qty'))
                ->whereIn('product_variant_id', $variantIds)
                ->where('quantity', '>', 0)
                ->groupBy('product_variant_id')
                ->pluck('total_qty', 'product_variant_id')
                ->all();
        }

        $variantsByProduct = $variants->groupBy('product_id');

        foreach ($items as $item) {
            if (in_array($item->item_type ?? 'product', ['pack', 'dish', 'court'], true)) {
                $item->variants = [];
                continue;
            }

            $prodVariants = $variantsByProduct->get($item->id, collect());
            $item->variants = $prodVariants->map(function (\App\Models\ProductVariant $variant) use ($hasLotVariantCol, $lotStockByVariant) {
                $realStock = $hasLotVariantCol && array_key_exists($variant->id, $lotStockByVariant)
                    ? max(0, (int) floor((float) $lotStockByVariant[$variant->id]))
                    : ($hasLotVariantCol ? 0 : max(0, (int) $variant->stock));

                return [
                    'id' => $variant->id,
                    'product_id' => $variant->product_id,
                    'sku' => $variant->sku,
                    'barcode' => $variant->barcode,
                    'attribute_type' => $variant->attribute_type,
                    'attribute_value' => $variant->attribute_value,
                    'color_hex' => $variant->color_hex,
                    'photo_url' => $variant->photo_url,
                    'price_modifier' => (float) ($variant->price_modifier ?? 0),
                    'stock' => $realStock,
                    'available_stock' => $realStock,
                    'is_active' => (bool) $variant->is_active,
                ];
            })->values()->all();
        }
    }

    public function getDebitoFiscal(string $startDate, string $endDate): array
    {
        try {
            // Consultar tabla fiscal_history para registros dentro del rango de fechas
            $query = DB::table('fiscal_history')
                ->where('invoice_date', '>=', '2026-01-01')
                ->whereDate('invoice_date', '>=', $startDate)
                ->whereDate('invoice_date', '<=', $endDate);

            $fiscalRecords = $query->get();

            // Calcular totales
            $totalIvaAmount = (float) $fiscalRecords->sum('iva_amount');
            $totalSpeAmount = (float) ($fiscalRecords->sum('spe_surcharge_amount') ?? $fiscalRecords->sum('spe_amount') ?? 0);
            $totalExemptAmount = (float) $fiscalRecords->sum('exempt_amount');
            $totalTaxableAmount = (float) $fiscalRecords->sum('taxable_amount');
            $grandTotal = (float) $fiscalRecords->sum('total_amount');

            // El débito fiscal es la suma del IVA cobrado en ventas
            $totalDebito = $totalIvaAmount;

            // Ventas marcadas como SPE — IGTF
            $speRecords = $fiscalRecords->where('spe', 1);
            $totalSpeSalesAmount = (float) $speRecords->sum('total_amount');
            $totalSpeCount       = $speRecords->count();

            return [
                'total_records'          => $fiscalRecords->count(),
                'total_iva_amount'       => $totalIvaAmount,
                'total_exempt_amount'    => $totalExemptAmount,
                'total_taxable_amount'   => $totalTaxableAmount,
                'grand_total'            => $grandTotal,
                'total_spe_amount'       => $totalSpeAmount,
                'total_spe_sales_amount' => $totalSpeSalesAmount, // total de ventas SPE (base para IGTF)
                'total_spe_count'        => $totalSpeCount,       // cantidad de ventas SPE
                'total_debito'           => $totalDebito,
                'records'                => $fiscalRecords
            ];

         } catch (\Exception $e) {
            Log::error('Error en getDebitoFiscal: ' . $e->getMessage());
            throw $e;
        }
    }

    public function getFiscalHistoryRecords(string $startDate, string $endDate, int $page = 1, int $itemsPerPage = 10, string $sortBy = 'invoice_date', string $orderBy = 'desc', ?string $search = null): array
    {
        try {
            // Query base para fiscal_history
            $query = \App\Models\FiscalHistory::with([
                'user:id,username',
                'details:id,fiscal_history_id,product_id,product_name,quantity,exempt_amount,vat_status,total_amount,iva_amount',
                'order:id,order_date,created_at,client_id',
                'order.client:id,identification_type,identification',
            ])
                ->where('invoice_date', '>=', '2026-01-01')
                ->whereDate('invoice_date', '>=', $startDate)
                ->whereDate('invoice_date', '<=', $endDate);

            if (!empty($search)) {
                $term = "%{$search}%";
                $query->where(function ($q) use ($term) {
                    $q->where('invoice_number', 'like', $term)
                        ->orWhere('fiscal_id', 'like', $term)
                        ->orWhere('identification', 'like', $term)
                        ->orWhere('business_name', 'like', $term);
                });
            }

            // Aplicar ordenamiento dinámico
            $validSortColumns = ['id', 'order_id', 'fiscal_id', 'invoice_number', 'identification', 'business_name', 'exempt_amount', 'taxable_amount', 'iva_amount', 'spe_surcharge_amount', 'total_amount', 'invoice_date'];
            $sort = in_array($sortBy, $validSortColumns) ? $sortBy : 'invoice_date';
            $direction = in_array(strtolower($orderBy), ['asc', 'desc']) ? $orderBy : 'desc';

            $query->orderBy($sort, $direction);

            if ($sort !== 'invoice_date') {
                $query->orderBy('invoice_date', 'desc');
            }

            // Clonar query para el conteo total
            $totalQuery = clone $query;
            $totalRecords = $totalQuery->count();

            // Aplicar paginación
            $offset = ($page - 1) * $itemsPerPage;
            $records = $query
                ->skip($offset)
                ->take($itemsPerPage)
                ->get();

            return [
                'data' => $records,
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $itemsPerPage,
                    'total' => $totalRecords,
                    'last_page' => ceil($totalRecords / max($itemsPerPage, 1)),
                    'from' => $offset + 1,
                    'to' => min($offset + $itemsPerPage, $totalRecords)
                ],
                'periodo' => [
                    'start_date' => $startDate,
                    'end_date' => $endDate
                ]
            ];

        } catch (\Exception $e) {
            Log::error('Error en getFiscalHistoryRecords: ' . $e->getMessage());
            throw $e;
        }
    }

    public function getMonthlyStats(string $startDate, string $endDate): array
    {
        try {
            $units = DB::table('order_details')
                ->join('orders', 'order_details.order_id', '=', 'orders.id')
                ->where('orders.status', Order::COMPLETED)
                ->whereBetween('orders.order_date', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
                ->sum('order_details.quantity');

            // Fuente auditada ├║nica: Cierres de Caja (CashClosing)
            $sales = DB::table('cash_closing')
                ->whereBetween('closing_date', [$startDate, $endDate])
                ->where('status', 'closed')
                ->sum('total_sales');

            $expenses = \App\Models\Expense::where('status', \App\Models\Expense::STATUS_APPROVED)
                ->whereBetween('expense_date', [$startDate, $endDate])
                ->sum('total_usd');

            return [
                'units' => (int)$units,
                'sales' => (float)$sales,
                'expenses' => (float)$expenses,
                'profit' => (float)($sales - $expenses)
            ];
        } catch (\Exception $e) {
            Log::error('CRITICAL ERROR in getMonthlyStats: ' . $e->getMessage(), [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'trace' => $e->getTraceAsString()
            ]);
            throw $e;
        }
    }

    /**
     * Obtiene el total de unidades vendidas de ├│rdenes completadas en un rango de fechas.
     *
     * @param string $startDate
     * @param string $endDate
     * @return int
     */
    public function getUnitsSold(string $startDate, string $endDate): int
    {
        // Sumar cantidades directamente desde los detalles de ├│rdenes completadas
        return (int) DB::table('order_details')
            ->join('orders', 'order_details.order_id', '=', 'orders.id')
            ->where('orders.status', Order::COMPLETED)
            ->whereBetween('orders.order_date', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->sum('order_details.quantity');
    }

    /**
     * Obtiene la ganancia bruta acumulada en USD de ├│rdenes completadas en un rango de fechas.
     *
     * @param string $startDate
     * @param string $endDate
     * @return float
     */
    public function getProfit(string $startDate, string $endDate): float
    {
        // Obtener tasas de cambio activas
        $exchangeRates = ExchangeRate::all()->pluck('rate', 'currency_code')->toArray();
        $exchangeRates['USD'] = 1.00;

        if (isset($exchangeRates['BS'])) {
            $exchangeRates['Bs'] = $exchangeRates['BS'];
            unset($exchangeRates['BS']);
        }

        // Obtener ├│rdenes completadas
        $orders = Order::where('status', Order::COMPLETED)
            ->whereBetween('order_date', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->get(['total_amount', 'total_cost', 'currency', 'total_amount_usd']);

        $totalProfit = 0.00;

        foreach ($orders as $order) {
            // Conversi├│n de ventas totales de la orden a USD
            $amountUsd = $order->total_amount_usd ?: $this->convertToUsdHelper((float) $order->total_amount, $order->currency, $exchangeRates);
            
            // El costo total de la orden ya se calcula y almacena directamente en USD en la base de datos
            $costUsd = (float) ($order->total_cost ?? 0);

            // Ganancia en USD = Venta en USD - Costo en USD
            $totalProfit += ($amountUsd - $costUsd);
        }

        return round($totalProfit, 2);
    }

    /**
     * Helper para convertir un monto a USD seg├║n tasas de cambio din├ímicas.
     *
     * @param float $amount
     * @param string $currencyCode
     * @param array $exchangeRates
     * @return float
     */
    private function convertToUsdHelper(float $amount, string $currencyCode, array $exchangeRates): float
    {
        if (strtoupper($currencyCode) === 'USD') {
            return $amount;
        }

        $normalizedCurrency = strtoupper($currencyCode);
        if ($normalizedCurrency === 'BS') {
            $normalizedCurrency = 'Bs';
        }

        if (isset($exchangeRates[$normalizedCurrency]) && $exchangeRates[$normalizedCurrency] > 0) {
            return $amount / $exchangeRates[$normalizedCurrency];
        }

        return 0.00;
    }

    /**
     * Obtiene los productos m├ís vendidos en unidades en lo que va del mes actual.
     *
     * @param int $limit
     * @return \Illuminate\Support\Collection
     */
    public function getPopularProducts(int $limit = 5): \Illuminate\Support\Collection
    {
        $startOfMonth = now()->startOfMonth();
        $endOfMonth = now()->endOfMonth();

        return DB::table('order_details')
            ->join('orders', 'order_details.order_id', '=', 'orders.id')
            ->join('products', 'order_details.product_id', '=', 'products.id')
            ->join('laboratories', 'products.laboratory_id', '=', 'laboratories.id')
            ->whereIn('orders.status', [Order::COMPLETED, Order::CLOSED])
            ->whereBetween('orders.order_date', [$startOfMonth, $endOfMonth])
            ->select([
                'products.id',
                'products.name',
                'products.photo_url',
                'products.barcode',
                'products.sale_price',
                'laboratories.name as laboratory',
                DB::raw('SUM(order_details.quantity) as total_quantity')
            ])
            ->groupBy('products.id', 'products.name',
                'products.photo_url', 'products.barcode', 'products.sale_price', 'laboratory')
            ->orderBy('total_quantity', 'desc')
            ->limit($limit)
            ->get();
    }

    /**
     * Obtiene el listado de ventas por empleado ordenado por monto en USD de mayor a menor.
     *
     * @param int $year
     * @return \Illuminate\Support\Collection
     */
    public function getEmployeeSalesByAmount(int $year): \Illuminate\Support\Collection
    {
        $sales = Order::where('orders.status', Order::COMPLETED)
            ->whereYear('orders.order_date', $year)
            ->selectRaw('orders.seller_id, SUM(orders.total_amount_usd) as total_usd, COUNT(*) as orders_count')
            ->groupBy('orders.seller_id')
            ->with(['seller.employee'])
            ->get();

        $processed = [];
        foreach ($sales as $item) {
            $seller = $item->seller;
            // Excluir al administrador (ID 1 o nombre admin)
            if (!$seller || $seller->id === 1 || strtolower($seller->username) === 'admin') {
                continue;
            }
            
            $employee = $seller->employee;
            $name = $employee ? ($employee->name . ' ' . $employee->last_name) : ($seller->username ?? 'Desconocido');
            
            // Detectar y unificar los registros de Yenireth Itanare
            $isYenireth = (
                $seller->id === 70 || 
                $seller->id === 92 || 
                str_contains(strtolower($name), 'yenireth')
            );
            
            $photoUrl = $employee ? $employee->photo_url : null;
            
            if ($isYenireth) {
                $name = 'Yenireth Itanare';
                if (isset($processed['Yenireth Itanare'])) {
                    $processed['Yenireth Itanare']['sales_amount'] += round((float) $item->total_usd, 2);
                    $processed['Yenireth Itanare']['orders_count'] += (int) $item->orders_count;
                    if ($photoUrl && !$processed['Yenireth Itanare']['photo_url']) {
                        $processed['Yenireth Itanare']['photo_url'] = $photoUrl;
                    }
                    continue;
                }
            }
            
            $key = $isYenireth ? 'Yenireth Itanare' : $name;
            $processed[$key] = [
                'name' => $name,
                'photo_url' => $photoUrl,
                'sales_amount' => round((float) $item->total_usd, 2),
                'orders_count' => (int) $item->orders_count,
            ];
        }

        // Retornar la colecci├│n reordenada por monto de mayor a menor
        return collect(array_values($processed))->sortByDesc('sales_amount')->values();
    }

    /**
     * Obtiene el listado de ventas por empleado ordenado por unidades de mayor a menor.
     *
     * @param int $year
     * @return \Illuminate\Support\Collection
     */
    public function getEmployeeSalesByUnits(int $year): \Illuminate\Support\Collection
    {
        $sales = Order::where('orders.status', Order::COMPLETED)
            ->whereYear('orders.order_date', $year)
            ->join('order_details', 'orders.id', '=', 'order_details.order_id')
            ->selectRaw('orders.seller_id, SUM(order_details.quantity) as total_units')
            ->groupBy('orders.seller_id')
            ->with(['seller.employee'])
            ->get();

        $processed = [];
        foreach ($sales as $item) {
            $seller = $item->seller;
            // Excluir al administrador (ID 1 o nombre admin)
            if (!$seller || $seller->id === 1 || strtolower($seller->username) === 'admin') {
                continue;
            }
            
            $employee = $seller->employee;
            $name = $employee ? ($employee->name . ' ' . $employee->last_name) : ($seller->username ?? 'Desconocido');
            
            // Detectar y unificar los registros de Yenireth Itanare
            $isYenireth = (
                $seller->id === 70 || 
                $seller->id === 92 || 
                str_contains(strtolower($name), 'yenireth')
            );
            
            $photoUrl = $employee ? $employee->photo_url : null;
            
            if ($isYenireth) {
                $name = 'Yenireth Itanare';
                if (isset($processed['Yenireth Itanare'])) {
                    $processed['Yenireth Itanare']['units_sold'] += (int) $item->total_units;
                    if ($photoUrl && !$processed['Yenireth Itanare']['photo_url']) {
                        $processed['Yenireth Itanare']['photo_url'] = $photoUrl;
                    }
                    continue;
                }
            }
            
            $key = $isYenireth ? 'Yenireth Itanare' : $name;
            $processed[$key] = [
                'name' => $name,
                'photo_url' => $photoUrl,
                'units_sold' => (int) $item->total_units,
            ];
        }

        // Retornar la colecci├│n reordenada por unidades vendidas de mayor a menor
        return collect(array_values($processed))->sortByDesc('units_sold')->values();
    }
}
