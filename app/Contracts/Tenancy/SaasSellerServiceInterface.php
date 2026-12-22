<?php

declare(strict_types=1);

namespace App\Contracts\Tenancy;

use App\Models\SaasSeller;
use App\Models\SaasSellerAssignment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface SaasSellerServiceInterface
{
    /**
     * Listar vendedores paginados.
     *
     * @param array<string, mixed> $filters
     */
    public function getPaginatedSellers(array $filters = [], int $perPage = 25): LengthAwarePaginator;

    /**
     * Obtener un vendedor por ID.
     */
    public function getSellerById(int $id): SaasSeller;

    /**
     * Crear un vendedor en el catálogo central.
     *
     * @param array<string, mixed> $data
     */
    public function createSeller(array $data): SaasSeller;

    /**
     * Actualizar los datos de un vendedor.
     *
     * @param array<string, mixed> $data
     */
    public function updateSeller(int $id, array $data): SaasSeller;

    /**
     * Eliminar lógicamente un vendedor.
     */
    public function deleteSeller(int $id): bool;

    /**
     * Listar los tenants asignados actualmente a un vendedor.
     */
    public function getSellerPortfolio(int $sellerId, int $perPage = 25): LengthAwarePaginator;

    /**
     * Asignar o reasignar un tenant a un vendedor dejando bitácora auditable.
     */
    public function assignTenantToSeller(
        string $tenantId,
        ?int $newSellerId,
        ?string $reason = null,
        ?int $assignedBy = null,
        ?string $assignedByName = null
    ): SaasSellerAssignment;

    /**
     * Listar historial paginado de asignaciones y reasignaciones de cartera.
     *
     * @param array<string, mixed> $filters
     */
    public function getAssignmentHistory(array $filters = [], int $perPage = 25): LengthAwarePaginator;
}
