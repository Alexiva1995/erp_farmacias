<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\GroupsProduct;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Products\ProductStatsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductStatsPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Category $category;
    private Laboratory $laboratory;
    private Origin $origin;

    protected function setUp(): void
    {
        parent::setUp();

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

        $this->category = Category::factory()->create();
        $this->laboratory = Laboratory::create(['name' => 'Lab Principal']);
        $this->origin = Origin::create(['name' => 'Nacional']);
    }

    public function test_pvp_product_stats_returns_exact_metrics_and_executes_bounded_queries(): void
    {
        $group = GroupsProduct::create(['name' => 'Analgésicos']);

        $mainProduct = $this->createProduct('Acetaminofén 500mg', $group->id, false);

        // Crear 7 competidores (6 con ventas y 1 sin ventas) para forzar Top 5 + "Otros Competidores"
        $competitors = [];
        for ($i = 1; $i <= 7; $i++) {
            $competitors[$i] = $this->createProduct("Competidor {$i}", $group->id, false);
        }

        // Ventas del producto principal:
        // - 10 unidades hace 18 meses (histórico, fuera de los últimos 12 meses)
        // - 6 unidades hace 2 meses
        // - 12 unidades este mes (última venta)
        // Total histórico = 28, últimos 12 meses = 18 => promedio = 18 / 12 = 1.5
        $this->insertCompletedOrder($mainProduct->id, 10, 5.00, now()->subMonths(18), 'USD');
        $this->insertCompletedOrder($mainProduct->id, 6, 5.50, now()->subMonths(2), 'USD');
        $lastOrderDate = now()->subDay()->startOfSecond();
        $this->insertCompletedOrder($mainProduct->id, 12, 6.00, $lastOrderDate, 'USD');

        // Orden cancelada: NO debe sumarse a las métricas
        $this->insertOrder($mainProduct->id, 50, 6.00, now(), 'USD', 'Cancelled');

        // Ventas para los 6 primeros competidores (cantidades decrecientes: 30, 20, 15, 10, 5, 2)
        // Total competidores = 82; Total grupo = 28 + 82 = 110; Market share = 28 / 110 * 100 = 25.45%
        $competitorQuantities = [1 => 30, 2 => 20, 3 => 15, 4 => 10, 5 => 5, 6 => 2];
        foreach ($competitorQuantities as $idx => $qty) {
            $this->insertCompletedOrder($competitors[$idx]->id, $qty, 4.00, now()->subMonth(), 'USD');
        }

        // Medir consultas SQL exclusivamente durante el cálculo de estadísticas del servicio
        DB::flushQueryLog();
        DB::enableQueryLog();

        /** @var ProductStatsService $service */
        $service = app(ProductStatsService::class);
        $serviceStats = $service->getProductSalesStats($mainProduct);

        $serviceQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(
            5,
            count($serviceQueries),
            'ProductStatsService ejecutó demasiadas consultas: ' . count($serviceQueries)
        );

        // Verificar petición HTTP completa al endpoint y conteo acotado de queries
        $httpQueries = 0;
        DB::listen(function () use (&$httpQueries): void {
            $httpQueries++;
        });

        $response = $this->getJson("/api/products/{$mainProduct->id}/stats");

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Estadísticas obtenidas exitosamente',
            ]);

        // Route binding + policy + 4 queries de ProductStatsService
        $this->assertLessThanOrEqual(8, $httpQueries, "Petición HTTP ejecutó {$httpQueries} queries.");

        $data = $response->json('data');

        $this->assertEquals($serviceStats, $data);
        $this->assertSame(28, (int) $data['total_units_sold']);
        $this->assertEquals(1.5, $data['monthly_average']);
        $this->assertEquals(25.45, $data['market_share']);
        $this->assertFalse($data['is_ingredient']);

        $this->assertIsArray($data['last_sale']);
        $this->assertSame($lastOrderDate->format('Y-m-d H:i:s'), $data['last_sale']['date']);
        $this->assertEquals(6.0, $data['last_sale']['price']);
        $this->assertEquals(12.0, $data['last_sale']['quantity']);
        $this->assertSame('USD', $data['last_sale']['currency']);

        // Verificar estructura de trend_chart: serie principal + Top 5 competidores + "Otros Competidores" = 7 series
        $this->assertArrayHasKey('labels', $data['trend_chart']);
        $this->assertArrayHasKey('series', $data['trend_chart']);
        $this->assertCount(7, $data['trend_chart']['series']);
        $this->assertTrue($data['trend_chart']['series'][0]['is_main']);
        $this->assertSame('ACETAMINOFÉN 500MG (Lab Principal)', $data['trend_chart']['series'][0]['name']);
        $this->assertSame('Otros Competidores', $data['trend_chart']['series'][6]['name']);

        $labelsCount = count($data['trend_chart']['labels']);
        $this->assertLessThanOrEqual(24, $labelsCount);
        foreach ($data['trend_chart']['series'] as $serie) {
            $this->assertCount($labelsCount, $serie['data']);
        }
    }

    public function test_ingredient_product_stats_uses_inventory_movements_and_stays_under_query_limit(): void
    {
        $group = GroupsProduct::create(['name' => 'Insumos Cocina']);
        $ingredient = $this->createProduct('Harina Pan', $group->id, true);
        $otherIngredient = $this->createProduct('Harina Trigo', $group->id, true);

        // Movimientos de salida por venta (negativos) y entrada por compra (positivos, ignorados)
        DB::table('inventory_movements')->insert([
            [
                'product_id' => $ingredient->id,
                'movement_type' => 'sale',
                'quantity' => -15,
                'stock_before' => 50,
                'stock_after' => 35,
                'movement_date' => now()->subMonths(3)->format('Y-m-d H:i:s'),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'product_id' => $ingredient->id,
                'movement_type' => 'sale',
                'quantity' => -9,
                'stock_before' => 35,
                'stock_after' => 26,
                'movement_date' => now()->subDay()->format('Y-m-d H:i:s'),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'product_id' => $ingredient->id,
                'movement_type' => 'purchase',
                'quantity' => 100,
                'stock_before' => 0,
                'stock_after' => 100,
                'movement_date' => now()->subMonths(4)->format('Y-m-d H:i:s'),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'product_id' => $otherIngredient->id,
                'movement_type' => 'sale',
                'quantity' => -24,
                'stock_before' => 40,
                'stock_after' => 16,
                'movement_date' => now()->subMonth()->format('Y-m-d H:i:s'),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->getJson("/api/products/{$ingredient->id}/stats");

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertOk();
        $data = $response->json('data');

        // Total = 24, últimos 12 meses = 24 => promedio = 2.0, market_share = 24 / 48 * 100 = 50.0
        $this->assertTrue($data['is_ingredient']);
        $this->assertEquals(24.0, $data['total_units_sold']);
        $this->assertEquals(2.0, $data['monthly_average']);
        $this->assertEquals(50.0, $data['market_share']);
        $this->assertSame('USD', $data['last_sale']['currency']);
        $this->assertEquals(9.0, $data['last_sale']['quantity']);
        $this->assertEquals(0.0, $data['last_sale']['price']);
        $this->assertCount(2, $data['trend_chart']['series']);

        // Incluyendo route model binding + auth/policy, el total sigue siendo mínimo
        $this->assertLessThanOrEqual(7, count($queries));
    }

    public function test_product_without_sales_or_group_returns_empty_defaults_with_minimal_queries(): void
    {
        $product = $this->createProduct('Producto Nuevo', null, false);

        DB::flushQueryLog();
        DB::enableQueryLog();

        /** @var ProductStatsService $service */
        $service = app(ProductStatsService::class);
        $stats = $service->getProductSalesStats($product);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(5, count($queries));
        $this->assertEquals(0.0, $stats['total_units_sold']);
        $this->assertNull($stats['last_sale']);
        $this->assertEquals(0.0, $stats['monthly_average']);
        $this->assertEquals(0.0, $stats['market_share']);
        $this->assertFalse($stats['is_ingredient']);
        $this->assertCount(1, $stats['trend_chart']['series']);
        $this->assertCount(7, $stats['trend_chart']['labels']);
    }

    private function createProduct(string $name, ?int $groupId, bool $noPvp): Product
    {
        return Product::create([
            'name' => $name,
            'category_id' => $this->category->id,
            'laboratory_id' => $this->laboratory->id,
            'origin_id' => $this->origin->id,
            'group_id' => $groupId,
            'unit_cost' => 2.00,
            'sale_price' => $noPvp ? 0.00 : 5.00,
            'no_pvp' => $noPvp,
            'is_active' => 1,
            'is_deleted' => 0,
        ]);
    }

    private function insertCompletedOrder(int $productId, int $quantity, float $price, Carbon $date, string $currency): void
    {
        $this->insertOrder($productId, $quantity, $price, $date, $currency, 'Completed');
    }

    private function insertOrder(int $productId, int $quantity, float $price, Carbon $date, string $currency, string $status): void
    {
        $orderId = DB::table('orders')->insertGetId([
            'client_id' => null,
            'seller_id' => $this->user->id,
            'cash_closing_id' => null,
            'total_amount' => $quantity * $price,
            'money_returns' => 0,
            'currency' => $currency,
            'order_date' => $date->format('Y-m-d H:i:s'),
            'status' => $status,
            'payment_methods' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('order_details')->insert([
            'order_id' => $orderId,
            'product_type' => 'normal',
            'product_id' => $productId,
            'quantity' => $quantity,
            'price' => $price,
            'unit_cost' => 2.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
