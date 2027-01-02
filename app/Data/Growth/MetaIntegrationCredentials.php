<?php

declare(strict_types=1);

namespace App\Data\Growth;

use App\Models\SaasMetaIntegration;

/**
 * DTO inmutable con las credenciales y parámetros de conexión de Meta Ads y Meta MCP.
 */
final readonly class MetaIntegrationCredentials
{
    public function __construct(
        public ?string $adAccountId,
        public ?string $accessToken,
        public string $apiVersion,
        public ?string $mcpServerUrl,
        public ?string $mcpAuthToken,
        public bool $mcpEnabled,
        public bool $metaAdsEnabled = false,
    ) {
    }

    /**
     * Construye el DTO inmutable a partir de un modelo SaasMetaIntegration.
     */
    public static function fromModel(SaasMetaIntegration $integration): self
    {
        $apiVersion = trim((string) ($integration->api_version ?: config('meta_ads.api_version', 'v21.0')));

        return new self(
            adAccountId: self::normalizeNullable($integration->ad_account_id),
            accessToken: self::normalizeNullable($integration->access_token),
            apiVersion: $apiVersion !== '' ? $apiVersion : 'v21.0',
            mcpServerUrl: self::normalizeNullable($integration->mcp_server_url),
            mcpAuthToken: self::normalizeNullable($integration->mcp_auth_token),
            mcpEnabled: (bool) $integration->mcp_enabled,
            metaAdsEnabled: (bool) $integration->meta_ads_enabled,
        );
    }

    /**
     * Retorna el ID de cuenta publicitaria con el prefijo act_ requerido por Meta Graph API.
     */
    public function normalizedAdAccountId(): ?string
    {
        if ($this->adAccountId === null) {
            return null;
        }

        return str_starts_with($this->adAccountId, 'act_')
            ? $this->adAccountId
            : 'act_' . $this->adAccountId;
    }

    /**
     * Normaliza una cadena opcional retornando null si está vacía.
     */
    private static function normalizeNullable(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
