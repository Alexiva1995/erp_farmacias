<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Catalog\MasterLaboratoryDeduplicationService;
use Illuminate\Console\Command;

class DeduplicateMasterLaboratoriesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'laboratories:deduplicate-master
                            {--dry-run : Simula el análisis y muestra resultados sin modificar la BD}
                            {--ai : Usa Gemini para detectar duplicados equivalentes no evidentes por texto}
                            {--apply-ai : Aplica también los grupos detectados por IA con confianza high}
                            {--purge-empty : Elimina los laboratorios que tienen 0 productos asociados}
                            {--include-generales : Permite eliminar GENERALES/GENERAL si están en 0 productos}
                            {--export-report= : Ruta CSV para exportar el reporte completo}
                            {--connection= : Conexión opcional (por defecto master_catalog)}';

    /**
     * @var string
     */
    protected $description = 'Estandariza nombres de laboratorios del catálogo maestro, fusiona duplicados y elimina laboratorios en 0 productos';

    public function handle(MasterLaboratoryDeduplicationService $service): int
    {
        $connection = $this->option('connection') ?: $service->getMasterConnection();
        $dryRun = (bool) $this->option('dry-run');
        $useAi = (bool) $this->option('ai');
        $applyAi = (bool) $this->option('apply-ai');
        $purgeEmpty = (bool) $this->option('purge-empty');
        $protectGenerales = !$this->option('include-generales');

        $apiKey = null;
        if ($useAi) {
            $geminiClient = app(\App\Services\Ai\GeminiClientService::class);
            if (!$geminiClient->isConfigured($connection)) {
                $this->warn('No hay API Key de Gemini configurada en BD; se omitirá la detección asistida por IA.');
                $useAi = false;
            } else {
                $apiKey = 'db';
            }
        }

        $this->info("Conexión activa: {$connection}");
        $this->info('Modo: ' . ($dryRun ? 'SIMULACIÓN (--dry-run)' : 'EJECUCIÓN REAL'));

        $analysis = $service->analyze($connection, $useAi, $apiKey, $protectGenerales);

        $this->info("Total laboratorios actuales: {$analysis['total_laboratories']}");
        $this->info('Grupos duplicados exactos normalizados: ' . count($analysis['merge_groups']));
        $this->info('Renombrados canónicos (sin duplicados): ' . count($analysis['renames']));
        $this->info('Candidatos fuzzy (revisión manual): ' . count($analysis['fuzzy_candidates']));
        if ($useAi) {
            $this->info('Candidatos detectados por IA: ' . count($analysis['ai_candidates']));
        }
        $this->info('Laboratorios en 0 productos: ' . count($analysis['empty_labs']));
        if (!empty($analysis['protected_empty_labs'])) {
            $this->line('Protegidos (no se eliminarán): ' . implode(', ', array_column($analysis['protected_empty_labs'], 'name')));
        }

        // Mostrar tabla resumida de fusiones exactas
        if (!empty($analysis['merge_groups'])) {
            $rows = [];
            foreach (array_slice($analysis['merge_groups'], 0, 30) as $group) {
                $loserNames = implode(', ', array_map(
                    static fn (array $l): string => "[{$l['id']}] {$l['name']} ({$l['products_count']})",
                    $group['losers']
                ));
                $rows[] = [
                    "[{$group['winner_id']}] {$group['canonical_name']} ({$group['winner_products']})",
                    $loserNames,
                    $group['total_products_moved'],
                ];
            }
            $this->newLine();
            $this->info('Vista previa de fusiones exactas (máx. 30):');
            $this->table(['Ganador (canónico)', 'Perdedores (a fusionar)', 'Productos a mover'], $rows);
        }

        // Mostrar muestra de laboratorios en 0 productos
        if (!empty($analysis['empty_labs'])) {
            $preview = array_slice(
                array_map(static fn (array $l): string => "[{$l['id']}] {$l['name']}", $analysis['empty_labs']),
                0,
                40
            );
            $this->newLine();
            $this->info('Laboratorios en 0 productos (muestra máx. 40):');
            $this->line('  ' . implode(', ', $preview));
        }

        // Exportar reporte CSV si se indicó ruta
        if ($exportPath = $this->option('export-report')) {
            $written = $service->exportReportCsv($analysis, (string) $exportPath);
            $this->info("Reporte CSV exportado ({$written} filas): {$exportPath}");
        }

        if ($dryRun) {
            $this->info('Simulación finalizada. No se modificó la base de datos.');
            return self::SUCCESS;
        }

        $groupsToMerge = $analysis['merge_groups'];
        if ($applyAi && !empty($analysis['ai_candidates'])) {
            $highAi = array_values(array_filter(
                $analysis['ai_candidates'],
                static fn (array $c): bool => $c['confidence'] === 'high'
            ));
            $groupsToMerge = array_merge($groupsToMerge, $highAi);
        }

        if (!empty($groupsToMerge) || !empty($analysis['renames'])) {
            $mergeResult = $service->applyMerges($groupsToMerge, $analysis['renames'], $connection);
            $this->info(
                "Fusiones aplicadas: {$mergeResult['merged_groups']} grupos | " .
                "Laboratorios eliminados por fusión: {$mergeResult['deleted_losers']} | " .
                "Productos reasignados: {$mergeResult['products_moved']} | " .
                "Renombrados canónicos: {$mergeResult['renamed']}"
            );
        } else {
            $this->info('No hubo fusiones ni renombrados pendientes.');
        }

        if ($purgeEmpty) {
            $purgeResult = $service->purgeEmptyLaboratories($protectGenerales, $connection);
            $this->info("Laboratorios en 0 productos eliminados: {$purgeResult['deleted']}");
        } else {
            $this->line('Omitida eliminación de laboratorios en 0 productos (usa --purge-empty para ejecutarla).');
        }

        return self::SUCCESS;
    }
}
