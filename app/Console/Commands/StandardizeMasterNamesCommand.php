<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Catalog\ProductNameStandardizationService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class StandardizeMasterNamesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'products:standardize-master-names
                            {--batch=30 : Cantidad de productos por petición a la API de Gemini}
                            {--limit=100 : Máximo de productos a procesar en esta corrida}
                            {--sleep=3 : Segundos de pausa entre lotes para evitar saturar la API}
                            {--dry-run : Simula el procesamiento y muestra resultados sin escribir en BD}
                            {--connection= : Conexión opcional (por defecto master_catalog)}
                            {--summary : Solo muestra el resumen actual de la tabla de staging}';

    /**
     * @var string
     */
    protected $description = 'Estandariza nombres de productos del catálogo maestro en staging usando Gemini por lotes, extrayendo y resolviendo laboratorios';

    public function handle(ProductNameStandardizationService $service): int
    {
        $connection = $this->option('connection') ?: $service->getMasterConnection();

        if ($this->option('summary')) {
            $this->renderSummary($service, $connection);
            return self::SUCCESS;
        }

        $apiKey = trim((string) (config('services.gemini.api_key') ?: config('services.telegram.gemini_api_key') ?: env('GEMINI_API_KEY') ?: ''));
        if ($apiKey === '') {
            $this->error('No se encontró GEMINI_API_KEY en el archivo .env.');
            return self::FAILURE;
        }

        $batchSize = max(1, min(50, (int) $this->option('batch')));
        $limit = max(1, (int) $this->option('limit'));
        $sleepSeconds = max(0, (int) $this->option('sleep'));
        $dryRun = (bool) $this->option('dry-run');
        $batchId = 'std_' . now()->format('Ymd_His') . '_' . Str::lower(Str::random(6));

        $this->info("Conexión activa: {$connection}");
        $this->info("Lote: {$batchSize} | Límite: {$limit} | Pausa: {$sleepSeconds}s | Dry-run: " . ($dryRun ? 'SÍ' : 'NO'));

        $products = $service->fetchPendingProducts($limit, $connection);
        if ($products->isEmpty()) {
            $this->info('No hay productos pendientes de procesar en staging.');
            $this->renderSummary($service, $connection);
            return self::SUCCESS;
        }

        $this->info("Productos pendientes seleccionados: {$products->count()}");

        $chunks = $products->chunk($batchSize);
        $totalChunks = $chunks->count();
        $processed = 0;
        $approved = 0;
        $needsReview = 0;
        $consecutiveFailures = 0;

        foreach ($chunks as $index => $chunk) {
            $chunkNum = $index + 1;
            $this->line("Procesando lote {$chunkNum}/{$totalChunks} ({$chunk->count()} productos)...");

            $results = $service->processBatch($chunk->values(), $apiKey, $batchId, $connection);
            if (empty($results)) {
                $consecutiveFailures++;
                $this->warn("El lote {$chunkNum} no devolvió resultados válidos (fallo consecutivo {$consecutiveFailures}/3).");

                if ($consecutiveFailures >= 3) {
                    $this->error('Se detiene la ejecución tras 3 fallos consecutivos para proteger la cuota de API.');
                    break;
                }

                if ($sleepSeconds > 0 && $chunkNum < $totalChunks) {
                    sleep($sleepSeconds);
                }
                continue;
            }

            $consecutiveFailures = 0;

            foreach ($results as $row) {
                $processed++;
                if ($row['status'] === 'approved') {
                    $approved++;
                } else {
                    $needsReview++;
                }
            }

            if ($dryRun) {
                $this->table(
                    ['ID', 'Original', 'Propuesto', 'Lab Extraído', 'Acción Lab', 'Confianza', 'Estado'],
                    array_map(static fn (array $r): array => [
                        $r['product_id'],
                        Str::limit((string) $r['original_name'], 35),
                        Str::limit((string) ($r['proposed_name'] ?? ''), 35),
                        $r['extracted_laboratory'] ?? '-',
                        $r['lab_action'],
                        $r['confidence'],
                        $r['status'],
                    ], $results)
                );
            } else {
                $service->saveStagingResults($results, $connection);
            }

            if ($sleepSeconds > 0 && $chunkNum < $totalChunks) {
                sleep($sleepSeconds);
            }
        }

        $this->info("Finalizado. Procesados: {$processed} | Aprobados: {$approved} | Requiere revisión: {$needsReview}");

        if (!$dryRun) {
            $this->renderSummary($service, $connection);
        }

        return self::SUCCESS;
    }

    private function renderSummary(ProductNameStandardizationService $service, string $connection): void
    {
        $summary = $service->getStagingSummary($connection);

        $this->newLine();
        $this->info('Resumen de staging (product_name_standardizations):');
        foreach ($summary['by_status'] as $status => $total) {
            $this->line("  Estado [{$status}]: {$total}");
        }

        $this->info('Acciones de laboratorio:');
        foreach ($summary['by_lab_action'] as $action => $total) {
            $this->line("  Lab [{$action}]: {$total}");
        }

        if (!empty($summary['new_labs'])) {
            $this->info('Laboratorios nuevos propuestos pendientes de creación (' . count($summary['new_labs']) . '):');
            $this->line('  ' . implode(', ', array_slice($summary['new_labs'], 0, 40)));
        }
    }
}
