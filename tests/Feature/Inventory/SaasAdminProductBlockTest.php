<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\BusinessVerticalEnum;
use App\Exports\ProductsExport;
use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Configuration\VerticalPresetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class SaasAdminProductBlockTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;
    private User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 1], ['name' => 'Admin']);
        Role::firstOrCreate(['id' => 2], ['name' => 'Supervisor']);
        Role::firstOrCreate(['id' => 3], ['name' => 'Empleado']);

        GeneralSetting::firstOrCreate([], [
            'app_name' => 'Test SaaS Admin',
            'business_type' => 'saas_admin',
            'default_currency' => 'USD',
        ]);

        app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::SAAS_ADMIN);

        $this->category = Category::factory()->create(['name' => 'Suscripciones Mensuales']);

        $this->adminUser = User::factory()->create([
            'role_id' => 1,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($this->adminUser);
    }

    public function test_saas_admin_preset_disables_physical_inventory_and_includes_deleted_type(): void
    {
        $settings = app(VerticalPresetService::class)->applyPreset(BusinessVerticalEnum::SAAS_ADMIN);

        $this->assertFalse((bool) $settings->enable_stock_control);
        $this->assertFalse((bool) $settings->enable_lots);
        $this->assertFalse((bool) $settings->enable_expirations);
        $this->assertFalse((bool) $settings->enable_variations);
        $this->assertSame(0, (int) $settings->return_window_days);
        $this->assertFalse((bool) $settings->require_return_approval);
        $this->assertContains('eliminados', $settings->enabled_product_types);
    }

    public function test_saas_admin_product_create_and_update_without_physical_stock_or_lots(): void
    {
        $createRes = $this->post('/api/products', [
            'name' => 'Plan Pro Mensual',
            'category_id' => $this->category->id,
            'iva' => 1,
            'unit_cost' => 10.00,
            'sale_price' => 49.00,
        ], ['Accept' => 'application/json']);

        $createRes->assertCreated();

        $productId = (int) $createRes->json('product.id');
        $product = Product::with('lots')->findOrFail($productId);

        $this->assertSame('PLAN PRO MENSUAL', $product->name);
        $this->assertSame($this->category->id, $product->category_id);
        $this->assertTrue((bool) $product->iva);
        $this->assertEquals(10.0, (float) $product->unit_cost);
        $this->assertEquals(49.0, (float) $product->sale_price);
        $this->assertCount(0, $product->lots);

        $updateRes = $this->putJson("/api/products/{$productId}", [
            'name' => 'Plan Enterprise Mensual',
            'category_id' => $this->category->id,
            'iva' => 0,
            'unit_cost' => 15.00,
            'sale_price' => 99.00,
        ]);

        $updateRes->assertOk();

        $updated = Product::with('lots')->findOrFail($productId);
        $this->assertSame('PLAN ENTERPRISE MENSUAL', $updated->name);
        $this->assertFalse((bool) $updated->iva);
        $this->assertEquals(15.0, (float) $updated->unit_cost);
        $this->assertEquals(99.0, (float) $updated->sale_price);
        $this->assertCount(0, $updated->lots);
    }

    public function test_saas_admin_export_excel_and_pdf_excludes_physical_columns_and_respects_permissions(): void
    {
        $product = Product::create([
            'name' => 'Licencia Anual Core',
            'category_id' => $this->category->id,
            'unit_cost' => 50.00,
            'sale_price' => 299.00,
            'is_active' => true,
        ]);

        // Admin: ve Costo y P.V.P, sin columnas de farmacia ni inventario físico
        Excel::fake();
        $this->get('/api/products/export?format=xlsx')->assertOk();
        Excel::assertDownloaded('productos-' . now()->format('Y-m-d') . '.xlsx', function (ProductsExport $export) use ($product) {
            $headings = $export->headings();
            $this->assertSame([
                'Código',
                'Nombre / Plan',
                'Categoría',
                'Estado',
                'Costo',
                'P.V.P',
            ], $headings);
            $this->assertNotContains('Principio Activo', $headings);
            $this->assertNotContains('Laboratorio', $headings);
            $this->assertNotContains('Grupo', $headings);
            $this->assertNotContains('Psicotrópico', $headings);
            $this->assertNotContains('Cadena de Frío', $headings);
            $this->assertNotContains('Punto Reorden', $headings);
            $this->assertNotContains('Stock', $headings);
            $this->assertNotContains('Próx. Vencimiento', $headings);

            $mapped = $export->map($product->fresh(['category']));
            $this->assertContains('Suscripciones Mensuales', $mapped);
            $this->assertContains('Activo', $mapped);

            return true;
        });

        // PDF en saas_admin responde 200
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
            $this->assertNotContains('Stock', $headings);
            $this->assertNotContains('Próx. Vencimiento', $headings);

            return true;
        });
    }
}
