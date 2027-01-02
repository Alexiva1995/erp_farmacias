<?php

declare(strict_types=1);

namespace App\Services\Growth;

use App\Enums\SaasLeadStatusEnum;
use App\Models\SaasLead;
use App\Services\Tenancy\SaasProspectProtectionService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleMapsPlacesService
{
    public const TEXT_SEARCH_URL = 'https://places.googleapis.com/v1/places:searchText';
    public const AUTOCOMPLETE_URL = 'https://places.googleapis.com/v1/places:autocomplete';
    public const CACHE_TTL_SECONDS = 900; // 15 minutos
    public const AUTOCOMPLETE_CACHE_TTL_SECONDS = 3600; // 1 hora

    public function __construct(
        protected SaasGoogleMapsIntegrationService $integrationService,
        protected SaasProspectProtectionService $protectionService,
    ) {}

    /**
     * Busca negocios por ciudad y rubro en Google Places API (New) con caché de 15 minutos
     * y cruza cada resultado contra saas_leads para detectar duplicados y protecciones.
     *
     * @return array{places: array<int, array<string, mixed>>, next_page_token: ?string, cached: bool, city: string, query: string}
     */
    public function searchPlacesByCity(
        string $city,
        string $query = 'farmacia',
        ?string $pageToken = null
    ): array {
        $cleanCity = trim($city);
        $cleanQuery = trim($query) !== '' ? trim($query) : 'farmacia';
        $cleanToken = $pageToken !== null && trim($pageToken) !== '' ? trim($pageToken) : null;

        if ($cleanCity === '') {
            throw new RuntimeException('Debes indicar una ciudad para buscar en Google Maps.');
        }

        $integration = $this->integrationService->getCentralIntegration();
        $apiKey = $this->integrationService->getServerApiKeyOrFail();
        $country = $integration->default_country ?: 'VE';

        $cacheKey = 'gmaps_places:' . md5(mb_strtolower("{$country}|{$cleanCity}|{$cleanQuery}|" . ($cleanToken ?? '')));
        $wasCached = Cache::has($cacheKey);

        /** @var array{raw_places: array<int, array<string, mixed>>, next_page_token: ?string} $rawPayload */
        $rawPayload = Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($apiKey, $cleanCity, $cleanQuery, $country, $cleanToken): array {
            $body = [
                'textQuery' => "{$cleanQuery} en {$cleanCity}",
                'languageCode' => 'es',
                'regionCode' => $country,
                'pageSize' => 20,
            ];

            if ($cleanToken !== null) {
                $body['pageToken'] = $cleanToken;
            }

            $response = Http::timeout(20)
                ->withHeaders([
                    'X-Goog-Api-Key' => $apiKey,
                    'X-Goog-FieldMask' => implode(',', [
                        'places.id',
                        'places.displayName',
                        'places.formattedAddress',
                        'places.nationalPhoneNumber',
                        'places.internationalPhoneNumber',
                        'places.location',
                        'places.googleMapsUri',
                        'places.rating',
                        'nextPageToken',
                    ]),
                    'Content-Type' => 'application/json',
                ])
                ->post(self::TEXT_SEARCH_URL, $body);

            if (!$response->successful()) {
                $message = (string) ($response->json('error.message') ?: "Error HTTP {$response->status()} al consultar Google Places API.");
                throw new RuntimeException($message);
            }

            $normalized = [];
            foreach ((array) $response->json('places', []) as $place) {
                if (!is_array($place)) {
                    continue;
                }

                $lat = data_get($place, 'location.latitude');
                $lng = data_get($place, 'location.longitude');
                $placeId = (string) ($place['id'] ?? '');

                if ($placeId === '' || $lat === null || $lng === null) {
                    continue;
                }

                $normalized[] = [
                    'google_place_id' => $placeId,
                    'name' => (string) data_get($place, 'displayName.text', 'Sin nombre'),
                    'address' => $place['formattedAddress'] ?? null,
                    'phone' => $place['internationalPhoneNumber'] ?? $place['nationalPhoneNumber'] ?? null,
                    'latitude' => (float) $lat,
                    'longitude' => (float) $lng,
                    'google_maps_url' => $place['googleMapsUri'] ?? null,
                    'rating' => isset($place['rating']) ? (float) $place['rating'] : null,
                ];
            }

            return [
                'raw_places' => $normalized,
                'next_page_token' => $response->json('nextPageToken') ?: null,
            ];
        });

        // Cruzar siempre en tiempo real contra saas_leads (no cachear estado comercial)
        $enrichedPlaces = $this->crossReferenceWithLeads($rawPayload['raw_places'], $cleanCity);

        return [
            'places' => $enrichedPlaces,
            'next_page_token' => $rawPayload['next_page_token'],
            'cached' => $wasCached,
            'city' => $cleanCity,
            'query' => $cleanQuery,
        ];
    }

    /**
     * Sugiere ciudades usando Google Places API (New) Autocomplete con caché de 1 hora.
     *
     * @return array<int, array{place_id: ?string, description: string}>
     */
    public function autocompleteCities(string $input): array
    {
        $cleanInput = trim($input);
        if (mb_strlen($cleanInput) < 2) {
            return [];
        }

        $integration = $this->integrationService->getCentralIntegration();
        $apiKey = $this->integrationService->getServerApiKeyOrFail();
        $country = strtolower($integration->default_country ?: 'VE');

        $cacheKey = 'gmaps_city_ac:' . md5(mb_strtolower("{$country}|{$cleanInput}"));

        return Cache::remember($cacheKey, self::AUTOCOMPLETE_CACHE_TTL_SECONDS, function () use ($apiKey, $cleanInput, $country): array {
            $response = Http::timeout(10)
                ->withHeaders([
                    'X-Goog-Api-Key' => $apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post(self::AUTOCOMPLETE_URL, [
                    'input' => $cleanInput,
                    'languageCode' => 'es',
                    'includedRegionCodes' => [$country],
                    'includedPrimaryTypes' => ['locality', 'administrative_area_level_2', 'sublocality'],
                ]);

            if (!$response->successful()) {
                return [];
            }

            $suggestions = [];
            foreach ((array) $response->json('suggestions', []) as $item) {
                $prediction = $item['placePrediction'] ?? null;
                if (!is_array($prediction)) {
                    continue;
                }

                $text = (string) (data_get($prediction, 'text.text') ?: '');
                if ($text === '') {
                    continue;
                }

                $suggestions[] = [
                    'place_id' => $prediction['placeId'] ?? null,
                    'description' => $text,
                ];
            }

            return $suggestions;
        });
    }

    /**
     * Geocodifica un lead existente usando su nombre, dirección y ciudad,
     * y actualiza sus coordenadas y google_place_id si se encuentra coincidencia.
     */
    public function geocodeLead(SaasLead $lead): SaasLead
    {
        $integration = $this->integrationService->getCentralIntegration();
        $apiKey = $this->integrationService->getServerApiKeyOrFail();
        $country = $integration->default_country ?: 'VE';

        $parts = array_filter([
            trim((string) $lead->pharmacy_name),
            trim((string) ($lead->address ?? '')),
            trim((string) ($lead->city ?? '')),
            $country === 'VE' ? 'Venezuela' : null,
        ], static fn (?string $v): bool => $v !== null && $v !== '');

        if ($parts === []) {
            throw new RuntimeException('El lead no tiene nombre, dirección ni ciudad para geocodificar.');
        }

        $textQuery = implode(', ', $parts);

        $response = Http::timeout(15)
            ->withHeaders([
                'X-Goog-Api-Key' => $apiKey,
                'X-Goog-FieldMask' => 'places.id,places.displayName,places.formattedAddress,places.location,places.googleMapsUri',
                'Content-Type' => 'application/json',
            ])
            ->post(self::TEXT_SEARCH_URL, [
                'textQuery' => $textQuery,
                'languageCode' => 'es',
                'regionCode' => $country,
                'pageSize' => 1,
            ]);

        if (!$response->successful()) {
            $message = (string) ($response->json('error.message') ?: "Error HTTP {$response->status()} al geocodificar lead.");
            throw new RuntimeException($message);
        }

        $match = $response->json('places.0');
        if (!is_array($match) || data_get($match, 'location.latitude') === null) {
            throw new RuntimeException('Google Maps no encontró coordenadas para este prospecto.');
        }

        $lead->google_place_id = $lead->google_place_id ?: ($match['id'] ?? null);
        $lead->latitude = (float) data_get($match, 'location.latitude');
        $lead->longitude = (float) data_get($match, 'location.longitude');
        $lead->address = $lead->address ?: ($match['formattedAddress'] ?? null);
        $lead->google_maps_url = $lead->google_maps_url ?: ($match['googleMapsUri'] ?? null);
        $lead->save();

        return $lead->load('seller:id,name,code');
    }

    /**
     * Cruza una lista de lugares normalizados contra saas_leads existentes en una sola consulta eficiente.
     *
     * @param array<int, array<string, mixed>> $places
     * @return array<int, array<string, mixed>>
     */
    protected function crossReferenceWithLeads(array $places, string $city): array
    {
        if ($places === []) {
            return [];
        }

        $placeIds = array_values(array_filter(array_column($places, 'google_place_id')));
        $phones = [];
        foreach ($places as $place) {
            $norm = $this->protectionService->normalizePhone($place['phone'] ?? null);
            if ($norm !== null) {
                $phones[] = $norm;
            }
        }

        $cityToken = mb_strtolower(trim(explode(',', $city)[0] ?? $city));

        $leads = SaasLead::query()
            ->with('seller:id,name,code')
            ->select([
                'id',
                'pharmacy_name',
                'city',
                'phone',
                'phone_normalized',
                'whatsapp',
                'google_place_id',
                'status',
                'seller_id',
                'protected_until',
            ])
            ->where(static function ($query) use ($placeIds, $phones, $cityToken): void {
                if ($placeIds !== []) {
                    $query->orWhereIn('google_place_id', $placeIds);
                }
                if ($phones !== []) {
                    $query->orWhereIn('phone_normalized', $phones);
                }
                if ($cityToken !== '') {
                    $query->orWhereRaw('LOWER(COALESCE(city, "")) LIKE ?', ["%{$cityToken}%"]);
                }
            })
            ->get();

        $byPlaceId = [];
        $byPhone = [];
        $byName = [];

        foreach ($leads as $lead) {
            if (!empty($lead->google_place_id)) {
                $byPlaceId[$lead->google_place_id] = $lead;
            }

            $leadPhone = $this->protectionService->normalizePhone($lead->phone_normalized ?: $lead->whatsapp ?: $lead->phone);
            if ($leadPhone !== null && !isset($byPhone[$leadPhone])) {
                $byPhone[$leadPhone] = $lead;
            }

            $leadName = $this->protectionService->normalizeName($lead->pharmacy_name);
            if ($leadName !== '' && !isset($byName[$leadName])) {
                $byName[$leadName] = $lead;
            }
        }

        $today = now()->startOfDay();

        return array_map(function (array $place) use ($byPlaceId, $byPhone, $byName, $today): array {
            $placePhone = $this->protectionService->normalizePhone($place['phone'] ?? null);
            $placeName = $this->protectionService->normalizeName($place['name'] ?? null);

            $matched = $byPlaceId[$place['google_place_id']]
                ?? ($placePhone !== null ? ($byPhone[$placePhone] ?? null) : null)
                ?? ($placeName !== '' ? ($byName[$placeName] ?? null) : null);

            if ($matched === null) {
                return array_merge($place, [
                    'already_lead' => false,
                    'lead_id' => null,
                    'lead_status' => null,
                    'lead_status_label' => null,
                    'protected_by_seller' => null,
                    'protected_until' => null,
                    'is_protected' => false,
                ]);
            }

            $statusEnum = $matched->status instanceof SaasLeadStatusEnum
                ? $matched->status
                : SaasLeadStatusEnum::tryFrom((string) $matched->status);

            $isProtected = $matched->seller_id !== null
                && $matched->protected_until !== null
                && $matched->protected_until->startOfDay()->gte($today);

            return array_merge($place, [
                'already_lead' => true,
                'lead_id' => $matched->id,
                'lead_status' => $statusEnum?->value ?? (string) $matched->status,
                'lead_status_label' => $statusEnum?->label() ?? (string) $matched->status,
                'protected_by_seller' => $isProtected ? ($matched->seller?->name ?? 'Vendedora asignada') : null,
                'protected_until' => $isProtected ? $matched->protected_until?->toDateString() : null,
                'is_protected' => $isProtected,
            ]);
        }, $places);
    }
}
