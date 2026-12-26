<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Master\ApproveMasterChangeRequest;
use App\Http\Requests\Master\RejectMasterChangeRequest;
use App\Http\Resources\MasterProductChangeRequestResource;
use App\Services\Catalog\MasterProductChangeRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

class MasterProductChangeRequestController extends Controller
{
    public function __construct(
        private MasterProductChangeRequestService $changeRequestService
    ) {}

    /**
     * Lista solicitudes de cambio hacia el Catálogo Maestro.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $perPage = (int) $request->query('per_page', 20);
            $paginator = $this->changeRequestService->listRequests(
                $request->only(['status', 'tenant_id', 'q']),
                $perPage
            );

            return response()->json([
                'data' => MasterProductChangeRequestResource::collection($paginator->items()),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Aprueba una solicitud (opcionalmente editada) y dispara la réplica controlada.
     */
    public function approve(ApproveMasterChangeRequest $request, int $id): JsonResponse
    {
        try {
            $user = $request->user();
            $updated = $this->changeRequestService->approveRequest(
                $id,
                $request->validated('edited_changes'),
                $request->validated('review_notes'),
                $user?->id ? (int) $user->id : null,
                $user?->name ? (string) $user->name : null
            );

            return response()->json([
                'message' => 'Solicitud aprobada y propagación controlada programada.',
                'data' => new MasterProductChangeRequestResource($updated),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Rechaza una solicitud pendiente dejando auditoría.
     */
    public function reject(RejectMasterChangeRequest $request, int $id): JsonResponse
    {
        try {
            $user = $request->user();
            $updated = $this->changeRequestService->rejectRequest(
                $id,
                $request->validated('review_notes'),
                $user?->id ? (int) $user->id : null,
                $user?->name ? (string) $user->name : null
            );

            return response()->json([
                'message' => 'Solicitud rechazada correctamente.',
                'data' => new MasterProductChangeRequestResource($updated),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }
}
