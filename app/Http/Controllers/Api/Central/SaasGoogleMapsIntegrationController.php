<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Central;

use App\Http\Controllers\Controller;
use App\Http\Requests\Central\UpdateSaasGoogleMapsIntegrationRequest;
use App\Http\Resources\Central\SaasGoogleMapsIntegrationResource;
use App\Services\Growth\SaasGoogleMapsIntegrationService;
use Illuminate\Http\JsonResponse;

class SaasGoogleMapsIntegrationController extends Controller
{
    public function __construct(
        protected SaasGoogleMapsIntegrationService $integrationService
    ) {}

    /**
     * Devuelve la configuración actual de Google Maps Platform con claves enmascaradas.
     */
    public function show(): JsonResponse
    {
        $integration = $this->integrationService->getCentralIntegration();

        return response()->json([
            'data' => new SaasGoogleMapsIntegrationResource($integration),
        ]);
    }

    /**
     * Actualiza la integración de Google Maps preservando claves no reenviadas.
     */
    public function update(UpdateSaasGoogleMapsIntegrationRequest $request): JsonResponse
    {
        $updated = $this->integrationService->updateCentralIntegration($request->validated());

        return response()->json([
            'message' => 'Configuración de Google Maps guardada correctamente.',
            'data' => new SaasGoogleMapsIntegrationResource($updated),
        ]);
    }

    /**
     * Valida la API Key de servidor contra Google Places API (New).
     */
    public function test(): JsonResponse
    {
        $result = $this->integrationService->testCentralConnection();

        return response()->json([
            'message' => $result['message'],
            'data' => $result,
        ], $result['ok'] ? 200 : 422);
    }

    /**
     * Entrega la configuración mínima para inicializar el mapa JS en saas_admin.
     */
    public function mapConfig(): JsonResponse
    {
        return response()->json([
            'data' => $this->integrationService->getMapBootstrapConfig(),
        ]);
    }
}
