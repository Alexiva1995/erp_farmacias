<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Master\ApproveMasterChangeRequest;
use App\Http\Requests\Master\BulkMasterChangeRequestActionRequest;
use App\Http\Requests\Master\ListMasterChangeRequestsRequest;
use App\Http\Requests\Master\RejectMasterChangeRequest;
use App\Http\Resources\MasterProductChangeRequestResource;
use App\Services\Catalog\MasterProductChangeRequestService;
use Illuminate\Http\JsonResponse;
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
    public function index(ListMasterChangeRequestsRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $perPage = (int) ($validated['per_page'] ?? 20);
            $paginator = $this->changeRequestService->listRequests(
                [
                    'status' => $validated['status'] ?? null,
                    'tenant_id' => $validated['tenant_id'] ?? null,
                    'product_tenant_id' => $validated['product_tenant_id'] ?? null,
                    'origin' => $validated['origin'] ?? null,
                    'quality' => $validated['quality'] ?? null,
                    'q' => $validated['q'] ?? null,
                ],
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
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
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
                $user?->name ? (string) $user->name : null,
                $request->validated('new_laboratory_name'),
                $request->validated('new_group_name')
            );

            $autoApprovedSiblings = (int) ($updated->getAttribute('auto_approved_siblings') ?? 0);
            $message = 'Solicitud aprobada y propagación controlada programada.';
            if ($autoApprovedSiblings > 0) {
                $label = $autoApprovedSiblings === 1 ? 'otra solicitud pendiente' : "otras {$autoApprovedSiblings} solicitudes pendientes";
                $message .= " Se aprobó automáticamente {$label} del mismo producto.";
            }

            return response()->json([
                'message' => $message,
                'meta' => [
                    'auto_approved_siblings' => $autoApprovedSiblings,
                ],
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

    /**
     * Aprueba múltiples solicitudes pendientes seleccionadas en lote.
     */
    public function bulkApprove(BulkMasterChangeRequestActionRequest $request): JsonResponse
    {
        try {
            $user = $request->user();
            $result = $this->changeRequestService->bulkApprove(
                $request->validated('ids'),
                $request->validated('review_notes'),
                $user?->id ? (int) $user->id : null,
                $user?->name ? (string) $user->name : null
            );

            return response()->json([
                'message' => "Aprobadas: {$result['processed']} | Fallidas: {$result['failed']}.",
                'data' => $result,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Rechaza múltiples solicitudes pendientes seleccionadas en lote.
     */
    public function bulkReject(BulkMasterChangeRequestActionRequest $request): JsonResponse
    {
        $notes = trim((string) ($request->validated('review_notes') ?? ''));
        if ($notes === '') {
            return response()->json(['message' => 'Debes indicar el motivo del rechazo masivo.'], 422);
        }

        try {
            $user = $request->user();
            $result = $this->changeRequestService->bulkReject(
                $request->validated('ids'),
                $notes,
                $user?->id ? (int) $user->id : null,
                $user?->name ? (string) $user->name : null
            );

            return response()->json([
                'message' => "Rechazadas: {$result['processed']} | Fallidas: {$result['failed']}.",
                'data' => $result,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Regenera solicitudes pendientes seleccionadas (o todas las del normalizador) con las reglas actuales.
     */
    public function regenerate(\App\Http\Requests\Master\RegenerateMasterChangeRequestsRequest $request): JsonResponse
    {
        try {
            $ids = (array) ($request->validated('ids') ?? []);
            $useAi = (bool) ($request->validated('use_ai') ?? true);

            $result = app(\App\Services\Catalog\ProductNameStandardizationService::class)
                ->regeneratePendingChangeRequests($ids, $useAi);

            return response()->json([
                'message' => "Regeneradas: {$result['updated']} | Fallidas: {$result['failed']}.",
                'data' => $result,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Lista todos los grupos de equivalencia del catálogo maestro (id, name).
     */
    public function groupsAll(): JsonResponse
    {
        try {
            return response()->json([
                'success' => true,
                'data' => $this->changeRequestService->listAllGroups(),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }
    }

    /**
     * Lista todos los orígenes del catálogo maestro (id, name).
     */
    public function originsAll(): JsonResponse
    {
        try {
            return response()->json([
                'success' => true,
                'data' => $this->changeRequestService->listAllOrigins(),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }
    }

    /**
     * Lista todos los tenants no maestros disponibles para filtrar por productos activos.
     */
    public function tenantsAll(): JsonResponse
    {
        try {
            return response()->json([
                'success' => true,
                'data' => $this->changeRequestService->listActiveTenants(),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }
    }
}
