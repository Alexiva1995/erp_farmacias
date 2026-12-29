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
     * Obtener métricas agregadas por estado respetando los filtros activos (excepto el de estado).
     *
     * @param array<string, mixed> $filters
     * @return array<string, int>
     */
    public function getMetrics(array $filters = []): array;

    /**
     * Ciudades distintas (clave normalizada, nombre y conteo) para el filtro dinámico.
     *
     * @param array<int, string> $states
     */
    public function getCities(?int $sellerId = null, array $states = []): Collection;

    /**
     * Estados geográficos distintos con su conteo de leads.
     */
    public function getStates(?int $sellerId = null): Collection;

    /**
     * Grupos / cadenas distintos con su conteo de leads.
     */
    public function getChains(?int $sellerId = null): Collection;

    /**
     * Buscar un potencial cliente por su identificador externo de importación.
     */
    public function findByExternalId(string $externalId): ?SaasLead;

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
