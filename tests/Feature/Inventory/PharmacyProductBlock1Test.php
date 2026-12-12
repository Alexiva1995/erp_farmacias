<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\BusinessVerticalEnum;
use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\Role;
use App\Models\User;
use App\Services\Configuration\VerticalPresetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PharmacyProductBlock1Test extends TestCase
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
            'app_name' => 'Test Pharmacy',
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

    public function test_create_and_update_product_persists_cold_chain_and_exclude_from_promotions(): void
    {
        $createResponse = $this->postJson('/api/products', [
            'name' => 'Insulina Glargina',
            'active_ingredient' => 'Insulina Glargina',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'origin_id' => $this->origin->id,
            'unit_cost' => 15.00,
            'sale_price' => 28.00,
            'iva' => 0,
            'psychotropic' => 0,
            'is_colombian_origin' => 0,
            'requires_cold_chain' => true,
            'exclude_from_promotions' => true,
        ]);

        $createResponse->assertCreated()
            ->assertJsonPath('product.requires_cold_chain', true)
            ->assertJsonPath('product.exclude_from_promotions', true);

        $productId = (int) $createResponse->json('product.id');

        $this->assertDatabaseHas('products', [
            'id' => $productId,
            'requires_cold_chain' => 1,
            'exclude_from_promotions' => 1,
        ]);

        $updateResponse = $this->putJson("/api/products/{$productId}", [
            'requires_cold_chain' => false,
            'exclude_from_promotions' => false,
        ]);

        $updateResponse->assertOk()
            ->assertJsonPath('product.requires_cold_chain', false)
            ->assertJsonPath('product.exclude_from_promotions', false);

        $this->assertDatabaseHas('products', [
            'id' => $productId,
            'requires_cold_chain' => 0,
            'exclude_from_promotions' => 0,
        ]);
    }

    public function test_initial_stock_uses_custom_lot_and_expiration_or_fallback(): void
    {
        $customResponse = $this->postJson('/api/products', [
            'name' => 'Amoxicilina 500mg',
            'active_ingredient' => 'Amoxicilina',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'origin_id' => $this->origin->id,
            'unit_cost' => 3.00,
            'sale_price' => 6.00,
            'iva' => 0,
            'psychotropic' => 0,
            'is_colombian_origin' => 0,
            'initial_stock' => 25,
            'initial_lot_number' => 'LOT-PHARM-99',
            'initial_expiration_date' => '2028-09-15',
        ]);

        $customResponse->assertCreated();
        $customProductId = (int) $customResponse->json('product.id');

        $customLot = ProductLot::where('product_id', $customProductId)->first();
        $this->assertNotNull($customLot);
        $this->assertSame('LOT-PHARM-99', $customLot->lot_number);
        $this->assertSame(25.0, (float) $customLot->quantity);
        $this->assertSame('2028-09-15', \Carbon\Carbon::parse($customLot->expiration_date)->format('Y-m-d'));

        $fallbackResponse = $this->postJson('/api/products', [
            'name' => 'Acetaminofén 500mg',
            'active_ingredient' => 'Acetaminofén',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'origin_id' => $this->origin->id,
            'unit_cost' => 1.50,
            'sale_price' => 3.00,
            'iva' => 0,
            'psychotropic' => 0,
            'is_colombian_origin' => 0,
            'initial_stock' => 12,
        ]);

        $fallbackResponse->assertCreated();
        $fallbackProductId = (int) $fallbackResponse->json('product.id');

        $this->assertDatabaseHas('product_lots', [
            'product_id' => $fallbackProductId,
            'lot_number' => 'LOTE-INICIAL',
            'quantity' => 12,
        ]);
    }

    public function test_pharmacy_preset_configures_variations_form_fields_and_product_types(): void
    {
        $settings = app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::PHARMACY);

        $this->assertFalse((bool) $settings->enable_variations);
        $this->assertContains('requires_cold_chain', $settings->product_form_fields);
        $this->assertContains('exclude_from_promotions', $settings->product_form_fields);
        $this->assertNotContains('ingredients', $settings->enabled_product_types);
        $this->assertNotContains('mixed', $settings->enabled_product_types);
    }
}
