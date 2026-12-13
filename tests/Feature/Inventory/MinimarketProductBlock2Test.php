<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\BusinessVerticalEnum;
use App\Exports\ProductsExport;
use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Configuration\VerticalPresetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class MinimarketProductBlock2Test extends TestCase
{
    use RefreshDatabase;

    private Category $category;
    private Laboratory $laboratory;
    private User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 1], ['name' => 'Admin']);
        Role::firstOrCreate(['id' => 2], ['name' => 'Supervisor']);
        Role::firstOrCreate(['id' => 3], ['name' => 'Empleado']);

        GeneralSetting::firstOrCreate([], [
            'app_name' => 'Test Minimarket',
            'business_type' => 'minimarket',
            'default_currency' => 'USD',
        ]);

        app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::MINIMARKET);

        $this->category = Category::factory()->create(['name' => 'Lácteos']);
        $this->laboratory = Laboratory::create(['name' => 'Alquería']);

        $this->adminUser = User::factory()->create([
            'role_id' => 1,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($this->adminUser);
    }

    public function test_minimarket_filter_requires_cold_chain(): void
    {
        $coldProduct = Product::create([
            'name' => 'Leche Entera 1L',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'unit_cost' => 1.00,
            'sale_price' => 1.50,
            'requires_cold_chain' => true,
        ]);

        Product::create([
            'name' => 'Arroz Blanco 1Kg',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'unit_cost' => 0.90,
            'sale_price' => 1.35,
            'requires_cold_chain' => false,
        ]);

        $res = $this->getJson('/api/products?requires_cold_chain=1');
        $res->assertOk();

        $ids = collect($res->json('data'))->pluck('id')->all();
        $this->assertSame([$coldProduct->id], $ids);
    }

    public function test_minimarket_bulk_set_cold_chain_admin_and_forbidden_for_employee(): void
    {
        $productA = Product::create([
            'name' => 'Queso Fresco 500g',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'unit_cost' => 2.50,
            'sale_price' => 3.80,
            'requires_cold_chain' => false,
        ]);

        $productB = Product::create([
            'name' => 'Mantequilla 250g',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'unit_cost' => 1.80,
            'sale_price' => 2.60,
            'requires_cold_chain' => false,
        ]);

        // Admin activa Refrigerado / Nevera (true)
        $this->postJson('/api/products/bulk-actions', [
            'ids' => [$productA->id, $productB->id],
            'action' => 'set-cold-chain',
            'value' => true,
        ])->assertOk();

        $this->assertTrue((bool) $productA->fresh()->requires_cold_chain);
        $this->assertTrue((bool) $productB->fresh()->requires_cold_chain);

        // Admin desactiva Refrigerado / Nevera (false)
        $this->postJson('/api/products/bulk-actions', [
            'ids' => [$productA->id],
            'action' => 'set-cold-chain',
            'value' => false,
        ])->assertOk();

        $this->assertFalse((bool) $productA->fresh()->requires_cold_chain);
        $this->assertTrue((bool) $productB->fresh()->requires_cold_chain);

        // Empleado sin permiso de edición recibe 403
        $employee = User::factory()->create([
            'role_id' => 3,
            'is_active' => true,
            'require_2fa' => false,
        ]);
        Sanctum::actingAs($employee);

        $this->postJson('/api/products/bulk-actions', [
            'ids' => [$productB->id],
            'action' => 'set-cold-chain',
            'value' => false,
        ])->assertForbidden();
    }

    public function test_minimarket_export_excel_and_pdf_respects_columns_and_permissions(): void
    {
        $product = Product::create([
            'name' => 'Yogurt Griego 150g',
            'barcode' => '7501020304050',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'presentation' => '150',
            'unit_of_measure' => 'g',
            'unit_cost' => 1.10,
            'sale_price' => 1.85,
            'requires_cold_chain' => true,
            'reorder_point' => 8,
        ]);

        // Admin: ve Costo y P.V.P y columnas retail de minimarket
        Excel::fake();
        $this->get('/api/products/export?format=xlsx')->assertOk();
        Excel::assertDownloaded('productos-' . now()->format('Y-m-d') . '.xlsx', function (ProductsExport $export) use ($product) {
            $headings = $export->headings();
            $this->assertContains('Presentación / Unidad', $headings);
            $this->assertContains('Marca', $headings);
            $this->assertContains('Categoría', $headings);
            $this->assertContains('Refrigerado', $headings);
            $this->assertNotContains('Principio Activo', $headings);
            $this->assertNotContains('Psicotrópico', $headings);
            $this->assertContains('Costo', $headings);
            $this->assertContains('P.V.P', $headings);

            $mapped = $export->map($product->fresh(['laboratory', 'category']));
            $this->assertContains('Lácteos', $mapped);
            $this->assertContains('Sí', $mapped);

            return true;
        });

        // PDF en minimarket responde 200
        $pdfRes = $this->get('/api/products/export?format=pdf');
        $pdfRes->assertOk();

        // Empleado (rol 3) sin products.export recibe 403
        $employee = User::factory()->create([
            'role_id' => 3,
            'is_active' => true,
            'require_2fa' => false,
        ]);
        Sanctum::actingAs($employee);
        $this->get('/api/products/export?format=xlsx')->assertForbidden();

        // Supervisor (rol 2) con products.export y sin view_cost: no ve columna Costo pero sí P.V.P
        $supervisor = User::factory()->create([
            'role_id' => 2,
            'is_active' => true,
            'require_2fa' => false,
        ]);
        Sanctum::actingAs($supervisor);

        Excel::fake();
        $this->get('/api/products/export?format=xlsx')->assertOk();
        Excel::assertDownloaded('productos-' . now()->format('Y-m-d') . '.xlsx', function (ProductsExport $export) {
            $headings = $export->headings();
            $this->assertContains('Refrigerado', $headings);
            $this->assertNotContains('Costo', $headings);
            $this->assertContains('P.V.P', $headings);

            return true;
        });
    }
}
