<?php

declare(strict_types=1);

namespace Tests\Feature\Central;

use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Stancl\Tenancy\Events\DatabaseCreated;
use Stancl\Tenancy\Events\DatabaseMigrated;
use Stancl\Tenancy\Events\TenantCreated;
use Stancl\Tenancy\Events\TenantDeleted;
use Tests\TestCase;

class CentralRoutesSecurityTest extends TestCase
{
    use RefreshDatabase;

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
        Role::firstOrCreate(['id' => RoleEnum::EMPLOYEE->value], [
            'name' => 'Employee',
            'guard_name' => 'web',
            'menu_permissions' => [],
        ]);
        Role::firstOrCreate(['id' => RoleEnum::COBRANZAS->value], [
            'name' => 'Cobranzas',
            'guard_name' => 'web',
            'menu_permissions' => [],
        ]);
    }

    protected function tearDown(): void
    {
        if (function_exists('tenancy') && tenancy()->initialized) {
            tenancy()->end();
        }

        parent::tearDown();
    }

    public function test_unauthenticated_requests_to_central_routes_return_401(): void
    {
        $this->getJson('/api/central/suppliers-audit')->assertUnauthorized();
        $this->getJson('/api/central/tenants')->assertUnauthorized();
        $this->getJson('/api/central/saas/metrics')->assertUnauthorized();
        $this->getJson('/api/central/saas/plans')->assertUnauthorized();
        $this->getJson('/api/central/saas/payments')->assertUnauthorized();
        $this->getJson('/api/central/saas/sellers')->assertUnauthorized();
        $this->getJson('/api/central/saas/invoices')->assertUnauthorized();
        $this->postJson('/api/central/saas/process-expirations')->assertUnauthorized();
    }

    public function test_unauthorized_role_receives_403_on_central_routes(): void
    {
        $employee = User::factory()->create([
            'role_id' => RoleEnum::EMPLOYEE->value,
        ]);

        Sanctum::actingAs($employee);

        $this->getJson('/api/central/suppliers-audit')->assertForbidden();
        $this->getJson('/api/central/tenants')->assertForbidden();
        $this->getJson('/api/central/saas/metrics')->assertForbidden();
        $this->getJson('/api/central/saas/plans')->assertForbidden();
        $this->getJson('/api/central/saas/sellers')->assertForbidden();
        $this->getJson('/api/central/saas/invoices')->assertForbidden();
        $this->postJson('/api/central/saas/process-expirations')->assertForbidden();
    }

    public function test_cobranzas_can_read_invoices_but_cannot_process_expirations_or_delete_tenants(): void
    {
        $cobranzas = User::factory()->create([
            'role_id' => RoleEnum::COBRANZAS->value,
        ]);

        Sanctum::actingAs($cobranzas);

        $this->getJson('/api/central/saas/metrics')->assertOk();
        $this->getJson('/api/central/saas/invoices')->assertOk();
        $this->postJson('/api/central/saas/process-expirations')->assertForbidden();
        $this->deleteJson('/api/central/tenants/some_tenant')->assertForbidden();
    }

    public function test_non_central_host_is_rejected_with_403_even_for_admin(): void
    {
        $admin = User::factory()->create([
            'role_id' => RoleEnum::ADMIN->value,
        ]);

        Sanctum::actingAs($admin);

        // Dominio fuera de central_domains sin tenant inicializado (bloqueado con 404 por tenancy o 403 por master_context)
        $domainResponse = $this->getJson('http://externo.no-autorizado.com/api/central/saas/metrics');
        $this->assertContains($domainResponse->status(), [403, 404]);

        // IP pública no registrada en central_domains (pasa tenancy sin abortar 404 y EnsureMasterContext bloquea con 403)
        $ipResponse = $this->getJson('http://203.0.113.10/api/central/saas/metrics');
        $ipResponse->assertForbidden();
    }

    public function test_admin_in_central_domain_can_access_central_routes(): void
    {
        $admin = User::factory()->create([
            'role_id' => RoleEnum::ADMIN->value,
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/central/tenants')->assertOk();
        $this->getJson('/api/central/saas/metrics')->assertOk();
        $this->getJson('/api/central/saas/sellers')->assertOk();
        $this->getJson('/api/central/saas/invoices')->assertOk();
    }

    public function test_non_master_tenant_context_is_denied_by_master_context_middleware(): void
    {
        $admin = User::factory()->create([
            'role_id' => RoleEnum::ADMIN->value,
        ]);

        $clientTenant = Tenant::create([
            'id' => 'farmacia_cliente_sec',
            'company_name' => 'Farmacia Cliente',
            'vertical' => 'pharmacy',
            'is_master' => false,
        ]);

        // Simular estado inicializado de tenancy sobre un tenant no maestro sin alterar la BD SQLite
        tenancy()->tenant = $clientTenant;
        tenancy()->initialized = true;

        try {
            Sanctum::actingAs($admin);

            $this->getJson('/api/central/saas/metrics')->assertForbidden();
            $this->getJson('/api/central/tenants')->assertForbidden();
            $this->getJson('/api/central/saas/invoices')->assertForbidden();
        } finally {
            tenancy()->initialized = false;
            tenancy()->tenant = null;
        }
    }

    public function test_master_tenant_context_is_allowed_by_master_context_middleware(): void
    {
        $admin = User::factory()->create([
            'role_id' => RoleEnum::ADMIN->value,
        ]);

        $masterTenant = Tenant::create([
            'id' => 'tova_master_sec',
            'company_name' => 'Tova Control Maestro',
            'vertical' => 'saas_admin',
            'is_master' => true,
        ]);

        tenancy()->tenant = $masterTenant;
        tenancy()->initialized = true;

        try {
            Sanctum::actingAs($admin);

            $this->getJson('/api/central/saas/metrics')->assertOk();
            $this->getJson('/api/central/saas/sellers')->assertOk();
        } finally {
            tenancy()->initialized = false;
            tenancy()->tenant = null;
        }
    }
}
