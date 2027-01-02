<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\SaasVisitRoute;
use App\Models\SaasVisitRouteStop;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface SaasVisitRouteRepositoryInterface
{
    /**
     * Pagina las rutas planificadas con filtros opcionales.
     *
     * @param array<string, mixed> $filters
     */
    public function paginate(array $filters, int $perPage = 20): LengthAwarePaginator;

    /**
     * Obtiene una ruta con sus relaciones principales o lanza excepción.
     */
    public function findWithRelationsOrFail(int $id): SaasVisitRoute;

    /**
     * Crea una ruta planificada.
     *
     * @param array<string, mixed> $attributes
     */
    public function createRoute(array $attributes): SaasVisitRoute;

    /**
     * Actualiza una ruta planificada existente.
     *
     * @param array<string, mixed> $attributes
     */
    public function updateRoute(SaasVisitRoute $route, array $attributes): SaasVisitRoute;

    /**
     * Elimina una ruta planificada (sus paradas se eliminan en cascada).
     */
    public function deleteRoute(SaasVisitRoute $route): void;

    /**
     * Reemplaza todas las paradas de una ruta respetando el orden recibido.
     *
     * @param array<int, array<string, mixed>> $stops
     */
    public function syncStops(SaasVisitRoute $route, array $stops): void;

    /**
     * Busca una parada específica dentro de una ruta o lanza excepción.
     */
    public function findStopOrFail(int $routeId, int $stopId): SaasVisitRouteStop;
}
