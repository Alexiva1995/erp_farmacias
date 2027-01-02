<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Central;

use App\Http\Controllers\Controller;
use App\Http\Requests\Central\UpdateSaasMetaIntegrationRequest;
use App\Http\Resources\Central\SaasMetaIntegrationResource;
use App\Services\Growth\SaasMetaIntegrationService;
use Illuminate\Http\JsonResponse;

class SaasMetaIntegrationController extends Controller
{
    public function __construct(
        protected SaasMetaIntegrationService $integrationService
    ) {
    }

    /**
     * Devuelve la configuración actual de Meta Ads & MCP con tokens enmascarados.
     */
    public function show(): JsonResponse
    {
        $integration = $this->integrationService->getCentralIntegration();

        return response()->json([
            'data' => new SaasMetaIntegrationResource($integration),
        ]);
    }

    /**
     * Actualiza la configuración de Meta Ads & MCP preservando tokens no reenviados.
     */
    public function update(UpdateSaasMetaIntegrationRequest $request): JsonResponse
    {
        $updated = $this->integrationService->updateCentralIntegration($request->validated());

        return response()->json([
            'message' => 'Configuración de Meta Ads y MCP guardada correctamente.',
            'data' => new SaasMetaIntegrationResource($updated),
        ]);
    }

    /**
     * Prueba la conexión de solo lectura contra Meta Graph API y/o servidor MCP.
     */
    public function test(): JsonResponse
    {
        $result = $this->integrationService->testCentralConnection();

        return response()->json([
            'message' => $result['message'],
            'data' => $result,
        ], $result['ok'] ? 200 : 422);
    }
}
