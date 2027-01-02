<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CashClosing;
use App\Models\DailyCashClosure;
use App\Services\CashClosure\CashClosureActionService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FixMissingDailyClosuresCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:fix-missing-daily-closures
                            {--date= : Fecha específica en formato YYYY-MM-DD}
                            {--sync-dates : Reajusta las fechas de los cierres diarios creados para que coincidan con la fecha real de sus cajas}
                            {--rebuild-all : Desvincula y recalcula todas las cajas según su fecha real de órdenes y regenera los cierres diarios}
                            {--include-today : Incluir el día actual al consolidar pendientes}
                            {--dry-run : Simular sin guardar cambios en base de datos}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Genera de forma retroactiva todos los cierres diarios consolidados pendientes o no procesados por el cron.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $specificDate = $this->option('date');
        $syncDates = (bool) $this->option('sync-dates');
        $rebuildAll = (bool) $this->option('rebuild-all');
        $includeToday = (bool) $this->option('include-today');
        $dryRun = (bool) $this->option('dry-run');
        $cashClosureService = app(CashClosureActionService::class);

        if ($dryRun) {
            $this->warn('Modo simulación activo: no se guardarán cambios en base de datos.');
        }

        // Si se pasa la bandera --rebuild-all, recalcular y reconstruir todo limpiamente
        if ($rebuildAll && !$dryRun) {
            $this->info('Iniciando reconstrucción completa de cajas y cierres diarios...');
            DB::beginTransaction();
            try {
                // 1. Desvincular todas las cajas y vaciar cierres diarios
                DB::table('cash_closing')->update(['daily_closure_id' => null]);
                DB::table('daily_closures')->delete();

                // 2. Corregir fechas reales de cada caja según sus órdenes
                $allBoxes = CashClosing::all();
                foreach ($allBoxes as $box) {
                    $latestOrder = $box->orders()->where('status', 'Completed')->orderByDesc('created_at')->first();
                    if ($latestOrder && $latestOrder->created_at) {
                        $realDate = Carbon::parse($latestOrder->created_at)->toDateString();
                        $box->closing_date = $realDate;
                        $box->save();
                    }
                }

                DB::commit();
                $this->info('Cajas ajustadas con sus fechas reales.');
            } catch (\Exception $e) {
                DB::rollBack();
                $this->error('Error durante la preparación: ' . $e->getMessage());
                return Command::FAILURE;
            }
        }

        // Si se pasa la bandera --sync-dates, corregir las fechas de los daily_closures ya creados
        if ($syncDates) {
            $this->info('Sincronizando fechas de cierres diarios existentes con sus cajas asociadas...');
            $closures = DailyCashClosure::with('cashClosings')->get();
            $synced = 0;

            foreach ($closures as $dc) {
                $firstBox = $dc->cashClosings->first();
                if ($firstBox && $firstBox->closing_date) {
                    $boxDate = Carbon::parse($firstBox->closing_date)->format('Y-m-d') . ' 23:59:59';
                    DB::table('daily_closures')
                        ->where('id', $dc->id)
                        ->update([
                            'created_at' => $boxDate,
                            'updated_at' => $boxDate,
                        ]);
                    $synced++;
                }
            }

            $this->info("✓ Se corrigieron las fechas de {$synced} cierre(s) diario(s).");
            return Command::SUCCESS;
        }

        $this->info('Iniciando verificación de cierres diarios pendientes...');

        if ($specificDate) {
            if ($dryRun) {
                $this->info("Simulación: se consolidaría la fecha {$specificDate}.");
                return Command::SUCCESS;
            }
            $daily = $cashClosureService->closeDailyCashClosure(Carbon::parse($specificDate));
            if ($daily) {
                $this->info("Fecha {$specificDate} consolidada (ID: {$daily->id}).");
            } else {
                $this->info("No había cajas pendientes para {$specificDate}.");
            }
            return Command::SUCCESS;
        }

        $result = $cashClosureService->closePendingDailyClosures($includeToday, $dryRun);
        if (empty($result['pending_dates'])) {
            $this->info('No se encontraron cajas pendientes de cierre consolidado.');
            return Command::SUCCESS;
        }

        $this->info('Fechas detectadas: ' . implode(', ', $result['pending_dates']));
        $this->info("Proceso completado. Días consolidados: {$result['processed_count']}.");
        return Command::SUCCESS;
    }
}
