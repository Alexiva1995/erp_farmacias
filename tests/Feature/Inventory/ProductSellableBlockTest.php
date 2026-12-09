<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\Client;
use App\Models\ExchangeRate;
use App\Models\GeneralSetting;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductSellableBlockTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Client $client;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 1], ['name' => 'Admin']);
        $this->user = User::factory()->create([
            'role_id' => 1,
            'is_active' => true,
        ]);
        Sanctum::actingAs($this->user);

        GeneralSetting::firstOrCreate([], [
            'app_name' => 'Test Pharmacy',
            'business_type' => 'pharmacy',
            'default_currency' => 'USD',
        ]);

        ExchangeRate::create(['currency_code' => 'USD', 'rate' => 1.0, 'source' => 'test']);
        ExchangeRate::create(['currency_code' => 'BS', 'rate' => 36.0, 'source' => 'test']);

        $this->category = Category::factory()->create();

        $this->client = Client::create([
            'name' => 'Cliente Test',
            'identification' => 'V12345678',
            'email' => 'cliente@test.com',
            'phone' => '04141234567',
            'address' => 'Dirección Test',
            'credit_limit_usd' => 1000,
            'credit_days' => 30,
        ]);
    }

    private function makeProductWithLot(array $overrides = []): Product
    {
        $product = Product::create(array_merge([
            'name' => 'Producto Test ' . uniqid(),
            'barcode' => '750' . random_int(100000000, 999999999),
            'category_id' => $this->category->id,
            'unit_cost' => 5.00,
            'sale_price' => 10.00,
            'no_pvp' => false,
            'iva' => false,
            'is_active' => 1,
            'is_deleted' => 0,
        ], $overrides));

        ProductLot::create([
            'product_id' => $product->id,
            'lot_number' => 'LOT-' . $product->id,
            'quantity' => 20,
            'unit_cost' => 5.00,
            'expiration_date' => now()->addYear()->format('Y-m-d'),
        ]);

        return $product;
    }

    public function test_pos_rejects_zero_price_and_allows_no_pvp_and_normal_price(): void
    {
        $order = Order::create([
            'client_id' => $this->client->id,
            'seller_id' => $this->user->id,
            'order_date' => now(),
            'currency' => 'USD',
            'status' => Order::PENDING,
            'total_amount' => 0,
            'money_returns' => 0,
        ]);

        $zeroPriceProduct = $this->makeProductWithLot(['name' => 'SIN PRECIO POS', 'sale_price' => 0, 'no_pvp' => false]);
        $noPvpProduct = $this->makeProductWithLot(['name' => 'NO PVP POS', 'sale_price' => 0, 'no_pvp' => true]);
        $normalProduct = $this->makeProductWithLot(['name' => 'CON PRECIO POS', 'sale_price' => 15.00, 'no_pvp' => false]);

        $this->assertFalse($zeroPriceProduct->isSellable());
        $this->assertTrue($noPvpProduct->isSellable());
        $this->assertTrue($normalProduct->isSellable());

        // 1. Producto sin precio y no_pvp = 0 -> rechazado con 422
        $resZero = $this->postJson("/api/tpv/orders/{$order->id}/items", [
            'product_id' => $zeroPriceProduct->id,
            'quantity' => 1,
            'price_at_product' => 0,
            'currency_at_order' => 'USD',
            'price_usd_unit' => 0,
        ]);
        $resZero->assertStatus(422)
            ->assertJsonFragment([
                'message' => $zeroPriceProduct->unsellableMessage(),
            ]);

        // 2. Producto con no_pvp = 1 y precio 0 -> permitido
        $resNoPvp = $this->postJson("/api/tpv/orders/{$order->id}/items", [
            'product_id' => $noPvpProduct->id,
            'quantity' => 1,
            'price_at_product' => 0,
            'currency_at_order' => 'USD',
            'price_usd_unit' => 0,
        ]);
        $resNoPvp->assertStatus(201);

        // 3. Producto con precio normal -> permitido
        $resNormal = $this->postJson("/api/tpv/orders/{$order->id}/items", [
            'product_id' => $normalProduct->id,
            'quantity' => 1,
            'price_at_product' => 15.00,
            'currency_at_order' => 'USD',
            'price_usd_unit' => 15.00,
        ]);
        $resNormal->assertStatus(201);
    }

    public function test_ecommerce_rejects_zero_price_and_allows_no_pvp_and_normal_price(): void
    {
        $zeroPriceProduct = $this->makeProductWithLot(['name' => 'SIN PRECIO ECOM', 'sale_price' => 0, 'no_pvp' => false]);
        $noPvpProduct = $this->makeProductWithLot(['name' => 'NO PVP ECOM', 'sale_price' => 0, 'no_pvp' => true]);
        $normalProduct = $this->makeProductWithLot(['name' => 'CON PRECIO ECOM', 'sale_price' => 12.00, 'no_pvp' => false]);

        $basePayload = [
            'customer_name' => 'Cliente Ecom',
            'customer_email' => 'ecom@test.com',
            'customer_phone' => '04141234567',
            'shipping_address' => 'Calle 1',
            'payment_method' => 'Simulated',
            'payment_currency' => 'USD',
        ];

        // 1. Producto sin precio -> 400 con mensaje
        $resZero = $this->postJson('/api/public/ecommerce/checkout', array_merge($basePayload, [
            'items' => [['product_id' => $zeroPriceProduct->id, 'quantity' => 1]],
        ]));
        $resZero->assertStatus(400)
            ->assertJsonFragment(['message' => $zeroPriceProduct->unsellableMessage()]);

        // 2. Producto con no_pvp = 1 -> 201
        $resNoPvp = $this->postJson('/api/public/ecommerce/checkout', array_merge($basePayload, [
            'items' => [['product_id' => $noPvpProduct->id, 'quantity' => 1]],
        ]));
        $resNoPvp->assertStatus(201);

        // 3. Producto con precio normal -> 201
        $resNormal = $this->postJson('/api/public/ecommerce/checkout', array_merge($basePayload, [
            'items' => [['product_id' => $normalProduct->id, 'quantity' => 1]],
        ]));
        $resNormal->assertStatus(201);
    }

    public function test_wholesale_rejects_zero_price_and_allows_no_pvp_and_normal_price(): void
    {
        $zeroPriceProduct = $this->makeProductWithLot(['name' => 'SIN PRECIO B2B', 'sale_price' => 0, 'no_pvp' => false]);
        $noPvpProduct = $this->makeProductWithLot(['name' => 'NO PVP B2B', 'sale_price' => 0, 'no_pvp' => true]);
        $normalProduct = $this->makeProductWithLot(['name' => 'CON PRECIO B2B', 'sale_price' => 20.00, 'no_pvp' => false]);

        // 1. Producto sin precio -> 422
        $resZero = $this->postJson('/api/wholesale/orders', [
            'client_id' => $this->client->id,
            'items' => [['product_id' => $zeroPriceProduct->id, 'quantity' => 1]],
        ]);
        $resZero->assertStatus(422)
            ->assertJsonFragment([$zeroPriceProduct->unsellableMessage()]);

        // 2. Producto con no_pvp = 1 -> 201
        $resNoPvp = $this->postJson('/api/wholesale/orders', [
            'client_id' => $this->client->id,
            'items' => [['product_id' => $noPvpProduct->id, 'quantity' => 1]],
        ]);
        $resNoPvp->assertStatus(201);

        // 3. Producto con precio normal -> 201
        $resNormal = $this->postJson('/api/wholesale/orders', [
            'client_id' => $this->client->id,
            'items' => [['product_id' => $normalProduct->id, 'quantity' => 1]],
        ]);
        $resNormal->assertStatus(201);
    }
}
