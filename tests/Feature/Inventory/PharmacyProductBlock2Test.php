<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PharmacyProductBlock2Test extends TestCase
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

        $this->category = Category::factory()->create();
        $this->laboratory = Laboratory::create(['name' => 'Lab Test']);
        $this->origin = Origin::create(['name' => 'Nacional']);

        $user = User::factory()->create([
            'role_id' => 1,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($user);
    }

    private function basePayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Producto Test ' . uniqid(),
            'active_ingredient' => 'Ibuprofeno',
            'barcode' => '750' . random_int(100000000, 999999999),
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'origin_id' => $this->origin->id,
            'unit_cost' => 5.00,
            'sale_price' => 10.00,
            'iva' => 0,
            'psychotropic' => 0,
            'is_colombian_origin' => 0,
        ], $overrides);
    }

    public function test_create_and_update_stock_thresholds_and_reject_invalid_max_stock(): void
    {
        $createRes = $this->postJson('/api/products', $this->basePayload([
            'min_stock' => 5.5,
            'reorder_point' => 10,
            'max_stock' => 50,
        ]));

        $createRes->assertCreated()
            ->assertJsonPath('product.min_stock', 5.5)
            ->assertJsonPath('product.reorder_point', 10)
            ->assertJsonPath('product.max_stock', 50);

        $productId = (int) $createRes->json('product.id');

        $updateRes = $this->putJson("/api/products/{$productId}", [
            'min_stock' => 8,
            'reorder_point' => 15,
            'max_stock' => 80,
        ]);

        $updateRes->assertOk()
            ->assertJsonPath('product.min_stock', 8)
            ->assertJsonPath('product.reorder_point', 15)
            ->assertJsonPath('product.max_stock', 80);

        // max_stock < min_stock debe devolver 422
        $invalidCreate = $this->postJson('/api/products', $this->basePayload([
            'min_stock' => 20,
            'max_stock' => 10,
        ]));
        $invalidCreate->assertStatus(422)->assertJsonValidationErrors(['max_stock']);

        $invalidUpdate = $this->putJson("/api/products/{$productId}", [
            'min_stock' => 30,
            'max_stock' => 15,
        ]);
        $invalidUpdate->assertStatus(422)->assertJsonValidationErrors(['max_stock']);
    }

    public function test_create_and_update_fractional_sale_and_validate_required_fields(): void
    {
        // Falta fraction_unit_name y fractions_per_box cuando allow_fractional_sale = true
        $missingFields = $this->postJson('/api/products', $this->basePayload([
            'allow_fractional_sale' => true,
        ]));
        $missingFields->assertStatus(422)
            ->assertJsonValidationErrors(['fraction_unit_name', 'fractions_per_box']);

        // fractions_per_box < 2 debe devolver 422
        $tooSmall = $this->postJson('/api/products', $this->basePayload([
            'allow_fractional_sale' => true,
            'fraction_unit_name' => 'Blíster',
            'fractions_per_box' => 1,
        ]));
        $tooSmall->assertStatus(422)->assertJsonValidationErrors(['fractions_per_box']);

        // Creación válida con venta fraccionada
        $createRes = $this->postJson('/api/products', $this->basePayload([
            'sale_price' => 12.00,
            'allow_fractional_sale' => true,
            'fraction_unit_name' => 'Blíster',
            'fractions_per_box' => 3,
            'fraction_sale_price' => 4.25,
        ]));

        $createRes->assertCreated()
            ->assertJsonPath('product.allow_fractional_sale', true)
            ->assertJsonPath('product.fraction_unit_name', 'Blíster')
            ->assertJsonPath('product.fractions_per_box', 3)
            ->assertJsonPath('product.fraction_sale_price', 4.25);

        $productId = (int) $createRes->json('product.id');

        $updateRes = $this->putJson("/api/products/{$productId}", [
            'allow_fractional_sale' => true,
            'fraction_unit_name' => 'Sobre',
            'fractions_per_box' => 6,
            'fraction_sale_price' => 2.10,
        ]);

        $updateRes->assertOk()
            ->assertJsonPath('product.fraction_unit_name', 'Sobre')
            ->assertJsonPath('product.fractions_per_box', 6)
            ->assertJsonPath('product.fraction_sale_price', 2.1);
    }

    public function test_alternate_barcodes_save_search_and_enforce_strict_uniqueness(): void
    {
        $existingProduct = Product::create([
            'name' => 'Producto Existente',
            'active_ingredient' => 'Paracetamol',
            'barcode' => '7501111111111',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'origin_id' => $this->origin->id,
            'unit_cost' => 2.00,
            'sale_price' => 4.00,
            'is_active' => 1,
            'is_pending_approval' => false,
        ]);

        ProductBarcode::create([
            'product_id' => $existingProduct->id,
            'barcode' => '7502222222222',
            'label' => 'Empaque Antiguo',
        ]);

        // Crear producto con códigos alternos válidos
        $createRes = $this->postJson('/api/products', $this->basePayload([
            'name' => 'Omeprazol 20mg',
            'barcode' => '7503333333333',
            'alternate_barcodes' => [
                ['barcode' => '7504444444444', 'label' => 'Versión COL'],
                ['barcode' => '7505555555555', 'label' => 'Empaque Promo'],
            ],
        ]));

        $createRes->assertCreated()
            ->assertJsonCount(2, 'product.alternate_barcodes');

        $productId = (int) $createRes->json('product.id');

        $this->assertDatabaseHas('product_barcodes', [
            'product_id' => $productId,
            'barcode' => '7504444444444',
            'label' => 'Versión COL',
        ]);

        // Búsqueda en listado por q con código alterno
        $listRes = $this->getJson('/api/products?q=7504444444444');
        $listRes->assertOk();
        $this->assertContains($productId, collect($listRes->json('data'))->pluck('id')->all());

        // Búsqueda en search-by-barcode con código alterno
        $this->getJson('/api/products/search-by-barcode?barcode=7505555555555')
            ->assertOk()
            ->assertJsonPath('data.id', $productId);

        // Búsqueda en POS /barcode/{barcode} con código alterno
        $this->getJson('/api/barcode/7504444444444')
            ->assertOk()
            ->assertJsonPath('id', $productId);

        // Rechazar 422 si duplica contra products.barcode de otro producto
        $this->postJson('/api/products', $this->basePayload([
            'alternate_barcodes' => [
                ['barcode' => '7501111111111', 'label' => 'Duplicado Main'],
            ],
        ]))->assertStatus(422)->assertJsonValidationErrors(['alternate_barcodes.0.barcode']);

        // Rechazar 422 si duplica contra product_barcodes.barcode de otro producto
        $this->postJson('/api/products', $this->basePayload([
            'alternate_barcodes' => [
                ['barcode' => '7502222222222', 'label' => 'Duplicado Alt'],
            ],
        ]))->assertStatus(422)->assertJsonValidationErrors(['alternate_barcodes.0.barcode']);

        // Rechazar 422 si viene repetido dentro del mismo payload
        $this->postJson('/api/products', $this->basePayload([
            'alternate_barcodes' => [
                ['barcode' => '7506666666666', 'label' => 'Uno'],
                ['barcode' => '7506666666666', 'label' => 'Repetido'],
            ],
        ]))->assertStatus(422)->assertJsonValidationErrors(['alternate_barcodes.1.barcode']);

        // Rechazar 422 si el alterno coincide con el barcode principal del mismo payload
        $this->postJson('/api/products', $this->basePayload([
            'barcode' => '7507777777777',
            'alternate_barcodes' => [
                ['barcode' => '7507777777777', 'label' => 'Igual al principal'],
            ],
        ]))->assertStatus(422)->assertJsonValidationErrors(['alternate_barcodes.0.barcode']);
    }
}
