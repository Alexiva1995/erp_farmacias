<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\BusinessVerticalEnum;
use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Configuration\VerticalPresetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RestaurantProductBlock3Test extends TestCase
{
    use RefreshDatabase;

    private User $adminUser;
    private Category $category;
    private Laboratory $laboratory;
    private Origin $origin;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 1], ['name' => 'Admin']);

        GeneralSetting::firstOrCreate([], [
            'app_name' => 'Test Restaurant',
            'business_type' => 'restaurant',
            'default_currency' => 'USD',
        ]);

        app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::RESTAURANT);

        $this->category = Category::factory()->create();
        $this->laboratory = Laboratory::create(['name' => 'Marca Cocina']);
        $this->origin = Origin::create(['name' => 'Nacional']);

        $this->adminUser = User::factory()->create([
            'role_id' => 1,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($this->adminUser);
    }

    public function test_restaurant_pvp_product_reads_sales_and_price_from_orders_and_returns_empty_used_in_dishes(): void
    {
        $beverage = Product::create([
            'name' => 'Refresco Cola 355ml',
            'category_id' => $this->category->id,
            'laboratory_id' => $this->laboratory->id,
            'origin_id' => $this->origin->id,
            'unit_of_measure' => 'und',
            'presentation' => 1,
            'unit_cost' => 1.00,
            'sale_price' => 3.50,
            'no_pvp' => false,
            'is_active' => 1,
        ]);

        $orderId = DB::table('orders')->insertGetId([
            'client_id' => null,
            'seller_id' => $this->adminUser->id,
            'cash_closing_id' => null,
            'total_amount' => 14.00,
            'money_returns' => 0,
            'currency' => 'USD',
            'order_date' => now()->subHour()->format('Y-m-d H:i:s'),
            'status' => 'Completed',
            'payment_methods' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('order_details')->insert([
            'order_id' => $orderId,
            'product_type' => 'normal',
            'product_id' => $beverage->id,
            'quantity' => 4,
            'price' => 3.50,
            'unit_cost' => 1.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->getJson("/api/products/{$beverage->id}/stats");

        $response->assertOk();
        $data = $response->json('data');

        $this->assertFalse($data['is_ingredient']);
        $this->assertEquals(4.0, $data['total_units_sold']);
        $this->assertNotNull($data['last_sale']);
        $this->assertEquals(3.5, (float) $data['last_sale']['price']);
        $this->assertEquals(4.0, (float) $data['last_sale']['quantity']);
        $this->assertSame([], $data['used_in_dishes']);
    }

    public function test_restaurant_ingredient_reads_consumption_from_inventory_movements_and_lists_used_in_dishes(): void
    {
        $cheese = Product::create([
            'name' => 'Queso Mozzarella',
            'category_id' => $this->category->id,
            'laboratory_id' => $this->laboratory->id,
            'origin_id' => $this->origin->id,
            'unit_of_measure' => 'g',
            'presentation' => 500,
            'unit_cost' => 6.00,
            'sale_price' => 0.00,
            'no_pvp' => true,
            'is_active' => 1,
        ]);

        DB::table('inventory_movements')->insert([
            'product_id' => $cheese->id,
            'movement_type' => 'sale',
            'quantity' => -2,
            'stock_before' => 10,
            'stock_after' => 8,
            'movement_date' => now()->subHour()->format('Y-m-d H:i:s'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $pizzaId = DB::table('dishes')->insertGetId([
            'name' => 'Pizza Margarita',
            'cost_price' => 4.50,
            'cpv' => 4.50,
            'suggested_price' => 12.00,
            'designated_price' => 9.00,
            'percentage_profit' => '2.5',
            'category_id' => $this->category->id,
            'status' => 2, // En revisión (alerta de rentabilidad)
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sauceId = DB::table('dishes')->insertGetId([
            'name' => 'Salsa Blanca Base',
            'cost_price' => 3.00,
            'cpv' => 3.00,
            'suggested_price' => 3.00,
            'designated_price' => 3.00,
            'percentage_profit' => '1',
            'category_id' => $this->category->id,
            'status' => 3, // Sub-receta
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('dish_ingredients')->insert([
            [
                'dish_id' => $pizzaId,
                'product_id' => $cheese->id,
                'portion' => 150.0,
                'designated_cost' => 1.80,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'dish_id' => $sauceId,
                'product_id' => $cheese->id,
                'portion' => 250.0,
                'designated_cost' => 3.00,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $response = $this->getJson("/api/products/{$cheese->id}/stats");

        $response->assertOk();
        $data = $response->json('data');

        $this->assertTrue($data['is_ingredient']);
        $this->assertEquals(2.0, $data['total_units_sold']);
        $this->assertNotNull($data['last_sale']);
        $this->assertEquals(0.0, (float) $data['last_sale']['price']);
        $this->assertEquals(2.0, (float) $data['last_sale']['quantity']);

        $this->assertCount(2, $data['used_in_dishes']);

        $dishesById = collect($data['used_in_dishes'])->keyBy('dish_id');

        $this->assertSame('Pizza Margarita', $dishesById[$pizzaId]['dish_name']);
        $this->assertEquals(150.0, $dishesById[$pizzaId]['quantity']);
        $this->assertSame('g', $dishesById[$pizzaId]['unit_of_measure']);
        $this->assertFalse($dishesById[$pizzaId]['is_sub_recipe']);
        $this->assertTrue($dishesById[$pizzaId]['profitability_alert']);

        $this->assertSame('Salsa Blanca Base', $dishesById[$sauceId]['dish_name']);
        $this->assertEquals(250.0, $dishesById[$sauceId]['quantity']);
        $this->assertSame('g', $dishesById[$sauceId]['unit_of_measure']);
        $this->assertTrue($dishesById[$sauceId]['is_sub_recipe']);
        $this->assertFalse($dishesById[$sauceId]['profitability_alert']);
    }
}
