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
use App\Services\Products\ProductQueryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductStockQueryPerformanceTest extends TestCase
{
    use RefreshDatabase;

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

        $user = User::factory()->create([
            'role_id' => 1,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($user);

        $this->category = Category::factory()->create();
        $this->laboratory = Laboratory::create(['name' => 'Lab Test']);
        $this->origin = Origin::create(['name' => 'Nacional']);
    }

    public function test_stock_calculado_and_ultima_fecha_vencimiento_are_accurate_without_correlated_subqueries(): void
    {
        $productMultiLot = $this->createProduct('Producto Multilote');
        $productZeroLot = $this->createProduct('Producto Lote Cero');
        $productNoLot = $this->createProduct('Producto Sin Lotes');

        // Múltiples lotes para productMultiLot: suma = 15 + 25 = 40, fecha máxima = 2027-08-15
        ProductLot::create([
            'product_id' => $productMultiLot->id,
            'lot_number' => 'LOT-001',
            'expiration_date' => '2027-02-10',
            'quantity' => 15,
            'unit_cost' => 2.00,
        ]);
        ProductLot::create([
            'product_id' => $productMultiLot->id,
            'lot_number' => 'LOT-002',
            'expiration_date' => '2027-08-15',
            'quantity' => 25,
            'unit_cost' => 2.00,
        ]);

        // Lote con stock 0: stock_calculado = 0, pero tiene fecha máxima = 2027-05-01
        ProductLot::create([
            'product_id' => $productZeroLot->id,
            'lot_number' => 'LOT-003',
            'expiration_date' => '2027-05-01',
            'quantity' => 0,
            'unit_cost' => 2.00,
        ]);

        /** @var ProductQueryService $service */
        $service = app(ProductQueryService::class);
        $builder = $service->getFilteredQuery(new Request(['itemsPerPage' => 50]));
        $sql = $builder->toSql();

        // Verificar uso de leftJoinSub con alias lot_sums y ausencia de subconsultas correlacionadas
        $this->assertStringContainsString('lot_sums', $sql);
        $this->assertStringNotContainsString('WHERE product_lots.product_id = products.id', $sql);
        $this->assertStringNotContainsString('where "product_lots"."product_id" = "products"."id"', strtolower($sql));

        $response = $this->getJson('/api/products?itemsPerPage=50');
        $response->assertOk();

        $items = collect($response->json('data'))->keyBy('id');

        $this->assertEquals(40, $items[$productMultiLot->id]['stock_calculado']);
        $this->assertStringStartsWith('2027-08-15', (string) $items[$productMultiLot->id]['ultima_fecha_vencimiento']);

        $this->assertEquals(0, $items[$productZeroLot->id]['stock_calculado']);
        $this->assertStringStartsWith('2027-05-01', (string) $items[$productZeroLot->id]['ultima_fecha_vencimiento']);

        $this->assertEquals(0, $items[$productNoLot->id]['stock_calculado']);
        $this->assertNull($items[$productNoLot->id]['ultima_fecha_vencimiento']);
    }

    public function test_has_stock_filters_return_expected_products(): void
    {
        $withStock = $this->createProduct('Con Stock');
        $zeroStock = $this->createProduct('Stock Cero');
        $noLots = $this->createProduct('Sin Lotes');

        ProductLot::create([
            'product_id' => $withStock->id,
            'lot_number' => 'LOT-101',
            'expiration_date' => '2027-06-01',
            'quantity' => 10,
            'unit_cost' => 2.00,
        ]);

        ProductLot::create([
            'product_id' => $zeroStock->id,
            'lot_number' => 'LOT-102',
            'expiration_date' => '2027-06-01',
            'quantity' => 0,
            'unit_cost' => 2.00,
        ]);

        // hasStock=true
        $withStockRes = $this->getJson('/api/products?hasStock=true&itemsPerPage=50');
        $withStockRes->assertOk();
        $withStockIds = collect($withStockRes->json('data'))->pluck('id')->all();

        $this->assertContains($withStock->id, $withStockIds);
        $this->assertNotContains($zeroStock->id, $withStockIds);
        $this->assertNotContains($noLots->id, $withStockIds);

        // hasStock=false
        $withoutStockRes = $this->getJson('/api/products?hasStock=false&itemsPerPage=50');
        $withoutStockRes->assertOk();
        $withoutStockIds = collect($withoutStockRes->json('data'))->pluck('id')->all();

        $this->assertNotContains($withStock->id, $withoutStockIds);
        $this->assertContains($zeroStock->id, $withoutStockIds);
        $this->assertContains($noLots->id, $withoutStockIds);
    }

    public function test_sorting_by_stock_calculado_and_valid_stock_works_in_asc_and_desc(): void
    {
        $low = $this->createProduct('Stock Bajo');
        $high = $this->createProduct('Stock Alto');
        $empty = $this->createProduct('Stock Vacio');

        ProductLot::create([
            'product_id' => $low->id,
            'lot_number' => 'LOT-201',
            'expiration_date' => '2027-09-01',
            'quantity' => 5,
            'unit_cost' => 2.00,
        ]);

        ProductLot::create([
            'product_id' => $high->id,
            'lot_number' => 'LOT-202',
            'expiration_date' => '2027-09-01',
            'quantity' => 50,
            'unit_cost' => 2.00,
        ]);

        foreach (['stock_calculado', 'valid_stock'] as $sortBy) {
            $ascRes = $this->getJson("/api/products?sortBy={$sortBy}&orderBy=asc&itemsPerPage=50");
            $ascRes->assertOk();
            $ascIds = collect($ascRes->json('data'))->pluck('id')->all();
            $this->assertSame([$empty->id, $low->id, $high->id], $ascIds);

            $descRes = $this->getJson("/api/products?sortBy={$sortBy}&orderBy=desc&itemsPerPage=50");
            $descRes->assertOk();
            $descIds = collect($descRes->json('data'))->pluck('id')->all();
            $this->assertSame([$high->id, $low->id, $empty->id], $descIds);
        }
    }

    public function test_covering_index_exists_on_product_lots_table(): void
    {
        $indexes = collect(DB::select("PRAGMA index_list('product_lots')"))
            ->pluck('name')
            ->all();

        $this->assertContains('idx_lot_prod_status_qty_exp', $indexes);
        $this->assertContains('idx_lot_status_exp_qty', $indexes);
    }

    private function createProduct(string $name): Product
    {
        return Product::create([
            'name' => $name,
            'category_id' => $this->category->id,
            'laboratory_id' => $this->laboratory->id,
            'origin_id' => $this->origin->id,
            'unit_cost' => 2.00,
            'sale_price' => 5.00,
            'no_pvp' => false,
            'is_active' => 1,
        ]);
    }
}
