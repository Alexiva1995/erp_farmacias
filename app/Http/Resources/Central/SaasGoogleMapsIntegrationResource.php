<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Models\SaasGoogleMapsIntegration;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Serializa la configuración de Google Maps Platform enmascarando siempre las API Keys.
 *
 * @mixin SaasGoogleMapsIntegration
 */
class SaasGoogleMapsIntegrationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $apiKey = is_string($this->api_key) ? trim($this->api_key) : '';
        $browserApiKey = is_string($this->browser_api_key) ? trim($this->browser_api_key) : '';

        return [
            'id' => $this->id,
            'owner_scope' => $this->owner_scope,
            'enabled' => (bool) $this->enabled,
            'has_api_key' => $apiKey !== '',
            'api_key_last4' => $this->extractLast4($apiKey),
            'has_browser_api_key' => $browserApiKey !== '',
            'browser_api_key_last4' => $this->extractLast4($browserApiKey),
            'default_country' => $this->default_country ?: 'VE',
            'default_city' => $this->default_city ?: 'San Cristóbal, Táchira',
            'last_tested_at' => $this->last_tested_at?->toIso8601String(),
            'last_test_status' => $this->last_test_status,
            'last_test_error' => $this->last_test_error,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Extrae únicamente los últimos 4 caracteres para confirmación visual sin exponer la clave.
     */
    protected function extractLast4(string $secret): ?string
    {
        if ($secret === '') {
            return null;
        }

        return strlen($secret) <= 4 ? str_repeat('*', strlen($secret)) : substr($secret, -4);
    }
}
