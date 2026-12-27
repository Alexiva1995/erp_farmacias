<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Configuration;

use App\Http\Controllers\Controller;
use App\Http\Requests\Configuration\UpdateAiConfigurationRequest;
use App\Http\Resources\Configuration\AiConfigurationResource;
use App\Services\Configuration\AiConfigurationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class AiConfigurationController extends Controller
{
    public function __construct(
        private readonly AiConfigurationService $aiConfigService
    ) {}

    public function show(Request $request): JsonResponse
    {
        try {
            $scope = $request->query('scope') === 'master' ? 'master' : null;
            $config = $this->aiConfigService->getConfiguration($scope, false);

            return response()->json([
                'success' => true,
                'data' => new AiConfigurationResource($config),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }
    }

    public function update(UpdateAiConfigurationRequest $request): JsonResponse
    {
        try {
            $scope = $request->validated('scope') === 'master' ? 'master' : null;
            $config = $this->aiConfigService->updateConfiguration($request->validated(), $scope);

            return response()->json([
                'success' => true,
                'message' => 'Configuración de Inteligencia Artificial guardada correctamente.',
                'data' => new AiConfigurationResource($config),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }
    }

    public function syncModels(Request $request): JsonResponse
    {
        try {
            $scope = $request->input('scope') === 'master' ? 'master' : null;
            $config = $this->aiConfigService->getConfiguration($scope, true);

            return response()->json([
                'success' => true,
                'message' => 'Lista de modelos sincronizada con Google Gemini.',
                'data' => new AiConfigurationResource($config),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }
    }

    public function test(Request $request): JsonResponse
    {
        try {
            $scope = $request->input('scope') === 'master' ? 'master' : null;
            $result = $this->aiConfigService->testConnection($scope);

            return response()->json([
                'success' => $result['ok'],
                'message' => $result['message'],
                'data' => $result,
            ], $result['ok'] ? 200 : 422);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }
    }

    public function clearCooldowns(Request $request): JsonResponse
    {
        try {
            $scope = $request->input('scope') === 'master' ? 'master' : null;
            $cleared = $this->aiConfigService->clearCooldowns($scope);

            return response()->json([
                'success' => true,
                'message' => "Se liberaron {$cleared} bloqueo(s) temporal(es) de cuota.",
                'data' => ['cleared' => $cleared],
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }
    }
}
