<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\Repositories\SaasMetaIntegrationRepositoryInterface;
use App\Services\Growth\SaasMetaIntegrationService;
use Illuminate\Console\Command;
use Throwable;

class SyncMetaAdsCommand extends Command
{
    /**
     * Nombre y firma del comando Artisan.
     *
     * @var string
     */
    protected $signature = 'growth:sync-meta-ads {--days=7 : Cantidad de días hacia atrás a sincronizar (1-90)}';

    /**
     * Descripción del comando Artisan.
     *
     * @var string
     */
    protected $description = 'Sincroniza en modo solo lectura las métricas diarias de anuncios desde Meta Marketing API para todas las integraciones activas en BD.';

    /**
     * Ejecuta la sincronización diaria de Meta Ads recorriendo las integraciones habilitadas en BD.
     */
    public function handle(
        SaasMetaIntegrationRepositoryInterface $integrationRepository,
        SaasMetaIntegrationService $integrationService
    ): int {
        $days = (int) $this->option('days');
        $integrations = $integrationRepository->getActiveMetaAdsIntegrations();

        if ($integrations->isEmpty()) {
            $this->warn('No hay integraciones de Meta Ads habilitadas en base de datos.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Sincronizando métricas de Meta Ads para %d integración(es) activa(s) (últimos %d días)...',
            $integrations->count(),
            $days
        ));

        $hasErrors = false;

        foreach ($integrations as $integration) {
            $label = sprintf('[#%d %s]', $integration->id, $integration->name);

            try {
                $result = $integrationService->syncIntegration($integration, $days);
                $this->info("{$label} {$result['message']}");
            } catch (Throwable $e) {
                $hasErrors = true;
                $this->error("{$label} Error: {$e->getMessage()}");
            }
        }

        return $hasErrors ? self::FAILURE : self::SUCCESS;
    }
}
