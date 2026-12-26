<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Catalog\MasterCatalogSupplierService;
use Illuminate\Console\Command;

class SyncMasterSupplierCatalogsCommand extends Command
{
    protected $signature = 'master:sync-supplier-catalogs
                            {--days=30 : Antigüedad máxima en días para considerar un catálogo vigente}
                            {--force : Sobrescribir incluso si la fecha no es estrictamente más reciente}';

    protected $description = 'Escanea todas las sucursales y consolida el último catálogo de cada proveedor en master_supplier_offers (tovaerp_master)';

    public function handle(MasterCatalogSupplierService $supplierService): int
    {
        $days = max(1, (int) $this->option('days'));
        $force = (bool) $this->option('force');

        $this->info("Sincronizando últimos catálogos de proveedores (máx. {$days} días) hacia tovaerp_master...");

        $stats = $supplierService->syncAllFromBranches($days, $force);

        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Sucursales escaneadas', $stats['branches_scanned']],
                ['Catálogos (prov. + formato) detectados', $stats['catalogs_found']],
                ['Catálogos sincronizados', $stats['catalogs_synced']],
                ['Filas consolidadas', $stats['rows_synced']],
                ['Omitidos (sin cambios o más viejos)', $stats['skipped']],
            ]
        );

        return self::SUCCESS;
    }
}
