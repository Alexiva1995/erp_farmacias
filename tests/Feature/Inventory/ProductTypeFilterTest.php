<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\Dish;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductTypeFilterTest extends TestCase
{
    use RefreshDatabase;

    private Product $pvpOnlyProduct;
    private Product $ingredientOnlyProduct;
    private Product $mixedProduct;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 1], ['name' => 'Admin']);

        GeneralSetting::firstOrCreate([], [
            'app_name' => 'Test Restaurant',
            'business_type' => 'restaurant',
            'default_currency' => 'USD',
        ]);

        $user = User::factory()->create([
            'role_id' => 1,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($user);

        $category = Category::factory()->create();
        $laboratory = Laboratory::create(['name' => 'Marca Test']);
        $origin = Origin::create(['name' => 'Nacional']);

        // Producto solo PVP (no_pvp = 0, sin relación en dish_ingredients)
        $this->pvpOnlyProduct = Product::create([
            'name' => 'BEBIDA PVP',
            'category_id' => $category->id,
            'laboratory_id' => $laboratory->id,
            'origin_id' => $origin->id,
            'unit_cost' => 1.00,
            'sale_price' => 2.50,
            'no_pvp' => false,
            'is_active' => 1,
            'is_deleted' => 0,
        ]);

        // Producto solo ingrediente (no_pvp = 1, presente en dish_ingredients)
        $this->ingredientOnlyProduct = Product::create([
            'name' => 'HARINA INGREDIENTE',
            'category_id' => $category->id,
            'laboratory_id' => $laboratory->id,
            'origin_id' => $origin->id,
            'unit_cost' => 2.00,
            'sale_price' => 0.00,
            'no_pvp' => true,
            'is_active' => 1,
            'is_deleted' => 0,
        ]);

        // Producto mixto (no_pvp = 0, presente en dish_ingredients)
        $this->mixedProduct = Product::create([
            'name' => 'QUESO MIXTO',
            'category_id' => $category->id,
            'laboratory_id' => $laboratory->id,
            'origin_id' => $origin->id,
            'unit_cost' => 3.00,
            'sale_price' => 6.00,
            'no_pvp' => false,
            'is_active' => 1,
            'is_deleted' => 0,
        ]);

        $dish = Dish::create([
            'name' => 'Pizza Margarita',
            'cost_price' => 5.00,
            'suggested_price' => 12.00,
            'designated_price' => 12.00,
            'percentage_profit' => '50',
            'category_id' => $category->id,
            'status' => true,
        ]);

        DB::table('dish_ingredients')->insert([
            [
                'dish_id' => $dish->id,
                'product_id' => $this->ingredientOnlyProduct->id,
                'portion' => 0.2500,
                'designated_cost' => 0.50,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'dish_id' => $dish->id,
                'product_id' => $this->mixedProduct->id,
                'portion' => 0.1500,
                'designated_cost' => 0.45,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    public function test_product_type_pvp_filter_returns_only_pvp_products(): void
    {
        $response = $this->getJson('/api/products?productType=pvp');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($this->pvpOnlyProduct->id, $ids);
        $this->assertContains($this->mixedProduct->id, $ids);
        $this->assertNotContains($this->ingredientOnlyProduct->id, $ids);
    }

    public function test_product_type_ingredients_filter_returns_only_ingredient_products(): void
    {
        $response = $this->getJson('/api/products?productType=ingredients');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertContains($this->ingredientOnlyProduct->id, $ids);
        $this->assertContains($this->mixedProduct->id, $ids);
        $this->assertNotContains($this->pvpOnlyProduct->id, $ids);
    }

    public function test_product_type_mixed_filter_returns_only_mixed_products(): void
    {
        $response = $this->getJson('/api/products?productType=mixed');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertSame([$this->mixedProduct->id], $ids);
    }

    public function test_restaurant_type_filter_remains_backwards_compatible(): void
    {
        $response = $this->getJson('/api/products?restaurantType=mixed');

        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertSame([$this->mixedProduct->id], $ids);
    }
}
