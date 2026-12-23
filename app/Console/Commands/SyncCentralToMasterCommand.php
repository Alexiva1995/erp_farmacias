<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SyncCentralToMasterCommand extends Command
{
    /**
     * Firma del comando Artisan.
     */
    protected $signature = 'master:sync-central
        {--dry-run : Analiza las tablas y tenants sin escribir en master_catalog}
        {--source= : Nombre de la conexión origen (por defecto la conexión central actual)}
        {--master-tenant= : ID del tenant que quedará como único maestro (is_master = 1)}
        {--master-db= : Nombre de la BD física del tenant maestro (por defecto la BD origen)}
        {--master-domain= : Dominio del tenant maestro (ej. zorcasalud.tovaerp.com)}
        {--register-discovered : Registra en tovaerp_master.tenants cualquier BD tovaerp_tenant_* no listada}';

    /**
     * Descripción del comando.
     */
    protected $description = 'Analiza todas las instalaciones/tenants y copia de forma segura e idempotente las tablas de gobierno SaaS y soporte central hacia tovaerp_master.';

    /**
     * Tablas base de gobierno SaaS en orden respetando dependencias.
     *
     * @var array<int, string>
     */
    private const SAAS_BASE_TABLES = [
        'tenants',
        'domains',
        'saas_settings',
        'saas_plans',
        'saas_sellers',
        'saas_subscriptions',
        'saas_invoices',
        'saas_subscription_payments',
        'saas_seller_assignments',
    ];

    /**
     * Tablas de soporte central de Laravel.
     *
     * @var array<int, string>
     */
    private const SUPPORT_TABLES = [
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $sourceConn = (string) ($this->option('source') ?: config('tenancy.database.central_connection', config('database.default')));
        $masterConn = 'master_catalog';

        // 1. Verificar conectividad a origen y destino
        try {
            $sourceDb = (string) DB::connection($sourceConn)->getDatabaseName();
            DB::connection($sourceConn)->getPdo();
        } catch (Throwable $e) {
            $this->error("No se pudo conectar a la conexión origen '{$sourceConn}': {$e->getMessage()}");
            return self::FAILURE;
        }

        try {
            $masterDb = (string) DB::connection($masterConn)->getDatabaseName();
            DB::connection($masterConn)->getPdo();
        } catch (Throwable $e) {
            $this->error("No se pudo conectar a la conexión destino '{$masterConn}': {$e->getMessage()}");
            return self::FAILURE;
        }

        $this->info("Origen : {$sourceConn} ({$sourceDb})");
        $this->info("Destino: {$masterConn} ({$masterDb})");
        $this->line($dryRun ? '<fg=yellow>Modo: DRY-RUN (solo análisis, sin cambios)</>' : '<fg=green>Modo: EJECUCIÓN (copia segura e idempotente)</>');
        $this->newLine();

        $sameDatabase = $sourceDb === $masterDb;
        if ($sameDatabase) {
            $this->warn("La conexión origen y destino apuntan a la misma BD ({$masterDb}). Se omitirá la copia tabla a tabla.");
        }

        // 2. Descubrir tablas existentes en origen y destino
        $sourceTables = $this->listTables($sourceConn);
        $masterTables = $this->listTables($masterConn);
        $sourceTableSet = array_flip($sourceTables);
        $masterTableSet = array_flip($masterTables);

        // Detectar tablas saas_* dinámicamente para no omitir ninguna
        $extraSaasTables = array_values(array_filter(
            $sourceTables,
            static fn (string $table): bool => str_starts_with($table, 'saas_') && !in_array($table, self::SAAS_BASE_TABLES, true)
        ));
        sort($extraSaasTables);

        $targetTables = array_values(array_unique(array_merge(
            self::SAAS_BASE_TABLES,
            $extraSaasTables,
            self::SUPPORT_TABLES
        )));

        // 3. Procesar copia de estructura y datos
        $reportRows = [];

        if (!$sameDatabase) {
            foreach ($targetTables as $table) {
                if (!isset($sourceTableSet[$table])) {
                    continue;
                }

                $sourceCount = (int) DB::connection($sourceConn)->table($table)->count();
                $existedInMaster = isset($masterTableSet[$table]);
                $masterBefore = $existedInMaster
                    ? (int) DB::connection($masterConn)->table($table)->count()
                    : 0;

                $synced = 0;

                if (!$dryRun) {
                    if (!$existedInMaster) {
                        $this->createTableLikeSource($sourceConn, $masterConn, $table);
                        $masterTableSet[$table] = true;
                        $existedInMaster = true;
                    }

                    if ($sourceCount > 0) {
                        $synced = $this->syncTableRows($sourceConn, $masterConn, $table);
                    }
                }

                $masterAfter = (!$dryRun && $existedInMaster)
                    ? (int) DB::connection($masterConn)->table($table)->count()
                    : $masterBefore;

                $reportRows[] = [
                    $table,
                    $existedInMaster ? 'Sí' : 'Crear',
                    $sourceCount,
                    $masterBefore,
                    $dryRun ? '(simulado)' : $synced,
                    $dryRun ? '-' : $masterAfter,
                ];
            }

            $this->table(
                ['Tabla', 'En Master', 'Filas Origen', 'Master Antes', 'Procesadas', 'Master Después'],
                $reportRows
            );
        }

        // 4. Descubrir bases de datos de tenants físicas en MySQL (tovaerp_tenant_*)
        $this->newLine();
        $this->inspectAndSyncTenantDatabases($masterConn, $sourceDb, $dryRun);

        // 5. Configurar opcionalmente el único Tenant Maestro (is_master = 1)
        $masterTenantId = trim((string) ($this->option('master-tenant') ?? ''));
        if ($masterTenantId !== '') {
            $masterTenantDb = trim((string) ($this->option('master-db') ?: $sourceDb));
            $masterDomain = trim((string) ($this->option('master-domain') ?? ''));
            $this->ensureSingleMasterTenant($masterConn, $masterTenantId, $masterTenantDb, $masterDomain, $dryRun);
        }

        // 6. Resumen final de tenants en destino
        if (Schema::connection($masterConn)->hasTable('tenants')) {
            $this->newLine();
            $this->info('Tenants actuales en ' . $masterDb . ':');
            $tenantRows = DB::connection($masterConn)
                ->table('tenants')
                ->select(['id', 'company_name', 'is_master', 'vertical', 'data'])
                ->orderByDesc('is_master')
                ->orderBy('id')
                ->get()
                ->map(static function (object $row): array {
                    $data = is_string($row->data) ? (json_decode($row->data, true) ?: []) : (array) ($row->data ?? []);
                    $dbName = $data['tenancy_db_name'] ?? '(por prefijo)';

                    return [
                        $row->id,
                        $row->company_name ?? '-',
                        ((bool) $row->is_master) ? 'SÍ' : 'NO',
                        $row->vertical ?? '-',
                        $dbName,
                    ];
                })
                ->all();

            $this->table(['ID', 'Empresa', 'is_master', 'Vertical', 'BD física'], $tenantRows);
        }

        if ($dryRun) {
            $this->newLine();
            $this->comment('Análisis completado sin cambios. Para ejecutar la copia real, corre el mismo comando sin --dry-run.');
        }

        return self::SUCCESS;
    }

    /**
     * Lista todas las tablas de una conexión.
     *
     * @return array<int, string>
     */
    private function listTables(string $connection): array
    {
        $driver = DB::connection($connection)->getDriverName();
        if ($driver === 'sqlite') {
            $rows = DB::connection($connection)->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'");
            return array_map(static fn (object $r): string => (string) $r->name, $rows);
        }

        $rows = DB::connection($connection)->select('SHOW TABLES');
        return array_map(static fn (object $r): string => (string) array_values((array) $r)[0], $rows);
    }

    /**
     * Crea una tabla en master_catalog clonando su DDL desde origen.
     */
    private function createTableLikeSource(string $sourceConn, string $masterConn, string $table): void
    {
        $createSql = DB::connection($sourceConn)->select("SHOW CREATE TABLE `{$table}`");
        $prop = 'Create Table';
        $ddl = $createSql[0]->$prop ?? null;

        if (!$ddl) {
            $this->warn("No se pudo obtener DDL de '{$table}' en {$sourceConn}.");
            return;
        }

        // Quitar temporalmente FKs en el DDL para evitar fallos por orden de creación
        $lines = explode("\n", $ddl);
        $cleanLines = array_filter(
            $lines,
            static fn (string $line): bool => !str_contains($line, 'CONSTRAINT ') && !str_contains($line, 'FOREIGN KEY')
        );
        $cleanDdl = implode("\n", $cleanLines);
        $cleanDdl = preg_replace('/,\s*\n(\)\s*ENGINE=)/', "\n$1", $cleanDdl) ?? $ddl;

        DB::connection($masterConn)->statement('SET FOREIGN_KEY_CHECKS=0;');
        try {
            DB::connection($masterConn)->statement($cleanDdl);
            $this->line("  <fg=cyan>✓ Tabla creada:</> {$table}");
        } catch (Throwable) {
            DB::connection($masterConn)->statement($ddl);
            $this->line("  <fg=cyan>✓ Tabla creada (DDL original):</> {$table}");
        } finally {
            DB::connection($masterConn)->statement('SET FOREIGN_KEY_CHECKS=1;');
        }
    }

    /**
     * Copia filas en lotes usando insertOrIgnore para no sobrescribir ni borrar datos existentes.
     */
    private function syncTableRows(string $sourceConn, string $masterConn, string $table): int
    {
        $sourceCols = Schema::connection($sourceConn)->getColumnListing($table);
        $masterCols = Schema::connection($masterConn)->getColumnListing($table);
        $commonCols = array_values(array_intersect($sourceCols, $masterCols));

        if (empty($commonCols)) {
            return 0;
        }

        $processed = 0;
        DB::connection($masterConn)->statement('SET FOREIGN_KEY_CHECKS=0;');

        try {
            $rows = DB::connection($sourceConn)->table($table)->select($commonCols)->cursor();
            $batch = [];

            foreach ($rows as $row) {
                $batch[] = (array) $row;

                if (count($batch) >= 200) {
                    $processed += DB::connection($masterConn)->table($table)->insertOrIgnore($batch);
                    $batch = [];
                }
            }

            if (!empty($batch)) {
                $processed += DB::connection($masterConn)->table($table)->insertOrIgnore($batch);
            }
        } finally {
            DB::connection($masterConn)->statement('SET FOREIGN_KEY_CHECKS=1;');
        }

        return $processed;
    }

    /**
     * Inspecciona todas las bases físicas con el prefijo de tenant y reporta las no registradas.
     */
    private function inspectAndSyncTenantDatabases(string $masterConn, string $sourceDb, bool $dryRun): void
    {
        $driver = DB::connection($masterConn)->getDriverName();
        if (!in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        $prefix = (string) config('tenancy.database.prefix', 'tovaerp_tenant_');
        $suffix = (string) config('tenancy.database.suffix', '');

        $schemas = DB::connection($masterConn)->select(
            'SELECT SCHEMA_NAME AS db_name FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME LIKE ? ORDER BY SCHEMA_NAME',
            [$prefix . '%']
        );

        $registeredIds = Schema::connection($masterConn)->hasTable('tenants')
            ? DB::connection($masterConn)->table('tenants')->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all()
            : [];
        $registeredSet = array_flip($registeredIds);

        $registerDiscovered = (bool) $this->option('register-discovered');
        $discoveredRows = [];

        foreach ($schemas as $schema) {
            $dbName = (string) $schema->db_name;
            $tenantId = substr($dbName, strlen($prefix));
            if ($suffix !== '' && str_ends_with($tenantId, $suffix)) {
                $tenantId = substr($tenantId, 0, -strlen($suffix));
            }

            if ($tenantId === '') {
                continue;
            }

            $isRegistered = isset($registeredSet[$tenantId]);
            $action = $isRegistered ? 'Ya registrado' : 'Falta en tenants';

            if (!$isRegistered && $registerDiscovered && !$dryRun && Schema::connection($masterConn)->hasTable('tenants')) {
                $now = now();
                $payload = [
                    'id' => $tenantId,
                    'company_name' => ucwords(str_replace(['-', '_'], ' ', $tenantId)),
                    'is_master' => false,
                    'data' => json_encode(['tenancy_db_name' => $dbName]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $cols = array_flip(Schema::connection($masterConn)->getColumnListing('tenants'));
                $filtered = array_intersect_key($payload, $cols);
                DB::connection($masterConn)->table('tenants')->insertOrIgnore($filtered);
                $action = 'Registrado (is_master=0)';
            }

            $discoveredRows[] = [$tenantId, $dbName, $isRegistered ? 'Sí' : 'No', $action];
        }

        if (!empty($discoveredRows)) {
            $this->info("Bases de datos de tenants detectadas en MySQL (prefijo '{$prefix}'):");
            $this->table(['Tenant ID', 'BD física', 'Registrado en Master', 'Estado'], $discoveredRows);
        } else {
            $this->comment("No se detectaron BDs físicas adicionales con prefijo '{$prefix}' (BD origen: {$sourceDb}).");
        }
    }

    /**
     * Garantiza que únicamente el tenant indicado tenga is_master = 1 en tovaerp_master.tenants.
     */
    private function ensureSingleMasterTenant(
        string $masterConn,
        string $tenantId,
        string $tenantDb,
        string $domain,
        bool $dryRun
    ): void {
        if (!Schema::connection($masterConn)->hasTable('tenants')) {
            $this->warn("La tabla 'tenants' no existe en {$masterConn}; no se configuró el Tenant Maestro.");
            return;
        }

        if ($dryRun) {
            $this->comment("[DRY-RUN] Se marcaría '{$tenantId}' (BD: {$tenantDb}) como único Tenant Maestro (is_master = 1).");
            return;
        }

        $cols = array_flip(Schema::connection($masterConn)->getColumnListing('tenants'));
        $existing = DB::connection($masterConn)->table('tenants')->where('id', $tenantId)->first();

        $data = [];
        if ($existing && isset($existing->data)) {
            $data = is_string($existing->data) ? (json_decode($existing->data, true) ?: []) : (array) $existing->data;
        }
        $data['tenancy_db_name'] = $tenantDb;

        // Desactivar is_master en cualquier otro tenant
        if (isset($cols['is_master'])) {
            DB::connection($masterConn)->table('tenants')
                ->where('id', '!=', $tenantId)
                ->update(['is_master' => false, 'updated_at' => now()]);
        }

        $payload = [
            'id' => $tenantId,
            'company_name' => $existing->company_name ?? ucwords(str_replace(['-', '_'], ' ', $tenantId)),
            'is_master' => true,
            'data' => json_encode($data),
            'updated_at' => now(),
        ];

        if (!$existing) {
            $payload['created_at'] = now();
            DB::connection($masterConn)->table('tenants')->insert(array_intersect_key($payload, $cols));
        } else {
            unset($payload['id']);
            DB::connection($masterConn)->table('tenants')
                ->where('id', $tenantId)
                ->update(array_intersect_key($payload, $cols));
        }

        if ($domain !== '' && Schema::connection($masterConn)->hasTable('domains')) {
            DB::connection($masterConn)->table('domains')->updateOrInsert(
                ['domain' => $domain],
                [
                    'tenant_id' => $tenantId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }

        $this->info("✓ Tenant Maestro único configurado: {$tenantId} (is_master = 1, BD física = {$tenantDb})");
    }
}
