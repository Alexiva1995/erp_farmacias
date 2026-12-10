<?php

declare(strict_types=1);

namespace App\Services\Reports;

use Illuminate\Support\Facades\Cache;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class IaAssistantReportService
{
    /** Estados de orden que representan ventas efectivas reflejadas en Kardex. */
    private const VALID_SALE_ORDER_STATUSES = ['Completed', 'closed', 'Closed', 'paid'];

    public function __construct(
        protected \App\Contracts\Product $productRepository,
        protected \App\Contracts\ProductSupplier $productSupplierRepository
    ) {
    }

    /**
    /**
     * Obtiene la colección procesada y consolidada usando almacenamiento en caché por firma de filtros.
     */
    public function getProcessedCollection(array $filtros): Collection
    {
        $filtros = $this->prepareDateFilters($filtros);
        $tipo = $filtros['tipo_filtracion'] ?? 'stockout_adjusted_rop';

        $filtrosCacheKey = $filtros;
        unset(
            $filtrosCacheKey['page'],
            $filtrosCacheKey['itemsPerPage'],
            $filtrosCacheKey['with_trend'],
            $filtrosCacheKey['with_suppliers']
        );
        if (isset($filtrosCacheKey['dateToday'])) {
            $filtrosCacheKey['dateToday'] = substr((string)$filtrosCacheKey['dateToday'], 0, 10);
        }
        $cacheKey = 'ia_assistant_report_' . md5(json_encode($filtrosCacheKey));

        $cachedData = Cache::remember($cacheKey, 120, function () use ($filtros, $tipo) {
            if ($tipo === 'sales') {
                $resultado = $this->productRepository->filtrarIndividualProductForAssistantReportTypeSalesWithoutPaginate($filtros);
            } else {
                $resultado = $this->productRepository->filtrarIndividualProductForAssistantReportTypeAveragesWithoutPaginate($filtros);
            }

            if ($tipo === 'stockout_adjusted_rop_hiperplus') {
                $procesado = $this->processStockoutAdjustedRopHiperplusReport($resultado, $filtros);
            } elseif ($tipo === 'stockout_adjusted_rop_plus') {
                $procesado = $this->processStockoutAdjustedRopPlusReport($resultado, $filtros);
            } elseif ($tipo === 'stockout_adjusted_rop') {
                $procesado = $this->processStockoutAdjustedRopReport($resultado, $filtros);
            } elseif ($tipo === 'combinado') {
                $procesado = $this->processCombinedReport($resultado, $filtros);
            } elseif ($tipo === 'weighted') {
                $procesado = $this->processWeightedReport($resultado, $filtros);
            } else {
                $procesado = $this->processRegularReport($resultado, $tipo, $filtros);
            }

            if (array_key_exists('isColombian', $filtros)) {
                if ($filtros['isColombian'] === true || $filtros['isColombian'] === 'true') {
                    $procesado = $procesado->filter(fn($p) => (int)($p->is_colombian_origin ?? 0) === 1);
                } elseif ($filtros['isColombian'] === false || $filtros['isColombian'] === 'false') {
                    $procesado = $procesado->filter(fn($p) => (int)($p->is_colombian_origin ?? 0) !== 1);
                }
            }
            if (array_key_exists('isNovaventa', $filtros)) {
                if ($filtros['isNovaventa'] === true || $filtros['isNovaventa'] === 'true') {
                    $procesado = $procesado->filter(fn($p) => (int)($p->is_novaventa ?? 0) === 1);
                } elseif ($filtros['isNovaventa'] === false || $filtros['isNovaventa'] === 'false') {
                    $procesado = $procesado->filter(fn($p) => (int)($p->is_novaventa ?? 0) !== 1);
                }
            }
            if (array_key_exists('isFavorite', $filtros)) {
                if ($filtros['isFavorite'] === true || $filtros['isFavorite'] === 'true') {
                    $procesado = $procesado->filter(fn($p) => (int)($p->is_favorite ?? 0) === 1);
                } elseif ($filtros['isFavorite'] === false || $filtros['isFavorite'] === 'false') {
                    $procesado = $procesado->filter(fn($p) => (int)($p->is_favorite ?? 0) !== 1);
                }
            }

            $procesado = $this->consolidateCollection($procesado, $filtros);

            if (array_key_exists('isColombian', $filtros)) {
                if ($filtros['isColombian'] === true || $filtros['isColombian'] === 'true') {
                    $procesado = $procesado->filter(fn($p) => (int)($p->is_colombian_origin ?? 0) === 1);
                } elseif ($filtros['isColombian'] === false || $filtros['isColombian'] === 'false') {
                    $procesado = $procesado->filter(fn($p) => (int)($p->is_colombian_origin ?? 0) !== 1);
                }
            }
            if (array_key_exists('isNovaventa', $filtros)) {
                if ($filtros['isNovaventa'] === true || $filtros['isNovaventa'] === 'true') {
                    $procesado = $procesado->filter(fn($p) => (int)($p->is_novaventa ?? 0) === 1);
                } elseif ($filtros['isNovaventa'] === false || $filtros['isNovaventa'] === 'false') {
                    $procesado = $procesado->filter(fn($p) => (int)($p->is_novaventa ?? 0) !== 1);
                }
            }
            if (array_key_exists('isFavorite', $filtros)) {
                if ($filtros['isFavorite'] === true || $filtros['isFavorite'] === 'true') {
                    $procesado = $procesado->filter(fn($p) => (int)($p->is_favorite ?? 0) === 1);
                } elseif ($filtros['isFavorite'] === false || $filtros['isFavorite'] === 'false') {
                    $procesado = $procesado->filter(fn($p) => (int)($p->is_favorite ?? 0) !== 1);
                }
            }

            if (!filter_var($filtros['show_ignored'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $now = now();
                $procesado = $procesado->filter(function ($p) use ($now) {
                    if (empty($p->ignore_until)) return true;
                    return \Carbon\Carbon::parse($p->ignore_until)->lte($now);
                });
            }

            $stockFilter = $filtros['stock'] ?? 'all';
            if ($stockFilter === 'fallas') {
                $procesado = $procesado->filter(function($p) {
                    $solicitarVal = (float)($p->solicitar ?? 0);
                    $loteQuantity = (float)($p->lote_quantity ?? 0);
                    return $solicitarVal > 0 || ($solicitarVal == 0 && $loteQuantity <= 0);
                });
            } elseif ($stockFilter === 'exceso') {
                $procesado = $procesado->filter(fn($p) => (float)($p->solicitar ?? 0) < 0);
            }

            if (array_key_exists('hasStock', $filtros)) {
                if ($filtros['hasStock'] === true || $filtros['hasStock'] === 'with' || $filtros['hasStock'] === 'true') {
                    $procesado = $procesado->filter(fn($p) => (float)($p->lote_quantity ?? $p->stock ?? 0) > 0);
                } elseif ($filtros['hasStock'] === false || $filtros['hasStock'] === 'without' || $filtros['hasStock'] === 'false') {
                    $procesado = $procesado->filter(fn($p) => (float)($p->lote_quantity ?? $p->stock ?? 0) <= 0);
                }
            }

            if (!empty($filtros['product_ids'])) {
                $ids = is_array($filtros['product_ids']) 
                    ? array_map('intval', $filtros['product_ids'])
                    : array_map('intval', explode(',', (string)$filtros['product_ids']));
                $procesado = $procesado->filter(fn($p) => in_array((int)$p->id, $ids, true));
            }

            $shortBy = $filtros['sortBy'] ?? 'solicitar';
            $orderDir = strtolower($filtros['orderBy'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

            if ($shortBy === 'best_supplier_percentage') {
                $procesado = ($orderDir === 'desc') 
                    ? $procesado->sortBy(fn($p) => (float)(is_object($p) ? ($p->best_supplier_percentage ?? 9999) : ($p['best_supplier_percentage'] ?? 9999))) 
                    : $procesado->sortByDesc(fn($p) => (float)(is_object($p) ? ($p->best_supplier_percentage ?? -9999) : ($p['best_supplier_percentage'] ?? -9999)));
            } else {
                $procesado = ($orderDir === 'desc') 
                    ? $procesado->sortByDesc($shortBy) 
                    : $procesado->sortBy($shortBy);
            }

            // Convertir modelos de Eloquent a objetos stdClass ligeros para reducir el peso en caché en >90%
            return $procesado->map(function ($item) {
                if ($item instanceof \Illuminate\Database\Eloquent\Model) {
                    $raw = $item->attributesToArray();
                    if ($item->relationLoaded('laboratory') && $item->laboratory) {
                        $raw['laboratory'] = $item->laboratory->attributesToArray();
                    }
                    if ($item->relationLoaded('group') && $item->group) {
                        $raw['group'] = $item->group->attributesToArray();
                    }
                    return (object) $raw;
                }
                return is_array($item) ? (object) $item : $item;
            })->values()->all();
        });

        return collect($cachedData);
    }

    /**
     * Orquesta el reporte filtrado con paginación USANDO CACHÉ DE IDs (Estilo IA Assistant)
     */
    public function getFilteredReportWithPaginate(array $filtros)
    {
        $page = (int) ($filtros['page'] ?? 1);
        $perPage = (int) ($filtros['itemsPerPage'] ?? 25);
        if ($perPage <= 0) $perPage = 999999;

        $sortBy = $filtros['sortBy'] ?? 'solicitar';
        $orderDir = strtolower($filtros['orderBy'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        $procesado = $this->getProcessedCollection($filtros);

        // Si se solicita ordenar o filtrar por campos de proveedores/ofertas calculados dinámicamente
        $isSupplierSorting = in_array($sortBy, ['best_supplier_percentage', 'best_supplier_price', 'best_supplier_name']);
        $hasSupplierFiltering = !empty($filtros['only_best_supplier']);

        if ($isSupplierSorting || $hasSupplierFiltering) {
            $this->hydrateSuppliers($procesado, $filtros);

            if ($hasSupplierFiltering) {
                $procesado = $procesado->filter(function ($item) {
                    $pct = is_object($item) ? ($item->best_supplier_percentage ?? null) : ($item['best_supplier_percentage'] ?? null);
                    $sup = is_object($item) ? ($item->best_supplier ?? null) : ($item['best_supplier'] ?? null);
                    return $sup !== null && $pct !== null && $pct <= 0;
                })->values();
            }

            if ($sortBy === 'best_supplier_percentage') {
                $procesado = $procesado->sort(function ($a, $b) use ($orderDir) {
                    $valA = is_object($a) ? ($a->best_supplier_percentage ?? null) : ($a['best_supplier_percentage'] ?? null);
                    $valB = is_object($b) ? ($b->best_supplier_percentage ?? null) : ($b['best_supplier_percentage'] ?? null);

                    $hasSupA = is_object($a) ? ($a->best_supplier ?? null) : ($a['best_supplier'] ?? null);
                    $hasSupB = is_object($b) ? ($b->best_supplier ?? null) : ($b['best_supplier'] ?? null);

                    if (!$hasSupA && !$hasSupB) return 0;
                    if (!$hasSupA) return 1;
                    if (!$hasSupB) return -1;

                    // En orden 'asc' (menor a mayor): los valores más negativos (mayor ahorro, ej: -61%, -48%) aparecen primero
                    // En orden 'desc' (mayor a menor): los valores más altos (más costosos, ej: +6133%, +10%) aparecen primero
                    return $orderDir === 'asc' ? ($valA <=> $valB) : ($valB <=> $valA);
                })->values();
            } elseif ($sortBy === 'best_supplier_price') {
                $procesado = $procesado->sort(function ($a, $b) use ($orderDir) {
                    $valA = is_object($a) ? ($a->best_supplier_price ?? null) : ($a['best_supplier_price'] ?? null);
                    $valB = is_object($b) ? ($b->best_supplier_price ?? null) : ($b['best_supplier_price'] ?? null);

                    $hasSupA = is_object($a) ? ($a->best_supplier ?? null) : ($a['best_supplier'] ?? null);
                    $hasSupB = is_object($b) ? ($b->best_supplier ?? null) : ($b['best_supplier'] ?? null);

                    if (!$hasSupA && !$hasSupB) return 0;
                    if (!$hasSupA) return 1;
                    if (!$hasSupB) return -1;

                    return $orderDir === 'asc' ? ($valA <=> $valB) : ($valB <=> $valA);
                })->values();
            }
        }

        $total = $procesado->count();

        // 6. Aplicar la paginación (Corte exacto de perPage sobre el universo filtrado real)
        $offset = ($page - 1) * $perPage;
        $itemsPagina = $procesado->slice($offset, $perPage)->values();

        // 7. Hidratar tendencia de ventas y proveedores SOLO para los ítems visibles de la página si no fueron hidratados previamente
        if (filter_var($filtros['with_trend'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $this->hydrateSalesTrend($itemsPagina);
        }

        if (filter_var($filtros['with_suppliers'] ?? false, FILTER_VALIDATE_BOOLEAN) && !$isSupplierSorting && !$hasSupplierFiltering) {
            $this->hydrateSuppliers($itemsPagina, $filtros);
        }

        // 8. Devolver paginador exacto con la página cortada
        return new LengthAwarePaginator($itemsPagina, $total, $perPage, $page, [
            'path' => request()->url(),
            'query' => request()->query(),
        ]);
    }

    /**
     * Orquesta el reporte grupal con paginación de grupos
     */
    public function getGroupedReportWithPaginate(array $filtros): array
    {
        $page = (int) ($filtros['page'] ?? 1);
        $perPage = (int) ($filtros['itemsPerPage'] ?? 25);
        if ($perPage <= 0) $perPage = 25;

        // 1. Obtener la colección procesada con todos los filtros aplicados (incluyendo 'q', stock 'fallas', laboratorios, etc.)
        // para identificar qué grupos califican para mostrarse según el filtro activo.
        $filtrosBase = $filtros;
        unset($filtrosBase['page'], $filtrosBase['itemsPerPage']);

        $procesadoFiltro = $this->getProcessedCollection($filtrosBase);

        // 2. Extraer los group_ids que califican
        $qualifyingGroupIds = $procesadoFiltro->filter(function ($item) {
            $groupId = is_object($item) ? ($item->group_id ?? null) : ($item['group_id'] ?? null);
            return !empty($groupId);
        })->map(function ($item) {
            return is_object($item) ? $item->group_id : $item['group_id'];
        })->unique()->values()->all();

        if (empty($qualifyingGroupIds)) {
            return [
                'grupos' => [],
                'total_grupos' => 0,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => 1,
            ];
        }

        // 3. Para los grupos que calificaron (ej. con fallas), obtener TODOS los productos pertenecientes a esos grupos
        // para mostrar la composición completa del grupo sustituto (con stock, faltantes y excesos).
        $filtrosGrupoCompleto = $filtrosBase;
        $filtrosGrupoCompleto['groups'] = $qualifyingGroupIds;
        $filtrosGrupoCompleto['stock'] = 'all';
        unset($filtrosGrupoCompleto['q'], $filtrosGrupoCompleto['hasStock'], $filtrosGrupoCompleto['product_ids']);

        $procesadoCompleto = $this->getProcessedCollection($filtrosGrupoCompleto);

        $grouped = $procesadoCompleto->filter(function ($item) use ($qualifyingGroupIds) {
            $groupId = is_object($item) ? ($item->group_id ?? null) : ($item['group_id'] ?? null);
            return !empty($groupId) && in_array($groupId, $qualifyingGroupIds);
        })->groupBy(function ($item) {
            return is_object($item) ? $item->group_id : $item['group_id'];
        });

        // Obtener nombres reales de los grupos directamente de la base de datos
        $allGroupIds = $grouped->keys()->filter()->toArray();
        $groupNamesMap = !empty($allGroupIds)
            ? \Illuminate\Support\Facades\DB::table('groups_products')->whereIn('id', $allGroupIds)->pluck('name', 'id')->toArray()
            : [];

        // 4. Ordenar los grupos alfabéticamente por nombre de grupo
        $gruposConsolidados = $grouped->map(function ($items, $groupId) use ($groupNamesMap) {
            $primerProd = $items->first();
            $nombreGrupo = $groupNamesMap[$groupId] ?? '';
            if (empty($nombreGrupo)) {
                if (is_object($primerProd)) {
                    $nombreGrupo = $primerProd->group->name ?? $primerProd->group['name'] ?? $primerProd->group_name ?? '';
                } elseif (is_array($primerProd)) {
                    $nombreGrupo = $primerProd['group']['name'] ?? $primerProd['group_name'] ?? '';
                }
            }
            if (empty($nombreGrupo)) {
                $nombreGrupo = 'GRUPO #' . $groupId;
            }

            return [
                'group_id' => $groupId,
                'group_name' => $nombreGrupo,
                'productos' => $items->values()->all(),
            ];
        })->sortBy('group_name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        $totalGroups = $gruposConsolidados->count();

        // 4. Paginar los grupos en memoria
        $offset = ($page - 1) * $perPage;
        $currentGrupos = $gruposConsolidados->slice($offset, $perPage)->values();

        // 5. Hidratar tendencias y proveedores SOLO para los productos de los grupos visibles
        if ($currentGrupos->isNotEmpty()) {
            $productosVisibles = collect();
            foreach ($currentGrupos as &$grupoRef) {
                $productosVisibles = $productosVisibles->concat($grupoRef['productos']);
            }
            unset($grupoRef);

            if (filter_var($filtros['with_trend'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $this->hydrateSalesTrend($productosVisibles);
            }

            if (filter_var($filtros['with_suppliers'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $this->hydrateSuppliers($productosVisibles, $filtrosBase);
            }
        }

        return [
            'grupos' => $currentGrupos->all(),
            'total_grupos' => $totalGroups,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => (int) ceil($totalGroups / $perPage),
        ];
    }

    public function getFilteredIds(array $filtros, bool $porGrupo = false): array
    {
        $filtrosLigero = $filtros;
        unset($filtrosLigero['page'], $filtrosLigero['itemsPerPage']);
        
        return $this->productRepository->getUniqueIdsForIaReport($filtrosLigero, $porGrupo);
    }

    public function countFilteredProducts(array $filtros): int
    {
        $filtros = $this->prepareDateFilters($filtros);
        return count($this->getFilteredIds($filtros, false));
    }

    /**
     * Calcula estadísticas rápidas (necesitan, exceso, ok) sin hidratar tendencias ni proveedores.
     */
    public function getStatsReport(array $filtros): array
    {
        $procesado = $this->getProcessedCollection($filtros);

        $stats = [
            'necesitan' => 0,
            'exceso' => 0,
            'ok' => 0
        ];

        foreach ($procesado as $item) {
            $solicitarVal = (float)($item->solicitar ?? 0);
            $loteQuantity = (float)($item->lote_quantity ?? 0);

            if ($solicitarVal > 0 || ($solicitarVal == 0 && $loteQuantity <= 0)) {
                $stats['necesitan']++;
            } elseif ($solicitarVal < 0) {
                $stats['exceso']++;
            } else {
                $stats['ok']++;
            }
        }

        return $stats;
    }

    /**
     * Orquesta el reporte filtrado SIN paginación (Exportación)
     */
    public function getFilteredReportWithoutPaginate(array $filtros)
    {
        $filtros = $this->prepareDateFilters($filtros);
        $tipo = $filtros['tipo_filtracion'] ?? 'stockout_adjusted_rop';
        
        // Obtener los IDs filtrados (Fallas, etc.) para asegurar que el conteo coincida
        $allIds = $this->getFilteredIds($filtros, false);
        
        if (empty($allIds)) return collect([]);

        $filtrosHidratacion = $filtros;
        $filtrosHidratacion['ids_in'] = $allIds;
        
        if ($tipo === 'sales') {
            $resultado = $this->productRepository->filtrarIndividualProductForAssistantReportTypeSalesWithoutPaginate($filtrosHidratacion);
            $procesado = $this->processRegularReport($resultado, $tipo, $filtros);
        } else {
            $resultado = $this->productRepository->filtrarIndividualProductForAssistantReportTypeAveragesWithoutPaginate($filtrosHidratacion);
            if ($tipo === 'stockout_adjusted_rop_hiperplus') {
                $procesado = $this->processStockoutAdjustedRopHiperplusReport($resultado, $filtros);
            } elseif ($tipo === 'stockout_adjusted_rop_plus') {
                $procesado = $this->processStockoutAdjustedRopPlusReport($resultado, $filtros);
            } elseif ($tipo === 'stockout_adjusted_rop') {
                $procesado = $this->processStockoutAdjustedRopReport($resultado, $filtros);
            } elseif ($tipo === 'combinado') {
                $procesado = $this->processCombinedReport($resultado, $filtros);
            } elseif ($tipo === 'weighted') {
                $procesado = $this->processWeightedReport($resultado, $filtros);
            } else {
                $procesado = $this->processRegularReport($resultado, $tipo, $filtros);
            }
        }

        $this->hydrateSalesTrend($procesado);
        
        // Siempre hidratar proveedores para exportación y ordenar por ellos
        $this->hydrateSuppliers($procesado, $filtros);

        // Consolidar productos unificados
        $procesado = $this->consolidateCollection($procesado, $filtros);

        $procesado = $procesado->sortBy(function($p) {
            return $p->best_supplier->name ?? 'ZZZ'; // Los sin proveedor al final
        })->values();

        return $procesado;
    }

    /**
     * Hidrata los productos con su tendencia de ventas real de los últimos 6 meses
     */
    private function hydrateSalesTrend($products): void
    {
        $items = ($products instanceof LengthAwarePaginator) ? $products->getCollection() : collect($products);
        if ($items->isEmpty()) return;

        $productIds = $items->pluck('id')->toArray();
        $sixMonthsAgo = now()->subMonths(11)->startOfMonth(); // 12 meses incluyendo el actual

        // 1. Generar la estructura base de los últimos 6 meses con valores en 0
        $baseTrend = [];
        for ($i = 0; $i < 12; $i++) {
            $date = $sixMonthsAgo->copy()->addMonths($i);
            $key = $date->format('Y') . '-' . (int)$date->format('n');
            $baseTrend[$key] = [
                'label' => $this->getMonthName((int)$date->format('n')),
                'value' => 0
            ];
        }

        // 2. Consultar ventas reales para los productos de la página
        $salesData = \Illuminate\Support\Facades\DB::table('order_details')
            ->join('orders', 'orders.id', '=', 'order_details.order_id')
            ->select(
                'order_details.product_id',
                \Illuminate\Support\Facades\DB::raw('YEAR(COALESCE(orders.order_date, orders.created_at)) as year'),
                \Illuminate\Support\Facades\DB::raw('MONTH(COALESCE(orders.order_date, orders.created_at)) as month'),
                \Illuminate\Support\Facades\DB::raw('SUM(order_details.quantity) as total')
            )
            ->whereIn('order_details.product_id', $productIds)
            ->whereIn('orders.status', self::VALID_SALE_ORDER_STATUSES)
            ->whereRaw('COALESCE(orders.order_date, orders.created_at) >= ?', [$sixMonthsAgo->format('Y-m-d')])
            ->groupBy('order_details.product_id', 'year', 'month')
            ->get();

        // 3. Mapear los resultados de la DB
        $itemSalesMap = [];
        foreach ($salesData as $row) {
            $pId = (int)$row->product_id;
            $key = (int)$row->year . '-' . (int)$row->month;
            $itemSalesMap[$pId][$key] = (float)$row->total;
        }

        // 4. Asignar la tendencia normalizada a cada producto
        $items->transform(function ($product) use ($baseTrend, $itemSalesMap) {
            $id = is_array($product) ? ($product['id'] ?? null) : ($product->id ?? null);
            if (!$id) return $product;

            $productTrend = $baseTrend;
            $sales = $itemSalesMap[(int)$id] ?? [];
            
            foreach ($sales as $dateKey => $qty) {
                if (isset($productTrend[$dateKey])) {
                    $productTrend[$dateKey]['value'] = $qty;
                }
            }

            $finalValues = array_values(array_column($productTrend, 'value'));
            $finalLabels = array_values(array_column($productTrend, 'label'));

            if (is_array($product)) {
                $product['sales_trend'] = $finalValues;
                $product['sales_trend_labels'] = $finalLabels;
            } else {
                // Usar setAttribute para asegurar que Laravel lo incluya en el JSON (Eloquents)
                if (method_exists($product, 'setAttribute')) {
                    $product->setAttribute('sales_trend', $finalValues);
                    $product->setAttribute('sales_trend_labels', $finalLabels);
                } else {
                    $product->sales_trend = $finalValues;
                    $product->sales_trend_labels = $finalLabels;
                }
            }
            
            return $product;
        });
    }

    /**
     * Hidrata los productos con la mejor oferta de proveedor disponible.
     */
    private function hydrateSuppliers($products, array $filtros): void
    {
        $conDescuento = filter_var($filtros['con_descuento'] ?? true, FILTER_VALIDATE_BOOLEAN) ? "true" : "false";
        
        $items = ($products instanceof \Illuminate\Support\Collection) ? $products : collect($products);
        if ($items->isEmpty()) return;

        $items = $items->values();
        
        $skipAiMatch = filter_var($filtros['skip_ai_match'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $supplierId = !empty($filtros['supplier_id']) ? (int)$filtros['supplier_id'] : null;
        $itemsWithSuppliers = $this->productSupplierRepository->getSupplierToReplenishTheProducts($items, $conDescuento, $skipAiMatch, $supplierId);
        $itemsWithSuppliers = $this->productSupplierRepository->checkTolerance($itemsWithSuppliers, $conDescuento);
        
        foreach ($items as $index => $producto) {
            $supplierData = $itemsWithSuppliers[$index] ?? null;
            if ($supplierData) {
                $bestSupplier = $supplierData['supplier'] ?? null;
                if ($bestSupplier) {
                    $bestSupplier = clone $bestSupplier;
                }
                if ($bestSupplier && isset($supplierData['productSupplier'])) {
                    $bestSupplier->setAttribute('product_suppliers_id', $supplierData['productSupplier']->id ?? null);
                    $bestSupplier->setAttribute('unit_cost_usd_with_discount', $supplierData['productSupplier']->unit_cost_usd_with_discount ?? 0);
                    $bestSupplier->setAttribute('is_ai_matched', (bool)($supplierData['productSupplier']->is_ai_matched ?? false));
                    // Pasar también el nombre de la oferta sugerida para el modal
                    $bestSupplier->setAttribute('matched_name', $supplierData['productSupplier']->name ?? '');
                }

                $supplierPrice = (float)($supplierData['precio_final_supplier'] ?? 0);
                $percentageInc = (float)($supplierData['percentageIncrease'] ?? 0);

                if ($producto instanceof \Illuminate\Database\Eloquent\Model) {
                    $producto->setAttribute('best_supplier', $bestSupplier);
                    $producto->setAttribute('best_supplier_price', $supplierPrice);
                    $producto->setAttribute('best_supplier_percentage', $percentageInc);
                } else {
                    $producto->best_supplier = $bestSupplier;
                    $producto->best_supplier_price = $supplierPrice;
                    $producto->best_supplier_percentage = $percentageInc;
                }

                // PROTOCOLO DE SHOCK DE PRECIO (Incremento de Costo >= 20%)
                $unitCost = (float)($producto->unit_cost ?? 0);
                if ($unitCost > 0 && $supplierPrice > 0 && $percentageInc >= 20.0) {
                    $factorImpacto = $supplierPrice / $unitCost;
                    
                    // 1. Elasticidad Ponderada a la Demanda
                    $factorElasticidadShock = 1.0 / sqrt($factorImpacto);
                    if ($percentageInc >= 50.0) {
                        $factorElasticidadShock = min($factorElasticidadShock, 0.50);
                    }

                    $demandaOriginal = (float)($producto->promedio_calculado ?? 0);
                    $demandaAjustada = round($demandaOriginal * $factorElasticidadShock, 2);
                    $demandaAjustada = max(0.5, $demandaAjustada);

                    $vpd = $demandaAjustada / 30;
                    $leadTime = (int)($producto->lead_time_days ?? 7);
                    $buffer = (int)($producto->buffer_days ?? 7);
                    $ropAjustado = round($vpd * ($leadTime + $buffer), 2);
                    $objAjustado = round($vpd * 30, 2);

                    $producto->promedio_calculado = $demandaAjustada;
                    $producto->vdr_sanada = round($vpd, 3);
                    $producto->rop_calculado = $ropAjustado;
                    $producto->rop = $ropAjustado;
                    $producto->demanda_ponderada = $objAjustado;

                    $stockActual = (float)($producto->lote_quantity ?? $producto->stock ?? 0);
                    $autoOrder = (float)($producto->totalQuantityInAutoOrder ?? 0);
                    $stockEfectivo = $stockActual + $autoOrder;

                    // 2. Protocolo de Ajuste Prudente de Lote (Tope Preventivo de Cobertura)
                    $sugeridoActual = (int)($producto->solicitar ?? 0);
                    if ($sugeridoActual > 0) {
                        $deficit = max(0.0, $objAjustado - $stockEfectivo);
                        $ropDeficit = max(0.0, $ropAjustado - $stockEfectivo);
                        
                        if ($percentageInc >= 50.0) {
                            $nuevoSugerido = (int)ceil(min($deficit, max($ropDeficit, $sugeridoActual * 0.50)));
                        } else {
                            $nuevoSugerido = (int)ceil($deficit);
                        }

                        $producto->solicitar = max(1, $nuevoSugerido);
                        $producto->is_price_shock = true;
                        $producto->price_shock_pct = round($percentageInc, 1);
                        $producto->motivo_sugerido = 'Sugerido Ajustado por Shock de Precio (' . ($percentageInc > 0 ? '+' : '') . round($percentageInc, 1) . '%)';
                    }
                }
            }
        }
    }

    private function getMonthName(int $month): string
    {
        $months = [
            1 => 'Ene', 2 => 'Feb', 3 => 'Mar', 4 => 'Abr', 5 => 'May', 6 => 'Jun',
            7 => 'Jul', 8 => 'Ago', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dic'
        ];
        return $months[$month] ?? '';
    }

    /**
     * Prepara los filtros de fecha
     */
    private function prepareDateFilters(array $filtros): array
    {
        if (empty($filtros['lapso_de_tiempo'])) {
            $filtros['lapso_de_tiempo'] = '1 month';
        }
        if (!empty($filtros['lapso_de_tiempo'])) {
            $timeZone = new \DateTimeZone(config("app.timezone"));
            $dateToday = new \DateTime("now", $timeZone);
            
            $partes = explode(" ", $filtros['lapso_de_tiempo']);
            $filtros["tiempo"] = $partes[0];
            $filtros["tipo_de_tiempo"] = $partes[1] ?? 'months';
            
            $previousDate = new \DateTime("now", $timeZone);
            $previousDate->modify("-" . $filtros["tiempo"] . " " . $filtros["tipo_de_tiempo"]);
            
            $filtros["dateToday"] = $dateToday->format("Y-m-d 23:59:59");
            // Se usa H:i:s para evitar problemas con la hora límite
            $filtros["previousDate"] = $previousDate->format("Y-m-d 00:00:00");
        }
        
        return $filtros;
    }

    /**
     * Procesa los reportes simples (Averages o Sales) sin cruces pesados
     */
    private function processRegularReport($resultados, string $tipo, array $filtros = [])
    {
        // $resultados puede ser un Paginator o una Collection
        $isPaginator = $resultados instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator;
        $items = $isPaginator ? $resultados->getCollection() : collect($resultados);

        // Hidratación masiva de AO para evitar N+1
        $this->hydrateAutoOrderBulk($items, $filtros);

        $items->transform(function ($item) use ($tipo) {
            // La demanda ponderada en reportes simples es el valor base (ventas o promedio)
            $item->demanda_ponderada = ($tipo === 'sales') 
                ? ($item->total_sold_completed ?? 0) 
                : ($item->promedio_calculado ?? 0);

            // La fórmula regular que venía en el controlador: solicitar = solicitar
            // Nota: Ya se resta el AO en SQL, no volver a sumarlo aquí.
            $val = (float)($item->solicitar ?? 0);
            $item->solicitar = $val > 0 ? ceil($val) : floor($val);

            // Feature 2 y 3: hidratar flags de calidad del dato
            $this->hydrateProductFlags($item);

            return $item;
        });

        if ($isPaginator) {
            $resultados->setCollection($items);
            return $resultados;
        }

        return $items;
    }

    /**
     * Procesa el reporte COMBINADO resolviendo el N+1 a O(1)
     */
    private function processCombinedReport($resultados, array $filtros)
    {
        $isPaginator = $resultados instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator;
        $items = $isPaginator ? $resultados->getCollection() : collect($resultados);

        if ($items->isEmpty()) {
            return $resultados;
        }

        // OBTENEMOS TODOS LOS IDs de esta página/lote (Matamos el N+1)
        $productIds = $items->pluck('id')->toArray();
        
        // Ejecutamos UNA sola consulta agrupada directa y rápida para obtener ventas en el lapso
        $ventasMap = \Illuminate\Support\Facades\DB::table('order_details')
            ->join('orders', 'orders.id', '=', 'order_details.order_id')
            ->whereIn('order_details.product_id', $productIds)
            ->whereRaw('COALESCE(orders.order_date, orders.created_at) BETWEEN ? AND ?', [$filtros["previousDate"], $filtros["dateToday"]])
            ->whereIn('orders.status', self::VALID_SALE_ORDER_STATUSES)
            ->select('order_details.product_id', \Illuminate\Support\Facades\DB::raw('COALESCE(SUM(order_details.quantity), 0) as total_sold'))
            ->groupBy('order_details.product_id')
            ->pluck('total_sold', 'product_id');

        // Hidratación masiva de AO para evitar N+1
        $this->hydrateAutoOrderBulk($items, $filtros);

        $items->transform(function ($item) use ($ventasMap) {
            $ventasTotales = (float)($ventasMap->get($item->id) ?? 0);
            $promedio = (float)($item->promedio_calculado ?? 0);
            $stockActual = (float)($item->lote_quantity ?? 0);
            $autoOrder = (float)($item->totalQuantityInAutoOrder ?? 0);

            // Demanda ponderada combinada: Si hay ventas locales > 0 y promedio > 0, pondera ambos. Si no hay ventas locales registradas, usa el promedio disponible.
            if ($ventasTotales > 0 && $promedio > 0) {
                $item->demanda_ponderada = ($ventasTotales + $promedio) / 2;
            } elseif ($ventasTotales > 0) {
                $item->demanda_ponderada = $ventasTotales;
            } else {
                $item->demanda_ponderada = $promedio;
            }

            // Fórmula combinada: demanda_ponderada - stock - AO
            $resultado = $item->demanda_ponderada - $stockActual - $autoOrder;

            // Invertir el signo para el análisis visual (faltante => positivo)
            // Sincronizar redondeo con SQL: ceil si > 0, floor si < 0
            $item->solicitar = $resultado > 0 ? ceil($resultado) : floor($resultado);

            // Feature 2 y 3: hidratar flags de calidad del dato
            $this->hydrateProductFlags($item);

            return $item;
        });

        return $items;
    }

    /**
     * Procesa el reporte con el método STOCKOUT-ADJUSTED ROP PLUS (Inteligencia de Demanda y Preferencia Orgánica).
     * Incluye 3 Capas Analíticas Rigurosas:
     * 1. Filtro de Disponibilidad Concurrente Temporal (Índice de Preferencia Orgánica - IPO sobre días coincidentes).
     * 2. Elasticidad Cruzada Intragrupo basada en Precios Históricos Reales de Transacción (order_details.price).
     * 3. Techo Antiespeculativo de Concurrencia (Umbral mínimo de 3 días) y Proyección True Intent ROP.
     */
    private function processStockoutAdjustedRopPlusReport($resultados, array $filtros)
    {
        $isPaginator = $resultados instanceof LengthAwarePaginator;
        $items = $isPaginator ? $resultados->getCollection() : collect($resultados);

        if ($items->isEmpty()) {
            return $resultados;
        }

        // 1. Primero ejecutamos el cálculo base de Stockout-Adjusted ROP (Limpia quiebres individuales)
        $items = $this->processStockoutAdjustedRopReport($items, $filtros);

        // 2. Extraer group_ids para analizar la preferencia simultánea de los grupos genéricos
        $groupIds = $items->pluck('group_id')->filter()->unique()->toArray();

        if (empty($groupIds)) {
            return $isPaginator ? $resultados->setCollection($items) : $items;
        }

        // 3. Consultar todos los productos pertenecientes a estos grupos
        $allGroupProducts = \App\Models\Product::whereIn('group_id', $groupIds)
            ->where('is_scarce', false)
            ->get(['id', 'group_id', 'sales_average', 'sales_average_weighted', 'unit_cost', 'sale_price', 'is_colombian_origin'])
            ->groupBy('group_id');

        $allProductIds = $allGroupProducts->flatten()->pluck('id')->unique()->toArray();

        $now = now();
        $date90Days = $now->copy()->subDays(90)->format('Y-m-d H:i:s');

        // 4. Consulta SQL Masiva en Bloque: Ventas diarias, ingresos y costos históricos por producto (Últimos 90 días)
        $dailySales = \Illuminate\Support\Facades\DB::table('order_details')
            ->join('orders', 'order_details.order_id', '=', 'orders.id')
            ->whereIn('order_details.product_id', $allProductIds)
            ->whereIn('orders.status', self::VALID_SALE_ORDER_STATUSES)
            ->whereRaw('COALESCE(orders.order_date, orders.created_at) >= ?', [$date90Days])
            ->select(
                'order_details.product_id',
                \Illuminate\Support\Facades\DB::raw('DATE(COALESCE(orders.order_date, orders.created_at)) as sale_date'),
                \Illuminate\Support\Facades\DB::raw('SUM(order_details.quantity) as total_qty'),
                \Illuminate\Support\Facades\DB::raw('SUM(order_details.price * order_details.quantity) as total_revenue'),
                \Illuminate\Support\Facades\DB::raw('SUM(order_details.unit_cost * order_details.quantity) as total_cost')
            )
            ->groupBy('order_details.product_id', \Illuminate\Support\Facades\DB::raw('DATE(COALESCE(orders.order_date, orders.created_at))'))
            ->get();

        // Mapear ventas diarias en memoria O(1)
        $salesByProductAndDate = [];
        foreach ($dailySales as $row) {
            $pId = (int)$row->product_id;
            $d = (string)$row->sale_date;
            $salesByProductAndDate[$pId][$d] = [
                'qty' => (float)$row->total_qty,
                'revenue' => (float)$row->total_revenue,
                'cost' => (float)$row->total_cost,
                'avg_price' => (float)$row->total_qty > 0 ? ((float)$row->total_revenue / (float)$row->total_qty) : 0,
            ];
        }

        // 5. Motor de Concurrencia Temporal y Elasticidad Cruzada por Grupo
        $preferenceShareByProduct = [];
        $groupDemandSum = [];
        $priceElasticityFactorByProduct = [];

        foreach ($groupIds as $gId) {
            $groupProds = $allGroupProducts->get($gId);
            if (!$groupProds || $groupProds->count() <= 1) {
                // Producto único en el grupo: 100% de preferencia y sin competencia intragrupo
                if ($groupProds) {
                    foreach ($groupProds as $gp) {
                        $preferenceShareByProduct[$gp->id] = 1.0;
                        $priceElasticityFactorByProduct[$gp->id] = 1.0;
                    }
                }
                continue;
            }

            // Suma ponderada total de la demanda del grupo (Base Stockout-Adjusted ROP)
            $totalGroupWeighted = $groupProds->sum(function($gp) {
                return (float)(($gp->sales_average_weighted ?? 0) > 0 ? $gp->sales_average_weighted : ($gp->sales_average ?? 0));
            });
            $groupDemandSum[$gId] = $totalGroupWeighted;

            $pIds = $groupProds->pluck('id')->toArray();

            // Identificar los días donde al menos 2 productos del grupo tuvieron ventas simultáneas
            $productsSellingOnDate = [];
            foreach ($pIds as $pId) {
                foreach (($salesByProductAndDate[$pId] ?? []) as $dateStr => $data) {
                    if ($data['qty'] > 0) {
                        $productsSellingOnDate[$dateStr][] = $pId;
                    }
                }
            }

            $concurrentDates = [];
            foreach ($productsSellingOnDate as $dateStr => $sellingPIds) {
                if (count(array_unique($sellingPIds)) >= 2) {
                    $concurrentDates[] = $dateStr;
                }
            }
            $coincidentDaysCount = count($concurrentDates);

            // Control Técnico: Umbral mínimo de concurrencia (>= 3 días) para evitar distorsiones por ventas atípicas de 1 solo día
            if ($coincidentDaysCount >= 3) {
                $concurrentVelocities = [];
                $concurrentAvgPrices = [];
                $dailyPriceGaps = [];

                // 1. Calcular precio promedio del grupo en cada día concurrente individual
                $groupDailyAvgPrices = [];
                foreach ($concurrentDates as $cDate) {
                    $dayRevenue = 0;
                    $dayQty = 0;
                    foreach ($pIds as $pId) {
                        if (isset($salesByProductAndDate[$pId][$cDate])) {
                            $dayRevenue += $salesByProductAndDate[$pId][$cDate]['revenue'];
                            $dayQty += $salesByProductAndDate[$pId][$cDate]['qty'];
                        }
                    }
                    $groupDailyAvgPrices[$cDate] = $dayQty > 0 ? ($dayRevenue / $dayQty) : 0;
                }

                // 2. Medir velocidad concurrente y brechas relativas de precio día a día (P_gap)
                foreach ($groupProds as $gp) {
                    $pId = $gp->id;
                    $soldInConcurrent = 0;
                    $revInConcurrent = 0;
                    $daysActiveInConcurrent = 0;
                    $accumulatedGap = 0;
                    $gapDaysCount = 0;

                    foreach ($concurrentDates as $cDate) {
                        if (isset($salesByProductAndDate[$pId][$cDate])) {
                            $itemDayQty = $salesByProductAndDate[$pId][$cDate]['qty'];
                            $itemDayRev = $salesByProductAndDate[$pId][$cDate]['revenue'];
                            $itemDayPrice = $itemDayQty > 0 ? ($itemDayRev / $itemDayQty) : 0;

                            $soldInConcurrent += $itemDayQty;
                            $revInConcurrent += $itemDayRev;
                            $daysActiveInConcurrent++;

                            $groupDayPrice = $groupDailyAvgPrices[$cDate] ?? 0;
                            if ($itemDayPrice > 0 && $groupDayPrice > 0) {
                                $accumulatedGap += ($itemDayPrice / $groupDayPrice);
                                $gapDaysCount++;
                            }
                        }
                    }

                    // Velocidad Diaria Concurrente = Uds Vendidas en Días Simultáneos / Días Simultáneos de Coexistencia
                    $vConcurrente = $daysActiveInConcurrent > 0 
                        ? ($soldInConcurrent / $daysActiveInConcurrent) 
                        : 0;

                    $concurrentVelocities[$pId] = $vConcurrente;
                    $concurrentAvgPrices[$pId] = $soldInConcurrent > 0 
                        ? ($revInConcurrent / $soldInConcurrent) 
                        : (float)(($gp->sale_price ?? 0) > 0 ? $gp->sale_price : ($gp->unit_cost ?? 0));

                    $dailyPriceGaps[$pId] = $gapDaysCount > 0 ? ($accumulatedGap / $gapDaysCount) : 1.0;
                }

                $totalConcurrentVelocity = array_sum($concurrentVelocities);

                foreach ($groupProds as $gp) {
                    $pId = $gp->id;

                    // Índice de Preferencia Orgánica (IPO) basado en Velocidad Concurrente
                    if ($totalConcurrentVelocity > 0 && $concurrentVelocities[$pId] > 0) {
                        $baseIpo = max(0.05, $concurrentVelocities[$pId] / $totalConcurrentVelocity);
                    } elseif ($totalGroupWeighted > 0) {
                        $itemWeight = (float)(($gp->sales_average_weighted ?? 0) > 0 ? $gp->sales_average_weighted : ($gp->sales_average ?? 0));
                        $baseIpo = max(0.05, $itemWeight / $totalGroupWeighted);
                    } else {
                        $baseIpo = 1.0 / $groupProds->count();
                    }

                    $preferenceShareByProduct[$pId] = $baseIpo;

                    // Elasticidad de Preferencia Dinámica por Brecha Relativa de Precio (P_gap)
                    $pGap = $dailyPriceGaps[$pId] ?? 1.0;
                    if ($pGap > 1.0) {
                        // El producto estuvo en promedio más caro que las alternativas presentes: la preferencia disminuye
                        $priceElasticityFactorByProduct[$pId] = max(0.40, 1.0 - (0.60 * ($pGap - 1.0)));
                    } elseif ($pGap < 1.0 && $pGap > 0) {
                        // El producto fue más económico/competitivo en mostrador: la preferencia aumenta
                        $priceElasticityFactorByProduct[$pId] = min(1.40, 1.0 + (0.50 * (1.0 - $pGap)));
                    } else {
                        $priceElasticityFactorByProduct[$pId] = 1.0;
                    }
                }
            } else {
                // Fallback Antiespeculativo: Menos de 3 días de coexistencia simultánea
                // Se usa la demanda individual limpia (Método 5) para no inflar pedidos por ventas aisladas
                $validPrices = $groupProds->map(function($gp) {
                    $cost = (float)($gp->unit_cost ?? 0);
                    $sale = (float)($gp->sale_price ?? 0);
                    return $sale > 0 ? $sale : $cost;
                })->filter(fn($val) => $val > 0);

                $avgStaticPrice = $validPrices->isNotEmpty() ? $validPrices->avg() : 0;

                foreach ($groupProds as $gp) {
                    $pId = $gp->id;
                    if ($totalGroupWeighted > 0) {
                        $itemWeight = (float)(($gp->sales_average_weighted ?? 0) > 0 ? $gp->sales_average_weighted : ($gp->sales_average ?? 0));
                        $preferenceShareByProduct[$pId] = max(0.05, $itemWeight / $totalGroupWeighted);
                    } else {
                        $preferenceShareByProduct[$pId] = 1.0 / $groupProds->count();
                    }

                    // Elasticidad suave de catálogo
                    $itemPrice = (float)(($gp->sale_price ?? 0) > 0 ? $gp->sale_price : ($gp->unit_cost ?? 0));
                    if ($itemPrice > 0 && $avgStaticPrice > 0) {
                        $priceRatio = $itemPrice / $avgStaticPrice;
                        if ($priceRatio > 1.0) {
                            $priceElasticityFactorByProduct[$pId] = max(0.50, 1.0 - (0.50 * ($priceRatio - 1.0)));
                        } else {
                            $priceElasticityFactorByProduct[$pId] = min(1.30, 1.0 + (0.30 * (1.0 - $priceRatio)));
                        }
                    } else {
                        $priceElasticityFactorByProduct[$pId] = 1.0;
                    }
                }
            }
        }

        // 6. Aplicar la Demanda True Intent (Demanda Grupal * IPO Concurrente * Elasticidad Histórica) y ROP
        $coverageDays = $this->extractCoverageDays($filtros['lapso_de_tiempo'] ?? '1 month');
        $leadTimeDays = 7;
        $bufferDays = 7;

        $items->transform(function ($item) use ($preferenceShareByProduct, $groupDemandSum, $priceElasticityFactorByProduct, $coverageDays, $leadTimeDays, $bufferDays) {
            if (!$item->group_id || !isset($preferenceShareByProduct[$item->id])) {
                return $item;
            }

            $ipo = $preferenceShareByProduct[$item->id] ?? 1.0;
            $elasticityFactor = $priceElasticityFactorByProduct[$item->id] ?? 1.0;
            $gId = $item->group_id;
            $groupTotalDemand = $groupDemandSum[$gId] ?? ($item->promedio_calculado ?? 0);

            // Demanda ajustada por preferencia concurrente y elasticidad histórica real
            $demandaTrueIntent = $groupTotalDemand * $ipo * $elasticityFactor;

            $isColombian = (bool)((int)($item->is_colombian_origin ?? 0) === 1);
            $effectiveLeadTime = $isColombian ? 14 : $leadTimeDays;

            $vpd = $demandaTrueIntent / 30;
            $rop = $vpd * ($effectiveLeadTime + $bufferDays);
            $stockObjetivo = $vpd * $coverageDays;

            $stockActual = (float)($item->lote_quantity ?? $item->stock ?? 0);
            $autoOrder = (float)($item->totalQuantityInAutoOrder ?? 0);
            $stockEfectivo = $stockActual + $autoOrder;

            $item->promedio_calculado = round($demandaTrueIntent, 2);
            $item->demanda_ponderada = round($stockObjetivo, 2);

            if ($stockEfectivo <= $rop) {
                $sugerido = $stockObjetivo - $stockEfectivo;
                $item->solicitar = $sugerido > 0 ? ceil($sugerido) : 0;
            } else {
                $exceso = $stockObjetivo - $stockEfectivo;
                $item->solicitar = $exceso < 0 ? floor($exceso) : 0;
            }

            return $item;
        });

        if ($isPaginator) {
            $resultados->setCollection($items);
            return $resultados;
        }

        return $items;
    }

    /**
     * Procesa el reporte con el método STOCKOUT-ADJUSTED ROP (Óptimo Blindado contra Quiebres).
     * Neutraliza el sesgo de días sin stock, aplica techo antiespeculativo de 1.5x max histórico
     * y pondera dinámicamente según la confiabilidad de días con stock de cada mes.
     */

    /**
     * Procesa el reporte con el método STOCKOUT-ADJUSTED ROP HIPERPLUS (Clusterización por Ligas).
     */
    private function processStockoutAdjustedRopHiperplusReport($resultados, array $filtros)
    {
        $isPaginator = $resultados instanceof LengthAwarePaginator;
        $items = $isPaginator ? $resultados->getCollection() : collect($resultados);

        if ($items->isEmpty()) {
            return $resultados;
        }

        $items = $this->processStockoutAdjustedRopReport($items, $filtros);
        $groupIds = $items->pluck('group_id')->filter()->unique()->toArray();

        if (empty($groupIds)) {
            return $isPaginator ? $resultados->setCollection($items) : $items;
        }

        $allGroupProducts = \App\Models\Product::whereIn('group_id', $groupIds)
            ->where('is_scarce', false)
            ->get(['id', 'group_id', 'sales_average', 'sales_average_weighted', 'unit_cost', 'sale_price', 'is_colombian_origin'])
            ->groupBy('group_id');

        // Sincronizar demandas sanadas calculadas en processStockoutAdjustedRopReport
        $sanedDemands = $items->keyBy('id');
        foreach ($allGroupProducts as $gId => $groupProds) {
            foreach ($groupProds as $gp) {
                if (isset($sanedDemands[$gp->id])) {
                    $saned = $sanedDemands[$gp->id];
                    $gp->promedio_calculado = (float)($saned->demanda_sanada_individual ?? $saned->promedio_calculado ?? 0);
                    $gp->vdr_sanada = (float)($saned->vdr_sanada_individual ?? $saned->vdr_sanada ?? 0);
                    if ($gp->promedio_calculado > 0) {
                        $gp->sales_average_weighted = $gp->promedio_calculado;
                    }
                }
            }
        }

        $allProductIds = $allGroupProducts->flatten()->pluck('id')->unique()->toArray();

        $now = now();
        $date90Days = $now->copy()->subDays(90)->format('Y-m-d H:i:s');

        $dailySales = \Illuminate\Support\Facades\DB::table('order_details')
            ->join('orders', 'order_details.order_id', '=', 'orders.id')
            ->whereIn('order_details.product_id', $allProductIds)
            ->whereIn('orders.status', self::VALID_SALE_ORDER_STATUSES)
            ->whereRaw('COALESCE(orders.order_date, orders.created_at) >= ?', [$date90Days])
            ->select(
                'order_details.product_id',
                \Illuminate\Support\Facades\DB::raw('DATE(COALESCE(orders.order_date, orders.created_at)) as sale_date'),
                \Illuminate\Support\Facades\DB::raw('SUM(order_details.quantity) as total_qty'),
                \Illuminate\Support\Facades\DB::raw('SUM(order_details.price * order_details.quantity) as total_revenue')
            )
            ->groupBy('order_details.product_id', \Illuminate\Support\Facades\DB::raw('DATE(COALESCE(orders.order_date, orders.created_at))'))
            ->get();

        $salesByProductAndDate = [];
        $totalSalesByProduct = [];
        foreach ($dailySales as $row) {
            $pId = (int)$row->product_id;
            $d = (string)$row->sale_date;
            $salesByProductAndDate[$pId][$d] = [
                'qty' => (float)$row->total_qty,
                'revenue' => (float)$row->total_revenue,
            ];
            $totalSalesByProduct[$pId] = ($totalSalesByProduct[$pId] ?? 0) + (float)$row->total_qty;
        }

        $preferenceShareByProduct = [];
        $priceElasticityFactorByProduct = [];
        $groupDemandSum = [];
        $ligasPorGrupo = [];

        foreach ($groupIds as $gId) {
            $groupProds = $allGroupProducts->get($gId);
            if (!$groupProds) continue;

            $groupDemandSum[$gId] = $groupProds->sum(function($gp) {
                return (float)(($gp->sales_average_weighted ?? 0) > 0 ? $gp->sales_average_weighted : ($gp->sales_average ?? 0));
            });

            // CLUSTERIZACIÓN POR LIGAS (TIERS) DINÁMICO POR RANGOS DE PRECIO
            $validPrices = $groupProds->map(fn($gp) => (float)(($gp->sale_price ?? 0) > 0 ? $gp->sale_price : ($gp->unit_cost ?? 0)))->filter(fn($val) => $val > 0);
            $minPrice = $validPrices->isNotEmpty() ? $validPrices->min() : 0;
            $maxPrice = $validPrices->isNotEmpty() ? $validPrices->max() : 0;
            $rango = $maxPrice - $minPrice;

            // Umbral de liga única: brecha relativa <= 40% del mínimo O brecha absoluta <= $0.50
            // Esto evita separar sustitutos directos con precios muy cercanos (ej. $0.73 vs $0.94)
            $rangoRelativo = $minPrice > 0 ? ($rango / $minPrice) : 0;
            $esRangoEstrecho = ($minPrice == 0 || $rango <= ($minPrice * 0.40) || $rango <= 0.50);

            $ligas = [];
            foreach ($groupProds as $gp) {
                $price = (float)(($gp->sale_price ?? 0) > 0 ? $gp->sale_price : ($gp->unit_cost ?? 0));

                if ($esRangoEstrecho) {
                    // Rango estrecho: todos compiten en la misma liga económica
                    $tier = 1;
                } else {
                    $limiteTercio1 = $minPrice + ($rango * 0.33);
                    $limiteTercio2 = $minPrice + ($rango * 0.66);

                    if ($price <= $limiteTercio1) {
                        $tier = 1; // Económica (Rosada)
                    } elseif ($price <= $limiteTercio2) {
                        $tier = 2; // Promedio (Azul)
                    } else {
                        $tier = 3; // Premium (Verde)
                    }
                }
                $ligas[$tier][] = $gp;
            }
            $ligasPorGrupo[$gId] = $ligas;

            foreach ($ligas as $tier => $tierProds) {
                $tierProdsColl = collect($tierProds);
                if ($tierProdsColl->count() <= 1) {
                    foreach ($tierProdsColl as $gp) {
                        $preferenceShareByProduct[$gp->id] = 1.0;
                        $priceElasticityFactorByProduct[$gp->id] = 1.0;
                    }
                    continue;
                }

                $pIds = $tierProdsColl->pluck('id')->toArray();
                $totalTierWeighted = $tierProdsColl->sum(function($gp) {
                    return (float)($gp->promedio_calculado ?? (($gp->sales_average_weighted ?? 0) > 0 ? $gp->sales_average_weighted : ($gp->sales_average ?? 0)));
                });

                $tierValidPrices = $tierProdsColl->map(fn($gp) => (float)(($gp->sale_price ?? 0) > 0 ? $gp->sale_price : ($gp->unit_cost ?? 0)))->filter(fn($val) => $val > 0);
                $avgStaticPrice = $tierValidPrices->isNotEmpty() ? $tierValidPrices->avg() : 0;

                foreach ($tierProdsColl as $gp) {
                    $pId = $gp->id;
                    $itemWeight = (float)($gp->promedio_calculado ?? (($gp->sales_average_weighted ?? 0) > 0 ? $gp->sales_average_weighted : ($gp->sales_average ?? 0)));
                    
                    if ($totalTierWeighted > 0) {
                        $baseIpo = $itemWeight / $totalTierWeighted;
                    } else {
                        $baseIpo = 1.0 / max(1, $tierProdsColl->count());
                    }
                    $preferenceShareByProduct[$pId] = $baseIpo;

                    // Elasticidad de precio relativa (solo para SKUs secundarios con cuota < 50%)
                    $itemPrice = (float)(($gp->sale_price ?? 0) > 0 ? $gp->sale_price : ($gp->unit_cost ?? 0));
                    if ($itemPrice > 0 && $avgStaticPrice > 0 && $baseIpo < 0.50) {
                        $priceRatio = $itemPrice / $avgStaticPrice;
                        if ($priceRatio > 1.0) {
                            $priceElasticityFactorByProduct[$pId] = max(0.60, 1.0 - (0.40 * ($priceRatio - 1.0)));
                        } else {
                            $priceElasticityFactorByProduct[$pId] = min(1.20, 1.0 + (0.20 * (1.0 - $priceRatio)));
                        }
                    } else {
                        $priceElasticityFactorByProduct[$pId] = 1.0;
                    }
                }
            }
        }

        $coverageDays = $this->extractCoverageDays($filtros['lapso_de_tiempo'] ?? '1 month');
        $leadTimeDays = 7;
        $bufferDays = 7;

        $ropYStockPorLiga = [];
        $itemsPorLiga = [];
        $itemsPorGrupo = [];
        $stockTotalPorGrupo = [];

        // Precalcular stock total por grupo genérico completo para evaluar cobertura de categoría
        foreach ($items as $it) {
            if ($it->group_id) {
                $grpId = $it->group_id;
                $stk = (float)($it->lote_quantity ?? $it->stock ?? 0) + (float)($it->totalQuantityInAutoOrder ?? 0);
                $stockTotalPorGrupo[$grpId] = ($stockTotalPorGrupo[$grpId] ?? 0) + $stk;
                $itemsPorGrupo[$grpId][] = $it;
            }
        }

        $items->each(function($item) use ($preferenceShareByProduct, $groupDemandSum, $priceElasticityFactorByProduct, $coverageDays, $leadTimeDays, $bufferDays, $ligasPorGrupo, &$ropYStockPorLiga, &$itemsPorLiga) {
            if (!$item->group_id || !isset($preferenceShareByProduct[$item->id])) return;

            $gId = $item->group_id;
            
            $miLiga = 1;
            foreach ($ligasPorGrupo[$gId] ?? [] as $tier => $tierProds) {
                if (collect($tierProds)->contains('id', $item->id)) {
                    $miLiga = $tier;
                    break;
                }
            }

            $ipo = $preferenceShareByProduct[$item->id] ?? 1.0;
            $elasticityFactor = $priceElasticityFactorByProduct[$item->id] ?? 1.0;
            
            $tierTotalDemand = collect($ligasPorGrupo[$gId][$miLiga] ?? [])->sum(function($gp) {
                return (float)($gp->promedio_calculado ?? (($gp->sales_average_weighted ?? 0) > 0 ? $gp->sales_average_weighted : ($gp->sales_average ?? 0)));
            });

            $isColombian = (bool)((int)($item->is_colombian_origin ?? 0) === 1);
            $effectiveLeadTime = $isColombian ? 14 : $leadTimeDays;
            $isExtremo = (bool)($item->is_quiebre_extremo_sin_historial ?? false);
            $isLotePrueba = (bool)($item->is_lote_prueba ?? false);

            if ($isExtremo) {
                $demandaTrueIntent = 0.0;
                $vpd = 0.0;
                $rop = 0.0;
                $stockObjetivo = 0.0;
            } elseif ($isLotePrueba) {
                $demandaTrueIntent = min(1.0, (float)($item->promedio_calculado ?? 1.0));
                $vpd = $demandaTrueIntent / 30;
                $rop = 1.0;
                $stockObjetivo = 1.0;
            } else {
                $baseDemand = $tierTotalDemand > 0 ? $tierTotalDemand : ($item->promedio_calculado ?? 0);
                $demandaTrueIntent = $baseDemand * $ipo * $elasticityFactor;
                $vpd = $demandaTrueIntent / 30;
                $rop = $vpd * ($effectiveLeadTime + $bufferDays);
                
                // Regla de Stock Mínimo de Exposición (Display Floor) para productos activos únicos de su liga o líderes:
                // Si la demanda mensual es >= 1.2 y es único SKU o líder dominante (IPO >= 80%),
                // para evitar quiebre de anaquel al llegar a 1 unidad en percha, el punto de reorden operativo dispara reorden preventivo (ROP = 1.1).
                $totalSkusEnTier = count($ligasPorGrupo[$gId][$miLiga] ?? []);
                $esUnicoOLider = ($totalSkusEnTier === 1 || $ipo >= 0.80);
                if ($demandaTrueIntent >= 1.2 && $esUnicoOLider) {
                    $rop = max(1.1, $rop); // Asegura ROP > 1.0 para disparar compra cuando stock físico <= 1
                } elseif ($demandaTrueIntent >= 1.0) {
                    $rop = max(1.0, $rop);
                }
                $stockObjetivo = $vpd * $coverageDays;
            }

            $stockActual = (float)($item->lote_quantity ?? $item->stock ?? 0);
            $autoOrder = (float)($item->totalQuantityInAutoOrder ?? 0);
            $stockEfectivo = $stockActual + $autoOrder;

            // --- REGLA 1: Tope de Stock Útil a la Demanda Objetivo (Demanda ROP mostrada) ---
            $maxStockUtil = max((float)$stockObjetivo, (float)$demandaTrueIntent);
            $stockUtil = min((float)$stockEfectivo, $maxStockUtil);
            $excesoPasivo = max(0.0, (float)$stockEfectivo - $maxStockUtil);

            $item->dias_quiebre = $item->dias_quiebre ?? 0;
            $item->promedio_calculado = round($demandaTrueIntent, 2);
            $item->demanda_ponderada = round($stockObjetivo, 2);
            $item->vdr_sanada = round($vpd, 3);
            $item->rop_calculado = round($rop, 2);
            $item->rop = round($rop, 2);
            $item->stock_efectivo = $stockEfectivo;
            $item->stock_fisico = $stockActual;
            $item->stock_transito = $autoOrder;
            $item->stock_util = round($stockUtil, 2);
            $item->exceso_pasivo = round($excesoPasivo, 2);
            $item->ipo = round($ipo * 100, 1);
            $item->ventas_totales_liga = round($tierTotalDemand, 2);
            $item->liga_id = $miLiga;
            $item->liga_nombre = $miLiga === 3 ? 'Premium' : ($miLiga === 2 ? 'Promedio' : 'Económica');
            $item->liga_color = $miLiga === 3 ? 'success' : ($miLiga === 2 ? 'info' : 'pink');
            
            // Atributos para JSON Audit
            $item->tier_level = $miLiga;
            $item->tier_name = mb_strtoupper($item->liga_nombre);
            $item->promedio_historico = round($stockObjetivo, 2);

            if (!isset($ropYStockPorLiga[$gId][$miLiga])) {
                $ropYStockPorLiga[$gId][$miLiga] = ['rop' => 0, 'stock' => 0, 'stock_util' => 0, 'objetivo' => 0];
            }
            $ropYStockPorLiga[$gId][$miLiga]['rop'] += $rop;
            $ropYStockPorLiga[$gId][$miLiga]['stock'] += $stockEfectivo;
            $ropYStockPorLiga[$gId][$miLiga]['stock_util'] += $stockUtil;
            $ropYStockPorLiga[$gId][$miLiga]['objetivo'] += $stockObjetivo;
            
            $itemsPorLiga[$gId][$miLiga][] = $item;
        });

        // Cascada de Decisión por Liga
        foreach ($itemsPorLiga as $gId => $ligas) {
            $grupoTotalStock = $stockTotalPorGrupo[$gId] ?? 0;
            $grupoDesabastecido = ($grupoTotalStock <= 0);

            foreach ($ligas as $miLiga => $tierItems) {
                $datosLiga = $ropYStockPorLiga[$gId][$miLiga];
                $ropLiga = $datosLiga['rop'];
                $objLiga = $datosLiga['objetivo'];

                // Calculo de Stock Util de Liga con precisión decimal (capado a la demanda objetivo individual de cada SKU)
                $stockUtilLiga = 0;
                $stockFisicoTotalLiga = 0;
                $stockEfectivoTotalLiga = 0;
                foreach ($tierItems as $sku) {
                    $maxSku = (float)($sku->demanda_ponderada ?? $sku->promedio_calculado ?? 0);
                    $stockUtilLiga += min((float)$sku->stock_efectivo, $maxSku);
                    $stockFisicoTotalLiga += (float)($sku->stock_fisico ?? 0);
                    $stockEfectivoTotalLiga += (float)($sku->stock_efectivo ?? 0);
                }

                $totalSkusLiga = count($tierItems);
                $ligaCubierta = ($stockUtilLiga >= $ropLiga || $stockUtilLiga >= $objLiga);

                if ($ligaCubierta) {
                    foreach ($tierItems as $sku) {
                        $exceso = $sku->demanda_ponderada - $sku->stock_efectivo;
                        $ropIndividual = (float)($sku->rop_calculado ?? $sku->rop ?? 0);
                        $stockEfectivo = (float)($sku->stock_efectivo ?? 0);
                        $ipoValor = (float)($sku->ipo ?? 0);
                        $ipoDecimal = $ipoValor > 1.0 ? ($ipoValor / 100) : $ipoValor;
                        $isBestSeller = $ipoDecimal >= 0.25 || (bool)($sku->es_best_seller_liga ?? false);
                        $esUnicoEnTier = (count($tierItems) === 1);
                        $ligaDesabastecida = ($stockEfectivoTotalLiga <= 0);

                        // Regla de Rescate de Catálogo Condicionado por Liga:
                        if ($sku->is_quiebre_extremo_sin_historial ?? false) {
                            $esUnicoSkuEnGrupo = (count($itemsPorGrupo[$gId] ?? []) === 1);
                            if ($stockEfectivo <= 0 && ($esUnicoEnTier || $ligaDesabastecida || $esUnicoSkuEnGrupo || $grupoDesabastecido)) {
                                $sku->solicitar = 1;
                                $sku->pre_asignado_bs = 1.0;
                                $sku->motivo_sugerido = 'Lote de Exposición (Liga desabastecida)';
                            } else {
                                $sku->solicitar = 0;
                                $sku->pre_asignado_bs = 0.0;
                                $sku->motivo_sugerido = 'Rescate omitido (Liga abastecida por sustitutos)';
                            }
                            $sku->rescate_best_seller = 0;
                        } elseif ($sku->is_lote_prueba ?? false) {
                            $esUnicoSkuEnGrupo = (count($itemsPorGrupo[$gId] ?? []) === 1);
                            if ($stockEfectivo <= 0 && ($esUnicoEnTier || $ligaDesabastecida || $esUnicoSkuEnGrupo || $grupoDesabastecido)) {
                                $sku->solicitar = 1;
                                $sku->pre_asignado_bs = 1.0;
                                $sku->motivo_sugerido = 'Lote de Prueba / Reintroducción Controlada';
                            } else {
                                $sku->solicitar = 0;
                                $sku->pre_asignado_bs = 0.0;
                                $sku->motivo_sugerido = 'Lote de prueba omitido (Liga abastecida por sustitutos)';
                            }
                            $sku->rescate_best_seller = 0;
                        } elseif ($isBestSeller && $ropIndividual > $stockEfectivo) {
                            $deficitIndividual = $ropIndividual - $stockEfectivo;
                            $sugeridoRescate = (int)ceil($deficitIndividual);
                            $sku->solicitar = $sugeridoRescate;
                            $sku->pre_asignado_bs = round($deficitIndividual, 2);
                            $sku->rescate_best_seller = $sugeridoRescate;
                        } else {
                            $sku->solicitar = $exceso < 0 ? floor($exceso) : 0;
                            $sku->pre_asignado_bs = 0;
                            $sku->rescate_best_seller = 0;
                        }

                        $sku->presupuesto_disponible_liga = 0;
                        $sku->ventas_totales_liga = round((float)($objLiga ?? collect($tierItems)->sum('demanda_ponderada')), 2);
                        $sku->cuota_participacion_ipo = round(((float)($sku->ipo ?? 0)), 1);
                        $sku->asignacion_cascada = 0;
                        $sku->ajuste_financiero = 0;
                    }
                } else {
                    $validPrices = collect($tierItems)->map(function($it) {
                        return (float)(($it->sale_price ?? 0) > 0 ? $it->sale_price : ($it->unit_cost ?? 0));
                    })->filter(fn($val) => $val > 0);
                    $promedioPrecioLiga = $validPrices->isNotEmpty() ? $validPrices->avg() : 0;

                    // FASE 4.1: PRE-ASIGNACIÓN PRIORITARIA (Best Seller Safety Net y Rescate Condicionado por Liga)
                    $presupuestoObjetivoLiga = $objLiga;
                    
                    foreach ($tierItems as $sku) {
                        $sku->pre_asignado_bs = 0;
                        $ropIndividual = (float)($sku->rop_calculado ?? $sku->rop ?? 0);
                        $stockEfectivo = (float)($sku->stock_efectivo ?? 0);
                        $faltanteIndividual = max(0.0, $ropIndividual - $stockEfectivo);

                        $esUnicoEnTier = (count($tierItems) === 1);
                        $ligaDesabastecida = ($stockEfectivoTotalLiga <= 0);

                        if ($sku->is_quiebre_extremo_sin_historial ?? false) {
                            $esUnicoSkuEnGrupo = (count($itemsPorGrupo[$gId] ?? []) === 1);
                            // Rescate condicionado a nivel de Liga
                            if ($stockEfectivo <= 0 && ($esUnicoEnTier || $ligaDesabastecida || $esUnicoSkuEnGrupo || $grupoDesabastecido)) {
                                $sku->pre_asignado_bs = 1.0;
                                $sku->solicitar = 1;
                                $sku->motivo_sugerido = 'Lote de Exposición (Liga desabastecida)';
                                $presupuestoObjetivoLiga = max(0.0, $presupuestoObjetivoLiga - 1.0);
                            } else {
                                $sku->pre_asignado_bs = 0.0;
                                $sku->solicitar = 0;
                                $sku->motivo_sugerido = 'Rescate omitido (Liga abastecida por sustitutos)';
                            }
                        } elseif ($sku->is_lote_prueba ?? false) {
                            $esUnicoSkuEnGrupo = (count($itemsPorGrupo[$gId] ?? []) === 1);
                            if ($stockEfectivo <= 0 && ($esUnicoEnTier || $ligaDesabastecida || $esUnicoSkuEnGrupo || $grupoDesabastecido)) {
                                $sku->pre_asignado_bs = 1.0;
                                $sku->solicitar = 1;
                                $sku->motivo_sugerido = 'Lote de Prueba / Reintroducción Controlada';
                                $presupuestoObjetivoLiga = max(0.0, $presupuestoObjetivoLiga - 1.0);
                            } else {
                                $sku->pre_asignado_bs = 0.0;
                                $sku->solicitar = 0;
                                $sku->motivo_sugerido = 'Lote de prueba omitido (Liga abastecida por sustitutos)';
                            }
                        } elseif ($faltanteIndividual > 0 && $ropIndividual > 0) {
                            $ipoValor = (float)($sku->ipo ?? 0);
                            $ipoDecimal = $ipoValor > 1.0 ? ($ipoValor / 100) : $ipoValor;
                            $diasQuiebre = (int)($sku->dias_quiebre ?? 0);
                            $diasConStockM1 = (float)($sku->dias_con_stock_m1 ?? 30);
                            $tieneQuiebreReciente = $diasQuiebre > 0 || $diasConStockM1 < 25;

                            // Si es Best Seller, único SKU en su liga, o sufre quiebre crónico
                            if ($esUnicoEnTier || $ipoDecimal >= 0.35 || $tieneQuiebreReciente) {
                                $sku->pre_asignado_bs = round($faltanteIndividual, 2);
                                // Resta su objetivo directo (ROP faltante) del presupuesto global de la liga
                                $presupuestoObjetivoLiga -= $faltanteIndividual;
                            }
                        }
                    }

                    // Asegurar que el presupuesto sobrante no sea negativo
                    $presupuestoObjetivoLiga = max(0.0, $presupuestoObjetivoLiga);

                    // FASE 4.2: CALIFICACIÓN DE CASCADA Y PENALIZACIÓN DE BAJO IPO
                    foreach ($tierItems as $sku) {
                        $ipo = $preferenceShareByProduct[$sku->id] ?? 0;
                        $precioItem = (float)(($sku->sale_price ?? 0) > 0 ? $sku->sale_price : ($sku->unit_cost ?? 0));
                        $stockFisico = (float)($sku->stock_fisico ?? 0);
                        
                        $ipoValor = (float)($sku->ipo ?? 0);
                        $ipoDecimal = $ipoValor > 1.0 ? ($ipoValor / 100) : $ipoValor;

                        // Antigüedad para proteger lanzamientos recientes (sin histórico)
                        $diasAntiguedad = isset($sku->created_at) ? \Carbon\Carbon::parse($sku->created_at)->diffInDays(now()) : 999;
                        $esProductoNuevo = $diasAntiguedad < 90;

                        // Penalización: IPO < 10%, tiene stock físico, NO es BS y NO es producto nuevo
                        if ($ipoDecimal < 0.10 && $stockFisico > 0 && $sku->pre_asignado_bs == 0 && !$esProductoNuevo) {
                            $sku->puntuacionCompra = 0;
                        } else {
                            $factorPrecio = ($precioItem > 0 && $precioItem <= $promedioPrecioLiga) ? 1.15 : 0.85;
                            $sku->puntuacionCompra = $ipo * $factorPrecio;
                        }
                    }

                    $puntuacionTotalLiga = collect($tierItems)->sum('puntuacionCompra');

                    // FASE 4.3: DISTRIBUCIÓN DEL PRESUPUESTO SOBRANTE
                    foreach ($tierItems as $sku) {
                        $sku->presupuesto_disponible_liga = round($presupuestoObjetivoLiga, 2);
                        $sku->ventas_totales_liga = round((float)($objLiga ?? collect($tierItems)->sum('demanda_ponderada')), 2);

                        $demandaIndividual = (float)($sku->demanda_ponderada ?? $sku->promedio_calculado ?? 0);
                        $stockEfectivo = (float)($sku->stock_efectivo ?? 0);
                        $necesidadIndividual = max(0.0, $demandaIndividual - $stockEfectivo);

                        if (($sku->is_quiebre_extremo_sin_historial ?? false) || ($sku->is_lote_prueba ?? false)) {
                            $sku->cuota_participacion_ipo = 0;
                            $sku->asignacion_cascada = 0;
                            $sku->solicitar = (int)($sku->pre_asignado_bs ?? 0);
                        } elseif ($puntuacionTotalLiga > 0 && $sku->puntuacionCompra > 0) {
                            $cuotaParticipacion = $sku->puntuacionCompra / $puntuacionTotalLiga;
                            $objetivoAsignado = $presupuestoObjetivoLiga * $cuotaParticipacion;
                            $sku->cuota_participacion_ipo = round($cuotaParticipacion * 100, 1);
                            $ropIndividual = (float)($sku->rop_calculado ?? $sku->rop ?? 0);
                            $ropFaltante = max(0.0, $ropIndividual - $stockEfectivo);

                            // Topar siempre a la necesidad real de demanda no cubierta
                            if ($sku->pre_asignado_bs > 0) {
                                $totalDemandTarget = min($necesidadIndividual, (float)$sku->pre_asignado_bs + $objetivoAsignado);
                            } else {
                                $totalDemandTarget = min($necesidadIndividual, max(0.0, $objetivoAsignado - $stockEfectivo));
                            }

                            // Si el ROP es <= 1.0 y la demanda mensual es < 2.0 (ej. demanda 1.7), cubrir estrictamente el ROP del ciclo (1 unidad)
                            if ($ropIndividual <= 1.0 && $demandaIndividual < 2.0 && $totalDemandTarget > 0) {
                                $totalDemandTarget = min(1.0, $totalDemandTarget);
                            }

                            $sku->solicitar = $totalDemandTarget > 0 ? (int)ceil($totalDemandTarget) : ($demandaIndividual < $stockEfectivo ? (int)floor($demandaIndividual - $stockEfectivo) : 0);
                        } else {
                            $sku->cuota_participacion_ipo = 0;
                            $sku->asignacion_cascada = 0;
                            if (($sku->pre_asignado_bs ?? 0) > 0) {
                                $target = min($necesidadIndividual, (float)$sku->pre_asignado_bs);
                                $sku->solicitar = (int)ceil($target);
                            } else {
                                $exceso = $sku->demanda_ponderada - $sku->stock_efectivo;
                                $sku->solicitar = $exceso < 0 ? floor($exceso) : 0;
                            }
                        }
                    }

                    // FASE 4.4: REGLA DE EFICIENCIA FINANCIERA (PENALIZACIÓN DE LENTOS Y RESCATE DE LÍDERES)
                    $remanenteBestSeller = 0;
                    $bestSellerSku = null;
                    $highestIpo = -1;

                    // Encontrar el Best Seller real de la liga
                    foreach ($tierItems as $sku) {
                        $sku->ajuste_financiero = 0;
                        $sku->rescate_best_seller = 0;
                        $ipoValor = (float)($sku->ipo ?? 0);
                        if ($ipoValor > $highestIpo) {
                            $highestIpo = $ipoValor;
                            $bestSellerSku = $sku;
                        }
                    }

                    // Aplicar restricción estricta de sobrestock para productos lentos
                    foreach ($tierItems as $sku) {
                        $ipoValor = (float)($sku->ipo ?? 0);
                        $ipoDecimal = $ipoValor > 1.0 ? ($ipoValor / 100) : $ipoValor;
                        $ropIndividual = (float)($sku->rop_calculado ?? $sku->rop ?? 0);
                        
                        if ($ropIndividual < 1.0 && $ipoDecimal < 0.20) {
                            if ($sku->solicitar > 1) {
                                $reducido = $sku->solicitar - 1;
                                $remanenteBestSeller += $reducido;
                                $sku->solicitar = 1;
                                $sku->ajuste_financiero = -$reducido;
                            }
                        }
                    }

                    // Asignar remanente financiero recuperado al Best Seller (topado a su necesidad mensual real)
                    if ($remanenteBestSeller > 0 && $bestSellerSku) {
                        $necesidadBS = max(0.0, (float)($bestSellerSku->demanda_ponderada ?? 0) - (float)($bestSellerSku->stock_efectivo ?? 0));
                        if ($bestSellerSku->solicitar < ceil($necesidadBS)) {
                            $canAdd = min($remanenteBestSeller, (int)ceil($necesidadBS) - $bestSellerSku->solicitar);
                            $bestSellerSku->solicitar += $canAdd;
                            $bestSellerSku->rescate_best_seller = $canAdd;
                        }
                    }
                }
            }
        }

        if ($isPaginator) {
            $resultados->setCollection($items);
            return $resultados;
        }

        return $items;
    }

    private function processStockoutAdjustedRopReport($resultados, array $filtros)
    {
        $isPaginator = $resultados instanceof LengthAwarePaginator;
        $items = $isPaginator ? $resultados->getCollection() : collect($resultados);

        if ($items->isEmpty()) {
            return $resultados;
        }

        // Hidratación masiva de AO para evitar N+1
        $this->hydrateAutoOrderBulk($items, $filtros);

        $productIds = $items->pluck('id')->toArray();

        // 1. Fechas de los últimos 3 meses (M1, M2, M3)
        $now = now();
        $dateM1 = $now->copy()->subDays(30)->format('Y-m-d H:i:s');
        $dateM2 = $now->copy()->subDays(60)->format('Y-m-d H:i:s');
        $dateM3 = $now->copy()->subDays(90)->format('Y-m-d H:i:s');

        // 2. Consulta optimizada en bloque de ventas por mes para los productos actuales
        $salesByMonth = \Illuminate\Support\Facades\DB::table('order_details')
            ->join('orders', 'order_details.order_id', '=', 'orders.id')
            ->whereIn('order_details.product_id', $productIds)
            ->whereIn('orders.status', self::VALID_SALE_ORDER_STATUSES)
            ->whereRaw('COALESCE(orders.order_date, orders.created_at) >= ?', [$dateM3])
            ->select(
                'order_details.product_id',
                \Illuminate\Support\Facades\DB::raw('SUM(CASE WHEN COALESCE(orders.order_date, orders.created_at) >= "' . $dateM1 . '" THEN order_details.quantity ELSE 0 END) as v1'),
                \Illuminate\Support\Facades\DB::raw('SUM(CASE WHEN COALESCE(orders.order_date, orders.created_at) >= "' . $dateM2 . '" AND COALESCE(orders.order_date, orders.created_at) < "' . $dateM1 . '" THEN order_details.quantity ELSE 0 END) as v2'),
                \Illuminate\Support\Facades\DB::raw('SUM(CASE WHEN COALESCE(orders.order_date, orders.created_at) >= "' . $dateM3 . '" AND COALESCE(orders.order_date, orders.created_at) < "' . $dateM2 . '" THEN order_details.quantity ELSE 0 END) as v3'),
                \Illuminate\Support\Facades\DB::raw('MAX(COALESCE(orders.order_date, orders.created_at)) as last_sale_date')
            )
            ->groupBy('order_details.product_id')
            ->get()
            ->keyBy('product_id');

        // 3. Contabilizar días con presencia de stock (lotes vigentes creados antes del fin del mes o con stock)
        // Usamos una consulta agrupada eficiente sobre product_lots para estimar presencia de stock en M1, M2, M3
        $lotsData = \Illuminate\Support\Facades\DB::table('product_lots')
            ->whereIn('product_id', $productIds)
            ->select(
                'product_id',
                \Illuminate\Support\Facades\DB::raw('MIN(created_at) as first_lot_date'),
                \Illuminate\Support\Facades\DB::raw('MAX(created_at) as last_lot_date'),
                \Illuminate\Support\Facades\DB::raw('SUM(quantity) as current_lots_stock')
            )
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        // 4. Movimientos de inventario para cálculo en vivo de días de quiebre exactos en los últimos 90 días
        $inventoryMovements = \Illuminate\Support\Facades\DB::table('inventory_movements')
            ->whereIn('product_id', $productIds)
            ->where('movement_date', '>=', $dateM3)
            ->orderBy('product_id')
            ->orderBy('movement_date', 'asc')
            ->get()
            ->groupBy('product_id');

        // Primer movimiento histórico para evitar truncar indebidamente la edad del producto
        $firstMovementDates = \Illuminate\Support\Facades\DB::table('inventory_movements')
            ->whereIn('product_id', $productIds)
            ->select('product_id', \Illuminate\Support\Facades\DB::raw('MIN(movement_date) as first_date'))
            ->groupBy('product_id')
            ->pluck('first_date', 'product_id');

        $coverageDays = $this->extractCoverageDays($filtros['lapso_de_tiempo'] ?? '1 month');
        $leadTimeDays = 7;
        $bufferDays = 7;

        $items->transform(function ($item) use ($salesByMonth, $lotsData, $inventoryMovements, $firstMovementDates, $now, $dateM1, $dateM2, $dateM3, $coverageDays, $leadTimeDays, $bufferDays) {
            $isColombian = (bool)((int)($item->is_colombian_origin ?? 0) === 1);
            $effectiveLeadTime = $isColombian ? 14 : $leadTimeDays;

            $salesRow = $salesByMonth->get($item->id);
            $v1 = (float)($salesRow->v1 ?? 0);
            $v2 = (float)($salesRow->v2 ?? 0);
            $v3 = (float)($salesRow->v3 ?? 0);
            $lastSaleDate = ($salesRow && !empty($salesRow->last_sale_date)) ? \Carbon\Carbon::parse($salesRow->last_sale_date) : null;

            $lotRow = $lotsData->get($item->id);
            $currentStock = (float)($item->lote_quantity ?? $item->stock ?? 0);
            $autoOrder = (float)($item->totalQuantityInAutoOrder ?? 0);
            $stockEfectivo = $currentStock + $autoOrder;

            // Determinar la edad histórica real del producto considerando lotes, movimientos y created_at
            $firstLot = $lotRow ? \Carbon\Carbon::parse($lotRow->first_lot_date) : null;
            $firstMove = isset($firstMovementDates[$item->id]) ? \Carbon\Carbon::parse($firstMovementDates[$item->id]) : null;
            $createdAt = !empty($item->created_at) ? \Carbon\Carbon::parse($item->created_at) : null;

            $ageCandidates = array_filter([$createdAt, $firstLot, $firstMove]);
            $ageDays = !empty($ageCandidates) ? max(1, min(90, (int)collect($ageCandidates)->min()->diffInDays($now))) : 90;

            $ageM1 = min(30, $ageDays);
            $ageM2 = min(30, max(0, $ageDays - 30));
            $ageM3 = min(30, max(0, $ageDays - 60));

            $productMoves = $inventoryMovements->get($item->id);

            if ($productMoves && $productMoves->isNotEmpty()) {
                $intervals = [];
                $lastZeroDate = null;
                $cDateM1 = \Carbon\Carbon::parse($dateM1);
                $cDateM2 = \Carbon\Carbon::parse($dateM2);
                $cDateM3 = \Carbon\Carbon::parse($dateM3);

                $firstM = $productMoves->first();
                if ((float)$firstM->stock_before <= 0) {
                    $lastZeroDate = $cDateM3->copy();
                }

                foreach ($productMoves as $move) {
                    $moveDate = \Carbon\Carbon::parse($move->movement_date);

                    if ((float)$move->stock_after <= 0 && $lastZeroDate === null) {
                        $lastZeroDate = $moveDate->copy();
                    } elseif ((float)$move->stock_after > 0 && $lastZeroDate !== null) {
                        $intervals[] = [$lastZeroDate, $moveDate->copy()];
                        $lastZeroDate = null;
                    }
                }

                // Si al final del periodo sigue en 0 o actualmente no tiene stock físico
                if ($lastZeroDate !== null || $currentStock <= 0) {
                    $zeroStart = $lastZeroDate ?? $cDateM3->copy();
                    $intervals[] = [$zeroStart, $now->copy()];
                }

                $calcOverlapHours = function ($startWindow, $endWindow) use ($intervals) {
                    $totalHours = 0;
                    foreach ($intervals as [$iStart, $iEnd]) {
                        $overlapStart = $iStart->greaterThan($startWindow) ? $iStart : $startWindow;
                        $overlapEnd   = $iEnd->lessThan($endWindow) ? $iEnd : $endWindow;

                        if ($overlapStart->lessThan($overlapEnd)) {
                            $totalHours += $overlapStart->diffInHours($overlapEnd);
                        }
                    }
                    return $totalHours;
                };

                $hM3 = $calcOverlapHours($cDateM3, $cDateM2);
                $hM2 = $calcOverlapHours($cDateM2, $cDateM1);
                $hM1 = $calcOverlapHours($cDateM1, $now);

                $qM3 = min($ageM3, (int)round($hM3 / 24));
                $qM2 = min($ageM2, (int)round($hM2 / 24));
                $qM1 = min($ageM1, (int)round($hM1 / 24));
                $diasQuiebre90d = min($ageDays, $qM1 + $qM2 + $qM3);

                $d1 = max(0, 30 - $qM1);
                $d2 = max(0, 30 - $qM2);
                $d3 = max(0, 30 - $qM3);
            } else {
                // Sin movimientos registrados en la ventana de 90 días
                if ($currentStock <= 0) {
                    if ($lastSaleDate) {
                        $daysSinceSale = (int)$lastSaleDate->diffInDays($now);
                        $diasQuiebre90d = min($ageDays, $daysSinceSale);
                    } else {
                        $diasQuiebre90d = $ageDays;
                    }
                    $qM1 = min($ageM1, $diasQuiebre90d);
                    $qM2 = min($ageM2, max(0, $diasQuiebre90d - 30));
                    $qM3 = min($ageM3, max(0, $diasQuiebre90d - 60));
                    $d1 = max(0, 30 - $qM1);
                    $d2 = max(0, 30 - $qM2);
                    $d3 = max(0, 30 - $qM3);
                } else {
                    $diasQuiebre90d = 0;
                    $d1 = $ageM1;
                    $d2 = $ageM2;
                    $d3 = $ageM3;
                }
            }

            // Si hubo ventas en el mes, por definición física tuvo stock al menos los días de esas ventas
            if ($v1 > 0 && $d1 == 0) {
                $d1 = max(1, min(30, (int)ceil($v1)));
            }
            if ($v2 > 0 && $d2 == 0) {
                $d2 = max(1, min(30, (int)ceil($v2)));
            }
            if ($v3 > 0 && $d3 == 0) {
                $d3 = max(1, min(30, (int)ceil($v3)));
            }

            $totalVentas90d = $v1 + $v2 + $v3;
            $totalDiasStock90d = $d1 + $d2 + $d3;

            // Regla 4: Protocolo de "Lote de Prueba / Reintroducción"
            // Si el producto estuvo prácticamente sin stock en todo el trimestre (días stock <= 3 o quiebre >= 85d) y ventas mínimas (<= 2)
            $esLotePrueba = ($totalDiasStock90d <= 3 || $diasQuiebre90d >= 85) && ($totalVentas90d <= 2) && ($totalVentas90d > 0);
            $esQuiebreExtremo = ($totalVentas90d <= 0) && ($totalDiasStock90d <= 0 || $diasQuiebre90d >= 60);

            // Reglas 1 y 2: Sanación de Demanda por Quiebre Crónico en M1 con degradación temporal y muestra mínima
            if ($d1 < 5 && ($v2 + $v3) > 0) {
                // Filtro de muestra mínima histórica (Días de stock en M2 y M3)
                $diasStockHistorico = $d2 + $d3;

                // VDR calculada para M2 y M3 con corte de muestra mínima de 3 días
                $vdr2 = $d2 >= 3 ? ($v2 / $d2) : ($v2 / 30);
                $vdr3 = $d3 >= 3 ? ($v3 / $d3) : ($v3 / 30);

                // Regla 1: Si la muestra histórica total es insuficiente (< 5 días), no permitir extrapolación agresiva
                if ($diasStockHistorico < 5) {
                    $vdrSanada = ($v2 + $v3) / max(30, $diasStockHistorico * 6);
                } else {
                    // Regla 2: Ponderación por Degradación Temporal (Time Decay: M2 70%, M3 30%)
                    $pesoM2 = $d2 > 0 ? (0.70 * ($d2 / 30)) : 0;
                    $pesoM3 = $d3 > 0 ? (0.30 * ($d3 / 30)) : 0;
                    $totalPesoHist = $pesoM2 + $pesoM3;
                    if ($totalPesoHist > 0) {
                        $vdrSanada = (($pesoM2 * $vdr2) + ($pesoM3 * $vdr3)) / $totalPesoHist;
                    } else {
                        $vdrSanada = ($v2 + $v3) / 60;
                    }
                }

                $demandaMensualAjustada = $vdrSanada * 30;

                // Regla 3: Límite de Multiplicador de Sanación (Sanitization Cap / Safety Guard)
                $maxDemandaMultiplicador = max(1.0, $totalVentas90d * 2.5);
                $demandaMensualAjustada = min($demandaMensualAjustada, $maxDemandaMultiplicador);

                // Techo antiespeculativo basado en la tasa máxima histórica observada
                $maxHistVdr = max($v2 / max(1, $d2), $v3 / max(1, $d3), ((float)($item->sales_average ?? 0)) / 30, 0.033);
                $capLimit = max(1.0, min($maxDemandaMultiplicador, $maxHistVdr * 30 * 1.5));
                $demandaMensualAjustada = min($demandaMensualAjustada, $capLimit);
            } else {
                // Venta Diaria Real (VDR) estándar con corte de mínimo 3 días
                $vdr1 = $d1 >= 3 ? ($v1 / $d1) : ($v1 / 30);
                $vdr2 = $d2 >= 3 ? ($v2 / $d2) : ($v2 / 30);
                $vdr3 = $d3 >= 3 ? ($v3 / $d3) : ($v3 / 30);

                // Normalización a mes completo (30 días)
                $demandaAjustada1 = $vdr1 * 30;
                $demandaAjustada2 = $vdr2 * 30;
                $demandaAjustada3 = $vdr3 * 30;

                // Techo antiespeculativo sobre la demanda mensual ajustada
                $maxVdr = max($vdr1, $vdr2, $vdr3, ((float)($item->sales_average ?? 0)) / 30, 0.033);
                $capLimit = max(1.0, $maxVdr * 30 * 1.5);

                $cap1 = min($demandaAjustada1, $capLimit);
                $cap2 = min($demandaAjustada2, $capLimit);
                $cap3 = min($demandaAjustada3, $capLimit);

                // Ponderación dinámica bayesiana estándar (M1 = 50%, M2 = 30%, M3 = 20%)
                $rawW1 = 0.50 * ($d1 / 30);
                $rawW2 = 0.30 * ($d2 / 30);
                $rawW3 = 0.20 * ($d3 / 30);
                $totalRawWeight = $rawW1 + $rawW2 + $rawW3;

                if ($totalRawWeight > 0) {
                    $w1 = $rawW1 / $totalRawWeight;
                    $w2 = $rawW2 / $totalRawWeight;
                    $w3 = $rawW3 / $totalRawWeight;
                } else {
                    $w1 = 0.50;
                    $w2 = 0.30;
                    $w3 = 0.20;
                }

                $demandaMensualAjustada = ($w1 * $cap1) + ($w2 * $cap2) + ($w3 * $cap3);

                // Regla 3: Límite de multiplicador de seguridad
                if ($totalVentas90d > 0) {
                    $maxDemandaMultiplicador = max(1.0, $totalVentas90d * 2.5);
                    $demandaMensualAjustada = min($demandaMensualAjustada, $maxDemandaMultiplicador);
                }
            }

            if ($esQuiebreExtremo) {
                // Protocolo de Rescate por Quiebre Extremo (>60d/90d sin stock ni ventas)
                $demandaMensualAjustada = 0.0;
                $vpd = 0.0;
                $rop = 0.0;
                $stockObjetivo = 0.0;
                $item->is_quiebre_extremo_sin_historial = true;
                $item->is_lote_prueba = false;
            } elseif ($esLotePrueba) {
                // Protocolo de Lote de Prueba / Reintroducción (Muestra mínima <= 3 días en 90d y ventas <= 2)
                $demandaMensualAjustada = min(1.0, max(0.5, $totalVentas90d / 3));
                $vpd = $demandaMensualAjustada / 30;
                $rop = 1.0;
                $stockObjetivo = 1.0;
                $item->is_quiebre_extremo_sin_historial = false;
                $item->is_lote_prueba = true;
            } else {
                $item->is_quiebre_extremo_sin_historial = false;
                $item->is_lote_prueba = false;
                // Si no hay ventas en los 3 meses pero sí tuvo stock:
                if ($demandaMensualAjustada <= 0) {
                    $demandaMensualAjustada = (float)(($item->sales_average_weighted ?? 0) > 0 ? $item->sales_average_weighted : ($item->sales_average ?? 0));
                }

                $vpd = $demandaMensualAjustada / 30;
                $rop = $vpd * ($effectiveLeadTime + $bufferDays);
                
                // Regla del ROP Mínimo = 1.0 (Lote mínimo) solo para demandas mensuales >= 1.0
                if ($demandaMensualAjustada >= 1.0) {
                    $rop = max(1.0, $rop);
                }

                $stockObjetivo = $vpd * $coverageDays;
            }

            $item->dias_quiebre = $diasQuiebre90d;
            $item->promedio_calculado = round($demandaMensualAjustada, 2);
            $item->demanda_ponderada = round($stockObjetivo, 2);

            $item->ventas_30d = $v1;
            $item->ventas_m2 = $v2;
            $item->ventas_m3 = $v3;
            $item->dias_con_stock_m1 = $d1;
            $item->dias_con_stock_m2 = $d2;
            $item->dias_con_stock_m3 = $d3;
            $item->peso_m1 = isset($w1) ? round($w1 * 100, 1) : 0;
            $item->peso_m2 = isset($w2) ? round($w2 * 100, 1) : 0;
            $item->peso_m3 = isset($w3) ? round($w3 * 100, 1) : 0;
            $item->is_quiebre_cronico_sanado = (!$esQuiebreExtremo && !$esLotePrueba && $d1 < 5 && ($v2 + $v3) > 0);
            $item->vdr_sanada = round($vpd, 3);
            $item->vdr_sanada_individual = round($vpd, 3);
            $item->demanda_sanada_individual = round($demandaMensualAjustada, 2);
            $item->rop_calculado_individual = round($rop, 2);
            $item->lead_time_days = $effectiveLeadTime;
            $item->buffer_days = $bufferDays;
            $item->stock_fisico = $currentStock;
            $item->stock_transito = $autoOrder;

            if ($esQuiebreExtremo) {
                $item->solicitar = $stockEfectivo <= 0 ? 1 : 0;
                $item->motivo_sugerido = 'Lote Mínimo de Exposición / Rescate de Catálogo';
            } elseif ($esLotePrueba) {
                $item->solicitar = $stockEfectivo <= 0 ? 1 : 0;
                $item->motivo_sugerido = 'Lote de Prueba / Reintroducción Controlada';
            } elseif ($stockEfectivo <= $rop) {
                $sugerido = $stockObjetivo - $stockEfectivo;
                $item->solicitar = $sugerido > 0 ? ceil($sugerido) : 0;
            } else {
                $exceso = $stockObjetivo - $stockEfectivo;
                $item->solicitar = $exceso < 0 ? floor($exceso) : 0;
            }

            $this->hydrateProductFlags($item);

            return $item;
        });

        if ($isPaginator) {
            $resultados->setCollection($items);
            return $resultados;
        }

        return $items;
    }

    /**
     * Procesa el reporte PONDERADO (Óptimo ROP con Lead Time 7 días y Cobertura Dinámica)
     */
    private function processWeightedReport($resultados, array $filtros)
    {
        $isPaginator = $resultados instanceof LengthAwarePaginator;
        $items = $isPaginator ? $resultados->getCollection() : collect($resultados);

        if ($items->isEmpty()) {
            return $resultados;
        }

        // Hidratación masiva de AO para evitar N+1
        $this->hydrateAutoOrderBulk($items, $filtros);

        // Determinar días de cobertura del filtro lapso_de_tiempo (default: 30 días)
        $coverageDays = $this->extractCoverageDays($filtros['lapso_de_tiempo'] ?? '1 month');
        $leadTimeDays = 7;
        $bufferDays = 7; // Colchón de seguridad (Stock de Seguridad)

        $items->transform(function ($item) use ($coverageDays, $leadTimeDays, $bufferDays) {
            $isColombian = (bool)((int)($item->is_colombian_origin ?? 0) === 1);
            $effectiveLeadTime = $isColombian ? 14 : $leadTimeDays; // 14 días para importados de Colombia, 7 para locales

            $monthlyWeighted = (float)(($item->sales_average_weighted ?? 0) > 0 ? $item->sales_average_weighted : ($item->sales_average ?? 0));
            $vpd = $monthlyWeighted / 30; // Venta Promedio Diaria
            $stockActual = (float)($item->lote_quantity ?? $item->stock ?? 0);
            $autoOrder = (float)($item->totalQuantityInAutoOrder ?? 0);
            $stockEfectivo = $stockActual + $autoOrder;

            $rop = $vpd * ($effectiveLeadTime + $bufferDays); // ROP: 21 días (Colombia) / 14 días (Nacional)
            $stockObjetivo = $vpd * $coverageDays; // Stock Objetivo según días de cobertura

            // Demanda asignada para la vista y valor mostrado en columna PROM.
            $item->promedio_calculado = round($monthlyWeighted, 2);
            $item->demanda_ponderada = round($stockObjetivo, 2);

            // Condición de compra: Solo sugerir si el stock actual + pedidos activos está en o por debajo del ROP
            if ($stockEfectivo <= $rop) {
                $sugerido = $stockObjetivo - $stockEfectivo;
                $item->solicitar = $sugerido > 0 ? ceil($sugerido) : 0;
            } else {
                // Si el stock excede el ROP, sugerido es 0 (o negativo para la pestaña de exceso)
                $exceso = $stockObjetivo - $stockEfectivo;
                $item->solicitar = $exceso < 0 ? floor($exceso) : 0;
            }

            // Feature 2 y 3: hidratar flags de calidad del dato
            $this->hydrateProductFlags($item);

            return $item;
        });

        if ($isPaginator) {
            $resultados->setCollection($items);
            return $resultados;
        }

        return $items;
    }

    /**
     * Extrae el número de días de cobertura según el lapso de tiempo seleccionado.
     */
    private function extractCoverageDays(string $lapso): int
    {
        return match ($lapso) {
            '7 days' => 7,
            '15 days' => 15,
            '1 month' => 30,
            '2 month', '2 months' => 60,
            '3 month', '3 months' => 90,
            '6 month', '6 months' => 180,
            '1 year', '12 month' => 365,
            default => 30,
        };
    }

    /**
     * Obtiene TODO el reporte de productos a reponer clasificados por tipo de análisis.
     * Diseñado para carga masiva inicial y paginación en el cliente.
     */
    public function getReplenishReportAll(array $filtros): array
    {
        $filtros = $this->prepareDateFilters($filtros);
        $conDescuento = filter_var($filtros['con_descuento'] ?? false, FILTER_VALIDATE_BOOLEAN) ? "true" : "false";

        // 1. Obtener IDs base (fallas)
        $allIds = $this->getFilteredIds($filtros, false);
        if (empty($allIds)) {
            return [
                'increased' => [],
                'decreased' => [],
                'stable'    => [],
                'no_supplier' => [],
                'total'     => 0,
                'totalFallasBrutas' => 0
            ];
        }

        // 2. Hidratar productos
        $filtrosHidratacion = $filtros;
        $filtrosHidratacion['ids_in'] = $allIds;
        $tipoFiltracion = $filtros['tipo_filtracion'] ?? 'average';
        
        if ($tipoFiltracion === 'sales') {
            $productos = $this->productRepository->filtrarIndividualProductForAssistantReportTypeSalesWithoutPaginate($filtrosHidratacion);
        } else {
            $productos = $this->productRepository->filtrarIndividualProductForAssistantReportTypeAveragesWithoutPaginate($filtrosHidratacion);
        }

        $productos = new \Illuminate\Database\Eloquent\Collection($productos);
        
        // El repositorio ya tiene 'solicitar' calculado en el SELECT base.
        // Como para el repositorio (fallas) 'solicitar' es positivo y el servicio de proveedores espera negativo para reponer, lo invertimos una vez.
        $productos->each(function($p) {
            $p->solicitar = -(float)($p->solicitar ?? 0);
        });

        $itemsReponer = $this->productSupplierRepository->getSupplierToReplenishTheProducts($productos, $conDescuento);
        $itemsReponer = $this->productSupplierRepository->checkTolerance($itemsReponer, $conDescuento);
        $itemsReponer = $this->consolidateReplenishCollection($itemsReponer, $filtros);

        // 4. Clasificar y ordenar
        $coleccion = collect($itemsReponer);
        
        // Antes de clasificar, invertimos de nuevo para el frontend: faltante => positivo
        $coleccion->each(function($item) {
            $item['product']->solicitar = -$item['product']->solicitar;
            // Redondear lógicamente: mantener el piso/techo según el signo original (que ahora es positivo)
            $item['product']->solicitar = $item['product']->solicitar > 0 ? ceil($item['product']->solicitar) : floor($item['product']->solicitar);
            
            // Regla de alza: si es incremento de precio, sugerir solo 1 unidad
            if (($item['increase'] ?? null) === true && $item['product']->solicitar > 0) {
                $item['product']->solicitar = 1;
            }
            
            // Sincronizar campo raíz
            $item['solicitar'] = $item['product']->solicitar;
        });

        $increased = $coleccion->filter(fn($i) => ($i['increase'] ?? null) === true);
        $decreased = $coleccion->filter(fn($i) => ($i['increase'] ?? null) === false);
        $stable    = $coleccion->filter(fn($i) => ($i['increase'] ?? null) === null);

        // Identificar productos sin proveedor
        $idsConProveedor = $coleccion->pluck('product.id')->unique()->toArray();
        $idsSinProveedor = array_diff($allIds, $idsConProveedor);
        
        $productosSinProveedor = [];
        if (!empty($idsSinProveedor)) {
             $filtrosSinProveedor = $filtros;
             $filtrosSinProveedor['ids_in'] = array_values($idsSinProveedor);
             if ($tipoFiltracion === 'sales') {
                 $productosSinProveedor = $this->productRepository->filtrarIndividualProductForAssistantReportTypeSalesWithoutPaginate($filtrosSinProveedor);
             } else {
                 $productosSinProveedor = $this->productRepository->filtrarIndividualProductForAssistantReportTypeAveragesWithoutPaginate($filtrosSinProveedor);
             }
             
             // Invertir el signo para el frontend (ya que el repo lo devuelve positivo para falta)
             // No necesitamos procesarlos más porque el usuario ya vio estos números en la vista anterior
        }

        return [
            'increased' => $this->orderByDiscountCollection($increased, $conDescuento)->values()->all(),
            'decreased' => $this->orderByDiscountCollection($decreased, $conDescuento)->values()->all(),
            'stable'    => $this->orderByDiscountCollection($stable, $conDescuento)->values()->all(),
            'no_supplier' => $productosSinProveedor,
            'total'     => $coleccion->count(),
            'totalFallasBrutas' => count($allIds)
        ];
    }

    /**
     * Obtiene el reporte de productos a reponer (con proveedores) de forma paginada y filtrada por tipo.
     */
    public function getReplenishReportPaginated(array $filtros)
    {
        $filtros = $this->prepareDateFilters($filtros);
        $tipoAnalisis = $filtros['tipo_analisis'] ?? 'all'; // increased, decreased, stable, all
        $page = (int) ($filtros['page'] ?? 1);
        $perPage = (int) ($filtros['itemsPerPage'] ?? 20);
        if ($perPage <= 0) $perPage = 999999;
        $conDescuento = filter_var($filtros['con_descuento'] ?? false, FILTER_VALIDATE_BOOLEAN) ? "true" : "false";

        // Reutilizamos la lógica de filtrado inicial
        $allIds = $this->getFilteredIds($filtros, false);
        
        if (empty($allIds)) {
            return new LengthAwarePaginator([], 0, $perPage, $page);
        }

        $filtrosHidratacion = $filtros;
        $filtrosHidratacion['ids_in'] = $allIds;
        
        $tipoFiltracion = $filtros['tipo_filtracion'] ?? 'average';
        if ($tipoFiltracion === 'sales') {
            $productos = $this->productRepository->filtrarIndividualProductForAssistantReportTypeSalesWithoutPaginate($filtrosHidratacion);
        } else {
            $productos = $this->productRepository->filtrarIndividualProductForAssistantReportTypeAveragesWithoutPaginate($filtrosHidratacion);
        }

        $productos = new \Illuminate\Database\Eloquent\Collection($productos);
        $itemsReponer = $this->productSupplierRepository->getSupplierToReplenishTheProducts($productos, $conDescuento);
        $itemsReponer = $this->productSupplierRepository->checkTolerance($itemsReponer, $conDescuento);

        // Consolidar productos unificados para reponer
        $itemsReponer = $this->consolidateReplenishCollection($itemsReponer, $filtros);

        $coleccionFinal = collect($itemsReponer);

        if ($tipoAnalisis !== 'all') {
            $coleccionFinal = $coleccionFinal->filter(function ($item) use ($tipoAnalisis) {
                $increase = $item['increase'] ?? null;
                if ($tipoAnalisis === 'increased') return $increase === true;
                if ($tipoAnalisis === 'decreased') return $increase === false;
                if ($tipoAnalisis === 'stable') return $increase === null;
                return true;
            });
        }

        $itemsOrdenados = $this->orderByDiscountCollection($coleccionFinal, $conDescuento);

        $total = $itemsOrdenados->count();
        $offset = ($page - 1) * $perPage;
        $itemsPagina = $itemsOrdenados->slice($offset, $perPage)->values();

        return new LengthAwarePaginator($itemsPagina, $total, $perPage, $page, [
            'path' => request()->url(),
            'query' => request()->query(),
        ]);
    }

    /**
     * Feature 2: Detecta productos nuevos sin historial de ventas.
     * Feature 3: Detecta si el sales_average está desactualizado (> 48h).
     * Se aplica después de calcular solicitar en cada producto.
     */
    private function hydrateProductFlags($item): void
    {
        // Feature 3: sales_average obsoleto (más de 48 horas sin recalcular por el cron nocturno)
        $updatedAt = isset($item->sales_average_updated_at) && $item->sales_average_updated_at
            ? \Carbon\Carbon::parse($item->sales_average_updated_at)
            : null;
        $item->is_stale_average = !$updatedAt || $updatedAt->lt(now()->subHours(48));

        // Feature 2: producto nuevo sin historial de ventas
        // Condición: sales_average == 0, stock == 0 y fue creado hace menos de 90 días
        $sinPromedio = (float)($item->sales_average ?? 0) == 0;
        $sinStock    = (float)($item->lote_quantity ?? 0) == 0;
        $esNuevo     = isset($item->created_at) && $item->created_at
            && \Carbon\Carbon::parse($item->created_at)->gt(now()->subDays(90));

        $item->is_new_without_history = $sinPromedio && $esNuevo;

        // Si el producto es nuevo sin historial y no tiene stock, forzar solicitar = 1
        // para que aparezca como falla y el farmacéutico lo revise
        if ($item->is_new_without_history && $sinStock && (float)($item->solicitar ?? 0) <= 0) {
            $item->solicitar = 1;
        }
    }

    /**
     * Hidrata masivamente las cantidades en Auto Order (AO) para evitar N+1 queries.
     */
    private function hydrateAutoOrderBulk($products, array $filtros = []): void
    {
        $items = ($products instanceof LengthAwarePaginator) ? $products->getCollection() : collect($products);
        if ($items->isEmpty()) return;

        $productIds = $items->pluck('id')->toArray();

        // Una sola consulta SQL para obtener todos los totales de AO
        $query = \Illuminate\Support\Facades\DB::table('auto_order_details')
            ->join('auto_orders', 'auto_orders.id', '=', 'auto_order_details.order_id')
            ->join('product_suppliers', 'auto_order_details.product_suppliers_id', '=', 'product_suppliers.id')
            ->select('product_suppliers.product_id', \Illuminate\Support\Facades\DB::raw('SUM(auto_order_details.quantity) as total'))
            ->whereIn('product_suppliers.product_id', $productIds)
            ->whereIn('auto_orders.status', [0, 1]) // PENDING, SENT (No Completados/Recibidos)
            ->where('auto_order_details.status', 0)
            ->whereNull('auto_orders.deleted_at')
            ->whereNull('auto_order_details.deleted_at');

        if (!empty($filtros['supplier_id'])) {
            $query->where('auto_orders.supplier_id', $filtros['supplier_id']);
        }

        $aoData = $query->groupBy('product_suppliers.product_id')
            ->get()
            ->keyBy('product_id');

        $items->each(function($p) use ($aoData) {
            $p->totalQuantityInAutoOrder = (float) ($aoData->get($p->id)->total ?? 0);
        });
    }

    private function orderByDiscountCollection($listaProductos, $conDescuento): Collection
    {
        $useDiscount = $conDescuento === "true";

        return $listaProductos->sortByDesc(function ($item) use ($useDiscount) {
            $producto = $item['product'] ?? null;
            $oferta = $item['productSupplier'] ?? null;
            
            if (!$producto || !$oferta) return -9999;

            $precioBase = (float) ($producto->unit_cost ?? 0);
            
            // Usar unit_cost_usd o unit_cost_usd_with_discount según preferencia
            $precioOferta = (float) ($useDiscount 
                ? ($oferta->unit_cost_usd_with_discount ?? $oferta->unit_cost_usd ?? 0)
                : ($oferta->unit_cost_usd ?? 0));
            
            if ($precioBase <= 0) return -9999;
            return (($precioBase - $precioOferta) / $precioBase) * 100;
        });
    }

    private function consolidateCollection($products, array $filtros)
    {
        $items = ($products instanceof LengthAwarePaginator) ? $products->getCollection() : collect($products);
        if ($items->isEmpty()) return $products;

        $tipo = $filtros['tipo_filtracion'] ?? 'average';
        $conDescuentoStr = filter_var($filtros['con_descuento'] ?? true, FILTER_VALIDATE_BOOLEAN) ? "true" : "false";

        // Obtener todos los group_ids para carga masiva
        $groupIds = $items->filter(fn($p) => $p->is_unified_group && !empty($p->group_id))
            ->pluck('group_id')
            ->unique()
            ->toArray();

        if (empty($groupIds)) {
            return $products;
        }

        // 1. Obtener todos los productos de estos grupos en una sola query
        $allGroupProducts = \App\Models\Product::whereIn('group_id', $groupIds)
            ->where('is_scarce', false)
            ->where('is_unified_group', true)
            ->get()
            ->groupBy('group_id');

        // 2. Sumar stock en lote
        $stocks = \Illuminate\Support\Facades\DB::table('product_lots')
            ->join('products', 'products.id', '=', 'product_lots.product_id')
            ->select('products.group_id', \Illuminate\Support\Facades\DB::raw('SUM(product_lots.quantity) as total_quantity'))
            ->whereIn('products.group_id', $groupIds)
            ->where('products.is_unified_group', 1)
            ->whereNull('products.deleted_at')
            ->where('products.is_pending_approval', false)
            ->where('products.is_scarce', 0)
            ->where(function($q) {
                $q->where('product_lots.expiration_date', '>=', now()->toDateString())
                  ->orWhereNull('product_lots.expiration_date');
            })
            ->groupBy('products.group_id')
            ->pluck('total_quantity', 'group_id');

        // 3. Sumar ventas en lote
        $sales = \Illuminate\Support\Facades\DB::table('order_details')
            ->join('orders', 'orders.id', '=', 'order_details.order_id')
            ->join('products', 'products.id', '=', 'order_details.product_id')
            ->select('products.group_id', \Illuminate\Support\Facades\DB::raw('SUM(order_details.quantity) as total_quantity'))
            ->whereIn('products.group_id', $groupIds)
            ->where('products.is_unified_group', 1)
            ->whereNull('products.deleted_at')
            ->where('products.is_pending_approval', false)
            ->where('products.is_scarce', 0)
            ->whereIn('orders.status', self::VALID_SALE_ORDER_STATUSES)
            ->whereRaw('COALESCE(orders.order_date, orders.created_at) BETWEEN ? AND ?', [$filtros['previousDate'], $filtros['dateToday']])
            ->groupBy('products.group_id')
            ->pluck('total_quantity', 'group_id');

        // 4. Sumar Auto Order (AO) en lote
        $totalAOQuery = \Illuminate\Support\Facades\DB::table('auto_order_details')
            ->join('auto_orders', 'auto_orders.id', '=', 'auto_order_details.order_id')
            ->join('product_suppliers', 'auto_order_details.product_suppliers_id', '=', 'product_suppliers.id')
            ->join('products', 'products.id', '=', 'product_suppliers.product_id')
            ->select('products.group_id', \Illuminate\Support\Facades\DB::raw('SUM(auto_order_details.quantity) as total_quantity'))
            ->whereIn('products.group_id', $groupIds)
            ->where('products.is_unified_group', 1)
            ->whereNull('products.deleted_at')
            ->where('products.is_pending_approval', false)
            ->where('products.is_scarce', 0)
            ->whereIn('auto_orders.status', [0, 1])
            ->where('auto_order_details.status', 0)
            ->whereNull('auto_orders.deleted_at')
            ->whereNull('auto_order_details.deleted_at');

        if (!empty($filtros['supplier_id'])) {
            $totalAOQuery->where('auto_orders.supplier_id', $filtros['supplier_id']);
        }

        $autoOrders = $totalAOQuery->groupBy('products.group_id')
            ->pluck('total_quantity', 'group_id');

        // 5. Concatenar laboratorios en lote
        $labs = \Illuminate\Support\Facades\DB::table('products')
            ->join('laboratories', 'laboratories.id', '=', 'products.laboratory_id')
            ->select('products.group_id', 'laboratories.name')
            ->whereIn('products.group_id', $groupIds)
            ->where('products.is_unified_group', 1)
            ->whereNull('products.deleted_at')
            ->where('products.is_pending_approval', false)
            ->where('products.is_scarce', 0)
            ->get()
            ->groupBy('group_id')
            ->map(function($items) {
                return implode(' / ', $items->pluck('name')->unique()->filter()->toArray());
            });

        // 6. Obtener ofertas en lote para todos los productos de todos los grupos
        $allProductsAcrossGroups = new \Illuminate\Database\Eloquent\Collection();
        foreach ($allGroupProducts as $gId => $productsInGroup) {
            foreach ($productsInGroup as $pr) {
                $allProductsAcrossGroups->push($pr);
            }
        }

        $allSuppliersData = $this->productSupplierRepository->getSupplierToReplenishTheProducts($allProductsAcrossGroups, $conDescuentoStr);
        $allSuppliersData = $this->productSupplierRepository->checkTolerance($allSuppliersData, $conDescuentoStr);

        $bestSupplierByGroupId = [];
        foreach ($allProductsAcrossGroups as $index => $pr) {
            $supplierData = $allSuppliersData[$index] ?? null;
            if ($supplierData && isset($supplierData['supplier'])) {
                $price = $supplierData['precio_final_supplier'] ?? 0;
                $gId = $pr->group_id;
                if ($price > 0) {
                    if (!isset($bestSupplierByGroupId[$gId]) || $price < $bestSupplierByGroupId[$gId]['precio_final_supplier']) {
                        $bestSupplierByGroupId[$gId] = $supplierData;
                    }
                }
            }
        }

        // Asignar los datos consolidados a cada producto unificado
        $items->each(function ($p) use ($filtros, $tipo, $allGroupProducts, $stocks, $sales, $autoOrders, $labs, $bestSupplierByGroupId) {
            if ($p->is_unified_group && $p->group_id) {
                $groupProducts = $allGroupProducts->get($p->group_id);
                if (!$groupProducts || $groupProducts->isEmpty()) return;

                $totalStock = (float)($stocks->get($p->group_id) ?? 0);
                $totalSales = (float)($sales->get($p->group_id) ?? 0);
                $totalAO = (float)($autoOrders->get($p->group_id) ?? 0);

                $sumSalesAverage = $groupProducts->sum('sales_average');
                $lapso = $filtros['lapso_de_tiempo'] ?? "1 month";
                $totalPromedio = match($lapso) {
                    "7 days"  => $sumSalesAverage / 4,
                    "15 days" => $sumSalesAverage / 2,
                    "1 month" => $sumSalesAverage,
                    "3 month" => $sumSalesAverage * 3,
                    "6 month" => $sumSalesAverage * 6,
                    "1 year"  => $sumSalesAverage * 12,
                    default    => $sumSalesAverage,
                };

                // Calcular solicitar y demanda ponderada
                if ($tipo === 'sales') {
                    $p->demanda_ponderada = $totalSales;
                    $resultado = $totalSales - $totalStock - $totalAO;
                } elseif ($tipo === 'combinado') {
                    $p->demanda_ponderada = ($totalSales > 0 && $totalPromedio > 0)
                        ? ($totalSales + $totalPromedio) / 2
                        : ($totalSales > 0 ? $totalSales : $totalPromedio);
                    $resultado = $p->demanda_ponderada - $totalStock - $totalAO;
                } elseif ($tipo === 'weighted' || $tipo === 'stockout_adjusted_rop' || $tipo === 'stockout_adjusted_rop_plus' || $tipo === 'stockout_adjusted_rop_hiperplus') {
                    $sumWeighted = $groupProducts->sum(function($gp) {
                        return (float)(($gp->sales_average_weighted ?? 0) > 0 ? $gp->sales_average_weighted : ($gp->sales_average ?? 0));
                    });
                    $vpdGroup = $sumWeighted / 30;
                    $coverageDays = $this->extractCoverageDays($lapso);
                    $effectiveLeadTime = ((int)($p->is_colombian_origin ?? 0) === 1) ? 14 : 7;
                    $ropGroup = $vpdGroup * ($effectiveLeadTime + 7);
                    $stockObjetivoGroup = $vpdGroup * $coverageDays;
                    $stockEfectivoGroup = $totalStock + $totalAO;

                    $p->demanda_ponderada = round($stockObjetivoGroup, 2);
                    $totalPromedio = round($sumWeighted, 2);

                    if ($stockEfectivoGroup <= $ropGroup) {
                        $sug = $stockObjetivoGroup - $stockEfectivoGroup;
                        $resultado = $sug > 0 ? ceil($sug) : 0;
                    } else {
                        $exc = $stockObjetivoGroup - $stockEfectivoGroup;
                        $resultado = $exc < 0 ? floor($exc) : 0;
                    }
                } else {
                    $p->demanda_ponderada = $totalPromedio;
                    $resultado = $totalPromedio - $totalStock - $totalAO;
                }

                $p->lote_quantity = $totalStock;
                $p->total_sold_completed = $totalSales;
                $p->promedio_calculado = $totalPromedio;
                $p->totalQuantityInAutoOrder = $totalAO;
                $p->solicitar = $resultado > 0 ? ceil($resultado) : floor($resultado);

                // Asignar laboratorios concatenados
                $concatenatedLabNames = $labs->get($p->group_id) ?: 'S/L';
                $labModel = new \App\Models\Laboratory();
                $labModel->name = $concatenatedLabNames;
                $p->setRelation('laboratory', $labModel);

                // Asignar mejor proveedor
                $bestOption = $bestSupplierByGroupId[$p->group_id] ?? null;
                if ($bestOption) {
                    $bestSupplier = $bestOption['supplier'];
                    if ($bestSupplier) {
                        $bestSupplier = clone $bestSupplier;
                    }
                    if ($bestSupplier && isset($bestOption['productSupplier'])) {
                        $bestSupplier->setAttribute('product_suppliers_id', $bestOption['productSupplier']->id ?? null);
                        $bestSupplier->setAttribute('unit_cost_usd_with_discount', $bestOption['productSupplier']->unit_cost_usd_with_discount ?? 0);
                    }
                    $p->setAttribute('cheapest_barcode', $bestOption['productSupplier']->barcode_match ?? $p->cheapest_barcode);
                    $p->setAttribute('cheapest_unit_cost', $bestOption['precio_final_supplier'] ?? 0);
                    $p->setAttribute('best_supplier', $bestSupplier);
                    $p->setAttribute('best_supplier_price', $bestOption['precio_final_supplier'] ?? 0);
                    $p->setAttribute('best_supplier_percentage', $bestOption['percentageIncrease'] ?? 0);
                } else {
                    $p->setAttribute('best_supplier', null);
                    $p->setAttribute('best_supplier_price', 0);
                    $p->setAttribute('best_supplier_percentage', 0);
                }
            }
        });

        return $products;
    }

    private function consolidateReplenishCollection(array $itemsReponer, array $filtros)
    {
        $conDescuento = filter_var($filtros['con_descuento'] ?? false, FILTER_VALIDATE_BOOLEAN) ? "true" : "false";
        $tipo = $filtros['tipo_filtracion'] ?? 'average';

        $items = collect($itemsReponer);
        if ($items->isEmpty()) return $itemsReponer;

        $groupIds = $items->map(fn($item) => $item['product'] ?? null)
            ->filter(fn($p) => $p && $p->is_unified_group && !empty($p->group_id))
            ->pluck('group_id')
            ->unique()
            ->toArray();

        if (empty($groupIds)) {
            return $itemsReponer;
        }

        // 1. Obtener todos los productos de estos grupos en una sola query
        $allGroupProducts = \App\Models\Product::whereIn('group_id', $groupIds)
            ->where('is_scarce', false)
            ->where('is_unified_group', true)
            ->get()
            ->groupBy('group_id');

        // 2. Sumar stock en lote
        $stocks = \Illuminate\Support\Facades\DB::table('product_lots')
            ->join('products', 'products.id', '=', 'product_lots.product_id')
            ->select('products.group_id', \Illuminate\Support\Facades\DB::raw('SUM(product_lots.quantity) as total_quantity'))
            ->whereIn('products.group_id', $groupIds)
            ->where('products.is_unified_group', 1)
            ->whereNull('products.deleted_at')
            ->where('products.is_pending_approval', false)
            ->where('products.is_scarce', 0)
            ->where(function($q) {
                $q->where('product_lots.expiration_date', '>=', now()->toDateString())
                  ->orWhereNull('expiration_date');
            })
            ->groupBy('products.group_id')
            ->pluck('total_quantity', 'group_id');

        // 3. Sumar ventas en lote
        $sales = \Illuminate\Support\Facades\DB::table('order_details')
            ->join('orders', 'orders.id', '=', 'order_details.order_id')
            ->join('products', 'products.id', '=', 'order_details.product_id')
            ->select('products.group_id', \Illuminate\Support\Facades\DB::raw('SUM(order_details.quantity) as total_quantity'))
            ->whereIn('products.group_id', $groupIds)
            ->where('products.is_unified_group', 1)
            ->whereNull('products.deleted_at')
            ->where('products.is_pending_approval', false)
            ->where('products.is_scarce', 0)
            ->whereIn('orders.status', self::VALID_SALE_ORDER_STATUSES)
            ->whereRaw('COALESCE(orders.order_date, orders.created_at) BETWEEN ? AND ?', [$filtros['previousDate'], $filtros['dateToday']])
            ->groupBy('products.group_id')
            ->pluck('total_quantity', 'group_id');

        // 4. Sumar Auto Order (AO) en lote
        $totalAOQuery = \Illuminate\Support\Facades\DB::table('auto_order_details')
            ->join('auto_orders', 'auto_orders.id', '=', 'auto_order_details.order_id')
            ->join('product_suppliers', 'auto_order_details.product_suppliers_id', '=', 'product_suppliers.id')
            ->join('products', 'products.id', '=', 'product_suppliers.product_id')
            ->select('products.group_id', \Illuminate\Support\Facades\DB::raw('SUM(auto_order_details.quantity) as total_quantity'))
            ->whereIn('products.group_id', $groupIds)
            ->where('products.is_unified_group', 1)
            ->whereNull('products.deleted_at')
            ->where('products.is_pending_approval', false)
            ->where('products.is_scarce', 0)
            ->whereIn('auto_orders.status', [0, 1])
            ->where('auto_order_details.status', 0)
            ->whereNull('auto_orders.deleted_at')
            ->whereNull('auto_order_details.deleted_at');

        if (!empty($filtros['supplier_id'])) {
            $totalAOQuery->where('auto_orders.supplier_id', $filtros['supplier_id']);
        }

        $autoOrders = $totalAOQuery->groupBy('products.group_id')
            ->pluck('total_quantity', 'group_id');

        // 5. Concatenar laboratorios en lote
        $labs = \Illuminate\Support\Facades\DB::table('products')
            ->join('laboratories', 'laboratories.id', '=', 'products.laboratory_id')
            ->select('products.group_id', 'laboratories.name')
            ->whereIn('products.group_id', $groupIds)
            ->where('products.is_unified_group', 1)
            ->whereNull('products.deleted_at')
            ->where('products.is_pending_approval', false)
            ->where('products.is_scarce', 0)
            ->get()
            ->groupBy('group_id')
            ->map(function($items) {
                return implode(' / ', $items->pluck('name')->unique()->filter()->toArray());
            });

        // Calcular cantidades sugeridas consolidadas por grupo
        $solicitarByGroupId = [];
        foreach ($groupIds as $gId) {
            $groupProducts = $allGroupProducts->get($gId);
            if (!$groupProducts || $groupProducts->isEmpty()) continue;

            $totalStock = (float)($stocks->get($gId) ?? 0);
            $totalSales = (float)($sales->get($gId) ?? 0);
            $totalAO = (float)($autoOrders->get($gId) ?? 0);

            $sumSalesAverage = $groupProducts->sum('sales_average');
            $lapso = $filtros['lapso_de_tiempo'] ?? "1 month";
            $totalPromedio = match($lapso) {
                "7 days"  => $sumSalesAverage / 4,
                "15 days" => $sumSalesAverage / 2,
                "1 month" => $sumSalesAverage,
                "3 month" => $sumSalesAverage * 3,
                "6 month" => $sumSalesAverage * 6,
                "1 year"  => $sumSalesAverage * 12,
                default    => $sumSalesAverage,
            };

            if ($tipo === 'sales') {
                $resultado = $totalSales - $totalStock - $totalAO;
            } elseif ($tipo === 'combinado') {
                $demanda = ($totalSales > 0 && $totalPromedio > 0)
                    ? ($totalSales + $totalPromedio) / 2
                    : ($totalSales > 0 ? $totalSales : $totalPromedio);
                $resultado = $demanda - $totalStock - $totalAO;
            } elseif (in_array($tipo, ['weighted', 'stockout_adjusted_rop', 'stockout_adjusted_rop_plus', 'stockout_adjusted_rop_hiperplus'])) {
                $sumWeighted = $groupProducts->sum(function($gp) {
                    return (float)(($gp->sales_average_weighted ?? 0) > 0 ? $gp->sales_average_weighted : ($gp->sales_average ?? 0));
                });
                $vpdGroup = $sumWeighted / 30;
                $coverageDays = $this->extractCoverageDays($lapso);
                $effectiveLeadTime = 7;
                $ropGroup = $vpdGroup * ($effectiveLeadTime + 7);
                $stockObjetivoGroup = $vpdGroup * $coverageDays;
                $stockEfectivoGroup = $totalStock + $totalAO;

                if ($stockEfectivoGroup <= $ropGroup) {
                    $sug = $stockObjetivoGroup - $stockEfectivoGroup;
                    $resultado = $sug > 0 ? ceil($sug) : 0;
                } else {
                    $exc = $stockObjetivoGroup - $stockEfectivoGroup;
                    $resultado = $exc < 0 ? floor($exc) : 0;
                }
            } else {
                $resultado = $totalPromedio - $totalStock - $totalAO;
            }

            $solicitarByGroupId[$gId] = $resultado > 0 ? ceil($resultado) : floor($resultado);
        }

        // 6. Obtener ofertas en lote para todos los productos de todos los grupos
        $allProductsAcrossGroups = new \Illuminate\Database\Eloquent\Collection();
        foreach ($allGroupProducts as $gId => $productsInGroup) {
            foreach ($productsInGroup as $pr) {
                $solicitarConsolidado = $solicitarByGroupId[$gId] ?? 0;
                $pr->solicitar = -$solicitarConsolidado;
                $allProductsAcrossGroups->push($pr);
            }
        }

        $allSuppliersData = $this->productSupplierRepository->getSupplierToReplenishTheProducts($allProductsAcrossGroups, $conDescuento);
        $allSuppliersData = $this->productSupplierRepository->checkTolerance($allSuppliersData, $conDescuento);

        $bestReponerByGroupId = [];
        foreach ($allProductsAcrossGroups as $index => $pr) {
            $supplierData = $allSuppliersData[$index] ?? null;
            if ($supplierData && isset($supplierData['supplier'])) {
                $price = $supplierData['precio_final_supplier'] ?? 0;
                $gId = $pr->group_id;
                if ($price > 0) {
                    if (!isset($bestReponerByGroupId[$gId]) || $price < $bestReponerByGroupId[$gId]['precio_final_supplier']) {
                        $bestReponerByGroupId[$gId] = $supplierData;
                    }
                }
            }
        }

        $processedItems = $items->map(function ($item) use ($filtros, $tipo, $conDescuento, $allGroupProducts, $stocks, $sales, $autoOrders, $labs, $solicitarByGroupId, $bestReponerByGroupId) {
            $p = $item['product'] ?? null;
            if ($p && $p->is_unified_group && $p->group_id) {
                $groupProducts = $allGroupProducts->get($p->group_id);
                if (!$groupProducts || $groupProducts->isEmpty()) return $item;

                $totalStock = (float)($stocks->get($p->group_id) ?? 0);
                $totalSales = (float)($sales->get($p->group_id) ?? 0);
                $totalAO = (float)($autoOrders->get($p->group_id) ?? 0);
                $solicitarConsolidado = $solicitarByGroupId[$p->group_id] ?? 0;

                $sumSalesAverage = $groupProducts->sum('sales_average');
                $lapso = $filtros['lapso_de_tiempo'] ?? "1 month";
                $totalPromedio = match($lapso) {
                    "7 days"  => $sumSalesAverage / 4,
                    "15 days" => $sumSalesAverage / 2,
                    "1 month" => $sumSalesAverage,
                    "3 month" => $sumSalesAverage * 3,
                    "6 month" => $sumSalesAverage * 6,
                    "1 year"  => $sumSalesAverage * 12,
                    default    => $sumSalesAverage,
                };

                if ($tipo === 'sales') {
                    $p->demanda_ponderada = $totalSales;
                } elseif ($tipo === 'combinado') {
                    $p->demanda_ponderada = ($totalSales > 0 && $totalPromedio > 0)
                        ? ($totalSales + $totalPromedio) / 2
                        : ($totalSales > 0 ? $totalSales : $totalPromedio);
                } elseif (in_array($tipo, ['weighted', 'stockout_adjusted_rop', 'stockout_adjusted_rop_plus', 'stockout_adjusted_rop_hiperplus'])) {
                    $sumWeighted = $groupProducts->sum(function($gp) {
                        return (float)(($gp->sales_average_weighted ?? 0) > 0 ? $gp->sales_average_weighted : ($gp->sales_average ?? 0));
                    });
                    $vpdGroup = $sumWeighted / 30;
                    $coverageDays = $this->extractCoverageDays($lapso);
                    $p->demanda_ponderada = round($vpdGroup * $coverageDays, 2);
                    $totalPromedio = round($sumWeighted, 2);
                } else {
                    $p->demanda_ponderada = $totalPromedio;
                }

                $p->lote_quantity = $totalStock;
                $p->total_sold_completed = $totalSales;
                $p->promedio_calculado = $totalPromedio;
                $p->totalQuantityInAutoOrder = $totalAO;
                $p->solicitar = $solicitarConsolidado;

                // Laboratorios
                $concatenatedLabNames = $labs->get($p->group_id) ?: 'S/L';
                $labModel = new \App\Models\Laboratory();
                $labModel->name = $concatenatedLabNames;
                $p->setRelation('laboratory', $labModel);

                // Buscar la mejor oferta
                $bestReponerItem = $bestReponerByGroupId[$p->group_id] ?? null;

                if ($bestReponerItem) {
                    $bestReponerItem['product'] = $p;
                    $bestReponerItem['solicitar'] = -$solicitarConsolidado;

                    $bestSupplier = $bestReponerItem['supplier'];
                    if ($bestSupplier) {
                        $bestSupplier = clone $bestSupplier;
                    }
                    if ($bestSupplier && isset($bestReponerItem['productSupplier'])) {
                        $bestSupplier->setAttribute('product_suppliers_id', $bestReponerItem['productSupplier']->id ?? null);
                        $bestSupplier->setAttribute('unit_cost_usd_with_discount', $bestReponerItem['productSupplier']->unit_cost_usd_with_discount ?? 0);
                    }
                    $p->setAttribute('cheapest_barcode', $bestReponerItem['productSupplier']->barcode_match ?? $p->cheapest_barcode);
                    $p->setAttribute('cheapest_unit_cost', $bestReponerItem['precio_final_supplier'] ?? 0);
                    $p->setAttribute('best_supplier', $bestSupplier);
                    $p->setAttribute('best_supplier_price', $bestReponerItem['precio_final_supplier'] ?? 0);
                    $p->setAttribute('best_supplier_percentage', $bestReponerItem['percentageIncrease'] ?? 0);

                    return $bestReponerItem;
                } else {
                    $item['product'] = $p;
                    $item['solicitar'] = -$solicitarConsolidado;
                    $p->setAttribute('best_supplier', null);
                    $p->setAttribute('best_supplier_price', 0);
                    $p->setAttribute('best_supplier_percentage', 0);
                    return $item;
                }
            }

            return $item;
        });

        return $processedItems->toArray();
    }
}
