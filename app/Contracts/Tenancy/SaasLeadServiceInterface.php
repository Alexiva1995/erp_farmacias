<?php

declare(strict_types=1);

namespace App\Contracts\Tenancy;

use App\Models\SaasLead;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface SaasLeadServiceInterface
{
    /**
     * Listar potenciales clientes paginados junto con métricas.
     *
     * @param array<string, mixed> $filters
     * @return array{paginator: LengthAwarePaginator, metrics: array<string, int>}
     */
    public function list(array $filters, int $perPage = 25, string $sortBy = 'created_at', string $sortDir = 'desc'): array;

    /**
     * Obtener registros para exportación a Excel o CSV.
     *
     * @param array<string, mixed> $filters
     */
    public function getExportRows(array $filters): Collection;

    /**
     * Crear un potencial cliente normalizando sus campos.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): SaasLead;

    /**
     * Actualizar un potencial cliente existente.
     *
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): SaasLead;

    /**
     * Actualización rápida de estado, canal o próximo seguimiento desde la tabla.
     *
     * @param array<string, mixed> $data
     */
    public function quickUpdate(int $id, array $data): SaasLead;

    /**
     * Eliminar lógicamente un potencial cliente.
     */
    public function delete(int $id): bool;

    /**
     * Ciudades distintas con conteo para el filtro del Centro de Leads.
     *
     * @param array<int, string> $states
     * @return array<int, array{key: string, city: string, count: int}>
     */
    public function cities(?int $sellerId = null, array $states = []): array;

    /**
     * Estados geográficos distintos con conteo de leads.
     *
     * @return array<int, array{key: string, state: string, count: int}>
     */
    public function states(?int $sellerId = null): array;

    /**
     * Grupos / cadenas distintos con conteo de leads.
     *
     * @return array<int, array{key: string, chain: string, count: int}>
     */
    public function chains(?int $sellerId = null): array;

    /**
     * Registrar una nota de seguimiento en el historial del lead.
     */
    public function addNote(int $id, string $body, string $authorName): SaasLead;

    /**
     * Asignar el estado geográfico de Venezuela a leads existentes según su ciudad.
     *
     * @return array{updated: int, skipped: int, total: int}
     */
    public function syncStatesFromCities(): array;

    /**
     * Importar masivamente potenciales clientes desde un arreglo JSON.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array{created: int, updated: int, skipped: int, total: int, errors: array<int, string>}
     */
    public function importFromJson(
        array $items,
        string $defaultChannel = 'whatsapp',
        string $defaultStatus = 'sin_contactar',
        bool $updateExisting = false
    ): array;
}
