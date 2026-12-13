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
use App\Models\ProductLot;
use App\Models\ProductPriceHistory;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Observers\ProductObserver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductPriceHistoryPurchasesTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;
    private Laboratory $laboratory;
    private Origin $origin;

    protected function setUp(): void
    {
        parent::setUp();

        $roles = [
            1 => 'Admin',
            2 => 'Supervisor',
            3 => 'Empleado',
        ];

        foreach ($roles as $id => $name) {
            Role::firstOrCreate(['id' => $id], ['name' => $name]);
        }

        GeneralSetting::firstOrCreate([], [
            'app_name' => 'Test Pharmacy',
            'business_type' => 'pharmacy',
            'default_currency' => 'USD',
        ]);

        $this->category = Category::factory()->create();
        $this->laboratory = Laboratory::create(['name' => 'Lab Test']);
        $this->origin = Origin::create(['name' => 'Nacional']);
    }

    private function actingAsRole(int $roleId): User
    {
        $user = User::factory()->create([
            'role_id' => $roleId,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($user);

        return $user;
    }

    private function makeProduct(array $overrides = []): Product
    {
        return Product::create(array_merge([
            'name' => 'Producto Test ' . uniqid(),
            'active_ingredient' => 'Paracetamol',
            'barcode' => '750' . random_int(100000000, 999999999),
            'category_id' => $this->category->id,
            'laboratory_id' => $this->laboratory->id,
            'origin_id' => $this->origin->id,
            'unit_cost' => 10.00,
            'sale_price' => 18.00,
            'iva' => false,
            'no_pvp' => false,
            'is_active' => 1,
        ], $overrides));
    }

    private function makeSupplier(string $name): Supplier
    {
        return Supplier::create([
            'name' => $name,
            'social_reason' => $name . ' C.A.',
            'rif' => 'J-' . random_int(10000000, 99999999) . '-0',
            'is_active' => true,
        ]);
    }

    private function makeInvoice(Supplier $supplier, User $user, array $overrides = []): Invoice
    {
        return Invoice::create(array_merge([
            'supplier_id' => $supplier->id,
            'uploaded_by' => $user->id,
            'registered_by' => $user->id,
            'ordered_by' => $user->id,
            'invoice_number' => 'FAC-' . random_int(1000, 9999),
            'control_number' => 'CTRL-' . random_int(1000, 9999),
            'currency' => 'USD',
            'exchange_rate' => 1.0000,
            'received_date' => now()->format('Y-m-d'),
            'created_invoice_date' => now()->format('Y-m-d'),
            'payment_date' => now()->format('Y-m-d'),
            'exp_date' => now()->addDays(15)->format('Y-m-d'),
            'total_amount' => 100.00,
            'total_usd' => 100.00,
            'status' => 'ordered',
            'status_payment' => 0,
            'is_expense' => false,
        ], $overrides));
    }

    public function test_manual_product_edit_ignores_decimal_formatting_and_records_real_change(): void
    {
        $this->actingAsRole(1);
        $product = $this->makeProduct([
            'unit_cost' => 10,
            'sale_price' => 18,
        ]);

        // Guardar el mismo valor numérico con distinto formato decimal no debe crear registro
        $product->update([
            'unit_cost' => '10.00',
            'sale_price' => '18.00',
        ]);

        $this->assertSame(0, ProductPriceHistory::where('product_id', $product->id)->count());

        // Un cambio numérico real sí debe crear un registro en el historial
        $product->update([
            'unit_cost' => 12.50,
        ]);

        $this->assertSame(1, ProductPriceHistory::where('product_id', $product->id)->count());

        $history = ProductPriceHistory::where('product_id', $product->id)->first();
        $this->assertNotNull($history);
        $this->assertSame('manual', $history->source);
        $this->assertEquals(10.0, (float) $history->old_unit_cost);
        $this->assertEquals(12.5, (float) $history->new_unit_cost);
    }

    public function test_approved_purchase_records_price_history_with_supplier_and_reference(): void
    {
        $user = $this->actingAsRole(1);
        $supplier = $this->makeSupplier('Drogueria Norte');
        $product = $this->makeProduct([
            'unit_cost' => 10.00,
            'sale_price' => 15.00,
            'stock' => 0,
        ]);

        $invoice = $this->makeInvoice($supplier, $user, [
            'invoice_number' => 'FAC-001',
            'status' => 'ordered',
        ]);

        $detail = InvoiceDetail::create([
            'invoice_id' => $invoice->id,
            'product_id' => $product->id,
            'lot_number' => 'LOT-001',
            'expiration_date' => now()->addYear()->format('Y-m-d'),
            'quantity' => 10,
            'unit_cost' => 8.00,
            'total_cost' => 80.00,
            'location' => 'PRINCIPAL',
        ]);

        $lot = ProductLot::create([
            'product_id' => $product->id,
            'supplier_id' => $supplier->id,
            'lot_number' => 'LOT-001',
            'expiration_date' => now()->addYear()->format('Y-m-d'),
            'quantity' => 10,
            'unit_cost' => 8.00,
            'location' => 'PRINCIPAL',
        ]);

        ProductObserver::handleInvoiceDetailMovement($invoice, $detail, $lot->id);

        $this->assertDatabaseHas('product_price_histories', [
            'product_id' => $product->id,
            'supplier_id' => $supplier->id,
            'source' => 'purchase',
            'reference' => 'FAC-001',
        ]);

        // Segunda compra al mismo costo debe registrarse igualmente para trazabilidad por proveedor
        $invoice2 = $this->makeInvoice($supplier, $user, [
            'invoice_number' => 'FAC-002',
            'status' => 'ordered',
        ]);

        $detail2 = InvoiceDetail::create([
            'invoice_id' => $invoice2->id,
            'product_id' => $product->id,
            'lot_number' => 'LOT-002',
            'expiration_date' => now()->addYear()->format('Y-m-d'),
            'quantity' => 5,
            'unit_cost' => 8.00,
            'total_cost' => 40.00,
            'location' => 'PRINCIPAL',
        ]);

        $lot2 = ProductLot::create([
            'product_id' => $product->id,
            'supplier_id' => $supplier->id,
            'lot_number' => 'LOT-002',
            'expiration_date' => now()->addYear()->format('Y-m-d'),
            'quantity' => 5,
            'unit_cost' => 8.00,
            'location' => 'PRINCIPAL',
        ]);

        ProductObserver::handleInvoiceDetailMovement($invoice2, $detail2, $lot2->id);

        $this->assertSame(
            2,
            ProductPriceHistory::where('product_id', $product->id)
                ->where('source', 'purchase')
                ->count()
        );
    }

    public function test_price_history_endpoint_returns_summary_for_admin_and_hides_cost_without_permission(): void
    {
        $admin = $this->actingAsRole(1);
        $supplierA = $this->makeSupplier('Proveedor Alfa');
        $supplierB = $this->makeSupplier('Proveedor Beta');
        $product = $this->makeProduct();

        $h1 = new ProductPriceHistory([
            'product_id' => $product->id,
            'user_id' => $admin->id,
            'supplier_id' => $supplierA->id,
            'old_unit_cost' => 9.00,
            'new_unit_cost' => 10.00,
            'old_sale_price' => 14.00,
            'new_sale_price' => 15.00,
            'source' => 'purchase',
            'reference' => 'FAC-100',
        ]);
        $h1->created_at = now()->subDays(3);
        $h1->updated_at = now()->subDays(3);
        $h1->save();

        $h2 = new ProductPriceHistory([
            'product_id' => $product->id,
            'user_id' => $admin->id,
            'supplier_id' => $supplierB->id,
            'old_unit_cost' => 10.00,
            'new_unit_cost' => 8.00,
            'old_sale_price' => 15.00,
            'new_sale_price' => 13.00,
            'source' => 'purchase',
            'reference' => 'FAC-101',
        ]);
        $h2->created_at = now()->subDays(2);
        $h2->updated_at = now()->subDays(2);
        $h2->save();

        $h3 = new ProductPriceHistory([
            'product_id' => $product->id,
            'user_id' => $admin->id,
            'supplier_id' => $supplierA->id,
            'old_unit_cost' => 8.00,
            'new_unit_cost' => 12.00,
            'old_sale_price' => 13.00,
            'new_sale_price' => 19.00,
            'source' => 'purchase',
            'reference' => 'FAC-102',
        ]);
        $h3->created_at = now()->subDay();
        $h3->updated_at = now()->subDay();
        $h3->save();

        $adminRes = $this->getJson("/api/products/{$product->id}/price-history");
        $adminRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.supplier_name', 'Proveedor Alfa')
            ->assertJsonPath('data.0.reference', 'FAC-102')
            ->assertJsonPath('summary.lowest_cost.cost', 8)
            ->assertJsonPath('summary.lowest_cost.supplier_name', 'Proveedor Beta')
            ->assertJsonPath('summary.lowest_cost.reference', 'FAC-101')
            ->assertJsonPath('summary.highest_cost.cost', 12)
            ->assertJsonPath('summary.highest_cost.supplier_name', 'Proveedor Alfa')
            ->assertJsonPath('summary.highest_cost.reference', 'FAC-102')
            ->assertJsonPath('summary.last_cost_variation_pct', 50);

        // Rol Supervisor (2) no tiene products.view_cost
        $this->actingAsRole(2);
        $supervisorRes = $this->getJson("/api/products/{$product->id}/price-history");
        $supervisorRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('summary', null)
            ->assertJsonPath('data.0.old_unit_cost', null)
            ->assertJsonPath('data.0.new_unit_cost', null)
            ->assertJsonPath('data.0.new_sale_price', 19);
    }

    public function test_backfill_command_populates_from_approved_invoices_and_is_idempotent(): void
    {
        $user = $this->actingAsRole(1);
        $supplier = $this->makeSupplier('Drogueria Central');
        $product = $this->makeProduct();

        $approvedInvoice = $this->makeInvoice($supplier, $user, [
            'invoice_number' => 'FAC-HIST-01',
            'status' => 'ordered',
            'created_invoice_date' => '2026-01-15',
        ]);

        InvoiceDetail::create([
            'invoice_id' => $approvedInvoice->id,
            'product_id' => $product->id,
            'lot_number' => 'L-HIST-1',
            'expiration_date' => '2027-06-01',
            'quantity' => 10,
            'unit_cost' => 7.25,
            'total_cost' => 72.50,
            'location' => 'PRINCIPAL',
        ]);

        // Factura pendiente: debe ser excluida del backfill
        $pendingInvoice = $this->makeInvoice($supplier, $user, [
            'invoice_number' => 'FAC-PEND-01',
            'status' => 'pending',
        ]);

        InvoiceDetail::create([
            'invoice_id' => $pendingInvoice->id,
            'product_id' => $product->id,
            'lot_number' => 'L-PEND-1',
            'expiration_date' => '2027-06-01',
            'quantity' => 5,
            'unit_cost' => 9.00,
            'total_cost' => 45.00,
            'location' => 'PRINCIPAL',
        ]);

        // Factura eliminada: debe ser excluida del backfill
        $deletedInvoice = $this->makeInvoice($supplier, $user, [
            'invoice_number' => 'FAC-DEL-01',
            'status' => 'deleted',
        ]);

        InvoiceDetail::create([
            'invoice_id' => $deletedInvoice->id,
            'product_id' => $product->id,
            'lot_number' => 'L-DEL-1',
            'expiration_date' => '2027-06-01',
            'quantity' => 5,
            'unit_cost' => 11.00,
            'total_cost' => 55.00,
            'location' => 'PRINCIPAL',
        ]);

        // Dry-run no debe escribir en BD
        $this->artisan('products:backfill-price-history', ['--dry-run' => true])
            ->assertExitCode(0);
        $this->assertSame(0, ProductPriceHistory::count());

        // Primera ejecución real: inserta únicamente la factura aprobada
        $this->artisan('products:backfill-price-history')
            ->assertExitCode(0);

        $this->assertSame(1, ProductPriceHistory::count());
        $record = ProductPriceHistory::first();
        $this->assertNotNull($record);
        $this->assertSame($product->id, $record->product_id);
        $this->assertSame($supplier->id, $record->supplier_id);
        $this->assertSame('purchase', $record->source);
        $this->assertSame('FAC-HIST-01', $record->reference);
        $this->assertEquals(7.25, (float) $record->new_unit_cost);
        $this->assertSame('2026-01-15', $record->created_at?->format('Y-m-d'));

        // Segunda ejecución real: idempotente, no duplica
        $this->artisan('products:backfill-price-history')
            ->assertExitCode(0);

        $this->assertSame(1, ProductPriceHistory::count());
    }

    public function test_backfill_command_falls_back_to_invoice_created_at_when_invoice_date_is_out_of_range(): void
    {
        $user = $this->actingAsRole(1);
        $supplier = $this->makeSupplier('Drogueria Fecha Invalida');
        $product = $this->makeProduct();

        $invoice = $this->makeInvoice($supplier, $user, [
            'invoice_number' => 'FAC-BAD-DATE-01',
            'status' => 'ordered',
            'created_invoice_date' => '2026-02-10',
        ]);

        // Simular dato histórico mal tipeado en BD (fuera de rango TIMESTAMP de MySQL)
        \Illuminate\Support\Facades\DB::table('invoices')
            ->where('id', $invoice->id)
            ->update([
                'created_invoice_date' => '0006-01-13',
                'created_at' => '2026-02-10 14:30:00',
            ]);

        InvoiceDetail::create([
            'invoice_id' => $invoice->id,
            'product_id' => $product->id,
            'lot_number' => 'L-BAD-1',
            'expiration_date' => '2027-06-01',
            'quantity' => 5,
            'unit_cost' => 6.50,
            'total_cost' => 32.50,
            'location' => 'PRINCIPAL',
        ]);

        $this->artisan('products:backfill-price-history')
            ->assertExitCode(0);

        $record = ProductPriceHistory::where('product_id', $product->id)
            ->where('reference', 'FAC-BAD-DATE-01')
            ->first();

        $this->assertNotNull($record);
        $this->assertSame('2026-02-10 14:30:00', $record->created_at?->format('Y-m-d H:i:s'));
    }
}
