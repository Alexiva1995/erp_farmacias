<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CashClosing;
use App\Models\DailyCashClosure;
use App\Services\CashClosure\CashClosureActionService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class FixNegativeUsdClosingsCommand extends Command
{
    /**
     * Firma y opciones del comando.
     *
     * @var string
     */
    protected $signature = 'app:fix-negative-usd-closings
                            {--closing= : ID de cierre individual específico}
                            {--daily= : ID de cierre diario específico}
                            {--from= : Fecha inicial opcional (YYYY-MM-DD)}
                            {--include-open : Incluir cierres de caja que aún estén abiertos}
                            {--dry-run : Ejecutar en modo simulación sin guardar cambios}';

    /**
     * Descripción del comando.
     *
     * @var string
     */
    protected $description = 'Corrige cierres de caja individuales y diarios con saldo negativo en USD causado por vueltos fantasma o duplicados.';

    /**
     * Ejecuta la corrección de cierres con USD negativo.
     */
    public function handle(CashClosureActionService $cashClosureActionService): int
    {
        $closingId = $this->option('closing');
        $dailyId = $this->option('daily');
        $fromDate = $this->option('from');
        $includeOpen = (bool) $this->option('include-open');
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->warn('Modo simulación activo: no se guardarán cambios en base de datos.');
        }

        if ($dailyId) {
            $result = $cashClosureActionService->repairNegativeUsdDailyClosure((int) $dailyId, $dryRun);
            $this->info(sprintf(
                'Cierre diario #%d procesado. Cierres reparados: %d | Órdenes ajustadas: %d',
                $result['daily_closure_id'],
                $result['repaired_closings'],
                $result['fixed_orders']
            ));
            return Command::SUCCESS;
        }

        $query = CashClosing::query();

        if ($closingId) {
            $query->where('id', (int) $closingId);
        } else {
            $query->where(function ($q) {
                $q->where('usd_cash', '<', 0)
                  ->orWhere('usd_delivered', '<', 0)
                  ->orWhere('usd_cash_payment_credit', '<', 0)
                  ->orWhere('cop_cash', '<', 0)
                  ->orWhere('cop_delivered', '<', 0)
                  ->orWhere('cop_cash_payment_credit', '<', 0);
            });

            if (!$includeOpen) {
                $query->where('status', CashClosing::CLOSED);
            }

            if (!empty($fromDate)) {
                $query->where('closing_date', '>=', Carbon::parse($fromDate)->startOfDay());
            }
        }

        $closings = $query->orderBy('id', 'asc')->get();

        if ($closings->isEmpty()) {
            $this->info('No se encontraron cierres de caja con saldo negativo en USD.');
            return Command::SUCCESS;
        }

        $rows = [];
        $fixedCount = 0;

        foreach ($closings as $closing) {
            $res = $cashClosureActionService->repairNegativeUsdClosing((int) $closing->id, $dryRun);
            if ($res['changed']) {
                $fixedCount++;
            }

            $rows[] = [
                '#' . $res['closing_id'],
                $closing->status,
                number_format($res['before']['usd_delivered'], 2) . ' -> ' . number_format($res['after']['usd_delivered'], 2),
                number_format($res['before']['cop_delivered'], 0) . ' -> ' . number_format($res['after']['cop_delivered'], 0),
                (string) $res['fixed_orders'],
                $res['changed'] ? 'Ajustado' : 'Sin cambios',
            ];
        }

        // Verificar cierres diarios cuyos totales USD o COP sigan negativos
        if (!$closingId) {
            $negativeDailies = DailyCashClosure::where(function ($q) {
                $q->where('usd_cash', '<', 0)
                  ->orWhere('usd_delivered', '<', 0)
                  ->orWhere('cop_cash', '<', 0)
                  ->orWhere('cop_delivered', '<', 0);
            })->get();

            foreach ($negativeDailies as $daily) {
                $cashClosureActionService->repairNegativeUsdDailyClosure((int) $daily->id, $dryRun);
            }
        }

        $this->table(
            ['Cierre', 'Estado', 'usd_delivered', 'cop_delivered', 'Órdenes', 'Resultado'],
            $rows
        );

        $this->info("Total analizados: {$closings->count()} | Con ajuste: {$fixedCount}");

        return Command::SUCCESS;
    }
}
