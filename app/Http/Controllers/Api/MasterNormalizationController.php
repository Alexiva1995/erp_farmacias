<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Master\RunImageSyncBatchRequest;
use App\Http\Requests\Master\RunNameStandardizationBatchRequest;
use App\Http\Resources\MasterNormalizationStatusResource;
use App\Jobs\StandardizeMasterNamesJob;
use App\Jobs\SyncMasterImagesBatchJob;
use App\Services\Catalog\ProductNameStandardizationService;
use App\Services\Products\FarmatodoImageSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class MasterNormalizationController extends Controller
{
    public function __construct(
        private readonly FarmatodoImageSyncService $imageSyncService,
        private readonly ProductNameStandardizationService $nameStandardizationService
    ) {}

    /**
     * Retorna el estado unificado de sincronización de imágenes y normalización de nombres.
     */
    public function status(): JsonResponse
    {
        try {
            $payload = [
                'images' => $this->imageSyncService->getSyncStatus(),
                'names' => $this->nameStandardizationService->getNormalizationStatus(),
            ];

            return response()->json([
                'success' => true,
                'data' => new MasterNormalizationStatusResource($payload),
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 503);
        }
    }

    /**
     * Despacha en cola un lote de sincronización de imágenes para productos pendientes del ciclo.
     */
    public function runImageBatch(RunImageSyncBatchRequest $request): JsonResponse
    {
        $state = Cache::get(FarmatodoImageSyncService::SYNC_STATE_CACHE_KEY, []);
        if (($state['status'] ?? 'idle') === 'running') {
            return response()->json([
                'success' => false,
                'message' => 'Ya hay un lote de imágenes en ejecución.',
            ], 409);
        }

        $limit = (int) ($request->validated('limit') ?? 50);
        $force = (bool) ($request->validated('force') ?? false);

        Cache::forever(FarmatodoImageSyncService::SYNC_STATE_CACHE_KEY, array_merge($state, [
            'status' => 'running',
            'started_at' => now()->toIso8601String(),
            'finished_at' => null,
            'last_error' => null,
        ]));

        SyncMasterImagesBatchJob::dispatch($limit, $force);

        return response()->json([
            'success' => true,
            'message' => "Lote de {$limit} imágenes encolado en segundo plano.",
        ], 202);
    }

    /**
     * Reinicia las marcas de revisión de imágenes para comenzar un nuevo ciclo completo.
     */
    public function resetImageCycle(): JsonResponse
    {
        try {
            $resetCount = $this->imageSyncService->resetCycle();

            return response()->json([
                'success' => true,
                'message' => "Ciclo reiniciado. {$resetCount} productos quedaron disponibles para nueva revisión.",
                'data' => ['reset_count' => $resetCount],
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 503);
        }
    }

    /**
     * Despacha en cola un lote de normalización de nombres y genera solicitudes de cambio.
     */
    public function runNameBatch(RunNameStandardizationBatchRequest $request): JsonResponse
    {
        $state = Cache::get(ProductNameStandardizationService::NAME_SYNC_STATE_CACHE_KEY, []);
        $isActive = in_array($state['status'] ?? 'idle', ['queued', 'running'], true)
            && !$this->nameStandardizationService->isRunStateStale($state);

        if ($isActive) {
            return response()->json([
                'success' => false,
                'message' => 'Ya hay un lote de normalización de nombres en ejecución.',
            ], 409);
        }

        $limit = (int) ($request->validated('limit') ?? 60);
        $batchSize = (int) ($request->validated('batch_size') ?? 20);
        $mode = (string) ($request->validated('mode') ?? 'ai');
        $continuous = (bool) ($request->validated('continuous') ?? false);

        $this->nameStandardizationService->clearStopRequest();

        $nowIso = now()->toIso8601String();
        Cache::put(ProductNameStandardizationService::NAME_SYNC_STATE_CACHE_KEY, array_merge($state, [
            'status' => 'queued',
            'continuous' => $continuous,
            'started_at' => $nowIso,
            'heartbeat_at' => $nowIso,
            'finished_at' => null,
            'last_error' => null,
        ]), now()->addDays(7));

        StandardizeMasterNamesJob::dispatch($limit, $batchSize, $mode, $continuous);

        $isSync = config('queue.default', 'sync') === 'sync';
        $message = $isSync
            ? "Lote de normalización ({$limit} productos) procesado."
            : ($continuous
                ? "Normalización continua iniciada en lotes de {$limit} productos."
                : "Lote de normalización ({$limit} productos) encolado. Las propuestas aparecerán en Solicitudes de Cambio.");

        return response()->json([
            'success' => true,
            'message' => $message,
        ], 202);
    }

    /**
     * Detiene una corrida continua de normalización de nombres o libera un estado bloqueado.
     */
    public function stopNameBatch(): JsonResponse
    {
        $this->nameStandardizationService->stopOrResetRunState();

        return response()->json([
            'success' => true,
            'message' => 'Normalización detenida y estado liberado correctamente.',
        ]);
    }
}
