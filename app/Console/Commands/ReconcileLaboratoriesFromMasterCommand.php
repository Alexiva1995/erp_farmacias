<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Tenancy\LaboratorySyncService;
use Illuminate\Console\Command;

class ReconcileLaboratoriesFromMasterCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'laboratories:reconcile-tenants
                            {--tenant= : ID específico de un tenant para reconciliar}
                            {--dry-run : Simula los cambios sin modificar la base de datos}';

    /**
     * @var string
     */
    protected $description = 'Reconcilia laboratorios de los tenants contra master_catalog: aplica renombres/grupos, deduce fusiones y elimina huérfanos resueltos';

    public function handle(LaboratorySyncService $syncService): int
    {
        $tenantId = $this->option('tenant') ? (string) $this->option('tenant') : null;
        $dryRun = (bool) $this->option('dry-run');

        $this->info('=========================================================');
        $this->info(' RECONCILIACIÓN DE LABORATORIOS (MASTER -> TENANTS)');
        $this->info('=========================================================');
        $this->line('• Modo: ' . ($dryRun ? '<fg=yellow>SIMULACIÓN (--dry-run)</>' : '<fg=green>EJECUCIÓN REAL</>'));
        $this->line('• Destino: ' . ($tenantId !== null ? "<fg=yellow>{$tenantId}</>" : '<fg=cyan>Todos los tenants registrados</>'));
        $this->newLine();

        $results = $syncService->reconcileAllTenants($tenantId, $dryRun);

        if (empty($results)) {
            $this->warn('No se encontraron laboratorios en master_catalog o no hay tenants para reconciliar.');
            return self::SUCCESS;
        }

        $totalFailed = 0;

        foreach ($results as $id => $res) {
            if (($res['status'] ?? 'error') !== 'ok') {
                $this->error(" [✗] Tenant {$id}: " . ($res['error'] ?? 'Error desconocido'));
                $totalFailed++;
                continue;
            }

            $this->info(" [✓] Tenant {$id}");
            $this->line(sprintf(
                '     Renombres detectados: %d | Huérfanos: %d (mapeados: %d, eliminados: %d) | Productos reasignados: %d',
                $res['renamed_labs'],
                $res['orphans_found'],
                $res['orphans_mapped'],
                $res['orphans_deleted'],
                $res['products_reassigned']
            ));

            if (!empty($res['unresolved_orphans'])) {
                $this->warn('     Huérfanos sin resolver (conservados por tener productos locales):');
                foreach (array_slice($res['unresolved_orphans'], 0, 20) as $u) {
                    $this->line("       - [{$u['id']}] {$u['name']} ({$u['products_count']} prod.)");
                }
                if (count($res['unresolved_orphans']) > 20) {
                    $this->line('       ... y ' . (count($res['unresolved_orphans']) - 20) . ' más.');
                }
            }
        }

        $this->newLine();
        if ($dryRun) {
            $this->info('Simulación finalizada. No se modificó ningún tenant.');
        } else {
            $this->info('Reconciliación finalizada.');
        }

        return $totalFailed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
