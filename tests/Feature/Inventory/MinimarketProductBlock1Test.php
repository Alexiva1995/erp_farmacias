<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\BusinessVerticalEnum;
use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use App\Services\Configuration\VerticalPresetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MinimarketProductBlock1Test extends TestCase
{
    use RefreshDatabase;

    private Category $category;
    private Laboratory $laboratory;
    private User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 1], ['name' => 'Admin']);
        Role::firstOrCreate(['id' => 3], ['name' => 'Empleado']);

        GeneralSetting::firstOrCreate([], [
            'app_name' => 'Test Minimarket',
            'business_type' => 'minimarket',
            'default_currency' => 'USD',
        ]);

        app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::MINIMARKET);

        $this->category = Category::factory()->create();
        $this->laboratory = Laboratory::create(['name' => 'Marca Retail']);

        $this->adminUser = User::factory()->create([
            'role_id' => 1,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($this->adminUser);
    }

    public function test_minimarket_preset_enables_variations_cold_chain_and_excludes_col(): void
    {
        $settings = app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::MINIMARKET);

        $this->assertTrue((bool) $settings->enable_variations);
        $this->assertContains('requires_cold_chain', $settings->product_form_fields);
        $this->assertNotContains('col', $settings->enabled_product_types);
    }

    public function test_minimarket_product_create_and_update_with_thresholds_cold_chain_and_variant_photos(): void
    {
        Storage::fake('public');

        $photo0 = UploadedFile::fake()->image('fresa.jpg', 200, 200);
        $photo1 = UploadedFile::fake()->image('chocolate.jpg', 200, 200);

        $createRes = $this->post('/api/products', [
            'name' => 'Yogurt Bebible 500ml',
            'barcode' => '7508877665544',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'unit_cost' => 1.25,
            'sale_price' => 2.10,
            'requires_cold_chain' => '1',
            'min_stock' => 5,
            'reorder_point' => 10,
            'max_stock' => 50,
            'purchase_unit_name' => 'Bulto',
            'units_per_inner_pack' => 12,
            'alternate_barcodes' => json_encode([
                ['barcode' => '7508877665599', 'label' => 'Bulto x12'],
            ]),
            'variants' => json_encode([
                [
                    'attribute_type' => 'flavor',
                    'attribute_value' => 'Fresa',
                    'color_hex' => '#E20074',
                    'price_modifier' => 0,
                    'initial_stock' => 4,
                    'is_active' => true,
                ],
                [
                    'attribute_type' => 'flavor',
                    'attribute_value' => 'Chocolate',
                    'color_hex' => '#5C3A21',
                    'price_modifier' => 0.15,
                    'initial_stock' => 6,
                    'is_active' => true,
                ],
            ]),
            'variant_photos_0' => $photo0,
            'variant_photos_1' => $photo1,
        ], ['Accept' => 'application/json']);

        $createRes->assertCreated();

        $productId = (int) $createRes->json('product.id');
        $product = Product::with(['variants', 'barcodes'])->findOrFail($productId);

        $this->assertTrue((bool) $product->requires_cold_chain);
        $this->assertEquals(5.0, (float) $product->min_stock);
        $this->assertEquals(10.0, (float) $product->reorder_point);
        $this->assertEquals(50.0, (float) $product->max_stock);
        $this->assertSame('Bulto', $product->purchase_unit_name);
        $this->assertEquals(12.0, (float) $product->units_per_inner_pack);
        $this->assertCount(1, $product->barcodes);
        $this->assertSame('7508877665599', $product->barcodes->first()->barcode);

        $this->assertCount(2, $product->variants);
        $variant0 = $product->variants->firstWhere('attribute_value', 'Fresa');
        $variant1 = $product->variants->firstWhere('attribute_value', 'Chocolate');

        $this->assertNotNull($variant0);
        $this->assertNotNull($variant1);

        $rawPhoto0 = $variant0->getRawOriginal('photo_url');
        $rawPhoto1 = $variant1->getRawOriginal('photo_url');

        $this->assertNotEmpty($rawPhoto0);
        $this->assertNotEmpty($rawPhoto1);
        Storage::disk('public')->assertExists($rawPhoto0);
        Storage::disk('public')->assertExists($rawPhoto1);

        // Actualizar producto eliminando la foto de la primera variante y conservando la segunda
        $updateRes = $this->putJson("/api/products/{$productId}", [
            'name' => 'Yogurt Bebible 500ml Actualizado',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'unit_cost' => 1.30,
            'sale_price' => 2.25,
            'requires_cold_chain' => true,
            'min_stock' => 6,
            'reorder_point' => 12,
            'max_stock' => 60,
            'purchase_unit_name' => 'Bulto',
            'units_per_inner_pack' => 12,
            'alternate_barcodes' => json_encode([
                ['barcode' => '7508877665599', 'label' => 'Bulto x12'],
            ]),
            'variants' => json_encode([
                [
                    'id' => $variant0->id,
                    'attribute_type' => 'flavor',
                    'attribute_value' => 'Fresa',
                    'color_hex' => '#E20074',
                    'price_modifier' => 0,
                    'is_active' => true,
                    'remove_photo' => true,
                ],
                [
                    'id' => $variant1->id,
                    'attribute_type' => 'flavor',
                    'attribute_value' => 'Chocolate',
                    'color_hex' => '#5C3A21',
                    'price_modifier' => 0.15,
                    'is_active' => true,
                    'remove_photo' => false,
                ],
            ]),
        ]);

        $updateRes->assertOk();

        $freshVariant0 = ProductVariant::findOrFail($variant0->id);
        $freshVariant1 = ProductVariant::findOrFail($variant1->id);

        $this->assertNull($freshVariant0->getRawOriginal('photo_url'));
        Storage::disk('public')->assertMissing($rawPhoto0);

        $this->assertSame($rawPhoto1, $freshVariant1->getRawOriginal('photo_url'));
        Storage::disk('public')->assertExists($rawPhoto1);
    }
}
