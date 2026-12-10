<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\GeneralSetting;
use App\Models\GroupsProduct;
use App\Models\Laboratory;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductCatalogSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['id' => 1], ['name' => 'Admin']);

        GeneralSetting::firstOrCreate([], [
            'app_name' => 'Test Pharmacy',
            'business_type' => 'pharmacy',
            'default_currency' => 'USD',
        ]);

        $user = User::factory()->create([
            'role_id' => 1,
            'is_active' => true,
            'require_2fa' => false,
        ]);

        Sanctum::actingAs($user);
    }

    public function test_groups_consult_all_returns_all_without_query_and_filters_with_limit(): void
    {
        GroupsProduct::create(['name' => 'Analgésicos Alpha']);
        GroupsProduct::create(['name' => 'Analgésicos Beta']);
        GroupsProduct::create(['name' => 'Analgésicos Gamma']);
        GroupsProduct::create(['name' => 'Antibióticos Delta']);

        // Sin q: comportamiento retrocompatible, retorna todos los grupos
        $allResponse = $this->getJson('/api/groups/consult-all');
        $allResponse->assertOk();
        $this->assertCount(4, $allResponse->json('data'));

        // Con q y limit: filtra por coincidencia y respeta el límite
        $filteredResponse = $this->getJson('/api/groups/consult-all?q=Analgésicos&limit=2');
        $filteredResponse->assertOk();
        $filteredData = $filteredResponse->json('data');

        $this->assertCount(2, $filteredData);
        $this->assertSame('Analgésicos Alpha', $filteredData[0]['name']);
        $this->assertSame('Analgésicos Beta', $filteredData[1]['name']);
    }

    public function test_laboratories_returns_all_without_query_and_filters_with_limit(): void
    {
        Laboratory::create(['name' => 'Pharma Uno']);
        Laboratory::create(['name' => 'Pharma Dos']);
        Laboratory::create(['name' => 'Pharma Tres']);
        Laboratory::create(['name' => 'Genéricos Sur']);

        // Sin q: comportamiento retrocompatible, retorna todos los laboratorios
        $allResponse = $this->getJson('/api/laboratories');
        $allResponse->assertOk();
        $this->assertCount(4, $allResponse->json());

        // Con q y limit: filtra por coincidencia y respeta el límite
        $filteredResponse = $this->getJson('/api/laboratories?q=Pharma&limit=2');
        $filteredResponse->assertOk();
        $filteredData = $filteredResponse->json();

        $this->assertCount(2, $filteredData);
        $this->assertSame('Pharma Dos', $filteredData[0]['name']);
        $this->assertSame('Pharma Tres', $filteredData[1]['name']);
    }
}
