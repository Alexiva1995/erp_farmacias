<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Products\FarmatodoImageSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncMasterImagesBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 600;

    public function __construct(
        private readonly int $limit = 50,
        private readonly bool $force = false
    ) {}

    /**
     * Ejecuta un lote de sincronización de imágenes en segundo plano.
     */
    public function handle(FarmatodoImageSyncService $syncService): void
    {
        $syncService->syncMissingImages($this->limit, $this->force, false);
    }

    /**
     * Evita que el estado en caché quede atascado en 'running' si el worker falla.
     */
    public function failed(?Throwable $exception): void
    {
        Log::error('SyncMasterImagesBatchJob: ' . ($exception?->getMessage() ?? 'Error desconocido'));

        $state = Cache::get(FarmatodoImageSyncService::SYNC_STATE_CACHE_KEY, []);
        $state['status'] = 'idle';
        $state['finished_at'] = now()->toIso8601String();
        $state['last_error'] = $exception?->getMessage() ?? 'Error desconocido';

        Cache::forever(FarmatodoImageSyncService::SYNC_STATE_CACHE_KEY, $state);
    }
}
