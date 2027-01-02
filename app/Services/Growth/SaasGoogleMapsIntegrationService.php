<?php

declare(strict_types=1);

namespace App\Services\Growth;

use App\Contracts\Repositories\SaasGoogleMapsIntegrationRepositoryInterface;
use App\Models\SaasGoogleMapsIntegration;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class SaasGoogleMapsIntegrationService
{
    public const PLACES_SEARCH_URL = 'https://places.googleapis.com/v1/places:searchText';

    public function __construct(
        protected SaasGoogleMapsIntegrationRepositoryInterface $integrationRepository
    ) {}

    /**
     * Obtiene la integración central de Google Maps (creándola si aún no existe).
     */
    public function getCentralIntegration(): SaasGoogleMapsIntegration
    {
        return $this->integrationRepository->getOrCreateCentral();
    }

    /**
     * Actualiza la integración central preservando claves encriptadas si no se reenvían.
     *
     * @param array<string, mixed> $validated
     */
    public function updateCentralIntegration(array $validated): SaasGoogleMapsIntegration
    {
        $integration = $this->integrationRepository->getOrCreateCentral();

        $attributes = [
            'enabled' => (bool) ($validated['enabled'] ?? false),
            'default_country' => isset($validated['default_country']) && trim((string) $validated['default_country']) !== ''
                ? strtoupper(trim((string) $validated['default_country']))
                : ($integration->default_country ?: 'VE'),
            'default_city' => isset($validated['default_city']) && trim((string) $validated['default_city']) !== ''
                ? trim((string) $validated['default_city'])
                : ($integration->default_city ?: 'San Cristóbal, Táchira'),
        ];

        // Preservar api_key de servidor salvo que llegue una nueva o se solicite limpiarla
        $clearApiKey = (bool) ($validated['clear_api_key'] ?? false);
        $incomingApiKey = $this->normalizeNullableString($validated['api_key'] ?? null);
        if ($clearApiKey) {
            $attributes['api_key'] = null;
        } elseif ($incomingApiKey !== null) {
            $attributes['api_key'] = $incomingApiKey;
        }

        // Preservar browser_api_key salvo que llegue una nueva o se solicite limpiarla
        $clearBrowserKey = (bool) ($validated['clear_browser_api_key'] ?? false);
        $incomingBrowserKey = $this->normalizeNullableString($validated['browser_api_key'] ?? null);
        if ($clearBrowserKey) {
            $attributes['browser_api_key'] = null;
        } elseif ($incomingBrowserKey !== null) {
            $attributes['browser_api_key'] = $incomingBrowserKey;
        }

        return $this->integrationRepository->updateIntegration($integration, $attributes);
    }

    /**
     * Devuelve la clave de servidor activa o lanza excepción controlada si no está configurada.
     */
    public function getServerApiKeyOrFail(): string
    {
        $integration = $this->integrationRepository->getOrCreateCentral();
        $apiKey = $this->normalizeNullableString($integration->api_key);

        if (!$integration->enabled) {
            throw new RuntimeException('La integración de Google Maps está deshabilitada. Actívala en Configurar Google Maps.');
        }

        if ($apiKey === null) {
            throw new RuntimeException('No hay API Key de Google Maps configurada en el panel central.');
        }

        return $apiKey;
    }

    /**
     * Prueba la API Key de servidor contra Google Places API (Text Search New) y persiste el resultado.
     *
     * @return array{ok: bool, message: string, tested_at: string, status: string}
     */
    public function testCentralConnection(): array
    {
        $integration = $this->integrationRepository->getOrCreateCentral();
        $apiKey = $this->normalizeNullableString($integration->api_key);

        if ($apiKey === null) {
            $error = 'Debes guardar una API Key de servidor antes de probar la conexión.';
            $updated = $this->integrationRepository->recordTestResult($integration, 'error', $error);

            return [
                'ok' => false,
                'message' => $error,
                'tested_at' => $updated->last_tested_at?->toIso8601String() ?? now()->toIso8601String(),
                'status' => 'error',
            ];
        }

        $city = $integration->default_city ?: 'San Cristóbal, Táchira';
        $country = $integration->default_country ?: 'VE';

        try {
            $response = Http::timeout(15)
                ->withHeaders([
                    'X-Goog-Api-Key' => $apiKey,
                    'X-Goog-FieldMask' => 'places.id,places.displayName',
                    'Content-Type' => 'application/json',
                ])
                ->post(self::PLACES_SEARCH_URL, [
                    'textQuery' => "farmacia {$city}",
                    'languageCode' => 'es',
                    'regionCode' => $country,
                    'pageSize' => 1,
                ]);

            if ($response->successful()) {
                $updated = $this->integrationRepository->recordTestResult($integration, 'ok', null);

                return [
                    'ok' => true,
                    'message' => 'Conexión con Google Places API verificada correctamente.',
                    'tested_at' => $updated->last_tested_at?->toIso8601String() ?? now()->toIso8601String(),
                    'status' => 'ok',
                ];
            }

            $errorMessage = (string) ($response->json('error.message') ?: "HTTP {$response->status()} al consultar Google Places API.");
            $updated = $this->integrationRepository->recordTestResult($integration, 'error', $errorMessage);

            return [
                'ok' => false,
                'message' => $errorMessage,
                'tested_at' => $updated->last_tested_at?->toIso8601String() ?? now()->toIso8601String(),
                'status' => 'error',
            ];
        } catch (Throwable $e) {
            $updated = $this->integrationRepository->recordTestResult($integration, 'error', $e->getMessage());

            return [
                'ok' => false,
                'message' => 'Error de red al probar Google Maps: ' . $e->getMessage(),
                'tested_at' => $updated->last_tested_at?->toIso8601String() ?? now()->toIso8601String(),
                'status' => 'error',
            ];
        }
    }

    /**
     * Entrega los parámetros de arranque del mapa interactivo para usuarios autorizados saas_admin.
     *
     * @return array<string, mixed>
     */
    public function getMapBootstrapConfig(): array
    {
        $integration = $this->integrationRepository->getOrCreateCentral();
        $browserKey = $this->normalizeNullableString($integration->browser_api_key);
        $serverKey = $this->normalizeNullableString($integration->api_key);

        // Si el administrador no separó claves, se entrega la misma como fallback controlado solo en saas_admin
        $effectiveMapKey = $browserKey ?? $serverKey;

        return [
            'enabled' => (bool) $integration->enabled,
            'has_server_key' => $serverKey !== null,
            'has_browser_key' => $effectiveMapKey !== null,
            'map_api_key' => $integration->enabled ? $effectiveMapKey : null,
            'default_country' => $integration->default_country ?: 'VE',
            'default_city' => $integration->default_city ?: 'San Cristóbal, Táchira',
            'last_test_status' => $integration->last_test_status,
        ];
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
