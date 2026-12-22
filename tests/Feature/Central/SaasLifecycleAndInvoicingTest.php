<?php

declare(strict_types=1);

namespace Tests\Feature\Central;

use App\Contracts\Tenancy\SaasInvoiceServiceInterface;
use App\Contracts\Tenancy\SaasSubscriptionServiceInterface;
use App\Enums\RoleEnum;
use App\Enums\SaasInvoiceStatusEnum;
use App\Enums\SaasSubscriptionStatusEnum;
use App\Models\Role;
use App\Models\SaasInvoice;
use App\Models\SaasPlan;
use App\Models\SaasSubscription;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Stancl\Tenancy\Events\DatabaseCreated;
use Stancl\Tenancy\Events\DatabaseMigrated;
use Stancl\Tenancy\Events\TenantCreated;
use Stancl\Tenancy\Events\TenantDeleted;
use Tests\TestCase;

class SaasLifecycleAndInvoicingTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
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

        Mail::fake();

        Role::firstOrCreate(['id' => RoleEnum::ADMIN->value], [
            'name' => 'Admin',
            'guard_name' => 'web',
            'menu_permissions' => ['*'],
        ]);

        $this->admin = User::factory()->create([
            'role_id' => RoleEnum::ADMIN->value,
        ]);

        Sanctum::actingAs($this->admin);

        $this->plan = SaasPlan::create([
            'code' => 'pro_test',
            'name' => 'Plan Pro Test',
            'billing_cycle' => 'monthly',
            'price_usd' => 100.00,
            'grace_days' => 5,
            'max_users' => 10,
            'max_branches' => 3,
            'is_active' => true,
        ]);
    }

    public function test_subscription_transitions_respect_enforce_suspensions_flag(): void
    {
        config([
            'saas.enforce_suspensions' => false,
            'saas.default_grace_days' => 5,
            'saas.past_due_days_before_suspension' => 7,
        ]);

        $clientGrace = Tenant::create([
            'id' => 'cliente_grace',
            'company_name' => 'Cliente Grace',
            'vertical' => 'pharmacy',
            'is_master' => false,
            'is_branch_active' => true,
        ]);
        $clientPastDue = Tenant::create([
            'id' => 'cliente_past_due',
            'company_name' => 'Cliente Past Due',
            'vertical' => 'minimarket',
            'is_master' => false,
            'is_branch_active' => true,
        ]);
        $clientSuspend = Tenant::create([
            'id' => 'cliente_suspend',
            'company_name' => 'Cliente Suspend',
            'vertical' => 'restaurant',
            'is_master' => false,
            'is_branch_active' => true,
        ]);
        $master = Tenant::create([
            'id' => 'master_lifecycle',
            'company_name' => 'Tenant Maestro',
            'vertical' => 'saas_admin',
            'is_master' => true,
            'is_branch_active' => true,
        ]);

        $subGrace = SaasSubscription::create([
            'tenant_id' => $clientGrace->id,
            'company_name' => $clientGrace->company_name,
            'saas_plan_id' => $this->plan->id,
            'plan_code' => $this->plan->code,
            'billing_cycle' => 'monthly',
            'license_key' => 'TOVA-GRAC-2026-0001-0001',
            'status' => SaasSubscriptionStatusEnum::ACTIVE->value,
            'price_agreed_usd' => 100.00,
            'current_period_ends_at' => Carbon::today()->subDays(2)->format('Y-m-d'),
            'grace_period_ends_at' => Carbon::today()->addDays(3)->format('Y-m-d'),
        ]);

        $subPastDue = SaasSubscription::create([
            'tenant_id' => $clientPastDue->id,
            'company_name' => $clientPastDue->company_name,
            'saas_plan_id' => $this->plan->id,
            'plan_code' => $this->plan->code,
            'billing_cycle' => 'monthly',
            'license_key' => 'TOVA-PAST-2026-0002-0002',
            'status' => SaasSubscriptionStatusEnum::GRACE->value,
            'price_agreed_usd' => 100.00,
            'current_period_ends_at' => Carbon::today()->subDays(8)->format('Y-m-d'),
            'grace_period_ends_at' => Carbon::today()->subDays(3)->format('Y-m-d'),
        ]);

        $subSuspend = SaasSubscription::create([
            'tenant_id' => $clientSuspend->id,
            'company_name' => $clientSuspend->company_name,
            'saas_plan_id' => $this->plan->id,
            'plan_code' => $this->plan->code,
            'billing_cycle' => 'monthly',
            'license_key' => 'TOVA-SUSP-2026-0003-0003',
            'status' => SaasSubscriptionStatusEnum::PAST_DUE->value,
            'price_agreed_usd' => 100.00,
            'current_period_ends_at' => Carbon::today()->subDays(20)->format('Y-m-d'),
            'grace_period_ends_at' => Carbon::today()->subDays(15)->format('Y-m-d'),
        ]);

        $subMaster = SaasSubscription::create([
            'tenant_id' => $master->id,
            'company_name' => $master->company_name,
            'saas_plan_id' => $this->plan->id,
            'plan_code' => $this->plan->code,
            'billing_cycle' => 'monthly',
            'license_key' => 'TOVA-MAST-2026-0004-0004',
            'status' => SaasSubscriptionStatusEnum::ACTIVE->value,
            'price_agreed_usd' => 0.00,
            'current_period_ends_at' => Carbon::today()->subDays(40)->format('Y-m-d'),
            'grace_period_ends_at' => Carbon::today()->subDays(35)->format('Y-m-d'),
        ]);

        /** @var SaasSubscriptionServiceInterface $service */
        $service = app(SaasSubscriptionServiceInterface::class);

        // Con flag apagado: no aplica ninguna transición
        $dryResult = $service->processExpirationsAndSuspensions();
        $this->assertFalse($dryResult['enforced']);
        $this->assertSame(0, $dryResult['moved_to_grace']);
        $this->assertSame(0, $dryResult['moved_to_past_due']);
        $this->assertSame(0, $dryResult['moved_to_suspended']);
        $this->assertSame(SaasSubscriptionStatusEnum::ACTIVE->value, $subGrace->fresh()->status);
        $this->assertSame(SaasSubscriptionStatusEnum::PAST_DUE->value, $subSuspend->fresh()->status);

        // Con flag encendido: aplica active -> grace, grace -> past_due, past_due -> suspended, excluyendo maestro
        config(['saas.enforce_suspensions' => true]);
        $enforcedResult = $service->processExpirationsAndSuspensions();

        $this->assertTrue($enforcedResult['enforced']);
        $this->assertSame(1, $enforcedResult['moved_to_grace']);
        $this->assertSame(1, $enforcedResult['moved_to_past_due']);
        $this->assertSame(1, $enforcedResult['moved_to_suspended']);

        $this->assertSame(SaasSubscriptionStatusEnum::GRACE->value, $subGrace->fresh()->status);
        $this->assertTrue((bool) $clientGrace->fresh()->is_branch_active);

        $this->assertSame(SaasSubscriptionStatusEnum::PAST_DUE->value, $subPastDue->fresh()->status);
        $this->assertTrue((bool) $clientPastDue->fresh()->is_branch_active);

        $this->assertSame(SaasSubscriptionStatusEnum::SUSPENDED->value, $subSuspend->fresh()->status);
        $this->assertFalse((bool) $clientSuspend->fresh()->is_branch_active);

        // Tenant Maestro intacto
        $this->assertSame(SaasSubscriptionStatusEnum::ACTIVE->value, $subMaster->fresh()->status);
        $this->assertTrue((bool) $master->fresh()->is_branch_active);
    }

    public function test_partial_and_full_payments_on_saas_invoice_and_overpayment_guard(): void
    {
        $tenant = Tenant::create([
            'id' => 'cliente_abonos',
            'company_name' => 'Farmacia Abonos',
            'vertical' => 'pharmacy',
            'is_master' => false,
        ]);

        $originalEnd = Carbon::today()->format('Y-m-d');
        $nextPeriodEnd = Carbon::today()->addMonth()->format('Y-m-d');

        $subscription = SaasSubscription::create([
            'tenant_id' => $tenant->id,
            'company_name' => $tenant->company_name,
            'saas_plan_id' => $this->plan->id,
            'plan_code' => $this->plan->code,
            'billing_cycle' => 'monthly',
            'license_key' => 'TOVA-ABON-2026-1111-2222',
            'status' => SaasSubscriptionStatusEnum::ACTIVE->value,
            'price_agreed_usd' => 100.00,
            'current_period_ends_at' => $originalEnd,
        ]);

        /** @var SaasInvoiceServiceInterface $invoiceService */
        $invoiceService = app(SaasInvoiceServiceInterface::class);

        $invoice = $invoiceService->createInvoice([
            'tenant_id' => $tenant->id,
            'saas_subscription_id' => $subscription->id,
            'period_start' => $originalEnd,
            'period_end' => $nextPeriodEnd,
            'due_date' => Carbon::today()->addDays(5)->format('Y-m-d'),
            'subtotal_usd' => 100.00,
            'discount_usd' => 0.00,
        ], $this->admin->id);

        $this->assertSame(SaasInvoiceStatusEnum::PENDING->value, $invoice->status);
        $this->assertEquals(100.00, $invoice->balance_usd);

        // Primer abono parcial ($40)
        $invoiceService->registerInvoicePayment($invoice->id, [
            'amount_usd' => 40.00,
            'payment_method' => 'transfer',
            'reference_number' => 'REF-001',
        ], null, $this->admin->id);

        $afterFirst = $invoice->fresh();
        $this->assertSame(SaasInvoiceStatusEnum::PARTIAL->value, $afterFirst->status);
        $this->assertEquals(40.00, $afterFirst->paid_usd);
        $this->assertEquals(60.00, $afterFirst->balance_usd);
        // No debe haber extendido aún la suscripción
        $this->assertSame($originalEnd, $subscription->fresh()->current_period_ends_at->format('Y-m-d'));

        // Intento de sobrepago ($70 > $60) debe fallar
        try {
            $invoiceService->registerInvoicePayment($invoice->id, [
                'amount_usd' => 70.00,
                'payment_method' => 'transfer',
            ], null, $this->admin->id);
            $this->fail('Se esperaba DomainException al intentar pagar más que el saldo pendiente.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('excede el saldo pendiente', $e->getMessage());
        }

        // Segundo abono completando los $60 restantes
        $invoiceService->registerInvoicePayment($invoice->id, [
            'amount_usd' => 60.00,
            'payment_method' => 'binance',
            'reference_number' => 'REF-002',
        ], null, $this->admin->id);

        $afterFull = $invoice->fresh();
        $this->assertSame(SaasInvoiceStatusEnum::PAID->value, $afterFull->status);
        $this->assertEquals(100.00, $afterFull->paid_usd);
        $this->assertEquals(0.00, $afterFull->balance_usd);
        // Suscripción renovada al completar el 100%
        $this->assertSame($nextPeriodEnd, $subscription->fresh()->current_period_ends_at->format('Y-m-d'));
    }

    public function test_legacy_payment_mutations_recalculate_linked_saas_invoice(): void
    {
        $tenant = Tenant::create([
            'id' => 'cliente_legacy_sync',
            'company_name' => 'Farmacia Legacy Sync',
            'vertical' => 'pharmacy',
            'is_master' => false,
        ]);

        $subscription = SaasSubscription::create([
            'tenant_id' => $tenant->id,
            'company_name' => $tenant->company_name,
            'saas_plan_id' => $this->plan->id,
            'plan_code' => $this->plan->code,
            'billing_cycle' => 'monthly',
            'license_key' => 'TOVA-LEGA-2026-3333-4444',
            'status' => SaasSubscriptionStatusEnum::ACTIVE->value,
            'price_agreed_usd' => 100.00,
            'current_period_ends_at' => Carbon::today()->addDays(5)->format('Y-m-d'),
        ]);

        /** @var SaasInvoiceServiceInterface $invoiceService */
        $invoiceService = app(SaasInvoiceServiceInterface::class);
        /** @var SaasSubscriptionServiceInterface $subscriptionService */
        $subscriptionService = app(SaasSubscriptionServiceInterface::class);

        $invoice = $invoiceService->createInvoice([
            'tenant_id' => $tenant->id,
            'saas_subscription_id' => $subscription->id,
            'due_date' => Carbon::today()->addDays(10)->format('Y-m-d'),
            'subtotal_usd' => 100.00,
        ], $this->admin->id);

        // Crear pago pendiente ligado a la factura
        $pendingPayment = $invoiceService->registerInvoicePayment($invoice->id, [
            'amount_usd' => 50.00,
            'payment_method' => 'transfer',
            'auto_approve' => false,
        ], null, $this->admin->id);

        $this->assertEquals(0.00, $invoice->fresh()->paid_usd);
        $this->assertSame(SaasInvoiceStatusEnum::PENDING->value, $invoice->fresh()->status);

        // Aprobar vía flujo legado: debe recalcular la factura a partial ($50/$100)
        $subscriptionService->approvePayment($pendingPayment->id, $this->admin->id);
        $this->assertEquals(50.00, $invoice->fresh()->paid_usd);
        $this->assertEquals(50.00, $invoice->fresh()->balance_usd);
        $this->assertSame(SaasInvoiceStatusEnum::PARTIAL->value, $invoice->fresh()->status);

        // Eliminar vía flujo legado: debe devolver la factura a pending ($0/$100)
        $subscriptionService->deletePayment($pendingPayment->id);
        $this->assertEquals(0.00, $invoice->fresh()->paid_usd);
        $this->assertEquals(100.00, $invoice->fresh()->balance_usd);
        $this->assertSame(SaasInvoiceStatusEnum::PENDING->value, $invoice->fresh()->status);
    }

    public function test_mark_overdue_invoices_command_updates_only_expired_pending_invoices(): void
    {
        $tenant = Tenant::create([
            'id' => 'cliente_overdue_inv',
            'company_name' => 'Farmacia Overdue',
            'vertical' => 'pharmacy',
            'is_master' => false,
        ]);

        $expiredInvoice = SaasInvoice::create([
            'invoice_number' => 'INV-SAAS-EXP-001',
            'tenant_id' => $tenant->id,
            'due_date' => Carbon::today()->subDays(3)->format('Y-m-d'),
            'subtotal_usd' => 50.00,
            'discount_usd' => 0.00,
            'total_usd' => 50.00,
            'paid_usd' => 0.00,
            'balance_usd' => 50.00,
            'status' => SaasInvoiceStatusEnum::PENDING->value,
        ]);

        $futureInvoice = SaasInvoice::create([
            'invoice_number' => 'INV-SAAS-FUT-002',
            'tenant_id' => $tenant->id,
            'due_date' => Carbon::today()->addDays(5)->format('Y-m-d'),
            'subtotal_usd' => 50.00,
            'discount_usd' => 0.00,
            'total_usd' => 50.00,
            'paid_usd' => 0.00,
            'balance_usd' => 50.00,
            'status' => SaasInvoiceStatusEnum::PENDING->value,
        ]);

        $this->artisan('saas:mark-overdue-invoices')
            ->assertExitCode(0);

        $this->assertSame(SaasInvoiceStatusEnum::OVERDUE->value, $expiredInvoice->fresh()->status);
        $this->assertSame(SaasInvoiceStatusEnum::PENDING->value, $futureInvoice->fresh()->status);
    }
}
