<?php

declare(strict_types=1);

namespace App\Services\Products;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProductQueryService
{
    /**
     * Prepara la consulta base para los productos.
     */
    private function getBaseQuery(): Builder
    {
        $with = [
            'category:id,name',
            'laboratory:id,name',
            'origin:id,name',
            'group:id,name',
            'profitability:id,product_id,profitability_percentage,is_locked',
            'lots' => function ($query) {
                $query->select(['id', 'product_id', 'lot_number', 'expiration_date', 'quantity', 'location'])
                      ->where('quantity', '>', 0)
                      ->orderBy('expiration_date', 'asc');
            },
        ];

        if (Schema::hasTable('product_variants')) {
            $with[] = 'variants';
        }

        $query = Product::query()
            ->select('products.*')
            ->with($with);

        return $this->joinLotAggregates($query)
            ->selectRaw('COALESCE(lot_sums.total_stock, 0) AS stock_calculado');
    }

    /**
     * Une una subconsulta pre-agrupada de lotes por producto (stock total y última fecha de vencimiento)
     * evitando duplicar el join si ya fue aplicado al constructor de consultas.
     */
    private function joinLotAggregates(Builder $query): Builder
    {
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

        $lotAggregates = DB::table('product_lots')
            ->select([
                'product_id',
                DB::raw('SUM(quantity) as total_stock'),
                DB::raw('MAX(expiration_date) as max_expiration_date'),
            ])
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
        // Excluir sub-recetas por defecto salvo solicitud explícita
        if (empty($filters['include_sub_recipes']) && empty($filters['is_sub_recipe'])) {
            $query->where(function ($q) {
                $q->where('products.is_sub_recipe', false)
                    ->orWhereNull('products.is_sub_recipe');
            });
        } elseif (!empty($filters['is_sub_recipe'])) {
            $query->where('products.is_sub_recipe', true);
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

            $hasVariantsTable = Schema::hasTable('product_variants');
            $hasVariantsSkuCol = $hasVariantsTable && Schema::hasColumn('product_variants', 'sku');

            $query->where(function ($subQuery) use ($searchTerm, $isStrictSearch, $hasVariantsTable, $hasVariantsSkuCol) {

                if ($isStrictSearch) {
                    // Búsqueda estricta: usar REGEXP con límites de palabra para coincidencias exactas
                    // Esto evita que "loratadina" coincida con "desloratadina"
                    $escapedTerm = preg_quote($searchTerm, '/');
                    $pattern = "(^|[^a-zA-Z0-9]){$escapedTerm}([^a-zA-Z0-9]|$)";
                    $subQuery->whereRaw("name REGEXP ?", [$pattern])
                        ->orWhereRaw("active_ingredient REGEXP ?", [$pattern])
                        ->orWhere('barcode', '=', $searchTerm)
                        ->orWhere('id', '=', $searchTerm);
                    if ($hasVariantsTable) {
                        $subQuery->orWhereHas('variants', function ($vQuery) use ($searchTerm) {
                            $vQuery->where('barcode', '=', $searchTerm);
                        });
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
                        $subQuery->orWhereHas('laboratory', function ($labQuery) use ($searchTerm) {
                            $labQuery->where('name', 'like', "%{$searchTerm}%");
                        });
                    } else {
                        $words = explode(' ', $searchTerm);
                        $words = array_filter(array_map('trim', $words));
                        foreach ($words as $word) {
                            if (empty($word)) continue;
                            $wordPattern = "%{$word}%";
                            $subQuery->where(function ($wordQuery) use ($wordPattern, $word) {
                                // Para palabras numéricas: ID exacto; para el resto: LIKE
                                $wordQuery->where('name', 'like', $wordPattern)
                                    ->orWhere('active_ingredient', 'like', $wordPattern)
                                    ->orWhere('barcode', 'like', $wordPattern)
                                    ->orWhereHas('laboratory', function ($labQuery) use ($wordPattern) {
                                        $labQuery->where('name', 'like', $wordPattern);
                                    });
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

        if (!empty($filters['supplierId'])) {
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
        if (!empty($filters['lockedValue'])) {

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

        // Filtrar solo productos redundantes (is_scarce = true)
        if (!empty($filters['isScarce'])) {
            $query->where('is_scarce', true);
        }

        if (!empty($filters['onlyDeleted'])) {
            $query->withoutGlobalScope('not_deleted')->where('is_deleted', true);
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
                    $query->withoutGlobalScope('not_deleted')->where('is_deleted', true);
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
                return $query->join('laboratories', 'products.laboratory_id', '=', 'laboratories.id')
                    ->orderBy('laboratories.name', $orderBy);

            case 'valid_stock':
            case 'stock_calculado':
                // Ordenar por stock calculado desde el agregado pre-calculado (compatible con MySQL y SQLite)
                $this->joinLotAggregates($query);
                return $query->orderByRaw("COALESCE(lot_sums.total_stock, 0) $orderBy");

            case 'next_expiration':
                $subQuery = '(SELECT MIN(expiration_date) FROM product_lots WHERE product_lots.product_id = products.id AND product_lots.expiration_date >= CURDATE())';
                return $query->orderByRaw("($subQuery) IS NULL, ($subQuery) $orderBy");

            case 'most_sold':
                return $query->orderByRaw("COALESCE((SELECT SUM(order_details.quantity) FROM order_details WHERE order_details.product_id = products.id), 0) $orderBy");

            case 'id':
                return $query->orderBy('products.id', $orderBy);
            case 'name':
            case 'product.name':
                return $query->orderBy('products.name', $orderBy);
            case 'created_at':
                return $query->orderBy('created_at', $orderBy);
                break;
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
        $product = Product::where('barcode', $request->barcode)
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
        $query = $this->getBaseQuery();

        $filters = [
            'q' => $request->q,
            'productId' => $request->productId ?? $request->product_id ?? $request->id,
            'categoryId' => $request->categoryId ?? $request->category_id,
            'laboratoryId' => $request->laboratoryId,
            'originId' => $request->originId,
            'groupId' => $request->groupId,
            'supplierId' => $request->supplierId ?? $request->supplier_id,
            'withoutGroupOrCurrentGroup' => $request->withoutGroupOrCurrentGroup,
            'hasStock' => $request->has('hasStock') ? filter_var($request->hasStock, FILTER_VALIDATE_BOOLEAN) : null,
            'startDate' => $request->startDate,
            'endDate' => $request->endDate,
            'lockedValue' => $request->lockedValue,
            'is_psychotropic' => $request->is_psychotropic,
            'isStrictSearch' => filter_var($request->get('isStrictSearch'), FILTER_VALIDATE_BOOLEAN),
            'isScarce'       => filter_var($request->get('isScarce'), FILTER_VALIDATE_BOOLEAN),
            'onlyDeleted'    => filter_var($request->get('onlyDeleted'), FILTER_VALIDATE_BOOLEAN),
            'product_type'   => $request->input('product_type') ?? $request->input('productType'),
            'restaurant_type'=> $request->input('restaurant_type') ?? $request->input('restaurantType'),
            'include_sub_recipes' => filter_var($request->get('include_sub_recipes'), FILTER_VALIDATE_BOOLEAN),
            'is_sub_recipe'  => $request->has('is_sub_recipe') ? filter_var($request->get('is_sub_recipe'), FILTER_VALIDATE_BOOLEAN) : null,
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
        $isGastro = in_array($businessType, ['restaurant', 'fast_food'], true)
            || in_array($vertical, ['restaurant', 'fast_food'], true);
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
                // En restaurant / fast_food: excluir insumos (no_pvp o usados en dish_ingredients) para no inundar incompletos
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
            'is_pending' => true,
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
                'lots' => function ($query) {
                    $query->select(['id', 'product_id', 'expiration_date', 'quantity'])
                          ->where('quantity', '>', 0);
                },
            ]);

        $this->joinLotAggregates($query)
            ->selectRaw('COALESCE(lot_sums.total_stock, 0) AS stock_calculado');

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
        $this->joinLotAggregates($query);

        $grammar = $query->getConnection()->getQueryGrammar();
        $columns = collect($query->getQuery()->columns ?? [])
            ->map(fn ($col) => $col instanceof \Illuminate\Contracts\Database\Query\Expression
                ? (string) $col->getValue($grammar)
                : (string) $col);

        if (!$columns->contains(fn (string $col): bool => str_contains($col, 'stock_calculado'))) {
            $query->selectRaw('COALESCE(lot_sums.total_stock, 0) AS stock_calculado');
        }

        if (!$columns->contains(fn (string $col): bool => str_contains($col, 'ultima_fecha_vencimiento'))) {
            $query->selectRaw('lot_sums.max_expiration_date AS ultima_fecha_vencimiento');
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

            $masterBaseUrl = rtrim((string) config('app.url'), '/');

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
}
