<?php

declare(strict_types=1);

namespace Tests\Feature\POS;

use App\Models\CashClosing;
use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Order;
use App\Models\Origin;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\Role;
use App\Models\User;
use App\Services\Products\ProductStatsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FractionalSaleOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Order $order;
    private Category $category;
    private Laboratory $laboratory;
    private Origin $origin;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        Role::firstOrCreate(['id' => 1], ['name' => 'Admin']);

        GeneralSetting::firstOrCreate([], [
            'app_name' => 'Test Pharmacy',
            'business_type' => 'pharmacy',
            'default_currency' => 'USD',
        ]);

        $this->user = User::factory()->create([
            'role_id' => 1,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($this->user);

        $cashClosing = CashClosing::create([
            'seller_id' => $this->user->id,
            'status' => CashClosing::OPEN,
            'opening_date' => now(),
        ]);

        $this->order = Order::create([
            'seller_id' => $this->user->id,
            'cash_closing_id' => $cashClosing->id,
            'currency' => 'USD',
            'status' => Order::PENDING,
            'total_amount' => 0,
            'total_amount_usd' => 0,
            'money_returns' => 0,
            'order_date' => now(),
        ]);

        $this->category = Category::factory()->create();
        $this->laboratory = Laboratory::create(['name' => 'Lab Test']);
        $this->origin = Origin::create(['name' => 'Nacional']);
    }

    public function test_fractional_sale_is_rejected_for_non_fractional_product(): void
    {
        $product = $this->createProduct(false);

        $response = $this->postJson("/api/tpv/orders/{$this->order->id}/items", [
            'product_id' => $product->id,
            'quantity' => 3,
            'is_fractional' => true,
            'fractions_sold' => 3,
            'price_at_product' => 1.50,
            'price_usd_unit' => 1.50,
            'currency_at_order' => 'USD',
        ]);

        $response->assertStatus(422);
    }

    public function test_fractional_and_box_lines_coexist_and_feed_product_stats_breakdown(): void
    {
        $product = $this->createProduct(true);

        // 1. Agregar 2 cajas completas
        $this->postJson("/api/tpv/orders/{$this->order->id}/items", [
            'product_id' => $product->id,
            'quantity' => 2,
            'is_fractional' => false,
            'price_at_product' => 10.00,
            'price_usd_unit' => 10.00,
            'currency_at_order' => 'USD',
        ])->assertCreated();

        // 2. Agregar 5 blísteres (caja de 10 => 0.5 cajas equivalentes)
        $fractionalResponse = $this->postJson("/api/tpv/orders/{$this->order->id}/items", [
            'product_id' => $product->id,
            'quantity' => 5,
            'is_fractional' => true,
            'fractions_sold' => 5,
            'price_at_product' => 1.20,
            'price_usd_unit' => 1.20,
            'currency_at_order' => 'USD',
        ]);

        $fractionalResponse->assertCreated();
        $item = $fractionalResponse->json('data.order_item');

        $this->assertTrue((bool) $item['is_fractional']);
        $this->assertSame(5, (int) $item['fractions_sold']);
        $this->assertEquals(0.5, (float) $item['box_equivalent_qty']);
        $this->assertEquals(0.5, (float) $item['quantity']);

        // Ambas líneas deben coexistir en la misma orden
        $this->assertDatabaseCount('order_details', 2);

        // Completar orden y validar desglose analítico
        $this->order->update(['status' => Order::COMPLETED]);
        Cache::flush();

        /** @var ProductStatsService $statsService */
        $statsService = app(ProductStatsService::class);
        $stats = $statsService->getProductSalesStats($product);

        $breakdown = $stats['fractional_breakdown'];
        $this->assertEquals(2.0, (float) $breakdown['boxes_sold']);
        $this->assertSame(5, (int) $breakdown['fractions_sold']);
        $this->assertEquals(0.5, (float) $breakdown['fractional_box_equivalent']);
        $this->assertEquals(2.5, (float) $breakdown['total_box_equivalent']);
        $this->assertEquals(80.0, (float) $breakdown['boxes_share_pct']);
        $this->assertEquals(20.0, (float) $breakdown['fractions_share_pct']);
        $this->assertSame('Blíster', $breakdown['fraction_unit_name']);
    }

    private function createProduct(bool $allowFractional): Product
    {
        $product = Product::create([
            'name' => $allowFractional ? 'Acetaminofén Fraccionable' : 'Acetaminofén Solo Caja',
            'category_id' => $this->category->id,
            'laboratory_id' => $this->laboratory->id,
            'origin_id' => $this->origin->id,
            'unit_cost' => 4.00,
            'sale_price' => 10.00,
            'designated_price' => 10.00,
            'allow_fractional_sale' => $allowFractional,
            'fraction_unit_name' => $allowFractional ? 'Blíster' : null,
            'fractions_per_box' => $allowFractional ? 10 : null,
            'fraction_sale_price' => $allowFractional ? 1.20 : null,
            'is_active' => 1,
        ]);

        ProductLot::create([
            'product_id' => $product->id,
            'lot_number' => 'LOT-FRAC-01',
            'expiration_date' => now()->addYear()->toDateString(),
            'quantity' => 10,
            'unit_cost' => 4.00,
            'status' => 'available',
        ]);

        return $product;
    }
}
