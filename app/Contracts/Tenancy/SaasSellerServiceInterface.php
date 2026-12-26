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
     * Obtener el vendedor vinculado al usuario de acceso autenticado.
     */
    public function findSellerByUserId(int $userId): ?SaasSeller;

    /**
     * Crear un vendedor en el catálogo central (y opcionalmente su usuario de acceso).
     *
     * @param array<string, mixed> $data
     */
    public function createSeller(array $data): SaasSeller;

    /**
     * Actualizar los datos de un vendedor (y opcionalmente sincronizar su usuario de acceso).
     *
     * @param array<string, mixed> $data
     */
    public function updateSeller(int $id, array $data): SaasSeller;

    /**
     * Restablecer la contraseña del usuario de acceso vinculado a un vendedor.
     *
     * @return array{user_id: int, username: string, email: string|null, generated_password: string|null}
     */
    public function resetSellerAccessPassword(int $id, ?string $newPassword = null, bool $autoGenerate = true): array;

    /**
     * Listar usuarios disponibles en contexto Maestro para vincular como vendedores.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAvailableAccessUsers(?int $includeUserId = null): array;

    /**
     * Obtener métricas de cartera y estimación de compensación comercial de un vendedor.
     *
     * @return array<string, mixed>
     */
    public function getSellerCompensationSummary(int $sellerId, ?string $period = null, int $validatedRouteDays = 0): array;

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
