<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Contracts\VerticalPresetServiceInterface;
use App\Enums\BusinessVerticalEnum;
use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ProductConfigurationAlignmentTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Laboratory $laboratory;
    private Category $category;
    private Origin $origin;
    private VerticalPresetServiceInterface $presetService;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::firstOrCreate(['id' => 1], [
            'name' => 'Admin',
            'guard_name' => 'web',
            'menu_permissions' => ['*'],
        ]);

        $this->user = User::factory()->create([
            'role_id' => $role->id,
            'is_active' => true,
        ]);

        $this->actingAs($this->user);

        GeneralSetting::updateOrCreate(
            ['id' => 1],
            [
                'app_name' => 'ERP Test',
                'business_type' => 'pharmacy',
                'fiscal_mode' => 'demo',
                'enable_product_types' => true,
                'default_currency' => 'USD',
            ]
        );

        $this->laboratory = Laboratory::create(['name' => 'Lab Genérico']);
        $this->category = Category::create(['name' => 'General', 'type' => 'inventory']);
        $this->origin = Origin::create(['name' => 'Nacional']);
        $this->presetService = app(VerticalPresetServiceInterface::class);
    }

    public function test_all_active_vertical_presets_align_iva_and_colombian_origin_fields_with_product_types(): void
    {
        $verticals = [
            BusinessVerticalEnum::PHARMACY,
            BusinessVerticalEnum::RESTAURANT,
            BusinessVerticalEnum::MINIMARKET,
            BusinessVerticalEnum::SAAS_ADMIN,
            BusinessVerticalEnum::SPORTS_RENTAL,
        ];

        foreach ($verticals as $vertical) {
            $settings = $this->presetService->applyPreset($vertical);

            $this->assertContains('iva', $settings->enabled_product_types ?? [], "Vertical {$vertical->value} debe incluir tipo 'iva'");
            $this->assertContains('iva', $settings->product_form_fields ?? [], "Vertical {$vertical->value} debe incluir campo 'iva'");

            if ($vertical === BusinessVerticalEnum::PHARMACY) {
                $this->assertContains('col', $settings->enabled_product_types ?? []);
                $this->assertContains('is_colombian_origin', $settings->product_form_fields ?? []);
                $this->assertContains('origin_id', $settings->product_form_fields ?? []);
            } else {
                $this->assertNotContains('col', $settings->enabled_product_types ?? []);
                $this->assertNotContains('is_colombian_origin', $settings->product_form_fields ?? []);
            }
        }
    }

    public function test_pharmacy_preset_validates_required_fields_and_defaults_iva_to_false_when_omitted(): void
    {
        $this->presetService->applyPreset(BusinessVerticalEnum::PHARMACY);

        // Sin campos requeridos de farmacia debe fallar validación 422
        $invalidResponse = $this->postJson('/api/products', [
            'name' => 'Producto Incompleto Farmacia',
            'sale_price' => 10.00,
        ]);

        $invalidResponse->assertStatus(422)
            ->assertJsonValidationErrors(['active_ingredient', 'laboratory_id', 'category_id', 'origin_id']);

        // Con campos requeridos de farmacia y omitiendo iva/is_colombian_origin debe crear con defaults seguros
        $validResponse = $this->postJson('/api/products', [
            'name' => 'Acetaminofén 500mg',
            'active_ingredient' => 'Acetaminofén',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'origin_id' => $this->origin->id,
            'unit_cost' => 1.00,
            'sale_price' => 2.50,
            'barcode' => '7590001112223',
        ]);

        $validResponse->assertStatus(201);

        $this->assertDatabaseHas('products', [
            'name' => 'ACETAMINOFÉN 500MG',
            'iva' => false,
            'is_colombian_origin' => false,
        ]);
    }

    public function test_non_pharmacy_presets_create_products_without_pharmacy_only_fields(): void
    {
        // SaaS Admin: solo requiere name, category_id (y opcionalmente sale_price)
        $this->presetService->applyPreset(BusinessVerticalEnum::SAAS_ADMIN);

        $saasResponse = $this->postJson('/api/products', [
            'name' => 'Plan Mensual Pro',
            'category_id' => $this->category->id,
            'sale_price' => 49.00,
            'iva' => true,
        ]);

        $saasResponse->assertStatus(201);
        $this->assertDatabaseHas('products', [
            'name' => 'PLAN MENSUAL PRO',
            'iva' => true,
        ]);

        // Restaurant, MiniMarket y Sports Rental: no requieren active_ingredient ni origin_id
        foreach ([
            BusinessVerticalEnum::RESTAURANT,
            BusinessVerticalEnum::MINIMARKET,
            BusinessVerticalEnum::SPORTS_RENTAL,
        ] as $index => $vertical) {
            $this->presetService->applyPreset($vertical);

            $response = $this->postJson('/api/products', [
                'name' => "Producto {$vertical->value}",
                'laboratory_id' => $this->laboratory->id,
                'category_id' => $this->category->id,
                'unit_cost' => 3.00,
                'sale_price' => 6.00,
                'barcode' => "759000999000{$index}",
            ]);

            $response->assertStatus(201);
        }
    }

    public function test_custom_product_form_fields_configuration_controls_store_validation_and_bootstrap(): void
    {
        Cache::flush();

        $configResponse = $this->postJson('/api/general-settings', [
            'product_form_fields' => ['name', 'sale_price'],
            'enabled_product_types' => ['iva', 'exento'],
            'enable_lots' => false,
            'enable_expirations' => false,
        ]);

        $configResponse->assertOk()
            ->assertJsonPath('data.product_form_fields', ['name', 'sale_price'])
            ->assertJsonPath('data.enabled_product_types', ['iva', 'exento'])
            ->assertJsonPath('data.enable_lots', false)
            ->assertJsonPath('data.enable_expirations', false);

        // Con configuración mínima, laboratory_id, category_id, origin_id y active_ingredient no son obligatorios
        $createResponse = $this->postJson('/api/products', [
            'name' => 'Servicio Rápido',
            'sale_price' => 15.00,
        ]);

        $createResponse->assertStatus(201);

        $settingsResponse = $this->getJson('/api/general-settings');
        $settingsResponse->assertOk()
            ->assertJsonPath('data.product_form_fields', ['name', 'sale_price'])
            ->assertJsonPath('data.enabled_product_types', ['iva', 'exento'])
            ->assertJsonPath('data.enable_lots', false)
            ->assertJsonPath('data.enable_expirations', false);
    }

    public function test_inventory_products_query_aligns_with_product_types_and_lot_expiration_settings(): void
    {
        $this->presetService->applyPreset(BusinessVerticalEnum::PHARMACY);

        $productIva = Product::create([
            'name' => 'Producto Con IVA',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'origin_id' => $this->origin->id,
            'sale_price' => 12.00,
            'iva' => true,
            'is_colombian_origin' => false,
            'is_active' => true,
        ]);

        ProductLot::create([
            'product_id' => $productIva->id,
            'lot_number' => 'LOT-IVA-01',
            'expiration_date' => now()->addDays(20)->format('Y-m-d'),
            'quantity' => 10,
        ]);

        $productCol = Product::create([
            'name' => 'Producto Colombiano Exento',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'origin_id' => $this->origin->id,
            'sale_price' => 8.00,
            'iva' => false,
            'is_colombian_origin' => true,
            'is_active' => true,
        ]);

        // Filtro por tipo IVA
        $ivaResponse = $this->getJson('/api/products?product_type=iva');
        $ivaResponse->assertOk();
        $ivaIds = collect($ivaResponse->json('data'))->pluck('id')->all();
        $this->assertContains($productIva->id, $ivaIds);
        $this->assertNotContains($productCol->id, $ivaIds);

        // Filtro por tipo COL
        $colResponse = $this->getJson('/api/products?product_type=col');
        $colResponse->assertOk();
        $colIds = collect($colResponse->json('data'))->pluck('id')->all();
        $this->assertContains($productCol->id, $colIds);
        $this->assertNotContains($productIva->id, $colIds);

        // Filtro por rango de vencimiento cuando lotes y vencimientos están activos
        $startDate = now()->format('Y-m-d');
        $endDate = now()->addDays(30)->format('Y-m-d');
        $expResponse = $this->getJson("/api/products?startDate={$startDate}&endDate={$endDate}");
        $expResponse->assertOk();
        $expIds = collect($expResponse->json('data'))->pluck('id')->all();
        $this->assertContains($productIva->id, $expIds);
        $this->assertNotContains($productCol->id, $expIds);

        // Desactivar lotes/vencimientos no debe romper la consulta base ni el ordenamiento
        $this->postJson('/api/general-settings', [
            'enable_lots' => false,
            'enable_expirations' => false,
        ])->assertOk();

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonPath('total', 2);
    }
}
