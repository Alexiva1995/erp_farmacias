<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\Tenancy\SaasSellerCommissionServiceInterface;
use Carbon\Carbon;
use Illuminate\Console\Command;

class CloseSaasSellerCommissionsCommand extends Command
{
    /**
     * Nombre y firma del comando Artisan.
     *
     * @var string
     */
    protected $signature = 'saas:close-seller-commissions {--date= : Fecha de referencia opcional (YYYY-MM-DD)}';

    /**
     * Descripción del comando Artisan.
     *
     * @var string
     */
    protected $description = 'Ejecuta el cierre mensual (día 5) de comisiones de vendedores SaaS, generando pendientes y marcando el ciclo cerrado listo para liquidación.';

    /**
     * Ejecutar el comando de consola.
     */
    public function handle(SaasSellerCommissionServiceInterface $commissionService): int
    {
        $dateOpt = $this->option('date');
        $referenceDate = $dateOpt ? Carbon::parse((string) $dateOpt) : Carbon::now();

        $this->info('Ejecutando cierre mensual de comisiones SaaS...');

        $result = $commissionService->runMonthlyCutoff($referenceDate);

        $created = (int) ($result['generated']['commissions_created'] ?? 0);
        $closedCount = (int) ($result['closed_count'] ?? 0);
        $closedTotal = number_format((float) ($result['closed_total_usd'] ?? 0), 2);
        $cutoffDate = (string) ($result['cutoff_date'] ?? '');

        $this->info("Corte {$cutoffDate}: {$created} comisiones nuevas generadas, {$closedCount} cerradas para pago (\${$closedTotal} USD).");

        return self::SUCCESS;
    }
}
