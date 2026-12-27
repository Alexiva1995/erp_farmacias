<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sincroniza inicialmente grupos de productos y la asignación products.group_id
 * desde un tenant fuente hacia la base de datos master_catalog.
 */
class SyncMasterGroupsFromTenantCommand extends Command
{
    protected $signature = 'groups:sync-master-from-tenant
                            {--source= : ID del tenant fuente (dejar vacío para usar la conexión activa)}
                            {--all-tenants : Consolidar grupos y asignaciones faltantes desde todos los tenants hacia el Master}
                            {--only-null : En modo --all-tenants o fuente única, solo asignar group_id cuando el Master lo tenga en NULL}
                            {--propagate : Propagar inmediatamente los grupos consolidados hacia los demás tenants}
                            {--dry-run : Simular la operación sin escribir en el Master}';

    protected $description = 'Consolidar grupos (groups_products) y asignaciones products.group_id desde uno o todos los tenants hacia el Catálogo Maestro.';

    public function handle(): int
    {
        $sourceId = $this->option('source') ? (string) $this->option('source') : null;
        $allTenants = (bool) $this->option('all-tenants');
        $onlyNull = (bool) $this->option('only-null') || $allTenants;
        $propagate = (bool) $this->option('propagate');
        $dryRun = (bool) $this->option('dry-run');
        $masterConn = $this->resolveMasterConnection();

        if (!Schema::connection($masterConn)->hasTable('groups_products')) {
            $this->error("La tabla groups_products no existe en la conexión Master ({$masterConn}).");
            return self::FAILURE;
        }

        $this->info("Conexión Master: {$masterConn}");
        if ($dryRun) {
            $this->warn('MODO DRY-RUN: no se escribirán cambios en el Master.');
        }

        $stats = [
            'groups_evaluated' => 0,
            'groups_synced' => 0,
            'products_evaluated' => 0,
            'products_updated' => 0,
        ];

        $runner = fn (): array => $this->syncFromActiveConnection($masterConn, $dryRun, $onlyNull);

        if ($allTenants) {
            $centralConn = (string) config('tenancy.database.central_connection', 'mysql');
            $hasMasterCol = Schema::connection($centralConn)->hasColumn('tenants', 'is_master');

            $tenants = Tenant::query()
                ->when($hasMasterCol, fn ($q) => $q->where(function ($sub) {
                    $sub->where('is_master', false)->orWhereNull('is_master');
                }))
                ->orderBy('id')
                ->get();

            $this->info("Origen: {$tenants->count()} tenant(s) (solo rellenando products.group_id en NULL en Master)");

            foreach ($tenants as $tenant) {
                try {
                    $tenantStats = $tenant->run($runner);
                    $this->line(" • {$tenant->id}: {$tenantStats['groups_synced']} grupos, {$tenantStats['products_updated']} productos actualizados");
                    foreach ($stats as $key => $val) {
                        $stats[$key] += $tenantStats[$key] ?? 0;
                    }
                } catch (\Throwable $e) {
                    $this->warn(" ! Error en tenant {$tenant->id}: {$e->getMessage()}");
                }
            }
        } elseif ($sourceId !== null) {
            $tenant = Tenant::find($sourceId);
            if (!$tenant) {
                $this->error("No se encontró el tenant fuente: {$sourceId}");
                return self::FAILURE;
            }
            $this->info("Origen: tenant {$tenant->id}");
            $stats = $tenant->run($runner);
        } else {
            $this->info('Origen: conexión de base de datos activa');
            $stats = $runner();
        }

        $this->newLine();
        $this->table(
            ['Métrica', 'Total'],
            [
                ['groups_evaluated', number_format($stats['groups_evaluated'])],
                ['groups_synced_to_master', number_format($stats['groups_synced'])],
                ['products_with_group_evaluated', number_format($stats['products_evaluated'])],
                ['master_products_updated', number_format($stats['products_updated'])],
            ]
        );

        if ($propagate && !$dryRun) {
            $this->newLine();
            $this->info('Propagando grupos hacia los demás tenants...');
            $this->call('groups:sync-tenants');
        }

        return self::SUCCESS;
    }

    private function resolveMasterConnection(): string
    {
        $conn = 'master_catalog';
        try {
            if (Schema::connection($conn)->hasTable('groups_products')) {
                return $conn;
            }
        } catch (\Throwable) {
            // Fallback a conexión central
        }

        return (string) config('tenancy.database.central_connection', 'mysql');
    }

    /**
     * @return array<string, int>
     */
    private function syncFromActiveConnection(string $masterConn, bool $dryRun, bool $onlyNull = false): array
    {
        $stats = [
            'groups_evaluated' => 0,
            'groups_synced' => 0,
            'products_evaluated' => 0,
            'products_updated' => 0,
        ];

        $now = now();

        if (!Schema::hasTable('groups_products')) {
            return $stats;
        }

        // Mapa de grupos existentes en Master por nombre normalizado (evita colisiones entre tenants)
        $masterGroupsByName = [];
        $masterGroupIds = [];
        foreach (DB::connection($masterConn)->table('groups_products')->select(['id', 'name'])->get() as $mg) {
            $norm = mb_strtolower(trim((string) $mg->name));
            $masterGroupsByName[$norm] = (int) $mg->id;
            $masterGroupIds[(int) $mg->id] = true;
        }

        // 1. Sincronizar tabla groups_products construyendo mapa tenant_group_id -> master_group_id
        $sourceGroups = DB::table('groups_products')->select(['id', 'name'])->orderBy('id')->get();
        $stats['groups_evaluated'] = $sourceGroups->count();
        $groupIdMap = [];

        foreach ($sourceGroups as $g) {
            $id = (int) $g->id;
            $name = mb_substr(trim((string) $g->name), 0, 255);
            if ($name === '') {
                continue;
            }
            $norm = mb_strtolower($name);

            if (isset($masterGroupsByName[$norm])) {
                $groupIdMap[$id] = $masterGroupsByName[$norm];
                $stats['groups_synced']++;
                continue;
            }

            if (!$dryRun) {
                if (!isset($masterGroupIds[$id])) {
                    DB::connection($masterConn)
                        ->table('groups_products')
                        ->insert([
                            'id' => $id,
                            'name' => $name,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    $masterGroupId = $id;
                } else {
                    $masterGroupId = (int) DB::connection($masterConn)
                        ->table('groups_products')
                        ->insertGetId([
                            'name' => $name,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                }
                $masterGroupsByName[$norm] = $masterGroupId;
                $masterGroupIds[$masterGroupId] = true;
                $groupIdMap[$id] = $masterGroupId;
            } else {
                $groupIdMap[$id] = $id;
            }
            $stats['groups_synced']++;
        }

        // 2. Sincronizar asignación products.group_id hacia master_catalog.products
        if (Schema::hasColumn('products', 'group_id') && Schema::connection($masterConn)->hasColumn('products', 'group_id')) {
            $hasBarcode = Schema::hasColumn('products', 'barcode') && Schema::connection($masterConn)->hasColumn('products', 'barcode');
            $selectCols = $hasBarcode ? ['id', 'barcode', 'group_id'] : ['id', 'group_id'];

            $sourceProducts = DB::table('products')
                ->select($selectCols)
                ->whereNotNull('group_id')
                ->orderBy('id')
                ->get();

            $stats['products_evaluated'] = $sourceProducts->count();

            foreach ($sourceProducts->chunk(500) as $chunk) {
                foreach ($chunk as $p) {
                    $srcGroupId = (int) $p->group_id;
                    $targetGroupId = $groupIdMap[$srcGroupId] ?? null;
                    if ($targetGroupId === null) {
                        continue;
                    }

                    if ($dryRun) {
                        $stats['products_updated']++;
                        continue;
                    }

                    $query = DB::connection($masterConn)
                        ->table('products')
                        ->where('id', (int) $p->id);

                    if ($onlyNull) {
                        $query->whereNull('group_id');
                    }

                    $affected = $query->update([
                        'group_id' => $targetGroupId,
                        'updated_at' => $now,
                    ]);

                    // Si no coincidió por ID y hay barcode, intentar vincular por código de barras
                    if ($affected === 0 && $hasBarcode) {
                        $barcode = trim((string) ($p->barcode ?? ''));
                        if ($barcode !== '') {
                            $barcodeQuery = DB::connection($masterConn)
                                ->table('products')
                                ->where('barcode', $barcode);

                            if ($onlyNull) {
                                $barcodeQuery->whereNull('group_id');
                            }

                            $affected = $barcodeQuery->update([
                                'group_id' => $targetGroupId,
                                'updated_at' => $now,
                            ]);
                        }
                    }

                    if ($affected > 0) {
                        $stats['products_updated']++;
                    }
                }
            }
        }

        return $stats;
    }
}
