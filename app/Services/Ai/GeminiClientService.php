<?php

declare(strict_types=1);

namespace App\Services\Ai;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class GeminiClientService
{
    public const STRATEGY_COST_FIRST = 'cost_first';
    public const STRATEGY_BALANCED = 'balanced';
    public const STRATEGY_QUALITY_FIRST = 'quality_first';

    private const BASE_URL = 'https://generativelanguage.googleapis.com/v1beta';
    private const MODELS_CACHE_HOURS = 12;

    /**
     * Subcadenas que excluyen modelos no aptos para generateContent de texto/visión.
     *
     * @var array<int, string>
     */
    private const EXCLUDED_MODEL_PATTERNS = [
        'embedding',
        'imagen',
        'veo',
        'tts',
        'aqa',
        'whisper',
        'audio',
        'bison',
        'gecko',
        'learnlm',
        'robotics',
        'computer-use',
        'medpalm',
        'native-audio',
        'live',
    ];

    /**
     * Resuelve la configuración de Gemini exclusivamente desde la tabla general_settings en BD.
     * Nunca lee GEMINI_API_KEY desde .env ni config/services.php.
     *
     * @return array{
     *     enabled: bool,
     *     api_key: string|null,
     *     backup_api_key: string|null,
     *     strategy: string,
     *     model_priority: array<int, string>,
     *     disabled_models: array<int, string>,
     *     connection: string
     * }
     */
    public function resolveSettings(?string $connection = null): array
    {
        $conn = $connection ?: (string) config('database.default', 'mysql');

        $empty = [
            'enabled' => false,
            'api_key' => null,
            'backup_api_key' => null,
            'strategy' => self::STRATEGY_COST_FIRST,
            'model_priority' => [],
            'disabled_models' => [],
            'connection' => $conn,
        ];

        try {
            if (!Schema::connection($conn)->hasTable('general_settings')) {
                return $empty;
            }

            if (!Schema::connection($conn)->hasColumn('general_settings', 'gemini_api_key')) {
                return $empty;
            }

            $row = DB::connection($conn)->table('general_settings')->first([
                'gemini_enabled',
                'gemini_api_key',
                'gemini_backup_api_key',
                'gemini_strategy',
                'gemini_model_priority',
                'gemini_disabled_models',
            ]);

            if (!$row) {
                return $empty;
            }

            $apiKey = $this->decryptValue($row->gemini_api_key ?? null);
            $backupKey = $this->decryptValue($row->gemini_backup_api_key ?? null);
            $strategy = in_array((string) ($row->gemini_strategy ?? ''), [
                self::STRATEGY_COST_FIRST,
                self::STRATEGY_BALANCED,
                self::STRATEGY_QUALITY_FIRST,
            ], true) ? (string) $row->gemini_strategy : self::STRATEGY_COST_FIRST;

            $priority = is_string($row->gemini_model_priority ?? null)
                ? (json_decode($row->gemini_model_priority, true) ?: [])
                : (is_array($row->gemini_model_priority ?? null) ? $row->gemini_model_priority : []);

            $disabled = is_string($row->gemini_disabled_models ?? null)
                ? (json_decode($row->gemini_disabled_models, true) ?: [])
                : (is_array($row->gemini_disabled_models ?? null) ? $row->gemini_disabled_models : []);

            return [
                'enabled' => (bool) ($row->gemini_enabled ?? true),
                'api_key' => ($apiKey !== null && $apiKey !== '') ? $apiKey : null,
                'backup_api_key' => ($backupKey !== null && $backupKey !== '') ? $backupKey : null,
                'strategy' => $strategy,
                'model_priority' => array_values(array_filter(array_map('strval', $priority))),
                'disabled_models' => array_values(array_filter(array_map('strval', $disabled))),
                'connection' => $conn,
            ];
        } catch (\Throwable $e) {
            Log::warning('GeminiClientService: error leyendo general_settings en BD.', [
                'connection' => $conn,
                'message' => $e->getMessage(),
            ]);

            return $empty;
        }
    }

    /**
     * Indica si la conexión indicada tiene IA habilitada y al menos una API Key configurada en BD.
     */
    public function isConfigured(?string $connection = null): bool
    {
        $settings = $this->resolveSettings($connection);

        return $settings['enabled'] && ($settings['api_key'] !== null || $settings['backup_api_key'] !== null);
    }

    /**
     * Descubre dinámicamente todos los modelos disponibles para una API Key vía /v1beta/models
     * (incluyendo familias Gemini 2.5, 3.x, Hydrogen, Helium u otros modelos activos en la cuenta).
     *
     * @return array<int, array{id: string, display_name: string, tier: string, tier_rank: int, version_score: float}>
     */
    public function discoverModels(string $apiKey, bool $forceRefresh = false): array
    {
        $apiKey = trim($apiKey);
        if ($apiKey === '') {
            return [];
        }

        $cacheKey = 'gemini_models_' . md5($apiKey);
        if (!$forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && !empty($cached)) {
                return $cached;
            }
        }

        try {
            $response = Http::withHeaders([
                'x-goog-api-key' => $apiKey,
            ])->timeout(20)->get(self::BASE_URL . '/models');

            if (!$response->successful()) {
                Log::warning('GeminiClientService: no se pudo listar modelos desde /v1beta/models.', [
                    'status' => $response->status(),
                    'body' => mb_substr($response->body(), 0, 300),
                ]);

                return [];
            }

            $rawModels = (array) $response->json('models', []);
            $models = [];

            foreach ($rawModels as $model) {
                if (!is_array($model)) {
                    continue;
                }

                $methods = (array) ($model['supportedGenerationMethods'] ?? []);
                if (!in_array('generateContent', $methods, true)) {
                    continue;
                }

                $fullName = (string) ($model['name'] ?? '');
                $id = str_starts_with($fullName, 'models/') ? substr($fullName, 7) : $fullName;
                $id = trim($id);
                if ($id === '' || !$this->isUsableModelId($id)) {
                    continue;
                }

                $meta = $this->classifyModel($id);
                $models[$id] = [
                    'id' => $id,
                    'display_name' => (string) ($model['displayName'] ?? $id),
                    'tier' => $meta['tier'],
                    'tier_rank' => $meta['tier_rank'],
                    'version_score' => $meta['version_score'],
                ];
            }

            $result = array_values($models);
            $result = $this->sortModelsByStrategy($result, self::STRATEGY_COST_FIRST);

            if (!empty($result)) {
                Cache::put($cacheKey, $result, now()->addHours(self::MODELS_CACHE_HOURS));
            }

            return $result;
        } catch (\Throwable $e) {
            Log::warning('GeminiClientService: excepción listando modelos Gemini.', [
                'message' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Retorna la lista ordenada de modelos candidatos para la conexión actual según estrategia,
     * prioridad manual y modelos deshabilitados.
     *
     * @param array<string, mixed> $settings
     * @return array<int, string>
     */
    public function getOrderedModelIds(string $apiKey, array $settings, bool $forceRefresh = false): array
    {
        $discovered = $this->discoverModels($apiKey, $forceRefresh);
        $strategy = (string) ($settings['strategy'] ?? self::STRATEGY_COST_FIRST);
        $disabled = array_flip((array) ($settings['disabled_models'] ?? []));
        $manualPriority = (array) ($settings['model_priority'] ?? []);

        $sorted = $this->sortModelsByStrategy($discovered, $strategy);
        $discoveredIds = array_column($sorted, 'id');

        $ordered = [];
        // 1. Primero respetar el orden manual para los modelos que existen y no están deshabilitados
        foreach ($manualPriority as $id) {
            if (!isset($disabled[$id]) && (empty($discoveredIds) || in_array($id, $discoveredIds, true))) {
                $ordered[$id] = true;
            }
        }

        // 2. Luego agregar automáticamente cualquier modelo descubierto que no esté en prioridad manual
        foreach ($discoveredIds as $id) {
            if (!isset($disabled[$id]) && !isset($ordered[$id])) {
                $ordered[$id] = true;
            }
        }

        return array_keys($ordered);
    }

    /**
     * Ejecuta generateContent rotando automáticamente por todos los modelos habilitados
     * (de más económico con cuota a mayor capacidad) y luego por la clave de respaldo en BD si existe.
     *
     * @param array<string, mixed> $payload Cuerpo compatible con Gemini generateContent (contents, generationConfig, etc.)
     * @return array{
     *     ok: bool,
     *     text: string,
     *     json: mixed,
     *     model_used: string|null,
     *     key_slot: string|null,
     *     attempts: array<int, array<string, mixed>>,
     *     error: string|null
     * }
     */
    public function generateContent(
        array $payload,
        ?string $connection = null,
        int $timeout = 60,
        bool $expectJson = false
    ): array {
        $settings = $this->resolveSettings($connection);

        if (!$settings['enabled']) {
            return $this->errorResult('La integración de Gemini está deshabilitada en Configuración → Inteligencia Artificial.');
        }

        $keySlots = [];
        if ($settings['api_key'] !== null) {
            $keySlots['primary'] = $settings['api_key'];
        }
        if ($settings['backup_api_key'] !== null && $settings['backup_api_key'] !== $settings['api_key']) {
            $keySlots['backup'] = $settings['backup_api_key'];
        }

        if (empty($keySlots)) {
            return $this->errorResult('No hay API Key de Gemini configurada en BD. Configúrala en Configuración → Inteligencia Artificial.');
        }

        $attempts = [];
        $lastError = null;

        foreach ($keySlots as $slot => $apiKey) {
            $modelIds = $this->getOrderedModelIds($apiKey, $settings);

            if (empty($modelIds)) {
                $lastError = "No se pudieron obtener modelos disponibles para la API Key ({$slot}). Verifica que la clave sea válida.";
                $attempts[] = ['key_slot' => $slot, 'model' => null, 'status' => 'no_models', 'error' => $lastError];
                continue;
            }

            foreach ($modelIds as $modelId) {
                if ($this->isModelInCooldown($apiKey, $modelId)) {
                    $attempts[] = ['key_slot' => $slot, 'model' => $modelId, 'status' => 'cooldown'];
                    continue;
                }

                $requestPayload = $payload;
                $triedWithoutThinking = false;

                while (true) {
                    $this->recordTelemetry($settings['connection'], $modelId, 'request');

                    try {
                        $url = self::BASE_URL . "/models/{$modelId}:generateContent?key={$apiKey}";
                        $response = Http::withHeaders([
                            'x-goog-api-key' => $apiKey,
                            'Content-Type' => 'application/json',
                        ])->timeout($timeout)->post($url, $requestPayload);

                        if ($response->successful()) {
                            $text = (string) $response->json('candidates.0.content.parts.0.text', '');
                            $decoded = null;

                            if ($expectJson) {
                                $cleaned = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($text)) ?? trim($text);
                                $decoded = json_decode($cleaned, true);
                                if (!is_array($decoded)) {
                                    $lastError = "Modelo {$modelId} devolvió JSON inválido.";
                                    $attempts[] = ['key_slot' => $slot, 'model' => $modelId, 'status' => 'invalid_json'];
                                    $this->recordTelemetry($settings['connection'], $modelId, 'error', $lastError);
                                    break;
                                }
                            }

                            $this->recordTelemetry($settings['connection'], $modelId, 'success');
                            $attempts[] = ['key_slot' => $slot, 'model' => $modelId, 'status' => 'ok'];

                            return [
                                'ok' => true,
                                'text' => $text,
                                'json' => $decoded,
                                'model_used' => $modelId,
                                'key_slot' => $slot,
                                'attempts' => $attempts,
                                'error' => null,
                            ];
                        }

                        $status = $response->status();
                        $body = mb_substr($response->body(), 0, 500);

                        // Si el modelo no soporta thinkingConfig, reintentar inmediatamente sin ese parámetro
                        if (
                            $status === 400
                            && !$triedWithoutThinking
                            && isset($requestPayload['generationConfig']['thinkingConfig'])
                        ) {
                            unset($requestPayload['generationConfig']['thinkingConfig']);
                            $triedWithoutThinking = true;
                            continue;
                        }

                        // Si el modelo no soporta responseSchema, reintentar sin responseSchema conservando responseMimeType
                        if (
                            $status === 400
                            && isset($requestPayload['generationConfig']['responseSchema'])
                        ) {
                            unset($requestPayload['generationConfig']['responseSchema']);
                            continue;
                        }

                        if ($status === 429) {
                            $isDaily = stripos($body, 'PerDay') !== false
                                || stripos($body, 'daily') !== false
                                || stripos($body, 'quota exceeded') !== false;
                            $cooldownSeconds = $isDaily ? 1800 : max(65, (int) ($response->header('Retry-After') ?: 65));
                            $this->setModelCooldown($apiKey, $modelId, $cooldownSeconds, $isDaily ? 'Cuota diaria agotada (429)' : 'Límite por minuto (429)');
                            $lastError = "Modelo {$modelId} sin cuota (HTTP 429).";
                            $this->recordTelemetry($settings['connection'], $modelId, 'quota_error', $lastError);
                            $attempts[] = ['key_slot' => $slot, 'model' => $modelId, 'status' => 429, 'cooldown_s' => $cooldownSeconds];
                            break;
                        }

                        if ($status === 503) {
                            $this->setModelCooldown($apiKey, $modelId, 120, 'Servicio saturado (503)');
                            $lastError = "Modelo {$modelId} saturado temporalmente (HTTP 503).";
                            $this->recordTelemetry($settings['connection'], $modelId, 'error', $lastError);
                            $attempts[] = ['key_slot' => $slot, 'model' => $modelId, 'status' => 503];
                            break;
                        }

                        if ($status === 404) {
                            $this->setModelCooldown($apiKey, $modelId, 86400, 'Modelo no disponible (404)');
                            $lastError = "Modelo {$modelId} no disponible (HTTP 404).";
                            $this->recordTelemetry($settings['connection'], $modelId, 'error', $lastError);
                            $attempts[] = ['key_slot' => $slot, 'model' => $modelId, 'status' => 404];
                            break;
                        }

                        if (in_array($status, [401, 403], true)) {
                            $lastError = "API Key ({$slot}) inválida o sin permisos (HTTP {$status}).";
                            $this->recordTelemetry($settings['connection'], $modelId, 'error', $lastError);
                            $attempts[] = ['key_slot' => $slot, 'model' => $modelId, 'status' => $status, 'error' => $lastError];
                            // Saltar directamente a la siguiente clave (backup)
                            break 2;
                        }

                        $lastError = "Error HTTP {$status} en modelo {$modelId}.";
                        $this->recordTelemetry($settings['connection'], $modelId, 'error', $lastError);
                        $attempts[] = ['key_slot' => $slot, 'model' => $modelId, 'status' => $status];
                        break;
                    } catch (\Throwable $e) {
                        $lastError = "Excepción en modelo {$modelId}: " . $e->getMessage();
                        $this->recordTelemetry($settings['connection'], $modelId, 'error', $lastError);
                        $attempts[] = ['key_slot' => $slot, 'model' => $modelId, 'status' => 'exception', 'error' => $e->getMessage()];
                        break;
                    }
                }
            }
        }

        return [
            'ok' => false,
            'text' => '',
            'json' => null,
            'model_used' => null,
            'key_slot' => null,
            'attempts' => $attempts,
            'error' => $lastError ?: 'Todos los modelos de Gemini fallaron o están sin cuota temporalmente.',
        ];
    }

    /**
     * Retorna el estado de salud y telemetría de cada modelo descubierto para la conexión actual.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getModelsHealth(?string $connection = null, bool $forceRefresh = false): array
    {
        $settings = $this->resolveSettings($connection);
        $apiKey = $settings['api_key'] ?: $settings['backup_api_key'];

        if ($apiKey === null) {
            return [];
        }

        $discovered = $this->discoverModels($apiKey, $forceRefresh);
        $sorted = $this->sortModelsByStrategy($discovered, $settings['strategy']);
        $disabled = array_flip($settings['disabled_models']);
        $priorityOrder = array_flip($settings['model_priority']);
        $telemetry = Cache::get($this->telemetryCacheKey($settings['connection']), []);

        // Ordenar reflejando prioridad manual si existe
        usort($sorted, static function (array $a, array $b) use ($priorityOrder): int {
            $posA = $priorityOrder[$a['id']] ?? PHP_INT_MAX;
            $posB = $priorityOrder[$b['id']] ?? PHP_INT_MAX;
            if ($posA !== $posB) {
                return $posA <=> $posB;
            }
            return 0;
        });

        $result = [];
        foreach ($sorted as $model) {
            $id = $model['id'];
            $cooldown = Cache::get($this->cooldownCacheKey($apiKey, $id));
            $stats = (array) ($telemetry[$id] ?? []);

            $result[] = [
                'id' => $id,
                'display_name' => $model['display_name'],
                'tier' => $model['tier'],
                'enabled' => !isset($disabled[$id]),
                'status' => is_array($cooldown) ? 'cooldown' : 'available',
                'cooldown_until' => $cooldown['until'] ?? null,
                'cooldown_reason' => $cooldown['reason'] ?? null,
                'requests' => (int) ($stats['requests'] ?? 0),
                'successes' => (int) ($stats['successes'] ?? 0),
                'quota_errors' => (int) ($stats['quota_errors'] ?? 0),
                'last_used_at' => $stats['last_used_at'] ?? null,
                'last_error' => $stats['last_error'] ?? null,
            ];
        }

        return $result;
    }

    /**
     * Limpia los cooldowns de cuota de todos los modelos para las claves configuradas en BD.
     */
    public function clearAllCooldowns(?string $connection = null): int
    {
        $settings = $this->resolveSettings($connection);
        $cleared = 0;

        foreach (array_filter([$settings['api_key'], $settings['backup_api_key']]) as $apiKey) {
            $models = $this->discoverModels($apiKey, false);
            foreach ($models as $model) {
                if (Cache::forget($this->cooldownCacheKey($apiKey, $model['id']))) {
                    $cleared++;
                }
            }
        }

        return $cleared;
    }

    /**
     * Prueba la conectividad real contra el primer modelo disponible usando las claves configuradas.
     *
     * @return array<string, mixed>
     */
    public function testConnection(?string $connection = null): array
    {
        $start = microtime(true);
        $result = $this->generateContent([
            'contents' => [
                ['parts' => [['text' => 'Responde exactamente OK']]],
            ],
            'generationConfig' => [
                'temperature' => 0,
                'maxOutputTokens' => 10,
            ],
        ], $connection, 20, false);

        $latencyMs = (int) round((microtime(true) - $start) * 1000);
        $conn = $connection ?: (string) config('database.default', 'mysql');
        $statusText = $result['ok']
            ? "OK ({$result['model_used']}, {$latencyMs}ms)"
            : ('Error: ' . mb_substr((string) $result['error'], 0, 450));

        try {
            if (Schema::connection($conn)->hasTable('general_settings') && Schema::connection($conn)->hasColumn('general_settings', 'gemini_last_tested_at')) {
                DB::connection($conn)->table('general_settings')->update([
                    'gemini_last_tested_at' => now(),
                    'gemini_last_status' => $statusText,
                ]);
            }
        } catch (\Throwable) {
            // Ignorar error secundario al registrar auditoría de prueba
        }

        return [
            'ok' => $result['ok'],
            'model_used' => $result['model_used'],
            'key_slot' => $result['key_slot'],
            'latency_ms' => $latencyMs,
            'message' => $result['ok']
                ? "Conexión exitosa usando {$result['model_used']} ({$latencyMs} ms)."
                : (string) $result['error'],
            'attempts' => $result['attempts'],
        ];
    }

    /**
     * Clasifica cualquier ID de modelo (2.5, 3.x, Hydrogen, Helium, etc.) en un tier de costo.
     *
     * @return array{tier: string, tier_rank: int, version_score: float}
     */
    private function classifyModel(string $id): array
    {
        $lower = strtolower($id);

        if (str_contains($lower, 'flash-lite') || str_contains($lower, 'lite')) {
            $tier = 'lite';
            $tierRank = 1;
        } elseif (str_contains($lower, 'flash')) {
            $tier = 'flash';
            $tierRank = 2;
        } else {
            // Pro y modelos frontera (hydrogen, helium, neon, carbon, ultra, etc.)
            $tier = 'pro';
            $tierRank = 3;
        }

        $versionScore = 0.0;
        if (preg_match('/(\d+(?:\.\d+)?)/', $lower, $m) === 1) {
            $versionScore = (float) $m[1];
        }
        if (str_contains($lower, 'latest')) {
            $versionScore += 0.01;
        }
        if (str_contains($lower, 'preview') || str_contains($lower, 'exp')) {
            $versionScore -= 0.05;
        }

        return [
            'tier' => $tier,
            'tier_rank' => $tierRank,
            'version_score' => $versionScore,
        ];
    }

    /**
     * Ordena los modelos según la estrategia elegida (más económico primero por defecto).
     *
     * @param array<int, array{id: string, display_name: string, tier: string, tier_rank: int, version_score: float}> $models
     * @return array<int, array{id: string, display_name: string, tier: string, tier_rank: int, version_score: float}>
     */
    private function sortModelsByStrategy(array $models, string $strategy): array
    {
        $rankMap = match ($strategy) {
            self::STRATEGY_BALANCED => ['flash' => 1, 'lite' => 2, 'pro' => 3],
            self::STRATEGY_QUALITY_FIRST => ['pro' => 1, 'flash' => 2, 'lite' => 3],
            default => ['lite' => 1, 'flash' => 2, 'pro' => 3],
        };

        usort($models, static function (array $a, array $b) use ($rankMap): int {
            $rA = $rankMap[$a['tier']] ?? 9;
            $rB = $rankMap[$b['tier']] ?? 9;
            if ($rA !== $rB) {
                return $rA <=> $rB;
            }
            if ($a['version_score'] !== $b['version_score']) {
                return $b['version_score'] <=> $a['version_score'];
            }
            return strcmp($a['id'], $b['id']);
        });

        return $models;
    }

    /**
     * Verifica si el ID de modelo es apto para llamadas generateContent de texto/visión.
     */
    private function isUsableModelId(string $id): bool
    {
        $lower = strtolower($id);
        if (!str_starts_with($lower, 'gemini')) {
            return false;
        }

        foreach (self::EXCLUDED_MODEL_PATTERNS as $pattern) {
            if (str_contains($lower, $pattern)) {
                return false;
            }
        }

        return true;
    }

    private function decryptValue(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $trimmed = trim($value);
        try {
            $decrypted = trim(Crypt::decryptString($trimmed));
            return $decrypted !== '' ? $decrypted : null;
        } catch (\Throwable) {
            // Si fue almacenado en texto plano previamente, devolverlo tal cual
            return $trimmed;
        }
    }

    private function isModelInCooldown(string $apiKey, string $modelId): bool
    {
        return Cache::has($this->cooldownCacheKey($apiKey, $modelId));
    }

    private function setModelCooldown(string $apiKey, string $modelId, int $seconds, string $reason): void
    {
        Cache::put(
            $this->cooldownCacheKey($apiKey, $modelId),
            [
                'until' => now()->addSeconds($seconds)->toIso8601String(),
                'reason' => $reason,
            ],
            now()->addSeconds($seconds)
        );
    }

    private function cooldownCacheKey(string $apiKey, string $modelId): string
    {
        return 'gemini_cd_' . md5($apiKey) . '_' . md5($modelId);
    }

    private function telemetryCacheKey(string $connection): string
    {
        return 'gemini_telemetry_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $connection);
    }

    private function recordTelemetry(string $connection, string $modelId, string $event, ?string $error = null): void
    {
        $key = $this->telemetryCacheKey($connection);
        $data = (array) Cache::get($key, []);
        $entry = (array) ($data[$modelId] ?? [
            'requests' => 0,
            'successes' => 0,
            'quota_errors' => 0,
            'last_used_at' => null,
            'last_error' => null,
        ]);

        if ($event === 'request') {
            $entry['requests'] = (int) $entry['requests'] + 1;
            $entry['last_used_at'] = now()->toIso8601String();
        } elseif ($event === 'success') {
            $entry['successes'] = (int) $entry['successes'] + 1;
            $entry['last_error'] = null;
        } elseif ($event === 'quota_error') {
            $entry['quota_errors'] = (int) $entry['quota_errors'] + 1;
            $entry['last_error'] = $error;
        } elseif ($event === 'error') {
            $entry['last_error'] = $error;
        }

        $data[$modelId] = $entry;
        Cache::put($key, $data, now()->addDays(7));
    }

    /**
     * @return array{ok: false, text: string, json: null, model_used: null, key_slot: null, attempts: array<int, array<string, mixed>>, error: string}
     */
    private function errorResult(string $message): array
    {
        return [
            'ok' => false,
            'text' => '',
            'json' => null,
            'model_used' => null,
            'key_slot' => null,
            'attempts' => [],
            'error' => $message,
        ];
    }
}
