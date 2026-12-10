<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProductRepository
{
    /** Estados de orden que representan ventas efectivas reflejadas en Kardex. */
    private const VALID_SALE_ORDER_STATUSES = ['Completed', 'closed', 'Closed', 'paid'];
    private const VALID_SALE_ORDER_STATUSES_SQL = "'Completed', 'closed', 'Closed', 'paid'";

    private string $subConsultaParaCalcularStockPorLotes;

    /**
     * Subconsulta que detecta si un producto tiene lotes con stock > 0
     * cuya fecha de vencimiento es menor o igual a 120 días desde hoy.
     * Retorna 1 (bloqueado) o 0 (libre para comprar).
     */
    private string $subConsultaBloqueoVencimiento;

    public function __construct()
    {
        $this->subConsultaParaCalcularStockPorLotes = "COALESCE((SELECT SUM(quantity) FROM product_lots WHERE product_lots.product_id = products.id), 0)";

        // Subconsulta compatible con MySQL y SQLite (tests)
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        if ($isSqlite) {
            $this->subConsultaBloqueoVencimiento = "EXISTS (
                SELECT 1 FROM product_lots
                WHERE product_lots.product_id = products.id
                AND product_lots.quantity > 0
                AND product_lots.expiration_date IS NOT NULL
                AND product_lots.expiration_date <= DATE('now', '+120 days')
            )";
        } else {
            $this->subConsultaBloqueoVencimiento = "EXISTS (
                SELECT 1 FROM product_lots
                WHERE product_lots.product_id = products.id
                AND product_lots.quantity > 0
                AND product_lots.expiration_date IS NOT NULL
                AND product_lots.expiration_date <= DATE_ADD(CURDATE(), INTERVAL 120 DAY)
            )";
        }
    }

    public function consultProductById(int $id): ?Product
    {
        return Product::find($id);
    }

    public function consultarTodosLosProductOrdenaPor($sortBy = "name", $orderBy = "ASC")
    {
        return Cache::remember("all_products_id_name_{$sortBy}_{$orderBy}", 300, function () use ($sortBy, $orderBy) {
            return DB::table('products')
                ->select(['id', 'name'])
                ->orderBy($sortBy, $orderBy)
                ->get();
        });
    }

    public function builerFiltrarProductforStock($filtros): Builder
    {
        $viewType = $filtros["viewType"] ?? "individual";
        $isGroup = $viewType === "group";

        $days = $filtros["days"] ?? 30;
        $timeZone = new \DateTimeZone(config("app.timezone"));
        $dateToday = new \DateTime("now", $timeZone);
        $previousDate = new \DateTime("now", $timeZone);
        $previousDate->modify("-" . $days . " days");
        
        $dateTodayStr = $filtros["dateToday"] ?? $dateToday->format("Y-m-d H:i:s");
        $previousDateStr = $filtros["previousDate"] ?? $previousDate->format("Y-m-d");

        $isRestaurant = \App\Models\GeneralSetting::first()?->business_type === 'restaurant';
        if ($isRestaurant) {
            $salesSubquery = DB::table('inventory_movements')
                ->select('product_id', DB::raw('COALESCE(ABS(SUM(quantity)), 0) as total_sold'))
                ->where('quantity', '<', 0)
                ->whereBetween('created_at', [$previousDateStr, $dateTodayStr])
                ->groupBy('product_id');
        } else {
            $salesSubquery = DB::table('order_details')
                ->join('orders', 'orders.id', '=', 'order_details.order_id')
                ->select('order_details.product_id', DB::raw('COALESCE(SUM(order_details.quantity), 0) as total_sold'))
                ->whereIn('orders.status', self::VALID_SALE_ORDER_STATUSES)
                ->whereRaw('COALESCE(orders.order_date, orders.created_at) BETWEEN ? AND ?', [$previousDateStr, $dateTodayStr])
                ->groupBy('order_details.product_id');
        }

        $lotsSubquery = DB::table('product_lots')
            ->select('product_id', DB::raw('COALESCE(SUM(quantity), 0) as total_lots_stock'))
            ->groupBy('product_id');

        $aoSubquery = DB::table('auto_order_details as aod')
            ->join('auto_orders as ao', 'ao.id', '=', 'aod.order_id')
            ->select('aod.product_id', DB::raw('COALESCE(SUM(aod.quantity), 0) as total_ao'))
            ->whereIn('ao.status', [0, 1])
            ->where('aod.status', 0)
            ->whereNull('ao.deleted_at')
            ->whereNull('aod.deleted_at')
            ->groupBy('aod.product_id');

        $subqueryStockLotes = 'COALESCE(lots_agg.total_lots_stock, 0)';
        $subqueryTotalSold = 'COALESCE(sales_agg.total_sold, 0)';
        $subqueryAO = 'COALESCE(ao_agg.total_ao, 0)';

        $tipoFiltracion = $filtros["tipo_filtracion"] ?? "average";

        $lapso = $filtros["lapso_de_tiempo"] ?? $filtros["days"] ?? 30;
        if (!is_string($lapso)) $lapso = $lapso . " days";

        if ($isRestaurant) {
            $baseAverage = '(SELECT COALESCE(ABS(SUM(im_avg.quantity)), 0) / COALESCE(LEAST(12.0, GREATEST(1.0, TIMESTAMPDIFF(DAY, (SELECT MIN(created_at) FROM daily_closures), NOW()) / 30.0)), 1.0) 
                            FROM inventory_movements im_avg 
                            WHERE im_avg.product_id = products.id 
                            AND im_avg.quantity < 0 
                            AND im_avg.created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH))';
        } else {
            if ($tipoFiltracion === "weighted" || $tipoFiltracion === "stockout_adjusted_rop" || $tipoFiltracion === "stockout_adjusted_rop_plus" || $tipoFiltracion === "stockout_adjusted_rop_hiperplus") {
                $baseAverage = 'COALESCE(products.sales_average_weighted, products.sales_average)';
            } else {
                $baseAverage = 'products.sales_average';
            }
        }

        // Cálculo de porcentaje de preferencia respecto al grupo (si tiene grupo y total > 0, cuota sobre la suma del grupo)
        $prefPorcentajeSql = '(CASE 
            WHEN products.group_id IS NOT NULL AND SUM(CASE WHEN products.is_scarce = 0 THEN ' . $baseAverage . ' ELSE 0 END) OVER (PARTITION BY products.group_id) > 0 
            THEN (' . $baseAverage . ') / SUM(CASE WHEN products.is_scarce = 0 THEN ' . $baseAverage . ' ELSE 0 END) OVER (PARTITION BY products.group_id) * 100
            ELSE 100 
        END)';

        if (str_contains($lapso, "7")) {
            $promedioCalculadoSql = '(' . $baseAverage . ') / 4';
        } elseif (str_contains($lapso, "15")) {
            $promedioCalculadoSql = '(' . $baseAverage . ') / 2';
        } elseif (str_contains($lapso, "60")) {
            $promedioCalculadoSql = '(' . $baseAverage . ') * 2';
        } elseif (str_contains($lapso, "90")) {
            $promedioCalculadoSql = '(' . $baseAverage . ') * 3';
        } else {
            $promedioCalculadoSql = $baseAverage;
        }

        if ($isGroup) {
            $columnas = [
                DB::raw('MIN(products.id) as id'),
                DB::raw('MAX(COALESCE(groups_products.name, CONCAT("INDIVIDUAL: ", products.name))) as name'),
                DB::raw('MAX(products.group_id) as group_id'),
                DB::raw('MAX(products.photo_url) as photo_url'),
                DB::raw('SUM(' . $subqueryStockLotes . ') as lote_quantity'),
                DB::raw('SUM(' . $subqueryTotalSold . ') as total_sold_completed'),
                DB::raw('100 as preferencia_product'),
                DB::raw('SUM(' . $promedioCalculadoSql . ') as promedio_calculado'),
                DB::raw('SUM(' . $subqueryAO . ') as totalQuantityInAutoOrder'),
                DB::raw('MAX(products.unit_cost) as unit_cost'),
                DB::raw('MAX(products.purchase_cost) as purchase_cost'),
                DB::raw('MAX(products.units_per_inner_pack) as units_per_inner_pack'),
                DB::raw('MAX(products.purchase_unit_name) as purchase_unit_name'),
                DB::raw('MAX(products.pack_unit_name) as pack_unit_name'),
                DB::raw('MAX(products.laboratory_id) as laboratory_id'),
                DB::raw('MAX(products.presentation) as presentation'),
                DB::raw('MAX(products.unit_of_measure) as unit_of_measure'),
            ];
        } else {
            $columnas = [
                'products.id',
                'products.name',
                'products.group_id',
                'products.photo_url',
                'products.laboratory_id',
                'products.unit_cost',
                'products.purchase_cost',
                'products.units_per_inner_pack',
                'products.purchase_unit_name',
                'products.pack_unit_name',
                'products.active_ingredient',
                'products.is_colombian_origin',
                'products.presentation',
                'products.unit_of_measure',
                'products.ignore_until',
                'products.dias_quiebre_90d_cache',
                'products.dias_quiebre_m1',
                'products.dias_quiebre_m2',
                'products.dias_quiebre_m3',
                DB::raw($subqueryStockLotes . ' AS lote_quantity'),
                DB::raw($subqueryTotalSold . ' AS total_sold_completed'),
                DB::raw($prefPorcentajeSql . ' AS preferencia_product'),
                DB::raw($promedioCalculadoSql . ' AS promedio_calculado'),
                DB::raw($subqueryAO . ' AS totalQuantityInAutoOrder'),
            ];
        }

        $stockEfectivo = '(' . $subqueryStockLotes . ' + ' . $subqueryAO . ')';
        
        if ($tipoFiltracion == "sales") {
            $calcDiff = '(' . $stockEfectivo . ') - (' . $subqueryTotalSold . ')';
        } elseif ($tipoFiltracion == "combinado") {
            $calcDiff = '(' . $stockEfectivo . ') - (((' . $subqueryTotalSold . ') + (' . $promedioCalculadoSql . ')) / 2)';
        } else {
            $calcDiff = '(' . $stockEfectivo . ') - (' . $promedioCalculadoSql . ')';
        }

        if ($isGroup) {
            $columnas[] = DB::raw("SUM(CASE 
                WHEN ($calcDiff) > 0 THEN CEIL($calcDiff) 
                ELSE FLOOR($calcDiff) 
            END) AS diferencia_product");
        } else {
            $columnas[] = DB::raw("CASE 
                WHEN ($calcDiff) > 0 THEN CEIL($calcDiff) 
                ELSE FLOOR($calcDiff) 
            END AS diferencia_product");
        }

        // Construcción de la Consulta
        $consulta = Product::select($columnas)
            ->leftJoin('laboratories', 'laboratories.id', '=', 'products.laboratory_id')
            ->leftJoinSub($lotsSubquery, 'lots_agg', 'lots_agg.product_id', '=', 'products.id')
            ->leftJoinSub($salesSubquery, 'sales_agg', 'sales_agg.product_id', '=', 'products.id')
            ->leftJoinSub($aoSubquery, 'ao_agg', 'ao_agg.product_id', '=', 'products.id');

        if ($isGroup) {
            $consulta->leftJoin('groups_products', 'products.group_id', '=', 'groups_products.id')
                ->groupBy(DB::raw('COALESCE(CONCAT("g_", products.group_id), CONCAT("p_", products.id))'));
        }

        $consulta->when(!($filtros['show_ignored'] ?? false), function ($q) {
                $nowStr = now()->format('Y-m-d H:i:s');
                $q->where(function ($sq) use ($nowStr) {
                    $sq->whereNull('products.ignore_until')
                       ->orWhere('products.ignore_until', '<=', $nowStr);
                });
            })
            ->with(["laboratory"]);

        // Excluir recetas y sub-recetas de la consulta de stock
        $includeSubRecipes = filter_var($filtros['include_sub_recipes'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $includeRecipes = filter_var($filtros['include_recipes'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (!$includeSubRecipes) {
            $consulta->where(function ($q) {
                $q->where('products.is_sub_recipe', false)
                  ->orWhereNull('products.is_sub_recipe');
            })->where(function ($q) {
                $q->whereNull('products.barcode')
                  ->orWhere('products.barcode', 'not like', 'SUB-%');
            })->where(function ($q) {
                $q->whereNull('products.active_ingredient')
                  ->orWhere(function ($sq) {
                      $sq->where('products.active_ingredient', 'not like', '%sub-receta%')
                         ->where('products.active_ingredient', 'not like', '%subreceta%');
                  });
            });
        }

        if (!$includeRecipes) {
            try {
                $conn = (new Product())->getConnection();
                $schema = $conn->getSchemaBuilder();

                if ($schema->hasTable('dishes') && $schema->hasColumn('dishes', 'output_product_id')) {
                    $consulta->whereNotExists(function ($subQ) {
                        $subQ->select(DB::raw(1))
                            ->from('dishes')
                            ->whereColumn('dishes.output_product_id', 'products.id');
                    });
                }

                if ($schema->hasTable('categories') && $schema->hasColumn('categories', 'type')) {
                    $consulta->whereNotExists(function ($subQ) {
                        $subQ->select(DB::raw(1))
                            ->from('categories')
                            ->whereColumn('categories.id', 'products.category_id')
                            ->where('categories.type', 'dish');
                    });
                }
            } catch (\Throwable $e) {
                // Prevenir interrupciones en entornos de prueba o migraciones pendientes
            }

            $consulta->where(function ($q) {
                $q->whereNull('products.barcode')
                  ->orWhere('products.barcode', 'not like', 'REC-%');
            })->where(function ($q) {
                $q->whereNull('products.active_ingredient')
                  ->orWhere('products.active_ingredient', 'not like', '%receta producida%');
            });
        }

        if (array_key_exists("expProd", $filtros) && ($filtros["expProd"] === true || $filtros["expProd"] === "true" || $filtros["expProd"] === 1)) {
            $consulta->whereExists(function ($query) use ($days) {
                $query->select(DB::raw(1))
                    ->from('product_lots')
                    ->whereColumn('product_lots.product_id', 'products.id')
                    ->where('product_lots.quantity', '>', 0)
                    ->where('product_lots.expiration_date', '<=', now()->addDays((int)$days)->format('Y-m-d'));
            });
        }

        // Filtros adicionales
        if (array_key_exists("q", $filtros) && $filtros["q"] != "") {
            $isStrictSearch = $filtros["isStrictSearch"] ?? false;
            $searchTerm = $filtros["q"];

            $consulta->where(function ($query) use ($searchTerm, $isStrictSearch, $isGroup) {
                if ($isStrictSearch) {
                    $escapedTerm = preg_quote($searchTerm, '/');
                    $pattern = "(^|[^a-zA-Z0-9]){$escapedTerm}([^a-zA-Z0-9]|$)";
                    $query->whereRaw("products.name REGEXP ?", [$pattern])
                        ->orWhereRaw("products.active_ingredient REGEXP ?", [$pattern])
                        ->orWhereRaw("laboratories.name REGEXP ?", [$pattern])
                        ->orWhere("products.id", "=", $searchTerm);
                    if ($isGroup) {
                        $query->orWhereRaw("groups_products.name REGEXP ?", [$pattern]);
                    }
                } else {
                    $words = explode(' ', trim($searchTerm));
                    foreach ($words as $word) {
                        $word = trim($word);
                        if (empty($word)) continue;
                        $query->where(function ($wordQuery) use ($word, $isGroup) {
                            $wordQuery->where("products.name", "like", "%" . $word . "%")
                                ->orWhere("products.active_ingredient", "like", "%" . $word . "%")
                                ->orWhere("laboratories.name", "like", "%" . $word . "%")
                                ->orWhere("products.id", "like", "%" . $word . "%");
                            if ($isGroup) {
                                $wordQuery->orWhere("groups_products.name", "like", "%" . $word . "%");
                            }
                        });
                    }
                }
            });
        }

        if (array_key_exists("laboratoryId", $filtros) && !empty($filtros["laboratoryId"])) {
            if (is_array($filtros["laboratoryId"])) {
                $consulta->whereIn("products.laboratory_id", $filtros["laboratoryId"]);
            } else {
                $consulta->where("products.laboratory_id", "=", $filtros["laboratoryId"]);
            }
        }

        if (array_key_exists("hasStock", $filtros)) {
            if (!$isGroup && DB::connection()->getDriverName() === 'sqlite') {
                $consulta->groupBy('products.id');
            }
            if ($filtros["hasStock"] == true) {
                $consulta->having("lote_quantity", ">", 0);
            } else {
                $consulta->having("lote_quantity", "=", 0);
            }
        }

        if (array_key_exists("stock", $filtros) && $filtros["stock"] !== 'all') {
            if (!$isGroup && DB::connection()->getDriverName() === 'sqlite') {
                $consulta->groupBy('products.id');
            }
            if ($filtros["stock"] == "exceso") {
                $consulta->having("diferencia_product", ">", 0);
            } elseif ($filtros["stock"] == "fallas") {
                $consulta->having("diferencia_product", "<", 0);
            }
        }

        if (array_key_exists("isColombian", $filtros)) {
            if ($filtros["isColombian"] == true || $filtros["isColombian"] === "true") {
                $consulta->where("products.is_colombian_origin", "=", 1);
            } elseif ($filtros["isColombian"] === false || $filtros["isColombian"] === "false") {
                $consulta->where(function ($q) {
                    $q->where("products.is_colombian_origin", "=", 0)
                      ->orWhereNull("products.is_colombian_origin");
                });
            }
        }

        if (array_key_exists("isNovaventa", $filtros)) {
            if ($filtros["isNovaventa"] == true || $filtros["isNovaventa"] === "true") {
                $consulta->where("products.is_novaventa", "=", 1);
            } elseif ($filtros["isNovaventa"] === false || $filtros["isNovaventa"] === "false") {
                $consulta->where(function ($q) {
                    $q->where("products.is_novaventa", "=", 0)
                      ->orWhereNull("products.is_novaventa");
                });
            }
        }

        if (array_key_exists("sortBy", $filtros) && array_key_exists("orderBy", $filtros)) {
            $sortCol = $filtros["sortBy"];
            $sortDir = strtolower($filtros["orderBy"]) === 'desc' ? 'desc' : 'asc';
            if ($sortCol === 'stock') $sortCol = 'lote_quantity';
            $consulta->orderBy($sortCol, $sortDir);
        } else {
            $consulta->orderBy("diferencia_product", "DESC");
        }

        return $consulta;
    }

    public function filtrarProductforStocktWithPaginate($filtros, $perPage = 10): LengthAwarePaginator
    {
        $viewType = $filtros["viewType"] ?? "individual";
        $isGroup = $viewType === "group";

        $consulta = $this->builerFiltrarProductforStock($filtros);
        $paginacion = $consulta->paginate($perPage);

        if ($isGroup && $paginacion->count() > 0) {
            $groupIds = $paginacion->pluck('group_id')->filter()->unique()->toArray();
            $productIds = $paginacion->whereNull('group_id')->pluck('id')->filter()->unique()->toArray();

            $filtrosHijos = $filtros;
            $filtrosHijos['viewType'] = 'individual';
            unset($filtrosHijos['page'], $filtrosHijos['itemsPerPage']);
            
            $consultaHijos = $this->builerFiltrarProductforStock($filtrosHijos);
            
            $consultaHijos->where(function($q) use ($groupIds, $productIds) {
                if (!empty($groupIds)) $q->whereIn('products.group_id', $groupIds);
                if (!empty($productIds)) $q->orWhereIn('products.id', $productIds);
            });

            $hijos = $consultaHijos->get()->groupBy(function($item) {
                return $item->group_id ? "g_" . $item->group_id : "p_" . $item->id;
            });

            $vistos = [];
            $coleccionUnica = $paginacion->getCollection()->filter(function($grupo) use (&$vistos) {
                $key = $grupo->group_id ? "g_" . $grupo->group_id : "p_" . $grupo->id;
                if (isset($vistos[$key])) {
                    return false;
                }
                $vistos[$key] = true;
                return true;
            });

            $coleccionUnica->transform(function($grupo) use ($hijos) {
                $key = $grupo->group_id ? "g_" . $grupo->group_id : "p_" . $grupo->id;
                $grupo->productos = $hijos->get($key, collect([]));
                return $grupo;
            });

            $paginacion->setCollection($coleccionUnica->values());
        }

        return $paginacion;
    }

    public function filtrarProductforStocktWithoutPaginate($filtros): Collection
    {
        $consulta = $this->builerFiltrarProductforStock($filtros);
        return $consulta->get();
    }

    public function builerFiltrarProductForIaOrderAssistantTypeSales($filtros): Builder
    {
        // solicitar = stock - ventas individuales

        $ventasIndividualDelProducto = '
            (
                SELECT COALESCE(SUM(order_details.quantity), 0)
                FROM order_details
                JOIN orders ON orders.id = order_details.order_id
                WHERE order_details.product_id = products.id
                AND COALESCE(orders.order_date, orders.created_at) BETWEEN \'' . $filtros["previousDate"] . '\' AND \'' . $filtros["dateToday"] . '\'
                AND orders.status IN (' . self::VALID_SALE_ORDER_STATUSES_SQL . ')
            )
        
        ';

        $ceilFunc = DB::connection()->getDriverName() === 'sqlite' ? 'ROUND' : 'CEIL';
        $floorFunc = DB::connection()->getDriverName() === 'sqlite' ? 'ROUND' : 'FLOOR';

        $iaSolicitar = 'CASE 
                WHEN (' . $ventasIndividualDelProducto . ' - ' . $this->subConsultaParaCalcularStockPorLotes . ' - (
                SELECT COALESCE(SUM(aod.quantity), 0)
                FROM auto_order_details aod
                JOIN auto_orders ao ON ao.id = aod.order_id
                JOIN product_suppliers ps ON ps.id = aod.product_suppliers_id
                WHERE ps.product_id = products.id
                AND ao.status IN (0, 1)
                AND aod.status = 0
                AND ao.deleted_at IS NULL
                AND aod.deleted_at IS NULL
                )) > 0 THEN ' . $ceilFunc . '(' . $ventasIndividualDelProducto . ' - ' . $this->subConsultaParaCalcularStockPorLotes . ' - (
                SELECT COALESCE(SUM(aod.quantity), 0)
                FROM auto_order_details aod
                JOIN auto_orders ao ON ao.id = aod.order_id
                JOIN product_suppliers ps ON ps.id = aod.product_suppliers_id
                WHERE ps.product_id = products.id
                AND ao.status IN (0, 1)
                AND aod.status = 0
                AND ao.deleted_at IS NULL
                AND aod.deleted_at IS NULL
                ))
                ELSE ' . $floorFunc . '(' . $ventasIndividualDelProducto . ' - ' . $this->subConsultaParaCalcularStockPorLotes . ' - (
                SELECT COALESCE(SUM(aod.quantity), 0)
                FROM auto_order_details aod
                JOIN auto_orders ao ON ao.id = aod.order_id
                JOIN product_suppliers ps ON ps.id = aod.product_suppliers_id
                WHERE ps.product_id = products.id
                AND ao.status IN (0, 1)
                AND aod.status = 0
                AND ao.deleted_at IS NULL
                AND aod.deleted_at IS NULL
                ))
            END';

        $columnas = [
            'products.id',
            'products.name',
            DB::raw('(SELECT COALESCE(SUM(quantity), 0) FROM product_lots WHERE product_lots.product_id = products.id ) as stock'),
            'products.group_id',
            'products.laboratory_id',
            'products.barcode',
            "products.sales_average",
            "products.sale_price",
            "products.unit_cost",
            "products.psychotropic",
            "products.is_colombian_origin",
            "products.is_favorite",
            "products.is_ordered",
            "products.active_ingredient",
            "products.ignore_until",
            'products.dias_quiebre_90d_cache',
            'products.dias_quiebre_m1',
            'products.dias_quiebre_m2',
            'products.dias_quiebre_m3',
            DB::raw(DB::connection()->getDriverName() === 'sqlite'
                ? '(SELECT CAST((julianday(MIN(expiration_date)) - julianday("now")) / 30 AS INTEGER) FROM product_lots WHERE product_lots.product_id = products.id AND expiration_date >= DATE("now")) AS meses_faltantes'
                : '(SELECT TIMESTAMPDIFF(MONTH, CURDATE(), MIN(expiration_date)) FROM product_lots WHERE product_lots.product_id = products.id AND expiration_date >= CURDATE()) AS meses_faltantes'),
            DB::raw('(' . $this->subConsultaParaCalcularStockPorLotes . ') AS lote_quantity'),
            DB::raw('(
                SELECT COALESCE(SUM(order_details.quantity), 0)
                FROM order_details
                JOIN orders ON orders.id = order_details.order_id
                WHERE order_details.product_id = products.id
                AND COALESCE(orders.order_date, orders.created_at) BETWEEN \'' . $filtros["previousDate"] . '\' AND \'' . $filtros["dateToday"] . '\'
                AND orders.status IN (' . self::VALID_SALE_ORDER_STATUSES_SQL . ')
            ) AS total_sold_completed'),
            DB::raw('(
                SELECT COALESCE(SUM(od.quantity), 0)
                FROM order_details od
                JOIN orders o ON o.id = od.order_id
                JOIN products p ON p.id = od.product_id
                WHERE p.group_id = products.group_id
                AND o.status IN (' . self::VALID_SALE_ORDER_STATUSES_SQL . ')
                AND p.is_scarce = 0 AND COALESCE(o.order_date, o.created_at) BETWEEN \'' . $filtros["previousDate"] . '\' AND \'' . $filtros["dateToday"] . '\'
            ) AS total_group_sales'),
            //  para calcular la preferencia del producto veta del producto / ventas totales del grupo que pertenece el producto * 100
            DB::raw(' NULLIF((
            (
                SELECT COALESCE(SUM(order_details.quantity), 0)
                FROM order_details
                JOIN orders ON orders.id = order_details.order_id
                WHERE order_details.product_id = products.id
                AND COALESCE(orders.order_date, orders.created_at) BETWEEN \'' . $filtros["previousDate"] . '\' AND \'' . $filtros["dateToday"] . '\'
                AND orders.status IN (' . self::VALID_SALE_ORDER_STATUSES_SQL . ')
            ) / (
                SELECT COALESCE(SUM(od.quantity), 0)
                FROM order_details od
                JOIN orders o ON o.id = od.order_id
                JOIN products p ON p.id = od.product_id
                WHERE p.group_id = products.group_id
                AND o.status IN (' . self::VALID_SALE_ORDER_STATUSES_SQL . ')
                AND COALESCE(o.order_date, o.created_at) BETWEEN \'' . $filtros["previousDate"] . '\' AND \'' . $filtros["dateToday"] . '\'
            ) 
            ),0)* 100 AS preferencia_product'),
            DB::raw('(
                SELECT COALESCE(SUM(aod.quantity), 0)
                FROM auto_order_details aod
                JOIN auto_orders ao ON ao.id = aod.order_id
                JOIN product_suppliers ps ON ps.id = aod.product_suppliers_id
                WHERE ps.product_id = products.id
                AND ao.status IN (0, 1)
                AND aod.status = 0
                AND ao.deleted_at IS NULL
                AND aod.deleted_at IS NULL
            ) AS totalQuantityInAutoOrder'),
            DB::raw('(' . $iaSolicitar . ') AS solicitar'),
            DB::raw('(
                SELECT ps.barcode_match
                FROM product_suppliers ps
                WHERE ps.product_id = products.id
                  AND ps.barcode_match IS NOT NULL
                  AND ps.barcode_match != \'\'
                  AND ps.unit_cost_usd > 0
                  AND ps.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
                  AND (ps.expiration IS NULL OR ps.expiration > DATE_ADD(CURDATE(), INTERVAL 6 MONTH))
                ORDER BY ps.unit_cost_usd ASC
                LIMIT 1
            ) AS cheapest_barcode'),
            'products.unit_cost as current_unit_cost',
            'products.manual_solicitar',
            DB::raw('(
                SELECT ps.unit_cost_usd
                FROM product_suppliers ps
                WHERE ps.product_id = products.id
                  AND ps.unit_cost_usd > 0
                  AND ps.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
                  AND (ps.expiration IS NULL OR ps.expiration > DATE_ADD(CURDATE(), INTERVAL 6 MONTH))
                ORDER BY ps.unit_cost_usd ASC
                LIMIT 1
            ) AS best_supplier_price'),
        ];

        // calcular promedio en base a los dias => promedio_calculado
        $lapso = $filtros["lapso_de_tiempo"] ?? "1 month";
        if ($lapso == "7 days") {
            $columnas[] = DB::raw('sales_average / 4 AS promedio_calculado');
            $promedio_calculado = 'sales_average / 4';
        } elseif ($lapso == "15 days") {
            $columnas[] = DB::raw('sales_average / 2 AS promedio_calculado');
            $promedio_calculado = 'sales_average / 2';
        } elseif ($lapso == "1 month") {
            $columnas[] = DB::raw('sales_average AS promedio_calculado');
            $promedio_calculado = 'sales_average';
        } elseif ($lapso == "3 month") {
            $columnas[] = DB::raw('sales_average * 3 AS promedio_calculado');
            $promedio_calculado = 'sales_average * 3';
        } elseif ($lapso == "6 month") {
            $columnas[] = DB::raw('sales_average * 6 AS promedio_calculado');
            $promedio_calculado = 'sales_average * 6';
        } elseif ($lapso == "1 year") {
            $columnas[] = DB::raw('sales_average * 12 AS promedio_calculado');
            $promedio_calculado = 'sales_average * 12';
        } else {
            $columnas[] = DB::raw('sales_average AS promedio_calculado');
            $promedio_calculado = 'sales_average';
        }

        // demanda_ponderada = (promedio + ventas) / 2  (antes de restar stock/AO)
        $columnas[] = DB::raw('((' . $promedio_calculado . ' + ' . $ventasIndividualDelProducto . ') / 2) AS demanda_ponderada');

        $consulta = Product::select($columnas)
            ->with(["laboratory", "lots", "group"])
            ->where('is_scarce', false)
            ->when(!($filtros['show_ignored'] ?? false), function ($q) {
                $nowStr = now()->format('Y-m-d H:i:s');
                $q->where(function ($sq) use ($nowStr) {
                    $sq->whereNull('products.ignore_until')
                       ->orWhere('products.ignore_until', '<=', $nowStr);
                });
            });

        if (array_key_exists("ids_in", $filtros) && !empty($filtros["ids_in"])) {
            $consulta->whereIn("products.id", $filtros["ids_in"]);
        }

        if (array_key_exists("ids", $filtros)) {
            $consulta->whereIn("id", $filtros["ids"]);
        }

        // if (array_key_exists("sin_proveedor", $filtros)) {
        //     $consulta->doesntHave("productSuppliers");
        // }

        if (array_key_exists("tipo_vista", $filtros)) {
            if ($filtros["tipo_vista"] == true) {
                $consulta->join("groups_products", "products.group_id", "=", "groups_products.id")
                    ->orderBy("groups_products.name", "ASC");
            }
        }

        if (array_key_exists("q", $filtros)) {
            if ($filtros["q"] != "") {
                $consulta->leftJoin("laboratories", "laboratories.id", "=", "products.laboratory_id")
                    ->leftJoin("groups_products", "groups_products.id", "=", "products.group_id");
                $searchTerm = $filtros["q"];
                $words = explode(' ', trim($searchTerm));
                $consulta->where(function ($query) use ($words) {
                    foreach ($words as $word) {
                        $word = trim($word);
                        if (empty($word)) continue;
                        $query->where(function ($wordQuery) use ($word) {
                            $wordQuery->where("products.name", "like", "%" . $word . "%")
                                ->orWhere("products.active_ingredient", "like", "%" . $word . "%")
                                ->orWhere("products.barcode", "like", "%" . $word . "%")
                                ->orWhere("products.id", "like", "%" . $word . "%")
                                ->orWhere("laboratories.name", "like", "%" . $word . "%")
                                ->orWhere("groups_products.name", "like", "%" . $word . "%");
                        });
                    }
                });
            }
        }


        if (array_key_exists("laboratoryId", $filtros)) {
            if (count($filtros["laboratoryId"]) > 0) {
                $consulta->whereIn("laboratory_id", $filtros["laboratoryId"]);
            }
        }

        if (array_key_exists("groups", $filtros)) {
            if (count($filtros["groups"]) > 0) {
                $consulta->whereIn("group_id", $filtros["groups"]);
            }
        }

        if (array_key_exists("is_ordered", $filtros)) {
            $consulta->where("is_ordered", "=", $filtros["is_ordered"]);
        }

        if (array_key_exists("hasStock", $filtros)) {
            if ($filtros["hasStock"] == true) {
                $consulta->having("lote_quantity", ">", 0);
            } else {
                $consulta->having("lote_quantity", "=", 0);
            }
        }

        if (array_key_exists("stock", $filtros) && $filtros["stock"] !== 'all') {

            if ($filtros["stock"] == "exceso") {
                // Ahora unificado: demanda - stock - AO < 0 = exceso
                $consulta->having("solicitar", "<", 0);
            }
            if ($filtros["stock"] == "fallas") {
                // Ahora unificado: demanda - stock - AO > 0 = falla puramente matemático
                $consulta->having("solicitar", ">", 0);
            }
        }

        if (array_key_exists("startDate", $filtros) && array_key_exists("endDate", $filtros)) {
            $consulta->whereHas("lots", function ($query) use ($filtros) {
                $query->whereBetween("expiration_date", [$filtros["startDate"], $filtros["endDate"]]);
            });
        }

        if (array_key_exists("isColombian", $filtros)) {
            if ($filtros["isColombian"] == true || $filtros["isColombian"] === "true") {
                $consulta->where("products.is_colombian_origin", "=", 1);
            } elseif ($filtros["isColombian"] === false || $filtros["isColombian"] === "false") {
                $consulta->where(function ($q) {
                    $q->where("products.is_colombian_origin", "=", 0)
                      ->orWhereNull("products.is_colombian_origin");
                });
            }
        }

        if (array_key_exists("isNovaventa", $filtros)) {
            if ($filtros["isNovaventa"] == true || $filtros["isNovaventa"] === "true") {
                $consulta->where("products.is_novaventa", "=", 1);
            } elseif ($filtros["isNovaventa"] === false || $filtros["isNovaventa"] === "false") {
                $consulta->where(function ($q) {
                    $q->where("products.is_novaventa", "=", 0)
                      ->orWhereNull("products.is_novaventa");
                });
            }
        }

        if (array_key_exists("isFavorite", $filtros)) {
            if ($filtros["isFavorite"] == true || $filtros["isFavorite"] === "true") {
                $consulta->where("products.is_favorite", "=", 1);
            } elseif ($filtros["isFavorite"] === false || $filtros["isFavorite"] === "false") {
                $consulta->where(function ($q) {
                    $q->where("products.is_favorite", "=", 0)
                      ->orWhereNull("products.is_favorite");
                });
            }
        }

        if (array_key_exists("sortBy", $filtros) && array_key_exists("orderBy", $filtros)) {
            $consulta->orderBy($filtros["sortBy"], $filtros["orderBy"]);
        } else {
            $consulta->orderBy("solicitar", "DESC");
        }


        return $consulta;
    }

    public function filtrarProductforIaOrderAssistantTypeSalesWithoutPaginate($filtros): Collection
    {
        $consulta = $this->builerFiltrarProductForIaOrderAssistantTypeSales($filtros);

        return $consulta->get();
    }

    public function filtrarProductforIaOrderAssistantTypeSalesWithPaginate($filtros, $perPage = 10): LengthAwarePaginator
    {
        $consulta = $this->builerFiltrarProductForIaOrderAssistantTypeSales($filtros);

        return $consulta->paginate($perPage);
    }





    // public function consultarProductosSinProveedor()
    // {
    //     $consulta = Product::query()
    //         ->with(["laboratory", "lots", "group", "productSuppliers"])
    //         ->doesntHave("productSuppliers")
    //         ->get();

    //     return $consulta;
    // }
    public function builerFiltrarIndividualProductForAssistantReportTypeAverage($filtros): Builder
    {
        $columnas = [
            'products.id',
            'products.name',
            DB::raw('(' . $this->subConsultaParaCalcularStockPorLotes . ') as stock'),
            'products.group_id',
            'products.laboratory_id',
            'products.barcode',
            "products.is_ordered",
            "products.sales_average",
            "products.sales_average_weighted",
            "products.sale_price",
            "products.unit_cost",
            "products.psychotropic",
            "products.is_colombian_origin",
            "products.is_favorite",
            'products.is_unified_group',
            "products.active_ingredient",
            'products.manual_solicitar',
            'products.ignore_until',
            'products.dias_quiebre_90d_cache',
            'products.dias_quiebre_m1',
            'products.dias_quiebre_m2',
            'products.dias_quiebre_m3',
            'products.sales_average_updated_at',
            'products.external_accumulated_sales',
            'products.external_sales_date',
            DB::raw(DB::connection()->getDriverName() === 'sqlite'
                ? '(SELECT CAST((julianday(MIN(expiration_date)) - julianday("now")) / 30 AS INTEGER) FROM product_lots WHERE product_lots.product_id = products.id AND expiration_date >= DATE("now")) AS meses_faltantes'
                : '(SELECT TIMESTAMPDIFF(MONTH, CURDATE(), MIN(expiration_date)) FROM product_lots WHERE product_lots.product_id = products.id AND expiration_date >= CURDATE()) AS meses_faltantes'),
            DB::raw('(' . $this->subConsultaParaCalcularStockPorLotes . ') AS lote_quantity'),
            DB::raw('(
                SELECT COALESCE(SUM(order_details.quantity), 0)
                FROM order_details
                JOIN orders ON orders.id = order_details.order_id
                WHERE order_details.product_id = products.id
                AND COALESCE(orders.order_date, orders.created_at) BETWEEN \'' . $filtros["previousDate"] . '\' AND \'' . $filtros["dateToday"] . '\'
                AND orders.status IN (' . self::VALID_SALE_ORDER_STATUSES_SQL . ')
            ) AS total_sold_completed'),
            DB::raw('(
                SELECT COALESCE(SUM(od.quantity), 0)
                FROM order_details od
                JOIN orders o ON o.id = od.order_id
                JOIN products p ON p.id = od.product_id
                WHERE p.group_id = products.group_id
                AND o.status IN (' . self::VALID_SALE_ORDER_STATUSES_SQL . ')
                AND p.is_scarce = 0
                AND COALESCE(o.order_date, o.created_at) BETWEEN \'' . $filtros["previousDate"] . '\' AND \'' . $filtros["dateToday"] . '\'
            ) AS total_group_sales'),
            // Agregar esta línea para sumar los sales_average por group_id
            DB::raw('SUM(CASE WHEN is_scarce = 0 THEN sales_average ELSE 0 END) OVER (PARTITION BY group_id) AS group_sales_average_sum'),
            DB::raw('(CASE 
                WHEN SUM(CASE WHEN is_scarce = 0 THEN sales_average ELSE 0 END) OVER (PARTITION BY group_id) > 0 
                THEN sales_average / SUM(CASE WHEN is_scarce = 0 THEN sales_average ELSE 0 END) OVER (PARTITION BY group_id) 
                ELSE 0 
                END) * 100 AS preferencia_product'),
            // cost min solo tiene encuenta los lotes que su quantity sean mayor a 0
            DB::raw('(
                SELECT COALESCE(MIN(unit_cost), 0)
                FROM product_lots 
                WHERE product_lots.product_id = products.id
                AND product_lots.quantity > 0
                AND (product_lots.expiration_date IS NULL OR product_lots.expiration_date >= ' . (DB::connection()->getDriverName() === 'sqlite' ? 'DATE("now")' : 'CURDATE()') . ')
            ) AS cost_min'),
            //  cost max solo tiene encuenta los lotes que su quantity sean mayor a 0
            DB::raw('(
                SELECT COALESCE(MAX(unit_cost), 0)
                FROM product_lots 
                WHERE product_lots.product_id = products.id
                AND product_lots.quantity > 0
                AND (product_lots.expiration_date IS NULL OR product_lots.expiration_date >= ' . (DB::connection()->getDriverName() === 'sqlite' ? 'DATE("now")' : 'CURDATE()') . ')
            ) AS cost_max'),
            DB::raw('(
                SELECT COALESCE(SUM(aod.quantity), 0)
                FROM auto_order_details aod
                JOIN auto_orders ao ON ao.id = aod.order_id
                JOIN product_suppliers ps ON ps.id = aod.product_suppliers_id
                WHERE ps.product_id = products.id
                AND ao.status IN (0, 1)
                AND aod.status = 0
                AND ao.deleted_at IS NULL
                AND aod.deleted_at IS NULL
            ) AS totalQuantityInAutoOrder'),
        ];

        // calcular promedio en base a los dias => promedio_calculado
        $lapso = $filtros["lapso_de_tiempo"] ?? "1 month";
        if ($lapso == "7 days") {
            $columnas[] = DB::raw('sales_average / 4 AS promedio_calculado');
            $promedio_calculado = 'sales_average / 4';
        } elseif ($lapso == "15 days") {
            $columnas[] = DB::raw('sales_average / 2 AS promedio_calculado');
            $promedio_calculado = 'sales_average / 2';
        } elseif ($lapso == "1 month") {
            $columnas[] = DB::raw('sales_average AS promedio_calculado');
            $promedio_calculado = 'sales_average';
        } elseif ($lapso == "3 month") {
            $columnas[] = DB::raw('sales_average * 3 AS promedio_calculado');
            $promedio_calculado = 'sales_average * 3';
        } elseif ($lapso == "6 month") {
            $columnas[] = DB::raw('sales_average * 6 AS promedio_calculado');
            $promedio_calculado = 'sales_average * 6';
        } elseif ($lapso == "12 month" || $lapso == "1 year") {
            $columnas[] = DB::raw('sales_average * 12 AS promedio_calculado');
            $promedio_calculado = 'sales_average * 12';
        } elseif ($lapso == "18 month") {
            $columnas[] = DB::raw('sales_average * 18 AS promedio_calculado');
            $promedio_calculado = 'sales_average * 18';
        } elseif ($lapso == "24 month") {
            $columnas[] = DB::raw('sales_average * 24 AS promedio_calculado');
            $promedio_calculado = 'sales_average * 24';
        } else {
            $columnas[] = DB::raw('sales_average AS promedio_calculado');
            $promedio_calculado = 'sales_average';
        }

        // Subconsulta del AO (unidades ya en pedido activo)
        $subqueryAO = '(SELECT COALESCE(SUM(aod.quantity), 0)
                FROM auto_order_details aod
                JOIN auto_orders ao ON ao.id = aod.order_id
                JOIN product_suppliers ps ON ps.id = aod.product_suppliers_id
                WHERE ps.product_id = products.id
                AND ao.status IN (0, 1)
                AND aod.status = 0
                AND ao.deleted_at IS NULL
                AND aod.deleted_at IS NULL)';

        $ceilFunc = DB::connection()->getDriverName() === 'sqlite' ? 'ROUND' : 'CEIL';
        $floorFunc = DB::connection()->getDriverName() === 'sqlite' ? 'ROUND' : 'FLOOR';

        // calcular solicitar: demanda - stock - AO
        $calcSolicitar = '((' . $promedio_calculado . ') - ' . $this->subConsultaParaCalcularStockPorLotes . ' - ' . $subqueryAO . ')';
        $columnas[] = DB::raw('CASE 
            WHEN ' . $calcSolicitar . ' > 0 THEN ' . $ceilFunc . '(' . $calcSolicitar . ')
            ELSE ' . $floorFunc . '(' . $calcSolicitar . ')
        END AS solicitar');


        $consulta = Product::select($columnas);
        $consulta->where('is_scarce', false)
            ->where(function ($q) {
                $q->whereNull('products.group_id')
                  ->orWhere(function ($uq) {
                      $uq->where('products.is_unified_group', '=', 1)
                         ->whereRaw('products.id = (
                             SELECT MIN(u.id) 
                             FROM products as u 
                             WHERE u.group_id = products.group_id 
                             AND u.is_unified_group = 1 
                             AND u.deleted_at IS NULL AND COALESCE(u.is_pending_approval, 0) = 0 
                             AND u.is_scarce = 0
                         )');
                  })
                  ->orWhere(function ($nuq) {
                      $nuq->where(function ($sub) {
                          $sub->where('products.is_unified_group', '=', 0)
                              ->orWhereNull('products.is_unified_group');
                      })
                      ->whereNotExists(function ($sq) {
                          $sq->select(\Illuminate\Support\Facades\DB::raw(1))
                              ->from('products as u')
                              ->whereColumn('u.group_id', 'products.group_id')
                              ->where('u.is_unified_group', '=', 1)
                              ->whereNull('u.deleted_at')
                              ->where('u.is_pending_approval', false)
                              ->where('u.is_scarce', false);
                      });
                  });
            })
            ->when(!($filtros['show_ignored'] ?? false), function ($q) {
                $q->where(function ($sq) {
                    $sq->whereNull('products.ignore_until')
                       ->orWhere('products.ignore_until', '<=', now());
                });
            })
            // Excluir productos bloqueados por tener lotes con vencimiento <= 120 días
            ->whereRaw("NOT ({$this->subConsultaBloqueoVencimiento})")
            ->with([
            "laboratory",
            "lots",
            "group",
            "productSuppliers" => function ($query) {
                $query->select(
                    'id',
                    'product_id',
                    'supplier_id',
                    'laboratory',
                    'unit_cost_usd',
                    'unit_cost_usd_with_discount'
                )
                    ->with([
                        'supplier' => function ($q) {
                            $q->select('id', 'name');
                        }
                    ])
                    ->orderBy('unit_cost_usd', 'asc');
            }
        ]);


        if (empty($filtros["ids_in"]) && array_key_exists("is_colombia", $filtros)) {
            if ($filtros["is_colombia"] == true) {
                $consulta->where("is_colombian_origin", "=", 1);
            } else if ($filtros["is_colombia"] == false) {
                $consulta->where("is_colombian_origin", "=", 0);
            }
        }

        if (empty($filtros["ids_in"]) && array_key_exists("is_ordered", $filtros)) {
            $consulta->where("is_ordered", "=", $filtros["is_ordered"]);
        }

        if (empty($filtros["ids_in"]) && array_key_exists("product", $filtros)) {
            if (count($filtros["product"]) > 0) {
                $consulta->whereIn("id", $filtros["product"]);
            }
        }

        if (empty($filtros["ids_in"]) && array_key_exists("laboratoryId", $filtros) && !empty($filtros["laboratoryId"])) {
            $consulta->whereIn("laboratory_id", $filtros["laboratoryId"]);
        }

        if (empty($filtros["ids_in"]) && array_key_exists("supplier_id", $filtros) && !empty($filtros["supplier_id"])) {
            if (!empty($filtros["only_best_supplier"])) {
                $supplierId = (int)$filtros["supplier_id"];
                $consulta->whereExists(function ($query) use ($supplierId) {
                    $query->select(DB::raw(1))
                        ->from('product_suppliers as ps_curr')
                        ->whereColumn('ps_curr.product_id', 'products.id')
                        ->where('ps_curr.supplier_id', $supplierId)
                        ->where(function ($q) {
                            $q->where('ps_curr.created_at', '>=', now()->subDays(30))
                              ->orWhere('ps_curr.updated_at', '>=', now()->subDays(30));
                        })
                        ->where(function ($q) {
                            $minExp = now()->addMonths(6)->toDateString();
                            $q->whereNull('ps_curr.expiration')
                              ->orWhere('ps_curr.expiration', '>', $minExp);
                        })
                        ->where(function ($q) {
                            $q->where('ps_curr.unit_cost_usd', '>', 0)
                              ->orWhere('ps_curr.unit_cost_usd_with_discount', '>', 0);
                        })
                        ->whereRaw("(CASE WHEN ps_curr.unit_cost_usd_with_discount > 0 THEN ps_curr.unit_cost_usd_with_discount ELSE ps_curr.unit_cost_usd END) <= (
                            SELECT MIN(CASE WHEN ps_all.unit_cost_usd_with_discount > 0 THEN ps_all.unit_cost_usd_with_discount ELSE ps_all.unit_cost_usd END)
                            FROM product_suppliers as ps_all
                            WHERE ps_all.product_id = products.id
                              AND (ps_all.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) OR ps_all.updated_at >= DATE_SUB(NOW(), INTERVAL 30 DAY))
                              AND (ps_all.expiration IS NULL OR ps_all.expiration > DATE_ADD(CURDATE(), INTERVAL 6 MONTH))
                              AND (ps_all.unit_cost_usd > 0 OR ps_all.unit_cost_usd_with_discount > 0)
                        )");
                });
            } else {
                $consulta->whereHas("productSuppliers", function ($sq) use ($filtros) {
                    $sq->where("supplier_id", $filtros["supplier_id"]);
                });
            }
        } elseif (empty($filtros["ids_in"]) && !empty($filtros["only_best_supplier"])) {
            $consulta->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('product_suppliers as ps_all')
                    ->whereColumn('ps_all.product_id', 'products.id')
                    ->where(function ($q) {
                        $q->where('ps_all.created_at', '>=', now()->subDays(30))
                          ->orWhere('ps_all.updated_at', '>=', now()->subDays(30));
                    })
                    ->where(function ($q) {
                        $minExp = now()->addMonths(6)->toDateString();
                        $q->whereNull('ps_all.expiration')
                          ->orWhere('ps_all.expiration', '>', $minExp);
                    })
                    ->where(function ($q) {
                        $q->where('ps_all.unit_cost_usd', '>', 0)
                          ->orWhere('ps_all.unit_cost_usd_with_discount', '>', 0);
                    })
                    ->whereRaw("(CASE WHEN ps_all.unit_cost_usd_with_discount > 0 THEN ps_all.unit_cost_usd_with_discount ELSE ps_all.unit_cost_usd END) < products.unit_cost");
            });
        }

        if (array_key_exists("tipo_vista", $filtros) && $filtros["tipo_vista"] == true) {
            $consulta->join("groups_products", "products.group_id", "=", "groups_products.id")
                ->orderBy("groups_products.name", "ASC");
        }

        if (empty($filtros["ids_in"]) && array_key_exists("groups", $filtros) && !empty($filtros["groups"])) {
            $consulta->whereIn("products.group_id", (array) $filtros["groups"]);
        }

        if (empty($filtros["ids_in"]) && array_key_exists("q", $filtros) && $filtros["q"] != "") {
            $isStrictSearch = $filtros["isStrictSearch"] ?? false;
            $searchTerm = $filtros["q"];

            $consulta->leftJoin("laboratories", "laboratories.id", "=", "products.laboratory_id");
            if (!array_key_exists("tipo_vista", $filtros) || !$filtros["tipo_vista"]) {
                $consulta->leftJoin("groups_products", "groups_products.id", "=", "products.group_id");
            }

            $consulta->where(function ($query) use ($searchTerm, $isStrictSearch) {
                if ($isStrictSearch) {
                    $escapedTerm = preg_quote($searchTerm, '/');
                    $pattern = "(^|[^a-zA-Z0-9]){$escapedTerm}([^a-zA-Z0-9]|$)";
                    $query->whereRaw("products.name REGEXP ?", [$pattern])
                        ->orWhereRaw("products.active_ingredient REGEXP ?", [$pattern])
                        ->orWhere("products.barcode", "=", $searchTerm)
                        ->orWhere("products.id", "=", $searchTerm)
                        ->orWhere("groups_products.name", "like", "%" . $searchTerm . "%");
                } else {
                    $words = explode(' ', trim($searchTerm));
                    foreach ($words as $word) {
                        $word = trim($word);
                        if (empty($word)) continue;
                        $query->where(function ($wordQuery) use ($word) {
                            $wordQuery->where("products.name", "like", "%" . $word . "%")
                                ->orWhere("products.active_ingredient", "like", "%" . $word . "%")
                                ->orWhere("products.barcode", "like", "%" . $word . "%")
                                ->orWhere("products.id", "like", "%" . $word . "%")
                                ->orWhere("laboratories.name", "like", "%" . $word . "%")
                                ->orWhere("groups_products.name", "like", "%" . $word . "%");
                        });
                    }
                }
            });
        }

        if (array_key_exists("ids_in", $filtros) && !empty($filtros["ids_in"])) {
            $consulta->whereIn("id", $filtros["ids_in"]);
        }

        if (empty($filtros["ids_in"]) && array_key_exists("without_supplier", $filtros) && $filtros["without_supplier"]) {
            $consulta->doesntHave("productSuppliers");
        }

        // Si ya establecimos ids_in, omitimos este cálculo para no chocar con las fórmulas del Asistente
        if (array_key_exists("stock", $filtros) && empty($filtros["ids_in"])) {
            if ($filtros["stock"] == "exceso") {
                $consulta->having("solicitar", "<", 0);
            }
            if ($filtros["stock"] == "fallas") {
                $consulta->having("solicitar", ">", 0);
            }
        }

        if (array_key_exists("hasStock", $filtros) && empty($filtros["ids_in"])) {
            $hasStockVal = $filtros["hasStock"];
            if ($hasStockVal === true || $hasStockVal === 'true' || $hasStockVal === 'with' || $hasStockVal === 1) {
                $consulta->whereHas('lots', function ($lq) {
                    $lq->where('quantity', '>', 0)
                       ->where(function ($eq) {
                           $eq->whereNull('expiration_date')
                              ->orWhere('expiration_date', '>=', DB::connection()->getDriverName() === 'sqlite' ? DB::raw('DATE("now")') : DB::raw('CURDATE()'));
                       });
                });
            } elseif ($hasStockVal === false || $hasStockVal === 'false' || $hasStockVal === 'without' || $hasStockVal === 0) {
                $consulta->whereDoesntHave('lots', function ($lq) {
                    $lq->where('quantity', '>', 0)
                       ->where(function ($eq) {
                           $eq->whereNull('expiration_date')
                              ->orWhere('expiration_date', '>=', DB::connection()->getDriverName() === 'sqlite' ? DB::raw('DATE("now")') : DB::raw('CURDATE()'));
                       });
                });
            }
        }

        if (array_key_exists("isFavorite", $filtros) && empty($filtros["ids_in"])) {
            if ($filtros["isFavorite"] == true || $filtros["isFavorite"] === "true") {
                $consulta->where("products.is_favorite", "=", 1);
            } elseif ($filtros["isFavorite"] === false || $filtros["isFavorite"] === "false") {
                $consulta->where(function ($q) {
                    $q->where("products.is_favorite", "=", 0)
                      ->orWhereNull("products.is_favorite");
                });
            }
        }

        if (empty($filtros["ids_in"]) && array_key_exists("startDate", $filtros) && array_key_exists("endDate", $filtros)) {
            $consulta->whereHas("lots", function ($query) use ($filtros) {
                $query->whereBetween("expiration_date", [$filtros["startDate"], $filtros["endDate"]]);
            });
        }

        if (array_key_exists("sortBy", $filtros) && array_key_exists("orderBy", $filtros)) {
            $sortCol = $filtros["sortBy"];
            $sortDir = strtolower($filtros["orderBy"]) === 'desc' ? 'desc' : 'asc';
            
            if ($sortCol === 'lote_quantity' || $sortCol === 'stock') {
                $consulta->orderByRaw("(" . $this->subConsultaParaCalcularStockPorLotes . ") $sortDir");
            } elseif ($sortCol === 'total_sold_completed') {
                $consulta->orderByRaw("(
                    SELECT COALESCE(SUM(order_details.quantity), 0)
                    FROM order_details
                    JOIN orders ON orders.id = order_details.order_id
                    WHERE order_details.product_id = products.id
                    AND COALESCE(orders.order_date, orders.created_at) BETWEEN '{$filtros["previousDate"]}' AND '{$filtros["dateToday"]}'
                    AND orders.status IN (" . self::VALID_SALE_ORDER_STATUSES_SQL . ")
                ) $sortDir");
            } elseif ($sortCol === 'promedio_calculado') {
                $consulta->orderByRaw("($promedio_calculado) $sortDir");
            } elseif ($sortCol === 'totalQuantityInAutoOrder') {
                $consulta->orderByRaw("($subqueryAO) $sortDir");
            } elseif ($sortCol === 'solicitar') {
                $consulta->orderByRaw("(CASE 
                    WHEN $calcSolicitar > 0 THEN CEIL($calcSolicitar) 
                    ELSE FLOOR($calcSolicitar) 
                END) $sortDir");
            } elseif ($sortCol === 'best_supplier_percentage') {
                $supplierWhere = !empty($filtros['supplier_id']) ? "AND ps.supplier_id = " . (int)$filtros['supplier_id'] : "";
                $subqueryBestSupplierPrice = "(
                    SELECT MIN(
                        CASE 
                            WHEN ps.unit_cost_usd_with_discount > 0 THEN ps.unit_cost_usd_with_discount 
                            ELSE ps.unit_cost_usd 
                        END
                    )
                    FROM product_suppliers ps
                    WHERE ps.product_id = products.id
                      $supplierWhere
                      AND (ps.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) OR ps.updated_at >= DATE_SUB(NOW(), INTERVAL 30 DAY))
                      AND (ps.expiration IS NULL OR ps.expiration > DATE_ADD(CURDATE(), INTERVAL 6 MONTH))
                      AND (ps.unit_cost_usd > 0 OR ps.unit_cost_usd_with_discount > 0)
                )";
                $subqueryVariation = "CASE 
                    WHEN products.unit_cost > 0 THEN 
                        (((($subqueryBestSupplierPrice) - products.unit_cost) / products.unit_cost) * 100)
                    ELSE 9999
                END";
                $consulta->whereRaw("($subqueryBestSupplierPrice) > 0");
                $dbSortDir = $sortDir === 'desc' ? 'ASC' : 'DESC';
                $consulta->orderByRaw("($subqueryVariation) $dbSortDir");
            } else {
                $consulta->orderBy($sortCol, $sortDir);
            }
        } else {
            $consulta->orderBy("name", "ASC");
        }


        return $consulta;
    }

    public function builerFiltrarIndividualProductForAssistantReportTypeSales($filtros): Builder
    {
        // solicitar = stock - ventas individuales
        $ventasIndividualDelProducto = '
            (
                SELECT COALESCE(SUM(order_details.quantity), 0)
                FROM order_details
                JOIN orders ON orders.id = order_details.order_id
                WHERE order_details.product_id = products.id
                AND COALESCE(orders.order_date, orders.created_at) BETWEEN \'' . $filtros["previousDate"] . '\' AND \'' . $filtros["dateToday"] . '\'
                AND orders.status IN (' . self::VALID_SALE_ORDER_STATUSES_SQL . ')
            )

        ';


        $lapso = $filtros["lapso_de_tiempo"] ?? "1 month";
        if ($lapso == "7 days") {
            $promedio_calculado = 'sales_average / 4';
        } elseif ($lapso == "15 days") {
            $promedio_calculado = 'sales_average / 2';
        } elseif ($lapso == "1 month") {
            $promedio_calculado = 'sales_average';
        } elseif ($lapso == "3 month") {
            $promedio_calculado = 'sales_average * 3';
        } elseif ($lapso == "6 month") {
            $promedio_calculado = 'sales_average * 6';
        } elseif ($lapso == "1 year") {
            $promedio_calculado = 'sales_average * 12';
        } else {
            $promedio_calculado = 'sales_average';
        }

        $subqueryAO = '(
            SELECT COALESCE(SUM(aod.quantity), 0)
            FROM auto_order_details aod
            JOIN auto_orders ao ON ao.id = aod.order_id
            JOIN product_suppliers ps ON ps.id = aod.product_suppliers_id
            WHERE ps.product_id = products.id
            AND ao.status IN (0, 1)
            AND aod.status = 0
            AND ao.deleted_at IS NULL
            AND aod.deleted_at IS NULL
        )';

        $ceilFunc = DB::connection()->getDriverName() === 'sqlite' ? 'ROUND' : 'CEIL';
        $floorFunc = DB::connection()->getDriverName() === 'sqlite' ? 'ROUND' : 'FLOOR';

        $columnas = [
            'products.id',
            'products.name',
            DB::raw('(' . $this->subConsultaParaCalcularStockPorLotes . ') as stock'),
            'products.group_id',
            'products.laboratory_id',
            'products.barcode',
            "products.is_ordered",
            "products.sales_average",
            "products.sales_average_weighted",
            "products.sale_price",
            "products.unit_cost",
            "products.psychotropic",
            "products.is_colombian_origin",
            "products.is_unified_group",
            "products.active_ingredient",
            'products.manual_solicitar',
            'products.ignore_until',
            'products.dias_quiebre_90d_cache',
            'products.dias_quiebre_m1',
            'products.dias_quiebre_m2',
            'products.dias_quiebre_m3',
            'products.sales_average_updated_at',
            'products.external_accumulated_sales',
            'products.external_sales_date',
            DB::raw("{$promedio_calculado} AS promedio_calculado"),
            DB::raw(DB::connection()->getDriverName() === 'sqlite'
                ? '(SELECT CAST((julianday(MIN(expiration_date)) - julianday("now")) / 30 AS INTEGER) FROM product_lots WHERE product_lots.product_id = products.id AND expiration_date >= DATE("now")) AS meses_faltantes'
                : '(SELECT TIMESTAMPDIFF(MONTH, CURDATE(), MIN(expiration_date)) FROM product_lots WHERE product_lots.product_id = products.id AND expiration_date >= CURDATE()) AS meses_faltantes'),
            DB::raw('(' . $this->subConsultaParaCalcularStockPorLotes . ') AS lote_quantity'),
            DB::raw('(
                SELECT COALESCE(SUM(order_details.quantity), 0)
                FROM order_details
                JOIN orders ON orders.id = order_details.order_id
                WHERE order_details.product_id = products.id
                AND COALESCE(orders.order_date, orders.created_at) BETWEEN \'' . $filtros["previousDate"] . '\' AND \'' . $filtros["dateToday"] . '\'
                AND orders.status IN (' . self::VALID_SALE_ORDER_STATUSES_SQL . ')
            ) AS total_sold_completed'),
            DB::raw('(
                SELECT COALESCE(SUM(od.quantity), 0)
                FROM order_details od
                JOIN orders o ON o.id = od.order_id
                JOIN products p ON p.id = od.product_id
                WHERE p.group_id = products.group_id
                AND o.status IN (' . self::VALID_SALE_ORDER_STATUSES_SQL . ')
                AND p.is_scarce = 0 AND COALESCE(o.order_date, o.created_at) BETWEEN \'' . $filtros["previousDate"] . '\' AND \'' . $filtros["dateToday"] . '\'
            ) AS total_group_sales'),
            //  para calcular la preferencia del producto veta del producto / ventas totales del grupo que pertenece el producto * 100
            DB::raw(' NULLIF((
            (
                SELECT COALESCE(SUM(order_details.quantity), 0)
                FROM order_details
                JOIN orders ON orders.id = order_details.order_id
                WHERE order_details.product_id = products.id
                AND COALESCE(orders.order_date, orders.created_at) BETWEEN \'' . $filtros["previousDate"] . '\' AND \'' . $filtros["dateToday"] . '\'
                AND orders.status IN (' . self::VALID_SALE_ORDER_STATUSES_SQL . ')
            ) / (
                SELECT COALESCE(SUM(od.quantity), 0)
                FROM order_details od
                JOIN orders o ON o.id = od.order_id
                JOIN products p ON p.id = od.product_id
                WHERE p.group_id = products.group_id
                AND o.status IN (' . self::VALID_SALE_ORDER_STATUSES_SQL . ')
                AND p.is_scarce = 0 AND COALESCE(o.order_date, o.created_at) BETWEEN \'' . $filtros["previousDate"] . '\' AND \'' . $filtros["dateToday"] . '\'
            ) 
            ),0)* 100 AS preferencia_product'),
            DB::raw('(' . $subqueryAO . ') AS totalQuantityInAutoOrder'),
            DB::raw('CASE 
                WHEN ((' . $ventasIndividualDelProducto . ') - ' . $this->subConsultaParaCalcularStockPorLotes . ' - ' . $subqueryAO . ') > 0 
                THEN ' . (DB::connection()->getDriverName() === 'sqlite' ? 'ROUND' : 'CEIL') . '((' . $ventasIndividualDelProducto . ') - ' . $this->subConsultaParaCalcularStockPorLotes . ' - ' . $subqueryAO . ')
                ELSE ' . (DB::connection()->getDriverName() === 'sqlite' ? 'ROUND' : 'FLOOR') . '((' . $ventasIndividualDelProducto . ') - ' . $this->subConsultaParaCalcularStockPorLotes . ' - ' . $subqueryAO . ')
            END AS solicitar'),
            // cost min solo tiene encuenta los lotes que su quantity sean mayor a 0
            DB::raw('(
                SELECT COALESCE(MIN(unit_cost), 0)
                FROM product_lots 
                WHERE product_lots.product_id = products.id
                AND product_lots.quantity > 0
                AND (product_lots.expiration_date IS NULL OR product_lots.expiration_date >= ' . (DB::connection()->getDriverName() === 'sqlite' ? 'DATE("now")' : 'CURDATE()') . ')
            ) AS cost_min'),
            //  cost max solo tiene encuenta los lotes que su quantity sean mayor a 0
            DB::raw('(
                SELECT COALESCE(MAX(unit_cost), 0)
                FROM product_lots 
                WHERE product_lots.product_id = products.id
                AND product_lots.quantity > 0
                AND (product_lots.expiration_date IS NULL OR product_lots.expiration_date >= ' . (DB::connection()->getDriverName() === 'sqlite' ? 'DATE("now")' : 'CURDATE()') . ')
            ) AS cost_max'),
        ];

        $consulta = Product::select($columnas);
        $consulta->where('is_scarce', false)
            ->where(function ($q) {
                $q->whereNull('products.group_id')
                  ->orWhere(function ($uq) {
                      $uq->where('products.is_unified_group', '=', 1)
                         ->whereRaw('products.id = (
                             SELECT MIN(u.id) 
                             FROM products as u 
                             WHERE u.group_id = products.group_id 
                             AND u.is_unified_group = 1 
                             AND u.deleted_at IS NULL AND COALESCE(u.is_pending_approval, 0) = 0 
                             AND u.is_scarce = 0
                         )');
                  })
                  ->orWhere(function ($nuq) {
                      $nuq->where(function ($sub) {
                          $sub->where('products.is_unified_group', '=', 0)
                              ->orWhereNull('products.is_unified_group');
                      })
                      ->whereNotExists(function ($sq) {
                          $sq->select(\Illuminate\Support\Facades\DB::raw(1))
                              ->from('products as u')
                              ->whereColumn('u.group_id', 'products.group_id')
                              ->where('u.is_unified_group', '=', 1)
                              ->whereNull('u.deleted_at')
                              ->where('u.is_pending_approval', false)
                              ->where('u.is_scarce', false);
                      });
                  });
            })
            ->when(!($filtros['show_ignored'] ?? false), function ($q) {
                $nowStr = now()->format('Y-m-d H:i:s');
                $q->where(function ($sq) use ($nowStr) {
                    $sq->whereNull('products.ignore_until')
                       ->orWhere('products.ignore_until', '<=', $nowStr);
                });
            })
            // Excluir productos bloqueados por tener lotes con vencimiento <= 120 días
            ->whereRaw("NOT ({$this->subConsultaBloqueoVencimiento})")
            ->with([
                "laboratory",
                "group",
            ]);

        if (array_key_exists("id", $filtros) && !empty($filtros["id"])) {
            $consulta->where("id", $filtros["id"]);
        }

        if (empty($filtros["ids_in"]) && array_key_exists("isColombian", $filtros)) {
            if ($filtros["isColombian"] == true || $filtros["isColombian"] === "true") {
                $consulta->where("products.is_colombian_origin", "=", 1);
            } elseif ($filtros["isColombian"] === false || $filtros["isColombian"] === "false") {
                $consulta->where(function ($q) {
                    $q->where("products.is_colombian_origin", "=", 0)
                      ->orWhereNull("products.is_colombian_origin");
                });
            }
        } elseif (empty($filtros["ids_in"]) && array_key_exists("is_colombia", $filtros)) {
            if ($filtros["is_colombia"] == true || $filtros["is_colombia"] === "true") {
                $consulta->where("products.is_colombian_origin", "=", 1);
            } else if ($filtros["is_colombia"] == false || $filtros["is_colombia"] === "false") {
                $consulta->where(function ($q) {
                    $q->where("products.is_colombian_origin", "=", 0)
                      ->orWhereNull("products.is_colombian_origin");
                });
            }
        }

        if (empty($filtros["ids_in"]) && array_key_exists("isNovaventa", $filtros)) {
            if ($filtros["isNovaventa"] == true || $filtros["isNovaventa"] === "true") {
                $consulta->where("products.is_novaventa", "=", 1);
            } elseif ($filtros["isNovaventa"] === false || $filtros["isNovaventa"] === "false") {
                $consulta->where(function ($q) {
                    $q->where("products.is_novaventa", "=", 0)
                      ->orWhereNull("products.is_novaventa");
                });
            }
        }

        if (empty($filtros["ids_in"]) && array_key_exists("is_ordered", $filtros)) {
            $consulta->where("is_ordered", "=", $filtros["is_ordered"]);
        }

        if (empty($filtros["ids_in"]) && array_key_exists("product", $filtros)) {
            if (count($filtros["product"]) > 0) {
                $consulta->whereIn("id", $filtros["product"]);
            }
        }

        if (array_key_exists("ids_in", $filtros)) {
            if (count($filtros["ids_in"]) > 0) {
                $consulta->whereIn("id", $filtros["ids_in"]);
            }
        }

        if (empty($filtros["ids_in"]) && array_key_exists("laboratoryId", $filtros)) {
            if (count($filtros["laboratoryId"]) > 0) {
                $consulta->whereIn("laboratory_id", $filtros["laboratoryId"]);
            }
        }

        if (empty($filtros["ids_in"]) && array_key_exists("supplier_id", $filtros) && !empty($filtros["supplier_id"])) {
            if (!empty($filtros["only_best_supplier"])) {
                $supplierId = (int)$filtros["supplier_id"];
                $consulta->whereExists(function ($query) use ($supplierId) {
                    $query->select(DB::raw(1))
                        ->from('product_suppliers as ps_curr')
                        ->whereColumn('ps_curr.product_id', 'products.id')
                        ->where('ps_curr.supplier_id', $supplierId)
                        ->where(function ($q) {
                            $q->where('ps_curr.created_at', '>=', now()->subDays(30))
                              ->orWhere('ps_curr.updated_at', '>=', now()->subDays(30));
                        })
                        ->where(function ($q) {
                            $minExp = now()->addMonths(6)->toDateString();
                            $q->whereNull('ps_curr.expiration')
                              ->orWhere('ps_curr.expiration', '>', $minExp);
                        })
                        ->where(function ($q) {
                            $q->where('ps_curr.unit_cost_usd', '>', 0)
                              ->orWhere('ps_curr.unit_cost_usd_with_discount', '>', 0);
                        })
                        ->whereRaw("(CASE WHEN ps_curr.unit_cost_usd_with_discount > 0 THEN ps_curr.unit_cost_usd_with_discount ELSE ps_curr.unit_cost_usd END) <= (
                            SELECT MIN(CASE WHEN ps_all.unit_cost_usd_with_discount > 0 THEN ps_all.unit_cost_usd_with_discount ELSE ps_all.unit_cost_usd END)
                            FROM product_suppliers as ps_all
                            WHERE ps_all.product_id = products.id
                              AND (ps_all.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) OR ps_all.updated_at >= DATE_SUB(NOW(), INTERVAL 30 DAY))
                              AND (ps_all.expiration IS NULL OR ps_all.expiration > DATE_ADD(CURDATE(), INTERVAL 6 MONTH))
                              AND (ps_all.unit_cost_usd > 0 OR ps_all.unit_cost_usd_with_discount > 0)
                        )");
                });
            } else {
                $consulta->whereHas("productSuppliers", function ($sq) use ($filtros) {
                    $sq->where("supplier_id", $filtros["supplier_id"]);
                });
            }
        } elseif (empty($filtros["ids_in"]) && !empty($filtros["only_best_supplier"])) {
            $consulta->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('product_suppliers as ps_all')
                    ->whereColumn('ps_all.product_id', 'products.id')
                    ->where(function ($q) {
                        $q->where('ps_all.created_at', '>=', now()->subDays(30))
                          ->orWhere('ps_all.updated_at', '>=', now()->subDays(30));
                    })
                    ->where(function ($q) {
                        $minExp = now()->addMonths(6)->toDateString();
                        $q->whereNull('ps_all.expiration')
                          ->orWhere('ps_all.expiration', '>', $minExp);
                    })
                    ->where(function ($q) {
                        $q->where('ps_all.unit_cost_usd', '>', 0)
                          ->orWhere('ps_all.unit_cost_usd_with_discount', '>', 0);
                    })
                    ->whereRaw("(CASE WHEN ps_all.unit_cost_usd_with_discount > 0 THEN ps_all.unit_cost_usd_with_discount ELSE ps_all.unit_cost_usd END) < products.unit_cost");
            });
        }

        if (array_key_exists("tipo_vista", $filtros) && $filtros["tipo_vista"] == true) {
            $consulta->join("groups_products", "products.group_id", "=", "groups_products.id")
                ->orderBy("groups_products.name", "ASC");
        } elseif (empty($filtros["ids_in"]) && array_key_exists("groups", $filtros)) {
            if (count($filtros["groups"]) > 0) {
                $consulta->whereIn("products.group_id", $filtros["groups"]);
            }
        }

        if (empty($filtros["ids_in"]) && array_key_exists("q", $filtros) && $filtros["q"] != "") {
            $isStrictSearch = $filtros["isStrictSearch"] ?? false;
            $searchTerm = $filtros["q"];

            $consulta->leftJoin("laboratories", "laboratories.id", "=", "products.laboratory_id");

            $consulta->where(function ($query) use ($searchTerm, $isStrictSearch) {
                if ($isStrictSearch) {
                    $escapedTerm = preg_quote($searchTerm, '/');
                    $pattern = "(^|[^a-zA-Z0-9]){$escapedTerm}([^a-zA-Z0-9]|$)";
                    $query->whereRaw("products.name REGEXP ?", [$pattern])
                        ->orWhereRaw("products.active_ingredient REGEXP ?", [$pattern])
                        ->orWhere("products.barcode", "=", $searchTerm)
                        ->orWhere("products.id", "=", $searchTerm);
                } else {
                    $words = explode(' ', trim($searchTerm));
                    foreach ($words as $word) {
                        $word = trim($word);
                        if (empty($word)) continue;
                        $query->where(function ($wordQuery) use ($word) {
                            $wordQuery->where("products.name", "like", "%" . $word . "%")
                                ->orWhere("products.active_ingredient", "like", "%" . $word . "%")
                                ->orWhere("products.id", "like", "%" . $word . "%")
                                ->orWhere("laboratories.name", "like", "%" . $word . "%");
                        });
                    }
                }
            });
        }

        if (empty($filtros["ids_in"]) && array_key_exists("without_supplier", $filtros) && $filtros["without_supplier"]) {
            $consulta->doesntHave("productSuppliers");
        }

        // Si ya establecimos ids_in, omitimos este cálculo para no chocar con las fórmulas del Asistente
        if (array_key_exists("stock", $filtros) && empty($filtros["ids_in"])) {
            if ($filtros["stock"] == "exceso") {
                $consulta->having("solicitar", "<", 0);
            }
            if ($filtros["stock"] == "fallas") {
                $consulta->having("solicitar", ">", 0);
            }
        }

        if (array_key_exists("hasStock", $filtros) && empty($filtros["ids_in"])) {
            $hasStockVal = $filtros["hasStock"];
            if ($hasStockVal === true || $hasStockVal === 'true' || $hasStockVal === 'with' || $hasStockVal === 1) {
                $consulta->whereHas('lots', function ($lq) {
                    $lq->where('quantity', '>', 0)
                       ->where(function ($eq) {
                           $eq->whereNull('expiration_date')
                              ->orWhere('expiration_date', '>=', DB::connection()->getDriverName() === 'sqlite' ? DB::raw('DATE("now")') : DB::raw('CURDATE()'));
                       });
                });
            } elseif ($hasStockVal === false || $hasStockVal === 'false' || $hasStockVal === 'without' || $hasStockVal === 0) {
                $consulta->whereDoesntHave('lots', function ($lq) {
                    $lq->where('quantity', '>', 0)
                       ->where(function ($eq) {
                           $eq->whereNull('expiration_date')
                              ->orWhere('expiration_date', '>=', DB::connection()->getDriverName() === 'sqlite' ? DB::raw('DATE("now")') : DB::raw('CURDATE()'));
                       });
                });
            }
        }

        if (empty($filtros["ids_in"]) && array_key_exists("startDate", $filtros) && array_key_exists("endDate", $filtros)) {
            $consulta->whereHas("lots", function ($query) use ($filtros) {
                $query->whereBetween("expiration_date", [$filtros["startDate"], $filtros["endDate"]]);
            });
        }

        if (array_key_exists("sortBy", $filtros) && array_key_exists("orderBy", $filtros)) {
            $sortCol = $filtros["sortBy"];
            $sortDir = strtolower($filtros["orderBy"]) === 'desc' ? 'desc' : 'asc';
            
            $subqueryAO = '(
                SELECT COALESCE(SUM(aod.quantity), 0)
                FROM auto_order_details aod
                JOIN auto_orders ao ON ao.id = aod.order_id
                JOIN product_suppliers ps ON ps.id = aod.product_suppliers_id
                WHERE ps.product_id = products.id
                AND ao.status IN (0, 1)
                AND aod.status = 0
                AND ao.deleted_at IS NULL
                AND aod.deleted_at IS NULL
            )';
            
            if ($sortCol === 'lote_quantity' || $sortCol === 'stock') {
                $consulta->orderByRaw("(" . $this->subConsultaParaCalcularStockPorLotes . ") $sortDir");
            } elseif ($sortCol === 'total_sold_completed') {
                $consulta->orderByRaw("($ventasIndividualDelProducto) $sortDir");
            } elseif ($sortCol === 'promedio_calculado') {
                $consulta->orderByRaw("($promedio_calculado) $sortDir");
            } elseif ($sortCol === 'totalQuantityInAutoOrder') {
                $consulta->orderByRaw("($subqueryAO) $sortDir");
            } elseif ($sortCol === 'solicitar') {
                $calcSolicitarSales = "(($ventasIndividualDelProducto) - {$this->subConsultaParaCalcularStockPorLotes} - $subqueryAO)";
                $consulta->orderByRaw("(CASE 
                    WHEN $calcSolicitarSales > 0 THEN CEIL($calcSolicitarSales) 
                    ELSE FLOOR($calcSolicitarSales) 
                END) $sortDir");
            } elseif ($sortCol === 'best_supplier_percentage') {
                $supplierWhere = !empty($filtros['supplier_id']) ? "AND ps.supplier_id = " . (int)$filtros['supplier_id'] : "";
                $subqueryBestSupplierPrice = "(
                    SELECT MIN(
                        CASE 
                            WHEN ps.unit_cost_usd_with_discount > 0 THEN ps.unit_cost_usd_with_discount 
                            ELSE ps.unit_cost_usd 
                        END
                    )
                    FROM product_suppliers ps
                    WHERE ps.product_id = products.id
                      $supplierWhere
                      AND (ps.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) OR ps.updated_at >= DATE_SUB(NOW(), INTERVAL 30 DAY))
                      AND (ps.expiration IS NULL OR ps.expiration > DATE_ADD(CURDATE(), INTERVAL 6 MONTH))
                      AND (ps.unit_cost_usd > 0 OR ps.unit_cost_usd_with_discount > 0)
                )";
                $subqueryVariation = "CASE 
                    WHEN products.unit_cost > 0 THEN 
                        (((($subqueryBestSupplierPrice) - products.unit_cost) / products.unit_cost) * 100)
                    ELSE 9999
                END";
                $consulta->whereRaw("($subqueryBestSupplierPrice) > 0");
                $dbSortDir = $sortDir === 'desc' ? 'ASC' : 'DESC';
                $consulta->orderByRaw("($subqueryVariation) $dbSortDir");
            } else {
                $consulta->orderBy($sortCol, $sortDir);
            }
        } else {
            $consulta->orderBy("solicitar", "DESC");
        }


        return $consulta;
    }

    public function filtrarIndividualProductForAssistantReportTypeAveragesWithoutPaginate($filtros): Collection
    {
        $consulta = $this->builerFiltrarIndividualProductForAssistantReportTypeAverage($filtros);

        return $consulta->get();
    }

    public function filtrarIndividualProductForAssistantReportTypeAveragesWithPaginate($filtros, $perPage = 10): LengthAwarePaginator
    {
        $consulta = $this->builerFiltrarIndividualProductForAssistantReportTypeAverage($filtros);

        return $consulta->paginate($perPage);
    }

    public function filtrarIndividualProductForAssistantReportTypeSalesWithoutPaginate($filtros): Collection
    {
        $consulta = $this->builerFiltrarIndividualProductForAssistantReportTypeSales($filtros);

        return $consulta->get();
    }

    public function filtrarIndividualProductForAssistantReportTypeSalesWithPaginate($filtros, $perPage = 10): LengthAwarePaginator
    {
        $consulta = $this->builerFiltrarIndividualProductForAssistantReportTypeSales($filtros);

        return $consulta->paginate($perPage);
    }

    public function filtrarIndividualProductForAssistantReportTypeSalesToArray($filtros): array
    {
        $consulta = $this->builerFiltrarIndividualProductForAssistantReportTypeSales($filtros);

        return $consulta->get()->toArray();
    }

    public function getUniqueIdsForIaReport($filtros, $porGrupo = false): array
    {
        // 1. Definir subconsultas y variables base
        $subqueryStock = 'CASE 
            WHEN products.is_unified_group = 1 AND products.group_id IS NOT NULL THEN (
                SELECT COALESCE(SUM(quantity), 0) 
                FROM product_lots 
                JOIN products as u_p ON u_p.id = product_lots.product_id
                WHERE u_p.group_id = products.group_id 
                AND u_p.is_unified_group = 1
                AND u_p.deleted_at IS NULL AND COALESCE(u_p.is_pending_approval, 0) = 0 
                AND u_p.is_scarce = 0
            )
            ELSE (
                SELECT COALESCE (SUM(quantity), 0) 
                FROM product_lots 
                WHERE product_id = products.id 
            )
        END';

        $subqueryAO = 'CASE 
            WHEN products.is_unified_group = 1 AND products.group_id IS NOT NULL THEN (
                SELECT COALESCE(SUM(aod.quantity), 0)
                FROM auto_order_details aod
                JOIN auto_orders ao ON ao.id = aod.order_id
                JOIN product_suppliers ps ON ps.id = aod.product_suppliers_id
                JOIN products as u_p ON u_p.id = ps.product_id
                WHERE u_p.group_id = products.group_id
                AND u_p.is_unified_group = 1
                AND u_p.deleted_at IS NULL AND COALESCE(u_p.is_pending_approval, 0) = 0 
                AND u_p.is_scarce = 0
                AND ao.status IN (0, 1)
                AND aod.status = 0
                AND ao.deleted_at IS NULL
                AND aod.deleted_at IS NULL
            )
            ELSE (
                SELECT COALESCE(SUM(aod.quantity), 0)
                FROM auto_order_details aod
                JOIN auto_orders ao ON ao.id = aod.order_id
                JOIN product_suppliers ps ON ps.id = aod.product_suppliers_id
                WHERE ps.product_id = products.id
                AND ao.status IN (0, 1)
                AND aod.status = 0
                AND ao.deleted_at IS NULL
                AND aod.deleted_at IS NULL
            )
        END';

        $subqueryTotalSold = 'CASE 
            WHEN products.is_unified_group = 1 AND products.group_id IS NOT NULL THEN (
                SELECT COALESCE(SUM(order_details.quantity), 0)
                FROM order_details
                JOIN orders ON orders.id = order_details.order_id
                JOIN products as u_p ON u_p.id = order_details.product_id
                WHERE u_p.group_id = products.group_id
                AND u_p.is_unified_group = 1
                AND u_p.deleted_at IS NULL AND COALESCE(u_p.is_pending_approval, 0) = 0 
                AND u_p.is_scarce = 0
                AND COALESCE(orders.order_date, orders.created_at) BETWEEN \'' . ($filtros["previousDate"] ?? date('Y-m-d', strtotime('-30 days'))) . '\' AND \'' . ($filtros["dateToday"] ?? date('Y-m-d H:i:s')) . '\'
                AND orders.status IN (' . self::VALID_SALE_ORDER_STATUSES_SQL . ')
            )
            ELSE (
                SELECT COALESCE(SUM(order_details.quantity), 0)
                FROM order_details
                JOIN orders ON orders.id = order_details.order_id
                WHERE order_details.product_id = products.id
                AND COALESCE(orders.order_date, orders.created_at) BETWEEN \'' . ($filtros["previousDate"] ?? date('Y-m-d', strtotime('-30 days'))) . '\' AND \'' . ($filtros["dateToday"] ?? date('Y-m-d H:i:s')) . '\'
                AND orders.status IN (' . self::VALID_SALE_ORDER_STATUSES_SQL . ')
            )
        END';

        // Promedio calculado según lapso
        $lapso = $filtros["lapso_de_tiempo"] ?? "1 month";
        $sumSalesAverage = 'CASE 
            WHEN products.is_unified_group = 1 AND products.group_id IS NOT NULL THEN (
                SELECT COALESCE(SUM(sales_average), 0)
                FROM products as u_p
                WHERE u_p.group_id = products.group_id
                AND u_p.is_unified_group = 1
                AND u_p.deleted_at IS NULL AND COALESCE(u_p.is_pending_approval, 0) = 0 
                AND u_p.is_scarce = 0
            )
            ELSE products.sales_average
        END';

        $promedio_calculado = match($lapso) {
            "7 days"  => "($sumSalesAverage) / 4",
            "15 days" => "($sumSalesAverage) / 2",
            "1 month" => "($sumSalesAverage)",
            "3 month" => "($sumSalesAverage) * 3",
            "6 month" => "($sumSalesAverage) * 6",
            "1 year"  => "($sumSalesAverage) * 12",
            default    => "($sumSalesAverage)",
        };

        // Solicitar según tipo de filtración
        $tipo = $filtros["tipo_filtracion"] ?? "average";
        if ($tipo === "combinado") {
            // Demanda ponderada combinada: ((ventas + promedio) / 2) - stock - AO
            $demanda = '((' . $subqueryTotalSold . ' + ' . $promedio_calculado . ') / 2)';
            $solicitarRaw = '(' . $demanda . ' - ' . $subqueryStock . ' - ' . $subqueryAO . ')';
        } elseif ($tipo === "sales") {
            $solicitarRaw = '(' . $subqueryTotalSold . ' - ' . $subqueryStock . ' - ' . $subqueryAO . ')';
        } elseif ($tipo === "weighted" || $tipo === "stockout_adjusted_rop" || $tipo === "stockout_adjusted_rop_plus" || $tipo === "stockout_adjusted_rop_hiperplus") {
            $sumSalesWeighted = 'CASE 
                WHEN products.is_unified_group = 1 AND products.group_id IS NOT NULL THEN (
                    SELECT COALESCE(SUM(COALESCE(NULLIF(sales_average_weighted, 0), sales_average, 0)), 0)
                    FROM products as u_p
                    WHERE u_p.group_id = products.group_id
                    AND u_p.is_unified_group = 1
                    AND u_p.deleted_at IS NULL AND COALESCE(u_p.is_pending_approval, 0) = 0 
                    AND u_p.is_scarce = 0
                )
                ELSE COALESCE(NULLIF(products.sales_average_weighted, 0), products.sales_average, 0)
            END';
            $vpdSql = "(($sumSalesWeighted) / 30)";
            $ropDaysSql = "CASE WHEN products.is_colombian_origin = 1 THEN 21 ELSE 14 END";
            $ropSql = "($vpdSql * $ropDaysSql)";
            $coverageDays = match($lapso) {
                "7 days"  => 7,
                "15 days" => 15,
                "1 month" => 30,
                "2 month", "2 months" => 60,
                "3 month", "3 months" => 90,
                "6 month", "6 months" => 180,
                "1 year", "12 month"  => 365,
                default    => 30,
            };
            $targetStockSql = "($vpdSql * $coverageDays)";
            $stockEfectivoSql = "($subqueryStock + $subqueryAO)";
            $solicitarRaw = "CASE 
                WHEN $stockEfectivoSql <= $ropSql THEN ($targetStockSql - $stockEfectivoSql)
                ELSE (CASE WHEN ($targetStockSql - $stockEfectivoSql) < 0 THEN ($targetStockSql - $stockEfectivoSql) ELSE 0 END)
            END";
        } else {
            $solicitarRaw = '(' . $promedio_calculado . ' - ' . $subqueryStock . ' - ' . $subqueryAO . ')';
        }

        $ceilFunc = DB::connection()->getDriverName() === 'sqlite' ? 'ROUND' : 'CEIL';
        $floorFunc = DB::connection()->getDriverName() === 'sqlite' ? 'ROUND' : 'FLOOR';

        $solicitarCol = "CASE 
                WHEN ($solicitarRaw) > 0 THEN $ceilFunc($solicitarRaw) 
                ELSE $floorFunc($solicitarRaw) 
            END";

        // 2. Construir Query
        $query = Product::query()
            ->where('is_scarce', false)
            ->where(function ($q) {
                $q->whereNull('products.group_id')
                  ->orWhere(function ($uq) {
                      $uq->where('products.is_unified_group', '=', 1)
                         ->whereRaw('products.id = (
                             SELECT MIN(u.id) 
                             FROM products as u 
                             WHERE u.group_id = products.group_id 
                             AND u.is_unified_group = 1 
                             AND u.deleted_at IS NULL AND COALESCE(u.is_pending_approval, 0) = 0 
                             AND u.is_scarce = 0
                         )');
                  })
                  ->orWhere(function ($nuq) {
                      $nuq->where(function ($sub) {
                          $sub->where('products.is_unified_group', '=', 0)
                              ->orWhereNull('products.is_unified_group');
                      })
                      ->whereNotExists(function ($sq) {
                          $sq->select(\Illuminate\Support\Facades\DB::raw(1))
                              ->from('products as u')
                              ->whereColumn('u.group_id', 'products.group_id')
                              ->where('u.is_unified_group', '=', 1)
                              ->whereNull('u.deleted_at')
                              ->where('u.is_pending_approval', false)
                              ->where('u.is_scarce', false);
                      });
                  });
            })
            ->when(!($filtros['show_ignored'] ?? false), function ($q) {
                $nowStr = now()->format('Y-m-d H:i:s');
                $q->where(function ($sq) use ($nowStr) {
                    $sq->whereNull('ignore_until')
                       ->orWhere('ignore_until', '<=', $nowStr);
                });
            })
            // Excluir productos bloqueados por tener lotes con vencimiento <= 120 días
            ->whereRaw("NOT ({$this->subConsultaBloqueoVencimiento})");

        // Aplicar filtros directos de producto en la cláusula WHERE (Reducen drásticamente el universo de datos)
        if (!empty($filtros["ids_in"])) {
            $query->whereIn("products.id", $filtros["ids_in"]);
        }
        if (empty($filtros["ids_in"]) && array_key_exists("laboratoryId", $filtros) && !empty($filtros["laboratoryId"])) {
            $query->whereIn("products.laboratory_id", $filtros["laboratoryId"]);
        }
        if (array_key_exists("groups", $filtros) && !empty($filtros["groups"])) {
            $query->whereIn("products.group_id", $filtros["groups"]);
        }
        if (array_key_exists("isColombian", $filtros)) {
            if ($filtros["isColombian"] == true || $filtros["isColombian"] === "true") {
                $query->where("products.is_colombian_origin", "=", 1);
            } elseif ($filtros["isColombian"] === false || $filtros["isColombian"] === "false") {
                $query->where(function ($q) {
                    $q->where("products.is_colombian_origin", "=", 0)
                      ->orWhereNull("products.is_colombian_origin");
                });
            }
        }

        if (array_key_exists("isNovaventa", $filtros)) {
            if ($filtros["isNovaventa"] == true || $filtros["isNovaventa"] === "true") {
                $query->where("products.is_novaventa", "=", 1);
            } elseif ($filtros["isNovaventa"] === false || $filtros["isNovaventa"] === "false") {
                $query->where(function ($q) {
                    $q->where("products.is_novaventa", "=", 0)
                      ->orWhereNull("products.is_novaventa");
                });
            }
        }

        if (array_key_exists("q", $filtros) && $filtros["q"] != "") {
            $query->leftJoin("laboratories", "laboratories.id", "=", "products.laboratory_id");
            $query->leftJoin("groups_products", "groups_products.id", "=", "products.group_id");
            $searchTerm = $filtros["q"];
            $words = explode(' ', trim($searchTerm));
            $query->where(function ($q) use ($words) {
                foreach ($words as $word) {
                    $word = trim($word);
                    if (empty($word)) continue;
                    $q->where(function ($wordQuery) use ($word) {
                        $wordQuery->where("products.name", "like", "%" . $word . "%")
                            ->orWhere("products.active_ingredient", "like", "%" . $word . "%")
                            ->orWhere("products.barcode", "like", "%" . $word . "%")
                            ->orWhere("products.id", "like", "%" . $word . "%")
                            ->orWhere("laboratories.name", "like", "%" . $word . "%")
                            ->orWhere("groups_products.name", "like", "%" . $word . "%");
                    });
                }
            });
        }

        // Seleccionar solicitar para usar en el teniendo (HAVING) sólo sobre los productos ya filtrados
        $query->select('products.id', 'products.group_id', 'products.name', \Illuminate\Support\Facades\DB::raw("$solicitarCol AS solicitar"));

        if (array_key_exists("hasStock", $filtros)) {
            $hasStockVal = $filtros["hasStock"];
            if ($hasStockVal === true || $hasStockVal === 'true' || $hasStockVal === 1) {
                $query->whereRaw("($subqueryStock) > 0");
            } elseif ($hasStockVal === false || $hasStockVal === 'false' || $hasStockVal === 0) {
                $query->whereRaw("($subqueryStock) = 0");
            }
        }

        // 3. Aplicar Filtro de Stock (HAVING)
        if (array_key_exists("stock", $filtros) && $filtros["stock"] !== 'all') {
            if ($filtros["stock"] == "exceso") {
                $query->having("solicitar", "<", 0);
            } elseif ($filtros["stock"] == "fallas") {
                $query->having("solicitar", ">", 0);
            }
        }

        // 4. Ordenamiento Dinámico
        $sortCol = !empty($filtros['sortBy']) ? $filtros['sortBy'] : 'products.name';
        $sortDir = strtolower(!empty($filtros['orderBy']) ? $filtros['orderBy'] : 'asc') === 'desc' ? 'desc' : 'asc';

        // Mapeo de columnas de ordenamiento para tablas
        if ($sortCol === 'lote_quantity' || $sortCol === 'stock') {
            $query->orderByRaw("($subqueryStock) $sortDir");
        } elseif ($sortCol === 'total_sold_completed') {
            $query->orderByRaw("($subqueryTotalSold) $sortDir");
        } elseif ($sortCol === 'promedio_calculado') {
            $query->orderByRaw("($promedio_calculado) $sortDir");
        } elseif ($sortCol === 'totalQuantityInAutoOrder') {
            $query->orderByRaw("($subqueryAO) $sortDir");
        } elseif ($sortCol === 'solicitar') {
            $query->orderByRaw("($solicitarCol) $sortDir");
        } elseif ($sortCol === 'best_supplier_percentage') {
            $subqueryBestSupplierPrice = '(
                SELECT MIN(
                    CASE 
                        WHEN ps.unit_cost_usd_with_discount > 0 THEN ps.unit_cost_usd_with_discount 
                        ELSE ps.unit_cost 
                    END
                )
                FROM product_suppliers ps
                WHERE ps.product_id = products.id
                  AND ps.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
                  AND (ps.expiration IS NULL OR ps.expiration > DATE_ADD(CURDATE(), INTERVAL 6 MONTH))
            )';
            $subqueryVariation = "CASE 
                WHEN products.unit_cost > 0 THEN 
                    ((($subqueryBestSupplierPrice) - products.unit_cost) / products.unit_cost) * 100
                ELSE 0
            END";
            $dbSortDir = $sortDir === 'desc' ? 'asc' : 'desc';
            $query->whereRaw("($subqueryBestSupplierPrice) > 0");
            $query->orderByRaw("($subqueryVariation) $dbSortDir");
        } elseif ($sortCol === 'preferencia_product') {
            // Como preferencia requiere group_sales_average_sum, lo manejamos con una subconsulta simplificada o por products.name si falla
            $query->orderBy('products.name', 'ASC');
        } else {
            $query->orderBy($sortCol, $sortDir);
        }

        if ($porGrupo) {
            return $query
                ->join('groups_products', 'products.group_id', '=', 'groups_products.id')
                ->addSelect('groups_products.name')
                // No aplicar el orden dinámico aquí si es por grupo, habitualmente es alfabético
                ->orderBy('groups_products.name', 'ASC')
                ->get()
                ->pluck('group_id')
                ->unique()
                ->values()
                ->toArray();
        }

        return $query->get()
            ->pluck('id')
            ->toArray();
    }
}
