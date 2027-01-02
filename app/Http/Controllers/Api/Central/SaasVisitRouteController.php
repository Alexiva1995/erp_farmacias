<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Central;

use App\Http\Controllers\Controller;
use App\Http\Requests\Central\CheckInVisitRouteStopRequest;
use App\Http\Requests\Central\ImportGoogleMapsPlaceLeadRequest;
use App\Http\Requests\Central\OptimizeSaasVisitRouteRequest;
use App\Http\Requests\Central\SearchGoogleMapsPlacesRequest;
use App\Http\Requests\Central\StoreSaasVisitRouteRequest;
use App\Http\Requests\Central\UpdateLeadLocationRequest;
use App\Http\Requests\Central\UpdateSaasVisitRouteRequest;
use App\Http\Resources\Central\SaasLeadPinResource;
use App\Http\Resources\Central\SaasVisitRouteResource;
use App\Models\SaasLead;
use App\Services\Growth\GoogleMapsLocationAuditService;
use App\Services\Growth\GoogleMapsPlacesService;
use App\Services\Growth\SaasVisitRouteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class SaasVisitRouteController extends Controller
{
    public function __construct(
        protected GoogleMapsPlacesService $placesService,
        protected SaasVisitRouteService $routeService,
        protected GoogleMapsLocationAuditService $auditService,
    ) {}

    /**
     * Busca negocios por ciudad y rubro en Google Places API (New).
     */
    public function searchPlaces(SearchGoogleMapsPlacesRequest $request): JsonResponse
    {
        $validated = $request->validated();

        try {
            $result = $this->placesService->searchPlacesByCity(
                (string) $validated['city'],
                (string) ($validated['query'] ?? 'farmacia'),
                $validated['page_token'] ?? null
            );

            return response()->json([
                'data' => $result,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Autocompleta nombres de ciudades mediante Google Places API (New).
     */
    public function autocompleteCities(Request $request): JsonResponse
    {
        $input = trim((string) $request->query('input', ''));
        if (mb_strlen($input) < 2) {
            return response()->json(['data' => []]);
        }

        try {
            $suggestions = $this->placesService->autocompleteCities($input);

            return response()->json(['data' => $suggestions]);
        } catch (RuntimeException) {
            return response()->json(['data' => []]);
        }
    }

    /**
     * Lista leads existentes de saas_leads (geolocalizados o pendientes de ubicar) para el mapa.
     */
    public function leadsPins(Request $request): JsonResponse
    {
        $city = trim((string) $request->query('city', ''));
        $status = trim((string) $request->query('status', ''));
        $sellerId = $request->query('seller_id');
        $onlyGeolocated = filter_var($request->query('only_geolocated', false), FILTER_VALIDATE_BOOLEAN);
        $search = trim((string) $request->query('search', ''));
        $perPage = max(1, min(200, (int) $request->query('per_page', 100)));

        $paginator = SaasLead::query()
            ->with('seller:id,name,code')
            ->select([
                'id',
                'pharmacy_name',
                'city',
                'address',
                'phone',
                'whatsapp',
                'google_place_id',
                'google_maps_url',
                'latitude',
                'longitude',
                'status',
                'seller_id',
                'protected_until',
            ])
            ->when($onlyGeolocated, static function ($q): void {
                $q->whereNotNull('latitude')->whereNotNull('longitude');
            })
            ->when($city !== '', static function ($q) use ($city): void {
                // Tomar el nombre principal de la ciudad antes de la coma (ej. "San Cristóbal, Táchira, Venezuela" → "San Cristóbal")
                $cityToken = trim(explode(',', $city)[0] ?? $city);
                $q->where('city', 'like', "%{$cityToken}%");
            })
            ->when($status !== '' && $status !== 'all', static function ($q) use ($status): void {
                $q->where('status', $status);
            })
            ->when($sellerId !== null && $sellerId !== '' && $sellerId !== 'all', static function ($q) use ($sellerId): void {
                $q->where('seller_id', (int) $sellerId);
            })
            ->when($search !== '', static function ($q) use ($search): void {
                $q->where(static function ($sq) use ($search): void {
                    $sq->where('pharmacy_name', 'like', "%{$search}%")
                        ->orWhere('address', 'like', "%{$search}%")
                        ->orWhere('city', 'like', "%{$search}%");
                });
            })
            ->orderByRaw('CASE WHEN latitude IS NOT NULL AND longitude IS NOT NULL THEN 0 ELSE 1 END')
            ->orderByDesc('updated_at')
            ->paginate($perPage);

        return response()->json([
            'data' => SaasLeadPinResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Geocodifica un lead existente usando Google Places API y guarda sus coordenadas.
     */
    public function geocodeLead(int $id): JsonResponse
    {
        $lead = SaasLead::query()->findOrFail($id);

        try {
            $updated = $this->placesService->geocodeLead($lead);

            return response()->json([
                'message' => 'Lead ubicado en el mapa correctamente.',
                'data' => new SaasLeadPinResource($updated),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Corrige manualmente la ubicación de un lead (URL, dirección o coordenadas)
     * y sincroniza sus paradas pendientes en rutas guardadas.
     */
    public function updateLeadLocation(UpdateLeadLocationRequest $request, int $id): JsonResponse
    {
        $lead = SaasLead::query()->findOrFail($id);

        try {
            $result = $this->auditService->updateLeadLocation($lead, $request->validated());

            return response()->json([
                'message' => $result['synced_stops_count'] > 0
                    ? "Ubicación actualizada y sincronizada en {$result['synced_stops_count']} parada(s)."
                    : 'Ubicación del lead actualizada correctamente.',
                'data' => new SaasLeadPinResource($result['lead']),
                'meta' => [
                    'synced_stops_count' => $result['synced_stops_count'],
                    'updated_routes_count' => $result['updated_routes_count'],
                ],
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Audita leads fuera de ciudad, con coordenadas duplicadas o sin ubicar.
     */
    public function auditLocations(Request $request): JsonResponse
    {
        $city = trim((string) $request->query('city', ''));
        $maxDistanceKm = (float) $request->query('max_distance_km', 25.0);

        $audit = $this->auditService->auditLeads($city !== '' ? $city : null, $maxDistanceKm);

        return response()->json([
            'data' => $audit,
        ]);
    }

    /**
     * Importa un lugar de Google Maps hacia saas_leads validando duplicados y protección de 60 días.
     */
    public function importPlaceAsLead(ImportGoogleMapsPlaceLeadRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $sellerId = isset($validated['seller_id']) ? (int) $validated['seller_id'] : null;

        $result = $this->routeService->importPlaceAsLead($validated, $sellerId);

        if ($result['blocked'] || $result['duplicate']) {
            return response()->json([
                'message' => $result['message'],
                'duplicate' => $result['duplicate'],
                'blocked' => $result['blocked'],
                'protected_lead' => $result['protected_lead'],
                'data' => $result['lead'] ? new SaasLeadPinResource($result['lead']) : null,
            ], 409);
        }

        return response()->json([
            'message' => $result['message'],
            'data' => new SaasLeadPinResource($result['lead']),
        ], 201);
    }

    /**
     * Lista las rutas planificadas paginadas.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = (int) $request->query('per_page', 20);
        $paginator = $this->routeService->list($request->only([
            'seller_id',
            'status',
            'city',
            'planned_date',
            'search',
        ]), $perPage);

        return response()->json([
            'data' => SaasVisitRouteResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Crea una nueva ruta planificada.
     */
    public function store(StoreSaasVisitRouteRequest $request): JsonResponse
    {
        $route = $this->routeService->create($request->validated(), $request->user()?->id);

        return response()->json([
            'message' => 'Ruta de visita creada correctamente.',
            'data' => new SaasVisitRouteResource($route),
        ], 201);
    }

    /**
     * Obtiene el detalle de una ruta planificada.
     */
    public function show(int $id): JsonResponse
    {
        $route = $this->routeService->show($id);

        return response()->json([
            'data' => new SaasVisitRouteResource($route),
        ]);
    }

    /**
     * Actualiza una ruta planificada y sus paradas.
     */
    public function update(UpdateSaasVisitRouteRequest $request, int $id): JsonResponse
    {
        $route = $this->routeService->update($id, $request->validated());

        return response()->json([
            'message' => 'Ruta de visita actualizada.',
            'data' => new SaasVisitRouteResource($route),
        ]);
    }

    /**
     * Elimina una ruta planificada.
     */
    public function destroy(int $id): JsonResponse
    {
        $this->routeService->delete($id);

        return response()->json([
            'message' => 'Ruta de visita eliminada.',
        ]);
    }

    /**
     * Optimiza el orden de paradas de la ruta mediante Google Routes API.
     */
    public function optimize(OptimizeSaasVisitRouteRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();
        $originOverride = null;

        if (isset($validated['origin_lat'], $validated['origin_lng'])) {
            $originOverride = [
                'lat' => (float) $validated['origin_lat'],
                'lng' => (float) $validated['origin_lng'],
                'address' => $validated['origin_address'] ?? null,
            ];
        }

        try {
            $route = $this->routeService->optimizeSavedRoute($id, $originOverride);

            return response()->json([
                'message' => 'Ruta optimizada correctamente.',
                'data' => new SaasVisitRouteResource($route),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Registra el check-in de una parada y la enlaza con la evidencia de viáticos si aplica.
     */
    public function checkIn(CheckInVisitRouteStopRequest $request, int $id, int $stopId): JsonResponse
    {
        $route = $this->routeService->checkInStop($id, $stopId, $request->validated());

        return response()->json([
            'message' => 'Visita registrada correctamente.',
            'data' => new SaasVisitRouteResource($route),
        ]);
    }
}
