<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Http\Controllers\Api\ProductController;
use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductTransversalFixesTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;
    private Laboratory $laboratory;
    private Origin $origin;

    protected function setUp(): void
    {
        parent::setUp();

        $roles = [
            1 => 'Admin',
            2 => 'Supervisor',
            3 => 'Empleado',
            4 => 'Administrador',
            5 => 'Contador',
        ];

        foreach ($roles as $id => $name) {
            Role::firstOrCreate(['id' => $id], ['name' => $name]);
        }

        GeneralSetting::firstOrCreate([], [
            'app_name' => 'Test Pharmacy',
            'business_type' => 'pharmacy',
            'default_currency' => 'USD',
        ]);

        $this->category = Category::factory()->create();
        $this->laboratory = Laboratory::create(['name' => 'Lab Alfa']);
        $this->origin = Origin::create(['name' => 'Nacional']);
    }

    private function actingAsRole(int $roleId): User
    {
        $user = User::factory()->create([
            'role_id' => $roleId,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($user);

        return $user;
    }

    private function makeProduct(array $overrides = []): Product
    {
        return Product::create(array_merge([
            'name' => 'Producto Test ' . uniqid(),
            'active_ingredient' => 'Paracetamol',
            'barcode' => '750' . random_int(100000000, 999999999),
            'category_id' => $this->category->id,
            'laboratory_id' => $this->laboratory->id,
            'origin_id' => $this->origin->id,
            'unit_cost' => 10.00,
            'sale_price' => 18.00,
            'iva' => false,
            'no_pvp' => false,
            'is_active' => 1,
            'is_pending_approval' => false,
        ], $overrides));
    }

    public function test_role_with_only_edit_price_can_update_sale_price_and_cannot_modify_other_fields(): void
    {
        // Configurar rol 5 en memoria con únicamente permiso granular de precios (sin products.edit)
        config()->set('product_permissions.roles.5', [
            'products.view',
            'products.view_price',
            'products.edit_price',
        ]);

        $otherLab = Laboratory::create(['name' => 'Lab Beta']);
        $product = $this->makeProduct([
            'name' => 'NOMBRE ORIGINAL',
            'description' => 'Descripción original',
            'barcode' => '7500001112223',
            'laboratory_id' => $this->laboratory->id,
            'sale_price' => 15.00,
            'unit_cost' => 8.00,
        ]);

        $this->actingAsRole(5);

        $response = $this->putJson("/api/products/{$product->id}", [
            'sale_price' => 24.50,
            'name' => 'NOMBRE HACKEADO',
            'description' => 'Descripción hackeada',
            'barcode' => '7509998887776',
            'laboratory_id' => $otherLab->id,
        ]);

        $response->assertStatus(200);

        $product->refresh();
        $this->assertSame(24.5, (float) $product->sale_price);
        $this->assertSame('NOMBRE ORIGINAL', $product->name);
        $this->assertSame('Descripción original', $product->description);
        $this->assertSame('7500001112223', $product->barcode);
        $this->assertSame($this->laboratory->id, $product->laboratory_id);
    }

    public function test_sorting_by_laboratory_keeps_products_without_laboratory_visible(): void
    {
        $this->actingAsRole(1);

        $withLab = $this->makeProduct([
            'name' => 'Producto Con Lab',
            'laboratory_id' => $this->laboratory->id,
        ]);

        $withoutLab = $this->makeProduct([
            'name' => 'Producto Sin Lab',
            'laboratory_id' => null,
        ]);

        $response = $this->getJson('/api/products?sortBy=laboratory&orderBy=asc&itemsPerPage=20');

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($withLab->id, $ids);
        $this->assertContains($withoutLab->id, $ids);
    }

    public function test_toggle_scarce_product_does_not_flush_unrelated_cache_keys(): void
    {
        $this->actingAsRole(1);

        $product = $this->makeProduct(['is_scarce' => false]);

        Cache::put('unrelated_key', 'ok', 60);
        Cache::put('all_products_id_name_name_ASC', ['cached'], 60);

        $response = $this->postJson("/api/products/{$product->id}/toggle-scarce");

        $response->assertStatus(200)
            ->assertJsonPath('is_scarce', true);

        $this->assertSame('ok', Cache::get('unrelated_key'));
        $this->assertNull(Cache::get('all_products_id_name_name_ASC'));
    }

    public function test_barcode_endpoint_resolves_product_and_variant_barcodes(): void
    {
        $this->actingAsRole(1);

        $product = $this->makeProduct([
            'name' => 'Labial Mate',
            'barcode' => '7501112223334',
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'LAB-ROJO-01',
            'barcode' => '7509990001112',
            'attribute_type' => 'shade',
            'attribute_value' => 'Rojo Intenso',
            'color_hex' => '#CC0000',
            'price_modifier' => 1.50,
            'stock' => 5,
            'is_active' => true,
        ]);

        // Coincidencia directa por products.barcode
        $this->getJson('/api/barcode/7501112223334')
            ->assertStatus(200)
            ->assertJsonPath('id', $product->id);

        // Coincidencia por product_variants.barcode
        $this->getJson('/api/barcode/7509990001112')
            ->assertStatus(200)
            ->assertJsonPath('id', $product->id)
            ->assertJsonPath('matched_variant_id', $variant->id)
            ->assertJsonPath('matched_variant.barcode', '7509990001112');

        // Código inexistente devuelve 404
        $this->getJson('/api/barcode/7500000000000')
            ->assertStatus(404);
    }

    public function test_items_per_page_negative_one_respects_safe_limit(): void
    {
        $this->actingAsRole(1);

        $totalToInsert = ProductController::MAX_ITEMS_PER_PAGE + 15;
        $now = now();
        $rows = [];

        for ($i = 1; $i <= $totalToInsert; $i++) {
            $rows[] = [
                'name' => sprintf('PRODUCTO LIMITE %04d', $i),
                'barcode' => sprintf('750888%07d', $i),
                'category_id' => $this->category->id,
                'laboratory_id' => $this->laboratory->id,
                'origin_id' => $this->origin->id,
                'unit_cost' => 5.00,
                'sale_price' => 10.00,
                'iva' => 0,
                'no_pvp' => 0,
                'is_active' => 1,
                'is_pending_approval' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('products')->insert($chunk);
        }

        $response = $this->getJson('/api/products?itemsPerPage=-1');

        $response->assertStatus(200);
        $this->assertCount(ProductController::MAX_ITEMS_PER_PAGE, $response->json('data'));
        $this->assertSame($totalToInsert, $response->json('total'));
    }
}
