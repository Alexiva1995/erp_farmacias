<?php

namespace App\Services\Products;

use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

class FarmatodoImageSyncService
{
    public const SYNC_STATE_CACHE_KEY = 'farmatodo_image_sync_state';
    private const ALGOLIA_HOSTS = [
        'https://VCOJEYD2PO-dsn.algolia.net',
        'https://api-search.farmatodo.com',
    ];

    private const ALGOLIA_INDEX = 'products-venezuela';
    private const ALGOLIA_APP_ID = 'VCOJEYD2PO';
    private const ALGOLIA_API_KEY = '869a91e98550dd668b8b1dc04bca9011';
    private const DROMEGA_IMAGE_BASE_URL = 'https://www.drogueriamega.com/ventas/imagenes';

    private const MAX_CONSECUTIVE_BLOCKS = 3;
    private const MAX_IMAGE_BYTES = 5 * 1024 * 1024; // 5 MB

    private const USER_AGENTS = [
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:130.0) Gecko/20100101 Firefox/130.0',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36',
        'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36',
    ];

    private int $consecutiveBlocks = 0;

    /**
     * Sincroniza imágenes de productos desde Farmatodo usando su código de barras.
     *
     * @return array{processed: int, updated: int, not_found: int, errors: int, aborted: bool}
     */
    public function syncMissingImages(int $limit = 100, bool $force = false, bool $dryRun = false): array
    {
        $stats = [
            'processed' => 0,
            'updated' => 0,
            'not_found' => 0,
            'errors' => 0,
            'aborted' => false,
        ];

        $masterConn = $this->getMasterConnection();
        $hasCheckedCol = Schema::connection($masterConn)->hasColumn('products', 'image_sync_checked_at');
        $state = Cache::get(self::SYNC_STATE_CACHE_KEY, []);

        if (!$dryRun) {
            Cache::forever(self::SYNC_STATE_CACHE_KEY, array_merge($state, [
                'status' => 'running',
                'started_at' => now()->toIso8601String(),
                'finished_at' => null,
                'last_error' => null,
            ]));
        }

        $query = Product::on($masterConn)
            ->select(['id', 'name', 'barcode', 'photo_url'])
            ->whereNotNull('barcode')
            ->where('barcode', '!=', '')
            ->whereRaw('CHAR_LENGTH(TRIM(barcode)) >= 6');

        if (!$force) {
            $query->where(function ($sub) {
                $sub->whereNull('photo_url')->orWhere('photo_url', '');
            });

            if ($hasCheckedCol) {
                $query->whereNull('image_sync_checked_at');
            }
        }

        $products = $query->orderBy('id')->limit($limit)->get();

        foreach ($products as $index => $product) {
            if ($this->consecutiveBlocks >= self::MAX_CONSECUTIVE_BLOCKS) {
                $stats['aborted'] = true;
                Log::warning('FarmatodoImageSync: Proceso abortado por bloqueos consecutivos (403/429).');
                break;
            }

            $stats['processed']++;
            $barcode = trim((string) $product->barcode);

            if ($barcode === '' || strlen($barcode) < 6) {
                $stats['not_found']++;
                if (!$dryRun && $hasCheckedCol) {
                    $this->markChecked($masterConn, (int) $product->id);
                }
                continue;
            }

            try {
                $imageUrl = $this->findImageUrlByBarcode($barcode);

                if ($imageUrl) {
                    if ($dryRun) {
                        $stats['updated']++;
                    } else {
                        $storedPath = $this->downloadAndStoreImage($imageUrl, $barcode);
                        if ($storedPath) {
                            $update = ['photo_url' => $storedPath];
                            if ($hasCheckedCol) {
                                $update['image_sync_checked_at'] = now();
                            }
                            $product->update($update);
                            $stats['updated']++;
                        } else {
                            $stats['errors']++;
                        }
                    }
                } elseif ($dryRun) {
                    if ($this->checkDromegaImageExists($barcode)) {
                        $stats['updated']++;
                    } else {
                        $stats['not_found']++;
                    }
                } else {
                    // Fallback a Droguería Mega cuando Farmatodo no tiene imagen
                    $storedPath = $this->downloadDromegaImage($barcode);
                    if ($storedPath) {
                        $update = ['photo_url' => $storedPath];
                        if ($hasCheckedCol) {
                            $update['image_sync_checked_at'] = now();
                        }
                        $product->update($update);
                        $stats['updated']++;
                    } else {
                        $stats['not_found']++;
                        if ($hasCheckedCol && $this->consecutiveBlocks === 0) {
                            $this->markChecked($masterConn, (int) $product->id);
                        }
                    }
                }
            } catch (Throwable $e) {
                $stats['errors']++;
                Log::error('FarmatodoImageSync: Error procesando producto', [
                    'product_id' => $product->id,
                    'barcode' => $barcode,
                    'error' => $e->getMessage(),
                ]);
            }

            // Pausa aleatoria (jitter) entre peticiones para evitar detección/baneo
            $this->humanDelay($index + 1);
        }

        if (!$dryRun) {
            $pendingInCycle = $this->countPendingInCycle($masterConn, $hasCheckedCol);
            $cyclesCompleted = (int) ($state['cycles_completed'] ?? 0);
            $lastCycleCompletedAt = $state['last_cycle_completed_at'] ?? null;

            if ($pendingInCycle === 0 && !$stats['aborted']) {
                $cyclesCompleted++;
                $lastCycleCompletedAt = now()->toIso8601String();
            }

            Cache::forever(self::SYNC_STATE_CACHE_KEY, [
                'status' => $stats['aborted'] ? 'rate_limited' : 'idle',
                'started_at' => $state['started_at'] ?? now()->toIso8601String(),
                'finished_at' => now()->toIso8601String(),
                'last_run_stats' => $stats,
                'cycles_completed' => $cyclesCompleted,
                'last_cycle_completed_at' => $lastCycleCompletedAt,
                'last_error' => null,
            ]);
        }

        return $stats;
    }

    /**
     * Retorna el estado y métricas reales de cobertura y avance del ciclo de imágenes.
     *
     * @return array<string, mixed>
     */
    public function getSyncStatus(): array
    {
        $masterConn = $this->getMasterConnection();
        $hasCheckedCol = Schema::connection($masterConn)->hasColumn('products', 'image_sync_checked_at');

        $checkedNullExpr = $hasCheckedCol ? 'image_sync_checked_at IS NULL' : '1 = 1';
        $checkedNotNullExpr = $hasCheckedCol ? 'image_sync_checked_at IS NOT NULL' : '0 = 1';

        $row = DB::connection($masterConn)
            ->table('products')
            ->whereNull('deleted_at')
            ->selectRaw("
                COUNT(*) as total_products,
                SUM(CASE WHEN photo_url IS NOT NULL AND TRIM(photo_url) != '' THEN 1 ELSE 0 END) as with_image,
                SUM(CASE WHEN (photo_url IS NULL OR TRIM(photo_url) = '') AND (barcode IS NULL OR CHAR_LENGTH(TRIM(barcode)) < 6) THEN 1 ELSE 0 END) as without_barcode,
                SUM(CASE WHEN (photo_url IS NULL OR TRIM(photo_url) = '') AND barcode IS NOT NULL AND CHAR_LENGTH(TRIM(barcode)) >= 6 AND {$checkedNullExpr} THEN 1 ELSE 0 END) as pending_in_cycle,
                SUM(CASE WHEN (photo_url IS NULL OR TRIM(photo_url) = '') AND barcode IS NOT NULL AND CHAR_LENGTH(TRIM(barcode)) >= 6 AND {$checkedNotNullExpr} THEN 1 ELSE 0 END) as checked_not_found
            ")
            ->first();

        $totalProducts = (int) ($row->total_products ?? 0);
        $withImage = (int) ($row->with_image ?? 0);
        $withoutBarcode = (int) ($row->without_barcode ?? 0);
        $pendingInCycle = (int) ($row->pending_in_cycle ?? 0);
        $checkedNotFound = (int) ($row->checked_not_found ?? 0);

        $cycleTotal = $pendingInCycle + $checkedNotFound;
        $cycleProgressPercent = $cycleTotal > 0
            ? round(($checkedNotFound / $cycleTotal) * 100, 1)
            : 100.0;
        $coveragePercent = $totalProducts > 0
            ? round(($withImage / $totalProducts) * 100, 1)
            : 0.0;

        $state = Cache::get(self::SYNC_STATE_CACHE_KEY, []);
        $cachedStatus = (string) ($state['status'] ?? 'idle');
        $cycleCompleted = $pendingInCycle === 0;

        $runtimeStatus = match (true) {
            $cachedStatus === 'running' => 'running',
            $cachedStatus === 'rate_limited' => 'rate_limited',
            $cycleCompleted => 'cycle_completed',
            default => 'idle',
        };

        return [
            'runtime_status' => $runtimeStatus,
            'cycle_completed' => $cycleCompleted,
            'total_products' => $totalProducts,
            'with_image' => $withImage,
            'without_barcode' => $withoutBarcode,
            'pending_in_cycle' => $pendingInCycle,
            'checked_not_found' => $checkedNotFound,
            'coverage_percent' => $coveragePercent,
            'cycle_progress_percent' => $cycleProgressPercent,
            'cycles_completed' => (int) ($state['cycles_completed'] ?? 0),
            'last_cycle_completed_at' => $state['last_cycle_completed_at'] ?? null,
            'started_at' => $state['started_at'] ?? null,
            'finished_at' => $state['finished_at'] ?? null,
            'last_run_stats' => $state['last_run_stats'] ?? null,
            'last_error' => $state['last_error'] ?? null,
        ];
    }

    /**
     * Reinicia las marcas de revisión en productos sin imagen para iniciar un nuevo ciclo completo.
     */
    public function resetCycle(): int
    {
        $masterConn = $this->getMasterConnection();
        if (!Schema::connection($masterConn)->hasColumn('products', 'image_sync_checked_at')) {
            return 0;
        }

        $affected = DB::connection($masterConn)
            ->table('products')
            ->where(function ($sub) {
                $sub->whereNull('photo_url')->orWhere('photo_url', '');
            })
            ->whereNotNull('image_sync_checked_at')
            ->update(['image_sync_checked_at' => null]);

        $state = Cache::get(self::SYNC_STATE_CACHE_KEY, []);
        $state['status'] = 'idle';
        $state['last_error'] = null;
        Cache::forever(self::SYNC_STATE_CACHE_KEY, $state);

        return (int) $affected;
    }

    private function markChecked(string $connection, int $productId): void
    {
        DB::connection($connection)
            ->table('products')
            ->where('id', $productId)
            ->update(['image_sync_checked_at' => now()]);
    }

    private function countPendingInCycle(string $connection, bool $hasCheckedCol): int
    {
        $query = DB::connection($connection)
            ->table('products')
            ->whereNull('deleted_at')
            ->where(function ($sub) {
                $sub->whereNull('photo_url')->orWhere('photo_url', '');
            })
            ->whereNotNull('barcode')
            ->whereRaw('CHAR_LENGTH(TRIM(barcode)) >= 6');

        if ($hasCheckedCol) {
            $query->whereNull('image_sync_checked_at');
        }

        return (int) $query->count();
    }

    /**
     * Consulta Algolia buscando coincidencia exacta por código de barras.
     */
    public function findImageUrlByBarcode(string $barcode): ?string
    {
        $payload = [
            'query' => $barcode,
            'filters' => "barcode:{$barcode}",
            'hitsPerPage' => 3,
        ];

        foreach (self::ALGOLIA_HOSTS as $host) {
            $url = "{$host}/1/indexes/" . self::ALGOLIA_INDEX . '/query';

            $response = Http::timeout(10)
                ->withHeaders($this->buildAlgoliaHeaders())
                ->post($url, $payload);

            if ($response->status() === 429 || $response->status() === 403) {
                $this->handleRateLimit($response->header('Retry-After'));
                continue;
            }

            if (!$response->successful()) {
                continue;
            }

            $this->consecutiveBlocks = 0;
            $hits = $response->json('hits', []);

            foreach ($hits as $hit) {
                $hitBarcode = trim((string) ($hit['barcode'] ?? ''));
                if ($hitBarcode !== $barcode) {
                    continue;
                }

                return $this->extractImageUrl($hit);
            }

            return null;
        }

        return null;
    }

    /**
     * Descarga la imagen validando tipo MIME y tamaño, y la guarda en el disco público.
     */
    private function downloadAndStoreImage(
        string $imageUrl,
        string $barcode,
        string $referer = 'https://www.farmatodo.com.ve/',
        bool $trackRateLimit = true,
        int $timeoutSeconds = 15,
    ): ?string {
        $response = Http::timeout($timeoutSeconds)
            ->withHeaders([
                'User-Agent' => $this->randomUserAgent(),
                'Accept' => 'image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
                'Referer' => $referer,
            ])
            ->get($imageUrl);

        if ($trackRateLimit && ($response->status() === 429 || $response->status() === 403)) {
            $this->handleRateLimit($response->header('Retry-After'));
            return null;
        }

        if (!$response->successful()) {
            return null;
        }

        $body = $response->body();
        if (strlen($body) === 0 || strlen($body) > self::MAX_IMAGE_BYTES) {
            return null;
        }

        $contentType = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        $extension = match ($contentType) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => null,
        };

        if (!$extension) {
            return null;
        }

        $safeBarcode = preg_replace('/[^A-Za-z0-9_-]/', '', $barcode);
        $path = "products/{$safeBarcode}.{$extension}";

        Storage::disk('public')->put($path, $body);

        return $path;
    }

    /**
     * Construye la URL pública de imagen en Droguería Mega a partir del código de barras.
     */
    private function buildDromegaImageUrl(string $barcode): ?string
    {
        $safeBarcode = preg_replace('/[^A-Za-z0-9_-]/', '', trim($barcode));
        if ($safeBarcode === '') {
            return null;
        }

        return self::DROMEGA_IMAGE_BASE_URL . "/{$safeBarcode}.jpg";
    }

    /**
     * Verifica mediante HEAD si la imagen existe en Droguería Mega (para modo dry-run).
     */
    private function checkDromegaImageExists(string $barcode): bool
    {
        $url = $this->buildDromegaImageUrl($barcode);
        if (!$url) {
            return false;
        }

        try {
            $response = Http::timeout(5)
                ->withHeaders(['User-Agent' => $this->randomUserAgent()])
                ->head($url);

            $contentType = strtolower((string) $response->header('Content-Type'));
            return $response->successful() && str_starts_with($contentType, 'image/');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Intenta descargar la imagen desde Droguería Mega sin afectar el control anti-ban de Farmatodo.
     */
    private function downloadDromegaImage(string $barcode): ?string
    {
        $url = $this->buildDromegaImageUrl($barcode);
        if (!$url) {
            return null;
        }

        try {
            return $this->downloadAndStoreImage(
                imageUrl: $url,
                barcode: $barcode,
                referer: 'https://www.drogueriamega.com/',
                trackRateLimit: false,
                timeoutSeconds: 6,
            );
        } catch (Throwable $e) {
            Log::debug('FarmatodoImageSync: Fallback Droguería Mega no disponible', [
                'barcode' => $barcode,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Extrae la URL de imagen principal desde un hit de Algolia.
     */
    private function extractImageUrl(array $hit): ?string
    {
        $candidates = [];

        if (!empty($hit['mediaImageUrl']) && is_string($hit['mediaImageUrl'])) {
            $candidates[] = $hit['mediaImageUrl'];
        }

        if (!empty($hit['media']) && is_array($hit['media'])) {
            foreach ($hit['media'] as $item) {
                if (is_string($item)) {
                    $candidates[] = $item;
                } elseif (is_array($item) && !empty($item['url'])) {
                    $candidates[] = $item['url'];
                }
            }
        }

        if (!empty($hit['images']) && is_array($hit['images'])) {
            foreach ($hit['images'] as $item) {
                if (is_string($item)) {
                    $candidates[] = $item;
                }
            }
        }

        foreach ($candidates as $url) {
            if (is_string($url) && (str_starts_with($url, 'http://') || str_starts_with($url, 'https://'))) {
                return $url;
            }
        }

        return null;
    }

    /**
     * Construye headers simulando tráfico legítimo del navegador.
     *
     * @return array<string, string>
     */
    private function buildAlgoliaHeaders(): array
    {
        return [
            'x-algolia-application-id' => self::ALGOLIA_APP_ID,
            'x-algolia-api-key' => self::ALGOLIA_API_KEY,
            'User-Agent' => $this->randomUserAgent(),
            'Accept' => 'application/json',
            'Accept-Language' => 'es-VE,es;q=0.9,en;q=0.8',
            'Origin' => 'https://www.farmatodo.com.ve',
            'Referer' => 'https://www.farmatodo.com.ve/',
        ];
    }

    private function randomUserAgent(): string
    {
        return self::USER_AGENTS[array_rand(self::USER_AGENTS)];
    }

    /**
     * Retorna la conexión al catálogo maestro (tovaerp_master) sin fallback silencioso a la conexión por defecto.
     */
    private function getMasterConnection(): string
    {
        try {
            if (config('database.connections.master_catalog') && Schema::connection('master_catalog')->hasTable('products')) {
                return 'master_catalog';
            }
        } catch (Throwable $e) {
            Log::warning("FarmatodoImageSyncService: conexión 'master_catalog' no disponible: " . $e->getMessage());
            throw new \RuntimeException("La conexión 'master_catalog' no está disponible.");
        }

        Log::warning("FarmatodoImageSyncService: tabla 'products' no disponible en 'master_catalog'.");
        throw new \RuntimeException("La conexión 'master_catalog' no está inicializada.");
    }

    /**
     * Aplica backoff exponencial ante respuestas 403/429.
     */
    private function handleRateLimit(?string $retryAfter): void
    {
        $this->consecutiveBlocks++;
        $seconds = is_numeric($retryAfter)
            ? min((int) $retryAfter, 60)
            : (5 * (3 ** ($this->consecutiveBlocks - 1)));

        Log::warning("FarmatodoImageSync: Rate limit detectado. Esperando {$seconds}s.");
        sleep($seconds);
    }

    /**
     * Pausa aleatoria entre peticiones y enfriamiento periódico por lote.
     */
    private function humanDelay(int $iteration): void
    {
        // Pausa aleatoria entre 350 ms y 850 ms
        usleep(random_int(350_000, 850_000));

        // Cada 50 productos, pausa de enfriamiento de 3 a 5 segundos
        if ($iteration % 50 === 0) {
            sleep(random_int(3, 5));
        }
    }
}
