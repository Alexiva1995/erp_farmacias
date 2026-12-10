<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProductSoftDeleteSyncTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;
    private Laboratory $laboratory;
    private Origin $origin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->category = Category::factory()->create();
        $this->laboratory = Laboratory::create(['name' => 'Lab Sync Test']);
        $this->origin = Origin::create(['name' => 'Nacional']);
    }

    private function makeProduct(array $overrides = []): Product
    {
        return Product::create(array_merge([
            'name' => 'Producto Sync ' . uniqid(),
            'active_ingredient' => 'Ibuprofeno',
            'barcode' => '750' . random_int(100000000, 999999999),
            'category_id' => $this->category->id,
            'laboratory_id' => $this->laboratory->id,
            'origin_id' => $this->origin->id,
            'is_pending_approval' => false,
            'is_deleted' => false,
        ], $overrides));
    }

    public function test_direct_delete_and_restore_sync_deleted_at_and_is_deleted(): void
    {
        $product = $this->makeProduct();

        // Borrado lógico directo sin pasar por ProductActionService
        $product->delete();

        $deletedRow = Product::withoutGlobalScopes()->withTrashed()->findOrFail($product->id);
        $this->assertNotNull($deletedRow->deleted_at);
        $this->assertTrue((bool) $deletedRow->is_deleted);

        // Restauración directa
        $deletedRow->restore();

        $restoredRow = Product::findOrFail($product->id);
        $this->assertNull($restoredRow->deleted_at);
        $this->assertFalse((bool) $restoredRow->is_deleted);
    }

    public function test_deleted_at_indexes_exist_on_products_table(): void
    {
        $this->assertTrue(Schema::hasIndex('products', 'idx_products_deleted_at'));
        $this->assertTrue(Schema::hasIndex('products', 'idx_products_stock_deleted_at_lab'));
    }

    public function test_pending_approval_product_is_not_marked_as_soft_deleted(): void
    {
        $pending = $this->makeProduct([
            'is_pending_approval' => true,
            'is_deleted' => false,
        ]);

        $fresh = Product::withoutGlobalScopes()->withTrashed()->findOrFail($pending->id);
        $this->assertNull($fresh->deleted_at);
        $this->assertFalse((bool) $fresh->is_deleted);
        $this->assertTrue((bool) $fresh->is_pending_approval);
    }
}
