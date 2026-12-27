<?php

declare(strict_types=1);

namespace Tests\Feature\Central;

use App\Enums\RoleEnum;
use App\Enums\SaasCommissionTypeEnum;
use App\Enums\SaasSellerCommissionConceptEnum;
use App\Enums\SaasSellerCommissionStatusEnum;
use App\Models\Role;
use App\Models\SaasInvoice;
use App\Models\SaasPlan;
use App\Models\SaasSeller;
use App\Models\SaasSellerCommission;
use App\Models\SaasSubscription;
use App\Models\SaasSubscriptionPayment;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Stancl\Tenancy\Events\DatabaseCreated;
use Stancl\Tenancy\Events\DatabaseMigrated;
use Stancl\Tenancy\Events\TenantCreated;
use Stancl\Tenancy\Events\TenantDeleted;
use Tests\TestCase;

class SaasSellerCommissionsAndWalletTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    /**
     * Evita que migraciones externas de master_catalog intenten conectar a MySQL en SQLite.
     */
    protected function beforeRefreshingDatabase(): void
    {
        config()->set('database.connections.master_catalog', null);
    }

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

        $this->admin = User::factory()->create([
            'role_id' => RoleEnum::ADMIN->value,
        ]);

        Sanctum::actingAs($this->admin);
    }

    /**
     * Crea escenario base con vendedor alianza, cliente y suscripción activa.
     *
     * @return array{seller: SaasSeller, sellerUser: User, tenant: Tenant, subscription: SaasSubscription}
     */
    protected function createSellerScenario(): array
    {
        $sellerUser = User::factory()->create([
            'role_id' => RoleEnum::ASESOR_COMERCIAL->value,
        ]);

        $seller = SaasSeller::create([
            'code' => 'VEND-TEST-01',
            'name' => 'Asesor Prueba',
            'email' => $sellerUser->email,
            'user_id' => $sellerUser->id,
            'access_enabled' => true,
            'commission_type' => SaasCommissionTypeEnum::TIERED_PORTFOLIO->value,
            'commission_value' => 0,
            'monthly_goal_usd' => 500,
            'is_active' => true,
        ]);

        $tenant = Tenant::create([
            'id' => 'farmacia_comision_test',
            'company_name' => 'Farmacia Salud Total',
            'vertical' => 'pharmacy',
            'is_master' => false,
            'seller_id' => $seller->id,
        ]);

        $plan = SaasPlan::create([
            'code' => 'pro_test',
            'name' => 'Plan Pro',
            'billing_cycle' => 'monthly',
            'price_usd' => 100.00,
            'grace_days' => 5,
            'is_active' => true,
        ]);

        $subscription = SaasSubscription::create([
            'tenant_id' => $tenant->id,
            'company_name' => $tenant->company_name,
            'contact_email' => 'cliente@saludtotal.test',
            'saas_plan_id' => $plan->id,
            'plan_code' => $plan->code,
            'billing_cycle' => 'monthly',
            'license_key' => 'TOVA-COMM-2026-0001-0002',
            'status' => 'active',
            'price_agreed_usd' => 100.00,
            'seller_id' => $seller->id,
            'seller_name' => $seller->name,
            'current_period_ends_at' => now()->addMonth()->toDateString(),
        ]);

        return compact('seller', 'sellerUser', 'tenant', 'subscription');
    }

    public function test_generates_pending_commissions_for_first_month_and_recurring_idempotently(): void
    {
        ['seller' => $seller, 'tenant' => $tenant, 'subscription' => $subscription] = $this->createSellerScenario();

        $inv1 = SaasInvoice::create([
            'invoice_number' => 'SAAS-2026-0001',
            'tenant_id' => $tenant->id,
            'saas_subscription_id' => $subscription->id,
            'seller_id' => $seller->id,
            'company_name' => $tenant->company_name,
            'subtotal_usd' => 100.00,
            'discount_usd' => 0.00,
            'total_usd' => 100.00,
            'paid_usd' => 100.00,
            'balance_usd' => 0.00,
            'status' => 'paid',
            'issued_at' => now()->subMonths(2),
            'due_date' => now()->subMonths(2)->toDateString(),
        ]);

        $inv2 = SaasInvoice::create([
            'invoice_number' => 'SAAS-2026-0002',
            'tenant_id' => $tenant->id,
            'saas_subscription_id' => $subscription->id,
            'seller_id' => $seller->id,
            'company_name' => $tenant->company_name,
            'subtotal_usd' => 100.00,
            'discount_usd' => 0.00,
            'total_usd' => 100.00,
            'paid_usd' => 100.00,
            'balance_usd' => 0.00,
            'status' => 'paid',
            'issued_at' => now()->subMonth(),
            'due_date' => now()->subMonth()->toDateString(),
        ]);

        // Pago 1.er mes (100% = $100) y pago 2.do mes (15% = $15)
        SaasSubscriptionPayment::create([
            'receipt_number' => 'REC-2026-0001',
            'tenant_id' => $tenant->id,
            'saas_subscription_id' => $subscription->id,
            'saas_invoice_id' => $inv1->id,
            'amount_usd' => 100.00,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'payment_method' => 'transfer',
            'payment_cycle_type' => 'first_month',
            'status' => 'approved',
            'paid_at' => now()->subMonths(2),
        ]);

        SaasSubscriptionPayment::create([
            'receipt_number' => 'REC-2026-0002',
            'tenant_id' => $tenant->id,
            'saas_subscription_id' => $subscription->id,
            'saas_invoice_id' => $inv2->id,
            'amount_usd' => 100.00,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'payment_method' => 'transfer',
            'payment_cycle_type' => 'recurring',
            'status' => 'approved',
            'paid_at' => now()->subMonth(),
        ]);

        // 1. Primera generación retroactiva: debe crear 2 comisiones sumando $115
        $this->postJson('/api/central/saas/sellers/commissions/generate-pending', [])
            ->assertOk()
            ->assertJsonPath('data.commissions_created', 2)
            ->assertJsonPath('data.total_generated_usd', 115);

        // 2. Segunda ejecución: idempotente, cero duplicados
        $this->postJson('/api/central/saas/sellers/commissions/generate-pending', [])
            ->assertOk()
            ->assertJsonPath('data.commissions_created', 0)
            ->assertJsonPath('data.total_generated_usd', 0);

        // 3. Listado de vendedores expone pending_commissions_usd = 115
        $this->getJson('/api/central/saas/sellers')
            ->assertOk()
            ->assertJsonPath('data.0.pending_commissions_usd', 115);

        // 4. Desglose "Por Cobrar" devuelve cliente, concepto limpio y monto
        $this->getJson("/api/central/saas/sellers/{$seller->id}/pending-commissions")
            ->assertOk()
            ->assertJsonPath('summary.total_pending_usd', 115)
            ->assertJsonCount(2, 'data');
    }

    public function test_percentage_seller_gets_100_percent_on_first_month_and_can_recalculate_existing_commissions(): void
    {
        ['seller' => $seller, 'tenant' => $tenant, 'subscription' => $subscription] = $this->createSellerScenario();

        // Configurar vendedora con esquema porcentaje (15%) como en producción
        $seller->update([
            'commission_type' => SaasCommissionTypeEnum::PERCENTAGE->value,
            'commission_value' => 15.0,
        ]);

        $paymentClosing = SaasSubscriptionPayment::create([
            'receipt_number' => 'REC-PCT-0001',
            'tenant_id' => $tenant->id,
            'saas_subscription_id' => $subscription->id,
            'amount_usd' => 50.00,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'payment_method' => 'transfer',
            'payment_cycle_type' => 'first_month',
            'status' => 'approved',
            'paid_at' => now(),
        ]);

        $paymentRecurring = SaasSubscriptionPayment::create([
            'receipt_number' => 'REC-PCT-0002',
            'tenant_id' => $tenant->id,
            'saas_subscription_id' => $subscription->id,
            'amount_usd' => 30.00,
            'currency' => 'USD',
            'exchange_rate' => 1,
            'payment_method' => 'transfer',
            'payment_cycle_type' => 'recurring',
            'status' => 'approved',
            'paid_at' => now(),
        ]);

        // Simular comisión previamente generada mal (15% en cierre y descripción con factura)
        $badClosing = SaasSellerCommission::create([
            'seller_id' => $seller->id,
            'tenant_id' => $tenant->id,
            'client_name' => $tenant->company_name,
            'saas_subscription_payment_id' => $paymentClosing->id,
            'concept' => SaasSellerCommissionConceptEnum::FIRST_MONTH_CLOSING->value,
            'description' => 'Cierre 1.er mes (15%) — Factura INV-OLD-1',
            'period' => now()->format('Y-m'),
            'earned_at' => now(),
            'cutoff_date' => now()->addMonthNoOverflow()->day(5)->toDateString(),
            'base_amount_usd' => 50.00,
            'rate_percent' => 15.0,
            'commission_usd' => 7.50,
            'status' => SaasSellerCommissionStatusEnum::PENDING->value,
        ]);

        $badRecurring = SaasSellerCommission::create([
            'seller_id' => $seller->id,
            'tenant_id' => $tenant->id,
            'client_name' => $tenant->company_name,
            'saas_subscription_payment_id' => $paymentRecurring->id,
            'concept' => SaasSellerCommissionConceptEnum::RECURRING->value,
            'description' => 'Comisión recurrente (15%) — Factura INV-OLD-2',
            'period' => now()->format('Y-m'),
            'earned_at' => now(),
            'cutoff_date' => now()->addMonthNoOverflow()->day(5)->toDateString(),
            'base_amount_usd' => 30.00,
            'rate_percent' => 15.0,
            'commission_usd' => 4.50,
            'status' => SaasSellerCommissionStatusEnum::PENDING->value,
        ]);

        // Recalcular / corregir comisiones ya generadas
        $this->postJson('/api/central/saas/sellers/commissions/generate-pending', [
            'seller_id' => $seller->id,
            'recalculate' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.commissions_updated', 2);

        $badClosing->refresh();
        $badRecurring->refresh();

        $this->assertSame(100.0, (float) $badClosing->rate_percent);
        $this->assertSame(50.0, (float) $badClosing->commission_usd);
        $this->assertSame('Comisión Cierre', $badClosing->description);

        $this->assertSame(15.0, (float) $badRecurring->rate_percent);
        $this->assertSame(4.5, (float) $badRecurring->commission_usd);
        $this->assertSame('Comisión Mensualidad', $badRecurring->description);
    }

    public function test_monthly_cutoff_day_five_marks_previous_cycle_commissions_ready_for_payout(): void
    {
        ['seller' => $seller, 'tenant' => $tenant] = $this->createSellerScenario();

        $prevMonthCommission = SaasSellerCommission::create([
            'seller_id' => $seller->id,
            'tenant_id' => $tenant->id,
            'client_name' => $tenant->company_name,
            'concept' => SaasSellerCommissionConceptEnum::FIRST_MONTH_CLOSING->value,
            'description' => 'Cierre 1.er mes',
            'period' => '2026-11',
            'earned_at' => Carbon::parse('2026-11-20 12:00:00'),
            'cutoff_date' => '2026-12-05',
            'base_amount_usd' => 100.00,
            'rate_percent' => 100.00,
            'commission_usd' => 100.00,
            'status' => SaasSellerCommissionStatusEnum::PENDING->value,
        ]);

        $currentMonthCommission = SaasSellerCommission::create([
            'seller_id' => $seller->id,
            'tenant_id' => $tenant->id,
            'client_name' => $tenant->company_name,
            'concept' => SaasSellerCommissionConceptEnum::RECURRING->value,
            'description' => 'Comisión recurrente (15%)',
            'period' => '2026-12',
            'earned_at' => Carbon::parse('2026-12-10 12:00:00'),
            'cutoff_date' => '2027-01-05',
            'base_amount_usd' => 100.00,
            'rate_percent' => 15.00,
            'commission_usd' => 15.00,
            'status' => SaasSellerCommissionStatusEnum::PENDING->value,
        ]);

        $this->artisan('saas:close-seller-commissions', ['--date' => '2026-12-05'])
            ->assertSuccessful();

        $this->assertSame(
            SaasSellerCommissionStatusEnum::CLOSED_FOR_PAYOUT,
            $prevMonthCommission->fresh()->status
        );
        $this->assertSame(
            SaasSellerCommissionStatusEnum::PENDING,
            $currentMonthCommission->fresh()->status
        );
    }

    public function test_admin_can_settle_selected_commissions_and_revert_payout(): void
    {
        ['seller' => $seller, 'tenant' => $tenant] = $this->createSellerScenario();

        $c1 = SaasSellerCommission::create([
            'seller_id' => $seller->id,
            'tenant_id' => $tenant->id,
            'client_name' => $tenant->company_name,
            'concept' => SaasSellerCommissionConceptEnum::FIRST_MONTH_CLOSING->value,
            'description' => 'Cierre 1.er mes',
            'period' => '2026-11',
            'earned_at' => Carbon::parse('2026-11-15'),
            'cutoff_date' => '2026-12-05',
            'base_amount_usd' => 100.00,
            'rate_percent' => 100.00,
            'commission_usd' => 100.00,
            'status' => SaasSellerCommissionStatusEnum::CLOSED_FOR_PAYOUT->value,
        ]);

        $c2 = SaasSellerCommission::create([
            'seller_id' => $seller->id,
            'tenant_id' => $tenant->id,
            'client_name' => $tenant->company_name,
            'concept' => SaasSellerCommissionConceptEnum::RECURRING->value,
            'description' => 'Recurrente 15%',
            'period' => '2026-12',
            'earned_at' => Carbon::parse('2026-12-15'),
            'cutoff_date' => '2027-01-05',
            'base_amount_usd' => 100.00,
            'rate_percent' => 15.00,
            'commission_usd' => 15.00,
            'status' => SaasSellerCommissionStatusEnum::PENDING->value,
        ]);

        $payoutRes = $this->postJson("/api/central/saas/sellers/{$seller->id}/payouts", [
            'commission_ids' => [$c1->id, $c2->id],
            'payment_method' => 'transfer',
            'reference_number' => 'REF-9988',
            'paid_at' => '2026-12-26',
        ])->assertCreated()
            ->assertJsonPath('data.total_usd', 115)
            ->assertJsonPath('data.commissions_count', 2);

        $payoutId = (int) $payoutRes->json('data.id');

        $this->assertSame(SaasSellerCommissionStatusEnum::PAID, $c1->fresh()->status);
        $this->assertSame(SaasSellerCommissionStatusEnum::PAID, $c2->fresh()->status);

        // Historial global de cobros visible para Admin
        $this->getJson('/api/central/saas/sellers/payouts')
            ->assertOk()
            ->assertJsonPath('meta.paid_total_usd', 115)
            ->assertJsonCount(1, 'data');

        // Revertir liquidación reabre ambas comisiones
        $this->deleteJson("/api/central/saas/sellers/{$seller->id}/payouts/{$payoutId}")
            ->assertOk();

        $this->assertNull($c1->fresh()->payout_id);
        $this->assertSame(SaasSellerCommissionStatusEnum::CLOSED_FOR_PAYOUT, $c1->fresh()->status);
        $this->assertSame(SaasSellerCommissionStatusEnum::PENDING, $c2->fresh()->status);
    }

    public function test_seller_can_view_own_wallet_but_cannot_access_admin_payout_history_or_generate(): void
    {
        ['seller' => $seller, 'sellerUser' => $sellerUser, 'tenant' => $tenant] = $this->createSellerScenario();

        SaasSellerCommission::create([
            'seller_id' => $seller->id,
            'tenant_id' => $tenant->id,
            'client_name' => $tenant->company_name,
            'concept' => SaasSellerCommissionConceptEnum::FIRST_MONTH_CLOSING->value,
            'description' => 'Cierre 1.er mes — Factura SAAS-2026-0001',
            'period' => '2026-12',
            'earned_at' => now(),
            'cutoff_date' => now()->addMonthNoOverflow()->day(5)->toDateString(),
            'base_amount_usd' => 100.00,
            'rate_percent' => 100.00,
            'commission_usd' => 100.00,
            'status' => SaasSellerCommissionStatusEnum::PENDING->value,
        ]);

        Sanctum::actingAs($sellerUser);

        // Vendedor SÍ puede consultar su propia Wallet
        $this->getJson('/api/central/saas/sellers/me/wallet')
            ->assertOk()
            ->assertJsonPath('summary.total_pending_usd', 100)
            ->assertJsonPath('data.0.client_name', 'Farmacia Salud Total')
            ->assertJsonPath('data.0.commission_usd', 100);

        // Vendedor NO puede acceder al historial global de cobros, payouts ni generación masiva
        $this->getJson('/api/central/saas/sellers/payouts')->assertForbidden();
        $this->getJson("/api/central/saas/sellers/{$seller->id}/payouts")->assertForbidden();
        $this->postJson('/api/central/saas/sellers/commissions/generate-pending', [])->assertForbidden();
    }
}
