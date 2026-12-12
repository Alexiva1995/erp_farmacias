<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Exports\ProductsExport;
use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\GroupsProduct;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class PharmacyProductBlock4Test extends TestCase
{
    use RefreshDatabase;

    private Category $category;
    private Laboratory $laboratory;
    private Origin $origin;
    private GroupsProduct $group;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 1], ['name' => 'Admin']);
        Role::firstOrCreate(['id' => 3], ['name' => 'Empleado']);

        GeneralSetting::firstOrCreate([], [
            'app_name' => 'Test Pharmacy',
            'business_type' => 'pharmacy',
            'default_currency' => 'USD',
        ]);

        $this->category = Category::factory()->create();
        $this->laboratory = Laboratory::create(['name' => 'Lab Test']);
        $this->origin = Origin::create(['name' => 'Nacional']);
        $this->group = GroupsProduct::create(['name' => 'Analgésicos']);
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
            'unit_cost' => 5.00,
            'sale_price' => 10.00,
            'iva' => false,
            'no_pvp' => false,
            'is_active' => 1,
            'is_pending_approval' => false,
        ], $overrides));
    }

    public function test_merge_rejects_self_merge_and_safely_merges_lots_barcodes_and_flags(): void
    {
        $this->actingAsRole(1);

        $keep = $this->makeProduct([
            'name' => 'Producto Destino',
            'barcode' => '7501000000001',
            'psychotropic' => false,
            'requires_cold_chain' => false,
        ]);

        $source = $this->makeProduct([
            'name' => 'Producto Origen',
            'barcode' => '7502000000002',
            'psychotropic' => true,
            'requires_cold_chain' => true,
        ]);

        ProductLot::create([
            'product_id' => $source->id,
            'lot_number' => 'LOT-SRC-1',
            'quantity' => 12,
            'unit_cost' => 5.00,
            'expiration_date' => now()->addYear()->format('Y-m-d'),
        ]);

        // Auto-fusión debe devolver 422
        $this->postJson('/api/products/merge', [
            'product_id_1' => $keep->id,
            'product_id_2' => $keep->id,
            'keep_product_id' => $keep->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['product_id_2']);

        // Fusión válida
        $this->postJson('/api/products/merge', [
            'product_id_1' => $source->id,
            'product_id_2' => $keep->id,
            'keep_product_id' => $keep->id,
        ])->assertOk();

        $keep->refresh();
        $this->assertTrue((bool) $keep->psychotropic);
        $this->assertTrue((bool) $keep->requires_cold_chain);

        // Lote movido al destino
        $this->assertDatabaseHas('product_lots', [
            'product_id' => $keep->id,
            'lot_number' => 'LOT-SRC-1',
            'quantity' => 12,
        ]);

        // Barcode del origen preservado como código alterno del destino
        $this->assertDatabaseHas('product_barcodes', [
            'product_id' => $keep->id,
            'barcode' => '7502000000002',
        ]);

        // Origen marcado con SoftDeletes
        $this->assertSoftDeleted('products', ['id' => $source->id]);
    }

    public function test_bulk_actions_update_fields_for_admin_and_forbid_unauthorized_roles(): void
    {
        $newLab = Laboratory::create(['name' => 'Lab Nuevo']);
        $p1 = $this->makeProduct(['is_active' => 1, 'requires_cold_chain' => false, 'exclude_from_promotions' => false]);
        $p2 = $this->makeProduct(['is_active' => 1, 'requires_cold_chain' => false, 'exclude_from_promotions' => false]);

        // Rol 3 sin permisos de edición/eliminación recibe 403
        $this->actingAsRole(3);
        $this->postJson('/api/products/bulk-actions', [
            'ids' => [$p1->id],
            'action' => 'change-laboratory',
            'value' => $newLab->id,
        ])->assertStatus(403);

        $this->postJson('/api/products/bulk-actions', [
            'ids' => [$p1->id],
            'action' => 'delete',
        ])->assertStatus(403);

        // Admin (rol 1) ejecuta las nuevas acciones masivas
        $this->actingAsRole(1);
        $ids = [$p1->id, $p2->id];

        $this->postJson('/api/products/bulk-actions', [
            'ids' => $ids,
            'action' => 'change-laboratory',
            'value' => $newLab->id,
        ])->assertOk();

        $this->postJson('/api/products/bulk-actions', [
            'ids' => $ids,
            'action' => 'change-group',
            'value' => $this->group->id,
        ])->assertOk();

        $this->postJson('/api/products/bulk-actions', [
            'ids' => $ids,
            'action' => 'set-active',
            'value' => false,
        ])->assertOk();

        $this->postJson('/api/products/bulk-actions', [
            'ids' => $ids,
            'action' => 'set-cold-chain',
            'value' => true,
        ])->assertOk();

        $this->postJson('/api/products/bulk-actions', [
            'ids' => $ids,
            'action' => 'set-exclude-promotions',
            'value' => true,
        ])->assertOk();

        foreach ($ids as $id) {
            $this->assertDatabaseHas('products', [
                'id' => $id,
                'laboratory_id' => $newLab->id,
                'group_id' => $this->group->id,
                'is_active' => 0,
                'requires_cold_chain' => 1,
                'exclude_from_promotions' => 1,
            ]);
        }
    }

    public function test_export_applies_block3_filters_and_hides_cost_and_price_when_unauthorized(): void
    {
        config()->set('product_permissions.roles.3', [
            'products.view',
            'products.export',
        ]);

        $match = $this->makeProduct([
            'name' => 'Producto Frio Reorden',
            'requires_cold_chain' => true,
            'reorder_point' => 10,
            'unit_cost' => 12.00,
            'sale_price' => 25.00,
        ]);
        ProductLot::create([
            'product_id' => $match->id,
            'lot_number' => 'LOT-EXP-1',
            'quantity' => 3,
            'unit_cost' => 12.00,
            'expiration_date' => now()->addYear()->format('Y-m-d'),
        ]);

        $nonMatch = $this->makeProduct([
            'name' => 'Producto Normal',
            'requires_cold_chain' => false,
            'reorder_point' => 2,
        ]);

        Excel::fake();
        $this->actingAsRole(3);

        $this->get('/api/products/export?format=xlsx&low_reorder=1&requires_cold_chain=1')
            ->assertOk();

        Excel::assertDownloaded('productos-' . now()->format('Y-m-d') . '.xlsx', function (ProductsExport $export) use ($match, $nonMatch) {
            $headings = $export->headings();
            $rows = $export->query()->get();
            $ids = $rows->pluck('id')->all();

            return !in_array('Costo', $headings, true)
                && !in_array('P.V.P', $headings, true)
                && in_array($match->id, $ids, true)
                && !in_array($nonMatch->id, $ids, true);
        });
    }

    public function test_shelf_labels_pdf_returns_pdf_for_authorized_user_and_403_without_view_price(): void
    {
        config()->set('product_permissions.roles.3', [
            'products.view',
        ]);

        $product = $this->makeProduct(['name' => 'Acetaminofen 500mg', 'sale_price' => 4.50, 'iva' => true]);

        // Sin products.view_price -> 403
        $this->actingAsRole(3);
        $this->postJson('/api/products/shelf-labels', [
            'product_ids' => [$product->id],
            'format' => 'letter',
        ])->assertStatus(403);

        // Admin -> 200 PDF en letter y thermal
        $this->actingAsRole(1);

        $letterRes = $this->post('/api/products/shelf-labels', [
            'product_ids' => [$product->id],
            'format' => 'letter',
            'currency' => 'USD',
        ]);
        $letterRes->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $letterRes->headers->get('Content-Type'));

        $thermalRes = $this->post('/api/products/shelf-labels', [
            'product_ids' => [$product->id],
            'format' => 'thermal',
            'currency' => 'USD',
        ]);
        $thermalRes->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $thermalRes->headers->get('Content-Type'));
    }
}
