<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\SaasSeller;
use App\Models\SaasSellerAssignment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface SaasSellerRepositoryInterface
{
    /**
     * Obtener listado paginado de vendedores con conteo de clientes asignados.
     *
     * @param array<string, mixed> $filters
     */
    public function paginate(array $filters = [], int $perPage = 25): LengthAwarePaginator;

    /**
     * Buscar vendedor por ID con conteo de cartera.
     */
    public function findById(int $id): ?SaasSeller;

    /**
     * Buscar vendedor vinculado a un usuario de acceso específico.
     */
    public function findByUserId(int $userId): ?SaasSeller;

    /**
     * Crear un nuevo vendedor.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): SaasSeller;

    /**
     * Actualizar un vendedor existente.
     *
     * @param array<string, mixed> $data
     */
    public function update(SaasSeller $seller, array $data): SaasSeller;

    /**
     * Eliminar lógicamente un vendedor.
     */
    public function delete(SaasSeller $seller): bool;

    /**
     * Obtener cartera paginada de tenants asignados a un vendedor.
     */
    public function paginatePortfolio(int $sellerId, int $perPage = 25): LengthAwarePaginator;

    /**
     * Registrar un movimiento de asignación/reasignación de cartera.
     *
     * @param array<string, mixed> $data
     */
    public function createAssignment(array $data): SaasSellerAssignment;

    /**
     * Obtener historial paginado de asignaciones/reasignaciones.
     *
     * @param array<string, mixed> $filters
     */
    public function paginateAssignments(array $filters = [], int $perPage = 25): LengthAwarePaginator;
}
