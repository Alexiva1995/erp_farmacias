<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Suppliers\ReviewSupplierStructureRequest;
use App\Http\Resources\SupplierStructureRequestResource;
use App\Services\Suppliers\SupplierStructureRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupplierStructureRequestController extends Controller
{
    public function __construct(
        protected SupplierStructureRequestService $requestService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $paginated = $this->requestService->listRequests([
            'status' => $request->input('status', 'pending'),
            'search' => $request->input('search'),
            'page' => $request->input('page', 1),
            'per_page' => $request->input('per_page', 15),
        ]);

        return response()->json([
            'data' => SupplierStructureRequestResource::collection($paginated->getCollection())->resolve(),
            'total' => $paginated->total(),
            'pending_count' => $this->requestService->pendingCount(),
        ]);
    }

    public function pendingCount(): JsonResponse
    {
        return response()->json([
            'pending_count' => $this->requestService->pendingCount(),
        ]);
    }

    public function approve(ReviewSupplierStructureRequest $request, int $id): JsonResponse
    {
        try {
            $user = auth()->user();
            $reviewerName = $user?->name ?? $user?->username ?? 'Master Admin';

            $updated = $this->requestService->approveRequest(
                $id,
                $reviewerName,
                $request->validated('review_notes')
            );

            return response()->json([
                'message' => 'Plantilla aprobada, actualizada en el Master y propagada a los tenants.',
                'data' => new SupplierStructureRequestResource($updated),
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Error al aprobar la solicitud: ' . $e->getMessage()], 500);
        }
    }

    public function reject(ReviewSupplierStructureRequest $request, int $id): JsonResponse
    {
        try {
            $user = auth()->user();
            $reviewerName = $user?->name ?? $user?->username ?? 'Master Admin';

            $updated = $this->requestService->rejectRequest(
                $id,
                $reviewerName,
                $request->validated('review_notes')
            );

            return response()->json([
                'message' => 'Solicitud rechazada correctamente.',
                'data' => new SupplierStructureRequestResource($updated),
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Error al rechazar la solicitud: ' . $e->getMessage()], 500);
        }
    }
}
