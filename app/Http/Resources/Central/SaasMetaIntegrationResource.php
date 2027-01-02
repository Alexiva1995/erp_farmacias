<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Models\SaasMetaIntegration;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Serializa la configuración de integración Meta Ads & MCP enmascarando siempre los tokens.
 *
 * @mixin SaasMetaIntegration
 */
class SaasMetaIntegrationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $accessToken = is_string($this->access_token) ? trim($this->access_token) : '';
        $mcpAuthToken = is_string($this->mcp_auth_token) ? trim($this->mcp_auth_token) : '';

        return [
            'id' => $this->id,
            'owner_scope' => $this->owner_scope,
            'tenant_id' => $this->tenant_id,
            'name' => $this->name,
            'meta_ads_enabled' => (bool) $this->meta_ads_enabled,
            'ad_account_id' => $this->ad_account_id,
            'api_version' => $this->api_version ?: (string) config('meta_ads.api_version', 'v21.0'),
            'has_access_token' => $accessToken !== '',
            'access_token_last4' => $this->extractLast4($accessToken),
            'mcp_enabled' => (bool) $this->mcp_enabled,
            'mcp_server_url' => $this->mcp_server_url,
            'has_mcp_auth_token' => $mcpAuthToken !== '',
            'mcp_auth_token_last4' => $this->extractLast4($mcpAuthToken),
            'last_synced_at' => $this->last_synced_at?->toIso8601String(),
            'last_sync_status' => $this->last_sync_status,
            'last_sync_error' => $this->last_sync_error,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Obtiene los últimos 4 caracteres de un secreto para mostrar confirmación visual sin exponerlo.
     */
    protected function extractLast4(string $secret): ?string
    {
        if ($secret === '') {
            return null;
        }

        return strlen($secret) <= 4 ? str_repeat('*', strlen($secret)) : substr($secret, -4);
    }
}
