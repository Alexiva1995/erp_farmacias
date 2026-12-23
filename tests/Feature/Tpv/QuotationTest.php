<?php

namespace Tests\Feature\Tpv;

use App\Models\Client;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuotationTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_store_quotation()
    {
        $user = User::create([
            'name' => 'Test User',
            'username' => 'testuser',
            'email' => 'test@example.com',
            'password_hash' => bcrypt('password'),
        ]);
        $client = Client::create(['name' => 'Juan Perez', 'identification' => 'V12345678']);
        $product = Product::factory()->create([
            'sale_price' => 10.00,
            'is_active' => 1,
        ]);
        ProductLot::create([
            'product_id' => $product->id,
            'lot_number' => 'LOT-TEST-1',
            'expiration_date' => now()->addYear(),
            'quantity' => 10,
        ]);

        $response = $this->actingAs($user)->postJson('/api/tpv/quotations', [
            'total_amount_usd' => 8.00,
            'total_iva_usd' => 0,
            'grand_total_usd' => 8.00,
            'currency' => 'USD',
            'client_id' => $client->id,
            'products' => [
                [
                    'id' => $product->id,
                    'quantity' => 1,
                ]
            ]
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'message',
                'quotation' => ['id', 'vat', 'total', 'client_id']
            ]);

        $this->assertDatabaseHas('quotations', [
            'total' => 8.00,
            'client_id' => $client->id,
        ]);
    }

    public function test_can_show_quotation_products()
    {
        $user = User::create([
            'name' => 'Test User 2',
            'username' => 'testuser2',
            'email' => 'test2@example.com',
            'password_hash' => bcrypt('password'),
        ]);
        $client = Client::create(['name' => 'Juan Perez', 'identification' => 'V12345678']);
        $product = Product::factory()->create();
        ProductLot::create([
            'product_id' => $product->id,
            'lot_number' => 'LOT-TEST-2',
            'expiration_date' => now()->addYear(),
            'quantity' => 10,
        ]);

        $storeResponse = $this->actingAs($user)->postJson('/api/tpv/quotations', [
            'total_amount_usd' => 15.00,
            'total_iva_usd' => 0,
            'grand_total_usd' => 15.00,
            'currency' => 'USD',
            'client_id' => $client->id,
            'products' => [
                [
                    'id' => $product->id,
                    'quantity' => 2,
                ]
            ]
        ]);

        $quotationId = $storeResponse->json('quotation.id');

        $response = $this->actingAs($user)->getJson("/api/tpv/quotations/{$quotationId}/products");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'quotation_id',
                'products',
                'client',
            ]);
    }

    public function test_cannot_store_quotation_with_zero_stock_product()
    {
        $user = User::create([
            'name' => 'Test User 3',
            'username' => 'testuser3',
            'email' => 'test3@example.com',
            'password_hash' => bcrypt('password'),
        ]);
        $client = Client::create(['name' => 'Maria Lopez', 'identification' => 'V87654321']);
        $product = Product::factory()->create([
            'sale_price' => 10.00,
            'is_active' => 1,
        ]);

        $response = $this->actingAs($user)->postJson('/api/tpv/quotations', [
            'total_amount_usd' => 10.00,
            'total_iva_usd' => 0,
            'grand_total_usd' => 10.00,
            'currency' => 'USD',
            'client_id' => $client->id,
            'products' => [
                [
                    'id' => $product->id,
                    'quantity' => 1,
                ]
            ]
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('error_code', 'INSUFFICIENT_STOCK');
    }

    public function test_draft_quotation_is_hidden_from_tpv_today_until_finalized()
    {
        $user = User::create([
            'name' => 'Test User 4',
            'username' => 'testuser4',
            'email' => 'test4@example.com',
            'password_hash' => bcrypt('password'),
        ]);
        $client = Client::create(['name' => 'Carlos Diaz', 'identification' => 'V11223344']);
        $product = Product::factory()->create([
            'sale_price' => 10.00,
            'is_active' => 1,
        ]);
        ProductLot::create([
            'product_id' => $product->id,
            'lot_number' => 'LOT-TEST-4',
            'expiration_date' => now()->addYear(),
            'quantity' => 5,
        ]);

        // Crear borrador (reserva de número al agregar primer producto)
        $draftResponse = $this->actingAs($user)->postJson('/api/tpv/quotations', [
            'total_amount_usd' => 10.00,
            'total_iva_usd' => 0,
            'grand_total_usd' => 10.00,
            'currency' => 'USD',
            'status' => 'draft',
            'client_id' => $client->id,
            'products' => [
                [
                    'id' => $product->id,
                    'quantity' => 1,
                ]
            ]
        ]);

        $draftResponse->assertStatus(201)
            ->assertJsonPath('quotation.status', 'draft');
        $quotationId = $draftResponse->json('quotation.id');

        // No debe aparecer en bandeja de TPV hoy
        $todayDraft = $this->actingAs($user)->getJson('/api/tpv/quotations/today');
        $todayDraft->assertStatus(200)
            ->assertJsonPath('counts.open', 0)
            ->assertJsonCount(0, 'data');

        // No debe poder pasar a caja mientras sea borrador
        $checkoutDraft = $this->actingAs($user)->postJson("/api/tpv/quotations/{$quotationId}/checkout");
        $checkoutDraft->assertStatus(409);

        // Finalizar cotización (marcar como lista para caja)
        $finalizeResponse = $this->actingAs($user)->putJson("/api/tpv/quotations/{$quotationId}", [
            'total_amount_usd' => 10.00,
            'total_iva_usd' => 0,
            'grand_total_usd' => 10.00,
            'currency' => 'USD',
            'status' => 'open',
            'client_id' => $client->id,
            'products' => [
                [
                    'id' => $product->id,
                    'quantity' => 1,
                ]
            ]
        ]);

        $finalizeResponse->assertStatus(200)
            ->assertJsonPath('quotation.status', 'open');

        // Ahora sí debe aparecer en bandeja de TPV hoy como abierta
        $todayOpen = $this->actingAs($user)->getJson('/api/tpv/quotations/today?status=open');
        $todayOpen->assertStatus(200)
            ->assertJsonPath('counts.open', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $quotationId);
    }

    public function test_today_quotations_includes_last_48_hours_only()
    {
        $user = User::create([
            'name' => 'Test User 48h',
            'username' => 'testuser48h',
            'email' => 'test48h@example.com',
            'password_hash' => bcrypt('password'),
        ]);
        $client = Client::create(['name' => 'Cliente 48h', 'identification' => 'V55555555']);

        $recent = \App\Models\Quotation::create([
            'currency' => 'USD',
            'vat' => 0,
            'total' => 25.00,
            'status' => 'open',
            'created_by' => $user->id,
            'client_id' => $client->id,
        ]);
        \App\Models\Quotation::where('id', $recent->id)->update([
            'created_at' => now()->subHours(36),
        ]);

        $expired = \App\Models\Quotation::create([
            'currency' => 'USD',
            'vat' => 0,
            'total' => 40.00,
            'status' => 'open',
            'created_by' => $user->id,
            'client_id' => $client->id,
        ]);
        \App\Models\Quotation::where('id', $expired->id)->update([
            'created_at' => now()->subHours(49),
        ]);

        $response = $this->actingAs($user)->getJson('/api/tpv/quotations/today?status=open');
        $response->assertStatus(200)
            ->assertJsonPath('counts.open', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $recent->id);
    }
}
