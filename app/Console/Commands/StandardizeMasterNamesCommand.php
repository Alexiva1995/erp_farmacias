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
                            {--batch=20 : Cantidad de productos por petición a la API de Gemini}
                            {--limit=100 : Máximo de productos a procesar en esta corrida}
                            {--sleep=3 : Segundos de pausa entre lotes para evitar saturar la API}
                            {--exclude-tenant= : ID, BD o dominio del tenant a excluir (ej: victoriadoreshop.com)}
                            {--exclude-db= : Base de datos MySQL hermana a excluir por barcode}
                            {--exclude-db-user= : Usuario MySQL opcional para --exclude-db}
                            {--exclude-db-pass= : Contraseña MySQL opcional para --exclude-db}
                            {--exclude-barcodes= : Ruta CSV/TXT con códigos de barras a excluir}
                            {--dry-run : Simula el procesamiento y muestra resultados sin escribir en BD}
                            {--no-change-requests : No crear solicitudes en master_product_change_requests}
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

        $geminiClient = app(\App\Services\Ai\GeminiClientService::class);
        if (!$geminiClient->isConfigured($connection)) {
            $this->error('No hay API Key de Gemini configurada en BD (general_settings). Configúrala en Configuración → Inteligencia Artificial.');
            return self::FAILURE;
        }
        $apiKey = null;

        $batchSize = max(1, min(50, (int) $this->option('batch')));
        $limit = max(1, (int) $this->option('limit'));
        $sleepSeconds = max(0, (int) $this->option('sleep'));
        $dryRun = (bool) $this->option('dry-run');
        $batchId = 'std_' . now()->format('Ymd_His') . '_' . Str::lower(Str::random(6));

        $excludeTenants = $this->option('exclude-tenant') ? explode(',', (string) $this->option('exclude-tenant')) : [];
        $excludeDbs = $this->option('exclude-db') ? explode(',', (string) $this->option('exclude-db')) : [];
        $excludeFile = $this->option('exclude-barcodes') ? (string) $this->option('exclude-barcodes') : null;

        $excludeDbUser = $this->option('exclude-db-user') ? (string) $this->option('exclude-db-user') : null;
        $excludeDbPass = $this->option('exclude-db-pass') !== null ? (string) $this->option('exclude-db-pass') : null;

        $excluded = $service->resolveExcludedBarcodes($excludeTenants, $excludeDbs, $excludeFile, $excludeDbUser, $excludeDbPass);
        $excludedBarcodes = $excluded['barcodes'];

        $this->info("Conexión activa: {$connection}");
        $this->info("Lote: {$batchSize} | Límite: {$limit} | Pausa: {$sleepSeconds}s | Dry-run: " . ($dryRun ? 'SÍ' : 'NO'));
        if (!empty($excludedBarcodes)) {
            $this->info('Códigos excluidos protegidos: ' . count($excludedBarcodes) . ' [' . implode(', ', $excluded['sources']) . ']');
        } elseif (!empty($excludeTenants) || !empty($excludeDbs) || $excludeFile !== null) {
            $this->warn('Se indicaron exclusiones pero no se encontraron códigos de barras para excluir.');
        }

        $products = $service->fetchPendingProducts($limit, $connection, $excludedBarcodes);
        if ($products->isEmpty()) {
            $this->info('No hay productos pendientes de procesar en staging.');
            $this->renderSummary($service, $connection);
            return self::SUCCESS;
        }

        $startedAt = now()->toIso8601String();
        if (!$dryRun) {
            \Illuminate\Support\Facades\Cache::put(ProductNameStandardizationService::NAME_SYNC_STATE_CACHE_KEY, [
                'status' => 'running',
                'continuous' => false,
                'started_at' => $startedAt,
                'heartbeat_at' => $startedAt,
                'finished_at' => null,
                'last_error' => null,
            ], now()->addDays(7));
        }

        $this->info("Productos pendientes seleccionados: {$products->count()}");

        $chunks = $products->chunk($batchSize);
        $totalChunks = $chunks->count();
        $processed = 0;
        $approved = 0;
        $needsReview = 0;
        $requestsCreated = 0;
        $consecutiveFailures = 0;
        $lastError = null;

        foreach ($chunks as $index => $chunk) {
            $chunkNum = $index + 1;
            $this->line("Procesando lote {$chunkNum}/{$totalChunks} ({$chunk->count()} productos)...");

            if (!$dryRun) {
                \Illuminate\Support\Facades\Cache::put(ProductNameStandardizationService::NAME_SYNC_STATE_CACHE_KEY, [
                    'status' => 'running',
                    'continuous' => false,
                    'started_at' => $startedAt,
                    'heartbeat_at' => now()->toIso8601String(),
                    'finished_at' => null,
                    'last_error' => $lastError,
                ], now()->addDays(7));
            }

            $results = $service->processBatch($chunk->values(), null, $batchId, $connection);
            if (empty($results)) {
                $consecutiveFailures++;
                $lastError = $service->getLastAiError() ?: "El lote {$chunkNum} no devolvió resultados válidos.";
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
                if (!$this->option('no-change-requests')) {
                    $requestsCreated += $service->enqueueChangeRequestsFromStaging(
                        $results,
                        'Cron Normalizador (IA)',
                        $connection
                    );
                }
            }

            if ($sleepSeconds > 0 && $chunkNum < $totalChunks) {
                sleep($sleepSeconds);
            }
        }

        $this->info("Finalizado. Procesados: {$processed} | Aprobados: {$approved} | Requiere revisión: {$needsReview} | Solicitudes creadas: {$requestsCreated}");

        if (!$dryRun) {
            \Illuminate\Support\Facades\Cache::put(ProductNameStandardizationService::NAME_SYNC_STATE_CACHE_KEY, [
                'status' => ($processed === 0 && $lastError !== null) ? 'failed' : 'idle',
                'continuous' => false,
                'started_at' => $startedAt,
                'heartbeat_at' => now()->toIso8601String(),
                'finished_at' => now()->toIso8601String(),
                'last_run_stats' => [
                    'processed' => $processed,
                    'approved' => $approved,
                    'needs_review' => $needsReview,
                    'requests_created' => $requestsCreated,
                ],
                'last_error' => $lastError,
            ], now()->addDays(7));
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
