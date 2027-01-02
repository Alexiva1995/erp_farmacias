<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\SaasVisitRouteRepositoryInterface;
use App\Models\SaasVisitRoute;
use App\Models\SaasVisitRouteStop;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class SaasVisitRouteRepository implements SaasVisitRouteRepositoryInterface
{
    /**
     * Pagina rutas planificadas con selects explícitos y conteo de paradas.
     *
     * @param array<string, mixed> $filters
     */
    public function paginate(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $safePerPage = max(1, min(100, $perPage));
        $sellerId = $filters['seller_id'] ?? null;
        $status = trim((string) ($filters['status'] ?? ''));
        $city = trim((string) ($filters['city'] ?? ''));
        $plannedDate = trim((string) ($filters['planned_date'] ?? ''));
        $search = trim((string) ($filters['search'] ?? ''));

        return SaasVisitRoute::query()
            ->select([
                'id',
                'name',
                'planned_date',
                'seller_id',
                'city',
                'status',
                'origin_address',
                'origin_lat',
                'origin_lng',
                'total_distance_meters',
                'total_duration_seconds',
                'encoded_polyline',
                'google_maps_share_url',
                'notes',
                'created_by',
                'created_at',
                'updated_at',
            ])
            ->with([
                'seller:id,name,code',
                'stops' => static function ($query): void {
                    $query->select([
                        'id',
                        'visit_route_id',
                        'lead_id',
                        'google_place_id',
                        'place_name',
                        'address',
                        'phone',
                        'latitude',
                        'longitude',
                        'stop_order',
                        'status',
                        'visited_at',
                        'seller_route_visit_id',
                        'notes',
                    ])->orderBy('stop_order')->orderBy('id');
                },
            ])
            ->withCount([
                'stops',
                'stops as visited_stops_count' => static function ($query): void {
                    $query->where('status', 'visited');
                },
            ])
            ->when($sellerId !== null && $sellerId !== '' && $sellerId !== 'all', static function ($query) use ($sellerId): void {
                if ($sellerId === 'founder' || $sellerId === 'null') {
                    $query->whereNull('seller_id');
                } else {
                    $query->where('seller_id', (int) $sellerId);
                }
            })
            ->when($status !== '' && $status !== 'all', static function ($query) use ($status): void {
                $query->where('status', $status);
            })
            ->when($city !== '', static function ($query) use ($city): void {
                $query->where('city', 'like', "%{$city}%");
            })
            ->when($plannedDate !== '', static function ($query) use ($plannedDate): void {
                $query->whereDate('planned_date', $plannedDate);
            })
            ->when($search !== '', static function ($query) use ($search): void {
                $query->where(static function ($sub) use ($search): void {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('city', 'like', "%{$search}%");
                });
            })
            ->orderByDesc('planned_date')
            ->orderByDesc('id')
            ->paginate($safePerPage);
    }

    /**
     * Obtiene una ruta con vendedora y paradas ordenadas.
     */
    public function findWithRelationsOrFail(int $id): SaasVisitRoute
    {
        return SaasVisitRoute::query()
            ->with([
                'seller:id,name,code',
                'stops' => static function ($query): void {
                    $query->with('lead:id,pharmacy_name,status,seller_id,protected_until')
                        ->orderBy('stop_order')
                        ->orderBy('id');
                },
            ])
            ->withCount([
                'stops',
                'stops as visited_stops_count' => static function ($query): void {
                    $query->where('status', 'visited');
                },
            ])
            ->findOrFail($id);
    }

    /**
     * Crea una nueva ruta planificada.
     *
     * @param array<string, mixed> $attributes
     */
    public function createRoute(array $attributes): SaasVisitRoute
    {
        return SaasVisitRoute::query()->create($attributes);
    }

    /**
     * Actualiza los datos de una ruta planificada.
     *
     * @param array<string, mixed> $attributes
     */
    public function updateRoute(SaasVisitRoute $route, array $attributes): SaasVisitRoute
    {
        $route->fill($attributes);
        $route->save();

        return $route->refresh();
    }

    /**
     * Elimina la ruta planificada.
     */
    public function deleteRoute(SaasVisitRoute $route): void
    {
        $route->delete();
    }

    /**
     * Reemplaza o actualiza las paradas de la ruta preservando IDs existentes cuando llegan.
     *
     * @param array<int, array<string, mixed>> $stops
     */
    public function syncStops(SaasVisitRoute $route, array $stops): void
    {
        $keptIds = [];

        foreach ($stops as $index => $stopData) {
            $stopId = isset($stopData['id']) ? (int) $stopData['id'] : null;
            $payload = [
                'lead_id' => isset($stopData['lead_id']) && $stopData['lead_id'] !== '' ? (int) $stopData['lead_id'] : null,
                'google_place_id' => $stopData['google_place_id'] ?? null,
                'place_name' => (string) ($stopData['place_name'] ?? 'Parada'),
                'address' => $stopData['address'] ?? null,
                'phone' => $stopData['phone'] ?? null,
                'latitude' => (float) $stopData['latitude'],
                'longitude' => (float) $stopData['longitude'],
                'stop_order' => isset($stopData['stop_order']) ? (int) $stopData['stop_order'] : ($index + 1),
                'status' => $stopData['status'] ?? 'pending',
                'notes' => $stopData['notes'] ?? null,
            ];

            if ($stopId) {
                $existing = $route->stops()->where('id', $stopId)->first();
                if ($existing) {
                    $existing->fill($payload);
                    $existing->save();
                    $keptIds[] = $existing->id;
                    continue;
                }
            }

            $created = $route->stops()->create($payload);
            $keptIds[] = $created->id;
        }

        if ($keptIds === []) {
            $route->stops()->delete();
        } else {
            $route->stops()->whereNotIn('id', $keptIds)->delete();
        }
    }

    /**
     * Busca una parada específica dentro de una ruta dada.
     */
    public function findStopOrFail(int $routeId, int $stopId): SaasVisitRouteStop
    {
        return SaasVisitRouteStop::query()
            ->where('visit_route_id', $routeId)
            ->findOrFail($stopId);
    }
}
