<?php

declare(strict_types=1);

namespace Tests\Feature\Configuration;

use App\Models\GeneralSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\Configuration\GeneralSettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class GeneralSettingProductConfigTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::firstOrCreate(['id' => 1], [
            'name' => 'Admin',
            'guard_name' => 'web',
            'menu_permissions' => ['*'],
        ]);

        $this->user = User::factory()->create(['role_id' => $role->id]);
        $this->actingAs($this->user);

        GeneralSetting::updateOrCreate(
            ['id' => 1],
            [
                'app_name' => 'Test Store',
                'business_type' => 'pharmacy',
                'fiscal_mode' => 'demo',
            ]
        );
    }

    public function test_empty_product_form_fields_is_normalized_to_include_name(): void
    {
        $response = $this->postJson('/api/general-settings', [
            'product_form_fields' => [],
        ]);

        $response->assertOk()
            ->assertJsonPath('message', 'Configuración guardada correctamente')
            ->assertJsonPath('data.product_form_fields', ['name']);

        $setting = GeneralSetting::find(1);
        $this->assertSame(['name'], $setting?->product_form_fields);
    }

    public function test_product_form_fields_without_name_prepends_name(): void
    {
        $response = $this->postJson('/api/general-settings', [
            'product_form_fields' => ['sale_price', 'stock'],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.product_form_fields', ['name', 'sale_price', 'stock']);
    }

    public function test_rejects_invalid_product_form_fields_and_enabled_product_types(): void
    {
        $invalidFieldResponse = $this->postJson('/api/general-settings', [
            'product_form_fields' => ['campo_invalido'],
        ]);

        $invalidFieldResponse->assertStatus(422)
            ->assertJsonValidationErrors(['product_form_fields.1']);

        $invalidTypeResponse = $this->postJson('/api/general-settings', [
            'enabled_product_types' => ['tipo_invalido'],
        ]);

        $invalidTypeResponse->assertStatus(422)
            ->assertJsonValidationErrors(['enabled_product_types.0']);
    }

    public function test_updates_valid_product_config_and_invalidates_caches(): void
    {
        Cache::put('general_settings', ['stale' => true], 600);
        Cache::put('bootstrap_config', ['stale' => true], 600);
        Cache::put('branding_settings', ['stale' => true], 600);

        $payload = [
            'enable_product_types' => true,
            'show_product_photos' => true,
            'enable_lots' => false,
            'traceability_mode' => 'consumption',
            'enabled_product_types' => ['iva', 'exento', 'iva'],
            'product_form_fields' => ['name', 'barcode', 'sale_price'],
        ];

        $response = $this->postJson('/api/general-settings', $payload);

        $response->assertOk()
            ->assertJsonPath('data.enable_product_types', true)
            ->assertJsonPath('data.show_product_photos', true)
            ->assertJsonPath('data.enable_lots', false)
            ->assertJsonPath('data.traceability_mode', 'consumption')
            ->assertJsonPath('data.enabled_product_types', ['iva', 'exento'])
            ->assertJsonPath('data.product_form_fields', ['name', 'barcode', 'sale_price']);

        $this->assertNull(Cache::get('general_settings'));
        $this->assertNull(Cache::get('bootstrap_config'));
        $this->assertNull(Cache::get('branding_settings'));

        $followUp = $this->getJson('/api/general-settings');
        $followUp->assertOk()
            ->assertJsonPath('data.enabled_product_types', ['iva', 'exento'])
            ->assertJsonPath('data.product_form_fields', ['name', 'barcode', 'sale_price']);
    }

    public function test_service_normalizes_empty_fields_and_duplicate_product_types_directly(): void
    {
        /** @var GeneralSettingService $service */
        $service = app(GeneralSettingService::class);

        $updated = $service->updateSettings([
            'product_form_fields' => [],
            'enabled_product_types' => ['pvp', '', 'pvp', 'iva'],
        ]);

        $this->assertSame(['name'], $updated->product_form_fields);
        $this->assertSame(['pvp', 'iva'], $updated->enabled_product_types);
    }
}
