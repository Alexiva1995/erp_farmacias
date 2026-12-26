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
        private readonly int $batchSize = 30,
        private readonly string $mode = 'ai'
    ) {}

    /**
     * Ejecuta un lote de normalización de nombres en segundo plano y genera solicitudes de cambio.
     */
    public function handle(ProductNameStandardizationService $service): void
    {
        $startedAt = now()->toIso8601String();
        Cache::forever(ProductNameStandardizationService::NAME_SYNC_STATE_CACHE_KEY, [
            'status' => 'running',
            'started_at' => $startedAt,
            'finished_at' => null,
            'last_error' => null,
        ]);

        $connection = $service->getMasterConnection();
        $products = $service->fetchPendingProducts($this->limit, $connection);
        $batchId = 'ui_' . now()->format('Ymd_His') . '_' . Str::lower(Str::random(6));

        $processed = 0;
        $approved = 0;
        $needsReview = 0;
        $requestsCreated = 0;

        if ($products->isNotEmpty()) {
            $apiKey = trim((string) (config('services.gemini.api_key') ?: config('services.telegram.gemini_api_key') ?: env('GEMINI_API_KEY') ?: ''));
            $useAi = $this->mode === 'ai' && $apiKey !== '';
            $sourceLabel = $useAi ? 'Normalizador Manual (IA)' : 'Normalizador Manual (Reglas)';

            foreach ($products->chunk($this->batchSize) as $chunk) {
                $results = $useAi
                    ? $service->processBatch($chunk->values(), $apiKey, $batchId, $connection)
                    : $service->processDeterministicBatch($chunk->values(), $batchId, $connection);

                if (empty($results)) {
                    continue;
                }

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
            }
        }

        Cache::forever(ProductNameStandardizationService::NAME_SYNC_STATE_CACHE_KEY, [
            'status' => 'idle',
            'started_at' => $startedAt,
            'finished_at' => now()->toIso8601String(),
            'last_run_stats' => [
                'processed' => $processed,
                'approved' => $approved,
                'needs_review' => $needsReview,
                'requests_created' => $requestsCreated,
            ],
            'last_error' => null,
        ]);
    }

    /**
     * Marca el estado como fallido si el worker interrumpe el job.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('StandardizeMasterNamesJob: ' . ($exception?->getMessage() ?? 'Error desconocido'));

        $state = Cache::get(ProductNameStandardizationService::NAME_SYNC_STATE_CACHE_KEY, []);
        $state['status'] = 'failed';
        $state['finished_at'] = now()->toIso8601String();
        $state['last_error'] = $exception?->getMessage() ?? 'Error desconocido';

        Cache::forever(ProductNameStandardizationService::NAME_SYNC_STATE_CACHE_KEY, $state);
    }
}
