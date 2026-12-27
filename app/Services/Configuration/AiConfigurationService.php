<?php

declare(strict_types=1);

namespace App\Services\Configuration;

use App\Models\GeneralSetting;
use App\Services\Ai\GeminiClientService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class AiConfigurationService
{
    public function __construct(
        private readonly GeminiClientService $geminiClient
    ) {}

    /**
     * Obtiene la configuración actual de Gemini y salud de modelos descubiertos.
     *
     * @return array<string, mixed>
     */
    public function getConfiguration(?string $connection = null, bool $forceRefreshModels = false): array
    {
        $conn = $this->resolveConnection($connection);
        $this->ensureColumnsExist($conn);

        $row = DB::connection($conn)->table('general_settings')->first();
        if (!$row) {
            GeneralSetting::on($conn)->create(['gemini_enabled' => true]);
            $row = DB::connection($conn)->table('general_settings')->first();
        }

        $settings = $this->geminiClient->resolveSettings($conn);
        $models = $this->geminiClient->getModelsHealth($conn, $forceRefreshModels);

        return [
            'connection' => $conn,
            'gemini_enabled' => $settings['enabled'],
            'has_api_key' => $settings['api_key'] !== null,
            'api_key_masked' => $this->maskKey($settings['api_key']),
            'has_backup_api_key' => $settings['backup_api_key'] !== null,
            'backup_api_key_masked' => $this->maskKey($settings['backup_api_key']),
            'gemini_strategy' => $settings['strategy'],
            'gemini_model_priority' => $settings['model_priority'],
            'gemini_disabled_models' => $settings['disabled_models'],
            'gemini_last_tested_at' => $row->gemini_last_tested_at ?? null,
            'gemini_last_status' => $row->gemini_last_status ?? null,
            'models' => $models,
        ];
    }

    /**
     * Actualiza la configuración de Gemini en BD conservando las claves previas si se envían vacías.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateConfiguration(array $data, ?string $connection = null): array
    {
        $conn = $this->resolveConnection($connection);
        $this->ensureColumnsExist($conn);

        $row = DB::connection($conn)->table('general_settings')->first();
        if (!$row) {
            $id = DB::connection($conn)->table('general_settings')->insertGetId([
                'gemini_enabled' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $row = DB::connection($conn)->table('general_settings')->where('id', $id)->first();
        }

        $payload = ['updated_at' => now()];

        if (array_key_exists('gemini_enabled', $data)) {
            $payload['gemini_enabled'] = (bool) $data['gemini_enabled'];
        }

        if (array_key_exists('gemini_strategy', $data) && is_string($data['gemini_strategy'])) {
            $payload['gemini_strategy'] = $data['gemini_strategy'];
        }

        if (array_key_exists('gemini_model_priority', $data) && is_array($data['gemini_model_priority'])) {
            $payload['gemini_model_priority'] = json_encode(array_values(array_unique(array_map('strval', $data['gemini_model_priority']))));
        }

        if (array_key_exists('gemini_disabled_models', $data) && is_array($data['gemini_disabled_models'])) {
            $payload['gemini_disabled_models'] = json_encode(array_values(array_unique(array_map('strval', $data['gemini_disabled_models']))));
        }

        // Conservar clave principal existente si llega vacía
        if (!empty($data['clear_api_key'])) {
            $payload['gemini_api_key'] = null;
        } elseif (array_key_exists('gemini_api_key', $data) && trim((string) ($data['gemini_api_key'] ?? '')) !== '') {
            $payload['gemini_api_key'] = Crypt::encryptString(trim((string) $data['gemini_api_key']));
        }

        // Conservar clave de respaldo existente si llega vacía
        if (!empty($data['clear_backup_api_key'])) {
            $payload['gemini_backup_api_key'] = null;
        } elseif (array_key_exists('gemini_backup_api_key', $data) && trim((string) ($data['gemini_backup_api_key'] ?? '')) !== '') {
            $payload['gemini_backup_api_key'] = Crypt::encryptString(trim((string) $data['gemini_backup_api_key']));
        }

        DB::connection($conn)->table('general_settings')
            ->where('id', $row->id)
            ->update($payload);

        // Refrescar lista de modelos si cambió alguna API Key
        $forceRefresh = isset($payload['gemini_api_key']) || isset($payload['gemini_backup_api_key']);

        return $this->getConfiguration($conn, $forceRefresh);
    }

    /**
     * Prueba conectividad real contra Gemini usando exclusivamente las claves en BD.
     *
     * @return array<string, mixed>
     */
    public function testConnection(?string $connection = null): array
    {
        $conn = $this->resolveConnection($connection);
        $this->ensureColumnsExist($conn);

        return $this->geminiClient->testConnection($conn);
    }

    /**
     * Limpia los cooldowns temporales de cuota de todos los modelos para esta conexión.
     */
    public function clearCooldowns(?string $connection = null): int
    {
        $conn = $this->resolveConnection($connection);

        return $this->geminiClient->clearAllCooldowns($conn);
    }

    private function resolveConnection(?string $connection = null): string
    {
        if ($connection === 'master') {
            return 'master_catalog';
        }

        return $connection ?: (string) config('database.default', 'mysql');
    }

    private function ensureColumnsExist(string $conn): void
    {
        if (!Schema::connection($conn)->hasTable('general_settings') || !Schema::connection($conn)->hasColumn('general_settings', 'gemini_api_key')) {
            throw new RuntimeException("Falta ejecutar la migración 'add_gemini_config_to_general_settings_table' en la conexión '{$conn}'.");
        }
    }

    private function maskKey(?string $key): ?string
    {
        if ($key === null || $key === '') {
            return null;
        }

        $len = strlen($key);
        if ($len <= 8) {
            return str_repeat('•', $len);
        }

        return substr($key, 0, 4) . str_repeat('•', 8) . substr($key, -4);
    }
}
