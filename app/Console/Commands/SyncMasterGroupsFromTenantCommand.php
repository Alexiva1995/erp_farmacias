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
                            {--propagate : Propagar inmediatamente los grupos consolidados hacia los demás tenants}
                            {--dry-run : Simular la operación sin escribir en el Master}';

    protected $description = 'Consolidar grupos (groups_products) y asignaciones products.group_id desde un tenant hacia el Catálogo Maestro.';

    public function handle(): int
    {
        $sourceId = $this->option('source') ? (string) $this->option('source') : null;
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

        $runner = fn (): array => $this->syncFromActiveConnection($masterConn, $dryRun);

        if ($sourceId !== null) {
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
    private function syncFromActiveConnection(string $masterConn, bool $dryRun): array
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

        // 1. Sincronizar tabla groups_products respetando IDs
        $sourceGroups = DB::table('groups_products')->select(['id', 'name'])->orderBy('id')->get();
        $stats['groups_evaluated'] = $sourceGroups->count();

        foreach ($sourceGroups as $g) {
            $id = (int) $g->id;
            $name = mb_substr(trim((string) $g->name), 0, 255);
            if ($name === '') {
                continue;
            }
            if (!$dryRun) {
                DB::connection($masterConn)
                    ->table('groups_products')
                    ->updateOrInsert(
                        ['id' => $id],
                        ['name' => $name, 'updated_at' => $now, 'created_at' => $now]
                    );
            }
            $stats['groups_synced']++;
        }

        // 2. Sincronizar asignación products.group_id hacia master_catalog.products
        if (Schema::hasColumn('products', 'group_id') && Schema::connection($masterConn)->hasColumn('products', 'group_id')) {
            $sourceProducts = DB::table('products')
                ->select(['id', 'group_id'])
                ->whereNotNull('group_id')
                ->orderBy('id')
                ->get();

            $stats['products_evaluated'] = $sourceProducts->count();

            foreach ($sourceProducts->chunk(500) as $chunk) {
                foreach ($chunk as $p) {
                    if (!$dryRun) {
                        $affected = DB::connection($masterConn)
                            ->table('products')
                            ->where('id', (int) $p->id)
                            ->update([
                                'group_id' => (int) $p->group_id,
                                'updated_at' => $now,
                            ]);
                        if ($affected > 0) {
                            $stats['products_updated']++;
                        }
                    } else {
                        $stats['products_updated']++;
                    }
                }
            }
        }

        return $stats;
    }
}
