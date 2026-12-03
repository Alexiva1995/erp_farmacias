<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Suppliers\SupplierComparatorService;
use Illuminate\Console\Command;

class BackfillMarketSnapshotsCommand extends Command
{
    protected $signature = 'suppliers:backfill-market-snapshots {--weeks=8 : Número de semanas hacia atrás a poblar}';

    protected $description = 'Genera o actualiza snapshots semanales de mercado (precio USD y stock en droguerías) desde product_suppliers';

    public function handle(SupplierComparatorService $comparatorService): int
    {
        $weeks = max(1, min(26, (int) $this->option('weeks')));

        if ($weeks === 1) {
            $count = $comparatorService->recordWeeklyMarketSnapshots();
            $this->info("Snapshot semanal actualizado para {$count} códigos de barras.");
            return self::SUCCESS;
        }

        $count = $comparatorService->backfillMarketSnapshots($weeks);
        $this->info("Backfill completado ({$weeks} semanas): {$count} registros procesados.");

        return self::SUCCESS;
    }
}
