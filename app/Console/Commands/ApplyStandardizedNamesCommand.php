<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Catalog\ProductNameStandardizationService;
use Illuminate\Console\Command;

class ApplyStandardizedNamesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'products:apply-standardized-names
                            {--no-create-labs : Omite registros que requieren crear laboratorios nuevos}
                            {--exclude-tenant= : ID, BD o dominio del tenant a excluir (ej: victoriadoreshop.com)}
                            {--exclude-db= : Base de datos MySQL hermana a excluir por barcode}
                            {--exclude-db-user= : Usuario MySQL opcional para --exclude-db}
                            {--exclude-db-pass= : Contraseña MySQL opcional para --exclude-db}
                            {--exclude-barcodes= : Ruta CSV/TXT con códigos de barras a excluir}
                            {--export-review= : Ruta CSV para exportar registros en estado needs_review}
                            {--summary : Solo muestra el resumen de staging sin aplicar cambios}
                            {--connection= : Conexión opcional (por defecto master_catalog)}';

    /**
     * @var string
     */
    protected $description = 'Aplica en el catálogo maestro los nombres estandarizados aprobados y crea/asigna sus laboratorios';

    public function handle(ProductNameStandardizationService $service): int
    {
        $connection = $this->option('connection') ?: $service->getMasterConnection();

        $summary = $service->getStagingSummary($connection);
        $this->info("Conexión activa: {$connection}");
        $this->info('Aprobados pendientes de aplicar: ' . ($summary['by_status']['approved'] ?? 0));
        $this->info('En revisión manual (needs_review): ' . ($summary['by_status']['needs_review'] ?? 0));
        $this->info('Laboratorios nuevos propuestos: ' . count($summary['new_labs']));

        if (!empty($summary['new_labs'])) {
            $this->line('  Lista: ' . implode(', ', $summary['new_labs']));
        }

        if ($exportPath = $this->option('export-review')) {
            $count = $service->exportNeedsReviewCsv((string) $exportPath, $connection);
            $this->info("Exportados {$count} registros a revisar en: {$exportPath}");
        }

        if ($this->option('summary')) {
            return self::SUCCESS;
        }

        $excludeTenants = $this->option('exclude-tenant') ? explode(',', (string) $this->option('exclude-tenant')) : [];
        $excludeDbs = $this->option('exclude-db') ? explode(',', (string) $this->option('exclude-db')) : [];
        $excludeFile = $this->option('exclude-barcodes') ? (string) $this->option('exclude-barcodes') : null;
        $excludeDbUser = $this->option('exclude-db-user') ? (string) $this->option('exclude-db-user') : null;
        $excludeDbPass = $this->option('exclude-db-pass') !== null ? (string) $this->option('exclude-db-pass') : null;
        $excluded = $service->resolveExcludedBarcodes($excludeTenants, $excludeDbs, $excludeFile, $excludeDbUser, $excludeDbPass);

        if (!empty($excluded['barcodes'])) {
            $this->info('Códigos excluidos protegidos al aplicar: ' . count($excluded['barcodes']) . ' [' . implode(', ', $excluded['sources']) . ']');
        }

        $createMissingLabs = !$this->option('no-create-labs');
        $result = $service->applyApproved($createMissingLabs, $connection, $excluded['barcodes']);

        $this->info(
            "Aplicación completada. Productos actualizados: {$result['applied']} | " .
            "Laboratorios creados: {$result['labs_created']} | " .
            "Laboratorios asignados: {$result['labs_assigned']} | " .
            "Omitidos: {$result['skipped']}"
        );

        return self::SUCCESS;
    }
}
