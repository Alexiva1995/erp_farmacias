<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\BusinessVerticalEnum;
use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Role;
use App\Models\User;
use App\Services\Configuration\VerticalPresetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductFormFieldsPresetTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;
    private Laboratory $laboratory;
    private Origin $origin;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 1], ['name' => 'Admin']);

        GeneralSetting::firstOrCreate([], [
            'app_name' => 'Test ERP',
            'business_type' => 'pharmacy',
            'default_currency' => 'USD',
        ]);

        $this->category = Category::factory()->create();
        $this->laboratory = Laboratory::create(['name' => 'Lab Test']);
        $this->origin = Origin::create(['name' => 'Nacional']);

        $user = User::factory()->create([
            'role_id' => 1,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($user);
    }

    public function test_pharmacy_preset_allows_creating_product_with_enabled_fields(): void
    {
        app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::PHARMACY);

        $response = $this->postJson('/api/products', [
            'name' => 'Ibuprofeno 400mg',
            'barcode' => '7501234567890',
            'active_ingredient' => 'Ibuprofeno',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'origin_id' => $this->origin->id,
            'unit_cost' => 5.00,
            'sale_price' => 10.00,
            'initial_stock' => 20,
            'psychotropic' => 0,
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('products', [
            'name' => 'IBUPROFENO 400MG',
            'barcode' => '7501234567890',
        ]);
    }

    public function test_restaurant_preset_allows_creating_product_with_enabled_fields(): void
    {
        app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::RESTAURANT);

        $response = $this->postJson('/api/products', [
            'name' => 'Harina de Trigo',
            'barcode' => '7501234567891',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'unit_cost' => 2.50,
            'sale_price' => 5.00,
            'initial_stock' => 10,
            'presentation' => 1000,
            'unit_of_measure' => 'g',
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('products', [
            'name' => 'HARINA DE TRIGO',
            'barcode' => '7501234567891',
        ]);
    }

    public function test_minimarket_preset_allows_creating_product_with_enabled_fields(): void
    {
        app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::MINIMARKET);

        $response = $this->postJson('/api/products', [
            'name' => 'Refresco 2L',
            'barcode' => '7501234567892',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'unit_cost' => 1.20,
            'sale_price' => 2.50,
            'initial_stock' => 30,
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('products', [
            'name' => 'REFRESCO 2L',
            'barcode' => '7501234567892',
        ]);
    }

    public function test_saas_admin_preset_allows_creating_product_with_enabled_fields(): void
    {
        app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::SAAS_ADMIN);

        $response = $this->postJson('/api/products', [
            'name' => 'Plan Mensual Pro',
            'category_id' => $this->category->id,
            'sale_price' => 49.99,
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('products', [
            'name' => 'PLAN MENSUAL PRO',
        ]);
    }

    public function test_sports_rental_preset_allows_creating_product_with_enabled_fields(): void
    {
        app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::SPORTS_RENTAL);

        $response = $this->postJson('/api/products', [
            'name' => 'Balón de Fútbol',
            'barcode' => '7501234567893',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'unit_cost' => 10.00,
            'sale_price' => 20.00,
            'initial_stock' => 5,
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('products', [
            'name' => 'BALÓN DE FÚTBOL',
            'barcode' => '7501234567893',
        ]);
    }

    public function test_sports_rental_without_product_form_fields_does_not_require_active_ingredient_or_origin(): void
    {
        GeneralSetting::first()->update([
            'business_type' => 'sports_rental',
            'product_form_fields' => null,
        ]);

        $response = $this->postJson('/api/products', [
            'name' => 'Raqueta de Pádel',
            'barcode' => '7501234567894',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'unit_cost' => 30.00,
            'sale_price' => 60.00,
            'initial_stock' => 4,
            'iva' => 0,
            'psychotropic' => 0,
            'is_colombian_origin' => 0,
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('products', [
            'name' => 'RAQUETA DE PÁDEL',
            'barcode' => '7501234567894',
        ]);
    }

    public function test_all_presets_return_422_when_name_is_null(): void
    {
        $verticals = [
            BusinessVerticalEnum::PHARMACY,
            BusinessVerticalEnum::RESTAURANT,
            BusinessVerticalEnum::MINIMARKET,
            BusinessVerticalEnum::SAAS_ADMIN,
            BusinessVerticalEnum::SPORTS_RENTAL,
        ];

        $presetService = app(VerticalPresetService::class);

        foreach ($verticals as $vertical) {
            $presetService->applyPreset($vertical);

            $response = $this->postJson('/api/products', [
                'name' => null,
                'active_ingredient' => 'Principio Activo',
                'laboratory_id' => $this->laboratory->id,
                'category_id' => $this->category->id,
                'origin_id' => $this->origin->id,
                'sale_price' => 10.00,
                'psychotropic' => 0,
            ]);

            $response->assertStatus(422)
                ->assertJsonValidationErrors(['name']);
        }
    }
}
