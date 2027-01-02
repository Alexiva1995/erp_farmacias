<?php

declare(strict_types=1);

namespace App\Services\Growth;

use App\Contracts\Repositories\SaasMetaIntegrationRepositoryInterface;
use App\Models\SaasMetaIntegration;
use Throwable;

class SaasMetaIntegrationService
{
    public function __construct(
        protected SaasMetaIntegrationRepositoryInterface $integrationRepository,
        protected MetaAdsSyncService $syncService,
        protected MetaMcpClientService $mcpClientService,
    ) {
    }

    /**
     * Obtiene la configuración central de Meta Ads & MCP (inicializándola si aún no existe).
     */
    public function getCentralIntegration(): SaasMetaIntegration
    {
        return $this->integrationRepository->getOrCreateCentral();
    }

    /**
     * Actualiza la integración central preservando tokens existentes si no se envían nuevos.
     *
     * @param array<string, mixed> $validated
     */
    public function updateCentralIntegration(array $validated): SaasMetaIntegration
    {
        $integration = $this->integrationRepository->getOrCreateCentral();

        $attributes = [
            'name' => isset($validated['name']) && trim((string) $validated['name']) !== ''
                ? trim((string) $validated['name'])
                : ($integration->name ?: 'Cuenta Tova ERP'),
            'meta_ads_enabled' => (bool) ($validated['meta_ads_enabled'] ?? false),
            'ad_account_id' => $this->normalizeAdAccountId($validated['ad_account_id'] ?? null),
            'api_version' => isset($validated['api_version']) && trim((string) $validated['api_version']) !== ''
                ? trim((string) $validated['api_version'])
                : ($integration->api_version ?: (string) config('meta_ads.api_version', 'v21.0')),
            'mcp_enabled' => (bool) ($validated['mcp_enabled'] ?? false),
            'mcp_server_url' => $this->normalizeNullableString($validated['mcp_server_url'] ?? null),
        ];

        // Preservar access_token salvo que se envíe uno nuevo o se solicite limpiarlo explícitamente
        $clearAccessToken = (bool) ($validated['clear_access_token'] ?? false);
        $incomingAccessToken = $this->normalizeNullableString($validated['access_token'] ?? null);
        if ($clearAccessToken) {
            $attributes['access_token'] = null;
        } elseif ($incomingAccessToken !== null) {
            $attributes['access_token'] = $incomingAccessToken;
        }

        // Preservar mcp_auth_token salvo que se envíe uno nuevo o se solicite limpiarlo explícitamente
        $clearMcpToken = (bool) ($validated['clear_mcp_auth_token'] ?? false);
        $incomingMcpToken = $this->normalizeNullableString($validated['mcp_auth_token'] ?? null);
        if ($clearMcpToken) {
            $attributes['mcp_auth_token'] = null;
        } elseif ($incomingMcpToken !== null) {
            $attributes['mcp_auth_token'] = $incomingMcpToken;
        }

        return $this->integrationRepository->updateIntegration($integration, $attributes);
    }

    /**
     * Ejecuta pruebas de conectividad de solo lectura contra Meta Graph API y/o servidor MCP.
     *
     * @return array<string, mixed>
     */
    public function testCentralConnection(): array
    {
        $integration = $this->integrationRepository->getOrCreateCentral();
        $credentials = $integration->toCredentials();

        $metaResult = null;
        $mcpResult = null;

        if ($credentials->adAccountId !== null || $credentials->accessToken !== null || $credentials->metaAdsEnabled) {
            $metaResult = $this->syncService->testConnection($credentials);
        }

        if ($credentials->mcpEnabled || $credentials->mcpServerUrl !== null) {
            $mcpResult = $this->mcpClientService->ping($credentials);
        }

        if ($metaResult === null && $mcpResult === null) {
            return [
                'ok' => false,
                'message' => 'No hay credenciales de Meta Ads ni servidor MCP configurados para probar.',
                'meta_ads' => null,
                'mcp' => null,
            ];
        }

        $metaOk = $metaResult === null || $metaResult['ok'] === true;
        $mcpOk = $mcpResult === null || $mcpResult['ok'] === true;
        $overallOk = $metaOk && $mcpOk;

        $message = $overallOk
            ? 'Conexión verificada correctamente.'
            : ($metaResult && !$metaResult['ok']
                ? $metaResult['message']
                : ($mcpResult['message'] ?? 'Falló la prueba de conexión.'));

        return [
            'ok' => $overallOk,
            'message' => $message,
            'meta_ads' => $metaResult,
            'mcp' => $mcpResult,
        ];
    }

    /**
     * Sincroniza una integración y persiste el resultado (fecha, estado y error) en BD.
     *
     * @return array<string, mixed>
     */
    public function syncIntegration(SaasMetaIntegration $integration, ?int $days = null): array
    {
        try {
            $result = $this->syncService->syncLastDays($integration, $days);

            if ($result['status'] === 'ok') {
                $this->integrationRepository->recordSyncResult($integration, 'ok', null);
            }

            return $result;
        } catch (Throwable $e) {
            $this->integrationRepository->recordSyncResult($integration, 'error', $e->getMessage());
            throw $e;
        }
    }

    /**
     * Normaliza el ID de cuenta publicitaria agregando el prefijo act_ si se proporciona solo numérico.
     */
    protected function normalizeAdAccountId(mixed $value): ?string
    {
        $normalized = $this->normalizeNullableString($value);
        if ($normalized === null) {
            return null;
        }

        return str_starts_with($normalized, 'act_') ? $normalized : 'act_' . $normalized;
    }

    /**
     * Limpia cadenas opcionales convirtiendo vacíos en null.
     */
    protected function normalizeNullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
