<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\GeneralSetting;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductChronicFieldsTest extends TestCase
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

    public function test_create_and_update_product_preserves_is_chronic_and_treatment_duration_days(): void
    {
        $createResponse = $this->postJson('/api/products', [
            'name' => 'Losartán 50mg',
            'active_ingredient' => 'Losartán',
            'laboratory_id' => $this->laboratory->id,
            'category_id' => $this->category->id,
            'origin_id' => $this->origin->id,
            'unit_cost' => 4.00,
            'sale_price' => 8.00,
            'iva' => 0,
            'psychotropic' => 0,
            'is_colombian_origin' => 0,
            'is_chronic' => true,
            'treatment_duration_days' => 15,
        ]);

        $createResponse->assertCreated();
        $productId = (int) $createResponse->json('product.id');

        $this->assertDatabaseHas('products', [
            'id' => $productId,
            'is_chronic' => 1,
            'treatment_duration_days' => 15,
        ]);

        // Editar otro campo (name) sin enviar is_chronic ni treatment_duration_days no debe borrarlos
        $updateNameResponse = $this->putJson("/api/products/{$productId}", [
            'name' => 'Losartán 50mg Caja x30',
        ]);

        $updateNameResponse->assertOk();

        $this->assertDatabaseHas('products', [
            'id' => $productId,
            'name' => 'LOSARTÁN 50MG CAJA X30',
            'is_chronic' => 1,
            'treatment_duration_days' => 15,
        ]);

        // Actualizar explícitamente is_chronic y treatment_duration_days debe persistir los nuevos valores
        $updateChronicResponse = $this->putJson("/api/products/{$productId}", [
            'is_chronic' => false,
            'treatment_duration_days' => 60,
        ]);

        $updateChronicResponse->assertOk();

        $this->assertDatabaseHas('products', [
            'id' => $productId,
            'is_chronic' => 0,
            'treatment_duration_days' => 60,
        ]);
    }
}
