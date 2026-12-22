<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Models\Supplier;
use App\Models\Tenant;
use App\Services\Suppliers\DemoProductSupplierSyncService;
use App\Services\Suppliers\SupplierMasterSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DemoMasterSyncService
{
    public function __construct(
        private readonly DemoProductSupplierSyncService $demoContextService,
        private readonly SupplierMasterSyncService $supplierMasterSyncService,
    ) {
    }

    /**
     * Verifica si el contexto actual corresponde al tenant Demo.
     */
    public function isDemoContext(?string $host = null): bool
    {
        return $this->demoContextService->isDemoContext($host);
    }

    /**
     * Sincroniza todos los productos del catálogo Master hacia el tenant Demo.
     *
     * @return array{inserted: int, skipped: int, total_master: int}
     */
    public function syncProductsFromMaster(): array
    {
        $masterConn = $this->supplierMasterSyncService->getMasterConnectionName();
        if ($masterConn === null || !Schema::connection($masterConn)->hasTable('products')) {
            \Illuminate\Support\Facades\Log::warning('DemoMasterSyncService::syncProductsFromMaster: conexión master_catalog no disponible.');
            throw new \RuntimeException('No se encontró la tabla products en el catálogo Master.');
        }

        // Mapear catálogos auxiliares del Master hacia Demo por nombre normalizado
        $labMap = $this->syncLookupTable($masterConn, 'laboratories');
        $catMap = $this->syncLookupTable($masterConn, 'categories');
        $originMap = $this->syncLookupTable($masterConn, 'origins');
        $groupMap = $this->syncLookupTable($masterConn, 'groups');

        $demoColumns = array_flip(Schema::getColumnListing('products'));
        $masterColumns = Schema::connection($masterConn)->getColumnListing('products');

        // Columnas seguras a copiar si existen en ambas tablas
        $excludedCols = ['id', 'created_at', 'updated_at', 'deleted_at'];
        $copyableCols = array_values(array_filter(
            $masterColumns,
            fn (string $col) => isset($demoColumns[$col]) && !in_array($col, $excludedCols, true)
        ));

        // Índices en memoria de productos existentes en Demo para evitar duplicados y N+1
        $existingBarcodes = [];
        $existingNames = [];
        DB::table('products')
            ->select(['id', 'barcode', 'name'])
            ->orderBy('id')
            ->chunk(1000, function ($rows) use (&$existingBarcodes, &$existingNames) {
                foreach ($rows as $row) {
                    $barcode = trim((string) ($row->barcode ?? ''));
                    if ($barcode !== '') {
                        $existingBarcodes[$barcode] = true;
                    }
                    $nameKey = mb_strtolower(trim((string) ($row->name ?? '')));
                    if ($nameKey !== '') {
                        $existingNames[$nameKey] = true;
                    }
                }
            });

        $inserted = 0;
        $skipped = 0;
        $totalMaster = 0;
        $now = now();

        $query = DB::connection($masterConn)->table('products');
        if (in_array('deleted_at', $masterColumns, true)) {
            $query->whereNull('deleted_at');
        }

        $query->select(array_merge(['id'], $copyableCols))
            ->orderBy('id')
            ->chunk(500, function ($rows) use (
                $copyableCols,
                $labMap,
                $catMap,
                $originMap,
                $groupMap,
                &$existingBarcodes,
                &$existingNames,
                &$inserted,
                &$skipped,
                &$totalMaster,
                $now
            ) {
                $batch = [];

                foreach ($rows as $row) {
                    $totalMaster++;
                    $barcode = trim((string) ($row->barcode ?? ''));
                    $name = trim((string) ($row->name ?? ''));
                    $nameKey = mb_strtolower($name);

                    if ($name === '' || $name === '.') {
                        $skipped++;
                        continue;
                    }

                    if (($barcode !== '' && isset($existingBarcodes[$barcode])) || isset($existingNames[$nameKey])) {
                        $skipped++;
                        continue;
                    }

                    $record = [];
                    foreach ($copyableCols as $col) {
                        $record[$col] = $row->{$col};
                    }

                    if (array_key_exists('laboratory_id', $record) && !empty($record['laboratory_id'])) {
                        $record['laboratory_id'] = $labMap[(int) $record['laboratory_id']] ?? null;
                    }
                    if (array_key_exists('category_id', $record) && !empty($record['category_id'])) {
                        $record['category_id'] = $catMap[(int) $record['category_id']] ?? null;
                    }
                    if (array_key_exists('origin_id', $record) && !empty($record['origin_id'])) {
                        $record['origin_id'] = $originMap[(int) $record['origin_id']] ?? null;
                    }
                    if (array_key_exists('group_id', $record) && !empty($record['group_id'])) {
                        $record['group_id'] = $groupMap[(int) $record['group_id']] ?? null;
                    }

                    $record['created_at'] = $now;
                    $record['updated_at'] = $now;

                    $batch[] = $record;

                    if ($barcode !== '') {
                        $existingBarcodes[$barcode] = true;
                    }
                    $existingNames[$nameKey] = true;
                }

                if (!empty($batch)) {
                    DB::table('products')->insert($batch);
                    $inserted += count($batch);
                }
            });

        return [
            'inserted' => $inserted,
            'skipped' => $skipped,
            'total_master' => $totalMaster,
        ];
    }

    /**
     * Sincroniza todos los proveedores del catálogo Master hacia el tenant Demo.
     *
     * @return array{created: int, updated: int, total_master: int}
     */
    public function syncSuppliersFromMaster(): array
    {
        $masterConn = $this->supplierMasterSyncService->getMasterConnectionName();
        if ($masterConn === null || !Schema::connection($masterConn)->hasTable('suppliers')) {
            \Illuminate\Support\Facades\Log::warning('DemoMasterSyncService::syncSuppliersFromMaster: conexión master_catalog no disponible.');
            throw new \RuntimeException('No se encontró la tabla suppliers en el catálogo Master.');
        }

        $demoColumns = array_flip(Schema::getColumnListing('suppliers'));
        $masterColumns = Schema::connection($masterConn)->getColumnListing('suppliers');

        $desiredCols = [
            'name',
            'logo_url',
            'social_reason',
            'rif',
            'sales_phone',
            'collections_phone',
            'payment_email',
            'credit_days',
            'dispatch_days',
            'order_days',
            'payment_method',
            'cash_payment',
            'charges_igtf',
            'rating',
            'address',
            'is_indexed',
            'is_fiscal',
            'type',
            'business_types',
            'comparator_discount_mode',
            'is_active',
        ];

        $selectCols = array_values(array_filter(
            $desiredCols,
            fn (string $col) => in_array($col, $masterColumns, true) && isset($demoColumns[$col])
        ));

        $query = DB::connection($masterConn)->table('suppliers')->select($selectCols);
        if (in_array('deleted_at', $masterColumns, true)) {
            $query->whereNull('deleted_at');
        }
        $masterSuppliers = $query->get();

        $created = 0;
        $updated = 0;

        foreach ($masterSuppliers as $mSup) {
            $rif = trim((string) ($mSup->rif ?? ''));
            $name = trim((string) ($mSup->name ?? ''));
            if ($name === '') {
                continue;
            }

            $existing = null;
            if ($rif !== '') {
                $existing = Supplier::withTrashed()->where('rif', $rif)->first();
            }
            if (!$existing) {
                $existing = Supplier::withTrashed()
                    ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                    ->first();
            }

            $payload = [];
            foreach ($selectCols as $col) {
                $payload[$col] = $mSup->{$col};
            }
            if (isset($demoColumns['is_active'])) {
                $payload['is_active'] = true;
            }

            if ($existing) {
                if ($existing->trashed()) {
                    $existing->restore();
                }
                $existing->update($payload);
                $updated++;
            } else {
                Supplier::create($payload);
                $created++;
            }
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'total_master' => $masterSuppliers->count(),
        ];
    }

    /**
     * Copia todas las facturas pendientes (por pagar) desde un tenant real (ej. farmaciabs) hacia Demo.
     *
     * @return array{source_tenant: string, inserted: int, skipped: int}
     */
    public function syncPendingInvoicesFromTenant(string $sourceHint = 'farmaciabs'): array
    {
        $demoTenant = tenant();
        if (!$demoTenant) {
            throw new \RuntimeException('No hay un tenant activo inicializado.');
        }

        $demoTenantId = (string) $demoTenant->getTenantKey();
        $sourceTenant = $this->resolveSourceTenant($sourceHint, $demoTenantId);
        $useCentralSource = !$sourceTenant && $this->isCentralSourceHint($sourceHint);

        if (!$sourceTenant && !$useCentralSource) {
            throw new \RuntimeException("No se encontró el tenant origen '{$sourceHint}'.");
        }

        $sourceInvoices = [];
        $sourceSuppliersById = [];
        $sourceLabel = $sourceTenant ? (string) $sourceTenant->getTenantKey() : 'farmaciabs (central)';

        $collectCallback = function (?string $connection = null) use (&$sourceInvoices, &$sourceSuppliersById) {
            $schema = $connection ? Schema::connection($connection) : Schema::getFacadeRoot();
            $dbConn = $connection ? DB::connection($connection) : DB::getFacadeRoot();

            if (!$schema->hasTable('invoices') || !$schema->hasTable('suppliers')) {
                return;
            }

            $sourceInvoices = $dbConn->table('invoices')
                ->where('status', 'pending')
                ->where('invoice_number', 'NOT LIKE', 'ND%')
                ->get()
                ->all();

            $supplierIds = array_values(array_unique(array_filter(array_map(
                fn ($inv) => $inv->supplier_id ?? null,
                $sourceInvoices
            ))));

            if (!empty($supplierIds)) {
                $suppliers = $dbConn->table('suppliers')
                    ->whereIn('id', $supplierIds)
                    ->get();

                foreach ($suppliers as $sup) {
                    $sourceSuppliersById[(int) $sup->id] = $sup;
                }
            }
        };

        if ($sourceTenant) {
            $sourceTenant->run(fn () => $collectCallback(null));
        } else {
            $centralConn = config('tenancy.database.central_connection', 'mysql');
            $collectCallback($centralConn);
        }

        if (empty($sourceInvoices)) {
            return [
                'source_tenant' => $sourceLabel,
                'inserted' => 0,
                'skipped' => 0,
            ];
        }

        // Asegurar proveedores equivalentes en Demo
        $supplierIdMap = [];
        foreach ($sourceSuppliersById as $srcId => $srcSup) {
            $demoSup = $this->resolveOrCreateDemoSupplier((array) $srcSup);
            $supplierIdMap[$srcId] = $demoSup->id;
        }

        // Evitar duplicados por (supplier_id, invoice_number)
        $existingKeys = [];
        DB::table('invoices')
            ->select(['supplier_id', 'invoice_number'])
            ->where('status', '!=', 'deleted')
            ->orderBy('id')
            ->chunk(1000, function ($rows) use (&$existingKeys) {
                foreach ($rows as $row) {
                    $key = ((int) $row->supplier_id) . '|' . trim((string) ($row->invoice_number ?? ''));
                    $existingKeys[$key] = true;
                }
            });

        $demoColumns = array_flip(Schema::getColumnListing('invoices'));
        $excludedCols = [
            'id',
            'source_drogueria_tenant_id',
            'source_drogueria_order_id',
            'auto_order_id',
            'islr_retention_id',
            'discount_rule_id',
            'uploaded_by',
            'registered_by',
            'loaded_by',
            'ordered_by',
            'created_at',
            'updated_at',
        ];

        $userId = auth()->id() ?? 1;
        $now = now();
        $batch = [];
        $skipped = 0;

        foreach ($sourceInvoices as $inv) {
            $demoSupplierId = $supplierIdMap[(int) ($inv->supplier_id ?? 0)] ?? null;
            if (!$demoSupplierId) {
                $skipped++;
                continue;
            }

            $invNumber = trim((string) ($inv->invoice_number ?? ''));
            $key = $demoSupplierId . '|' . $invNumber;
            if ($invNumber !== '' && isset($existingKeys[$key])) {
                $skipped++;
                continue;
            }

            $record = [];
            foreach ((array) $inv as $col => $val) {
                if (!isset($demoColumns[$col]) || in_array($col, $excludedCols, true)) {
                    continue;
                }
                $record[$col] = $val;
            }

            $record['supplier_id'] = $demoSupplierId;
            if (isset($demoColumns['uploaded_by'])) {
                $record['uploaded_by'] = $userId;
            }
            if (isset($demoColumns['registered_by'])) {
                $record['registered_by'] = $userId;
            }
            if (isset($demoColumns['created_at'])) {
                $record['created_at'] = $now;
            }
            if (isset($demoColumns['updated_at'])) {
                $record['updated_at'] = $now;
            }

            $batch[] = $record;
            if ($invNumber !== '') {
                $existingKeys[$key] = true;
            }
        }

        $inserted = 0;
        if (!empty($batch)) {
            DB::transaction(function () use ($batch, &$inserted) {
                foreach (array_chunk($batch, 250) as $chunk) {
                    DB::table('invoices')->insert($chunk);
                    $inserted += count($chunk);
                }
            });
        }

        return [
            'source_tenant' => $sourceLabel,
            'inserted' => $inserted,
            'skipped' => $skipped,
        ];
    }

    /**
     * Verifica si un modelo Tenant corresponde al entorno Demo.
     */
    public function isDemoTenantModel(Tenant $tenant): bool
    {
        if (strtolower((string) $tenant->getTenantKey()) === 'demo') {
            return true;
        }

        if (str_contains(strtolower((string) ($tenant->company_name ?? '')), 'demo')) {
            return true;
        }

        return $tenant->domains()
            ->where('domain', 'like', 'demo.%')
            ->exists();
    }

    /**
     * Replica toda la base de datos de un tenant origen (ej. farmaciabs) hacia el tenant Demo,
     * preservando usuarios existentes en Demo y opcionalmente sincronizando Master + Comparador.
     *
     * @return array{source_tenant: string, tables_replicated: int, catalog_sync: array<string, mixed>|null}
     */
    public function replicateDatabaseToDemo(
        Tenant $demoTenant,
        string $sourceHint = 'farmaciabs',
        bool $syncMasterAndComparator = true
    ): array {
        if (!$this->isDemoTenantModel($demoTenant)) {
            throw new \RuntimeException('Solo se permite replicar hacia un tenant Demo.');
        }

        $demoId = (string) $demoTenant->getTenantKey();
        $sourceTenant = $this->resolveSourceTenant($sourceHint, $demoId);
        $useCentralSource = !$sourceTenant && $this->isCentralSourceHint($sourceHint);

        if (!$sourceTenant && !$useCentralSource) {
            throw new \RuntimeException("No se encontró el tenant origen '{$sourceHint}'.");
        }

        $centralConn = config('tenancy.database.central_connection', 'mysql');
        $db = DB::connection($centralConn);

        $sourceDb = $sourceTenant ? $sourceTenant->database()->getName() : (string) $db->getDatabaseName();
        $sourceLabel = $sourceTenant ? (string) $sourceTenant->getTenantKey() : 'farmaciabs (central)';
        $demoDb = $demoTenant->database()->getName();

        // Tablas del sistema y centrales que nunca se sobrescriben
        $skipTables = [
            'migrations',
            'personal_access_tokens',
            'jobs',
            'failed_jobs',
            'sessions',
            'tenants',
            'domains',
            'saas_plans',
            'saas_subscriptions',
            'saas_subscription_payments',
        ];

        // Si Demo ya tiene usuarios creados, preservar users y roles asignados para no perder acceso
        $demoHasUsers = false;
        try {
            $userCount = (int) ($db->selectOne("SELECT COUNT(*) AS cnt FROM `{$demoDb}`.`users`")->cnt ?? 0);
            $demoHasUsers = $userCount > 0;
        } catch (\Throwable) {
            $demoHasUsers = false;
        }

        if ($demoHasUsers) {
            $skipTables[] = 'users';
            $skipTables[] = 'model_has_roles';
            $skipTables[] = 'model_has_permissions';
        }

        $sourceTablesRaw = $db->select("SHOW FULL TABLES FROM `{$sourceDb}` WHERE Table_type = 'BASE TABLE'");
        $demoTablesRaw = $db->select("SHOW FULL TABLES FROM `{$demoDb}` WHERE Table_type = 'BASE TABLE'");

        $demoTableSet = [];
        foreach ($demoTablesRaw as $row) {
            $arr = array_values((array) $row);
            if (!empty($arr[0])) {
                $demoTableSet[(string) $arr[0]] = true;
            }
        }

        $tablesReplicated = 0;

        $db->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ($sourceTablesRaw as $row) {
                $arr = array_values((array) $row);
                $table = (string) ($arr[0] ?? '');

                if ($table === '' || in_array($table, $skipTables, true) || !isset($demoTableSet[$table])) {
                    continue;
                }

                $sourceCols = array_map(fn ($c) => $c->Field, $db->select("SHOW COLUMNS FROM `{$sourceDb}`.`{$table}`"));
                $demoCols = array_map(
                    fn ($c) => $c->Field,
                    array_filter(
                        $db->select("SHOW COLUMNS FROM `{$demoDb}`.`{$table}`"),
                        fn ($c) => stripos((string) ($c->Extra ?? ''), 'GENERATED') === false
                    )
                );
                $commonCols = array_values(array_intersect($sourceCols, $demoCols));

                if (empty($commonCols)) {
                    continue;
                }

                $colsSql = implode(', ', array_map(fn (string $c) => "`{$c}`", $commonCols));

                $db->statement("TRUNCATE TABLE `{$demoDb}`.`{$table}`");
                $db->statement("INSERT INTO `{$demoDb}`.`{$table}` ({$colsSql}) SELECT {$colsSql} FROM `{$sourceDb}`.`{$table}`");
                $tablesReplicated++;
            }
        } finally {
            $db->statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $catalogSync = null;
        if ($syncMasterAndComparator) {
            $demoTenant->run(function () use (&$catalogSync) {
                $suppliers = $this->syncSuppliersFromMaster();
                $products = $this->syncProductsFromMaster();
                $comparator = $this->demoContextService->syncLatestFromTenants();

                $catalogSync = [
                    'suppliers' => $suppliers,
                    'products' => $products,
                    'comparator' => $comparator,
                ];
            });
        }

        return [
            'source_tenant' => $sourceLabel,
            'tables_replicated' => $tablesReplicated,
            'catalog_sync' => $catalogSync,
        ];
    }

    /**
     * Determina si el origen solicitado corresponde a la conexión central (ej. farmaciabs.com).
     */
    private function isCentralSourceHint(string $hint): bool
    {
        $clean = strtolower(trim($hint));
        if (in_array($clean, ['farmaciabs', 'farmacia bs', 'central', 'main'], true)) {
            return true;
        }

        $centralDomains = array_map('strtolower', (array) config('tenancy.central_domains', []));
        foreach ($centralDomains as $domain) {
            if ($domain !== '' && str_contains($domain, $clean)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sincroniza catálogos auxiliares (laboratories, categories, origins, groups) y retorna mapa master_id => demo_id.
     *
     * @return array<int, int>
     */
    private function syncLookupTable(string $masterConn, string $table): array
    {
        if (!Schema::connection($masterConn)->hasTable($table) || !Schema::hasTable($table)) {
            return [];
        }

        $masterRows = DB::connection($masterConn)->table($table)->select(['id', 'name'])->get();
        if ($masterRows->isEmpty()) {
            return [];
        }

        $demoByName = [];
        foreach (DB::table($table)->select(['id', 'name'])->get() as $dRow) {
            $k = mb_strtolower(trim((string) $dRow->name));
            if ($k !== '') {
                $demoByName[$k] = (int) $dRow->id;
            }
        }

        $map = [];
        $now = now();
        $hasCreatedAt = Schema::hasColumn($table, 'created_at');
        $hasUpdatedAt = Schema::hasColumn($table, 'updated_at');

        foreach ($masterRows as $mRow) {
            $name = trim((string) ($mRow->name ?? ''));
            $k = mb_strtolower($name);
            if ($k === '') {
                continue;
            }

            if (isset($demoByName[$k])) {
                $map[(int) $mRow->id] = $demoByName[$k];
                continue;
            }

            $insert = ['name' => $name];
            if ($hasCreatedAt) {
                $insert['created_at'] = $now;
            }
            if ($hasUpdatedAt) {
                $insert['updated_at'] = $now;
            }

            $newId = (int) DB::table($table)->insertGetId($insert);
            $demoByName[$k] = $newId;
            $map[(int) $mRow->id] = $newId;
        }

        return $map;
    }

    /**
     * Resuelve el tenant origen buscando por ID, nombre de empresa o dominio.
     */
    private function resolveSourceTenant(string $hint, string $excludeTenantId): ?Tenant
    {
        $clean = strtolower(trim($hint));
        if ($clean === '') {
            return null;
        }

        $tenant = Tenant::query()
            ->where('id', '!=', $excludeTenantId)
            ->where(function ($q) use ($clean) {
                $q->whereRaw('LOWER(id) = ?', [$clean])
                    ->orWhereRaw('LOWER(id) LIKE ?', ["%{$clean}%"])
                    ->orWhereRaw('LOWER(company_name) LIKE ?', ["%{$clean}%"]);
            })
            ->first();

        if ($tenant) {
            return $tenant;
        }

        return Tenant::query()
            ->where('id', '!=', $excludeTenantId)
            ->whereHas('domains', fn ($q) => $q->whereRaw('LOWER(domain) LIKE ?', ["%{$clean}%"]))
            ->first();
    }

    /**
     * Busca o crea un proveedor equivalente en el tenant Demo.
     */
    private function resolveOrCreateDemoSupplier(array $data): Supplier
    {
        $rif = trim((string) ($data['rif'] ?? ''));
        $name = trim((string) ($data['name'] ?? ''));

        $supplier = null;
        if ($rif !== '') {
            $supplier = Supplier::withTrashed()->where('rif', $rif)->first();
        }
        if (!$supplier && $name !== '') {
            $supplier = Supplier::withTrashed()
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                ->first();
        }

        if ($supplier) {
            if ($supplier->trashed()) {
                $supplier->restore();
            }
            return $supplier;
        }

        return Supplier::create([
            'name' => $name !== '' ? $name : 'Proveedor Demo',
            'social_reason' => $data['social_reason'] ?? ($name !== '' ? $name : 'Proveedor Demo'),
            'rif' => $rif !== '' ? $rif : null,
            'type' => $data['type'] ?? null,
            'credit_days' => $data['credit_days'] ?? 0,
            'is_active' => true,
        ]);
    }
}
