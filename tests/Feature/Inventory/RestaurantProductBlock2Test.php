<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\BusinessVerticalEnum;
use App\Exports\ProductsExport;
use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\InventoryMovement;
use App\Models\Laboratory;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\Role;
use App\Models\User;
use App\Services\Configuration\VerticalPresetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class RestaurantProductBlock2Test extends TestCase
{
    use RefreshDatabase;

    private Category $category;
    private Laboratory $laboratory;
    private User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 1], ['name' => 'Admin']);
        Role::firstOrCreate(['id' => 3], ['name' => 'Empleado']);
        Role::firstOrCreate(['id' => 6], ['name' => 'Asesor Comercial']);

        GeneralSetting::firstOrCreate([], [
            'app_name' => 'Test Restaurant',
            'business_type' => 'restaurant',
            'default_currency' => 'USD',
        ]);

        app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::RESTAURANT);

        $this->category = Category::factory()->create();
        $this->laboratory = Laboratory::create(['name' => 'Marca Cocina']);

        $this->adminUser = User::factory()->create([
            'role_id' => 1,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($this->adminUser);
    }

    private function createProductWithStock(array $overrides = [], float $stock = 10.0): Product
    {
        $product = Product::create(array_merge([
            'name' => 'Producto Restaurante ' . uniqid(),
            'category_id' => $this->category->id,
            'laboratory_id' => $this->laboratory->id,
            'unit_cost' => 5.00,
            'sale_price' => 12.00,
            'is_active' => true,
            'no_pvp' => false,
            'requires_cold_chain' => false,
        ], $overrides));

        if ($stock > 0) {
            ProductLot::create([
                'product_id' => $product->id,
                'lot_number' => 'LOTE-' . $product->id,
                'quantity' => $stock,
                'unit_cost' => $product->unit_cost,
                'expiration_date' => now()->addMonths(6)->format('Y-m-d'),
            ]);
        }

        return $product;
    }

    public function test_no_sales_days_excludes_restaurant_ingredient_with_recent_consumption_movement(): void
    {
        // Insumo con salida reciente (< 90d): NO debe aparecer en no_sales_days=90
        $consumedRecently = $this->createProductWithStock([
            'name' => 'Harina Pan Consumida',
            'no_pvp' => true,
            'is_active' => false,
            'sale_price' => 0,
        ], 15.0);

        $lot = $consumedRecently->lots()->first();
        InventoryMovement::create([
            'product_id' => $consumedRecently->id,
            'product_lot_id' => $lot->id,
            'movement_type' => 'adjustment',
            'quantity' => -3,
            'user_id' => $this->adminUser->id,
            'stock_before' => 18,
            'stock_after' => 15,
            'movement_date' => now()->subDays(10),
        ]);

        // Insumo sin movimientos recientes (> 90d): SÍ debe aparecer en no_sales_days=90
        $staleIngredient = $this->createProductWithStock([
            'name' => 'Especia Estancada',
            'no_pvp' => true,
            'is_active' => false,
            'sale_price' => 0,
        ], 8.0);

        $staleLot = $staleIngredient->lots()->first();
        InventoryMovement::create([
            'product_id' => $staleIngredient->id,
            'product_lot_id' => $staleLot->id,
            'movement_type' => 'adjustment',
            'quantity' => -1,
            'user_id' => $this->adminUser->id,
            'stock_before' => 9,
            'stock_after' => 8,
            'movement_date' => now()->subDays(120),
        ]);

        $res = $this->getJson('/api/products?no_sales_days=90');
        $res->assertOk();

        $ids = collect($res->json('data'))->pluck('id')->all();
        $this->assertNotContains($consumedRecently->id, $ids);
        $this->assertContains($staleIngredient->id, $ids);
    }

    public function test_bulk_set_no_pvp_updates_flag_and_disables_ecommerce_and_enforces_permission(): void
    {
        $productA = $this->createProductWithStock(['no_pvp' => false, 'is_active' => true]);
        $productB = $this->createProductWithStock(['no_pvp' => false, 'is_active' => true]);

        // Admin marca como NO PVP (true) -> apaga is_active
        $resTrue = $this->postJson('/api/products/bulk-actions', [
            'ids' => [$productA->id, $productB->id],
            'action' => 'set-no-pvp',
            'value' => true,
        ]);
        $resTrue->assertOk();

        $productA->refresh();
        $productB->refresh();
        $this->assertTrue((bool) $productA->no_pvp);
        $this->assertFalse((bool) $productA->is_active);
        $this->assertTrue((bool) $productB->no_pvp);
        $this->assertFalse((bool) $productB->is_active);

        // Admin desmarca NO PVP (false)
        $resFalse = $this->postJson('/api/products/bulk-actions', [
            'ids' => [$productA->id],
            'action' => 'set-no-pvp',
            'value' => false,
        ]);
        $resFalse->assertOk();

        $productA->refresh();
        $this->assertFalse((bool) $productA->no_pvp);

        // Rol sin permiso de edición recibe 403
        $employee = User::factory()->create([
            'role_id' => 3,
            'is_active' => true,
            'require_2fa' => false,
        ]);
        Sanctum::actingAs($employee);

        $this->postJson('/api/products/bulk-actions', [
            'ids' => [$productB->id],
            'action' => 'set-no-pvp',
            'value' => false,
        ])->assertForbidden();
    }

    public function test_shelf_labels_rejects_only_no_pvp_and_generates_pdf_when_at_least_one_pvp(): void
    {
        $insumo = $this->createProductWithStock([
            'name' => 'Sal Gruesa',
            'no_pvp' => true,
            'sale_price' => 0,
        ]);
        $pvp = $this->createProductWithStock([
            'name' => 'Refresco Cola',
            'no_pvp' => false,
            'sale_price' => 2.50,
        ]);

        // Todos NO PVP -> 422
        $res422 = $this->postJson('/api/products/shelf-labels', [
            'product_ids' => [$insumo->id],
            'format' => 'letter',
        ]);
        $res422->assertStatus(422)
            ->assertJsonPath('message', 'Los insumos marcados como NO PVP no tienen precio de venta para habladores.');

        // Mezcla con al menos un PVP -> 200 PDF
        $res200 = $this->post('/api/products/shelf-labels', [
            'product_ids' => [$insumo->id, $pvp->id],
            'format' => 'letter',
        ]);
        $res200->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $res200->headers->get('Content-Type'));
    }

    public function test_restaurant_export_adapts_columns_and_respects_cost_and_price_permissions(): void
    {
        $insumo = $this->createProductWithStock([
            'name' => 'Tomate Perita',
            'presentation' => 1000,
            'unit_of_measure' => 'g',
            'no_pvp' => true,
            'requires_cold_chain' => true,
            'unit_cost' => 3.50,
            'sale_price' => 0,
        ]);

        // Admin: ve Costo y P.V.P (para insumo muestra '—')
        Excel::fake();
        $this->get('/api/products/export?format=xlsx')->assertOk();
        Excel::assertDownloaded('productos-' . now()->format('Y-m-d') . '.xlsx', function (ProductsExport $export) use ($insumo) {
            $headings = $export->headings();
            $this->assertContains('Presentación / Unidad', $headings);
            $this->assertContains('Tipo', $headings);
            $this->assertContains('Refrigerado', $headings);
            $this->assertContains('Costo', $headings);
            $this->assertContains('P.V.P', $headings);
            $this->assertNotContains('Principio Activo', $headings);

            $mapped = $export->map($insumo->fresh(['laboratory']));
            $this->assertContains('Insumo', $mapped);
            $this->assertContains('—', $mapped);

            return true;
        });

        // Asesor Comercial (6): ve P.V.P pero NO Costo
        $advisor = User::factory()->create([
            'role_id' => 6,
            'is_active' => true,
            'require_2fa' => false,
        ]);
        Sanctum::actingAs($advisor);

        Excel::fake();
        $this->get('/api/products/export?format=xlsx')->assertOk();
        Excel::assertDownloaded('productos-' . now()->format('Y-m-d') . '.xlsx', function (ProductsExport $export) {
            $headings = $export->headings();
            $this->assertNotContains('Costo', $headings);
            $this->assertContains('P.V.P', $headings);

            return true;
        });
    }
}
