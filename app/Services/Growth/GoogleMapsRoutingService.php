<?php

declare(strict_types=1);

namespace App\Services\Growth;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleMapsRoutingService
{
    public const COMPUTE_ROUTES_URL = 'https://routes.googleapis.com/directions/v2:computeRoutes';
    public const MAX_URL_WAYPOINTS = 9;

    public function __construct(
        protected SaasGoogleMapsIntegrationService $integrationService
    ) {}

    /**
     * Calcula y optimiza el orden de paradas usando Google Routes API (computeRoutes)
     * y construye una URL nativa lista para abrir en Google Maps móvil o escritorio.
     *
     * @param array{lat: float, lng: float} $origin
     * @param array<int, array<string, mixed>> $stops
     * @return array{
     *     ordered_indices: array<int, int>,
     *     total_distance_meters: int,
     *     total_duration_seconds: int,
     *     encoded_polyline: ?string,
     *     google_maps_share_url: string
     * }
     */
    public function optimizeRoute(array $origin, array $stops): array
    {
        if ($stops === []) {
            throw new RuntimeException('Agrega al menos una parada para optimizar la ruta.');
        }

        $stopCount = count($stops);

        // Si solo hay una parada, no hay intermedios que reordenar
        if ($stopCount === 1) {
            $shareUrl = $this->buildShareUrl($origin, $stops);
            $apiKey = $this->tryGetServerApiKey();

            if ($apiKey === null) {
                return [
                    'ordered_indices' => [0],
                    'total_distance_meters' => 0,
                    'total_duration_seconds' => 0,
                    'encoded_polyline' => null,
                    'google_maps_share_url' => $shareUrl,
                ];
            }

            $response = Http::timeout(20)
                ->withHeaders([
                    'X-Goog-Api-Key' => $apiKey,
                    'X-Goog-FieldMask' => 'routes.duration,routes.distanceMeters,routes.polyline.encodedPolyline',
                    'Content-Type' => 'application/json',
                ])
                ->post(self::COMPUTE_ROUTES_URL, [
                    'origin' => $this->toWaypoint($origin['lat'], $origin['lng']),
                    'destination' => $this->toWaypoint((float) $stops[0]['latitude'], (float) $stops[0]['longitude']),
                    'travelMode' => 'DRIVE',
                ]);

            $route = $response->successful() ? ($response->json('routes.0') ?? []) : [];

            return [
                'ordered_indices' => [0],
                'total_distance_meters' => (int) ($route['distanceMeters'] ?? 0),
                'total_duration_seconds' => $this->parseDurationSeconds((string) ($route['duration'] ?? '0s')),
                'encoded_polyline' => data_get($route, 'polyline.encodedPolyline'),
                'google_maps_share_url' => $shareUrl,
            ];
        }

        $apiKey = $this->integrationService->getServerApiKeyOrFail();

        // La última parada actúa como destino fijo y las anteriores se optimizan como intermedias
        $lastIndex = $stopCount - 1;
        $destinationStop = $stops[$lastIndex];
        $intermediateStops = array_slice($stops, 0, $lastIndex);

        $intermediatesPayload = array_map(
            fn (array $stop): array => $this->toWaypoint((float) $stop['latitude'], (float) $stop['longitude']),
            $intermediateStops
        );

        $response = Http::timeout(25)
            ->withHeaders([
                'X-Goog-Api-Key' => $apiKey,
                'X-Goog-FieldMask' => implode(',', [
                    'routes.duration',
                    'routes.distanceMeters',
                    'routes.polyline.encodedPolyline',
                    'routes.optimizedIntermediateWaypointIndex',
                ]),
                'Content-Type' => 'application/json',
            ])
            ->post(self::COMPUTE_ROUTES_URL, [
                'origin' => $this->toWaypoint($origin['lat'], $origin['lng']),
                'destination' => $this->toWaypoint((float) $destinationStop['latitude'], (float) $destinationStop['longitude']),
                'intermediates' => $intermediatesPayload,
                'travelMode' => 'DRIVE',
                'optimizeWaypointOrder' => true,
            ]);

        if (!$response->successful()) {
            $message = (string) ($response->json('error.message') ?: "Error HTTP {$response->status()} al optimizar ruta en Google Routes API.");
            throw new RuntimeException($message);
        }

        $route = $response->json('routes.0');
        if (!is_array($route)) {
            throw new RuntimeException('Google Routes API no devolvió una ruta válida para las paradas indicadas.');
        }

        $optimizedIntermediates = $route['optimizedIntermediateWaypointIndex'] ?? range(0, count($intermediateStops) - 1);
        $orderedIndices = [];
        foreach ($optimizedIntermediates as $idx) {
            $orderedIndices[] = (int) $idx;
        }
        $orderedIndices[] = $lastIndex;

        $orderedStops = array_map(static fn (int $idx): array => $stops[$idx], $orderedIndices);

        return [
            'ordered_indices' => $orderedIndices,
            'total_distance_meters' => (int) ($route['distanceMeters'] ?? 0),
            'total_duration_seconds' => $this->parseDurationSeconds((string) ($route['duration'] ?? '0s')),
            'encoded_polyline' => data_get($route, 'polyline.encodedPolyline'),
            'google_maps_share_url' => $this->buildShareUrl($origin, $orderedStops),
        ];
    }

    /**
     * Construye la URL nativa de navegación en Google Maps respetando el límite de waypoints.
     *
     * @param array{lat: float, lng: float} $origin
     * @param array<int, array<string, mixed>> $orderedStops
     */
    public function buildShareUrl(array $origin, array $orderedStops): string
    {
        if ($orderedStops === []) {
            return '';
        }

        $destination = $orderedStops[count($orderedStops) - 1];
        $waypoints = array_slice($orderedStops, 0, -1);

        // Respetar límite seguro de waypoints en URLs móviles de Google Maps
        if (count($waypoints) > self::MAX_URL_WAYPOINTS) {
            $waypoints = array_slice($waypoints, 0, self::MAX_URL_WAYPOINTS);
        }

        $params = [
            'api' => '1',
            'origin' => sprintf('%.7f,%.7f', $origin['lat'], $origin['lng']),
            'destination' => sprintf('%.7f,%.7f', (float) $destination['latitude'], (float) $destination['longitude']),
            'travelmode' => 'driving',
        ];

        if ($waypoints !== []) {
            $params['waypoints'] = implode('|', array_map(
                static fn (array $wp): string => sprintf('%.7f,%.7f', (float) $wp['latitude'], (float) $wp['longitude']),
                $waypoints
            ));
        }

        return 'https://www.google.com/maps/dir/?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Convierte lat/lng al formato esperado por Google Routes API v2.
     *
     * @return array<string, mixed>
     */
    protected function toWaypoint(float $lat, float $lng): array
    {
        return [
            'location' => [
                'latLng' => [
                    'latitude' => $lat,
                    'longitude' => $lng,
                ],
            ],
        ];
    }

    /**
     * Convierte la duración de Routes API (ej. "1542s") a segundos enteros.
     */
    protected function parseDurationSeconds(string $duration): int
    {
        if (preg_match('/^(\d+(?:\.\d+)?)s$/', trim($duration), $matches) === 1) {
            return (int) round((float) $matches[1]);
        }

        return 0;
    }

    /**
     * Intenta leer la API key sin lanzar excepción (útil para rutas de 1 sola parada).
     */
    protected function tryGetServerApiKey(): ?string
    {
        try {
            return $this->integrationService->getServerApiKeyOrFail();
        } catch (\Throwable) {
            return null;
        }
    }
}
