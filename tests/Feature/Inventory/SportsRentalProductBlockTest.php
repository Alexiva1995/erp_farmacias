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
use App\Models\Supplier;
use App\Models\User;
use App\Services\Configuration\VerticalPresetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class SportsRentalProductBlockTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;
    private Laboratory $laboratory;
    private Supplier $supplier;
    private User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 1], ['name' => 'Admin']);
        Role::firstOrCreate(['id' => 2], ['name' => 'Supervisor']);
        Role::firstOrCreate(['id' => 3], ['name' => 'Empleado']);

        GeneralSetting::firstOrCreate([], [
            'app_name' => 'Test Complejo Deportivo',
            'business_type' => 'sports_rental',
            'default_currency' => 'USD',
        ]);

        app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::SPORTS_RENTAL);

        $this->category = Category::factory()->create(['name' => 'Bebidas Hidratantes']);
        $this->laboratory = Laboratory::create(['name' => 'Gatorade']);
        $this->supplier = Supplier::create(['name' => 'Distribuidora Deportiva']);

        $this->adminUser = User::factory()->create([
            'role_id' => 1,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($this->adminUser);
    }

    public function test_sports_rental_preset_enables_variations_disables_lots_and_includes_description_supplier(): void
    {
        $settings = app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::SPORTS_RENTAL);

        $this->assertTrue((bool) $settings->enable_variations);
        $this->assertFalse((bool) $settings->enable_lots);
        $this->assertFalse((bool) $settings->enable_expirations);
        $this->assertContains('description', $settings->product_form_fields);
        $this->assertContains('supplier_id', $settings->product_form_fields);
    }

    public function test_sports_rental_product_create_and_update_with_barcodes_thresholds_iva_and_variants(): void
    {
        $createRes = $this->post('/api/products', [
            'name' => 'Bebida Isotónica 500ml',
            'barcode' => '7509988776655',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'supplier_id' => $this->supplier->id,
            'description' => 'Bebida hidratante para deportistas',
            'unit_cost' => 1.10,
            'sale_price' => 2.00,
            'iva' => 1,
            'min_stock' => 6,
            'reorder_point' => 12,
            'max_stock' => 60,
            'alternate_barcodes' => json_encode([
                ['barcode' => '7509988776699', 'label' => 'Caja x12'],
            ]),
            'variants' => json_encode([
                [
                    'attribute_type' => 'flavor',
                    'attribute_value' => 'Mandarina',
                    'color_hex' => '#FF7A00',
                    'price_modifier' => 0,
                    'initial_stock' => 10,
                    'is_active' => true,
                ],
                [
                    'attribute_type' => 'flavor',
                    'attribute_value' => 'Uva',
                    'color_hex' => '#6A1B9A',
                    'price_modifier' => 0.25,
                    'initial_stock' => 8,
                    'is_active' => true,
                ],
            ]),
        ], ['Accept' => 'application/json']);

        $createRes->assertCreated();

        $productId = (int) $createRes->json('product.id');
        $product = Product::with(['variants', 'barcodes'])->findOrFail($productId);

        $this->assertTrue((bool) $product->iva);
        $this->assertEquals(6.0, (float) $product->min_stock);
        $this->assertEquals(12.0, (float) $product->reorder_point);
        $this->assertEquals(60.0, (float) $product->max_stock);
        $this->assertCount(1, $product->barcodes);
        $this->assertSame('7509988776699', $product->barcodes->first()->barcode);
        $this->assertCount(2, $product->variants);

        $variant0 = $product->variants->firstWhere('attribute_value', 'Mandarina');
        $variant1 = $product->variants->firstWhere('attribute_value', 'Uva');
        $this->assertNotNull($variant0);
        $this->assertNotNull($variant1);

        $updateRes = $this->putJson("/api/products/{$productId}", [
            'name' => 'Bebida Isotónica 500ml Pro',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'supplier_id' => $this->supplier->id,
            'description' => 'Actualizada',
            'unit_cost' => 1.20,
            'sale_price' => 2.30,
            'iva' => 0,
            'min_stock' => 8,
            'reorder_point' => 15,
            'max_stock' => 80,
            'alternate_barcodes' => json_encode([
                ['barcode' => '7509988776699', 'label' => 'Caja x12'],
                ['barcode' => '7509988776705', 'label' => 'Display'],
            ]),
            'variants' => json_encode([
                [
                    'id' => $variant0->id,
                    'attribute_type' => 'flavor',
                    'attribute_value' => 'Mandarina',
                    'color_hex' => '#FF7A00',
                    'price_modifier' => 0,
                    'is_active' => true,
                ],
                [
                    'id' => $variant1->id,
                    'attribute_type' => 'flavor',
                    'attribute_value' => 'Uva',
                    'color_hex' => '#6A1B9A',
                    'price_modifier' => 0.30,
                    'is_active' => true,
                ],
            ]),
        ]);

        $updateRes->assertOk();

        $updated = Product::with(['variants', 'barcodes'])->findOrFail($productId);
        $this->assertFalse((bool) $updated->iva);
        $this->assertEquals(8.0, (float) $updated->min_stock);
        $this->assertEquals(15.0, (float) $updated->reorder_point);
        $this->assertEquals(80.0, (float) $updated->max_stock);
        $this->assertCount(2, $updated->barcodes);
        $this->assertCount(2, $updated->variants);
    }

    public function test_sports_rental_export_excel_and_pdf_excludes_pharmacy_columns_and_respects_permissions(): void
    {
        $product = Product::create([
            'name' => 'Agua Mineral 600ml',
            'barcode' => '7503344556677',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'unit_cost' => 0.45,
            'sale_price' => 1.00,
            'reorder_point' => 10,
        ]);

        // Admin: ve Costo y P.V.P, sin columnas de farmacia ni vencimiento
        Excel::fake();
        $this->get('/api/products/export?format=xlsx')->assertOk();
        Excel::assertDownloaded('productos-' . now()->format('Y-m-d') . '.xlsx', function (ProductsExport $export) use ($product) {
            $headings = $export->headings();
            $this->assertSame([
                'Código',
                'Nombre',
                'Marca',
                'Categoría',
                'Punto Reorden',
                'Stock',
                'Costo',
                'P.V.P',
            ], $headings);
            $this->assertNotContains('Principio Activo', $headings);
            $this->assertNotContains('Psicotrópico', $headings);
            $this->assertNotContains('Cadena de Frío', $headings);
            $this->assertNotContains('Próx. Vencimiento', $headings);

            $mapped = $export->map($product->fresh(['laboratory', 'category']));
            $this->assertContains('Bebidas Hidratantes', $mapped);
            $this->assertContains('Gatorade', $mapped);

            return true;
        });

        // PDF en sports_rental responde 200
        $this->get('/api/products/export?format=pdf')->assertOk();

        // Empleado (rol 3) sin permiso products.export recibe 403
        $employee = User::factory()->create([
            'role_id' => 3,
            'is_active' => true,
            'require_2fa' => false,
        ]);
        Sanctum::actingAs($employee);
        $this->get('/api/products/export?format=xlsx')->assertForbidden();

        // Supervisor (rol 2) con products.export y sin products.view_cost: no ve Costo pero sí P.V.P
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
            $this->assertNotContains('Costo', $headings);
            $this->assertContains('P.V.P', $headings);
            $this->assertNotContains('Principio Activo', $headings);
            $this->assertNotContains('Próx. Vencimiento', $headings);

            return true;
        });
    }
}
