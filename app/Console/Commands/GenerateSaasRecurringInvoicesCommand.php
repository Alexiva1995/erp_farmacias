<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\Tenancy\SaasInvoiceServiceInterface;
use Illuminate\Console\Command;

class GenerateSaasRecurringInvoicesCommand extends Command
{
    /**
     * Nombre y firma del comando Artisan.
     *
     * @var string
     */
    protected $signature = 'saas:generate-recurring-invoices
                            {--days-ahead=5 : Días de anticipación antes del corte para emitir la factura}
                            {--dry-run : Simula la generación sin escribir facturas en base de datos}';

    /**
     * Descripción del comando Artisan.
     *
     * @var string
     */
    protected $description = 'Genera automáticamente facturas pendientes SaaS por cada periodo vencido o próximo a vencer (con anticipación configurable).';

    /**
     * Ejecutar el comando de consola.
     */
    public function handle(SaasInvoiceServiceInterface $invoiceService): int
    {
        $daysAhead = max(0, (int) $this->option('days-ahead'));
        $dryRun = (bool) $this->option('dry-run');

        $modeLabel = $dryRun ? '[SIMULACIÓN] ' : '';
        $this->info("{$modeLabel}Generando facturas recurrentes SaaS (anticipación: {$daysAhead} días)...");

        $result = $invoiceService->generateRecurringInvoices(null, $daysAhead, $dryRun);

        $this->info("Fecha referencia: {$result['reference_date']} | Corte hasta: {$result['cutoff_date']}");
        $this->info("Suscripciones evaluadas: {$result['evaluated_subscriptions']}");
        $this->info("Suscripciones omitidas: {$result['skipped_subscriptions']}");
        $this->info("Facturas generadas: {$result['generated_invoices']}");

        return self::SUCCESS;
    }
}
