<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Catalog\ProductNameStandardizationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class StandardizeMasterNamesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 900;

    public function __construct(
        private readonly int $limit = 60,
        private readonly int $batchSize = 20,
        private readonly string $mode = 'ai',
        private readonly bool $continuous = false
    ) {}

    /**
     * Ejecuta un lote de normalización de nombres en segundo plano, genera solicitudes de cambio
     * y opcionalmente encadena el siguiente lote hasta completar pendientes.
     */
    public function handle(ProductNameStandardizationService $service): void
    {
        if ($service->isStopRequested()) {
            $service->stopOrResetRunState();
            return;
        }

        $startedAt = now()->toIso8601String();
        $this->writeState([
            'status' => 'running',
            'continuous' => $this->continuous,
            'started_at' => $startedAt,
            'heartbeat_at' => $startedAt,
            'finished_at' => null,
            'last_error' => null,
        ]);

        $processed = 0;
        $approved = 0;
        $needsReview = 0;
        $requestsCreated = 0;
        $failedChunks = 0;
        $consecutiveFailures = 0;
        $lastError = null;
        $hasMorePending = false;

        try {
            $connection = $service->getMasterConnection();
            $products = $service->fetchPendingProducts($this->limit, $connection);
            $batchId = 'ui_' . now()->format('Ymd_His') . '_' . Str::lower(Str::random(6));

            if ($products->isNotEmpty()) {
                $apiKey = trim((string) (config('services.gemini.api_key') ?: config('services.telegram.gemini_api_key') ?: env('GEMINI_API_KEY') ?: ''));
                $useAi = $this->mode === 'ai' && $apiKey !== '';
                $sourceLabel = $useAi ? 'Normalizador Manual (IA)' : 'Normalizador Manual (Reglas)';

                $chunks = $products->chunk(max(5, min(30, $this->batchSize)));
                $totalChunks = $chunks->count();

                foreach ($chunks as $index => $chunk) {
                    if ($service->isStopRequested()) {
                        break;
                    }

                    $this->writeState([
                        'status' => 'running',
                        'continuous' => $this->continuous,
                        'started_at' => $startedAt,
                        'heartbeat_at' => now()->toIso8601String(),
                        'finished_at' => null,
                        'last_error' => $lastError,
                    ]);

                    $results = $useAi
                        ? $service->processBatch($chunk->values(), $apiKey, $batchId, $connection)
                        : $service->processDeterministicBatch($chunk->values(), $batchId, $connection);

                    if (empty($results)) {
                        $failedChunks++;
                        $consecutiveFailures++;
                        $lastError = $useAi
                            ? ($service->getLastAiError() ?: 'Gemini no devolvió resultados válidos para el lote.')
                            : 'El lote determinista no generó resultados válidos.';

                        if ($consecutiveFailures >= 3) {
                            break;
                        }

                        if ($index + 1 < $totalChunks) {
                            sleep(2);
                        }
                        continue;
                    }

                    $consecutiveFailures = 0;
                    $service->saveStagingResults($results, $connection);
                    $requestsCreated += $service->enqueueChangeRequestsFromStaging($results, $sourceLabel, $connection);

                    foreach ($results as $row) {
                        $processed++;
                        if (($row['status'] ?? '') === 'approved') {
                            $approved++;
                        } else {
                            $needsReview++;
                        }
                    }

                    if ($useAi && $index + 1 < $totalChunks) {
                        sleep(2);
                    }
                }

                // Verificar si aún quedan productos pendientes para auto-encadenar
                if ($this->continuous && !$service->isStopRequested() && $consecutiveFailures < 3) {
                    $hasMorePending = $service->fetchPendingProducts(1, $connection)->isNotEmpty();
                }
            }

            $canChainAsync = config('queue.default', 'sync') !== 'sync';
            $willChain = $this->continuous && $hasMorePending && $canChainAsync && !$service->isStopRequested() && $consecutiveFailures < 3;

            $finalStatus = match (true) {
                $willChain => 'queued',
                $processed === 0 && $failedChunks > 0 => 'failed',
                default => 'idle',
            };

            $this->writeState([
                'status' => $finalStatus,
                'continuous' => $willChain,
                'started_at' => $startedAt,
                'heartbeat_at' => now()->toIso8601String(),
                'finished_at' => $willChain ? null : now()->toIso8601String(),
                'last_run_stats' => [
                    'processed' => $processed,
                    'approved' => $approved,
                    'needs_review' => $needsReview,
                    'requests_created' => $requestsCreated,
                    'failed_chunks' => $failedChunks,
                ],
                'last_error' => $lastError,
            ]);

            if ($willChain) {
                self::dispatch($this->limit, $this->batchSize, $this->mode, true)
                    ->delay(now()->addSeconds(3));
            }
        } catch (Throwable $e) {
            Log::error('StandardizeMasterNamesJob: ' . $e->getMessage());
            $this->writeState([
                'status' => 'failed',
                'continuous' => false,
                'started_at' => $startedAt,
                'heartbeat_at' => now()->toIso8601String(),
                'finished_at' => now()->toIso8601String(),
                'last_run_stats' => [
                    'processed' => $processed,
                    'approved' => $approved,
                    'needs_review' => $needsReview,
                    'requests_created' => $requestsCreated,
                    'failed_chunks' => $failedChunks,
                ],
                'last_error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Marca el estado como fallido si el worker interrumpe el job.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('StandardizeMasterNamesJob: ' . ($exception?->getMessage() ?? 'Error desconocido'));

        $state = Cache::get(ProductNameStandardizationService::NAME_SYNC_STATE_CACHE_KEY, []);
        $state['status'] = 'failed';
        $state['continuous'] = false;
        $state['heartbeat_at'] = now()->toIso8601String();
        $state['finished_at'] = now()->toIso8601String();
        $state['last_error'] = $exception?->getMessage() ?? 'Error desconocido';

        $this->writeState($state);
    }

    /**
     * Persiste el estado de ejecución en caché con expiración segura.
     *
     * @param array<string, mixed> $state
     */
    private function writeState(array $state): void
    {
        Cache::put(
            ProductNameStandardizationService::NAME_SYNC_STATE_CACHE_KEY,
            $state,
            now()->addDays(7)
        );
    }
}
