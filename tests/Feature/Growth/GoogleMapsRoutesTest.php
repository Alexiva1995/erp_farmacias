<?php

declare(strict_types=1);

namespace Tests\Feature\Growth;

use App\Enums\RoleEnum;
use App\Enums\SaasLeadStatusEnum;
use App\Models\SaasGoogleMapsIntegration;
use App\Models\SaasLead;
use App\Models\SaasSeller;
use App\Models\SaasSellerRouteLog;
use App\Models\SaasSellerRouteVisit;
use App\Models\SaasVisitRoute;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GoogleMapsRoutesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /**
     * Crea y autentica un usuario administrador central autorizado para saas_admin.
     */
    protected function actingAsCentralAdmin(): User
    {
        $user = User::query()->create([
            'username' => 'saas_gmaps_admin',
            'email' => 'saas-gmaps-admin@tovaerp.com',
            'password_hash' => bcrypt('secret12345'),
            'role_id' => RoleEnum::ADMIN->value,
            'is_active' => true,
        ]);

        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * Crea la integración central de Google Maps habilitada con una clave de prueba.
     */
    protected function seedEnabledGoogleMapsIntegration(string $apiKey = 'AIzaSyTEST_SERVER_KEY_9876'): SaasGoogleMapsIntegration
    {
        return SaasGoogleMapsIntegration::query()->create([
            'owner_scope' => 'central',
            'enabled' => true,
            'api_key' => $apiKey,
            'browser_api_key' => 'AIzaSyTEST_BROWSER_KEY_4321',
            'default_country' => 'VE',
            'default_city' => 'San Cristóbal, Táchira',
        ]);
    }

    public function test_it_encrypts_api_keys_and_masks_them_on_get_put_and_test(): void
    {
        $this->actingAsCentralAdmin();

        Http::fake([
            'https://places.googleapis.com/v1/places:searchText' => Http::response([
                'places' => [
                    ['id' => 'ChIJ_TEST_1', 'displayName' => ['text' => 'Farmacia Test']],
                ],
            ], 200),
        ]);

        $plainServerKey = 'AIzaSySECRET_SERVER_KEY_1234';
        $plainBrowserKey = 'AIzaSySECRET_BROWSER_KEY_5678';

        // PUT guarda claves encriptadas
        $putResponse = $this->putJson('/api/central/saas/growth/google-maps-integration', [
            'enabled' => true,
            'api_key' => $plainServerKey,
            'browser_api_key' => $plainBrowserKey,
            'default_country' => 'VE',
            'default_city' => 'San Cristóbal, Táchira',
        ]);

        $putResponse->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.has_api_key', true)
            ->assertJsonPath('data.api_key_last4', '1234')
            ->assertJsonPath('data.has_browser_api_key', true)
            ->assertJsonPath('data.browser_api_key_last4', '5678')
            ->assertJsonMissingPath('data.api_key')
            ->assertJsonMissingPath('data.browser_api_key');

        // Verificar que en BD no esté en texto plano
        $rawRow = DB::table('saas_google_maps_integrations')->where('owner_scope', 'central')->first();
        $this->assertNotNull($rawRow);
        $this->assertNotSame($plainServerKey, $rawRow->api_key);
        $this->assertNotSame($plainBrowserKey, $rawRow->browser_api_key);

        // PUT con claves vacías preserva las existentes
        $preserveResponse = $this->putJson('/api/central/saas/growth/google-maps-integration', [
            'enabled' => true,
            'api_key' => '',
            'browser_api_key' => '',
            'default_country' => 'VE',
            'default_city' => 'Mérida',
        ]);
        $preserveResponse->assertOk()
            ->assertJsonPath('data.has_api_key', true)
            ->assertJsonPath('data.api_key_last4', '1234');

        // GET devuelve siempre enmascarado
        $this->getJson('/api/central/saas/growth/google-maps-integration')
            ->assertOk()
            ->assertJsonPath('data.api_key_last4', '1234')
            ->assertJsonMissingPath('data.api_key');

        // POST /test valida contra Places API y persiste resultado
        $this->postJson('/api/central/saas/growth/google-maps-integration/test')
            ->assertOk()
            ->assertJsonPath('data.ok', true)
            ->assertJsonPath('data.status', 'ok');
    }

    public function test_places_search_caches_results_and_cross_references_existing_leads(): void
    {
        $this->actingAsCentralAdmin();
        $this->seedEnabledGoogleMapsIntegration();

        $seller = SaasSeller::query()->create([
            'code' => 'VEND-01',
            'name' => 'María Gómez',
            'is_active' => true,
        ]);

        $existingLead = SaasLead::query()->create([
            'pharmacy_name' => 'Farmacia Los Andes',
            'city' => 'San Cristóbal',
            'google_place_id' => 'ChIJ_ANDES_001',
            'seller_id' => $seller->id,
            'protected_until' => now()->addDays(40)->toDateString(),
            'status' => SaasLeadStatusEnum::CONTACTADO->value,
        ]);

        Http::fake([
            'https://places.googleapis.com/v1/places:searchText' => Http::response([
                'places' => [
                    [
                        'id' => 'ChIJ_ANDES_001',
                        'displayName' => ['text' => 'Farmacia Los Andes'],
                        'formattedAddress' => 'Av. Principal, San Cristóbal',
                        'internationalPhoneNumber' => '+58 414-0001111',
                        'location' => ['latitude' => 7.7669, 'longitude' => -72.2250],
                        'googleMapsUri' => 'https://maps.google.com/?cid=1',
                        'rating' => 4.6,
                    ],
                    [
                        'id' => 'ChIJ_NUEVA_002',
                        'displayName' => ['text' => 'Farmacia Nueva Esperanza'],
                        'formattedAddress' => 'Calle 5, San Cristóbal',
                        'internationalPhoneNumber' => '+58 424-2223333',
                        'location' => ['latitude' => 7.7700, 'longitude' => -72.2300],
                        'googleMapsUri' => 'https://maps.google.com/?cid=2',
                        'rating' => 4.2,
                    ],
                ],
            ], 200),
        ]);

        $first = $this->getJson('/api/central/saas/growth/maps/places/search?city=San+Cristóbal&query=farmacia');
        $first->assertOk()
            ->assertJsonPath('data.cached', false)
            ->assertJsonPath('data.places.0.already_lead', true)
            ->assertJsonPath('data.places.0.lead_id', $existingLead->id)
            ->assertJsonPath('data.places.0.is_protected', true)
            ->assertJsonPath('data.places.0.protected_by_seller', 'María Gómez')
            ->assertJsonPath('data.places.1.already_lead', false);

        // Segunda llamada idéntica debe salir desde caché (1 sola petición HTTP)
        $second = $this->getJson('/api/central/saas/growth/maps/places/search?city=San+Cristóbal&query=farmacia');
        $second->assertOk()->assertJsonPath('data.cached', true);

        Http::assertSentCount(1);
    }

    public function test_importing_place_respects_duplicates_and_60_day_protection(): void
    {
        $this->actingAsCentralAdmin();

        $seller = SaasSeller::query()->create([
            'code' => 'VEND-02',
            'name' => 'Ana Ruiz',
            'is_active' => true,
        ]);

        SaasLead::query()->create([
            'pharmacy_name' => 'Farmacia Protegida',
            'city' => 'San Cristóbal',
            'phone' => '04145556677',
            'phone_normalized' => '4145556677',
            'seller_id' => $seller->id,
            'protected_until' => now()->addDays(50)->toDateString(),
            'status' => SaasLeadStatusEnum::EN_SEGUIMIENTO->value,
        ]);

        // Bloqueado por protección de 60 días
        $blocked = $this->postJson('/api/central/saas/growth/maps/places/import-lead', [
            'google_place_id' => 'ChIJ_BLOCKED',
            'name' => 'Farmacia Protegida',
            'city' => 'San Cristóbal',
            'phone' => '0414-555-6677',
            'latitude' => 7.768,
            'longitude' => -72.221,
        ]);
        $blocked->assertStatus(409)->assertJsonPath('blocked', true);

        // Importación válida
        $created = $this->postJson('/api/central/saas/growth/maps/places/import-lead', [
            'google_place_id' => 'ChIJ_NEW_PLACE',
            'name' => 'Farmacia El Sol',
            'address' => 'Centro, San Cristóbal',
            'city' => 'San Cristóbal',
            'phone' => '04129998877',
            'latitude' => 7.765,
            'longitude' => -72.220,
            'google_maps_url' => 'https://maps.google.com/?cid=99',
            'seller_id' => $seller->id,
        ]);
        $created->assertCreated()
            ->assertJsonPath('data.google_place_id', 'ChIJ_NEW_PLACE')
            ->assertJsonPath('data.is_protected', true);

        // Intento duplicado por google_place_id
        $duplicate = $this->postJson('/api/central/saas/growth/maps/places/import-lead', [
            'google_place_id' => 'ChIJ_NEW_PLACE',
            'name' => 'Farmacia El Sol Sucursal',
            'city' => 'San Cristóbal',
        ]);
        $duplicate->assertStatus(409)->assertJsonPath('duplicate', true);
    }

    public function test_route_optimization_reorders_stops_and_builds_google_maps_url(): void
    {
        $this->actingAsCentralAdmin();
        $this->seedEnabledGoogleMapsIntegration();

        Http::fake([
            'https://routes.googleapis.com/directions/v2:computeRoutes' => Http::response([
                'routes' => [
                    [
                        'distanceMeters' => 8450,
                        'duration' => '1320s',
                        'polyline' => ['encodedPolyline' => 'abc123_polyline'],
                        'optimizedIntermediateWaypointIndex' => [1, 0],
                    ],
                ],
            ], 200),
        ]);

        $route = SaasVisitRoute::query()->create([
            'name' => 'Ruta Centro',
            'planned_date' => '2026-12-31',
            'city' => 'San Cristóbal',
            'origin_lat' => 7.7600,
            'origin_lng' => -72.2200,
            'status' => 'draft',
        ]);

        $stopA = $route->stops()->create([
            'place_name' => 'Parada A',
            'latitude' => 7.7700,
            'longitude' => -72.2300,
            'stop_order' => 1,
        ]);
        $stopB = $route->stops()->create([
            'place_name' => 'Parada B',
            'latitude' => 7.7650,
            'longitude' => -72.2250,
            'stop_order' => 2,
        ]);
        $stopC = $route->stops()->create([
            'place_name' => 'Parada C',
            'latitude' => 7.7750,
            'longitude' => -72.2350,
            'stop_order' => 3,
        ]);

        $response = $this->postJson("/api/central/saas/growth/maps/routes/{$route->id}/optimize");
        $response->assertOk()
            ->assertJsonPath('data.total_distance_meters', 8450)
            ->assertJsonPath('data.total_duration_seconds', 1320)
            ->assertJsonPath('data.encoded_polyline', 'abc123_polyline')
            ->assertJsonPath('data.stops.0.id', $stopB->id)
            ->assertJsonPath('data.stops.1.id', $stopA->id)
            ->assertJsonPath('data.stops.2.id', $stopC->id);

        $shareUrl = (string) $response->json('data.google_maps_share_url');
        $this->assertStringStartsWith('https://www.google.com/maps/dir/?api=1', $shareUrl);
    }

    public function test_stop_check_in_creates_seller_route_log_and_visit(): void
    {
        $this->actingAsCentralAdmin();

        $seller = SaasSeller::query()->create([
            'code' => 'VEND-03',
            'name' => 'Carla Pérez',
            'is_active' => true,
        ]);

        $lead = SaasLead::query()->create([
            'pharmacy_name' => 'Farmacia La Paz',
            'city' => 'San Cristóbal',
            'seller_id' => $seller->id,
            'status' => SaasLeadStatusEnum::SIN_CONTACTAR->value,
        ]);

        $route = SaasVisitRoute::query()->create([
            'name' => 'Ruta Barrio Obrero',
            'planned_date' => '2026-12-31',
            'seller_id' => $seller->id,
            'city' => 'San Cristóbal',
            'status' => 'scheduled',
        ]);

        $stop = $route->stops()->create([
            'lead_id' => $lead->id,
            'place_name' => 'Farmacia La Paz',
            'latitude' => 7.7685,
            'longitude' => -72.2225,
            'stop_order' => 1,
            'status' => 'pending',
        ]);

        $response = $this->postJson(
            "/api/central/saas/growth/maps/routes/{$route->id}/stops/{$stop->id}/check-in",
            ['notes' => 'Dueño interesado en demo.']
        );

        $response->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.stops.0.status', 'visited');

        $log = SaasSellerRouteLog::query()
            ->where('seller_id', $seller->id)
            ->whereDate('route_date', '2026-12-31')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame(1, (int) $log->visits_count);

        $visit = SaasSellerRouteVisit::query()->where('route_log_id', $log->id)->first();
        $this->assertNotNull($visit);
        $this->assertSame($lead->id, $visit->lead_id);
        $this->assertSame($visit->id, $stop->fresh()->seller_route_visit_id);
    }

    public function test_audit_detects_out_of_city_and_duplicate_coordinates(): void
    {
        $this->actingAsCentralAdmin();

        // 3 farmacias normales en San Cristóbal (2 comparten punto exacto)
        $dupA = SaasLead::query()->create([
            'pharmacy_name' => 'Farmacia Centro A',
            'city' => 'San Cristóbal',
            'latitude' => 7.7669,
            'longitude' => -72.2250,
            'status' => SaasLeadStatusEnum::SIN_CONTACTAR->value,
        ]);
        $dupB = SaasLead::query()->create([
            'pharmacy_name' => 'Farmacia Centro B',
            'city' => 'San Cristóbal',
            'latitude' => 7.7669,
            'longitude' => -72.2250,
            'status' => SaasLeadStatusEnum::SIN_CONTACTAR->value,
        ]);
        SaasLead::query()->create([
            'pharmacy_name' => 'Farmacia Barrio Obrero',
            'city' => 'San Cristóbal',
            'latitude' => 7.7720,
            'longitude' => -72.2190,
            'status' => SaasLeadStatusEnum::SIN_CONTACTAR->value,
        ]);

        // Outlier en México
        $outlier = SaasLead::query()->create([
            'pharmacy_name' => 'Farmacia Rafael Arcangel',
            'city' => 'San Cristóbal',
            'address' => 'Buenavista, Méx., México',
            'latitude' => 19.4465,
            'longitude' => -99.1528,
            'status' => SaasLeadStatusEnum::SIN_CONTACTAR->value,
        ]);

        // Lead sin coordenadas
        $missing = SaasLead::query()->create([
            'pharmacy_name' => 'Farmacia Sin Ubicar',
            'city' => 'San Cristóbal',
            'status' => SaasLeadStatusEnum::SIN_CONTACTAR->value,
        ]);

        $response = $this->getJson('/api/central/saas/growth/maps/audit?city=San+Cristóbal&max_distance_km=25');
        $response->assertOk()
            ->assertJsonPath('data.counts.out_of_city', 1)
            ->assertJsonPath('data.counts.duplicate_coords', 2)
            ->assertJsonPath('data.counts.missing_coords', 1)
            ->assertJsonPath('data.out_of_city.0.id', $outlier->id)
            ->assertJsonPath('data.missing_coords.0.id', $missing->id);

        $dupIds = collect($response->json('data.duplicate_coords'))->pluck('id')->all();
        $this->assertContains($dupA->id, $dupIds);
        $this->assertContains($dupB->id, $dupIds);
    }

    public function test_updating_lead_location_from_google_maps_url_syncs_pending_route_stops(): void
    {
        $this->actingAsCentralAdmin();

        $lead = SaasLead::query()->create([
            'pharmacy_name' => 'Farmacia Rafael Arcangel',
            'city' => 'San Cristóbal',
            'address' => 'Buenavista, México',
            'latitude' => 19.4465,
            'longitude' => -99.1528,
            'status' => SaasLeadStatusEnum::SIN_CONTACTAR->value,
        ]);

        $route = SaasVisitRoute::query()->create([
            'name' => 'Ruta San Cristóbal #1',
            'planned_date' => '2027-01-02',
            'city' => 'San Cristóbal',
            'status' => 'scheduled',
        ]);

        $stop = $route->stops()->create([
            'lead_id' => $lead->id,
            'place_name' => $lead->pharmacy_name,
            'address' => $lead->address,
            'latitude' => 19.4465,
            'longitude' => -99.1528,
            'stop_order' => 1,
            'status' => 'pending',
        ]);

        $response = $this->putJson("/api/central/saas/growth/maps/leads/{$lead->id}/location", [
            'mode' => 'url',
            'google_maps_url' => 'https://www.google.com/maps/place/Farmacia/@7.7681234,-72.2215678,17z/data=!3m1!4b1!4m6!3m5!8m2!3d7.7681234!4d-72.2215678',
            'address' => 'Av. Principal, San Cristóbal',
        ]);

        $response->assertOk()
            ->assertJsonPath('meta.synced_stops_count', 1)
            ->assertJsonPath('meta.updated_routes_count', 1);

        $freshLead = $lead->fresh();
        $this->assertEqualsWithDelta(7.7681234, (float) $freshLead->latitude, 0.0001);
        $this->assertEqualsWithDelta(-72.2215678, (float) $freshLead->longitude, 0.0001);

        $freshStop = $stop->fresh();
        $this->assertEqualsWithDelta(7.7681234, (float) $freshStop->latitude, 0.0001);
        $this->assertEqualsWithDelta(-72.2215678, (float) $freshStop->longitude, 0.0001);
        $this->assertSame('Av. Principal, San Cristóbal', $freshStop->address);
    }
}
