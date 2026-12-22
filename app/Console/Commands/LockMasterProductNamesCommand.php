<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Catalog\ProductNameStandardizationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LockMasterProductNamesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'products:lock-master-names
                            {--all-local : Toma todos los códigos de barras de la BD local actual y los bloquea en local y en master}
                            {--from-file= : Ruta CSV/TXT con códigos de barras a bloquear (ej: exportado de Victoria)}
                            {--from-db= : Base de datos MySQL hermana para leer los códigos de barras}
                            {--from-db-user= : Usuario MySQL opcional para --from-db}
                            {--from-db-pass= : Contraseña MySQL opcional para --from-db}
                            {--from-tenant= : ID, BD o dominio de un tenant registrado}
                            {--unlock : Desbloquea los productos indicados en vez de bloquearlos}
                            {--sync-local : Aplica también el bloqueo en la conexión central/local actual}
                            {--connection= : Conexión destino (por defecto master_catalog)}
                            {--dry-run : Muestra cuántos productos coinciden sin modificar la BD}';

    /**
     * @var string
     */
    protected $description = 'Marca productos como protegidos (is_name_locked = 1) en el catálogo maestro para que los scripts de estandarización los omitan';

    public function handle(ProductNameStandardizationService $service): int
    {
        $connection = $this->option('connection') ?: $service->getMasterConnection();
        $unlock = (bool) $this->option('unlock');
        $dryRun = (bool) $this->option('dry-run');
        $syncLocal = (bool) $this->option('sync-local');

        $allLocal = (bool) $this->option('all-local');
        $excludeTenants = $this->option('from-tenant') ? explode(',', (string) $this->option('from-tenant')) : [];
        $excludeDbs = $this->option('from-db') ? explode(',', (string) $this->option('from-db')) : [];
        $excludeFile = $this->option('from-file') ? (string) $this->option('from-file') : null;
        $excludeDbUser = $this->option('from-db-user') ? (string) $this->option('from-db-user') : null;
        $excludeDbPass = $this->option('from-db-pass') !== null ? (string) $this->option('from-db-pass') : null;

        if (!$allLocal && empty($excludeTenants) && empty($excludeDbs) && $excludeFile === null) {
            $this->error('Debes indicar al menos una fuente: --all-local, --from-file, --from-db o --from-tenant.');
            return self::FAILURE;
        }

        if ($allLocal) {
            $centralConn = config('tenancy.database.central_connection', 'mysql');
            $localBarcodes = DB::connection($centralConn)
                ->table('products')
                ->whereNotNull('barcode')
                ->whereRaw("TRIM(barcode) != ''")
                ->distinct()
                ->pluck('barcode')
                ->map(static fn ($bc): string => trim((string) $bc))
                ->filter()
                ->values()
                ->toArray();

            $barcodes = $localBarcodes;
            $sources = ["local:{$centralConn} (" . count($localBarcodes) . ')'];
            $syncLocal = true;
        } else {
            $resolved = $service->resolveExcludedBarcodes(
                $excludeTenants,
                $excludeDbs,
                $excludeFile,
                $excludeDbUser,
                $excludeDbPass
            );
            $barcodes = array_keys($resolved['barcodes']);
            $sources = $resolved['sources'];
        }

        $this->info('Fuentes leídas: ' . implode(', ', $sources));
        $this->info('Códigos de barras únicos encontrados: ' . count($barcodes));

        if (empty($barcodes)) {
            $this->warn('No se encontraron códigos de barras para procesar.');
            return self::SUCCESS;
        }

        if ($dryRun) {
            $matched = 0;
            foreach (array_chunk($barcodes, 500) as $chunk) {
                $matched += (int) DB::connection($connection)
                    ->table('products')
                    ->whereIn('barcode', $chunk)
                    ->count();
            }
            $this->info("Simulación (--dry-run): {$matched} productos coinciden en {$connection}. No se modificó la BD.");
            return self::SUCCESS;
        }

        $actionLabel = $unlock ? 'Desbloqueo' : 'Bloqueo';
        $result = $service->lockProductsByBarcodes($barcodes, $connection, $unlock);
        $this->info(
            "{$actionLabel} en {$connection}: {$result['matched']} coincidencias | {$result['updated']} actualizados."
        );

        if ($syncLocal) {
            $centralConn = config('tenancy.database.central_connection', 'mysql');
            if ($centralConn !== $connection && Schema::connection($centralConn)->hasTable('products')) {
                $localResult = $service->lockProductsByBarcodes($barcodes, $centralConn, $unlock);
                $this->info(
                    "{$actionLabel} en {$centralConn}: {$localResult['matched']} coincidencias | {$localResult['updated']} actualizados."
                );
            }
        }

        return self::SUCCESS;
    }
}
