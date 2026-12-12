<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Origin;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PharmacyProductBlock3Test extends TestCase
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
            'sale_price' => 18.00,
            'iva' => false,
            'no_pvp' => false,
            'is_active' => 1,
            'is_pending_approval' => false,
        ], $overrides));
    }

    public function test_pharmacy_advanced_filters_and_no_sales_days_detector(): void
    {
        $seller = $this->actingAsRole(1);

        $coldAndLowReorder = $this->makeProduct([
            'name' => 'Insulina Refrigerada',
            'requires_cold_chain' => true,
            'is_chronic' => true,
            'reorder_point' => 10,
            'is_active' => 1,
        ]);
        ProductLot::create([
            'product_id' => $coldAndLowReorder->id,
            'lot_number' => 'LOT-C1',
            'quantity' => 4,
            'unit_cost' => 10.00,
            'expiration_date' => now()->addMonths(8)->format('Y-m-d'),
        ]);

        $recentSellerProduct = $this->makeProduct([
            'name' => 'Producto Alta Rotación',
            'reorder_point' => 5,
            'is_active' => 1,
        ]);
        ProductLot::create([
            'product_id' => $recentSellerProduct->id,
            'lot_number' => 'LOT-R1',
            'quantity' => 20,
            'unit_cost' => 5.00,
            'expiration_date' => now()->addMonths(12)->format('Y-m-d'),
        ]);

        $inactiveProduct = $this->makeProduct([
            'name' => 'Producto Inactivo',
            'is_active' => 0,
        ]);

        // Registrar venta reciente (hace 5 días) solo para $recentSellerProduct
        $recentOrder = Order::create([
            'seller_id' => $seller->id,
            'total_amount' => 18.00,
            'money_returns' => 0,
            'currency' => 'USD',
            'status' => Order::COMPLETED,
            'order_date' => now()->subDays(5),
        ]);
        OrderDetail::create([
            'order_id' => $recentOrder->id,
            'product_type' => 'normal',
            'product_id' => $recentSellerProduct->id,
            'quantity' => 1,
            'price' => 18.00,
            'unit_cost' => 5.00,
        ]);

        // Registrar venta vieja (hace 120 días) para $coldAndLowReorder (sigue siendo "hueso" en 90d)
        $oldOrder = Order::create([
            'seller_id' => $seller->id,
            'total_amount' => 18.00,
            'money_returns' => 0,
            'currency' => 'USD',
            'status' => Order::COMPLETED,
            'order_date' => now()->subDays(120),
        ]);
        OrderDetail::create([
            'order_id' => $oldOrder->id,
            'product_type' => 'normal',
            'product_id' => $coldAndLowReorder->id,
            'quantity' => 1,
            'price' => 18.00,
            'unit_cost' => 10.00,
        ]);

        // low_reorder=1
        $lowIds = collect($this->getJson('/api/products?low_reorder=1')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$coldAndLowReorder->id], $lowIds);

        // requires_cold_chain=1
        $coldIds = collect($this->getJson('/api/products?requires_cold_chain=1')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$coldAndLowReorder->id], $coldIds);

        // is_chronic=1
        $chronicIds = collect($this->getJson('/api/products?is_chronic=1')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$coldAndLowReorder->id], $chronicIds);

        // is_active=0
        $inactiveIds = collect($this->getJson('/api/products?is_active=0')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$inactiveProduct->id], $inactiveIds);

        // no_sales_days=90 (solo $coldAndLowReorder: activo, con stock > 0, sin ventas en últimos 90d)
        $boneIds = collect($this->getJson('/api/products?no_sales_days=90')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$coldAndLowReorder->id], $boneIds);
    }

    public function test_kpis_endpoint_returns_counts_and_respects_view_cost_permission(): void
    {
        // Producto 1: activo, stock 10 * costo 5.00 = 50.00, vence en 30 días, bajo reorden (10 <= 15)
        $p1 = $this->makeProduct([
            'unit_cost' => 5.00,
            'reorder_point' => 15,
            'is_active' => 1,
        ]);
        ProductLot::create([
            'product_id' => $p1->id,
            'lot_number' => 'LOT-K1',
            'quantity' => 10,
            'unit_cost' => 5.00,
            'expiration_date' => now()->addDays(30)->format('Y-m-d'),
        ]);

        // Producto 2: activo, sin stock (0), sin reorden
        $p2 = $this->makeProduct([
            'unit_cost' => 8.00,
            'reorder_point' => null,
            'is_active' => 1,
        ]);

        // Producto 3: inactivo (is_active = 0), stock 2 * costo 12.00 = 24.00, vence en 180 días
        $p3 = $this->makeProduct([
            'unit_cost' => 12.00,
            'reorder_point' => 5,
            'is_active' => 0,
        ]);
        ProductLot::create([
            'product_id' => $p3->id,
            'lot_number' => 'LOT-K3',
            'quantity' => 2,
            'unit_cost' => 12.00,
            'expiration_date' => now()->addDays(180)->format('Y-m-d'),
        ]);

        // Admin (rol 1, con products.view_cost) ve inventory_value = 50 + 24 = 74.00
        $this->actingAsRole(1);
        $adminRes = $this->getJson('/api/products/kpis')->assertOk();
        $adminRes->assertJsonPath('data.active_skus', 2)
            ->assertJsonPath('data.out_of_stock', 1)
            ->assertJsonPath('data.expiring_soon', 1)
            ->assertJsonPath('data.low_reorder', 2);
        $this->assertSame(74.0, (float) $adminRes->json('data.inventory_value'));

        // Empleado (rol 3, sin products.view_cost) recibe inventory_value = null
        $this->actingAsRole(3);
        $empRes = $this->getJson('/api/products/kpis')->assertOk();
        $empRes->assertJsonPath('data.active_skus', 2)
            ->assertJsonPath('data.inventory_value', null);
    }
}
