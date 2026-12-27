<?php

declare(strict_types=1);

namespace App\Services\Products;

use App\Models\Product;
use App\Models\ProductLot;
use App\Services\Catalog\MasterCatalogBranchService;
use App\Services\Catalog\MasterCatalogSupplierService;
use App\Services\Resources\ResourceService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProductQueryService
{
    /**
     * Verifica si una tabla existe en la conexión asociada a la consulta.
     */
    private function hasTableOnQuery(Builder $query, string $table): bool
    {
        return Schema::connection($query->getConnection()->getName())->hasTable($table);
    }

    /**
     * Verifica si una columna existe en la conexión asociada a la consulta.
     */
    private function hasColumnOnQuery(Builder $query, string $table, string $column): bool
    {
        return Schema::connection($query->getConnection()->getName())->hasColumn($table, $column);
    }

    /**
     * Prepara la consulta base para los productos.
     */
    private function getBaseQuery(bool $lightweight = false): Builder
    {
        $query = Product::query()->select('products.*');
        $hasLotsTable = $this->hasTableOnQuery($query, 'product_lots');

        $with = [
            'laboratory:id,name',
            'origin:id,name',
        ];

        if ($hasLotsTable) {
            $lotColumns = ['id', 'product_id', 'lot_number', 'expiration_date', 'quantity', 'location'];
            if ($this->hasColumnOnQuery($query, 'product_lots', 'status')) {
                $lotColumns[] = 'status';
            }
            if ($this->hasColumnOnQuery($query, 'product_lots', 'status_reason')) {
                $lotColumns[] = 'status_reason';
            }

            $with['lots'] = function ($lotQuery) use ($lotColumns) {
                $lotQuery->select($lotColumns)
                    ->where('quantity', '>', 0)
                    ->orderBy('expiration_date', 'asc');
            };
        }

        if (!$lightweight) {
            $with[] = 'category:id,name';
            $with[] = 'group:id,name';

            if ($this->hasTableOnQuery($query, 'product_profitability')) {
                $with[] = 'profitability:id,product_id,profitability_percentage,is_locked';
            }
            if ($this->hasTableOnQuery($query, 'product_suppliers')) {
                $with[] = 'productSuppliers:id,product_id,supplier_id';
            }
            if ($this->hasTableOnQuery($query, 'product_variants')) {
                $with[] = 'variants';
            }
            if ($this->hasTableOnQuery($query, 'product_barcodes')) {
                $with[] = 'barcodes:id,product_id,barcode,label';
            }
        }

        $query->with($with);

        if ($hasLotsTable) {
            return $this->joinLotAggregates($query)
                ->selectRaw('COALESCE(lot_sums.total_stock, 0) AS stock_calculado')
                ->selectRaw('COALESCE(lot_sums.blocked_stock, 0) AS blocked_stock')
                ->selectRaw('COALESCE(lot_sums.lots_count, 0) AS lots_count');
        }

        return $query
            ->selectRaw('0 AS stock_calculado')
            ->selectRaw('0 AS blocked_stock')
            ->selectRaw('0 AS lots_count');
    }

    /**
     * Une una subconsulta pre-agrupada de lotes por producto (stock total y última fecha de vencimiento)
     * evitando duplicar el join si ya fue aplicado al constructor de consultas.
     */
    private function joinLotAggregates(Builder $query): Builder
    {
        if (!$this->hasTableOnQuery($query, 'product_lots')) {
            return $query;
        }

        $grammar = $query->getConnection()->getQueryGrammar();
        $joins = $query->getQuery()->joins ?? [];

        foreach ($joins as $join) {
            $table = $join->table instanceof \Illuminate\Contracts\Database\Query\Expression
                ? (string) $join->table->getValue($grammar)
                : (string) $join->table;

            if (str_contains($table, 'lot_sums')) {
                return $query;
            }
        }

        $today = now()->toDateString();
        $connName = $query->getConnection()->getName();
        $hasStatusColumn = $this->hasColumnOnQuery($query, 'product_lots', 'status');

        $totalStockExpr = $hasStatusColumn
            ? "SUM(CASE WHEN status = 'available' THEN quantity ELSE 0 END) as total_stock"
            : 'SUM(quantity) as total_stock';
        $blockedStockExpr = $hasStatusColumn
            ? "SUM(CASE WHEN status != 'available' AND quantity > 0 THEN quantity ELSE 0 END) as blocked_stock"
            : '0 as blocked_stock';
        $maxExpExpr = $hasStatusColumn
            ? "MAX(CASE WHEN status = 'available' THEN expiration_date ELSE NULL END) as max_expiration_date"
            : 'MAX(expiration_date) as max_expiration_date';
        $minExpExpr = $hasStatusColumn
            ? "MIN(CASE WHEN quantity > 0 AND status = 'available' THEN expiration_date ELSE NULL END) as min_expiration_date"
            : 'MIN(CASE WHEN quantity > 0 THEN expiration_date ELSE NULL END) as min_expiration_date';
        $nextExpExpr = $hasStatusColumn
            ? "MIN(CASE WHEN quantity > 0 AND status = 'available' AND expiration_date >= ? THEN expiration_date ELSE NULL END) as next_expiration_date"
            : 'MIN(CASE WHEN quantity > 0 AND expiration_date >= ? THEN expiration_date ELSE NULL END) as next_expiration_date';

        $lotAggregates = DB::connection($connName)->table('product_lots')
            ->select([
                'product_id',
                DB::raw($totalStockExpr),
                DB::raw($blockedStockExpr),
                DB::raw('COUNT(product_lots.id) as lots_count'),
                DB::raw($maxExpExpr),
                DB::raw($minExpExpr),
            ])
            ->selectRaw($nextExpExpr, [$today])
            ->groupBy('product_id');

        return $query->leftJoinSub($lotAggregates, 'lot_sums', function ($join) {
            $join->on('products.id', '=', 'lot_sums.product_id');
        });
    }

    /**
     * Aplica los filtros a la consulta de productos.
     */
    private function applyFilters(Builder $query, array $filters): Builder
    {
        $hasIsSubRecipeColumn = $this->hasColumnOnQuery($query, 'products', 'is_sub_recipe');
        $hasLotsTable = $this->hasTableOnQuery($query, 'product_lots');

        // Excluir sub-recetas por defecto salvo solicitud explícita
        if ($hasIsSubRecipeColumn) {
            if (empty($filters['include_sub_recipes']) && empty($filters['is_sub_recipe'])) {
                $query->where(function ($q) {
                    $q->where('products.is_sub_recipe', false)
                        ->orWhereNull('products.is_sub_recipe');
                });
            } elseif (!empty($filters['is_sub_recipe'])) {
                $query->where('products.is_sub_recipe', true);
            }
        }

        if (!empty($filters['null_barcodes'])) {
            $query->whereNull('barcode');
        }

        if (!empty($filters['null_laboratory'])) {
            $query->whereNull('laboratory_id');
        }

        if (!empty($filters['null_origin'])) {
            $query->whereNull('origin_id');
        }

        if (!empty($filters['null_group'])) {
            $query->whereNull('group_id');
        }

        // Excluir productos sin nombre válido (nulos, vacíos o solo un punto)
        if (empty($filters['productId'])) {
            $query->whereNotNull('products.name')
                ->whereRaw("TRIM(products.name) NOT IN ('', '.')");
        }

        // Si hay productId, priorizar búsqueda directa por ID (omitir filtro q para evitar conflictos)
        if (!empty($filters['productId'])) {
            $query->where('products.id', (int) $filters['productId']);
        } elseif (!empty($filters['q'])) {
            $searchTerm = trim($filters['q']);
            $isStrictSearch = $filters['isStrictSearch'] ?? false;
            $includeLotSearch = !empty($filters['include_lot_search']);

            $hasVariantsTable = Schema::hasTable('product_variants');
            $hasVariantsSkuCol = $hasVariantsTable && Schema::hasColumn('product_variants', 'sku');
            $hasBarcodesTable = Schema::hasTable('product_barcodes');

            $query->where(function ($subQuery) use ($searchTerm, $isStrictSearch, $hasVariantsTable, $hasVariantsSkuCol, $hasBarcodesTable, $includeLotSearch) {

                if ($isStrictSearch) {
                    if (DB::getDriverName() === 'mysql') {
                        // Búsqueda estricta: usar REGEXP con límites de palabra para coincidencias exactas en MySQL
                        // Esto evita que "loratadina" coincida con "desloratadina"
                        $escapedTerm = preg_quote($searchTerm, '/');
                        $pattern = "(^|[^a-zA-Z0-9]){$escapedTerm}([^a-zA-Z0-9]|$)";
                        $subQuery->whereRaw("name REGEXP ?", [$pattern])
                            ->orWhereRaw("active_ingredient REGEXP ?", [$pattern]);
                    } else {
                        // Fallback compatible con SQLite (tests) cuando no existe REGEXP nativo
                        $likeTerm = "%{$searchTerm}%";
                        $subQuery->where('name', 'like', $likeTerm)
                            ->orWhere('active_ingredient', 'like', $likeTerm);
                    }

                    $subQuery->orWhere('barcode', '=', $searchTerm)
                        ->orWhere('id', '=', $searchTerm);
                    if ($hasVariantsTable) {
                        $subQuery->orWhereHas('variants', function ($vQuery) use ($searchTerm) {
                            $vQuery->where('barcode', '=', $searchTerm);
                        });
                    }
                    if ($hasBarcodesTable) {
                        $subQuery->orWhereHas('barcodes', function ($bQuery) use ($searchTerm) {
                            $bQuery->where('barcode', '=', $searchTerm);
                        });
                    }
                    if ($includeLotSearch) {
                        $this->applyLotAndSupplierSearch($subQuery, '=', $searchTerm);
                    }
                } else {
                    // Búsqueda normal: permite coincidencias parciales por nombre e ID exacto
                    // Si el término completo es numérico: priorizar búsqueda por ID exacto
                    $isNumericSearch = ctype_digit($searchTerm);
                    if ($isNumericSearch) {
                        $productId = (int) $searchTerm;
                        $subQuery->where('id', '=', $productId)
                            ->orWhere('name', 'like', "%{$searchTerm}%")
                            ->orWhere('active_ingredient', 'like', "%{$searchTerm}%")
                            ->orWhere('barcode', 'like', "%{$searchTerm}%");
                        if ($hasVariantsTable) {
                            $subQuery->orWhereHas('variants', function ($vQuery) use ($searchTerm, $hasVariantsSkuCol) {
                                $vQuery->where('barcode', 'like', "%{$searchTerm}%");
                                if ($hasVariantsSkuCol) {
                                    $vQuery->orWhere('sku', 'like', "%{$searchTerm}%");
                                }
                            });
                        }
                        if ($hasBarcodesTable) {
                            $subQuery->orWhereHas('barcodes', function ($bQuery) use ($searchTerm) {
                                $bQuery->where('barcode', 'like', "%{$searchTerm}%");
                            });
                        }
                        $subQuery->orWhereHas('laboratory', function ($labQuery) use ($searchTerm) {
                            $labQuery->where('name', 'like', "%{$searchTerm}%");
                        });
                        if ($includeLotSearch) {
                            $this->applyLotAndSupplierSearch($subQuery, 'like', "%{$searchTerm}%");
                        }
                    } else {
                        $words = explode(' ', $searchTerm);
                        $words = array_filter(array_map('trim', $words));
                        foreach ($words as $word) {
                            if (empty($word)) continue;
                            $wordPattern = "%{$word}%";
                            $subQuery->where(function ($wordQuery) use ($wordPattern, $word, $hasBarcodesTable, $includeLotSearch) {
                                // Para palabras numéricas: ID exacto; para el resto: LIKE
                                $wordQuery->where('name', 'like', $wordPattern)
                                    ->orWhere('active_ingredient', 'like', $wordPattern)
                                    ->orWhere('barcode', 'like', $wordPattern)
                                    ->orWhereHas('laboratory', function ($labQuery) use ($wordPattern) {
                                        $labQuery->where('name', 'like', $wordPattern);
                                    });
                                if ($hasBarcodesTable) {
                                    $wordQuery->orWhereHas('barcodes', function ($bQuery) use ($wordPattern) {
                                        $bQuery->where('barcode', 'like', $wordPattern);
                                    });
                                }
                                if ($includeLotSearch) {
                                    $this->applyLotAndSupplierSearch($wordQuery, 'like', $wordPattern);
                                }
                                if (ctype_digit($word)) {
                                    $wordQuery->orWhere('id', '=', (int) $word);
                                } else {
                                    $wordQuery->orWhere('id', 'like', $wordPattern);
                                }
                            });
                        }
                    }
                }
            });
        }

        if (!empty($filters['categoryId'])) {
            $query->where('category_id', $filters['categoryId']);
        }

        if (!empty($filters['laboratoryId'])) {
            $query->where('laboratory_id', $filters['laboratoryId']);
        }

        if (!empty($filters['is_psychotropic'])) {
            $query->where('psychotropic', $filters['is_psychotropic']);
        }

        if (!empty($filters['originId'])) {
            $query->where('origin_id', $filters['originId']);
        }

        if (!empty($filters['groupId'])) {
            $query->where('group_id', $filters['groupId']);
        }

        if (!empty($filters['supplierId']) && $this->hasTableOnQuery($query, 'product_suppliers')) {
            $query->whereHas('productSuppliers', function ($q) use ($filters) {
                $q->where('supplier_id', $filters['supplierId']);
            });
        }

        // Filtrar productos sin grupo o del grupo actual (útil para añadir productos a un grupo)
        if (!empty($filters['withoutGroupOrCurrentGroup'])) {
            $currentGroupId = $filters['withoutGroupOrCurrentGroup'];
            $query->where(function ($q) use ($currentGroupId) {
                $q->whereNull('group_id')
                    ->orWhere('group_id', $currentGroupId);
            });
        }
        // filtro de profitability is_locked
        if (!empty($filters['lockedValue']) && $this->hasTableOnQuery($query, 'product_profitability')) {

            switch ($filters['lockedValue']) {
                case 2:
                    $query->whereHas('profitability', function ($query) {
                        $query->where("is_locked", 1);
                    });
                    break;

                case 1:
                    $query->where(function ($q) {
                        $q->whereDoesntHave('profitability')
                            ->orWhereHas('profitability', function ($sub) {
                                $sub->where('is_locked', '!=', 1);
                            });
                    });
                    break;
            }
        }

        $hasStock = $filters['hasStock'] ?? null;

        if ($hasLotsTable) {
            if ($hasStock !== null) {
                $this->joinLotAggregates($query);
            }

            if ($hasStock === false) {
                // Sin stock: verificar que la suma de lotes sea 0
                $query->whereRaw('COALESCE(lot_sums.total_stock, 0) <= 0');
            } elseif ($hasStock === true) {
                // Con stock: verificar que la suma de lotes sea mayor que 0
                $query->whereRaw('COALESCE(lot_sums.total_stock, 0) > 0');
            }

            // Filtros de fecha de vencimiento para lotes activos con stock
            if (!empty($filters['startDate']) || !empty($filters['endDate'])) {
                $query->whereHas('lots', function ($lotQuery) use ($filters) {
                    $lotQuery->where('quantity', '>', 0); // Solo lotes con unidades activas

                    if (!empty($filters['startDate'])) {
                        $lotQuery->where('expiration_date', '>=', $filters['startDate']);
                    }
                    if (!empty($filters['endDate'])) {
                        $lotQuery->where('expiration_date', '<=', $filters['endDate']);
                    }
                });
            }
        }

        // Filtrar solo productos redundantes (is_scarce = true)
        if (!empty($filters['isScarce'])) {
            $query->where('is_scarce', true);
        }

        if (!empty($filters['onlyDeleted'])) {
            $query->onlyTrashed();
        }

        if (!empty($filters['product_type'])) {
            switch ($filters['product_type']) {
                case 'redundantes':
                    $query->where('is_scarce', true);
                    break;
                case 'col':
                    $query->where('is_colombian_origin', true);
                    break;
                case 'iva':
                    $query->where('iva', 1);
                    break;
                case 'exento':
                    $query->where(function ($q) {
                        $q->where('iva', 0)->orWhereNull('iva');
                    });
                    break;
                case 'novaventa':
                    $query->where('is_novaventa', true);
                    break;
                case 'eliminados':
                    $query->onlyTrashed();
                    break;
                case 'pvp':
                case 'ingredients':
                case 'mixed':
                    $this->applyRestaurantTypeFilter($query, $filters['product_type']);
                    break;
            }
        }

        if (!empty($filters['restaurant_type'])) {
            $this->applyRestaurantTypeFilter($query, $filters['restaurant_type']);
        }

        if (!empty($filters['low_reorder']) && $hasLotsTable) {
            $this->joinLotAggregates($query);
            $query->whereNotNull('products.reorder_point')
                ->where('products.reorder_point', '>', 0)
                ->whereRaw('COALESCE(lot_sums.total_stock, 0) <= products.reorder_point');
        }

        if (!empty($filters['requires_cold_chain'])) {
            $query->where('products.requires_cold_chain', 1);
        }

        if (!empty($filters['is_chronic'])) {
            $query->where('products.is_chronic', 1);
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== '' && $filters['is_active'] !== null) {
            $activeBool = filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($activeBool !== null) {
                $query->where('products.is_active', $activeBool ? 1 : 0);
            }
        }

        if (!empty($filters['psychotropic'])) {
            $query->where('products.psychotropic', 1);
        }

        // Filtros a nivel de lote (ubicación y estado) evaluados sobre el mismo lote con existencias
        $locationFilter = $filters['location_id'] ?? null;
        $lotStatusFilter = $filters['lot_status'] ?? null;

        if ($hasLotsTable && (!empty($locationFilter) || !empty($lotStatusFilter))) {
            $locationName = null;
            $withoutLocation = $locationFilter === 'without_location';

            if (!empty($locationFilter) && !$withoutLocation) {
                if (ctype_digit((string) $locationFilter)) {
                    $locationName = Schema::hasTable('locations')
                        ? DB::table('locations')->where('id', (int) $locationFilter)->value('name')
                        : null;
                } else {
                    $locationName = (string) $locationFilter;
                }
            }

            if (!empty($locationFilter) && !$withoutLocation && !$locationName) {
                $query->whereRaw('1 = 0');
            } else {
                $today = now()->toDateString();

                $query->whereHas('lots', function ($lotQuery) use ($locationName, $withoutLocation, $lotStatusFilter, $today) {
                    $lotQuery->where('product_lots.quantity', '>', 0);

                    if ($withoutLocation) {
                        $lotQuery->whereRaw("TRIM(COALESCE(product_lots.location, '')) = ''");
                    } elseif ($locationName) {
                        $lotQuery->where('product_lots.location', $locationName);
                    }

                    switch ($lotStatusFilter) {
                        case null:
                        case '':
                            break;
                        case 'available':
                            $lotQuery->where(function ($q) {
                                $q->where('product_lots.status', 'available')->orWhereNull('product_lots.status');
                            });
                            break;
                        case 'active':
                            $lotQuery->where(function ($q) {
                                $q->where('product_lots.status', 'available')->orWhereNull('product_lots.status');
                            })->where(function ($q) use ($today) {
                                $q->whereNull('product_lots.expiration_date')
                                    ->orWhere('product_lots.expiration_date', '>=', $today);
                            });
                            break;
                        case 'blocked':
                            $lotQuery->whereIn('product_lots.status', ['quarantine', 'recalled']);
                            break;
                        case 'expired_date':
                        case 'expired_or_past':
                            $lotQuery->where(function ($q) use ($today) {
                                $q->where('product_lots.status', 'expired')
                                    ->orWhere('product_lots.expiration_date', '<', $today);
                            });
                            break;
                        default:
                            $lotQuery->where('product_lots.status', $lotStatusFilter);
                            break;
                    }
                });
            }
        }

        if (!empty($filters['no_sales_days']) && (int) $filters['no_sales_days'] > 0) {
            $days = (int) $filters['no_sales_days'];
            $since = now()->subDays($days)->startOfDay()->toDateTimeString();
            $isRestaurant = Schema::hasTable('general_settings')
                && strtolower((string) (\App\Models\GeneralSetting::first()?->business_type ?? '')) === 'restaurant';

            $this->joinLotAggregates($query);
            $query->where(function ($q) {
                $q->where('products.is_active', 1)
                    ->orWhereNull('products.is_active')
                    ->orWhere('products.no_pvp', 1);
            })->whereRaw('COALESCE(lot_sums.total_stock, 0) > 0');

            if (Schema::hasTable('order_details') && Schema::hasTable('orders')) {
                $query->whereNotExists(function ($sub) use ($since) {
                    $sub->select(DB::raw(1))
                        ->from('order_details')
                        ->join('orders', 'orders.id', '=', 'order_details.order_id')
                        ->whereColumn('order_details.product_id', 'products.id')
                        ->whereNotIn('orders.status', [\App\Models\Order::CANCELLED, \App\Models\Order::ABANDONED])
                        ->whereRaw('COALESCE(orders.order_date, orders.created_at) >= ?', [$since]);
                });
            }

            if (Schema::hasTable('inventory_movements')) {
                $query->where(function ($q) use ($isRestaurant, $since) {
                    if (!$isRestaurant) {
                        $q->where('products.no_pvp', '!=', 1)
                            ->orWhereNull('products.no_pvp');
                    }
                    $q->orWhereNotExists(function ($sub) use ($since) {
                        $sub->select(DB::raw(1))
                            ->from('inventory_movements')
                            ->whereColumn('inventory_movements.product_id', 'products.id')
                            ->where('inventory_movements.quantity', '<', 0)
                            ->whereRaw('COALESCE(inventory_movements.movement_date, inventory_movements.created_at) >= ?', [$since]);
                    });
                });
            }
        }

        return $query;
    }

    /**
     * Aplica el filtro de tipo de producto de restaurante (pvp, ingredients, mixed).
     */
    private function applyRestaurantTypeFilter(Builder $query, string $type): void
    {
        switch ($type) {
            case 'pvp':
                $query->where('no_pvp', '!=', 1);
                break;
            case 'ingredients':
                $query->whereExists(function ($q) {
                    $q->select(DB::raw(1))
                        ->from('dish_ingredients')
                        ->whereColumn('dish_ingredients.product_id', 'products.id');
                });
                break;
            case 'mixed':
                $query->where('no_pvp', '!=', 1)
                    ->whereExists(function ($q) {
                        $q->select(DB::raw(1))
                            ->from('dish_ingredients')
                            ->whereColumn('dish_ingredients.product_id', 'products.id');
                    });
                break;
        }
    }

    /**
     * Agrega búsqueda por número de lote y nombre de proveedor en lotes o proveedores asociados.
     */
    private function applyLotAndSupplierSearch(Builder $query, string $operator, string $value): void
    {
        $query->orWhereHas('lots', function ($lotQuery) use ($operator, $value) {
            $lotQuery->where('lot_number', $operator, $value)
                ->orWhereHas('supplier', function ($supQuery) use ($operator, $value) {
                    $supQuery->where('name', $operator, $value);
                });
        })->orWhereHas('productSuppliers.supplier', function ($supQuery) use ($operator, $value) {
            $supQuery->where('name', $operator, $value);
        });
    }

    /**
     * Resuelve un filtro booleano aceptando múltiples nombres de parámetro (camelCase / snake_case).
     */
    private function resolveBooleanFilter(Request $request, array $keys): ?bool
    {
        foreach ($keys as $key) {
            if ($request->has($key) && $request->input($key) !== null && $request->input($key) !== '') {
                return filter_var($request->input($key), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            }
        }

        return null;
    }

    /**
     * Aplica la ordenación a la consulta de productos.
     */
    private function applySorting(Builder $query, ?string $sortBy, string $orderBy): Builder
    {
        /*if (empty($sortBy)) {
            return $query->orderBy('products.name', 'asc');
        }*/

        $sortBy = $sortBy ?? 'name';
        // Validar que orderBy sea 'asc' o 'desc' para seguridad
        $orderBy = in_array(strtolower($orderBy), ['asc', 'desc']) ? strtolower($orderBy) : 'asc';

        switch ($sortBy) {
            case 'laboratory':
            case 'laboratory.name':
                return $query->leftJoin('laboratories', 'products.laboratory_id', '=', 'laboratories.id')
                    ->orderBy('laboratories.name', $orderBy);

            case 'valid_stock':
            case 'stock_calculado':
            case 'quantity':
                if (!$this->hasTableOnQuery($query, 'product_lots')) {
                    return $query->orderBy('products.name', $orderBy);
                }
                // Ordenar por stock calculado desde el agregado pre-calculado (compatible con MySQL y SQLite)
                $this->joinLotAggregates($query);
                return $query->orderByRaw("COALESCE(lot_sums.total_stock, 0) $orderBy");

            case 'next_expiration':
            case 'expiration_date':
                if (!$this->hasTableOnQuery($query, 'product_lots')) {
                    return $query->orderBy('products.name', $orderBy);
                }
                // Ordenar por próximo vencimiento vigente usando lot_sums (compatible con MySQL y SQLite)
                $this->joinLotAggregates($query);
                return $query
                    ->orderByRaw('CASE WHEN lot_sums.next_expiration_date IS NULL THEN 1 ELSE 0 END ASC')
                    ->orderBy('lot_sums.next_expiration_date', $orderBy);

            case 'most_sold':
                return $query->orderByRaw("COALESCE((SELECT SUM(order_details.quantity) FROM order_details WHERE order_details.product_id = products.id), 0) $orderBy");

            case 'id':
                return $query->orderBy('products.id', $orderBy);
            case 'name':
            case 'product.name':
                return $query->orderBy('products.name', $orderBy);
            case 'created_at':
                return $query->orderBy('products.created_at', $orderBy);
            case 'unit_cost':
                // Ordenar por costo unitario como número decimal
                return $query->orderByRaw("CAST(products.unit_cost AS DECIMAL(10,2)) " . strtoupper($orderBy));
            case 'sale_price':
                // Ordenar por precio de venta como número decimal
                return $query->orderByRaw("CAST(products.sale_price AS DECIMAL(10,2)) " . strtoupper($orderBy));
            default:
                return $query->orderBy('products.name', $orderBy);
        }

        return $query;
    }

    public function searchBarcodeProduct(Request $request)
    {
        $barcode = trim((string) $request->barcode);
        $hasBarcodesTable = Schema::hasTable('product_barcodes');

        $product = Product::where(function ($q) use ($barcode, $hasBarcodesTable) {
                $q->where('barcode', $barcode);
                if ($hasBarcodesTable) {
                    $q->orWhereHas('barcodes', fn ($bQuery) => $bQuery->where('barcode', $barcode));
                }
            })
            ->where('no_pvp', '!=', 1)
            ->where(function ($q) {
                $q->where('products.is_sub_recipe', false)
                    ->orWhereNull('products.is_sub_recipe');
            })
            ->with(['laboratory', 'origin', 'category'])
            ->first();
        return $product;
    }
    /**
     * Método público principal que obtiene el constructor de consultas preparado.
     */
    public function getFilteredQuery(Request $request): Builder
    {
        $query = $this->getBaseQuery($request->boolean('lightweight'));

        $filters = [
            'q' => $request->q,
            'productId' => $request->productId ?? $request->product_id ?? $request->id,
            'categoryId' => $request->categoryId ?? $request->category_id,
            'laboratoryId' => $request->input('laboratoryId') ?? $request->input('laboratory_id'),
            'originId' => $request->input('originId') ?? $request->input('origin_id'),
            'groupId' => $request->input('groupId') ?? $request->input('group_id'),
            'supplierId' => $request->supplierId ?? $request->supplier_id,
            'withoutGroupOrCurrentGroup' => $request->withoutGroupOrCurrentGroup,
            'hasStock' => $this->resolveBooleanFilter($request, ['hasStock', 'has_stock']),
            'startDate' => $request->input('startDate') ?? $request->input('start_date'),
            'endDate' => $request->input('endDate') ?? $request->input('end_date'),
            'lockedValue' => $request->lockedValue,
            'is_psychotropic' => $request->is_psychotropic,
            'isStrictSearch' => filter_var($request->input('isStrictSearch') ?? $request->input('is_strict_search'), FILTER_VALIDATE_BOOLEAN),
            'include_lot_search' => filter_var($request->input('include_lot_search') ?? $request->input('includeLotSearch'), FILTER_VALIDATE_BOOLEAN),
            'isScarce'       => filter_var($request->get('isScarce'), FILTER_VALIDATE_BOOLEAN),
            'onlyDeleted'    => filter_var($request->get('onlyDeleted'), FILTER_VALIDATE_BOOLEAN),
            'product_type'   => $request->input('product_type') ?? $request->input('productType'),
            'restaurant_type'=> $request->input('restaurant_type') ?? $request->input('restaurantType'),
            'include_sub_recipes' => match ($request->input('subRecipesFilter') ?? $request->input('sub_recipes_filter')) {
                'only', 'all' => true,
                'exclude' => false,
                default => filter_var($request->get('include_sub_recipes'), FILTER_VALIDATE_BOOLEAN),
            },
            'is_sub_recipe' => match ($request->input('subRecipesFilter') ?? $request->input('sub_recipes_filter')) {
                'only' => true,
                'all' => null,
                'exclude' => false,
                default => $request->has('is_sub_recipe') ? filter_var($request->get('is_sub_recipe'), FILTER_VALIDATE_BOOLEAN) : null,
            },
            'null_barcodes'  => filter_var($request->get('null_barcodes'), FILTER_VALIDATE_BOOLEAN),
            'low_reorder'    => filter_var($request->input('low_reorder'), FILTER_VALIDATE_BOOLEAN),
            'requires_cold_chain' => filter_var($request->input('requires_cold_chain'), FILTER_VALIDATE_BOOLEAN),
            'is_chronic'     => filter_var($request->input('is_chronic'), FILTER_VALIDATE_BOOLEAN),
            'is_active'      => ($request->has('is_active') && $request->input('is_active') !== null && $request->input('is_active') !== '') ? $request->input('is_active') : null,
            'location_id'    => $request->input('location_id') ?? $request->input('locationId') ?? $request->input('location'),
            'lot_status'     => $request->input('status'),
            'psychotropic'   => filter_var($request->input('psychotropic'), FILTER_VALIDATE_BOOLEAN),
            'no_sales_days'  => $request->input('no_sales_days'),
        ];

        $this->applyFilters($query, $filters);
        $this->subColumn($query);
        $this->applySorting($query, $request->input('sortBy'), $request->input('orderBy', 'asc'));

        return $query;
    }

    public function getIncompleteProductsQuery(Request $request): Builder
    {
        $query = Product::query()
            ->select(['products.id', 'products.name', 'products.barcode', 'products.active_ingredient', 'products.presentation', 'products.unit_of_measure', 'products.photo_url', 'products.psychotropic', 'products.iva', 'products.no_pvp', 'products.sale_price', 'products.unit_cost', 'products.is_colombian_origin', 'products.laboratory_id', 'products.origin_id', 'products.category_id'])
            ->with([
                'laboratory:id,name',
                'origin:id,name',
                'category:id,name',
            ]);

        $this->joinLotAggregates($query)
            ->selectRaw('COALESCE(lot_sums.total_stock, 0) AS stock_calculado');

        $setting = \App\Models\GeneralSetting::first();
        $businessType = strtolower((string) ($setting?->business_type ?? ''));
        $vertical = (function_exists('tenancy') && tenancy()->initialized)
            ? strtolower((string) (tenancy()->tenant?->vertical ?? $businessType))
            : $businessType;
        $isGastro = $businessType === 'restaurant'
            || $vertical === 'restaurant';
        $hasDishIngredientsTable = Schema::hasTable('dish_ingredients');

        $query->where(function ($q) use ($isGastro, $hasDishIngredientsTable) {
            $q->whereNull('barcode')
                ->orWhereNull('laboratory_id');

            if (!$isGastro) {
                $q->orWhereNull('origin_id')
                  ->orWhere(function ($priceQ) {
                      $priceQ->where(function ($p) {
                          $p->whereNull('sale_price')
                            ->orWhere('sale_price', '<=', 0);
                      })->where(function ($np) {
                          $np->whereNull('no_pvp')
                            ->orWhere('no_pvp', false);
                      });
                  });
            } else {
                // En restaurant: excluir insumos (no_pvp o usados en dish_ingredients) para no inundar incompletos
                $q->orWhere(function ($priceQ) use ($hasDishIngredientsTable) {
                    $priceQ->where(function ($p) {
                        $p->whereNull('sale_price')
                          ->orWhere('sale_price', '<=', 0);
                    })->where(function ($np) {
                        $np->whereNull('no_pvp')
                          ->orWhere('no_pvp', false);
                    });

                    if ($hasDishIngredientsTable) {
                        $priceQ->whereNotExists(function ($ingQ) {
                            $ingQ->select(DB::raw(1))
                                ->from('dish_ingredients')
                                ->whereColumn('dish_ingredients.product_id', 'products.id');
                        });
                    }
                });
            }
        });

        $filters = [
            'q' => $request->q,
            'laboratoryId' => $request->laboratoryId,
            'originId' => $request->originId,
            'groupId' => $request->groupId,
            'lockedValue' => $request->lockedValue,
            'is_psychotropic' => $request->is_psychotropic,
            'hasStock' => $request->has('hasStock') ? filter_var($request->hasStock, FILTER_VALIDATE_BOOLEAN) : null,
            'startDate' => $request->startDate,
            'endDate' => $request->endDate,
            'isStrictSearch' => filter_var($request->get('isStrictSearch'), FILTER_VALIDATE_BOOLEAN),
            'product_type'   => $request->input('product_type') ?? $request->input('productType'),
        ];

        $this->applyFilters($query, $filters);
        $this->subColumn($query);
        $this->applySorting($query, $request->input('sortBy'), $request->input('orderBy', 'asc'));

        return $query;
    }

    public function getProductsWithoutLaboratoryQuery(Request $request): Builder
    {
        $query = $this->getBaseQuery();

        $filters = [
            'q' => $request->q,
            'originId' => $request->originId,
            'groupId' => $request->groupId,
            'lockedValue' => $request->lockedValue,
            'is_psychotropic' => $request->is_psychotropic,
            'hasStock' => $request->has('hasStock') ? filter_var($request->hasStock, FILTER_VALIDATE_BOOLEAN) : null,
            'startDate' => $request->startDate,
            'endDate' => $request->endDate,
            'isStrictSearch' => filter_var($request->get('isStrictSearch'), FILTER_VALIDATE_BOOLEAN),
            'null_laboratory' => true,
            'product_type'   => $request->input('product_type') ?? $request->input('productType'),
        ];

        $this->applyFilters($query, $filters);
        $this->subColumn($query);
        $this->applySorting($query, $request->input('sortBy'), $request->input('orderBy', 'asc'));

        return $query;
    }

    public function getProductsWithoutOriginQuery(Request $request): Builder
    {
        $query = $this->getBaseQuery();

        $filters = [
            'q' => $request->q,
            'laboratoryId' => $request->laboratoryId,
            'groupId' => $request->groupId,
            'lockedValue' => $request->lockedValue,
            'is_psychotropic' => $request->is_psychotropic,
            'hasStock' => $request->has('hasStock') ? filter_var($request->hasStock, FILTER_VALIDATE_BOOLEAN) : null,
            'startDate' => $request->startDate,
            'endDate' => $request->endDate,
            'isStrictSearch' => filter_var($request->get('isStrictSearch'), FILTER_VALIDATE_BOOLEAN),
            'null_origin' => true,
            'product_type'   => $request->input('product_type') ?? $request->input('productType'),
        ];

        $this->applyFilters($query, $filters);
        $this->subColumn($query);
        $this->applySorting($query, $request->input('sortBy'), $request->input('orderBy', 'asc'));

        return $query;
    }

    public function getProductsWithoutGroupQuery(Request $request): Builder
    {
        $query = Product::query()
            ->select(['products.id', 'products.name', 'products.active_ingredient', 'products.presentation', 'products.unit_of_measure', 'products.photo_url', 'products.psychotropic', 'products.iva', 'products.is_colombian_origin', 'products.laboratory_id', 'products.group_id'])
            ->with([
                'laboratory:id,name',
                'group:id,name',
            ]);

        // Solo cargar lotes y stock agregado cuando la tabla product_lots existe (ausente en master_catalog)
        if ($this->hasTableOnQuery($query, 'product_lots')) {
            $query->with([
                'lots' => function ($query) {
                    $query->select(['id', 'product_id', 'expiration_date', 'quantity'])
                          ->where('quantity', '>', 0);
                },
            ]);
            $this->joinLotAggregates($query)
                ->selectRaw('COALESCE(lot_sums.total_stock, 0) AS stock_calculado');
        } else {
            $query->selectRaw('0 AS stock_calculado');
        }

        $filters = [
            'q' => $request->q,
            'laboratoryId' => $request->laboratoryId,
            'originId' => $request->originId,
            'lockedValue' => $request->lockedValue,
            'is_psychotropic' => $request->is_psychotropic,
            'hasStock' => $request->has('hasStock') ? filter_var($request->hasStock, FILTER_VALIDATE_BOOLEAN) : null,
            'startDate' => $request->startDate,
            'endDate' => $request->endDate,
            'isStrictSearch' => filter_var($request->get('isStrictSearch'), FILTER_VALIDATE_BOOLEAN),
            'null_group' => true,
            'product_type'   => $request->input('product_type') ?? $request->input('productType'),
        ];

        $this->applyFilters($query, $filters);
        $this->subColumn($query);
        $this->applySorting($query, $request->input('sortBy'), $request->input('orderBy', 'asc'));

        return $query;
    }

    public function subColumn(Builder $query): Builder
    {
        $hasLotsTable = $this->hasTableOnQuery($query, 'product_lots');

        if ($hasLotsTable) {
            $this->joinLotAggregates($query);
        }

        $grammar = $query->getConnection()->getQueryGrammar();
        $columns = collect($query->getQuery()->columns ?? [])
            ->map(fn ($col) => $col instanceof \Illuminate\Contracts\Database\Query\Expression
                ? (string) $col->getValue($grammar)
                : (string) $col);

        if (!$columns->contains(fn (string $col): bool => str_contains($col, 'stock_calculado'))) {
            $query->selectRaw($hasLotsTable ? 'COALESCE(lot_sums.total_stock, 0) AS stock_calculado' : '0 AS stock_calculado');
        }

        if (!$columns->contains(fn (string $col): bool => str_contains($col, 'ultima_fecha_vencimiento'))) {
            $query->selectRaw($hasLotsTable ? 'lot_sums.max_expiration_date AS ultima_fecha_vencimiento' : 'NULL AS ultima_fecha_vencimiento');
        }

        return $query;
    }
    public function calculateInventoryValue(): float
    {
        $totalValue = Product::selectRaw('SUM(stock * unit_cost) as total_value')
            ->where('stock', '>', 0)
            ->where('unit_cost', '>', 0)
            ->where(function ($q) {
                $q->where('products.is_sub_recipe', false)
                    ->orWhereNull('products.is_sub_recipe');
            })
            ->value('total_value');

        return (float) ($totalValue ?? 0);
    }

    /**
     * Calcula los KPIs ligeros del catálogo de inventario con consultas agregadas (sin N+1).
     */
    public function getInventoryKpis(bool $canViewCost, bool $isMasterContext = false): array
    {
        $baseQuery = Product::query()
            ->whereNotNull('products.name')
            ->whereRaw("TRIM(products.name) NOT IN ('', '.')");

        $hasIsSubRecipeColumn = $this->hasColumnOnQuery($baseQuery, 'products', 'is_sub_recipe');
        if ($hasIsSubRecipeColumn) {
            $baseQuery->where(function ($q) {
                $q->where('products.is_sub_recipe', false)
                    ->orWhereNull('products.is_sub_recipe');
            });
        }

        $hasLotsTable = $this->hasTableOnQuery($baseQuery, 'product_lots');
        if ($hasLotsTable) {
            $this->joinLotAggregates($baseQuery);
        }

        $selects = [
            DB::raw('SUM(CASE WHEN products.is_active = 1 OR products.is_active IS NULL THEN 1 ELSE 0 END) as active_skus'),
            DB::raw($hasLotsTable ? 'SUM(CASE WHEN COALESCE(lot_sums.total_stock, 0) <= 0 THEN 1 ELSE 0 END) as out_of_stock' : '0 as out_of_stock'),
            DB::raw($hasLotsTable ? 'SUM(CASE WHEN products.reorder_point IS NOT NULL AND products.reorder_point > 0 AND COALESCE(lot_sums.total_stock, 0) <= products.reorder_point THEN 1 ELSE 0 END) as low_reorder' : '0 as low_reorder'),
        ];

        if ($canViewCost) {
            $selects[] = DB::raw($hasLotsTable ? 'SUM(CASE WHEN COALESCE(lot_sums.total_stock, 0) > 0 THEN COALESCE(lot_sums.total_stock, 0) * COALESCE(products.unit_cost, 0) ELSE 0 END) as inventory_value' : '0 as inventory_value');
        }

        $row = $baseQuery->select($selects)->first();

        $today = now()->toDateString();
        $limitDate = now()->addDays(60)->toDateString();

        $expiringSoon = 0;
        if ($hasLotsTable) {
            $expiringQuery = Product::query()
                ->whereNotNull('products.name')
                ->whereRaw("TRIM(products.name) NOT IN ('', '.')");

            if ($hasIsSubRecipeColumn) {
                $expiringQuery->where(function ($q) {
                    $q->where('products.is_sub_recipe', false)
                        ->orWhereNull('products.is_sub_recipe');
                });
            }

            $expiringSoon = (int) $expiringQuery
                ->whereExists(function ($sub) use ($today, $limitDate) {
                    $sub->select(DB::raw(1))
                        ->from('product_lots')
                        ->whereColumn('product_lots.product_id', 'products.id')
                        ->where('product_lots.quantity', '>', 0)
                        ->whereNotNull('product_lots.expiration_date')
                        ->whereDate('product_lots.expiration_date', '>=', $today)
                        ->whereDate('product_lots.expiration_date', '<=', $limitDate);
                })
                ->count();
        }

        return [
            'active_skus' => (int) ($row->active_skus ?? 0),
            'out_of_stock' => (int) ($row->out_of_stock ?? 0),
            'expiring_soon' => $expiringSoon,
            'low_reorder' => (int) ($row->low_reorder ?? 0),
            'inventory_value' => $canViewCost ? round((float) ($row->inventory_value ?? 0), 2) : null,
        ];
    }

    /**
     * Obtiene los últimos 50 cambios de costo y precio de un producto junto al resumen, respetando permisos.
     */
    public function getProductPriceHistory(Product $product, bool $canViewCost, bool $canViewPrice): array
    {
        if (!Schema::hasTable('product_price_histories')) {
            return [
                'data' => [],
                'summary' => null,
            ];
        }

        $relations = ['user:id,username'];
        if (Schema::hasColumn('product_price_histories', 'supplier_id')) {
            $relations[] = 'supplier:id,name';
        }

        $histories = $product->priceHistories()
            ->with($relations)
            ->limit(50)
            ->get();

        $rows = $histories->map(function ($row) use ($canViewCost, $canViewPrice) {
            $oldCost = $row->old_unit_cost !== null ? (float) $row->old_unit_cost : null;
            $newCost = $row->new_unit_cost !== null ? (float) $row->new_unit_cost : null;
            $oldPrice = $row->old_sale_price !== null ? (float) $row->old_sale_price : null;
            $newPrice = $row->new_sale_price !== null ? (float) $row->new_sale_price : null;

            $costDiffPct = ($canViewCost && $oldCost !== null && $oldCost > 0 && $newCost !== null)
                ? round((($newCost - $oldCost) / $oldCost) * 100, 2)
                : null;

            $priceDiffPct = ($canViewPrice && $oldPrice !== null && $oldPrice > 0 && $newPrice !== null)
                ? round((($newPrice - $oldPrice) / $oldPrice) * 100, 2)
                : null;

            $marginBefore = ($canViewCost && $canViewPrice && $oldPrice !== null && $oldPrice > 0)
                ? round((($oldPrice - ($oldCost ?? 0)) / $oldPrice) * 100, 2)
                : null;

            $marginAfter = ($canViewCost && $canViewPrice && $newPrice !== null && $newPrice > 0)
                ? round((($newPrice - ($newCost ?? 0)) / $newPrice) * 100, 2)
                : null;

            return [
                'id' => $row->id,
                'source' => $row->source ?? 'manual',
                'reference' => $row->reference ?? null,
                'supplier_id' => $row->supplier_id ?? null,
                'supplier_name' => $row->relationLoaded('supplier') ? $row->supplier?->name : null,
                'notes' => $row->notes,
                'created_at' => $row->created_at?->toISOString(),
                'user' => $row->user ? [
                    'id' => $row->user->id,
                    'name' => $row->user->username ?? $row->user->name,
                ] : null,
                'old_unit_cost' => $canViewCost ? $oldCost : null,
                'new_unit_cost' => $canViewCost ? $newCost : null,
                'cost_diff_pct' => $costDiffPct,
                'old_sale_price' => $canViewPrice ? $oldPrice : null,
                'new_sale_price' => $canViewPrice ? $newPrice : null,
                'price_diff_pct' => $priceDiffPct,
                'margin_before' => $marginBefore,
                'margin_after' => $marginAfter,
            ];
        })->all();

        $summary = null;

        if ($canViewCost) {
            $summaryRelations = Schema::hasColumn('product_price_histories', 'supplier_id')
                ? ['supplier:id,name']
                : [];

            $lowest = $product->priceHistories()
                ->with($summaryRelations)
                ->whereNotNull('new_unit_cost')
                ->where('new_unit_cost', '>', 0)
                ->reorder('new_unit_cost', 'asc')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();

            $highest = $product->priceHistories()
                ->with($summaryRelations)
                ->whereNotNull('new_unit_cost')
                ->where('new_unit_cost', '>', 0)
                ->reorder('new_unit_cost', 'desc')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();

            $latestTwo = $product->priceHistories()
                ->whereNotNull('new_unit_cost')
                ->limit(2)
                ->get(['new_unit_cost']);

            $lastVariationPct = null;
            if ($latestTwo->count() === 2) {
                $latestCost = (float) $latestTwo[0]->new_unit_cost;
                $previousCost = (float) $latestTwo[1]->new_unit_cost;
                if ($previousCost > 0) {
                    $lastVariationPct = round((($latestCost - $previousCost) / $previousCost) * 100, 2);
                }
            }

            if ($lowest !== null || $highest !== null || $lastVariationPct !== null) {
                $summary = [
                    'lowest_cost' => $lowest ? [
                        'cost' => round((float) $lowest->new_unit_cost, 4),
                        'supplier_name' => $lowest->relationLoaded('supplier') ? $lowest->supplier?->name : null,
                        'date' => $lowest->created_at?->toISOString(),
                        'reference' => $lowest->reference ?? null,
                    ] : null,
                    'highest_cost' => $highest ? [
                        'cost' => round((float) $highest->new_unit_cost, 4),
                        'supplier_name' => $highest->relationLoaded('supplier') ? $highest->supplier?->name : null,
                        'date' => $highest->created_at?->toISOString(),
                        'reference' => $highest->reference ?? null,
                    ] : null,
                    'last_cost_variation_pct' => $lastVariationPct,
                ];
            }
        }

        return [
            'data' => $rows,
            'summary' => $summary,
        ];
    }

    public function getFilteredQueryForProfitability(Request $request): Builder
    {
        $query = Product::query()
            ->select('products.*')
            ->with(['laboratory:id,name', 'category:id,name', 'category.profitability', 'profitability']);

        $hasStockVal = $request->hasStock;
        if ($hasStockVal === 'true' || $hasStockVal === '1') {
            $hasStock = true;
        } elseif ($hasStockVal === 'false' || $hasStockVal === '0') {
            $hasStock = false;
        } else {
            $hasStock = null;
        }

        $filters = [
            'q' => $request->q,
            'productId' => $request->productId ?? $request->product_id ?? $request->id,
            'categoryId' => $request->categoryId,
            'laboratoryId' => $request->laboratoryId,
            'originId' => $request->originId,
            'hasStock' => $hasStock,
            'lockedValue' => $request->lockedValue,
            'startDate' => $request->startDate,
            'endDate' => $request->endDate,
        ];

        $query = $this->applyFilters($query, $filters);

        $sortBy = $request->input('sortBy');
        $orderBy = $request->input('orderBy', 'asc');

        if (!empty($sortBy)) {
            if ($sortBy === 'profitability') {
                $query->leftJoin('product_profitability', 'products.id', '=', 'product_profitability.product_id')
                    ->orderBy(DB::raw('COALESCE(product_profitability.profitability_percentage, 0)'), $orderBy)
                    ->select('products.*');
            } else {
                $query->orderBy($sortBy, $orderBy);
            }
        } else {
            $query->orderBy('products.id', 'desc');
        }

        return $query;
    }

    /**
     * Adjunta en lote la URL de imagen desde master_catalog por barcode para productos locales sin foto.
     *
     * @param iterable<int, mixed> $products
     */
    public static function attachMasterPhotos(iterable $products): void
    {
        $items = collect($products)->filter();
        if ($items->isEmpty()) {
            return;
        }

        $barcodes = $items
            ->filter(fn ($p) => empty($p->photo_url) && is_string($p->barcode ?? null) && trim((string) $p->barcode) !== '')
            ->map(fn ($p) => trim((string) $p->barcode))
            ->unique()
            ->values()
            ->all();

        if (empty($barcodes)) {
            return;
        }

        try {
            if (!\Illuminate\Support\Facades\Schema::connection('master_catalog')->hasTable('products')) {
                return;
            }

            $masterBaseUrl = (app()->bound('request') && request()->getHost() !== '')
                ? rtrim(request()->getSchemeAndHttpHost(), '/')
                : rtrim((string) config('app.url'), '/');

            $masterPhotos = \Illuminate\Support\Facades\DB::connection('master_catalog')
                ->table('products')
                ->select(['barcode', 'photo_url'])
                ->whereIn('barcode', $barcodes)
                ->whereNotNull('photo_url')
                ->where('photo_url', '!=', '')
                ->get()
                ->map(function ($p) use ($masterBaseUrl) {
                    $url = trim((string) $p->photo_url);
                    if (!str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')) {
                        $cleanPath = ltrim($url, '/');
                        if (str_starts_with($cleanPath, 'storage/')) {
                            $cleanPath = substr($cleanPath, 8);
                        }
                        $url = $masterBaseUrl . '/storage/' . $cleanPath;
                    }
                    $p->photo_url = $url;

                    return $p;
                })
                ->keyBy(fn ($p) => trim((string) $p->barcode));

            foreach ($items as $item) {
                if (empty($item->photo_url) && !empty($item->barcode)) {
                    $bc = trim((string) $item->barcode);
                    $item->master_photo_url = $masterPhotos->get($bc)?->photo_url ?? null;
                }
            }
        } catch (\Throwable) {
            // Ignorar si no existe conexión master_catalog
        }
    }

    /**
     * Busca un producto por ID para el listado principal, aplicando contexto maestro o tenant.
     */
    public function findByIdForListing(int $productId, bool $includeSubRecipes, bool $isMasterContext): ?Product
    {
        $productQuery = Product::query()->where('id', $productId);
        $hasLotsTable = $this->hasTableOnQuery($productQuery, 'product_lots');

        $with = ['category', 'laboratory', 'origin', 'group'];
        if ($this->hasTableOnQuery($productQuery, 'product_profitability')) {
            $with[] = 'profitability';
        }
        if ($hasLotsTable) {
            $with[] = 'lots';
        }
        if ($this->hasTableOnQuery($productQuery, 'product_suppliers')) {
            $with[] = 'productSuppliers:id,product_id,supplier_id';
        }
        if ($this->hasTableOnQuery($productQuery, 'product_variants')) {
            $with[] = 'variants';
        }
        if ($this->hasTableOnQuery($productQuery, 'product_barcodes')) {
            $with[] = 'barcodes:id,product_id,barcode,label';
        }

        $productQuery->with($with);

        if (!$includeSubRecipes && $this->hasColumnOnQuery($productQuery, 'products', 'is_sub_recipe')) {
            $productQuery->where(function ($q) {
                $q->where('is_sub_recipe', false)->orWhereNull('is_sub_recipe');
            });
        }

        $product = $productQuery->first();
        if (!$product) {
            return null;
        }

        $product->stock_calculado = $hasLotsTable ? $product->lots->sum('quantity') : 0;
        if ($isMasterContext) {
            app(MasterCatalogBranchService::class)->attachActiveBranches([$product]);
            app(MasterCatalogSupplierService::class)->attachSupplierAvailability([$product]);
        } else {
            self::attachMasterPhotos([$product]);
        }

        return $product;
    }

    /**
     * Prepara la consulta optimizada para exportación aprovechando lot_sums.
     */
    public function getExportQuery(Request $request, bool $canViewCost, bool $canViewPrice = true): Builder
    {
        $query = $this->getFilteredQuery($request);

        $selectCols = [
            'products.id',
            'products.barcode',
            'products.name',
            'products.active_ingredient',
            'products.presentation',
            'products.unit_of_measure',
            'products.no_pvp',
            'products.laboratory_id',
            'products.group_id',
            'products.category_id',
            'products.psychotropic',
            'products.requires_cold_chain',
            'products.reorder_point',
            DB::raw('COALESCE(lot_sums.total_stock, 0) as stock_calculado'),
            'lot_sums.min_expiration_date as next_expiration_date',
        ];
        if ($canViewCost) {
            $selectCols[] = 'products.unit_cost';
        }
        if ($canViewPrice) {
            $selectCols[] = 'products.sale_price';
        }

        return $query->select($selectCols)
            ->with(['laboratory:id,name', 'group:id,name', 'category:id,name'])
            ->without(['lots', 'origin', 'profitability', 'variants', 'barcodes', 'productSuppliers']);
    }

    /**
     * Calcula el resumen de stock físico y bruto de un producto.
     */
    public function getPhysicalStockSummary(Product $product): array
    {
        $rawStock = (float) $product->lots()->sum('quantity');

        // Para auditoría y conteos físicos, las existencias reales no pueden ser negativas.
        return [
            'stock' => max(0.0, $rawStock),
            'raw_stock' => $rawStock,
        ];
    }

    /**
     * Calcula el siguiente número correlativo de lote compatible con MySQL y SQLite.
     */
    public function getNextLotNumber(Product $product): string
    {
        $lotNumbers = ProductLot::where('product_id', $product->id)
            ->orderByDesc('id')
            ->pluck('lot_number');

        $maxNumeric = null;
        foreach ($lotNumbers as $lotNumber) {
            $trimmed = trim((string) $lotNumber);
            if ($trimmed !== '' && ctype_digit($trimmed)) {
                $num = (int) $trimmed;
                if ($maxNumeric === null || $num > $maxNumeric) {
                    $maxNumeric = $num;
                }
            }
        }

        if ($maxNumeric !== null) {
            return (string) ($maxNumeric + 1);
        }

        $lastLot = $lotNumbers->first();
        if ($lastLot !== null && is_numeric($lastLot)) {
            return (string) (((int) $lastLot) + 1);
        }

        return '1';
    }

    /**
     * Obtiene productos para autocomplete (packs y recetas), manteniendo compatibilidad con dishes.vue.
     */
    public function getAutocompleteProducts(?string $term, bool $includeSubRecipes): Collection
    {
        $q = trim((string) $term);
        $with = [
            'lots' => fn ($lotQuery) => $lotQuery->where('quantity', '>', 0)->orderBy('expiration_date', 'asc'),
            'laboratory',
        ];
        if (Schema::hasTable('product_variants')) {
            $with[] = 'variants:id,product_id,sku,barcode,attribute_type,attribute_value';
        }

        $query = Product::with($with);

        if (!$includeSubRecipes) {
            $query->where(function ($subQ) {
                $subQ->where('is_sub_recipe', false)->orWhereNull('is_sub_recipe');
            });
        }

        if ($q !== '') {
            $query->where(function ($queryBuilder) use ($q) {
                $queryBuilder->where('name', 'like', "%{$q}%")
                    ->orWhere('active_ingredient', 'like', "%{$q}%")
                    ->orWhere('barcode', 'like', "%{$q}%");
            });
        }

        $products = $query->orderBy('name', 'asc')
            ->limit(50)
            ->get();

        $formattedProducts = $products->map(function ($product) {
            $activeLots = $product->lots;
            $nextLot = $activeLots->first();

            $unitCost = (float) $product->unit_cost;
            $isSubRecipe = (bool) $product->is_sub_recipe;

            if ($unitCost <= 0) {
                $lotWithCost = $activeLots->first(fn ($l) => (float) $l->unit_cost > 0);
                if ($lotWithCost) {
                    $unitCost = (float) $lotWithCost->unit_cost;
                }
            }

            return [
                'id' => $product->id,
                'is_base_dish' => false,
                'is_sub_recipe' => $isSubRecipe,
                'name' => $product->name,
                'active_ingredient' => $product->active_ingredient,
                'presentation' => $product->presentation ?: 1,
                'unit_of_measure' => $product->unit_of_measure ?: 'und',
                'stock' => $product->stock,
                'available_stock' => $activeLots->sum('quantity'),
                'sale_price' => (float) ($product->sale_price ?: $unitCost),
                'unit_cost' => $unitCost,
                'next_expiration' => $nextLot ? $this->formatLotDate($nextLot->expiration_date) : null,
                'expiration_status' => $this->getExpirationStatus($nextLot),
                'laboratory' => $product->laboratory ? $product->laboratory->name : null,
                'formatted_details' => $product->formatted_details,
                'has_stock' => $product->stock > 0,
                'is_available' => true,
                'variants' => $product->relationLoaded('variants')
                    ? $product->variants->map(fn ($variant) => [
                        'id' => $variant->id,
                        'product_id' => $variant->product_id,
                        'sku' => $variant->sku,
                        'barcode' => $variant->barcode,
                        'attribute_type' => $variant->attribute_type,
                        'attribute_value' => $variant->attribute_value,
                    ])->values()
                    : [],
                'lots' => $activeLots
                    ->values()
                    ->map(function ($lot) {
                        return [
                            'id' => $lot->id,
                            'lot_number' => $lot->lot_number,
                            'expiration_date' => $this->formatLotDate($lot->expiration_date),
                            'quantity' => $lot->quantity,
                            'is_expiring_soon' => $lot->is_expiring_soon,
                            'expiration_status' => $this->getLotExpirationStatus($lot),
                        ];
                    }),
            ];
        });

        // Deduplicar solo si comparten el mismo nombre normalizado y el mismo tipo (insumo o sub-receta)
        $groupedByNameAndType = $formattedProducts->groupBy(function ($item) {
            $normName = strtolower(trim(preg_replace('/\s+/', ' ', (string) $item['name'])));
            $typeFlag = !empty($item['is_sub_recipe']) ? 'sub' : 'raw';

            return $normName . '|' . $typeFlag;
        });

        return $groupedByNameAndType->map(fn ($group) => $group->first())->values();
    }

    /**
     * Obtiene el catálogo completo de productos vendibles para TPV (/productsAll) evitando N+1.
     */
    public function getProductsForPos(): Collection
    {
        $products = Product::where('no_pvp', '!=', 1)
            ->where(function ($q) {
                $q->where('is_sub_recipe', false)->orWhereNull('is_sub_recipe');
            })
            ->with(['laboratory', 'category', 'lots'])
            ->withSum('lots as stock_calculado', 'quantity')
            ->orderBy('name', 'asc')
            ->get();

        $copRate = (float) app(ResourceService::class)->getExchangeRate('COP');

        return $products->map(fn (Product $product) => $this->formatProductResponse($product, $copRate));
    }

    /**
     * Obtiene productos con lotes próximos a expirar (3 meses) formateados.
     */
    public function getExpiringSoonProducts(): Collection
    {
        $products = Product::with(['lots', 'laboratory', 'category'])
            ->whereHas('lots', function ($query) {
                $query->where('quantity', '>', 0)
                    ->where('expiration_date', '<=', now()->addMonths(3))
                    ->where('expiration_date', '>', now());
            })
            ->orderBy('name', 'asc')
            ->get();

        $copRate = (float) app(ResourceService::class)->getExchangeRate('COP');

        return $products->map(fn (Product $product) => $this->formatProductResponse($product, $copRate));
    }

    /**
     * Formatea la respuesta del producto usando los lotes ya cargados (sin consultas N+1).
     */
    public function formatProductResponse(Product $product, ?float $copRate = null): array
    {
        $rate = $copRate ?? (float) app(ResourceService::class)->getExchangeRate('COP');

        $availableLots = $product->lots
            ->filter(fn ($lot) => (float) $lot->quantity > 0)
            ->sortBy('expiration_date')
            ->values();

        $nextExpiringLot = $availableLots->first();
        $availableStock = $availableLots->sum('quantity');

        return [
            'id' => $product->id,
            'name' => $product->name,
            'active_ingredient' => $product->active_ingredient,
            'presentation' => $product->presentation,
            'unit_of_measure' => $product->unit_of_measure,
            'formatted_details' => $product->formatted_details,
            'stock' => $product->stock_calculado ?? 0,
            'available_stock' => $availableStock,
            'sale_price' => (float) $product->sale_price,
            'designated_price' => $product->designated_price !== null ? (float) $product->designated_price : null,
            'designated_price_cop' => $product->designated_price_cop !== null ? (float) $product->designated_price_cop : null,
            'price_cop' => (float) $product->price_cop,
            'price_bs' => (float) $product->price_bs,
            'unit_cost' => (float) $product->unit_cost,
            'sale_price_cop' => (float) $product->price_cop,
            'unit_cost_cop' => (float) (ceil($product->unit_cost * $rate / 100) * 100),
            'barcode' => $product->barcode,
            'next_expiration' => $nextExpiringLot ? $this->formatLotDate($nextExpiringLot->expiration_date) : null,
            'expiration_status' => $this->getExpirationStatus($nextExpiringLot),
            'has_expiring_lots' => $availableLots->where('is_expiring_soon', true)->isNotEmpty(),
            'lots' => $availableLots->map(function ($lot) {
                return [
                    'id' => $lot->id,
                    'lot_number' => $lot->lot_number,
                    'expiration_date' => $this->formatLotDate($lot->expiration_date),
                    'quantity' => $lot->quantity,
                    'location' => $lot->location,
                    'is_expiring_soon' => $lot->is_expiring_soon,
                    'months_to_expiration' => $lot->months_to_expiration,
                    'expiration_status' => $this->getLotExpirationStatus($lot),
                ];
            })->values(),
            'laboratory' => $product->laboratory ? [
                'id' => $product->laboratory->id,
                'name' => $product->laboratory->name,
            ] : null,
            'category' => $product->category ? [
                'id' => $product->category->id,
                'name' => $product->category->name,
            ] : null,
            'photo_url' => $product->photo_url,
            'psychotropic' => (bool) $product->psychotropic,
            'is_active' => (bool) $product->is_active,
            'has_stock' => $availableStock > 0,
            'is_available' => $product->is_active && $availableStock > 0,
            'created_at' => $product->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $product->updated_at?->format('Y-m-d H:i:s'),
        ];
    }

    private function formatLotDate(mixed $date): ?string
    {
        if (!$date) {
            return null;
        }

        return $date instanceof \DateTimeInterface
            ? $date->format('Y-m-d')
            : Carbon::parse($date)->format('Y-m-d');
    }

    /**
     * Determinar el estado de expiración del producto.
     */
    private function getExpirationStatus($lot): string
    {
        if (!$lot) {
            return 'no-expiration';
        }

        $monthsToExpire = $lot->months_to_expiration;

        if ($monthsToExpire <= 1) {
            return 'expiring-soon';
        }
        if ($monthsToExpire <= 3) {
            return 'expiring';
        }

        return 'good';
    }

    /**
     * Determinar el estado de expiración de un lote específico.
     */
    private function getLotExpirationStatus($lot): string
    {
        if (!$lot) {
            return 'no-expiration';
        }

        $expirationDate = $lot->expiration_date instanceof \DateTimeInterface
            ? Carbon::instance($lot->expiration_date)
            : Carbon::parse($lot->expiration_date);

        if ($expirationDate->isPast()) {
            return 'expired';
        }

        $monthsToExpire = $expirationDate->diffInMonths(now());

        if ($monthsToExpire <= 1) {
            return 'expiring-soon';
        }
        if ($monthsToExpire <= 3) {
            return 'expiring';
        }

        return 'good';
    }
}
