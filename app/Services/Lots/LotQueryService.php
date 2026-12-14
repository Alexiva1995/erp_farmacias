<?php

declare(strict_types=1);

namespace App\Services\Lots;

use App\Models\Product;
use App\Models\ProductLot;
use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LotQueryService
{
    public function getFilteredQuery(Request $request)
    {
        $isLightweight = $request->boolean('lightweight');
        $with = [
            'product:id,name,active_ingredient,presentation,unit_of_measure,photo_url,psychotropic,iva,is_colombian_origin,requires_cold_chain,laboratory_id,origin_id',
            'product.laboratory:id,name',
        ];

        if (!$isLightweight) {
            $with[] = 'product.origin:id,name';
            $with[] = 'supplier:id,name';
        } else {
            $with[] = 'supplier:id,name';
        }

        if (Schema::hasTable('product_variants')) {
            $with[] = 'variant:id,product_id,sku,barcode,attribute_type,attribute_value';
        }

        $subRecipesFilter = $request->input('subRecipesFilter') ?? $request->input('sub_recipes_filter');

        $query = ProductLot::query()
            ->select('product_lots.*')
            ->when($subRecipesFilter === 'only', function ($q) {
                $q->whereHas('product', function ($productQuery) {
                    $productQuery->where('is_sub_recipe', true);
                });
            })
            ->when($subRecipesFilter !== 'only' && $subRecipesFilter !== 'all', function ($q) {
                $q->whereHas('product', function ($productQuery) {
                    $productQuery->where('is_sub_recipe', false)->orWhereNull('is_sub_recipe');
                });
            })
            ->with($with);

        $isStrictSearch = filter_var($request->get('isStrictSearch'), FILTER_VALIDATE_BOOLEAN);

        if ($request->filled('productId')) {
            $query->where('product_id', $request->input('productId'));
        }
        // Removido el filtro de cantidad > 0 para mostrar todos los lotes

        $searchTerm = $request->input('search') ?? $request->input('q');
        if (!empty($searchTerm)) {
            $isMysql = DB::getDriverName() === 'mysql';
            $query->where(function ($q) use ($searchTerm, $isStrictSearch, $isMysql) {
                if ($isStrictSearch && $isMysql) {
                    // Búsqueda estricta: usar REGEXP con límites de palabra para coincidencias exactas en MySQL
                    $escapedTerm = preg_quote($searchTerm, '/');
                    $pattern = "(^|[^a-zA-Z0-9]){$escapedTerm}([^a-zA-Z0-9]|$)";

                    $q->whereRaw("lot_number REGEXP ?", [$pattern])
                        ->orWhereHas('product', function ($productQuery) use ($pattern, $searchTerm) {
                            $productQuery->whereRaw("name REGEXP ?", [$pattern])
                                ->orWhereRaw("active_ingredient REGEXP ?", [$pattern])
                                ->orWhere('barcode', '=', $searchTerm)
                                ->orWhere('id', '=', $searchTerm);
                        })
                        ->orWhereHas('supplier', function ($supplierQuery) use ($pattern) {
                            $supplierQuery->whereRaw("name REGEXP ?", [$pattern]);
                        });
                } elseif ($isStrictSearch) {
                    // Fallback compatible con SQLite (tests) cuando no existe REGEXP nativo
                    $likeTerm = "%{$searchTerm}%";
                    $q->where('lot_number', '=', $searchTerm)
                        ->orWhereHas('product', function ($productQuery) use ($likeTerm, $searchTerm) {
                            $productQuery->where('name', 'like', $likeTerm)
                                ->orWhere('active_ingredient', 'like', $likeTerm)
                                ->orWhere('barcode', '=', $searchTerm)
                                ->orWhere('id', '=', $searchTerm);
                        })
                        ->orWhereHas('supplier', function ($supplierQuery) use ($likeTerm) {
                            $supplierQuery->where('name', 'like', $likeTerm);
                        });
                } else {
                    // Búsqueda normal: permite coincidencias parciales
                    $words = explode(' ', trim($searchTerm));
                    $q->where(function ($wordClauses) use ($words, $searchTerm) {
                        foreach ($words as $word) {
                            $word = trim($word);
                            if (empty($word))
                                continue;
                            $wordPattern = "%{$word}%";
                            $wordClauses->where(function ($fieldClauses) use ($wordPattern, $searchTerm) {
                                $fieldClauses->orWhere('lot_number', 'like', $wordPattern)
                                    ->orWhereHas('product', function ($productQuery) use ($wordPattern, $searchTerm) {
                                        $productQuery->where('name', 'like', $wordPattern)
                                            ->orWhere('active_ingredient', 'like', $wordPattern)
                                            ->orWhere('barcode', 'like', $wordPattern)
                                            ->orWhere('id', 'like', $wordPattern)
                                            ->orWhereHas('laboratory', function ($labQuery) use ($wordPattern) {
                                                $labQuery->where('name', 'like', $wordPattern);
                                            });
                                    })
                                    ->orWhereHas('supplier', function ($supplierQuery) use ($wordPattern) {
                                        $supplierQuery->where('name', 'like', $wordPattern);
                                    });
                            });
                        }
                    });
                }
            });
        }

        $laboratoryId = $request->input('laboratoryId') ?? $request->input('laboratory_id');
        if (!empty($laboratoryId)) {
            $query->whereHas('product', function ($productQuery) use ($laboratoryId) {
                $productQuery->where('laboratory_id', $laboratoryId);
            });
        }

        $originId = $request->input('originId') ?? $request->input('origin_id');
        if (!empty($originId)) {
            $query->whereHas('product', function ($productQuery) use ($originId) {
                $productQuery->where('origin_id', $originId);
            });
        }

        $hasStockRaw = $request->input('hasStock') ?? $request->input('has_stock');
        if ($hasStockRaw !== null && $hasStockRaw !== '') {
            $hasStock = filter_var($hasStockRaw, FILTER_VALIDATE_BOOLEAN);
            if ($hasStock) {
                $query->where('quantity', '>', 0);
            } else {
                $query->where('quantity', '<=', 0);
            }
        }

        $startDate = $request->input('startDate') ?? $request->input('start_date');
        if (!empty($startDate)) {
            $query->where('product_lots.expiration_date', '>=', $startDate);
        }

        $endDate = $request->input('endDate') ?? $request->input('end_date');
        if (!empty($endDate)) {
            $query->where('product_lots.expiration_date', '<=', $endDate);
        }

        $status = $request->input('status');
        if (!empty($status)) {
            $this->applyStatusFilter($query, (string) $status);
        }

        $locationFilter = $request->input('location_id') ?? $request->input('locationId') ?? $request->input('location');
        if ($locationFilter !== null && $locationFilter !== '') {
            $this->applyLocationFilter($query, (string) $locationFilter);
        }

        if (filter_var($request->input('requires_cold_chain'), FILTER_VALIDATE_BOOLEAN)) {
            $query->whereHas('product', function ($productQuery) {
                $productQuery->where('products.requires_cold_chain', 1);
            });
        }

        if (filter_var($request->input('psychotropic'), FILTER_VALIDATE_BOOLEAN)) {
            $query->whereHas('product', function ($productQuery) {
                $productQuery->where('products.psychotropic', 1);
            });
        }

        // Aplicar ordenamiento
        $sortBy = $request->input('sortBy', 'id');
        $orderBy = $request->input('orderBy', 'desc');

        if ($request->has('sortBy') && $request->has('orderBy')) {
            $this->applySorting($query, $request->input('sortBy'), $request->input('orderBy'));
        } else {
            // Ordenamiento por defecto: por nombre de producto (join N:1 hacia PK no duplica filas)
            $hasProductsJoin = $this->hasJoin($query, 'products');
            if (!$hasProductsJoin) {
                $query->join('products', 'product_lots.product_id', '=', 'products.id');
            }
            $query->addSelect('products.name as _order_product_name');
            $query->orderBy('_order_product_name', 'asc');
        }

        return $query;
    }

    /**
     * Calcula los 5 KPIs del cintillo de lotes en una sola consulta agregada (MySQL/SQLite).
     *
     * @return array<string, int>
     */
    public function getKpis(): array
    {
        $today = now()->toDateString();
        // Límites exclusivos (día siguiente) para evitar problemas de comparación con columnas datetime
        $limit30 = now()->addDays(31)->toDateString();
        $limit90 = now()->addDays(91)->toDateString();

        $row = DB::table('product_lots')
            ->join('products', 'products.id', '=', 'product_lots.product_id')
            ->whereNull('products.deleted_at')
            ->where(function ($q) {
                $q->where('products.is_pending_approval', false)
                    ->orWhereNull('products.is_pending_approval');
            })
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN product_lots.quantity > 0
                    AND product_lots.status = 'available'
                    AND (product_lots.expiration_date IS NULL OR product_lots.expiration_date >= ?)
                    THEN 1 ELSE 0 END), 0) AS active_lots,
                COALESCE(SUM(CASE WHEN product_lots.quantity > 0
                    AND product_lots.expiration_date IS NOT NULL
                    AND product_lots.expiration_date >= ? AND product_lots.expiration_date < ?
                    THEN 1 ELSE 0 END), 0) AS expiring_soon,
                COALESCE(SUM(CASE WHEN product_lots.quantity > 0
                    AND product_lots.expiration_date IS NOT NULL
                    AND product_lots.expiration_date >= ? AND product_lots.expiration_date < ?
                    THEN 1 ELSE 0 END), 0) AS expiring_30,
                COALESCE(SUM(CASE WHEN product_lots.quantity > 0
                    AND (product_lots.status = 'expired' OR (product_lots.expiration_date IS NOT NULL AND product_lots.expiration_date < ?))
                    THEN 1 ELSE 0 END), 0) AS expired_with_stock,
                COALESCE(SUM(CASE WHEN product_lots.quantity > 0
                    AND product_lots.status IN ('quarantine', 'recalled')
                    THEN 1 ELSE 0 END), 0) AS blocked_lots,
                COALESCE(SUM(CASE WHEN product_lots.quantity > 0
                    AND TRIM(COALESCE(product_lots.location, '')) = ''
                    THEN 1 ELSE 0 END), 0) AS without_location",
                [$today, $today, $limit90, $today, $limit30, $today]
            )
            ->first();

        return [
            'active_lots' => (int) ($row->active_lots ?? 0),
            'expiring_soon' => (int) ($row->expiring_soon ?? 0),
            'expiring_30' => (int) ($row->expiring_30 ?? 0),
            'expired_with_stock' => (int) ($row->expired_with_stock ?? 0),
            'blocked_lots' => (int) ($row->blocked_lots ?? 0),
            'without_location' => (int) ($row->without_location ?? 0),
        ];
    }

    /**
     * Aplica el filtro de estado del lote (incluye valores derivados para KPIs).
     */
    private function applyStatusFilter($query, string $status): void
    {
        $today = now()->toDateString();

        switch ($status) {
            case 'available':
                $query->where('product_lots.status', 'available');
                break;

            case 'active':
                // Disponible, con stock y no vencido por fecha
                $query->where('product_lots.status', 'available')
                    ->where('product_lots.quantity', '>', 0)
                    ->where(function ($q) use ($today) {
                        $q->whereNull('product_lots.expiration_date')
                            ->orWhere('product_lots.expiration_date', '>=', $today);
                    });
                break;

            case 'blocked':
                $query->quarantinedOrRecalled()->where('product_lots.quantity', '>', 0);
                break;

            case 'expired_date':
            case 'expired_or_past':
                $query->where('product_lots.quantity', '>', 0)
                    ->where(function ($q) use ($today) {
                        $q->where('product_lots.status', 'expired')
                            ->orWhere(function ($sub) use ($today) {
                                $sub->whereNotNull('product_lots.expiration_date')
                                    ->where('product_lots.expiration_date', '<', $today);
                            });
                    });
                break;

            default:
                $query->byStatus($status);
                break;
        }
    }

    /**
     * Aplica el filtro de ubicación por id/nombre o la opción especial "without_location".
     */
    private function applyLocationFilter($query, string $location): void
    {
        if ($location === 'without_location') {
            $query->whereRaw("TRIM(COALESCE(product_lots.location, '')) = ''");

            return;
        }

        $locationName = $location;
        if (ctype_digit($location) && Schema::hasTable('locations')) {
            $locationName = DB::table('locations')->where('id', (int) $location)->value('name');
        }

        if (empty($locationName)) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where('product_lots.location', $locationName);
    }

    public function getProductsWithInconsistentStockQuery(Request $request)
    {
        $query = ProductLot::query()
            ->select('product_lots.*')
            ->whereHas('product', function ($productQuery) {
                $productQuery->where('is_sub_recipe', false)->orWhereNull('is_sub_recipe');
            })
            ->with(['product.laboratory', 'product.origin', 'supplier'])
            ->where(function ($q) {
                // Mostrar lotes que les falte ubicación o nombre (lot_number)
                $q->where(function ($locationQuery) {
                    $locationQuery->whereNull('product_lots.location')
                        ->orWhere('product_lots.location', '');
                })
                    ->orWhere(function ($lotNumberQuery) {
                    $lotNumberQuery->whereNull('product_lots.lot_number')
                        ->orWhere('product_lots.lot_number', '');
                });
            });

        $isStrictSearch = filter_var($request->get('isStrictSearch'), FILTER_VALIDATE_BOOLEAN);

        /*if ($request->has('search') && !empty($request->search)) {
            $searchTerm = $request->search;
            $query->where(function ($q) use ($searchTerm) {
                $q->where('lot_number', 'like', "%{$searchTerm}%")
                    ->orWhereHas('product', function ($productQuery) use ($searchTerm) {
                        $productQuery->where('name', 'like', "%{$searchTerm}%");
                    });
            });
        }*/

        if ($request->has('search') && !empty($request->search)) {
            $searchTerm = $request->search;
            $isMysql = DB::getDriverName() === 'mysql';

            $query->where(function ($q) use ($searchTerm, $isStrictSearch, $isMysql) {
                if ($isStrictSearch && $isMysql) {
                    // Búsqueda estricta: usar REGEXP con límites de palabra para coincidencias exactas en MySQL
                    $escapedTerm = preg_quote($searchTerm, '/');
                    $pattern = "(^|[^a-zA-Z0-9]){$escapedTerm}([^a-zA-Z0-9]|$)";

                    $q->whereRaw("lot_number REGEXP ?", [$pattern])
                        ->orWhereHas('product', function ($productQuery) use ($pattern, $searchTerm) {
                            $productQuery->whereRaw("name REGEXP ?", [$pattern])
                                ->orWhereRaw("active_ingredient REGEXP ?", [$pattern])
                                ->orWhere('barcode', '=', $searchTerm)
                                ->orWhere('id', '=', $searchTerm);
                        });
                } elseif ($isStrictSearch) {
                    // Fallback compatible con SQLite (tests)
                    $likeTerm = "%{$searchTerm}%";
                    $q->where('lot_number', '=', $searchTerm)
                        ->orWhereHas('product', function ($productQuery) use ($likeTerm, $searchTerm) {
                            $productQuery->where('name', 'like', $likeTerm)
                                ->orWhere('active_ingredient', 'like', $likeTerm)
                                ->orWhere('barcode', '=', $searchTerm)
                                ->orWhere('id', '=', $searchTerm);
                        });
                } else {
                    // Búsqueda normal: permite coincidencias parciales
                    $words = explode(' ', trim($searchTerm));
                    $q->where(function ($wordClauses) use ($words, $searchTerm) {
                        foreach ($words as $word) {
                            $word = trim($word);
                            if (empty($word))
                                continue;
                            $wordPattern = "%{$word}%";
                            $wordClauses->where(function ($fieldClauses) use ($wordPattern, $searchTerm) {
                                $fieldClauses->orWhere('lot_number', 'like', $wordPattern)
                                    ->orWhereHas('product', function ($productQuery) use ($wordPattern, $searchTerm) {
                                        $productQuery->where('name', 'like', $wordPattern)
                                            ->orWhere('active_ingredient', 'like', $wordPattern)
                                            ->orWhere('barcode', 'like', $wordPattern)
                                            ->orWhere('id', 'like', $wordPattern)
                                            ->orWhereHas('laboratory', function ($labQuery) use ($wordPattern) {
                                                $labQuery->where('name', 'like', $wordPattern);
                                            });
                                    });
                            });
                        }
                    });
                }
            });
        }

        if ($request->has('laboratoryId') && !empty($request->laboratoryId)) {
            $query->whereHas('product', function ($productQuery) use ($request) {
                $productQuery->where('laboratory_id', $request->laboratoryId);
            });
        }

        if ($request->has('originId') && !empty($request->originId)) {
            $query->whereHas('product', function ($productQuery) use ($request) {
                $productQuery->where('origin_id', $request->originId);
            });
        }

        if ($request->has('startDate') && !empty($request->startDate)) {
            $query->whereDate('expiration_date', '>=', $request->startDate);
        }

        if ($request->has('endDate') && !empty($request->endDate)) {
            $query->whereDate('expiration_date', '<=', $request->endDate);
        }

        if ($request->has('sortBy') && $request->has('orderBy')) {
            $this->applySorting($query, $request->sortBy, $request->orderBy);
        } else {
            $query->orderBy('created_at', 'desc');
        }
        return $query;
    }

    public function getProductsWithoutLot()
    {
        return Product::with('laboratory', 'origin')
            ->where(function ($q) {
                $q->where('is_sub_recipe', false)->orWhereNull('is_sub_recipe');
            })
            ->orderBy('name', 'asc')
            ->get();
    }

    public function getLotsWithoutLocationQuery(Request $request)
    {
        $query = ProductLot::query()
            ->select([
                'product_lots.id',
                'product_lots.product_id',
                'product_lots.supplier_id',
                'product_lots.lot_number',
                'product_lots.expiration_date',
                'product_lots.quantity',
                'product_lots.location',
                'product_lots.status',
                'product_lots.status_reason',
            ])
            ->whereHas('product', function ($productQuery) {
                $productQuery->where('is_sub_recipe', false)->orWhereNull('is_sub_recipe');
            })
            ->with([
                'product:id,name,active_ingredient,presentation,unit_of_measure,photo_url,psychotropic,iva,is_colombian_origin,requires_cold_chain,laboratory_id,origin_id',
                'product.laboratory:id,name',
                'product.origin:id,name',
                'supplier:id,name',
            ])
            ->where(function ($q) {
                $q->whereNull('product_lots.location')
                    ->orWhere('product_lots.location', '');
            })
            ->where('product_lots.quantity', '>', 0); // Solo lotes con cantidad > 0

        $isStrictSearch = filter_var($request->get('isStrictSearch'), FILTER_VALIDATE_BOOLEAN);

        if ($request->has('search') && !empty($request->search)) {
            $searchTerm = $request->search;
            $isMysql = DB::getDriverName() === 'mysql';
            $query->where(function ($q) use ($searchTerm, $isStrictSearch, $isMysql) {
                if ($isStrictSearch && $isMysql) {
                    $escapedTerm = preg_quote($searchTerm, '/');
                    $pattern = "(^|[^a-zA-Z0-9]){$escapedTerm}([^a-zA-Z0-9]|$)";

                    $q->whereRaw("lot_number REGEXP ?", [$pattern])
                        ->orWhereHas('product', function ($productQuery) use ($pattern, $searchTerm) {
                            $productQuery->whereRaw("name REGEXP ?", [$pattern])
                                ->orWhereRaw("active_ingredient REGEXP ?", [$pattern])
                                ->orWhere('barcode', '=', $searchTerm)
                                ->orWhere('id', '=', $searchTerm);
                        });
                } elseif ($isStrictSearch) {
                    // Fallback compatible con SQLite (tests)
                    $likeTerm = "%{$searchTerm}%";
                    $q->where('lot_number', '=', $searchTerm)
                        ->orWhereHas('product', function ($productQuery) use ($likeTerm, $searchTerm) {
                            $productQuery->where('name', 'like', $likeTerm)
                                ->orWhere('active_ingredient', 'like', $likeTerm)
                                ->orWhere('barcode', '=', $searchTerm)
                                ->orWhere('id', '=', $searchTerm);
                        });
                } else {
                    $words = explode(' ', trim($searchTerm));
                    $q->where(function ($wordClauses) use ($words, $searchTerm) {
                        foreach ($words as $word) {
                            $word = trim($word);
                            if (empty($word))
                                continue;
                            $wordPattern = "%{$word}%";
                            $wordClauses->where(function ($fieldClauses) use ($wordPattern, $searchTerm) {
                                $fieldClauses->orWhere('lot_number', 'like', $wordPattern)
                                    ->orWhereHas('product', function ($productQuery) use ($wordPattern, $searchTerm) {
                                        $productQuery->where('name', 'like', $wordPattern)
                                            ->orWhere('active_ingredient', 'like', $wordPattern)
                                            ->orWhere('barcode', 'like', $wordPattern)
                                            ->orWhere('id', 'like', $wordPattern)
                                            ->orWhereHas('laboratory', function ($labQuery) use ($wordPattern) {
                                                $labQuery->where('name', 'like', $wordPattern);
                                            });
                                    });
                            });
                        }
                    });
                }
            });
        }

        if ($request->has('laboratoryId') && !empty($request->laboratoryId)) {
            $query->whereHas('product', function ($productQuery) use ($request) {
                $productQuery->where('laboratory_id', $request->laboratoryId);
            });
        }

        if ($request->has('originId') && !empty($request->originId)) {
            $query->whereHas('product', function ($productQuery) use ($request) {
                $productQuery->where('origin_id', $request->originId);
            });
        }

        if ($request->has('startDate') && !empty($request->startDate)) {
            $query->whereDate('expiration_date', '>=', $request->startDate);
        }

        if ($request->has('endDate') && !empty($request->endDate)) {
            $query->whereDate('expiration_date', '<=', $request->endDate);
        }

        if ($request->has('sortBy') && $request->has('orderBy')) {
            $this->applySorting($query, $request->sortBy, $request->orderBy);
        } else {
            // Ordenamiento por defecto: alfabético por nombre de producto
            $this->applySorting($query, 'product.name', 'asc');
        }

        return $query;
    }

    public function getProductsPendingLotificationQuery(Request $request)
    {
        // Subconsulta para obtener la suma de cantidades por producto
        $subQuery = DB::table('product_lots')
            ->select('product_id', DB::raw('SUM(quantity) as total_quantity'))
            ->groupBy('product_id');

        $query = Product::query()
            ->from('products')
            ->leftJoinSub($subQuery, 'lot_sums', function ($join) {
                $join->on('products.id', '=', 'lot_sums.product_id');
            })
            ->select(['products.id', 'products.name', 'products.active_ingredient', 'products.presentation', 'products.unit_of_measure', 'products.photo_url', 'products.laboratory_id', 'products.origin_id', 'products.category_id'])
            ->addSelect(DB::raw('COALESCE(lot_sums.total_quantity, 0) as stock_calculado'))
            ->with([
                'laboratory:id,name',
                'origin:id,name',
                'category:id,name',
                'lots' => function ($query) {
                    $query->select(['id', 'product_id', 'expiration_date', 'quantity', 'location']);
                }
            ])
            ->where('products.lotification_completed', false)
            ->whereNotNull('products.id')
            ->where('products.is_active', true)
            ->where(function ($q) {
                $q->where('products.is_sub_recipe', false)->orWhereNull('products.is_sub_recipe');
            });

        // Búsqueda por término (q)
        if ($request->filled('q')) {
            $searchTerm = $request->q;
            $query->where(function ($sub) use ($searchTerm) {
                $sub->where('products.name', 'like', "%{$searchTerm}%")
                    ->orWhere('products.id', '=', $searchTerm)
                    ->orWhere('products.barcode', 'like', "%{$searchTerm}%");
            });
        }

        // Filtros adicionales compatibles con la vista
        if ($request->filled('laboratory_id')) {
            $query->where('laboratory_id', $request->laboratory_id);
        }

        if ($request->filled('origin_id')) {
            $query->where('origin_id', $request->origin_id);
        }

        // Filtro por Estado de Stock (has_stock)
        if ($request->has('has_stock') && $request->get('has_stock') !== null) {
            $hasStock = filter_var($request->get('has_stock'), FILTER_VALIDATE_BOOLEAN);
            if ($hasStock) {
                $query->whereRaw('COALESCE(lot_sums.total_quantity, 0) > 0');
            } else {
                $query->whereRaw('COALESCE(lot_sums.total_quantity, 0) <= 0');
            }
        }

        // Ordenamiento
        $sortBy = $request->input('sortBy', 'name');
        $orderBy = $request->input('orderBy', 'asc');

        // Mapeo básico de ordenamiento para evitar errores de ambigüedad
        if ($sortBy === 'name') $sortBy = 'products.name';
        if ($sortBy === 'id') $sortBy = 'products.id';

        $query->orderBy($sortBy, $orderBy);

        return $query;
    }

    public function getAvailableSuppliers()
    {
        return Supplier::select(['id', 'name'])
            ->orderBy('name', 'asc')
            ->get();
    }

    /**
     * Verifica si ya existe un join con una tabla específica
     */
    private function hasJoin($query, $tableName)
    {
        $joins = $query->getQuery()->joins ?? [];
        foreach ($joins as $join) {
            if (isset($join->table) && $join->table === $tableName) {
                return true;
            }
        }
        return false;
    }

    /**
     * Aplica el ordenamiento a la consulta
     */
    private function applySorting($query, $sortBy, $orderBy)
    {
        switch ($sortBy) {
            case 'product.name':
                if (!$this->hasJoin($query, 'products')) {
                    $query->join('products', 'product_lots.product_id', '=', 'products.id');
                }
                $query->addSelect('products.name as _order_product_name');
                $query->orderBy('_order_product_name', $orderBy);
                break;

            case 'supplier.name':
                if (!$this->hasJoin($query, 'suppliers')) {
                    $query->leftJoin('suppliers', 'product_lots.supplier_id', '=', 'suppliers.id');
                }
                $query->addSelect('suppliers.name as _order_supplier_name');
                $query->orderBy('_order_supplier_name', $orderBy);
                break;

            case 'laboratory.name':
                if (!$this->hasJoin($query, 'products')) {
                    $query->join('products', 'product_lots.product_id', '=', 'products.id');
                }
                if (!$this->hasJoin($query, 'laboratories')) {
                    $query->join('laboratories', 'products.laboratory_id', '=', 'laboratories.id');
                }
                $query->addSelect('laboratories.name as _order_lab_name');
                $query->orderBy('_order_lab_name', $orderBy);
                break;

            case 'origin.name':
                if (!$this->hasJoin($query, 'products')) {
                    $query->join('products', 'product_lots.product_id', '=', 'products.id');
                }
                if (!$this->hasJoin($query, 'origins')) {
                    $query->join('origins', 'products.origin_id', '=', 'origins.id');
                }
                $query->addSelect('origins.name as _order_origin_name');
                $query->orderBy('_order_origin_name', $orderBy);
                break;

            case 'quantity':
                $query->orderBy('quantity', $orderBy);
                break;

            case 'expiration_date':
            case 'fefo':
                // Orden FEFO compatible con MySQL y SQLite manteniendo fechas nulas al final
                $query->orderByRaw('CASE WHEN product_lots.expiration_date IS NULL THEN 1 ELSE 0 END ASC');
                $query->orderBy('product_lots.expiration_date', $orderBy);
                $query->orderBy('product_lots.id', 'asc');
                break;

            case 'created_at':
                $query->orderBy('created_at', $orderBy);
                break;

            case 'unit_cost':
                $query->orderBy('unit_cost', $orderBy);
                break;

            default:
                if (in_array($sortBy, ['id', 'lot_number', 'location', 'status'])) {
                    $query->orderBy("product_lots.{$sortBy}", $orderBy);
                } else {
                    $query->orderBy('created_at', 'desc');
                }
                break;
        }
    }
}
