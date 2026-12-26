<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class ConsolidateHomologateMasterCatalogJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const STATUS_CACHE_KEY = 'master_catalog_homologation_status';
    public const REPORT_CACHE_KEY = 'master_catalog_last_homologation_report';

    /**
     * Un solo intento para evitar re-ejecuciones pesadas en paralelo.
     */
    public int $tries = 1;

    /**
     * Tiempo máximo de ejecución (30 minutos).
     */
    public int $timeout = 1800;

    /**
     * Ejecuta la consolidación y homologación global del catálogo maestro en segundo plano.
     */
    public function handle(): void
    {
        $startedAt = now()->toIso8601String();

        Cache::put(self::STATUS_CACHE_KEY, [
            'status'      => 'running',
            'started_at'  => $startedAt,
            'finished_at' => null,
            'message'     => 'Consolidación y homologación en progreso...',
            'report'      => [],
            'log'         => '',
        ], now()->addHours(2));

        try {
            $exitCode = Artisan::call('master-catalog:init');
            $output = trim((string) Artisan::output());
            $report = Cache::pull(self::REPORT_CACHE_KEY, []);

            $success = $exitCode === 0;

            Cache::put(self::STATUS_CACHE_KEY, [
                'status'      => $success ? 'completed' : 'failed',
                'started_at'  => $startedAt,
                'finished_at' => now()->toIso8601String(),
                'message'     => $success
                    ? 'Consolidación y homologación global completada.'
                    : 'El proceso finalizó con advertencias.',
                'report'      => is_array($report) ? $report : [],
                'log'         => $output,
            ], now()->addHours(2));
        } catch (Throwable $e) {
            Log::error('ConsolidateHomologateMasterCatalogJob: ' . $e->getMessage());

            Cache::put(self::STATUS_CACHE_KEY, [
                'status'      => 'failed',
                'started_at'  => $startedAt,
                'finished_at' => now()->toIso8601String(),
                'message'     => 'Error ejecutando homologación global: ' . $e->getMessage(),
                'report'      => [],
                'log'         => '',
            ], now()->addHours(2));

            throw $e;
        }
    }

    /**
     * Garantiza que el estado en caché no quede bloqueado en 'running' si el worker cancela el job.
     */
    public function failed(?Throwable $exception): void
    {
        $current = Cache::get(self::STATUS_CACHE_KEY, []);

        Cache::put(self::STATUS_CACHE_KEY, [
            'status'      => 'failed',
            'started_at'  => $current['started_at'] ?? null,
            'finished_at' => now()->toIso8601String(),
            'message'     => 'El proceso en segundo plano falló: ' . ($exception?->getMessage() ?? 'Error desconocido'),
            'report'      => [],
            'log'         => $current['log'] ?? '',
        ], now()->addHours(2));
    }
}
