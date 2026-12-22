<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Central;

use App\Contracts\Tenancy\SaasSellerServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Central\AssignTenantSellerRequest;
use App\Http\Requests\Central\StoreSaasSellerRequest;
use App\Http\Requests\Central\UpdateSaasSellerRequest;
use App\Http\Resources\Central\SaasSellerAssignmentResource;
use App\Http\Resources\Central\SaasSellerResource;
use App\Http\Resources\TenantResource;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class SaasSellerController extends Controller
{
    public function __construct(
        protected SaasSellerServiceInterface $sellerService
    ) {}

    /**
     * Listado paginado de vendedores SaaS con conteo de cartera asignada.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = [
            'search' => $request->input('search'),
            'is_active' => $request->input('is_active'),
        ];
        $perPage = (int) $request->input('per_page', 25);

        $paginator = $this->sellerService->getPaginatedSellers($filters, $perPage);

        return SaasSellerResource::collection($paginator)->response();
    }

    /**
     * Detalle de un vendedor SaaS.
     */
    public function show(int $id): JsonResponse
    {
        try {
            $seller = $this->sellerService->getSellerById($id);

            return response()->json([
                'data' => new SaasSellerResource($seller),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Crear un nuevo vendedor SaaS.
     */
    public function store(StoreSaasSellerRequest $request): JsonResponse
    {
        $seller = $this->sellerService->createSeller($request->validated());

        return response()->json([
            'message' => 'Vendedor creado exitosamente.',
            'data' => new SaasSellerResource($seller),
        ], 201);
    }

    /**
     * Actualizar un vendedor SaaS existente.
     */
    public function update(UpdateSaasSellerRequest $request, int $id): JsonResponse
    {
        try {
            $seller = $this->sellerService->updateSeller($id, $request->validated());

            return response()->json([
                'message' => 'Vendedor actualizado exitosamente.',
                'data' => new SaasSellerResource($seller),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Eliminar lógicamente un vendedor SaaS.
     */
    public function destroy(int $id): JsonResponse
    {
        try {
            $this->sellerService->deleteSeller($id);

            return response()->json([
                'message' => 'Vendedor eliminado exitosamente.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Cartera paginada de tenants asignados a un vendedor.
     */
    public function portfolio(Request $request, int $id): JsonResponse
    {
        try {
            $perPage = (int) $request->input('per_page', 25);
            $paginator = $this->sellerService->getSellerPortfolio($id, $perPage);

            return TenantResource::collection($paginator)->response();
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Asignar o reasignar un tenant a un vendedor dejando bitácora auditable.
     */
    public function assignTenant(AssignTenantSellerRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $user = $request->user();
            $assignment = $this->sellerService->assignTenantToSeller(
                (string) $validated['tenant_id'],
                isset($validated['seller_id']) ? (int) $validated['seller_id'] : null,
                $validated['reason'] ?? null,
                $user?->id ? (int) $user->id : null,
                $user?->username ?? $user?->name ?? $user?->email
            );

            return response()->json([
                'message' => 'Cartera del cliente actualizada exitosamente.',
                'data' => new SaasSellerAssignmentResource($assignment),
            ], 201);
        } catch (DomainException | InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Historial paginado de asignaciones y reasignaciones de cartera.
     */
    public function assignmentHistory(Request $request): JsonResponse
    {
        $filters = [
            'tenant_id' => $request->input('tenant_id'),
            'seller_id' => $request->input('seller_id'),
        ];
        $perPage = (int) $request->input('per_page', 25);

        $paginator = $this->sellerService->getAssignmentHistory($filters, $perPage);

        return SaasSellerAssignmentResource::collection($paginator)->response();
    }
}
