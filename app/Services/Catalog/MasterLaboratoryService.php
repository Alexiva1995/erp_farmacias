<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Services\Resources\ResourceService;
use App\Services\Tenancy\LaboratorySyncService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class MasterLaboratoryService
{
    private const MASTER_CONN = 'master_catalog';
    private const BRANCH_AGG_CACHE_KEY = 'master_lab_branches_agg_v1';
    private const BRANCH_AGG_TTL_SECONDS = 180;
    private const SUPPLIER_MAX_AGE_DAYS = 30;

    public function __construct(
        private readonly MasterCatalogBranchService $branchService,
        private readonly MasterLaboratoryDeduplicationService $deduplicationService,
        private readonly LaboratorySyncService $syncService,
    ) {}

    /**
     * Verifica y retorna la conexión master_catalog sin fallback silencioso.
     */
    public function getMasterConnection(): string
    {
        try {
            if (config('database.connections.' . self::MASTER_CONN) && Schema::connection(self::MASTER_CONN)->hasTable('laboratories')) {
                return self::MASTER_CONN;
            }
        } catch (Throwable $e) {
            Log::warning('MasterLaboratoryService: conexión master_catalog no disponible: ' . $e->getMessage());
            throw new RuntimeException('La base de datos del Catálogo Maestro (master_catalog) no está disponible.');
        }

        throw new RuntimeException('La tabla laboratories no está inicializada en master_catalog.');
    }

    /**
     * Lista paginada de laboratorios maestros con conteo de productos, farmacias y proveedores enlazados.
     *
     * @param array<string, mixed> $filters
     * @return LengthAwarePaginator
     */
    public function listLaboratories(array $filters): LengthAwarePaginator
    {
        $conn = $this->getMasterConnection();
        $hasGroupsTable = Schema::connection($conn)->hasTable('groups_laboratories');
        $hasProductsDeletedAt = Schema::connection($conn)->hasTable('products')
            && Schema::connection($conn)->hasColumn('products', 'deleted_at');

        $query = DB::connection($conn)
            ->table('laboratories as l')
            ->select([
                'l.id',
                'l.name',
                'l.group_id',
                'l.created_at',
                'l.updated_at',
                $hasGroupsTable ? 'gl.name as group_name' : DB::raw('NULL as group_name'),
                DB::raw('COUNT(DISTINCT p.id) as products_count'),
            ])
            ->leftJoin('products as p', function ($join) use ($hasProductsDeletedAt): void {
                $join->on('l.id', '=', 'p.laboratory_id');
                if ($hasProductsDeletedAt) {
                    $join->whereNull('p.deleted_at');
                }
            });

        if ($hasGroupsTable) {
            $query->leftJoin('groups_laboratories as gl', 'l.group_id', '=', 'gl.id');
        }

        $query->groupBy('l.id', 'l.name', 'l.group_id', 'l.created_at', 'l.updated_at');
        if ($hasGroupsTable) {
            $query->groupBy('gl.name');
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where('l.name', 'like', "%{$search}%");
        }

        if (!empty($filters['group_id'])) {
            $query->where('l.group_id', (int) $filters['group_id']);
        }

        if (!empty($filters['only_empty'])) {
            $query->havingRaw('COUNT(DISTINCT p.id) = 0');
        }

        if (!empty($filters['has_suppliers']) && Schema::connection($conn)->hasTable('master_supplier_offers')) {
            $cutoff = now()->subDays(self::SUPPLIER_MAX_AGE_DAYS)->toDateTimeString();
            $labIdsWithSuppliers = DB::connection($conn)
                ->table('master_supplier_offers as mso')
                ->join('products as sp', 'sp.id', '=', 'mso.master_product_id')
                ->where('mso.quantity', '>', 0)
                ->where('mso.catalog_date', '>=', $cutoff)
                ->whereNotNull('sp.laboratory_id')
                ->distinct()
                ->pluck('sp.laboratory_id')
                ->all();

            if (empty($labIdsWithSuppliers)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('l.id', $labIdsWithSuppliers);
            }
        }

        $allowedSorts = [
            'id' => 'l.id',
            'name' => 'l.name',
            'products_count' => 'products_count',
        ];
        $sortKey = (string) ($filters['sortBy'] ?? 'products_count');
        $sortColumn = $allowedSorts[$sortKey] ?? 'products_count';
        $orderBy = strtolower((string) ($filters['orderBy'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        $perPage = (int) ($filters['itemsPerPage'] ?? 15);
        if ($perPage === -1) {
            $perPage = (int) DB::connection($conn)->table('laboratories')->count() ?: 15;
        }
        $perPage = max(1, min($perPage, 2500));

        $paginator = $query->orderBy($sortColumn, $orderBy)->orderBy('l.id', 'asc')->paginate($perPage);

        $items = $paginator->items();
        if (!empty($items)) {
            $labIds = array_map(static fn ($row): int => (int) $row->id, $items);
            $branchAgg = $this->getBranchesAggregation();
            $supplierAgg = $this->getSuppliersSummaryForLabs($conn, $labIds);

            foreach ($items as $item) {
                $id = (int) $item->id;
                $bInfo = $branchAgg[$id] ?? ['branches' => [], 'total_stock' => 0.0];
                $sInfo = $supplierAgg[$id] ?? ['suppliers' => [], 'offers_count' => 0];

                $item->branches = $bInfo['branches'];
                $item->branches_count = count($bInfo['branches']);
                $item->branches_total_stock = round((float) $bInfo['total_stock'], 2);

                $item->suppliers = $sInfo['suppliers'];
                $item->suppliers_count = count($sInfo['suppliers']);
                $item->supplier_offers_count = (int) $sInfo['offers_count'];
            }
        }

        return $paginator;
    }

    /**
     * Listado ligero de todos los laboratorios en master_catalog para selects y diálogo de fusión.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAllForSelect(): array
    {
        $conn = $this->getMasterConnection();
        $hasGroupsTable = Schema::connection($conn)->hasTable('groups_laboratories');
        $hasProductsDeletedAt = Schema::connection($conn)->hasTable('products')
            && Schema::connection($conn)->hasColumn('products', 'deleted_at');

        $query = DB::connection($conn)
            ->table('laboratories as l')
            ->select([
                'l.id',
                'l.name',
                'l.group_id',
                $hasGroupsTable ? 'gl.name as group_name' : DB::raw('NULL as group_name'),
                DB::raw('COUNT(DISTINCT p.id) as products_count'),
            ])
            ->leftJoin('products as p', function ($join) use ($hasProductsDeletedAt): void {
                $join->on('l.id', '=', 'p.laboratory_id');
                if ($hasProductsDeletedAt) {
                    $join->whereNull('p.deleted_at');
                }
            });

        if ($hasGroupsTable) {
            $query->leftJoin('groups_laboratories as gl', 'l.group_id', '=', 'gl.id');
        }

        $query->groupBy('l.id', 'l.name', 'l.group_id');
        if ($hasGroupsTable) {
            $query->groupBy('gl.name');
        }

        return $query->orderBy('l.name')
            ->get()
            ->map(static fn ($row): array => [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'group_id' => $row->group_id ? (int) $row->group_id : null,
                'group' => $row->group_id && $row->group_name ? [
                    'id' => (int) $row->group_id,
                    'name' => (string) $row->group_name,
                ] : null,
                'products_count' => (int) ($row->products_count ?? 0),
            ])
            ->all();
    }

    /**
     * Obtiene el detalle completo de un laboratorio: desglose por farmacias/tenants,
     * proveedores enlazados (ofertas + vínculos directos) y productos en Master.
     *
     * @return array<string, mixed>
     */
    public function getLaboratoryDetail(int $laboratoryId, int $productsPage = 1, int $productsPerPage = 15, string $productsSearch = ''): array
    {
        $conn = $this->getMasterConnection();
        $hasGroupsTable = Schema::connection($conn)->hasTable('groups_laboratories');

        $labQuery = DB::connection($conn)
            ->table('laboratories as l')
            ->select([
                'l.id',
                'l.name',
                'l.group_id',
                $hasGroupsTable ? 'gl.name as group_name' : DB::raw('NULL as group_name'),
            ])
            ->where('l.id', $laboratoryId);

        if ($hasGroupsTable) {
            $labQuery->leftJoin('groups_laboratories as gl', 'l.group_id', '=', 'gl.id');
        }

        $lab = $labQuery->first();
        if (!$lab) {
            throw new RuntimeException("El laboratorio #{$laboratoryId} no existe en el Catálogo Maestro.");
        }

        $hasProductsDeletedAt = Schema::connection($conn)->hasColumn('products', 'deleted_at');

        // 1. Productos en Master (paginados)
        $productsQuery = DB::connection($conn)
            ->table('products')
            ->select([
                'id',
                'name',
                'barcode',
                Schema::connection($conn)->hasColumn('products', 'active_ingredient') ? 'active_ingredient' : DB::raw('NULL as active_ingredient'),
                Schema::connection($conn)->hasColumn('products', 'image') ? 'image' : DB::raw('NULL as image'),
            ])
            ->where('laboratory_id', $laboratoryId);

        if ($hasProductsDeletedAt) {
            $productsQuery->whereNull('deleted_at');
        }

        $productsCount = (clone $productsQuery)->count();

        $productsSearch = trim($productsSearch);
        if ($productsSearch !== '') {
            $productsQuery->where(function ($q) use ($productsSearch): void {
                $q->where('name', 'like', "%{$productsSearch}%")
                    ->orWhere('barcode', 'like', "%{$productsSearch}%");
            });
        }

        $productsPaginator = $productsQuery
            ->orderBy('name')
            ->paginate(max(1, min($productsPerPage, 100)), ['*'], 'products_page', max(1, $productsPage));

        // 2. Desglose por farmacias/tenants
        $branchAgg = $this->getBranchesAggregation();
        $branches = $branchAgg[$laboratoryId]['branches'] ?? [];
        $branchesTotalStock = (float) ($branchAgg[$laboratoryId]['total_stock'] ?? 0.0);

        // 3. Proveedores con ofertas vigentes en master_supplier_offers
        $suppliers = $this->getDetailedSuppliersForLab($conn, $laboratoryId);

        // 4. Vínculos directos laboratorio-proveedor (supplier_laboratories) en Master o sucursales
        $directLinks = $this->getDirectSupplierLinksForLab($conn, $laboratoryId);

        $offersTotal = array_sum(array_map(static fn (array $s): int => (int) ($s['skus_count'] ?? 0), $suppliers));

        return [
            'laboratory' => [
                'id' => (int) $lab->id,
                'name' => (string) $lab->name,
                'group_id' => $lab->group_id ? (int) $lab->group_id : null,
                'group' => $lab->group_id && $lab->group_name ? [
                    'id' => (int) $lab->group_id,
                    'name' => (string) $lab->group_name,
                ] : null,
            ],
            'summary' => [
                'products_count' => $productsCount,
                'branches_count' => count($branches),
                'branches_total_stock' => round($branchesTotalStock, 2),
                'suppliers_count' => count($suppliers),
                'supplier_offers_count' => $offersTotal,
            ],
            'branches' => $branches,
            'suppliers' => $suppliers,
            'direct_supplier_links' => $directLinks,
            'products' => [
                'data' => array_map(static fn ($row): array => [
                    'id' => (int) $row->id,
                    'name' => (string) $row->name,
                    'barcode' => $row->barcode ? (string) $row->barcode : null,
                    'active_ingredient' => $row->active_ingredient ? (string) $row->active_ingredient : null,
                    'image' => $row->image ? (string) $row->image : null,
                ], $productsPaginator->items()),
                'total' => $productsPaginator->total(),
                'current_page' => $productsPaginator->currentPage(),
                'per_page' => $productsPaginator->perPage(),
            ],
        ];
    }

    /**
     * Lista grupos corporativos de laboratorios desde master_catalog (sin depender de product_lots).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listGroups(): array
    {
        $conn = $this->getMasterConnection();
        if (!Schema::connection($conn)->hasTable('groups_laboratories')) {
            return [];
        }

        $hasProductsDeletedAt = Schema::connection($conn)->hasTable('products')
            && Schema::connection($conn)->hasColumn('products', 'deleted_at');

        $groups = DB::connection($conn)
            ->table('groups_laboratories as gl')
            ->select([
                'gl.id',
                'gl.name',
                DB::raw('COUNT(DISTINCT l.id) as labs_count'),
                DB::raw('COUNT(DISTINCT p.id) as products_count'),
            ])
            ->leftJoin('laboratories as l', 'gl.id', '=', 'l.group_id')
            ->leftJoin('products as p', function ($join) use ($hasProductsDeletedAt): void {
                $join->on('l.id', '=', 'p.laboratory_id');
                if ($hasProductsDeletedAt) {
                    $join->whereNull('p.deleted_at');
                }
            })
            ->groupBy('gl.id', 'gl.name')
            ->orderByDesc('products_count')
            ->orderBy('gl.name')
            ->get();

        $labsByGroup = DB::connection($conn)
            ->table('laboratories')
            ->select(['id', 'name', 'group_id'])
            ->whereNotNull('group_id')
            ->orderBy('name')
            ->get()
            ->groupBy('group_id');

        return $groups->map(static fn ($g): array => [
            'id' => (int) $g->id,
            'name' => (string) $g->name,
            'labs_count' => (int) ($g->labs_count ?? 0),
            'products_count' => (int) ($g->products_count ?? 0),
            'laboratories' => ($labsByGroup->get($g->id) ?? collect())->map(static fn ($l): array => [
                'id' => (int) $l->id,
                'name' => (string) $l->name,
                'group_id' => (int) $l->group_id,
            ])->values()->all(),
        ])->all();
    }

    /**
     * Crea o actualiza un laboratorio en master_catalog y propaga a los tenants.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveLaboratory(array $data): array
    {
        $conn = $this->getMasterConnection();
        $id = !empty($data['id']) ? (int) $data['id'] : null;

        $payload = [
            'name' => trim((string) $data['name']),
            'group_id' => !empty($data['group_id']) ? (int) $data['group_id'] : null,
            'updated_at' => now(),
        ];

        if (Schema::connection($conn)->hasColumn('laboratories', 'parent_id')) {
            $payload['parent_id'] = !empty($data['parent_id']) ? (int) $data['parent_id'] : null;
        }

        if ($id !== null) {
            DB::connection($conn)->table('laboratories')->where('id', $id)->update($payload);
        } else {
            $payload['created_at'] = now();
            $id = (int) DB::connection($conn)->table('laboratories')->insertGetId($payload);
        }

        $this->clearCachesAndPropagate();

        $saved = DB::connection($conn)->table('laboratories')->where('id', $id)->first();

        return (array) $saved;
    }

    /**
     * Crea o actualiza un grupo corporativo en master_catalog y propaga a los tenants.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveGroup(array $data): array
    {
        $conn = $this->getMasterConnection();
        $id = !empty($data['id']) ? (int) $data['id'] : null;

        $payload = [
            'name' => trim((string) $data['name']),
            'updated_at' => now(),
        ];

        if ($id !== null) {
            DB::connection($conn)->table('groups_laboratories')->where('id', $id)->update($payload);
        } else {
            $payload['created_at'] = now();
            $id = (int) DB::connection($conn)->table('groups_laboratories')->insertGetId($payload);
        }

        if (array_key_exists('laboratory_ids', $data) && is_array($data['laboratory_ids'])) {
            $labIds = array_values(array_unique(array_filter(array_map('intval', $data['laboratory_ids']))));
            if (!empty($labIds)) {
                DB::connection($conn)->table('laboratories')->whereIn('id', $labIds)->update(['group_id' => $id]);
            }

            $resetQuery = DB::connection($conn)->table('laboratories')->where('group_id', $id);
            if (!empty($labIds)) {
                $resetQuery->whereNotIn('id', $labIds);
            }
            $resetQuery->update(['group_id' => null]);
        }

        $this->clearCachesAndPropagate();

        return (array) DB::connection($conn)->table('groups_laboratories')->where('id', $id)->first();
    }

    /**
     * Elimina un laboratorio de master_catalog, central y todos los tenants desvinculando sus productos.
     */
    public function deleteLaboratory(int $laboratoryId): void
    {
        $this->getMasterConnection();
        $this->syncService->deleteAndUnlinkEverywhere([$laboratoryId], false);
        $this->forgetAggregationCache();

        try {
            ResourceService::clearLaboratoriesCache();
        } catch (Throwable) {
        }
    }

    /**
     * Elimina un grupo corporativo en master_catalog y desasigna sus laboratorios.
     */
    public function deleteGroup(int $groupId): void
    {
        $conn = $this->getMasterConnection();

        DB::connection($conn)->transaction(function () use ($conn, $groupId): void {
            DB::connection($conn)->table('laboratories')
                ->where('group_id', $groupId)
                ->update(['group_id' => null]);

            DB::connection($conn)->table('groups_laboratories')
                ->where('id', $groupId)
                ->delete();
        });

        $this->clearCachesAndPropagate();
    }

    /**
     * Analiza duplicados exactos, candidatos fuzzy (parecidos), IA opcional, renombres y laboratorios vacíos.
     *
     * @return array<string, mixed>
     */
    public function analyzeDuplicates(bool $includeAi = false, bool $protectGenerales = true): array
    {
        $conn = $this->getMasterConnection();
        $aiAvailable = app(\App\Services\Ai\GeminiClientService::class)->isConfigured($conn);
        $runAi = $includeAi && $aiAvailable;

        $analysis = $this->deduplicationService->analyze($conn, $runAi, $runAi ? 'db' : null, $protectGenerales);
        $analysis['ai_available'] = $aiAvailable;
        $analysis['ai_used'] = $runAi;

        return $analysis;
    }

    /**
     * Marca uno o varios pares de laboratorios como no coincidentes para no mostrarlos de nuevo.
     *
     * @param array<int, int> $labBIds
     * @return array{rejected_count: int, pairs: array<int, array{laboratory_a_id: int, laboratory_b_id: int}>}
     */
    public function rejectDuplicatePairs(
        int $labAId,
        array $labBIds,
        string $source = 'fuzzy',
        ?int $rejectedBy = null,
        ?string $reason = null
    ): array {
        $conn = $this->getMasterConnection();

        return $this->deduplicationService->rejectDuplicatePairs(
            $labAId,
            $labBIds,
            $source,
            $rejectedBy,
            $reason,
            $conn
        );
    }

    /**
     * Fusiona laboratorios en tovaerp_master, la base central y todos los tenants.
     *
     * @param array<int, int> $sourceIds
     * @return array<string, mixed>
     */
    public function mergeLaboratories(int $targetId, array $sourceIds): array
    {
        $result = $this->syncService->mergeLaboratoriesEverywhere($targetId, $sourceIds);
        $this->forgetAggregationCache();

        return $result;
    }

    /**
     * Elimina laboratorios en 0 productos en master_catalog y propaga la eliminación a los tenants.
     *
     * @return array{deleted: int, names: array<int, string>}
     */
    public function purgeEmptyLaboratories(bool $protectGenerales = true): array
    {
        $conn = $this->getMasterConnection();

        $usedLabIds = DB::connection($conn)
            ->table('products')
            ->whereNotNull('laboratory_id')
            ->distinct()
            ->pluck('laboratory_id')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        $query = DB::connection($conn)
            ->table('laboratories')
            ->select(['id', 'name'])
            ->orderBy('id');

        if (!empty($usedLabIds)) {
            $query->whereNotIn('id', $usedLabIds);
        }

        $candidateIds = [];
        foreach ($query->get() as $lab) {
            $upper = mb_strtoupper(trim((string) ($lab->name ?? '')));
            if ($protectGenerales && in_array($upper, ['GENERAL', 'GENERALES'], true)) {
                continue;
            }
            $candidateIds[] = (int) $lab->id;
        }

        if (empty($candidateIds)) {
            return ['deleted' => 0, 'names' => []];
        }

        $syncResult = $this->syncService->deleteAndUnlinkEverywhere($candidateIds, $protectGenerales);
        $this->forgetAggregationCache();

        try {
            ResourceService::clearLaboratoriesCache();
        } catch (Throwable) {
        }

        $formattedNames = [];
        foreach ($syncResult['deleted_ids'] as $idx => $id) {
            $name = $syncResult['deleted_names'][$idx] ?? '';
            $formattedNames[] = "[{$id}] {$name}";
        }

        return [
            'deleted' => (int) $syncResult['deleted_laboratories'],
            'names' => $formattedNames,
        ];
    }

    /**
     * Analiza laboratorios con nombres excesivamente largos o que parecen nombres de productos.
     *
     * @return array<string, mixed>
     */
    public function analyzeLongLaboratories(int $minLength = 30, int $minWords = 1): array
    {
        $conn = $this->getMasterConnection();
        $minLength = max(10, min($minLength, 200));
        $minWords = max(1, min($minWords, 15));

        $hasProductsTable = Schema::connection($conn)->hasTable('products');
        $hasProductsDeletedAt = $hasProductsTable && Schema::connection($conn)->hasColumn('products', 'deleted_at');

        $totalLaboratories = (int) DB::connection($conn)->table('laboratories')->count();

        $query = DB::connection($conn)
            ->table('laboratories as l')
            ->select([
                'l.id',
                'l.name',
                DB::raw('CHAR_LENGTH(l.name) as name_length'),
            ])
            ->whereRaw('CHAR_LENGTH(TRIM(l.name)) >= ?', [$minLength]);

        if ($hasProductsTable) {
            $query->leftJoin('products as p', function ($join) use ($hasProductsDeletedAt): void {
                $join->on('l.id', '=', 'p.laboratory_id');
                if ($hasProductsDeletedAt) {
                    $join->whereNull('p.deleted_at');
                }
            })
                ->addSelect(DB::raw('COUNT(DISTINCT p.id) as products_count'))
                ->groupBy('l.id', 'l.name');
        } else {
            $query->addSelect(DB::raw('0 as products_count'));
        }

        $rows = $query
            ->orderByDesc('name_length')
            ->orderBy('l.id')
            ->get();

        $dosagePattern = '/\b\d+\s*(mg|mcg|ml|g|gr|kg|ui|%|tab|tabs|cap|caps|comp|amp|sob|fco|jbe|got|crem|gel|ung|susp|sol|spray|parche|unid|und|cc)\b|\bx\s*\d+\b/iu';

        $candidates = [];
        $labIds = [];

        foreach ($rows as $row) {
            $name = trim((string) $row->name);
            $upper = mb_strtoupper($name);

            if (in_array($upper, ['GENERAL', 'GENERALES'], true)) {
                continue;
            }

            $words = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $wordCount = count($words);

            if ($wordCount < $minWords) {
                continue;
            }

            $nameLength = mb_strlen($name);
            $reasons = [];
            $score = 0;

            if ($nameLength >= 45) {
                $reasons[] = 'Muy largo (45+ caracteres)';
                $score += 3;
            } elseif ($nameLength >= $minLength) {
                $reasons[] = "Largo ({$nameLength} caracteres)";
                $score += 1;
            }

            if ($wordCount >= 5) {
                $reasons[] = "Muchas palabras ({$wordCount})";
                $score += 3;
            } elseif ($wordCount >= 3) {
                $reasons[] = "{$wordCount} palabras";
                $score += 1;
            }

            if (preg_match($dosagePattern, $name) === 1) {
                $reasons[] = 'Dosis o presentación';
                $score += 4;
            }

            $labId = (int) $row->id;
            $labIds[] = $labId;

            $candidates[$labId] = [
                'id' => $labId,
                'name' => $name,
                'name_length' => $nameLength,
                'word_count' => $wordCount,
                'products_count' => (int) ($row->products_count ?? 0),
                'suspect_score' => $score,
                'reasons' => $reasons,
                'sample_products' => [],
            ];
        }

        // Cargar hasta 3 productos de muestra en una sola consulta (evitar N+1)
        if ($hasProductsTable && !empty($labIds)) {
            foreach (array_chunk($labIds, 500) as $chunk) {
                $sampleQuery = DB::connection($conn)
                    ->table('products')
                    ->select(['laboratory_id', 'name'])
                    ->whereIn('laboratory_id', $chunk)
                    ->orderBy('id');

                if ($hasProductsDeletedAt) {
                    $sampleQuery->whereNull('deleted_at');
                }

                $sampleRows = $sampleQuery->get();
                foreach ($sampleRows as $sRow) {
                    $lId = (int) $sRow->laboratory_id;
                    if (!isset($candidates[$lId])) {
                        continue;
                    }
                    if (count($candidates[$lId]['sample_products']) < 3) {
                        $candidates[$lId]['sample_products'][] = (string) $sRow->name;
                    }
                }
            }
        }

        $items = array_values($candidates);
        usort($items, static function (array $a, array $b): int {
            if ($b['suspect_score'] !== $a['suspect_score']) {
                return $b['suspect_score'] <=> $a['suspect_score'];
            }
            if ($b['name_length'] !== $a['name_length']) {
                return $b['name_length'] <=> $a['name_length'];
            }
            return $b['products_count'] <=> $a['products_count'];
        });

        $totalProductsAffected = array_sum(array_map(
            static fn (array $item): int => (int) $item['products_count'],
            $items
        ));

        return [
            'total_laboratories' => $totalLaboratories,
            'min_length' => $minLength,
            'min_words' => $minWords,
            'total_found' => count($items),
            'total_products_affected' => $totalProductsAffected,
            'items' => $items,
        ];
    }

    /**
     * Elimina uno o varios laboratorios desvinculando sus productos en master, central y tenants.
     *
     * @param array<int, int> $laboratoryIds
     * @return array<string, mixed>
     */
    public function bulkDeleteLaboratories(array $laboratoryIds, bool $protectGenerales = true): array
    {
        $result = $this->syncService->deleteAndUnlinkEverywhere($laboratoryIds, $protectGenerales);
        $this->forgetAggregationCache();

        try {
            ResourceService::clearLaboratoriesCache();
        } catch (Throwable) {
        }

        return $result;
    }

    /**
     * Agrega productos y stock por laboratorio desde todas las farmacias/tenants disponibles.
     *
     * @return array<int, array{branches: array<int, array<string, mixed>>, total_stock: float}>
     */
    private function getBranchesAggregation(): array
    {
        return Cache::remember(self::BRANCH_AGG_CACHE_KEY, self::BRANCH_AGG_TTL_SECONDS, function (): array {
            $branches = $this->branchService->getAvailableBranches();
            $result = [];

            foreach ($branches as $branch) {
                $connKey = $branch['conn_key'];

                try {
                    if (!Schema::connection($connKey)->hasTable('products')) {
                        continue;
                    }

                    $hasDeletedAt = Schema::connection($connKey)->hasColumn('products', 'deleted_at');
                    $hasIsPending = Schema::connection($connKey)->hasColumn('products', 'is_pending_approval');
                    $hasLots = Schema::connection($connKey)->hasTable('product_lots');
                    $hasLotStatus = $hasLots && Schema::connection($connKey)->hasColumn('product_lots', 'status');

                    $query = DB::connection($connKey)
                        ->table('products as p')
                        ->whereNotNull('p.laboratory_id');

                    if ($hasDeletedAt) {
                        $query->whereNull('p.deleted_at');
                    }

                    if ($hasIsPending) {
                        $query->where(function ($q): void {
                            $q->where('p.is_pending_approval', 0)->orWhereNull('p.is_pending_approval');
                        });
                    }

                    if ($hasLots) {
                        $query->leftJoin('product_lots as pl', function ($join) use ($hasLotStatus): void {
                            $join->on('p.id', '=', 'pl.product_id');
                            if ($hasLotStatus) {
                                $join->where('pl.status', '=', 'available');
                            }
                        });
                        $query->select([
                            'p.laboratory_id',
                            DB::raw('COUNT(DISTINCT p.id) as products_count'),
                            DB::raw('COALESCE(SUM(pl.quantity), 0) as total_stock'),
                        ]);
                    } else {
                        $query->select([
                            'p.laboratory_id',
                            DB::raw('COUNT(DISTINCT p.id) as products_count'),
                            DB::raw('0 as total_stock'),
                        ]);
                    }

                    $rows = $query->groupBy('p.laboratory_id')->get();

                    foreach ($rows as $row) {
                        $labId = (int) $row->laboratory_id;
                        $stock = round((float) ($row->total_stock ?? 0), 2);
                        $pCount = (int) ($row->products_count ?? 0);

                        if (!isset($result[$labId])) {
                            $result[$labId] = [
                                'branches' => [],
                                'total_stock' => 0.0,
                            ];
                        }

                        $result[$labId]['branches'][] = [
                            'id' => (string) $branch['id'],
                            'name' => (string) $branch['name'],
                            'products_count' => $pCount,
                            'stock' => $stock,
                        ];
                        $result[$labId]['total_stock'] += $stock;
                    }
                } catch (Throwable $e) {
                    Log::warning("MasterLaboratoryService: error agregando farmacia '{$connKey}': " . $e->getMessage());
                }
            }

            foreach ($result as &$entry) {
                usort($entry['branches'], static function (array $a, array $b): int {
                    if ($b['products_count'] !== $a['products_count']) {
                        return $b['products_count'] <=> $a['products_count'];
                    }
                    return $b['stock'] <=> $a['stock'];
                });
            }

            return $result;
        });
    }

    /**
     * Obtiene resumen de proveedores con ofertas vigentes para un lote de IDs de laboratorio.
     *
     * @param array<int, int> $labIds
     * @return array<int, array{suppliers: array<int, array<string, mixed>>, offers_count: int}>
     */
    private function getSuppliersSummaryForLabs(string $conn, array $labIds): array
    {
        if (empty($labIds) || !Schema::connection($conn)->hasTable('master_supplier_offers')) {
            return [];
        }

        $cutoff = now()->subDays(self::SUPPLIER_MAX_AGE_DAYS)->toDateTimeString();

        try {
            $rows = DB::connection($conn)
                ->table('master_supplier_offers as mso')
                ->join('products as p', 'p.id', '=', 'mso.master_product_id')
                ->select([
                    'p.laboratory_id',
                    'mso.master_supplier_id',
                    'mso.supplier_name',
                    DB::raw('COUNT(DISTINCT mso.master_product_id) as skus_count'),
                    DB::raw('SUM(mso.quantity) as total_quantity'),
                    DB::raw('MAX(mso.catalog_date) as latest_catalog_date'),
                ])
                ->whereIn('p.laboratory_id', $labIds)
                ->where('mso.quantity', '>', 0)
                ->where('mso.catalog_date', '>=', $cutoff)
                ->groupBy('p.laboratory_id', 'mso.master_supplier_id', 'mso.supplier_name')
                ->get();
        } catch (Throwable $e) {
            Log::warning('MasterLaboratoryService: error leyendo resumen de proveedores: ' . $e->getMessage());
            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $labId = (int) $row->laboratory_id;
            $skus = (int) ($row->skus_count ?? 0);

            if (!isset($result[$labId])) {
                $result[$labId] = [
                    'suppliers' => [],
                    'offers_count' => 0,
                ];
            }

            $result[$labId]['suppliers'][] = [
                'supplier_id' => (int) $row->master_supplier_id,
                'supplier_name' => (string) $row->supplier_name,
                'skus_count' => $skus,
                'quantity' => round((float) ($row->total_quantity ?? 0), 2),
                'catalog_date' => $row->latest_catalog_date ? substr((string) $row->latest_catalog_date, 0, 10) : null,
            ];
            $result[$labId]['offers_count'] += $skus;
        }

        foreach ($result as &$entry) {
            usort($entry['suppliers'], static function (array $a, array $b): int {
                return $b['skus_count'] <=> $a['skus_count'];
            });
        }

        return $result;
    }

    /**
     * Obtiene proveedores detallados con ofertas vigentes en master_supplier_offers para un laboratorio.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getDetailedSuppliersForLab(string $conn, int $laboratoryId): array
    {
        $summary = $this->getSuppliersSummaryForLabs($conn, [$laboratoryId]);
        return $summary[$laboratoryId]['suppliers'] ?? [];
    }

    /**
     * Obtiene vínculos directos supplier_laboratories desde master_catalog o las sucursales disponibles.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getDirectSupplierLinksForLab(string $conn, int $laboratoryId): array
    {
        $links = [];

        if (Schema::connection($conn)->hasTable('supplier_laboratories') && Schema::connection($conn)->hasTable('suppliers')) {
            try {
                $rows = DB::connection($conn)
                    ->table('supplier_laboratories as sl')
                    ->join('suppliers as s', 's.id', '=', 'sl.supplier_id')
                    ->select([
                        'sl.supplier_id',
                        's.name as supplier_name',
                        'sl.phone',
                    ])
                    ->where('sl.laboratory_id', $laboratoryId)
                    ->orderBy('s.name')
                    ->get();

                foreach ($rows as $row) {
                    $links[] = [
                        'supplier_id' => (int) $row->supplier_id,
                        'supplier_name' => (string) $row->supplier_name,
                        'phone' => $row->phone ? (string) $row->phone : null,
                        'source' => 'Catálogo Maestro',
                    ];
                }
            } catch (Throwable $e) {
                Log::warning('MasterLaboratoryService: error leyendo supplier_laboratories en master: ' . $e->getMessage());
            }
        }

        return $links;
    }

    /**
     * Limpia cachés relacionadas y propaga los cambios de laboratorios hacia todos los tenants.
     */
    private function clearCachesAndPropagate(): void
    {
        $this->forgetAggregationCache();
        try {
            ResourceService::clearLaboratoriesCache();
            $this->syncService->syncAllTenants();
        } catch (Throwable $e) {
            Log::warning('MasterLaboratoryService: aviso al propagar cambios a tenants: ' . $e->getMessage());
        }
    }

    /**
     * Invalida la caché de agregación por farmacias y listas de recursos.
     */
    private function forgetAggregationCache(): void
    {
        try {
            Cache::forget(self::BRANCH_AGG_CACHE_KEY);
            Cache::forget('resources.laboratories');
            Cache::forget('resources.laboratories.' . self::MASTER_CONN);
            Cache::forget('resources.laboratory_groups.' . self::MASTER_CONN);
        } catch (Throwable) {
            // Ignorar fallos de caché no críticos
        }
    }
}
