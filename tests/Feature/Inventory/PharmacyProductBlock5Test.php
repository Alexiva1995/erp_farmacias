<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Product;
use App\Models\ProductPriceHistory;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PharmacyProductBlock5Test extends TestCase
{
    use RefreshDatabase;

    private Category $category;
    private Laboratory $laboratory;
    private Origin $origin;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 1], ['name' => 'Admin']);
        Role::firstOrCreate(['id' => 3], ['name' => 'Empleado']);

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
            'sale_price' => 20.00,
            'iva' => false,
            'no_pvp' => false,
            'is_active' => 1,
            'is_pending_approval' => false,
        ], $overrides));
    }

    public function test_updating_cost_or_price_creates_history_and_name_only_does_not(): void
    {
        $admin = $this->actingAsRole(1);
        $product = $this->makeProduct([
            'name' => 'LOSARTAN 50MG',
            'unit_cost' => 10.00,
            'sale_price' => 20.00,
        ]);

        // Editar solo nombre (PUT parcial sin unit_cost ni sale_price) debe mantener sale_price intacto y crear 0 registros
        $this->putJson("/api/products/{$product->id}", [
            'name' => 'LOSARTAN 50MG CAJA X30',
        ])->assertOk()
            ->assertJsonPath('product.sale_price', 20);

        $product->refresh();
        $this->assertSame(20.0, (float) $product->sale_price);
        $this->assertSame(0, ProductPriceHistory::where('product_id', $product->id)->count());

        // Editar unit_cost y sale_price SÍ debe crear 1 registro
        $this->putJson("/api/products/{$product->id}", [
            'unit_cost' => 12.00,
            'sale_price' => 25.00,
        ])->assertOk();

        $this->assertSame(1, ProductPriceHistory::where('product_id', $product->id)->count());

        $history = ProductPriceHistory::where('product_id', $product->id)->first();
        $this->assertSame($admin->id, $history->user_id);
        $this->assertSame(10.0, (float) $history->old_unit_cost);
        $this->assertSame(12.0, (float) $history->new_unit_cost);
        $this->assertSame(20.0, (float) $history->old_sale_price);
        $this->assertSame(25.0, (float) $history->new_sale_price);
        $this->assertSame('manual', $history->source);
    }

    public function test_price_history_endpoint_enforces_cost_and_price_permissions(): void
    {
        $this->actingAsRole(1);
        $product = $this->makeProduct([
            'unit_cost' => 10.00,
            'sale_price' => 20.00,
        ]);

        $this->putJson("/api/products/{$product->id}", [
            'unit_cost' => 12.00,
            'sale_price' => 24.00,
        ])->assertOk();

        // 1. Admin (con view_cost y view_price) recibe costos, precios y márgenes
        $adminRes = $this->getJson("/api/products/{$product->id}/price-history")->assertOk();
        $adminRes->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.old_unit_cost', 10)
            ->assertJsonPath('data.0.new_unit_cost', 12)
            ->assertJsonPath('data.0.old_sale_price', 20)
            ->assertJsonPath('data.0.new_sale_price', 24)
            ->assertJsonPath('data.0.margin_before', 50)
            ->assertJsonPath('data.0.margin_after', 50);

        // 2. Rol con view_price pero SIN view_cost
        config()->set('product_permissions.roles.3', [
            'products.view',
            'products.view_price',
        ]);
        $this->actingAsRole(3);

        $priceOnlyRes = $this->getJson("/api/products/{$product->id}/price-history")->assertOk();
        $priceOnlyRes->assertJsonPath('data.0.old_unit_cost', null)
            ->assertJsonPath('data.0.new_unit_cost', null)
            ->assertJsonPath('data.0.cost_diff_pct', null)
            ->assertJsonPath('data.0.margin_before', null)
            ->assertJsonPath('data.0.margin_after', null)
            ->assertJsonPath('data.0.old_sale_price', 20)
            ->assertJsonPath('data.0.new_sale_price', 24);

        // 3. Rol SIN view_price ni view_cost
        config()->set('product_permissions.roles.3', [
            'products.view',
        ]);

        $noFinancialRes = $this->getJson("/api/products/{$product->id}/price-history")->assertOk();
        $noFinancialRes->assertJsonPath('data.0.old_unit_cost', null)
            ->assertJsonPath('data.0.new_unit_cost', null)
            ->assertJsonPath('data.0.old_sale_price', null)
            ->assertJsonPath('data.0.new_sale_price', null)
            ->assertJsonPath('data.0.price_diff_pct', null);
    }
}
