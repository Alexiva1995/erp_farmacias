<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class MasterCatalogBranchService
{
    /**
     * Adjunta las sucursales donde cada producto está activo.
     *
     * @param iterable<\App\Models\Product> $products
     */
    public function attachActiveBranches(iterable $products): void
    {
        $productIds = [];
        $barcodeMap = [];

        foreach ($products as $p) {
            if (!empty($p->id)) {
                $id = (int) $p->id;
                $productIds[] = $id;
                $p->active_branches = [];

                $barcode = trim((string) ($p->barcode ?? ''));
                if ($barcode !== '') {
                    $barcodeMap[$barcode] = $id;
                }
            }
        }

        if (empty($productIds)) {
            return;
        }

        $branches = $this->getAvailableBranches();
        if (empty($branches)) {
            return;
        }

        $productBranches = [];
        $barcodes = array_keys($barcodeMap);

        foreach ($branches as $branch) {
            $connKey = $branch['conn_key'];

            try {
                if (!Schema::connection($connKey)->hasTable('products')) {
                    continue;
                }

                $hasIsActive = Schema::connection($connKey)->hasColumn('products', 'is_active');
                $hasDeletedAt = Schema::connection($connKey)->hasColumn('products', 'deleted_at');
                $hasIsPending = Schema::connection($connKey)->hasColumn('products', 'is_pending_approval');
                $hasBarcode = !empty($barcodes) && Schema::connection($connKey)->hasColumn('products', 'barcode');
                $hasLotsTable = Schema::connection($connKey)->hasTable('product_lots');
                $hasLotStatus = $hasLotsTable && Schema::connection($connKey)->hasColumn('product_lots', 'status');

                $query = DB::connection($connKey)->table('products');

                if ($hasDeletedAt) {
                    $query->whereNull('deleted_at');
                }

                if ($hasIsPending) {
                    $query->where(function ($q) {
                        $q->where('is_pending_approval', 0)->orWhereNull('is_pending_approval');
                    });
                }

                $query->where(function ($q) use ($productIds, $barcodes, $hasBarcode) {
                    $q->whereIn('id', $productIds);
                    if ($hasBarcode && !empty($barcodes)) {
                        $q->orWhereIn('barcode', $barcodes);
                    }
                });

                $selectCols = ['id'];
                if ($hasBarcode) {
                    $selectCols[] = 'barcode';
                }
                if ($hasIsActive) {
                    $selectCols[] = 'is_active';
                }

                $rows = $query->select($selectCols)->get();
                if ($rows->isEmpty()) {
                    continue;
                }

                // Mapear qué IDs locales corresponden a cada ID maestro en esta sucursal
                $localToMaster = [];
                $matchedMasterState = [];

                foreach ($rows as $row) {
                    $rId = (int) $row->id;
                    $isRowActive = !$hasIsActive || $row->is_active === null || (bool) $row->is_active;

                    $matchedIds = [];
                    if (in_array($rId, $productIds, true)) {
                        $matchedIds[] = $rId;
                    }

                    if ($hasBarcode && !empty($row->barcode)) {
                        $b = trim((string) $row->barcode);
                        if (isset($barcodeMap[$b])) {
                            $matchedIds[] = $barcodeMap[$b];
                        }
                    }

                    foreach (array_unique($matchedIds) as $mId) {
                        $localToMaster[$rId][] = $mId;
                        if (!isset($matchedMasterState[$mId])) {
                            $matchedMasterState[$mId] = [
                                'is_active' => $isRowActive,
                                'stock' => 0.0,
                            ];
                        } elseif ($isRowActive) {
                            $matchedMasterState[$mId]['is_active'] = true;
                        }
                    }
                }

                // Obtener el stock disponible por producto local desde product_lots
                if ($hasLotsTable && !empty($localToMaster)) {
                    $localIds = array_keys($localToMaster);
                    $lotQuery = DB::connection($connKey)->table('product_lots')
                        ->select(['product_id', DB::raw('SUM(quantity) as total_qty')])
                        ->whereIn('product_id', $localIds);

                    if ($hasLotStatus) {
                        $lotQuery->where('status', 'available');
                    }

                    $lotRows = $lotQuery->groupBy('product_id')->get();
                    foreach ($lotRows as $lotRow) {
                        $lId = (int) $lotRow->product_id;
                        $qty = (float) ($lotRow->total_qty ?? 0);
                        foreach ($localToMaster[$lId] ?? [] as $mId) {
                            $matchedMasterState[$mId]['stock'] += $qty;
                        }
                    }
                }

                foreach ($matchedMasterState as $mId => $state) {
                    $productBranches[$mId][] = [
                        'id' => $branch['id'],
                        'name' => $branch['name'],
                        'stock' => round((float) $state['stock'], 2),
                        'is_active' => (bool) $state['is_active'],
                    ];
                }
            } catch (\Throwable $e) {
                Log::warning("MasterCatalogBranchService: no se pudieron consultar sucursales en '{$connKey}': " . $e->getMessage());
                continue;
            }
        }

        foreach ($products as $p) {
            $list = $productBranches[(int) $p->id] ?? [];
            usort($list, static function (array $a, array $b): int {
                if ($b['stock'] !== $a['stock']) {
                    return $b['stock'] <=> $a['stock'];
                }
                return strcmp((string) $a['name'], (string) $b['name']);
            });
            $p->active_branches = $list;
        }
    }

    public const CACHE_KEY_DEFAULT = 'master_catalog_active_branches_list_v8';
    public const CACHE_KEY_ALL = 'master_catalog_active_branches_list_all_v8';

    /**
     * Invalida la caché de sucursales disponibles para reflejar cambios de configuración inmediatamente.
     */
    public static function forgetCache(): void
    {
        Cache::forget(self::CACHE_KEY_DEFAULT);
        Cache::forget(self::CACHE_KEY_ALL);
    }

    /**
     * Detecta y configura las conexiones de todas las sucursales conocidas
     * (base local, bases hermanas en VPS y tenants multi-empresa).
     *
     * @param bool $includeExcluded Si es true, incluye sucursales excluidas del conteo de inventario/stock (ej. para sincronizar product_suppliers).
     * @return array<int, array{id: string, name: string, conn_key: string, database?: string|null, env?: string|null}>
     */
    public function getAvailableBranches(bool $includeExcluded = false): array
    {
        $centralConn = config('tenancy.database.central_connection', 'mysql');
        $cacheKey = $includeExcluded ? self::CACHE_KEY_ALL : self::CACHE_KEY_DEFAULT;

        $branches = Cache::remember($cacheKey, 300, function () use ($centralConn, $includeExcluded) {
            $branches = [];
            $configuredDatabases = [];

            $localDb = config("database.connections.{$centralConn}.database");

            // 1. Sucursal local / actual (ej. Farmacia BS o Zorca según el dominio)
            if (!empty($localDb) && $localDb !== 'tovaerp_master') {
                $localName = $this->resolveBranchName($centralConn, $localDb);
                $branches[] = [
                    'id' => $localDb,
                    'name' => $localName,
                    'conn_key' => $centralConn,
                    'database' => $localDb,
                    'env' => null,
                ];
                $configuredDatabases[$localDb] = true;
            }

            // 2. Tenants registrados en la base central actual
            try {
                if (Schema::connection($centralConn)->hasTable('tenants')) {
                    $tenantsQuery = DB::connection($centralConn)->table('tenants');
                    if (Schema::connection($centralConn)->hasColumn('tenants', 'deleted_at')) {
                        $tenantsQuery->whereNull('deleted_at');
                    }
                    if (!$includeExcluded && Schema::connection($centralConn)->hasColumn('tenants', 'is_demo')) {
                        $tenantsQuery->where(function ($q) {
                            $q->whereNull('is_demo')->orWhere('is_demo', false);
                        });
                    }
                    if (!$includeExcluded && Schema::connection($centralConn)->hasColumn('tenants', 'exclude_from_inventory_count')) {
                        $tenantsQuery->where(function ($q) {
                            $q->whereNull('exclude_from_inventory_count')->orWhere('exclude_from_inventory_count', false);
                        });
                    }
                    $tenants = $tenantsQuery->get();
                    $prefix = config('tenancy.database.prefix', 'tovaerp_tenant_');
                    $suffix = config('tenancy.database.suffix', '');

                    foreach ($tenants as $t) {
                        $data = json_decode((string) ($t->data ?? '{}'), true) ?: [];
                        if (!$includeExcluded && $this->shouldExcludeFromInventoryCount($t, $data)) {
                            continue;
                        }
                        $tDb = !empty($data['tenancy_db_name'])
                            ? (string) $data['tenancy_db_name']
                            : ($prefix . $t->id . $suffix);
                        if (!isset($configuredDatabases[$tDb])) {
                            $connKey = 'branch_t_' . preg_replace('/[^a-zA-Z0-9_]/', '_', (string) $t->id);
                            if ($this->configureConnection($connKey, $tDb, null, $centralConn)) {
                                $branchName = !empty($t->company_name)
                                    ? (string) $t->company_name
                                    : ($data['company_name'] ?? $data['name'] ?? ucfirst((string) $t->id));
                                $branches[] = [
                                    'id' => (string) $t->id,
                                    'name' => $branchName,
                                    'conn_key' => $connKey,
                                    'database' => $tDb,
                                    'env' => null,
                                ];
                                $configuredDatabases[$tDb] = true;
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('MasterCatalogBranchService: error leyendo tenants centrales: ' . $e->getMessage());
            }

            // 3. Cuentas hermanas configuradas opcionalmente vía config('catalog.sibling_envs')
            $configuredSiblings = (array) config('catalog.sibling_envs', []);
            $siblingNames = [
                'farmaciabs_erp2' => 'Farmacia BS',
                'tovaerp_zorca' => 'Zorca Salud',
            ];
            $siblingConfigs = [];
            foreach ($configuredSiblings as $dbName => $envPath) {
                if (is_string($envPath) && trim($envPath) !== '') {
                    $siblingConfigs[$dbName] = [
                        'env' => $envPath,
                        'name' => $siblingNames[$dbName] ?? ucfirst((string) $dbName),
                    ];
                }
            }

            foreach ($siblingConfigs as $dbName => $info) {
                if (isset($configuredDatabases[$dbName])) {
                    continue;
                }

                $connKey = 'branch_sib_' . $dbName;
                if ($this->configureConnection($connKey, $dbName, $info['env'], $centralConn)) {
                    $branches[] = [
                        'id' => $dbName,
                        'name' => $info['name'],
                        'conn_key' => $connKey,
                        'database' => $dbName,
                        'env' => $info['env'],
                    ];
                    $configuredDatabases[$dbName] = true;

                    // Si esta cuenta hermana tiene la tabla tenants, leer sus tenants también
                    try {
                        if (Schema::connection($connKey)->hasTable('tenants')) {
                            $sTenantsQuery = DB::connection($connKey)->table('tenants');
                            if (Schema::connection($connKey)->hasColumn('tenants', 'deleted_at')) {
                                $sTenantsQuery->whereNull('deleted_at');
                            }
                            if (!$includeExcluded && Schema::connection($connKey)->hasColumn('tenants', 'is_demo')) {
                                $sTenantsQuery->where(function ($q) {
                                    $q->whereNull('is_demo')->orWhere('is_demo', false);
                                });
                            }
                            if (!$includeExcluded && Schema::connection($connKey)->hasColumn('tenants', 'exclude_from_inventory_count')) {
                                $sTenantsQuery->where(function ($q) {
                                    $q->whereNull('exclude_from_inventory_count')->orWhere('exclude_from_inventory_count', false);
                                });
                            }
                            $sTenants = $sTenantsQuery->get();
                            $prefix = 'tovaerp_tenant_';

                            foreach ($sTenants as $st) {
                                $stData = json_decode((string) ($st->data ?? '{}'), true) ?: [];
                                if (!$includeExcluded && $this->shouldExcludeFromInventoryCount($st, $stData)) {
                                    continue;
                                }
                                $stDb = !empty($stData['tenancy_db_name'])
                                    ? (string) $stData['tenancy_db_name']
                                    : ($prefix . $st->id);
                                if (!isset($configuredDatabases[$stDb])) {
                                    $stConnKey = 'branch_st_' . preg_replace('/[^a-zA-Z0-9_]/', '_', (string) $st->id);
                                    if ($this->configureConnection($stConnKey, $stDb, $info['env'], $centralConn)) {
                                        $stName = !empty($st->company_name)
                                            ? (string) $st->company_name
                                            : ($stData['company_name'] ?? $stData['name'] ?? ucfirst((string) $st->id));
                                        $branches[] = [
                                            'id' => (string) $st->id,
                                            'name' => $stName,
                                            'conn_key' => $stConnKey,
                                            'database' => $stDb,
                                            'env' => $info['env'],
                                        ];
                                        $configuredDatabases[$stDb] = true;
                                    }
                                }
                            }
                        }
                    } catch (\Throwable $e) {
                        Log::warning("MasterCatalogBranchService: error leyendo tenants en '{$connKey}': " . $e->getMessage());
                    }
                }
            }

            // 4. Entornos locales de prueba (si no hay sucursales detectadas en VPS)
            if (count($branches) <= 1) {
                $testDbs = [
                    'farmaciabs' => 'Farmacia BS',
                    'fama' => 'Fama',
                    'kolo' => 'Kolo',
                    'victoria' => 'Victoria',
                    'minimarket' => 'Minimarket',
                ];

                foreach ($testDbs as $tDb => $tName) {
                    if (isset($configuredDatabases[$tDb])) {
                        continue;
                    }

                    $testConn = 'branch_local_' . $tDb;
                    if ($this->configureConnection($testConn, $tDb, null, $centralConn)) {
                        $branches[] = [
                            'id' => $tDb,
                            'name' => $tName,
                            'conn_key' => $testConn,
                            'database' => $tDb,
                            'env' => null,
                        ];
                        $configuredDatabases[$tDb] = true;
                    }
                }
            }

            return $branches;
        });

        // Garantizar que las conexiones dinámicas estén registradas en config() en cada request,
        // ya que Cache::remember() solo persiste metadatos y no la configuración en memoria de PHP.
        foreach ($branches as $branch) {
            $connKey = $branch['conn_key'] ?? '';
            $database = $branch['database'] ?? '';
            if ($connKey === '' || $connKey === $centralConn || $database === '') {
                continue;
            }

            if (!config("database.connections.{$connKey}")) {
                $this->registerConnectionConfig($connKey, $database, $branch['env'] ?? null, $centralConn);
            }
        }

        return $branches;
    }

    /**
     * Registra en tiempo de ejecución la configuración de una conexión dinámica
     * sin abrir conexión PDO (útil al reconstruir conexiones desde caché).
     */
    protected function registerConnectionConfig(
        string $connKey,
        string $databaseName,
        ?string $envPath,
        string $baseConn
    ): bool {
        $baseConfig = config("database.connections.{$baseConn}") ?? config('database.connections.mysql');
        if (!is_array($baseConfig)) {
            return false;
        }

        $cfg = $baseConfig;
        $cfg['database'] = $databaseName;

        // Intentar primero con credenciales del .env hermano si existe
        if (!empty($envPath) && is_readable($envPath)) {
            $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach ($lines as $line) {
                if (str_starts_with(trim($line), 'DB_USERNAME=')) {
                    $cfg['username'] = trim(explode('=', $line, 2)[1] ?? '', " \t\n\r\0\x0B\"'");
                }
                if (str_starts_with(trim($line), 'DB_PASSWORD=')) {
                    $cfg['password'] = trim(explode('=', $line, 2)[1] ?? '', " \t\n\r\0\x0B\"'");
                }
                if (str_starts_with(trim($line), 'DB_HOST=')) {
                    $cfg['host'] = trim(explode('=', $line, 2)[1] ?? '', " \t\n\r\0\x0B\"'");
                }
            }
        }

        config(["database.connections.{$connKey}" => $cfg]);

        return true;
    }

    /**
     * Resuelve el nombre amigable de una base de datos o instalación.
     */
    protected function resolveBranchName(string $conn, string $dbName): string
    {
        try {
            if (Schema::connection($conn)->hasTable('general_settings')) {
                $appName = DB::connection($conn)->table('general_settings')->value('app_name');
                if (!empty($appName)) {
                    return (string) $appName;
                }
            }
        } catch (\Throwable) {
        }

        return match ($dbName) {
            'farmaciabs', 'farmaciabs_erp2' => 'Farmacia BS',
            'tovaerp_zorca'                 => 'Zorca Salud',
            'minimarket'                     => 'Minimarket Central',
            default                          => ucfirst(str_replace(['tovaerp_tenant_', 'tovaerp_', '_'], ['', '', ' '], $dbName)),
        };
    }

    /**
     * Determina si un registro de tenant debe excluirse del conteo de inventario/stock
     * (por bandera exclude_from_inventory_count, is_demo o identificador/nombre demo).
     *
     * @param array<string, mixed> $data
     */
    protected function shouldExcludeFromInventoryCount(object $tenant, array $data = []): bool
    {
        if (!empty($tenant->exclude_from_inventory_count)) {
            return true;
        }

        if (!empty($tenant->is_demo)) {
            return true;
        }

        if (strtolower(trim((string) ($tenant->id ?? ''))) === 'demo') {
            return true;
        }

        $name = strtolower(trim((string) ($tenant->company_name ?? $data['company_name'] ?? $data['name'] ?? '')));

        return $name !== '' && str_contains($name, 'demo');
    }

    /**
     * Configura y valida una conexión dinámica a base de datos.
     */
    protected function configureConnection(
        string $connKey,
        string $databaseName,
        ?string $envPath,
        string $baseConn
    ): bool {
        if (!$this->registerConnectionConfig($connKey, $databaseName, $envPath, $baseConn)) {
            return false;
        }

        DB::purge($connKey);

        try {
            DB::connection($connKey)->getPdo();
            return true;
        } catch (\Throwable) {
            // Reintentar con credenciales base por si comparte usuario
            if (!empty($envPath)) {
                $baseConfig = config("database.connections.{$baseConn}") ?? config('database.connections.mysql');
                $cfg = $baseConfig;
                $cfg['database'] = $databaseName;
                config(["database.connections.{$connKey}" => $cfg]);
                DB::purge($connKey);
                try {
                    DB::connection($connKey)->getPdo();
                    return true;
                } catch (\Throwable) {
                }
            }
        }

        return false;
    }
}
