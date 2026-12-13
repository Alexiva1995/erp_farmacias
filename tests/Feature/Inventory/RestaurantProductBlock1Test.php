<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\BusinessVerticalEnum;
use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Configuration\VerticalPresetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RestaurantProductBlock1Test extends TestCase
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
            'app_name' => 'Test Restaurant',
            'business_type' => 'restaurant',
            'default_currency' => 'USD',
        ]);

        app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::RESTAURANT);

        $this->category = Category::factory()->create();
        $this->laboratory = Laboratory::create(['name' => 'Marca Cocina']);

        $this->adminUser = User::factory()->create([
            'role_id' => 1,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($this->adminUser);
    }

    public function test_restaurant_preset_includes_pvp_disables_variations_and_enables_cold_chain(): void
    {
        $settings = app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::RESTAURANT);

        $this->assertFalse((bool) $settings->enable_variations);
        $this->assertContains('pvp', $settings->enabled_product_types);
        $this->assertContains('ingredients', $settings->enabled_product_types);
        $this->assertContains('mixed', $settings->enabled_product_types);
        $this->assertContains('requires_cold_chain', $settings->product_form_fields);
    }

    public function test_product_resource_exposes_restaurant_units_suppliers_thresholds_and_hides_purchase_cost_without_permission(): void
    {
        $supplierA = Supplier::create(['name' => 'Distribuidora A', 'rif' => 'J-11111111-1']);
        $supplierB = Supplier::create(['name' => 'Distribuidora B', 'rif' => 'J-22222222-2']);

        $createRes = $this->postJson('/api/products', [
            'name' => 'Queso Mozzarella',
            'barcode' => '7509988776655',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'purchase_unit_name' => 'Caja',
            'units_per_inner_pack' => 4,
            'pack_unit_name' => 'Bloque',
            'presentation' => 2500,
            'unit_of_measure' => 'g',
            'purchase_cost' => 48.00,
            'unit_cost' => 12.00,
            'sale_price' => 0,
            'no_pvp' => true,
            'requires_cold_chain' => true,
            'min_stock' => 2,
            'reorder_point' => 5,
            'max_stock' => 20,
            'supplier_ids' => [$supplierA->id, $supplierB->id],
            'alternate_barcodes' => [
                ['barcode' => '7509988776656', 'label' => 'Caja x4'],
            ],
        ]);

        $createRes->assertCreated();
        $productId = (int) $createRes->json('product.id');

        // Consultar listado como Admin (con products.view_cost)
        $listAdmin = $this->getJson('/api/products?productId=' . $productId);
        $listAdmin->assertOk();

        $item = $listAdmin->json('data.0');
        $this->assertNotNull($item);
        $this->assertSame('Caja', $item['purchase_unit_name']);
        $this->assertSame('Bloque', $item['pack_unit_name']);
        $this->assertEquals(4.0, (float) $item['units_per_inner_pack']);
        $this->assertEquals(48.0, (float) $item['purchase_cost']);
        $this->assertEqualsCanonicalizing([$supplierA->id, $supplierB->id], $item['supplier_ids']);
        $this->assertEquals(2.0, (float) $item['min_stock']);
        $this->assertEquals(5.0, (float) $item['reorder_point']);
        $this->assertEquals(20.0, (float) $item['max_stock']);
        $this->assertTrue((bool) $item['requires_cold_chain']);
        $this->assertCount(1, $item['alternate_barcodes']);
        $this->assertSame('7509988776656', $item['alternate_barcodes'][0]['barcode']);

        // Consultar listado como Empleado (sin products.view_cost)
        $employee = User::factory()->create([
            'role_id' => 3,
            'is_active' => true,
            'require_2fa' => false,
        ]);
        Sanctum::actingAs($employee);

        $listEmployee = $this->getJson('/api/products?productId=' . $productId);
        $listEmployee->assertOk();
        $employeeItem = $listEmployee->json('data.0');
        $this->assertNull($employeeItem['purchase_cost']);
        $this->assertArrayNotHasKey('unit_cost', $employeeItem);
    }

    public function test_no_pvp_product_keeps_sale_price_zero_on_create_and_update(): void
    {
        $createRes = $this->postJson('/api/products', [
            'name' => 'Aceite Vegetal Bidón',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'unit_cost' => 18.50,
            'sale_price' => 0,
            'no_pvp' => true,
        ]);

        $createRes->assertCreated()
            ->assertJsonPath('product.no_pvp', true);

        $productId = (int) $createRes->json('product.id');
        $product = Product::findOrFail($productId);
        $this->assertEquals(0.0, (float) $product->sale_price);

        // Actualizar costo sin enviar sale_price o enviando 0: no debe autocalcular sale_price
        $updateRes = $this->putJson("/api/products/{$productId}", [
            'unit_cost' => 22.00,
            'sale_price' => 0,
            'no_pvp' => true,
        ]);

        $updateRes->assertOk();
        $product->refresh();
        $this->assertEquals(22.0, (float) $product->unit_cost);
        $this->assertEquals(0.0, (float) $product->sale_price);
        $this->assertTrue((bool) $product->no_pvp);
    }
}
