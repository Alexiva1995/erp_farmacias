<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\Tenancy\SaasInvoiceServiceInterface;
use Illuminate\Console\Command;

class MarkOverdueSaasInvoicesCommand extends Command
{
    /**
     * Nombre y firma del comando Artisan.
     *
     * @var string
     */
    protected $signature = 'saas:mark-overdue-invoices';

    /**
     * Descripción del comando Artisan.
     *
     * @var string
     */
    protected $description = 'Marca como vencidas (overdue) las facturas SaaS pendientes cuya fecha de vencimiento ya expiró.';

    /**
     * Ejecutar el comando de consola.
     */
    public function handle(SaasInvoiceServiceInterface $invoiceService): int
    {
        $this->info('Verificando facturas SaaS vencidas...');

        $result = $invoiceService->markOverdueInvoices();
        $marked = (int) ($result['marked_overdue'] ?? 0);

        $this->info("Facturas marcadas como vencidas (overdue): {$marked}.");

        return self::SUCCESS;
    }
}
