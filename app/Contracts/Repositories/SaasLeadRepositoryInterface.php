<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\SaasLead;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface SaasLeadRepositoryInterface
{
    /**
     * Listar potenciales clientes de forma paginada con filtros y ordenamiento.
     *
     * @param array<string, mixed> $filters
     */
    public function paginate(array $filters, int $perPage = 25, string $sortBy = 'created_at', string $sortDir = 'desc'): LengthAwarePaginator;

    /**
     * Obtener potenciales clientes filtrados para exportación.
     *
     * @param array<string, mixed> $filters
     */
    public function getForExport(array $filters): Collection;

    /**
     * Obtener métricas agregadas de potenciales clientes por estado y seguimiento.
     *
     * @return array<string, int>
     */
    public function getMetrics(?int $sellerId = null): array;

    /**
     * Buscar un potencial cliente por ID con sus relaciones mínimas.
     */
    public function findById(int $id): ?SaasLead;

    /**
     * Buscar un potencial cliente por teléfono normalizado.
     */
    public function findByNormalizedPhone(string $phoneNormalized): ?SaasLead;

    /**
     * Crear un nuevo potencial cliente.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): SaasLead;

    /**
     * Actualizar un potencial cliente existente.
     *
     * @param array<string, mixed> $data
     */
    public function update(SaasLead $lead, array $data): SaasLead;

    /**
     * Eliminar lógicamente un potencial cliente.
     */
    public function delete(SaasLead $lead): bool;
}
