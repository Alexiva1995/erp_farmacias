<?php

declare(strict_types=1);

namespace App\Services\Growth;

use App\Contracts\Repositories\SaasVisitRouteRepositoryInterface;
use App\Enums\SaasLeadChannelEnum;
use App\Enums\SaasLeadStatusEnum;
use App\Enums\SaasVisitRouteStatusEnum;
use App\Enums\SaasVisitRouteStopStatusEnum;
use App\Models\SaasLead;
use App\Models\SaasSellerRouteLog;
use App\Models\SaasSellerRouteVisit;
use App\Models\SaasVisitRoute;
use App\Models\SaasVisitRouteStop;
use App\Services\Tenancy\SaasLeadService;
use App\Services\Tenancy\SaasProspectProtectionService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SaasVisitRouteService
{
    public function __construct(
        protected SaasVisitRouteRepositoryInterface $routeRepository,
        protected GoogleMapsRoutingService $routingService,
        protected SaasLeadService $leadService,
        protected SaasProspectProtectionService $protectionService,
    ) {}

    /**
     * Lista rutas planificadas paginadas.
     *
     * @param array<string, mixed> $filters
     */
    public function list(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        return $this->routeRepository->paginate($filters, $perPage);
    }

    /**
     * Obtiene el detalle completo de una ruta planificada.
     */
    public function show(int $id): SaasVisitRoute
    {
        return $this->routeRepository->findWithRelationsOrFail($id);
    }

    /**
     * Crea una nueva ruta planificada junto con sus paradas iniciales.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data, ?int $createdBy = null): SaasVisitRoute
    {
        return DB::transaction(function () use ($data, $createdBy): SaasVisitRoute {
            $stops = is_array($data['stops'] ?? null) ? $data['stops'] : [];
            unset($data['stops']);

            $data['status'] = $data['status'] ?? SaasVisitRouteStatusEnum::DRAFT->value;
            // En subdominio maestro el usuario autenticado vive en BD tenant; evitar violación de FK contra users central
            $centralConn = config('tenancy.database.central_connection', 'mysql');
            $data['created_by'] = ($createdBy !== null && DB::connection($centralConn)->table('users')->where('id', $createdBy)->exists())
                ? $createdBy
                : null;

            $route = $this->routeRepository->createRoute($data);

            if ($stops !== []) {
                $this->routeRepository->syncStops($route, $stops);
                $this->refreshShareUrlIfPossible($route);
            }

            return $this->routeRepository->findWithRelationsOrFail($route->id);
        });
    }

    /**
     * Actualiza una ruta planificada y sincroniza sus paradas si se envían.
     *
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): SaasVisitRoute
    {
        return DB::transaction(function () use ($id, $data): SaasVisitRoute {
            $route = $this->routeRepository->findWithRelationsOrFail($id);
            $hasStops = array_key_exists('stops', $data);
            $stops = $hasStops && is_array($data['stops']) ? $data['stops'] : [];
            unset($data['stops']);

            $route = $this->routeRepository->updateRoute($route, $data);

            if ($hasStops) {
                $this->routeRepository->syncStops($route, $stops);
            }

            $this->refreshShareUrlIfPossible($route);

            return $this->routeRepository->findWithRelationsOrFail($route->id);
        });
    }

    /**
     * Elimina una ruta planificada.
     */
    public function delete(int $id): void
    {
        $route = $this->routeRepository->findWithRelationsOrFail($id);
        $this->routeRepository->deleteRoute($route);
    }

    /**
     * Convierte un lugar encontrado en Google Maps en un registro de saas_leads
     * respetando deduplicación por google_place_id y protección comercial de 60 días.
     *
     * @param array<string, mixed> $placeData
     * @return array{blocked: bool, duplicate: bool, message: string, lead: ?SaasLead, protected_lead: ?array<string, mixed>}
     */
    public function importPlaceAsLead(array $placeData, ?int $sellerId = null): array
    {
        $placeId = trim((string) ($placeData['google_place_id'] ?? ''));
        $name = trim((string) ($placeData['name'] ?? ''));
        $phone = isset($placeData['phone']) ? trim((string) $placeData['phone']) : null;

        // 1. Verificar duplicado exacto por google_place_id
        if ($placeId !== '') {
            $existingByPlace = SaasLead::query()
                ->with('seller:id,name,code')
                ->where('google_place_id', $placeId)
                ->first();

            if ($existingByPlace !== null) {
                return [
                    'blocked' => false,
                    'duplicate' => true,
                    'message' => "Este lugar ya está registrado como lead (#{$existingByPlace->id}).",
                    'lead' => $existingByPlace,
                    'protected_lead' => null,
                ];
            }
        }

        // 2. Verificar protección comercial de 60 días por nombre o teléfono
        $protection = $this->protectionService->checkActiveProtection($name, $phone);
        if ($protection['blocked']) {
            return [
                'blocked' => true,
                'duplicate' => false,
                'message' => $protection['message'] ?? 'Prospecto protegido por otra vendedora.',
                'lead' => null,
                'protected_lead' => $protection['lead'],
            ];
        }

        // 3. Crear el lead reutilizando SaasLeadService
        $payload = [
            'pharmacy_name' => $name,
            'vertical' => $placeData['vertical'] ?? 'pharmacy',
            'address' => $placeData['address'] ?? null,
            'city' => $placeData['city'] ?? null,
            'phone' => $phone,
            'google_place_id' => $placeId !== '' ? $placeId : null,
            'latitude' => isset($placeData['latitude']) ? (float) $placeData['latitude'] : null,
            'longitude' => isset($placeData['longitude']) ? (float) $placeData['longitude'] : null,
            'google_maps_url' => $placeData['google_maps_url'] ?? null,
            'channel' => SaasLeadChannelEnum::VISIT->value,
            'status' => SaasLeadStatusEnum::SIN_CONTACTAR->value,
            'seller_id' => $sellerId,
            'source' => 'google_maps',
            'notes' => $placeData['notes'] ?? null,
        ];

        $payload = $this->protectionService->applyProtectionIfSellerAssigned($payload);

        $lead = $this->leadService->create($payload);

        // Asegurar persistencia de campos de geolocalización y fuente en caso de normalización previa
        $lead->fill([
            'google_place_id' => $payload['google_place_id'],
            'latitude' => $payload['latitude'],
            'longitude' => $payload['longitude'],
            'google_maps_url' => $payload['google_maps_url'],
            'source' => 'google_maps',
            'protected_until' => $payload['protected_until'] ?? $lead->protected_until,
        ]);
        $lead->save();

        return [
            'blocked' => false,
            'duplicate' => false,
            'message' => 'Lugar importado como potencial cliente.',
            'lead' => $lead->load('seller:id,name,code'),
            'protected_lead' => null,
        ];
    }

    /**
     * Optimiza el orden de las paradas de una ruta guardada usando Google Routes API
     * y persiste el nuevo stop_order, distancia, duración, polilínea y URL nativa.
     *
     * @param array{lat?: float, lng?: float, address?: string}|null $originOverride
     */
    public function optimizeSavedRoute(int $routeId, ?array $originOverride = null): SaasVisitRoute
    {
        $route = $this->routeRepository->findWithRelationsOrFail($routeId);
        $stops = $route->stops->values()->all();

        if ($stops === []) {
            throw new RuntimeException('La ruta no tiene paradas para optimizar.');
        }

        // Resolver punto de origen: override > guardado en ruta > primera parada
        if (isset($originOverride['lat'], $originOverride['lng'])) {
            $origin = [
                'lat' => (float) $originOverride['lat'],
                'lng' => (float) $originOverride['lng'],
            ];
            $route->origin_lat = $origin['lat'];
            $route->origin_lng = $origin['lng'];
            if (!empty($originOverride['address'])) {
                $route->origin_address = (string) $originOverride['address'];
            }
        } elseif ($route->origin_lat !== null && $route->origin_lng !== null) {
            $origin = [
                'lat' => (float) $route->origin_lat,
                'lng' => (float) $route->origin_lng,
            ];
        } else {
            $origin = [
                'lat' => (float) $stops[0]->latitude,
                'lng' => (float) $stops[0]->longitude,
            ];
        }

        $stopsArray = array_map(static fn (SaasVisitRouteStop $stop): array => [
            'id' => $stop->id,
            'latitude' => (float) $stop->latitude,
            'longitude' => (float) $stop->longitude,
        ], $stops);

        $result = $this->routingService->optimizeRoute($origin, $stopsArray);

        DB::transaction(function () use ($route, $stops, $result): void {
            foreach ($result['ordered_indices'] as $newOrder => $originalIndex) {
                $stopModel = $stops[$originalIndex] ?? null;
                if ($stopModel !== null) {
                    $stopModel->stop_order = $newOrder + 1;
                    $stopModel->save();
                }
            }

            $route->total_distance_meters = $result['total_distance_meters'];
            $route->total_duration_seconds = $result['total_duration_seconds'];
            $route->encoded_polyline = $result['encoded_polyline'];
            $route->google_maps_share_url = $result['google_maps_share_url'];
            $route->save();
        });

        return $this->routeRepository->findWithRelationsOrFail($route->id);
    }

    /**
     * Marca una parada como visitada y, si la ruta pertenece a una vendedora,
     * crea/actualiza la jornada en saas_seller_route_logs y la evidencia en saas_seller_route_visits
     * para que cuente automáticamente en la meta diaria de viáticos (>= 5 visitas).
     *
     * @param array<string, mixed> $data
     */
    public function checkInStop(int $routeId, int $stopId, array $data = []): SaasVisitRoute
    {
        DB::transaction(function () use ($routeId, $stopId, $data): void {
            $route = $this->routeRepository->findWithRelationsOrFail($routeId);
            $stop = $this->routeRepository->findStopOrFail($routeId, $stopId);

            $visitedAt = !empty($data['visited_at']) ? $data['visited_at'] : now();

            $stop->status = SaasVisitRouteStopStatusEnum::VISITED->value;
            $stop->visited_at = $visitedAt;
            if (array_key_exists('notes', $data) && $data['notes'] !== null) {
                $stop->notes = (string) $data['notes'];
            }

            // Enlazar automáticamente con evidencia de viáticos si la ruta tiene vendedora asignada
            if ($route->seller_id !== null && $stop->seller_route_visit_id === null) {
                $routeDate = $route->planned_date?->toDateString() ?? now()->toDateString();

                $routeLog = SaasSellerRouteLog::query()->firstOrCreate(
                    [
                        'seller_id' => $route->seller_id,
                        'route_date' => $routeDate,
                    ],
                    [
                        'zone' => $route->city,
                        'visits_count' => 0,
                        'status' => 'pending',
                        'notes' => "Jornada generada desde ruta #{$route->id}: {$route->name}",
                    ]
                );

                $visit = SaasSellerRouteVisit::query()->create([
                    'route_log_id' => $routeLog->id,
                    'lead_id' => $stop->lead_id,
                    'pharmacy_name' => $stop->place_name,
                    'visited_at' => $visitedAt,
                    'photo_path' => $data['photo_path'] ?? null,
                    'notes' => $data['notes'] ?? $stop->notes,
                ]);

                $stop->seller_route_visit_id = $visit->id;

                // Recalcular contador real de visitas en la jornada
                $routeLog->visits_count = $routeLog->visits()->count();
                $routeLog->save();
            }

            $stop->save();

            // Si la parada tiene lead vinculado y estaba sin contactar, pasarlo a Visitado
            if ($stop->lead_id !== null) {
                $lead = SaasLead::query()->find($stop->lead_id);
                if ($lead !== null) {
                    $currentStatus = $lead->status instanceof SaasLeadStatusEnum
                        ? $lead->status->value
                        : (string) $lead->status;

                    if ($currentStatus === SaasLeadStatusEnum::SIN_CONTACTAR->value) {
                        $lead->status = SaasLeadStatusEnum::VISITADO->value;
                    }
                    $lead->last_contact_at = $visitedAt;
                    $lead->save();
                }
            }

            // Actualizar estado general de la ruta según progreso de paradas
            $pendingCount = $route->stops()->where('status', SaasVisitRouteStopStatusEnum::PENDING->value)->count();
            $visitedCount = $route->stops()->where('status', SaasVisitRouteStopStatusEnum::VISITED->value)->count();

            if ($pendingCount === 0 && $visitedCount > 0) {
                $route->status = SaasVisitRouteStatusEnum::COMPLETED->value;
            } elseif ($visitedCount > 0 && $route->status === SaasVisitRouteStatusEnum::DRAFT) {
                $route->status = SaasVisitRouteStatusEnum::IN_PROGRESS->value;
            }
            $route->save();
        });

        return $this->routeRepository->findWithRelationsOrFail($routeId);
    }

    /**
     * Genera la URL de Google Maps si la ruta tiene paradas válidas y aún no tiene enlace o cambió el orden.
     */
    protected function refreshShareUrlIfPossible(SaasVisitRoute $route): void
    {
        $stops = $route->stops()->orderBy('stop_order')->get();
        if ($stops->isEmpty()) {
            return;
        }

        $origin = ($route->origin_lat !== null && $route->origin_lng !== null)
            ? ['lat' => (float) $route->origin_lat, 'lng' => (float) $route->origin_lng]
            : ['lat' => (float) $stops->first()->latitude, 'lng' => (float) $stops->first()->longitude];

        $stopsData = $stops->map(static fn (SaasVisitRouteStop $stop): array => [
            'latitude' => (float) $stop->latitude,
            'longitude' => (float) $stop->longitude,
        ])->all();

        $route->google_maps_share_url = $this->routingService->buildShareUrl($origin, $stopsData);
        $route->save();
    }
}
