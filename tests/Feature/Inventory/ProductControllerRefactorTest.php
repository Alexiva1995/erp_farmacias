<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductControllerRefactorTest extends TestCase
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
        $this->laboratory = Laboratory::create(['name' => 'Lab Test']);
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
            'active_ingredient' => 'Ibuprofeno',
            'barcode' => '750' . random_int(100000000, 999999999),
            'category_id' => $this->category->id,
            'laboratory_id' => $this->laboratory->id,
            'origin_id' => $this->origin->id,
            'unit_cost' => 12.50,
            'sale_price' => 20.00,
            'iva' => false,
            'no_pvp' => false,
            'is_active' => 1,
            'is_deleted' => 0,
        ], $overrides));
    }

    public function test_store_update_restore_and_search_by_barcode_use_product_resource_and_respect_cost_visibility(): void
    {
        // Rol 2 (Supervisor): puede crear/editar/ver, pero NO tiene products.view_cost
        $this->actingAsRole(2);

        $storePayload = [
            'name' => 'Acetaminofen 500mg',
            'active_ingredient' => 'Acetaminofen',
            'barcode' => '7701234567890',
            'category_id' => $this->category->id,
            'laboratory_id' => $this->laboratory->id,
            'origin_id' => $this->origin->id,
        ];

        $storeRes = $this->postJson('/api/products', $storePayload);
        $storeRes->assertStatus(201)
            ->assertJsonStructure([
                'message',
                'product' => ['id', 'name', 'active_ingredient', 'barcode', 'sale_price', 'is_active'],
            ])
            ->assertJsonMissingPath('product.unit_cost');

        $productId = (int) $storeRes->json('product.id');

        $updateRes = $this->putJson("/api/products/{$productId}", [
            'name' => 'Acetaminofen 500mg Actualizado',
            'active_ingredient' => 'Acetaminofen',
            'category_id' => $this->category->id,
            'laboratory_id' => $this->laboratory->id,
            'origin_id' => $this->origin->id,
        ]);
        $updateRes->assertStatus(200)
            ->assertJsonPath('product.name', 'ACETAMINOFEN 500MG ACTUALIZADO')
            ->assertJsonMissingPath('product.unit_cost');

        $searchRes = $this->getJson('/api/products/search-by-barcode?barcode=7701234567890');
        $searchRes->assertStatus(200)
            ->assertJsonStructure([
                'data' => ['id', 'name', 'barcode', 'laboratory', 'origin', 'category'],
                'message',
            ])
            ->assertJsonMissingPath('data.unit_cost');

        // Rol 1 (Admin): tiene products.view_cost y puede restaurar
        $this->actingAsRole(1);
        $product = Product::findOrFail($productId);
        $product->update(['unit_cost' => 15.75]);

        $searchAdminRes = $this->getJson('/api/products/search-by-barcode?barcode=7701234567890');
        $searchAdminRes->assertStatus(200)
            ->assertJsonPath('data.unit_cost', 15.75);

        $this->deleteJson("/api/products/{$productId}")->assertStatus(204);

        $restoreRes = $this->postJson("/api/products/{$productId}/restore");
        $restoreRes->assertStatus(200)
            ->assertJsonStructure([
                'message',
                'product' => ['id', 'name', 'unit_cost', 'is_active'],
            ])
            ->assertJsonPath('product.id', $productId)
            ->assertJsonPath('product.unit_cost', 15.75);
    }

    public function test_bulk_actions_and_toggle_active_delegate_to_service(): void
    {
        $this->actingAsRole(1);

        $newCategory = Category::factory()->create();
        $newLaboratory = Laboratory::create(['name' => 'Nuevo Lab']);

        $p1 = $this->makeProduct(['is_active' => 1]);
        $p2 = $this->makeProduct(['is_active' => 0]);

        $this->postJson('/api/products/bulk-actions', [
            'ids' => [$p1->id, $p2->id],
            'action' => 'change-category',
            'value' => $newCategory->id,
        ])->assertStatus(200)->assertJsonStructure(['message']);

        $this->assertDatabaseHas('products', ['id' => $p1->id, 'category_id' => $newCategory->id]);
        $this->assertDatabaseHas('products', ['id' => $p2->id, 'category_id' => $newCategory->id]);

        $this->postJson('/api/products/bulk-actions', [
            'ids' => [$p1->id, $p2->id],
            'action' => 'change-laboratory',
            'value' => $newLaboratory->id,
        ])->assertStatus(200);

        $this->assertDatabaseHas('products', ['id' => $p1->id, 'laboratory_id' => $newLaboratory->id]);

        $this->postJson('/api/products/bulk-actions', [
            'ids' => [$p1->id, $p2->id],
            'action' => 'toggle-active',
        ])->assertStatus(200);

        $this->assertEquals(0, (int) $p1->fresh()->is_active);
        $this->assertEquals(1, (int) $p2->fresh()->is_active);

        $toggleSingle = $this->postJson("/api/products/{$p1->id}/toggle-active");
        $toggleSingle->assertStatus(200)
            ->assertJsonPath('is_active', true);

        $this->postJson('/api/products/bulk-actions', [
            'ids' => [$p1->id, $p2->id],
            'action' => 'delete',
        ])->assertStatus(200);

        $this->assertSoftDeleted('products', ['id' => $p1->id]);
        $this->assertSoftDeleted('products', ['id' => $p2->id]);
    }

    public function test_get_stock_next_lot_number_and_autocomplete_keep_expected_json_structures(): void
    {
        $this->actingAsRole(1);

        $product = $this->makeProduct(['name' => 'Amoxicilina 500mg']);
        $subRecipe = $this->makeProduct(['name' => 'Base Salsa', 'is_sub_recipe' => true]);

        ProductLot::create([
            'product_id' => $product->id,
            'lot_number' => '10',
            'expiration_date' => now()->addMonths(6)->format('Y-m-d'),
            'quantity' => -3,
            'unit_cost' => 5.0,
        ]);

        ProductLot::create([
            'product_id' => $product->id,
            'lot_number' => 'LOT-ABC',
            'expiration_date' => now()->addMonths(8)->format('Y-m-d'),
            'quantity' => 1,
            'unit_cost' => 5.0,
        ]);

        $stockRes = $this->getJson("/api/products/{$product->id}/stock");
        $stockRes->assertStatus(200)
            ->assertJson([
                'stock' => 0.0,
                'raw_stock' => -2.0,
            ]);

        $nextLotRes = $this->getJson("/api/products/{$product->id}/next-lot-number");
        $nextLotRes->assertStatus(200)
            ->assertJson([
                'success' => true,
                'next_lot_number' => '11',
            ]);

        $autoRes = $this->getJson('/api/products/autocomplete?q=Amoxicilina');
        $autoRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonStructure([
                'success',
                'data' => [
                    '*' => [
                        'id',
                        'is_base_dish',
                        'is_sub_recipe',
                        'name',
                        'presentation',
                        'unit_of_measure',
                        'sale_price',
                        'unit_cost',
                        'lots',
                    ],
                ],
                'total',
                'message',
            ]);

        $autoWithSubRes = $this->getJson('/api/products/autocomplete?include_sub_recipes=1');
        $autoWithSubRes->assertStatus(200)
            ->assertJsonPath('success', true);
        $ids = collect($autoWithSubRes->json('data'))->pluck('id')->all();
        $this->assertContains($subRecipe->id, $ids);
    }
}
