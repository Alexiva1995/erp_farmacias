<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\Tenancy\SaasSubscriptionServiceInterface;
use App\Models\SaasSubscription;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

class BackfillSaasSubscriptionsCommand extends Command
{
    /**
     * Nombre y firma del comando de consola.
     *
     * @var string
     */
    protected $signature = 'saas:backfill-subscriptions
        {--dry-run : Simula la sincronización sin escribir en saas_subscriptions}
        {--resync : Vuelve a sincronizar también los tenants que ya tienen suscripción}
        {--tenant= : Limita la ejecución a un tenant_id específico}';

    /**
     * Descripción del comando de consola.
     *
     * @var string
     */
    protected $description = 'Sincroniza o crea registros faltantes en saas_subscriptions para tenants heredados sin alterar is_master ni tovaerp_master.';

    /**
     * Ejecutar el comando de consola.
     */
    public function handle(SaasSubscriptionServiceInterface $subscriptionService): int
    {
        $centralConnection = (string) config('tenancy.database.central_connection', config('database.default'));

        if (!Schema::connection($centralConnection)->hasTable('tenants')
            || !Schema::connection($centralConnection)->hasTable('saas_subscriptions')) {
            $this->error("Faltan las tablas requeridas (tenants / saas_subscriptions) en la conexión '{$centralConnection}'.");

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $resync = (bool) $this->option('resync');
        $onlyTenantId = $this->option('tenant') ? trim((string) $this->option('tenant')) : null;

        $query = Tenant::with('domains')->orderBy('id');
        if ($onlyTenantId !== null && $onlyTenantId !== '') {
            $query->where('id', $onlyTenantId);
        }

        $tenants = $query->get();

        if ($tenants->isEmpty()) {
            $this->warn('No se encontraron tenants para procesar.');

            return self::SUCCESS;
        }

        $existingIds = SaasSubscription::query()
            ->whereIn('tenant_id', $tenants->pluck('id')->all())
            ->pluck('tenant_id')
            ->all();
        $existingMap = array_flip($existingIds);

        $created = 0;
        $skippedMaster = 0;
        $skippedExisting = 0;
        $failed = 0;

        foreach ($tenants as $tenant) {
            // Nunca crear ni alterar suscripciones comerciales del Tenant Maestro
            if ($tenant->isMaster()) {
                $skippedMaster++;
                $this->line("OMITIDO (is_master=1): {$tenant->id}");

                continue;
            }

            $hasExisting = isset($existingMap[(string) $tenant->id]);
            if ($hasExisting && !$resync) {
                $skippedExisting++;

                continue;
            }

            if ($dryRun) {
                $action = $hasExisting ? 'RESYNC' : 'CREATE';
                $this->info("[DRY-RUN] {$action}: {$tenant->id} ({$tenant->company_name})");
                $created++;

                continue;
            }

            try {
                $subscriptionService->syncTenantSubscription($tenant);
                $action = $hasExisting ? 'RESINCRONIZADO' : 'CREADO';
                $this->info("{$action}: {$tenant->id} ({$tenant->company_name})");
                $created++;
            } catch (Throwable $e) {
                $failed++;
                $this->error("ERROR en {$tenant->id}: {$e->getMessage()}");
            }
        }

        $this->newLine();
        $this->table(
            ['Métrica', 'Cantidad'],
            [
                ['Procesados / creados' . ($dryRun ? ' (simulado)' : ''), $created],
                ['Omitidos (is_master = 1)', $skippedMaster],
                ['Omitidos (ya tenían suscripción)', $skippedExisting],
                ['Errores', $failed],
            ]
        );

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
