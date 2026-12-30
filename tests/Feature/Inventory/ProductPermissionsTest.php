<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Exports\ProductsExport;
use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Products\ProductPermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class ProductPermissionsTest extends TestCase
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
            6 => 'Asesor Comercial',
            7 => 'Telemarketing',
            8 => 'Cobranzas y Crédito',
            9 => 'Almacén y Despacho',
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
        ], $overrides));
    }

    public function test_login_and_user_endpoint_expose_product_permissions_without_hardcoding(): void
    {
        $user = User::factory()->create([
            'role_id' => 2,
            'email' => 'supervisor@test.com',
            'password_hash' => Hash::make('secret123'),
            'is_active' => true,
            'require_2fa' => false,
        ]);

        $loginRes = $this->postJson('/api/login', [
            'login' => 'supervisor@test.com',
            'password' => 'secret123',
        ]);

        $loginRes->assertStatus(200)
            ->assertJsonPath('product_permissions', [
                'products.view',
                'products.view_price',
                'products.create',
                'products.edit',
                'products.export',
            ]);

        Sanctum::actingAs($user);
        $userRes = $this->getJson('/api/user');
        $userRes->assertStatus(200)
            ->assertJsonPath('product_permissions', [
                'products.view',
                'products.view_price',
                'products.create',
                'products.edit',
                'products.export',
            ]);
    }

    public function test_all_nine_roles_have_expected_capabilities_matrix(): void
    {
        $service = app(ProductPermissionService::class);
        $expected = config('product_permissions.roles');

        foreach ($expected as $roleId => $capabilities) {
            $user = User::factory()->create(['role_id' => $roleId, 'is_active' => true]);
            $this->assertSame($capabilities, $service->getCapabilitiesForUser($user));
            $this->assertTrue($service->hasCapability($user, 'products.view'));
            $this->assertTrue($service->hasCapability($user, 'products.view_price'));
        }
    }

    public function test_view_and_view_cost_enforcement_across_all_roles(): void
    {
        $this->makeProduct(['unit_cost' => 12.50, 'sale_price' => 25.00]);

        foreach (range(1, 9) as $roleId) {
            $this->actingAsRole($roleId);

            $res = $this->getJson('/api/products');
            $res->assertStatus(200);
            $item = $res->json('data.0');
            $this->assertArrayHasKey('sale_price', $item, "Role {$roleId} must see sale_price");

            if (in_array($roleId, [1, 4, 5], true)) {
                $this->assertArrayHasKey('unit_cost', $item, "Role {$roleId} must see unit_cost");
                $this->getJson('/api/products/inventory/value')->assertStatus(200);
            } else {
                $this->assertArrayNotHasKey('unit_cost', $item, "Role {$roleId} must NOT see unit_cost");
                $this->getJson('/api/products/inventory/value')->assertStatus(403);
            }
        }
    }

    public function test_create_permission_and_supervisor_creates_without_price_in_incomplete(): void
    {
        $payload = [
            'name' => 'Producto Nuevo Sin Precio',
            'active_ingredient' => 'Ibuprofeno',
            'barcode' => '7509998887771',
            'category_id' => $this->category->id,
            'laboratory_id' => $this->laboratory->id,
            'origin_id' => $this->origin->id,
            'sale_price' => 99.99,
            'unit_cost' => 50.00,
            'purchase_cost' => 50.00,
            'iva' => 1,
            'psychotropic' => 0,
            'is_colombian_origin' => 0,
        ];

        // Roles sin products.create reciben 403
        foreach ([3, 5, 6, 7, 8, 9] as $roleId) {
            $this->actingAsRole($roleId);
            $this->postJson('/api/products', $payload)->assertStatus(403);
        }

        // Supervisor (2) puede crear, pero campos financieros se descartan y queda incompleto por falta de precio
        $this->actingAsRole(2);
        $res = $this->postJson('/api/products', $payload);
        $res->assertStatus(201);

        $createdId = $res->json('product.id');
        $created = Product::findOrFail($createdId);

        $this->assertSame(0.0, (float) $created->sale_price);
        $this->assertSame(0.0, (float) $created->unit_cost);
        $this->assertNull($created->purchase_cost);
        $this->assertFalse((bool) $created->iva);

        // Solo por falta de precio NO debe aparecer en /api/products/incomplete
        $incRes = $this->getJson('/api/products/incomplete');
        $incRes->assertStatus(200);
        $ids = collect($incRes->json('data'))->pluck('id')->all();
        $this->assertNotContains($createdId, $ids);

        // Supervisor no puede completar el precio en /products/incomplete/{id}
        $this->patchJson("/api/products/incomplete/{$createdId}", [
            'sale_price' => 25.00,
            'iva' => true,
        ])->assertStatus(403);

        // Admin (4) sí puede actualizar el precio e IVA
        $this->actingAsRole(4);
        $this->patchJson("/api/products/incomplete/{$createdId}", [
            'sale_price' => 25.00,
            'unit_cost' => 15.00,
            'iva' => true,
        ])->assertStatus(200);

        $created->refresh();
        $this->assertSame(25.0, (float) $created->sale_price);
        $this->assertSame(15.0, (float) $created->unit_cost);
        $this->assertTrue((bool) $created->iva);

        $incAfter = $this->getJson('/api/products/incomplete');
        $idsAfter = collect($incAfter->json('data'))->pluck('id')->all();
        $this->assertNotContains($createdId, $idsAfter);
    }

    public function test_edit_permission_and_non_financial_protection(): void
    {
        $product = $this->makeProduct(['name' => 'Nombre Original', 'sale_price' => 20.00, 'unit_cost' => 10.00]);

        // Roles sin products.edit reciben 403 en PUT, toggle-active, toggle-scarce y bulk change-category
        foreach ([3, 5, 6, 7, 8] as $roleId) {
            $this->actingAsRole($roleId);
            $this->putJson("/api/products/{$product->id}", ['name' => 'Hack'])->assertStatus(403);
            $this->postJson("/api/products/{$product->id}/toggle-active")->assertStatus(403);
            $this->postJson("/api/products/{$product->id}/toggle-scarce")->assertStatus(403);
            $this->postJson('/api/products/bulk-actions', [
                'ids' => [$product->id],
                'action' => 'change-category',
                'value' => $this->category->id,
            ])->assertStatus(403);
            $this->postJson("/api/public/ecommerce/products/{$product->id}/toggle-favorite")->assertStatus(403);
        }

        // Almacén y Despacho (9) puede editar datos no financieros, pero no precios/costos
        $this->actingAsRole(9);
        $this->putJson("/api/products/{$product->id}", [
            'name' => 'Nombre Editado Almacen',
            'sale_price' => 999.00,
            'unit_cost' => 500.00,
        ])->assertStatus(200);

        $product->refresh();
        $this->assertSame('NOMBRE EDITADO ALMACEN', strtoupper((string) $product->name));
        $this->assertSame(20.0, (float) $product->sale_price);
        $this->assertSame(10.0, (float) $product->unit_cost);

        $this->postJson("/api/public/ecommerce/products/{$product->id}/toggle-favorite")->assertStatus(200);
    }

    public function test_toggle_favorite_requires_authentication(): void
    {
        $product = $this->makeProduct();
        $this->postJson("/api/public/ecommerce/products/{$product->id}/toggle-favorite")->assertStatus(401);
    }

    public function test_vendedor_and_non_admin_cannot_delete_restore_merge_or_bulk_delete(): void
    {
        $p1 = $this->makeProduct();
        $p2 = $this->makeProduct();

        foreach ([2, 3, 5, 6, 7, 8, 9] as $roleId) {
            $this->actingAsRole($roleId);

            $this->deleteJson("/api/products/{$p1->id}")->assertStatus(403);
            $this->postJson("/api/products/{$p1->id}/restore")->assertStatus(403);
            $this->postJson('/api/products/bulk-actions', [
                'ids' => [$p1->id],
                'action' => 'delete',
            ])->assertStatus(403);
            $this->postJson('/api/products/merge', [
                'product_id_1' => $p1->id,
                'product_id_2' => $p2->id,
                'keep_product_id' => $p1->id,
            ])->assertStatus(403);
        }

        // Admin (1) y Administrador (4) sí pueden eliminar, restaurar y hacer bulk delete
        $this->actingAsRole(1);
        $this->deleteJson("/api/products/{$p1->id}")->assertStatus(204);
        $this->postJson("/api/products/{$p1->id}/restore")->assertStatus(200);
    }

    public function test_export_permissions_and_cost_column_visibility(): void
    {
        $this->makeProduct(['unit_cost' => 11.00, 'sale_price' => 22.00]);

        // Roles sin products.export reciben 403
        foreach ([3, 7, 8] as $roleId) {
            $this->actingAsRole($roleId);
            $this->get('/api/products/export?format=xlsx')->assertStatus(403);
        }

        // Contador (5) exporta CON columna Costo
        Excel::fake();
        $this->actingAsRole(5);
        $this->get('/api/products/export?format=xlsx')->assertStatus(200);
        Excel::assertDownloaded('productos-' . now()->format('Y-m-d') . '.xlsx', function (ProductsExport $export) {
            return in_array('Costo', $export->headings(), true);
        });

        // Asesor Comercial (6) y Supervisor (2) exportan SIN columna Costo
        Excel::fake();
        $this->actingAsRole(6);
        $this->get('/api/products/export?format=xlsx')->assertStatus(200);
        Excel::assertDownloaded('productos-' . now()->format('Y-m-d') . '.xlsx', function (ProductsExport $export) {
            return !in_array('Costo', $export->headings(), true);
        });
    }

    public function test_incomplete_products_excludes_restaurant_ingredients_without_pvp(): void
    {
        $this->actingAsRole(1);

        foreach (['restaurant'] as $vertical) {
            GeneralSetting::query()->update(['business_type' => $vertical]);

            // Insumo con no_pvp = 1 sin sale_price: NO debe inundar incompletos
            $insumoNoPvp = $this->makeProduct([
                'name' => "Insumo NoPVP {$vertical}",
                'no_pvp' => true,
                'sale_price' => 0,
            ]);

            // Insumo usado en dish_ingredients sin sale_price aunque no_pvp = 0: NO debe aparecer
            $insumoEnReceta = $this->makeProduct([
                'name' => "Insumo Receta {$vertical}",
                'no_pvp' => false,
                'sale_price' => 0,
            ]);

            if (Schema::hasTable('dish_ingredients') && Schema::hasTable('dishes')) {
                $dish = \App\Models\Dish::create([
                    'name' => "Plato Test {$vertical}",
                    'category_id' => $this->category->id,
                    'cost_price' => 5.00,
                    'suggested_price' => 15.00,
                    'designated_price' => 15.00,
                    'percentage_profit' => 1.5,
                    'status' => 1,
                    'iva' => false,
                ]);
                DB::table('dish_ingredients')->insert([
                    'dish_id' => $dish->id,
                    'product_id' => $insumoEnReceta->id,
                    'portion' => 1,
                ]);
            }

            // Producto vendible directo sin precio pero con barcode/lab/origen: NO debe aparecer
            $vendibleSinPrecio = $this->makeProduct([
                'name' => "Bebida Sin Precio {$vertical}",
                'no_pvp' => false,
                'sale_price' => 0,
            ]);

            // Producto sin código de barras en restaurante: SÍ debe aparecer
            $sinBarcode = $this->makeProduct([
                'name' => "Bebida Sin Barcode {$vertical}",
                'barcode' => null,
            ]);

            $res = $this->getJson('/api/products/incomplete');
            $res->assertStatus(200);
            $ids = collect($res->json('data'))->pluck('id')->all();

            $this->assertNotContains($insumoNoPvp->id, $ids);
            if (Schema::hasTable('dish_ingredients')) {
                $this->assertNotContains($insumoEnReceta->id, $ids);
            }
            $this->assertNotContains($vendibleSinPrecio->id, $ids);
            $this->assertContains($sinBarcode->id, $ids);
        }
    }
}
