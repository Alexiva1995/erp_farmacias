<?php

declare(strict_types=1);

namespace Tests\Feature\Central;

use App\Contracts\Tenancy\SaasInvoiceServiceInterface;
use App\Contracts\Tenancy\SaasSellerServiceInterface;
use App\Contracts\Tenancy\SaasSubscriptionServiceInterface;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\SaasPlan;
use App\Models\SaasSeller;
use App\Models\SaasSellerAssignment;
use App\Models\SaasSubscription;
use App\Models\Tenant;
use App\Models\User;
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

class SaasMasterShieldAndSellersTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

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

        $this->admin = User::factory()->create([
            'role_id' => RoleEnum::ADMIN->value,
        ]);

        Sanctum::actingAs($this->admin);
    }

    public function test_master_tenant_cannot_be_suspended_invoiced_or_assigned_to_seller(): void
    {
        $master = Tenant::create([
            'id' => 'tova_maestro',
            'company_name' => 'Tova ERP Maestro',
            'vertical' => 'saas_admin',
            'is_master' => true,
            'is_branch_active' => true,
        ]);

        $seller = SaasSeller::create([
            'code' => 'VEND-01',
            'name' => 'Ejecutivo Comercial Uno',
            'commission_type' => 'percentage',
            'commission_value' => 10.0,
            'is_active' => true,
        ]);

        /** @var SaasSubscriptionServiceInterface $subscriptionService */
        $subscriptionService = app(SaasSubscriptionServiceInterface::class);
        $subscriptionService->syncTenantSubscription($master, ['status' => 'active']);

        // 1. No puede suspenderse ni cancelarse por API ni por servicio
        $this->patchJson("/api/central/tenants/{$master->id}/status", ['status' => 'suspended'])
            ->assertStatus(422);

        $this->expectException(DomainException::class);
        try {
            $subscriptionService->changeSubscriptionStatus($master->id, 'cancelled');
        } finally {
            $this->assertTrue((bool) $master->fresh()->is_branch_active);
        }
    }

    public function test_master_tenant_cannot_be_assigned_to_commercial_portfolio(): void
    {
        $master = Tenant::create([
            'id' => 'tova_maestro_seller',
            'company_name' => 'Tova Maestro',
            'vertical' => 'saas_admin',
            'is_master' => true,
        ]);

        $seller = SaasSeller::create([
            'code' => 'VEND-02',
            'name' => 'Ejecutivo Dos',
            'commission_type' => 'percentage',
            'commission_value' => 10.0,
            'is_active' => true,
        ]);

        $this->postJson('/api/central/saas/sellers/assign-tenant', [
            'tenant_id' => $master->id,
            'seller_id' => $seller->id,
            'reason' => 'Intento no permitido',
        ])->assertStatus(422);

        $this->assertNull($master->fresh()->seller_id);
    }

    public function test_master_tenant_cannot_receive_saas_invoices(): void
    {
        $master = Tenant::create([
            'id' => 'tova_maestro_inv',
            'company_name' => 'Tova Maestro',
            'vertical' => 'saas_admin',
            'is_master' => true,
        ]);

        /** @var SaasInvoiceServiceInterface $invoiceService */
        $invoiceService = app(SaasInvoiceServiceInterface::class);

        $this->expectException(DomainException::class);
        $invoiceService->createInvoice([
            'tenant_id' => $master->id,
            'subtotal_usd' => 100.00,
        ], $this->admin->id);
    }

    public function test_overdue_billing_emails_command_excludes_master_tenant(): void
    {
        Mail::fake();

        $master = Tenant::create([
            'id' => 'master_mail_test',
            'company_name' => 'Tova Maestro',
            'vertical' => 'saas_admin',
            'is_master' => true,
        ]);
        $master->domains()->create(['domain' => 'master.tovaerp.com']);

        $client = Tenant::create([
            'id' => 'cliente_mail_test',
            'company_name' => 'Farmacia Cliente Vencida',
            'vertical' => 'pharmacy',
            'is_master' => false,
        ]);
        $client->domains()->create(['domain' => 'cliente.tovaerp.com']);

        $plan = SaasPlan::create([
            'code' => 'pro_mail',
            'name' => 'Plan Pro',
            'billing_cycle' => 'monthly',
            'price_usd' => 50.00,
            'grace_days' => 5,
            'is_active' => true,
        ]);

        SaasSubscription::create([
            'tenant_id' => $master->id,
            'company_name' => $master->company_name,
            'contact_email' => 'master@tovaerp.com',
            'saas_plan_id' => $plan->id,
            'plan_code' => $plan->code,
            'billing_cycle' => 'monthly',
            'license_key' => 'TOVA-MAST-2026-AAAA-BBBB',
            'status' => 'active',
            'price_agreed_usd' => 50.00,
            'current_period_ends_at' => now()->subDays(10)->format('Y-m-d'),
        ]);

        SaasSubscription::create([
            'tenant_id' => $client->id,
            'company_name' => $client->company_name,
            'contact_email' => 'cliente@farmacia.com',
            'saas_plan_id' => $plan->id,
            'plan_code' => $plan->code,
            'billing_cycle' => 'monthly',
            'license_key' => 'TOVA-CLIE-2026-CCCC-DDDD',
            'status' => 'past_due',
            'price_agreed_usd' => 50.00,
            'current_period_ends_at' => now()->subDays(10)->format('Y-m-d'),
        ]);

        $this->artisan('saas:send-overdue-billing-emails')
            ->assertExitCode(0);

        Mail::assertSent(\App\Mail\CobroMensualidadMail::class, 1);
        Mail::assertNotSent(\App\Mail\CobroMensualidadMail::class, function ($mail) {
            return $mail->hasTo('master@tovaerp.com');
        });
    }

    public function test_seller_portfolio_assignment_and_reassignment_tracks_audit_history(): void
    {
        $tenant = Tenant::create([
            'id' => 'farmacia_cartera',
            'company_name' => 'Farmacia Cartera',
            'vertical' => 'pharmacy',
            'is_master' => false,
        ]);

        /** @var SaasSubscriptionServiceInterface $subscriptionService */
        $subscriptionService = app(SaasSubscriptionServiceInterface::class);
        $subscription = $subscriptionService->syncTenantSubscription($tenant);

        $sellerA = SaasSeller::create([
            'code' => 'VEND-A',
            'name' => 'Vendedor Alfa',
            'commission_type' => 'percentage',
            'commission_value' => 10.0,
            'is_active' => true,
        ]);

        $sellerB = SaasSeller::create([
            'code' => 'VEND-B',
            'name' => 'Vendedor Beta',
            'commission_type' => 'fixed',
            'commission_value' => 15.0,
            'is_active' => true,
        ]);

        /** @var SaasSellerServiceInterface $sellerService */
        $sellerService = app(SaasSellerServiceInterface::class);

        // Asignación inicial a vendedor A
        $first = $sellerService->assignTenantToSeller($tenant->id, $sellerA->id, 'Alta comercial', $this->admin->id, 'Admin');
        $this->assertNull($first->previous_seller_id);
        $this->assertSame($sellerA->id, $first->new_seller_id);
        $this->assertSame($sellerA->id, $tenant->fresh()->seller_id);
        $this->assertSame($sellerA->id, $subscription->fresh()->seller_id);
        $this->assertSame('Vendedor Alfa', $subscription->fresh()->seller_name);

        // Reasignación a vendedor B
        $second = $sellerService->assignTenantToSeller($tenant->id, $sellerB->id, 'Redistribución de zona', $this->admin->id, 'Admin');
        $this->assertSame($sellerA->id, $second->previous_seller_id);
        $this->assertSame($sellerB->id, $second->new_seller_id);
        $this->assertSame($sellerB->id, $tenant->fresh()->seller_id);
        $this->assertSame($sellerB->id, $subscription->fresh()->seller_id);
        $this->assertSame('Vendedor Beta', $subscription->fresh()->seller_name);

        // Historial auditable con 2 registros
        $this->assertSame(2, SaasSellerAssignment::where('tenant_id', $tenant->id)->count());

        // Cartera de B contiene el tenant, cartera de A ya no
        $this->assertSame(0, $sellerService->getSellerPortfolio($sellerA->id)->total());
        $this->assertSame(1, $sellerService->getSellerPortfolio($sellerB->id)->total());
    }
}
