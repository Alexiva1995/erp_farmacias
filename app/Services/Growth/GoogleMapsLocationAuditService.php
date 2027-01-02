<?php

declare(strict_types=1);

namespace App\Services\Growth;

use App\Enums\SaasVisitRouteStopStatusEnum;
use App\Models\SaasLead;
use App\Models\SaasVisitRoute;
use App\Models\SaasVisitRouteStop;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleMapsLocationAuditService
{
    public function __construct(
        protected GoogleMapsPlacesService $placesService,
        protected GoogleMapsRoutingService $routingService,
    ) {}

    /**
     * Audita la calidad de geolocalización de saas_leads (fuera de ciudad, puntos duplicados y sin coordenadas).
     *
     * @return array<string, mixed>
     */
    public function auditLeads(?string $city = null, float $maxDistanceKm = 25.0): array
    {
        $cleanCity = trim((string) ($city ?? ''));
        $cityToken = trim(explode(',', $cleanCity)[0] ?? $cleanCity);
        $safeMaxKm = max(2.0, min(200.0, $maxDistanceKm));

        $leads = SaasLead::query()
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
            ->when($cityToken !== '', static function ($q) use ($cityToken): void {
                $q->where('city', 'like', "%{$cityToken}%");
            })
            ->get();

        $geolocated = $leads->filter(
            static fn (SaasLead $l): bool => $l->latitude !== null && $l->longitude !== null
        )->values();

        $missing = $leads->filter(
            static fn (SaasLead $l): bool => $l->latitude === null || $l->longitude === null
        )->values();

        // Calcular mediana de coordenadas (inmune a outliers extremos como otro país)
        $medianLat = null;
        $medianLng = null;
        if ($geolocated->count() >= 3) {
            $lats = $geolocated->pluck('latitude')->map(static fn ($v): float => (float) $v)->sort()->values()->all();
            $lngs = $geolocated->pluck('longitude')->map(static fn ($v): float => (float) $v)->sort()->values()->all();
            $mid = intdiv(count($lats), 2);
            $medianLat = count($lats) % 2 === 0 ? ($lats[$mid - 1] + $lats[$mid]) / 2 : $lats[$mid];
            $medianLng = count($lngs) % 2 === 0 ? ($lngs[$mid - 1] + $lngs[$mid]) / 2 : $lngs[$mid];
        }

        $outOfCity = [];
        $coordBuckets = [];

        foreach ($geolocated as $lead) {
            $lat = (float) $lead->latitude;
            $lng = (float) $lead->longitude;
            $distanceKm = null;

            if ($medianLat !== null && $medianLng !== null) {
                $distanceKm = round($this->haversineKm($medianLat, $medianLng, $lat, $lng), 2);
            }

            $isForeignText = $this->looksForeignAddress((string) ($lead->address ?? ''), $cityToken);
            if ($isForeignText || ($distanceKm !== null && $distanceKm > $safeMaxKm)) {
                $outOfCity[] = $this->formatAuditLead($lead, $distanceKm, $isForeignText ? 'País o ciudad no coincide' : "A {$distanceKm} km del centro");
            }

            // Agrupar coordenadas prácticamente idénticas (~11m de tolerancia)
            $bucketKey = sprintf('%.4f,%.4f', $lat, $lng);
            $coordBuckets[$bucketKey][] = $lead;
        }

        $duplicateCoords = [];
        foreach ($coordBuckets as $key => $group) {
            if (count($group) < 2) {
                continue;
            }
            [$bLat, $bLng] = array_map('floatval', explode(',', $key));
            foreach ($group as $lead) {
                $duplicateCoords[] = $this->formatAuditLead(
                    $lead,
                    ($medianLat !== null && $medianLng !== null) ? round($this->haversineKm($medianLat, $medianLng, $bLat, $bLng), 2) : null,
                    'Comparte punto con ' . (count($group) - 1) . ' ' . (count($group) - 1 === 1 ? 'farmacia' : 'farmacias'),
                    $key
                );
            }
        }

        $missingList = $missing->map(
            fn (SaasLead $lead): array => $this->formatAuditLead($lead, null, 'Sin coordenadas')
        )->values()->all();

        usort($outOfCity, static fn (array $a, array $b): int => ($b['distance_km'] ?? 0) <=> ($a['distance_km'] ?? 0));
        usort($duplicateCoords, static fn (array $a, array $b): int => strcmp((string) $a['coord_group'], (string) $b['coord_group']));

        return [
            'city' => $cityToken !== '' ? $cityToken : null,
            'max_distance_km' => $safeMaxKm,
            'median_center' => ($medianLat !== null && $medianLng !== null)
                ? ['lat' => round($medianLat, 6), 'lng' => round($medianLng, 6)]
                : null,
            'counts' => [
                'total' => $leads->count(),
                'geolocated' => $geolocated->count(),
                'out_of_city' => count($outOfCity),
                'duplicate_coords' => count($duplicateCoords),
                'missing_coords' => count($missingList),
                'total_alerts' => count($outOfCity) + count($duplicateCoords),
            ],
            'out_of_city' => array_values($outOfCity),
            'duplicate_coords' => array_values($duplicateCoords),
            'missing_coords' => $missingList,
        ];
    }

    /**
     * Corrige la ubicación de un lead (por URL de Google Maps, dirección o coordenadas directas)
     * y sincroniza todas sus paradas pendientes en rutas guardadas.
     *
     * @param array<string, mixed> $data
     * @return array{lead: SaasLead, synced_stops_count: int, updated_routes_count: int}
     */
    public function updateLeadLocation(SaasLead $lead, array $data): array
    {
        $mode = (string) ($data['mode'] ?? 'coords');

        if ($mode === 'url') {
            $url = trim((string) ($data['google_maps_url'] ?? ''));
            $coords = $this->extractCoordinatesFromGoogleMapsUrl($url);

            if ($coords === null) {
                throw new RuntimeException('No se pudieron extraer coordenadas del enlace de Google Maps. Pega un enlace con ubicación (@lat,lng) o usa el modo Coordenadas.');
            }

            $lead->latitude = $coords['lat'];
            $lead->longitude = $coords['lng'];
            $lead->google_maps_url = $url;
            if (!empty($data['address'])) {
                $lead->address = trim((string) $data['address']);
            }
            $lead->save();
        } elseif ($mode === 'address') {
            if (!empty($data['address'])) {
                $lead->address = trim((string) $data['address']);
            }
            if (!empty($data['city'])) {
                $lead->city = trim((string) $data['city']);
            }
            $lead->save();

            // Re-geocodificar usando la nueva dirección
            $lead = $this->placesService->geocodeLead($lead);
        } else {
            $lead->latitude = (float) $data['latitude'];
            $lead->longitude = (float) $data['longitude'];
            if (array_key_exists('address', $data) && $data['address'] !== null && trim((string) $data['address']) !== '') {
                $lead->address = trim((string) $data['address']);
            }
            if (array_key_exists('google_maps_url', $data) && $data['google_maps_url'] !== null && trim((string) $data['google_maps_url']) !== '') {
                $lead->google_maps_url = trim((string) $data['google_maps_url']);
            } else {
                $lead->google_maps_url = sprintf('https://www.google.com/maps/search/?api=1&query=%.7f,%.7f', $lead->latitude, $lead->longitude);
            }
            $lead->save();
        }

        // Sincronizar paradas pendientes vinculadas a este lead y regenerar URLs de rutas afectadas
        $syncedStops = 0;
        $updatedRouteIds = [];

        DB::transaction(function () use ($lead, &$syncedStops, &$updatedRouteIds): void {
            $stops = SaasVisitRouteStop::query()
                ->where('lead_id', $lead->id)
                ->where('status', '!=', SaasVisitRouteStopStatusEnum::VISITED->value)
                ->get();

            foreach ($stops as $stop) {
                $stop->latitude = (float) $lead->latitude;
                $stop->longitude = (float) $lead->longitude;
                if ($lead->address !== null && $lead->address !== '') {
                    $stop->address = $lead->address;
                }
                $stop->save();
                $syncedStops++;
                $updatedRouteIds[$stop->visit_route_id] = true;
            }

            foreach (array_keys($updatedRouteIds) as $routeId) {
                $route = SaasVisitRoute::query()->with(['stops' => static fn ($q) => $q->orderBy('stop_order')])->find($routeId);
                if ($route === null || $route->stops->isEmpty()) {
                    continue;
                }

                $origin = ($route->origin_lat !== null && $route->origin_lng !== null)
                    ? ['lat' => (float) $route->origin_lat, 'lng' => (float) $route->origin_lng]
                    : ['lat' => (float) $route->stops->first()->latitude, 'lng' => (float) $route->stops->first()->longitude];

                $stopsData = $route->stops->map(static fn (SaasVisitRouteStop $s): array => [
                    'latitude' => (float) $s->latitude,
                    'longitude' => (float) $s->longitude,
                ])->all();

                $route->google_maps_share_url = $this->routingService->buildShareUrl($origin, $stopsData);
                $route->encoded_polyline = null;
                $route->save();
            }
        });

        return [
            'lead' => $lead->load('seller:id,name,code'),
            'synced_stops_count' => $syncedStops,
            'updated_routes_count' => count($updatedRouteIds),
        ];
    }

    /**
     * Extrae latitud y longitud desde enlaces largos o cortos (maps.app.goo.gl) de Google Maps.
     *
     * @return array{lat: float, lng: float}|null
     */
    public function extractCoordinatesFromGoogleMapsUrl(string $url): ?array
    {
        $parsed = $this->matchCoordinatesInUrl($url);
        if ($parsed !== null) {
            return $parsed;
        }

        // Resolver redirección para enlaces cortos de Google Maps
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $isShortHost = in_array($host, ['maps.app.goo.gl', 'goo.gl'], true);

        if (!$isShortHost) {
            return null;
        }

        try {
            $response = Http::timeout(10)
                ->withOptions(['allow_redirects' => ['max' => 5, 'track_redirects' => true]])
                ->get($url);

            $effectiveUrl = (string) $response->effectiveUri();
            $fromEffective = $this->matchCoordinatesInUrl($effectiveUrl);
            if ($fromEffective !== null) {
                return $fromEffective;
            }

            $history = $response->handlerStats()['url'] ?? null;
            if (is_string($history)) {
                $fromHistory = $this->matchCoordinatesInUrl($history);
                if ($fromHistory !== null) {
                    return $fromHistory;
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Aplica expresiones regulares para los formatos estándar de coordenadas en URLs de Google Maps.
     *
     * @return array{lat: float, lng: float}|null
     */
    protected function matchCoordinatesInUrl(string $url): ?array
    {
        $decoded = urldecode($url);

        $patterns = [
            // Prioridad: pin exacto (!3dLAT!4dLNG)
            '/!3d(-?\d+\.\d+)!4d(-?\d+\.\d+)/',
            // Parámetros de consulta: ?q=LAT,LNG o ll=LAT,LNG o query=LAT,LNG o destination=LAT,LNG
            '/[?&](?:q|ll|query|destination)=(-?\d+\.\d+),\s*(-?\d+\.\d+)/',
            // Vista del mapa: /@LAT,LNG,zoom
            '/@(-?\d+\.\d+),\s*(-?\d+\.\d+)/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $decoded, $matches) === 1) {
                $lat = (float) $matches[1];
                $lng = (float) $matches[2];
                if ($lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180) {
                    return ['lat' => $lat, 'lng' => $lng];
                }
            }
        }

        return null;
    }

    /**
     * Detecta rápidamente direcciones pertenecientes claramente a otro país frecuente en falsos positivos.
     */
    protected function looksForeignAddress(string $address, string $cityToken): bool
    {
        if ($address === '') {
            return false;
        }

        $lower = mb_strtolower($address);
        $foreignMarkers = ['méxico', 'mexico', 'colombia', 'argentina', 'chile', 'perú', 'peru', 'españa', 'spain', 'estados unidos', 'united states', 'brazil', 'brasil', 'ecuador'];

        foreach ($foreignMarkers as $marker) {
            if (str_contains($lower, $marker) && ($cityToken === '' || !str_contains(mb_strtolower($cityToken), $marker))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Calcula la distancia Haversine en kilómetros entre dos coordenadas.
     */
    protected function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadiusKm = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $earthRadiusKm * asin(min(1.0, sqrt($a)));
    }

    /**
     * Formatea un lead para la respuesta de auditoría/supervisión.
     *
     * @return array<string, mixed>
     */
    protected function formatAuditLead(SaasLead $lead, ?float $distanceKm, string $reason, ?string $coordGroup = null): array
    {
        return [
            'id' => $lead->id,
            'pharmacy_name' => $lead->pharmacy_name,
            'city' => $lead->city,
            'address' => $lead->address,
            'phone' => $lead->whatsapp ?: $lead->phone,
            'google_maps_url' => $lead->google_maps_url,
            'latitude' => $lead->latitude !== null ? (float) $lead->latitude : null,
            'longitude' => $lead->longitude !== null ? (float) $lead->longitude : null,
            'status' => $lead->status?->value ?? (string) $lead->status,
            'distance_km' => $distanceKm,
            'reason' => $reason,
            'coord_group' => $coordGroup,
            'seller_name' => $lead->seller?->name,
        ];
    }
}
