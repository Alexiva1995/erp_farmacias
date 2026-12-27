<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class MasterCatalogSupplierService
{
    public const DEFAULT_MAX_AGE_DAYS = 30;
    private const MASTER_CONN = 'master_catalog';

    /**
     * Adjunta la disponibilidad de proveedores del último catálogo vigente a cada producto maestro.
     *
     * @param iterable<\App\Models\Product> $products
     */
    public function attachSupplierAvailability(iterable $products, int $maxAgeDays = self::DEFAULT_MAX_AGE_DAYS): void
    {
        $productIds = [];
        foreach ($products as $product) {
            if (!empty($product->id)) {
                $productIds[] = (int) $product->id;
                $product->supplier_offers = [];
            }
        }

        if (empty($productIds)) {
            return;
        }

        $masterConn = $this->resolveMasterConnection();
        if ($masterConn === null || !$this->hasOffersTable($masterConn)) {
            return;
        }

        $cutoffDate = now()->subDays(max(1, $maxAgeDays))->toDateTimeString();

        try {
            $rows = DB::connection($masterConn)
                ->table('master_supplier_offers')
                ->select([
                    'master_product_id',
                    'master_supplier_id',
                    'supplier_name',
                    DB::raw('SUM(quantity) as total_quantity'),
                    DB::raw('MAX(catalog_date) as latest_catalog_date'),
                ])
                ->whereIn('master_product_id', array_values(array_unique($productIds)))
                ->where('quantity', '>', 0)
                ->where('catalog_date', '>=', $cutoffDate)
                ->groupBy('master_product_id', 'master_supplier_id', 'supplier_name')
                ->get();
        } catch (Throwable $e) {
            Log::warning('MasterCatalogSupplierService: error leyendo master_supplier_offers: ' . $e->getMessage());
            return;
        }

        $grouped = [];
        foreach ($rows as $row) {
            $pId = (int) $row->master_product_id;
            $grouped[$pId][] = [
                'supplier_id' => (int) $row->master_supplier_id,
                'supplier_name' => (string) $row->supplier_name,
                'quantity' => round((float) ($row->total_quantity ?? 0), 2),
                'catalog_date' => $row->latest_catalog_date ? substr((string) $row->latest_catalog_date, 0, 10) : null,
            ];
        }

        foreach ($products as $product) {
            $list = $grouped[(int) $product->id] ?? [];
            usort($list, static function (array $a, array $b): int {
                if ($b['quantity'] !== $a['quantity']) {
                    return $b['quantity'] <=> $a['quantity'];
                }
                return strcmp((string) $a['supplier_name'], (string) $b['supplier_name']);
            });
            $product->supplier_offers = $list;
        }
    }

    /**
     * Sincroniza en master_supplier_offers el último catálogo de un proveedor y formato desde una conexión origen.
     * Solo sobrescribe si la fecha del catálogo entrante es igual o más reciente que la registrada en Master.
     *
     * @return array{status: string, synced: int, catalog_date: ?string, supplier_name: ?string}
     */
    public function syncSupplierFormatFromConnection(
        string $sourceConn,
        int $localSupplierId,
        string $format = 'primary',
        string $sourceBranch = '',
        ?string $forcedCatalogDate = null,
        bool $force = false
    ): array {
        $masterConn = $this->resolveMasterConnection();
        if ($masterConn === null || !$this->ensureTable($masterConn)) {
            return ['status' => 'master_unavailable', 'synced' => 0, 'catalog_date' => null, 'supplier_name' => null];
        }

        if (!Schema::connection($sourceConn)->hasTable('suppliers') || !Schema::connection($sourceConn)->hasTable('product_suppliers')) {
            return ['status' => 'source_missing_tables', 'synced' => 0, 'catalog_date' => null, 'supplier_name' => null];
        }

        $localSupplierCols = ['id', 'name'];
        if (Schema::connection($sourceConn)->hasColumn('suppliers', 'rif')) {
            $localSupplierCols[] = 'rif';
        }

        $localSupplier = DB::connection($sourceConn)
            ->table('suppliers')
            ->select($localSupplierCols)
            ->where('id', $localSupplierId)
            ->first();

        if (!$localSupplier) {
            return ['status' => 'supplier_not_found', 'synced' => 0, 'catalog_date' => null, 'supplier_name' => null];
        }

        $supplierName = trim((string) ($localSupplier->name ?? ''));
        $supplierRif = isset($localSupplier->rif) ? trim((string) $localSupplier->rif) : null;

        $masterSupplier = $this->resolveMasterSupplier($masterConn, $supplierRif, $supplierName);
        if (!$masterSupplier) {
            return ['status' => 'master_supplier_not_found', 'synced' => 0, 'catalog_date' => null, 'supplier_name' => $supplierName];
        }

        $hasFormatCol = Schema::connection($sourceConn)->hasColumn('product_suppliers', 'catalog_format');
        $hasDeletedAtCol = Schema::connection($sourceConn)->hasColumn('product_suppliers', 'deleted_at');
        $hasIsActiveCol = Schema::connection($sourceConn)->hasColumn('product_suppliers', 'is_active');
        $hasCostUsdCol = Schema::connection($sourceConn)->hasColumn('product_suppliers', 'unit_cost_usd');
        $hasCostUsdDiscCol = Schema::connection($sourceConn)->hasColumn('product_suppliers', 'unit_cost_usd_with_discount');

        $normalizedFormat = $format !== '' ? $format : 'primary';

        $baseQuery = DB::connection($sourceConn)
            ->table('product_suppliers')
            ->where('supplier_id', $localSupplierId);

        if ($hasFormatCol) {
            $baseQuery->where('catalog_format', $normalizedFormat);
        }
        if ($hasDeletedAtCol) {
            $baseQuery->whereNull('deleted_at');
        }
        if ($hasIsActiveCol) {
            $baseQuery->where('is_active', true);
        }

        $maxDateRaw = (clone $baseQuery)->max('connection_date');
        $catalogDate = $this->normalizeCatalogDate($forcedCatalogDate ?: $maxDateRaw);

        if ($catalogDate === null) {
            return ['status' => 'no_catalog_data', 'synced' => 0, 'catalog_date' => null, 'supplier_name' => $supplierName];
        }

        $masterSupplierId = (int) $masterSupplier->id;
        $lockKey = "master_supplier_offers_sync_{$masterSupplierId}_{$normalizedFormat}";

        $result = ['status' => 'skipped_older', 'synced' => 0, 'catalog_date' => $catalogDate, 'supplier_name' => (string) $masterSupplier->name];

        $action = function () use (
            $masterConn,
            $masterSupplier,
            $masterSupplierId,
            $supplierRif,
            $normalizedFormat,
            $sourceBranch,
            $catalogDate,
            $force,
            $baseQuery,
            $hasCostUsdCol,
            $hasCostUsdDiscCol,
            &$result
        ): void {
            // Proteger contra sobrescribir un catálogo más reciente con uno más antiguo
            if (!$force) {
                $currentLatest = DB::connection($masterConn)
                    ->table('master_supplier_offers')
                    ->where('master_supplier_id', $masterSupplierId)
                    ->where('catalog_format', $normalizedFormat)
                    ->max('catalog_date');

                if ($currentLatest && Carbon::parse($catalogDate)->lt(Carbon::parse((string) $currentLatest))) {
                    $result['status'] = 'skipped_older';
                    return;
                }
            }

            $selectCols = [
                'barcode_match',
                'product_id',
                'quantity',
                'connection_date',
            ];
            if ($hasCostUsdCol) {
                $selectCols[] = 'unit_cost_usd';
            }
            if ($hasCostUsdDiscCol) {
                $selectCols[] = 'unit_cost_usd_with_discount';
            }

            // Leer únicamente las filas del último lote/fecha de conexión del proveedor+formato
            $sourceRows = (clone $baseQuery)
                ->select($selectCols)
                ->where('connection_date', '>=', Carbon::parse($catalogDate)->startOfDay()->toDateTimeString())
                ->get();

            if ($sourceRows->isEmpty()) {
                $result['status'] = 'empty_snapshot';
                return;
            }

            // Recolectar códigos de barras válidos para mapear contra master_catalog.products
            $barcodes = [];
            foreach ($sourceRows as $row) {
                $barcode = $this->normalizeBarcode($row->barcode_match ?? null);
                if ($barcode !== null) {
                    $barcodes[$barcode] = true;
                }
            }

            $barcodeToMasterId = [];
            if (!empty($barcodes)) {
                foreach (array_chunk(array_keys($barcodes), 1000) as $chunk) {
                    $matches = DB::connection($masterConn)
                        ->table('products')
                        ->select(['id', 'barcode'])
                        ->whereIn('barcode', $chunk)
                        ->get();

                    foreach ($matches as $m) {
                        $b = trim((string) $m->barcode);
                        if ($b !== '') {
                            $barcodeToMasterId[$b] = (int) $m->id;
                        }
                    }
                }
            }

            // Deduplicar por master_product_id conservando la mayor disponibilidad o fecha más reciente
            $now = now();
            $deduped = [];
            $resolvedRif = !empty($masterSupplier->rif) ? (string) $masterSupplier->rif : $supplierRif;

            foreach ($sourceRows as $row) {
                $barcode = $this->normalizeBarcode($row->barcode_match ?? null);
                $masterProductId = null;

                if ($barcode !== null && isset($barcodeToMasterId[$barcode])) {
                    $masterProductId = $barcodeToMasterId[$barcode];
                } elseif (!empty($row->product_id)) {
                    $masterProductId = (int) $row->product_id;
                }

                if (!$masterProductId || $masterProductId <= 0) {
                    continue;
                }

                $qty = max(0.0, (float) ($row->quantity ?? 0));
                $costUsd = $hasCostUsdCol && is_numeric($row->unit_cost_usd ?? null) ? (float) $row->unit_cost_usd : null;
                $costUsdDisc = $hasCostUsdDiscCol && is_numeric($row->unit_cost_usd_with_discount ?? null) ? (float) $row->unit_cost_usd_with_discount : null;

                if (!isset($deduped[$masterProductId]) || $qty > $deduped[$masterProductId]['quantity']) {
                    $deduped[$masterProductId] = [
                        'master_product_id' => $masterProductId,
                        'master_supplier_id' => $masterSupplierId,
                        'supplier_name' => (string) $masterSupplier->name,
                        'supplier_rif' => $resolvedRif ? mb_substr($resolvedRif, 0, 50) : null,
                        'catalog_format' => mb_substr($normalizedFormat, 0, 20),
                        'barcode' => $barcode,
                        'quantity' => round($qty, 2),
                        'unit_cost_usd' => $costUsd !== null ? round($costUsd, 4) : null,
                        'unit_cost_usd_with_discount' => $costUsdDisc !== null ? round($costUsdDisc, 4) : null,
                        'catalog_date' => $catalogDate,
                        'source_branch' => $sourceBranch !== '' ? mb_substr($sourceBranch, 0, 100) : null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            // Validar que los IDs usados como fallback realmente existan en master_catalog.products
            $allCandidateIds = array_keys($deduped);
            $validMasterIds = [];
            foreach (array_chunk($allCandidateIds, 1000) as $chunk) {
                $ids = DB::connection($masterConn)
                    ->table('products')
                    ->whereIn('id', $chunk)
                    ->pluck('id')
                    ->all();
                foreach ($ids as $id) {
                    $validMasterIds[(int) $id] = true;
                }
            }

            $rowsToInsert = [];
            foreach ($deduped as $mId => $payload) {
                if (isset($validMasterIds[$mId])) {
                    $rowsToInsert[] = $payload;
                }
            }

            if (empty($rowsToInsert)) {
                $result['status'] = 'no_matched_products';
                return;
            }

            // Reemplazo limpio por proveedor y formato en transacción para no arrastrar stock viejo
            DB::connection($masterConn)->transaction(function () use ($masterConn, $masterSupplierId, $normalizedFormat, $rowsToInsert): void {
                DB::connection($masterConn)
                    ->table('master_supplier_offers')
                    ->where('master_supplier_id', $masterSupplierId)
                    ->where('catalog_format', $normalizedFormat)
                    ->delete();

                foreach (array_chunk($rowsToInsert, 500) as $chunk) {
                    DB::connection($masterConn)
                        ->table('master_supplier_offers')
                        ->insertOrIgnore($chunk);
                }
            });

            $result['status'] = 'synced';
            $result['synced'] = count($rowsToInsert);
        };

        try {
            Cache::lock($lockKey, 60)->block(20, $action);
        } catch (Throwable) {
            $action();
        }

        return $result;
    }

    /**
     * Escanea todas las sucursales disponibles y consolida en master_supplier_offers el último catálogo
     * de cada combinación (proveedor, formato).
     *
     * @return array{branches_scanned: int, catalogs_found: int, catalogs_synced: int, rows_synced: int, skipped: int}
     */
    public function syncAllFromBranches(int $maxAgeDays = self::DEFAULT_MAX_AGE_DAYS, bool $force = false): array
    {
        $stats = [
            'branches_scanned' => 0,
            'catalogs_found' => 0,
            'catalogs_synced' => 0,
            'rows_synced' => 0,
            'skipped' => 0,
        ];

        $masterConn = $this->resolveMasterConnection();
        if ($masterConn === null || !$this->ensureTable($masterConn)) {
            return $stats;
        }

        $branchService = app(MasterCatalogBranchService::class);
        // Incluir sucursales excluidas del conteo de inventario porque product_suppliers sí debe leerse
        $branches = $branchService->getAvailableBranches(true);
        $cutoffDate = now()->subDays(max(1, $maxAgeDays))->toDateTimeString();

        // Elegir para cada (master_supplier_id, catalog_format) la sucursal con el catálogo más reciente
        $winners = [];

        foreach ($branches as $branch) {
            $connKey = (string) ($branch['conn_key'] ?? '');
            $branchName = (string) ($branch['name'] ?? $branch['id'] ?? $connKey);
            if ($connKey === '') {
                continue;
            }

            try {
                if (!Schema::connection($connKey)->hasTable('product_suppliers') || !Schema::connection($connKey)->hasTable('suppliers')) {
                    continue;
                }

                $stats['branches_scanned']++;

                $hasFormatCol = Schema::connection($connKey)->hasColumn('product_suppliers', 'catalog_format');
                $hasDeletedAtCol = Schema::connection($connKey)->hasColumn('product_suppliers', 'deleted_at');
                $hasIsActiveCol = Schema::connection($connKey)->hasColumn('product_suppliers', 'is_active');
                $hasRifCol = Schema::connection($connKey)->hasColumn('suppliers', 'rif');

                $summaryQuery = DB::connection($connKey)
                    ->table('product_suppliers')
                    ->select([
                        'supplier_id',
                        $hasFormatCol ? 'catalog_format' : DB::raw("'primary' as catalog_format"),
                        DB::raw('MAX(connection_date) as max_date'),
                    ])
                    ->where('connection_date', '>=', $cutoffDate)
                    ->groupBy($hasFormatCol ? ['supplier_id', 'catalog_format'] : ['supplier_id']);

                if ($hasDeletedAtCol) {
                    $summaryQuery->whereNull('deleted_at');
                }
                if ($hasIsActiveCol) {
                    $summaryQuery->where('is_active', true);
                }

                $summaries = $summaryQuery->get();
                if ($summaries->isEmpty()) {
                    continue;
                }

                $supplierIds = $summaries->pluck('supplier_id')->unique()->values()->all();
                $supCols = $hasRifCol ? ['id', 'name', 'rif'] : ['id', 'name'];
                $suppliersMap = DB::connection($connKey)
                    ->table('suppliers')
                    ->select($supCols)
                    ->whereIn('id', $supplierIds)
                    ->get()
                    ->keyBy('id');

                foreach ($summaries as $row) {
                    $localSup = $suppliersMap->get($row->supplier_id);
                    if (!$localSup) {
                        continue;
                    }

                    $catalogDate = $this->normalizeCatalogDate($row->max_date ?? null);
                    if ($catalogDate === null) {
                        continue;
                    }

                    $masterSup = $this->resolveMasterSupplier(
                        $masterConn,
                        $hasRifCol ? ($localSup->rif ?? null) : null,
                        (string) ($localSup->name ?? '')
                    );

                    if (!$masterSup) {
                        continue;
                    }

                    $format = !empty($row->catalog_format) ? (string) $row->catalog_format : 'primary';
                    $winnerKey = "{$masterSup->id}|{$format}";

                    if (!isset($winners[$winnerKey]) || Carbon::parse($catalogDate)->gt(Carbon::parse($winners[$winnerKey]['catalog_date']))) {
                        $winners[$winnerKey] = [
                            'conn_key' => $connKey,
                            'branch_name' => $branchName,
                            'local_supplier_id' => (int) $row->supplier_id,
                            'format' => $format,
                            'catalog_date' => $catalogDate,
                        ];
                    }
                }
            } catch (Throwable $e) {
                Log::warning("MasterCatalogSupplierService: error escaneando sucursal '{$connKey}': " . $e->getMessage());
            }
        }

        $stats['catalogs_found'] = count($winners);

        foreach ($winners as $winner) {
            $syncResult = $this->syncSupplierFormatFromConnection(
                sourceConn: $winner['conn_key'],
                localSupplierId: $winner['local_supplier_id'],
                format: $winner['format'],
                sourceBranch: $winner['branch_name'],
                forcedCatalogDate: $winner['catalog_date'],
                force: $force
            );

            if ($syncResult['status'] === 'synced') {
                $stats['catalogs_synced']++;
                $stats['rows_synced'] += $syncResult['synced'];
            } else {
                $stats['skipped']++;
            }
        }

        return $stats;
    }

    /**
     * Homologa un proveedor local contra master_catalog.suppliers por RIF normalizado o nombre.
     */
    protected function resolveMasterSupplier(string $masterConn, ?string $rif, string $name): ?object
    {
        if (!Schema::connection($masterConn)->hasTable('suppliers')) {
            return null;
        }

        $hasRifCol = Schema::connection($masterConn)->hasColumn('suppliers', 'rif');
        $selectCols = $hasRifCol ? ['id', 'name', 'rif'] : ['id', 'name'];

        $normalizedRif = $this->normalizeRif($rif);
        if ($hasRifCol && $normalizedRif !== '') {
            $byRif = DB::connection($masterConn)
                ->table('suppliers')
                ->select($selectCols)
                ->whereRaw("UPPER(REPLACE(REPLACE(REPLACE(COALESCE(rif, ''), '-', ''), ' ', ''), '.', '')) = ?", [$normalizedRif])
                ->first();

            if ($byRif) {
                return $byRif;
            }
        }

        $cleanName = trim($name);
        if ($cleanName !== '') {
            return DB::connection($masterConn)
                ->table('suppliers')
                ->select($selectCols)
                ->whereRaw('UPPER(TRIM(name)) = ?', [mb_strtoupper($cleanName)])
                ->first();
        }

        return null;
    }

    /**
     * Garantiza que la tabla master_supplier_offers exista en la conexión master_catalog.
     */
    public function ensureTable(?string $masterConn = null): bool
    {
        $conn = $masterConn ?: $this->resolveMasterConnection();
        if ($conn === null) {
            return false;
        }

        if ($this->hasOffersTable($conn)) {
            return true;
        }

        try {
            Schema::connection($conn)->create('master_supplier_offers', function ($table) {
                $table->id();
                $table->unsignedBigInteger('master_product_id')->index();
                $table->unsignedBigInteger('master_supplier_id')->index();
                $table->string('supplier_name', 255);
                $table->string('supplier_rif', 50)->nullable();
                $table->string('catalog_format', 20)->default('primary');
                $table->string('barcode', 100)->nullable()->index();
                $table->decimal('quantity', 14, 2)->default(0);
                $table->decimal('unit_cost_usd', 14, 4)->nullable();
                $table->decimal('unit_cost_usd_with_discount', 14, 4)->nullable();
                $table->dateTime('catalog_date')->index();
                $table->string('source_branch', 100)->nullable();
                $table->timestamps();

                $table->unique(
                    ['master_product_id', 'master_supplier_id', 'catalog_format'],
                    'mso_prod_sup_fmt_unique'
                );
                $table->index(
                    ['master_supplier_id', 'catalog_format', 'catalog_date'],
                    'mso_sup_fmt_date_idx'
                );
                $table->index(
                    ['master_product_id', 'catalog_date', 'quantity'],
                    'mso_prod_date_qty_idx'
                );
            });

            return true;
        } catch (Throwable $e) {
            Log::warning('MasterCatalogSupplierService: no se pudo crear master_supplier_offers: ' . $e->getMessage());
            return false;
        }
    }

    private function hasOffersTable(string $masterConn): bool
    {
        try {
            return Schema::connection($masterConn)->hasTable('master_supplier_offers');
        } catch (Throwable) {
            return false;
        }
    }

    private function resolveMasterConnection(): ?string
    {
        if (!config('database.connections.' . self::MASTER_CONN)) {
            return null;
        }

        try {
            if (Schema::connection(self::MASTER_CONN)->hasTable('products')) {
                return self::MASTER_CONN;
            }
        } catch (Throwable $e) {
            Log::debug('MasterCatalogSupplierService: master_catalog no disponible', [
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    private function normalizeRif(?string $rif): string
    {
        if ($rif === null) {
            return '';
        }

        return strtoupper(preg_replace('/[\s\-.]/', '', $rif) ?? '');
    }

    private function normalizeBarcode(mixed $raw): ?string
    {
        $barcode = trim((string) $raw);
        if ($barcode === '' || preg_match('/^\d{8,14}$/', $barcode) !== 1) {
            return null;
        }

        if (preg_match('/^(\d)\1+$/', $barcode) === 1) {
            return null;
        }

        return $barcode;
    }

    private function normalizeCatalogDate(mixed $raw): ?string
    {
        if (empty($raw)) {
            return null;
        }

        try {
            return Carbon::parse((string) $raw)->toDateTimeString();
        } catch (Throwable) {
            return null;
        }
    }
}
