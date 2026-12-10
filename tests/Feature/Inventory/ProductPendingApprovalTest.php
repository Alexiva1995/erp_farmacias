<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Invoices\InvoiceActionService;
use App\Services\Suppliers\SupplierConnectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Tests\TestCase;

class ProductPendingApprovalTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;
    private Laboratory $laboratory;
    private Origin $origin;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 1], ['name' => 'Admin']);
        GeneralSetting::firstOrCreate([], [
            'app_name' => 'Test Pharmacy',
            'business_type' => 'pharmacy',
            'default_currency' => 'USD',
        ]);

        $this->category = Category::factory()->create();
        $this->laboratory = Laboratory::create(['name' => 'Lab Test']);
        $this->origin = Origin::create(['name' => 'Nacional']);
        $this->supplier = Supplier::create([
            'name' => 'Proveedor Cuarentena',
            'rif' => 'J-99999999-1',
        ]);
    }

    private function actingAsAdmin(): User
    {
        $user = User::factory()->create([
            'role_id' => 1,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($user);

        return $user;
    }

    private function makeInvoice(User $user, string $invoiceNumber, float $totalAmount): Invoice
    {
        return Invoice::create([
            'supplier_id' => $this->supplier->id,
            'invoice_number' => $invoiceNumber,
            'control_number' => 'CTRL-' . $invoiceNumber,
            'exp_date' => now()->addDays(30)->format('Y-m-d'),
            'payment_date' => now()->addDays(30)->format('Y-m-d'),
            'received_date' => now()->format('Y-m-d'),
            'currency' => 'USD',
            'total_amount' => $totalAmount,
            'total_usd' => $totalAmount,
            'status' => 'pending',
            'uploaded_by' => $user->id,
            'registered_by' => $user->id,
        ]);
    }

    public function test_pending_approval_product_is_hidden_from_listing_but_visible_in_invoice_detail(): void
    {
        $user = $this->actingAsAdmin();

        $activeProduct = Product::create([
            'name' => 'Producto Activo',
            'active_ingredient' => 'Paracetamol',
            'barcode' => '750000000001',
            'category_id' => $this->category->id,
            'laboratory_id' => $this->laboratory->id,
            'origin_id' => $this->origin->id,
            'is_pending_approval' => false,
            'is_deleted' => false,
        ]);

        $pendingProduct = Product::create([
            'name' => 'Producto En Cuarentena',
            'active_ingredient' => 'N/A',
            'barcode' => '750000000002',
            'is_pending_approval' => true,
            'is_deleted' => false,
        ]);

        $invoice = $this->makeInvoice($user, 'FAC-CUAR-001', 50);

        $detail = InvoiceDetail::create([
            'invoice_id' => $invoice->id,
            'product_id' => $pendingProduct->id,
            'quantity' => 5,
            'unit_cost' => 10,
            'total_cost' => 50,
        ]);

        // No debe aparecer en consulta normal ni en /api/products
        $this->assertNull(Product::find($pendingProduct->id));
        $response = $this->getJson('/api/products');
        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($activeProduct->id, $ids);
        $this->assertNotContains($pendingProduct->id, $ids);

        // Sí debe ser accesible desde InvoiceDetail::product()
        $loadedDetail = InvoiceDetail::with('product')->findOrFail($detail->id);
        $this->assertNotNull($loadedDetail->product);
        $this->assertEquals($pendingProduct->id, $loadedDetail->product->id);
        $this->assertTrue((bool) $loadedDetail->product->is_pending_approval);
    }

    public function test_finalizing_invoice_clears_is_pending_approval_and_exposes_product_in_listing(): void
    {
        $user = $this->actingAsAdmin();

        $pendingProduct = Product::create([
            'name' => 'Producto Pendiente Aprobacion',
            'active_ingredient' => 'N/A',
            'barcode' => '750000000003',
            'is_pending_approval' => true,
            'is_deleted' => false,
        ]);

        $invoice = $this->makeInvoice($user, 'FAC-CUAR-002', 100);

        InvoiceDetail::create([
            'invoice_id' => $invoice->id,
            'product_id' => $pendingProduct->id,
            'quantity' => 10,
            'unit_cost' => 10,
            'total_cost' => 100,
        ]);

        app(InvoiceActionService::class)->finalizeInvoice($invoice);

        $fresh = Product::find($pendingProduct->id);
        $this->assertNotNull($fresh);
        $this->assertFalse((bool) $fresh->is_pending_approval);
        $this->assertFalse((bool) $fresh->is_deleted);

        $response = $this->getJson('/api/products');
        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($pendingProduct->id, $ids);
    }

    public function test_variant_barcode_reuses_parent_product_instead_of_creating_pending_duplicate(): void
    {
        $parentProduct = Product::create([
            'name' => 'Producto Padre Con Variante',
            'active_ingredient' => 'Ibuprofeno',
            'barcode' => '750000000010',
            'category_id' => $this->category->id,
            'laboratory_id' => $this->laboratory->id,
            'origin_id' => $this->origin->id,
            'is_pending_approval' => false,
            'is_deleted' => false,
        ]);

        ProductVariant::create([
            'product_id' => $parentProduct->id,
            'attribute_type' => 'presentacion',
            'attribute_value' => 'Caja x 20',
            'barcode' => '  750999888777  ',
            'stock' => 3,
        ]);

        // Normalizar el barcode guardado en la variante para simular búsqueda exacta tras trim
        ProductVariant::where('product_id', $parentProduct->id)->update(['barcode' => '750999888777']);

        $service = app(SupplierConnectionService::class);
        $method = new ReflectionMethod(SupplierConnectionService::class, 'createProductFromInvoice');
        $method->setAccessible(true);

        $resolved = $method->invoke($service, [
            'barcode' => '  750999888777  ',
            'name' => 'Producto Variante Factura',
            'unit_cost' => 8.5,
        ], $this->supplier->id);

        $this->assertNotNull($resolved);
        $this->assertEquals($parentProduct->id, $resolved->id);
        $this->assertEquals(1, Product::withoutGlobalScopes()->count());
    }
}
