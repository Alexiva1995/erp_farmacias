<?php

declare(strict_types=1);

namespace Tests\Feature\Central;

use App\Contracts\Tenancy\SaasSubscriptionServiceInterface;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\SaasPlan;
use App\Models\SaasSeller;
use App\Models\SaasSubscription;
use App\Models\SaasSubscriptionPayment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Tenancy\TenantManagementService;
use Carbon\Carbon;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Stancl\Tenancy\Events\DatabaseCreated;
use Stancl\Tenancy\Events\DatabaseMigrated;
use Stancl\Tenancy\Events\TenantCreated;
use Stancl\Tenancy\Events\TenantDeleted;
use Tests\TestCase;

class SaasSettingsProofAndMasterShieldTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $sellerUserA;
    protected User $sellerUserB;
    protected SaasSeller $sellerA;
    protected SaasSeller $sellerB;
    protected SaasPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([
            TenantCreated::class,
            TenantDeleted::class,
            DatabaseCreated::class,
            DatabaseMigrated::class,
        ]);

        Role::firstOrCreate(['id' => RoleEnum::ADMIN->value], [
            'name' => 'Admin',
            'guard_name' => 'web',
            'menu_permissions' => ['*'],
        ]);

        Role::firstOrCreate(['id' => RoleEnum::ASESOR_COMERCIAL->value], [
            'name' => 'Asesor Comercial',
            'guard_name' => 'web',
            'menu_permissions' => [],
        ]);

        $this->admin = User::factory()->create(['role_id' => RoleEnum::ADMIN->value]);
        $this->sellerUserA = User::factory()->create(['role_id' => RoleEnum::ASESOR_COMERCIAL->value]);
        $this->sellerUserB = User::factory()->create(['role_id' => RoleEnum::ASESOR_COMERCIAL->value]);

        $this->sellerA = SaasSeller::create([
            'user_id' => $this->sellerUserA->id,
            'code' => 'VEND-A',
            'name' => 'Asesor A',
            'commission_type' => 'percentage',
            'commission_value' => 10.0,
            'is_active' => true,
            'access_enabled' => true,
        ]);

        $this->sellerB = SaasSeller::create([
            'user_id' => $this->sellerUserB->id,
            'code' => 'VEND-B',
            'name' => 'Asesor B',
            'commission_type' => 'percentage',
            'commission_value' => 10.0,
            'is_active' => true,
            'access_enabled' => true,
        ]);

        $this->plan = SaasPlan::create([
            'code' => 'pro_phase4',
            'name' => 'Pro',
            'billing_cycle' => 'monthly',
            'price_usd' => 50.00,
            'grace_days' => 5,
            'is_active' => true,
        ]);
    }

    public function test_admin_can_read_and_update_saas_settings_with_impact_preview(): void
    {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/central/saas/settings')
            ->assertOk()
            ->assertJsonPath('data.enforce_suspensions', false)
            ->assertJsonStructure([
                'data' => [
                    'enforce_suspensions',
                    'default_grace_days',
                    'past_due_days_before_suspension',
                    'default_cop_rate',
                    'impact_preview' => [
                        'would_move_to_grace',
                        'would_move_to_past_due',
                        'would_move_to_suspended',
                        'total_affected',
                        'excluded_master_count',
                    ],
                ],
            ]);

        $this->putJson('/api/central/saas/settings', [
            'enforce_suspensions' => false,
            'default_grace_days' => 6,
            'past_due_days_before_suspension' => 10,
            'default_cop_rate' => 4100,
            'admin_notify_email' => 'cobranzas@tovaerp.com',
            'binance_email' => 'pay@tovaerp.com',
            'bs_banco' => 'Banesco',
            'bs_cuenta' => '0134-0000-00-0000000000',
            'bs_titular' => 'Tova ERP',
            'bs_cedula' => 'J-12345678-9',
            'cop_cuenta' => '123456789',
            'cop_titular' => 'Tova ERP Colombia',
            'cop_cc' => '900123456-7',
        ])
            ->assertOk()
            ->assertJsonPath('data.default_grace_days', 6)
            ->assertJsonPath('data.past_due_days_before_suspension', 10)
            ->assertJsonPath('data.default_cop_rate', 4100);
    }

    public function test_seller_cannot_access_global_saas_settings(): void
    {
        Sanctum::actingAs($this->sellerUserA);

        $this->getJson('/api/central/saas/settings')->assertStatus(403);
        $this->putJson('/api/central/saas/settings', [
            'enforce_suspensions' => true,
            'default_grace_days' => 5,
            'past_due_days_before_suspension' => 7,
            'default_cop_rate' => 3400,
        ])->assertStatus(403);
    }

    public function test_payment_proof_access_control_isolates_sellers(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('saas/payment-proofs/comprobante-test.pdf', '%PDF-1.4 test');

        $tenant = Tenant::create([
            'id' => 'cliente_proof_a',
            'company_name' => 'Cliente Cartera A',
            'vertical' => 'pharmacy',
            'is_master' => false,
            'seller_id' => $this->sellerA->id,
        ]);

        $subscription = SaasSubscription::create([
            'tenant_id' => $tenant->id,
            'company_name' => $tenant->company_name,
            'saas_plan_id' => $this->plan->id,
            'plan_code' => $this->plan->code,
            'billing_cycle' => 'monthly',
            'license_key' => 'TOVA-PRFA-2026-0001-0001',
            'status' => 'active',
            'price_agreed_usd' => 50.00,
            'seller_id' => $this->sellerA->id,
            'current_period_ends_at' => Carbon::today()->addMonth()->format('Y-m-d'),
        ]);

        $payment = SaasSubscriptionPayment::create([
            'saas_subscription_id' => $subscription->id,
            'tenant_id' => $tenant->id,
            'plan_code' => $this->plan->code,
            'receipt_number' => 'SAAS-TEST-001',
            'amount_usd' => 50.00,
            'currency' => 'USD',
            'payment_method' => 'transfer',
            'proof_path' => 'saas/payment-proofs/comprobante-test.pdf',
            'status' => 'approved',
            'paid_at' => now(),
        ]);

        // Admin autorizado
        Sanctum::actingAs($this->admin);
        $this->get("/api/central/saas/payments/{$payment->id}/proof")->assertOk();

        // Asesor dueño de la cartera autorizado
        Sanctum::actingAs($this->sellerUserA);
        $this->get("/api/central/saas/payments/{$payment->id}/proof")->assertOk();

        // Asesor ajeno bloqueado con 403
        Sanctum::actingAs($this->sellerUserB);
        $this->get("/api/central/saas/payments/{$payment->id}/proof")->assertStatus(403);
    }

    public function test_master_tenant_is_shielded_in_billing_update_and_payment_registration(): void
    {
        $master = Tenant::create([
            'id' => 'tova_master_phase4',
            'company_name' => 'Tova Maestro',
            'vertical' => 'saas_admin',
            'is_master' => true,
            'is_branch_active' => true,
        ]);

        /** @var SaasSubscriptionServiceInterface $subscriptionService */
        $subscriptionService = app(SaasSubscriptionServiceInterface::class);
        $subscriptionService->syncTenantSubscription($master, ['status' => 'active']);

        /** @var TenantManagementService $managementService */
        $managementService = app(TenantManagementService::class);

        // No debe permitir asignar vendedor en updateTenantBilling
        try {
            $managementService->updateTenantBilling($master->id, [
                'plan' => 'pro',
                'monthly_price' => 0,
                'billing_date' => null,
                'seller_id' => $this->sellerA->id,
            ]);
            $this->fail('Se esperaba DomainException al intentar asignar vendedor al Tenant Maestro.');
        } catch (DomainException $e) {
            $this->assertNull($master->fresh()->seller_id);
        }

        // No debe permitir registrar pagos comerciales en registerPaymentAndRenew
        $this->expectException(DomainException::class);
        $subscriptionService->registerPaymentAndRenew([
            'tenant_id' => $master->id,
            'amount_usd' => 50.00,
            'payment_method' => 'transfer',
        ], $this->admin->id);
    }
}
