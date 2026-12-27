<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class TenantProvisioningService
{
    public function __construct(
        protected OriginSyncService $originSyncService,
        protected CategorySyncService $categorySyncService,
        protected LaboratorySyncService $laboratorySyncService,
        protected GroupSyncService $groupSyncService,
        protected SupplierSyncService $supplierSyncService
    ) {}

    /**
     * Crear un nuevo Tenant con su base de datos y usuario administrador.
     *
     * @param array<string, mixed> $data
     * @return Tenant
     */
    public function createTenant(array $data): Tenant
    {
        // 0. Proteger el Tenant Maestro contra sobrescritura accidental
        $existingTarget = Tenant::withTrashed()->find($data['tenant_id']);
        if ($existingTarget && $existingTarget->isMaster()) {
            throw new \DomainException("No se puede reprovisionar ni sobrescribir el Tenant Maestro '{$data['tenant_id']}'.");
        }

        // 0.1 Si existía un registro previo o incompleto, limpiarlo sin disparar eventos destructivos
        $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));
        \Stancl\Tenancy\Database\Models\Domain::whereIn('tenant_id', [$data['tenant_id'], '0'])->delete();
        try {
            if (\Illuminate\Support\Facades\Schema::connection($centralConn)->hasTable('saas_subscriptions')) {
                \App\Models\SaasSubscription::where('tenant_id', $data['tenant_id'])->delete();
            }
        } catch (\Throwable) {
        }
        Tenant::withoutEvents(static function () use ($data): void {
            Tenant::withTrashed()->whereIn('id', [$data['tenant_id'], '0'])->where('is_master', false)->forceDelete();
        });

        // 0.2 Limpiar base de datos huérfana previa si existía
        $dbPrefix = config('tenancy.database.prefix', 'tovaerp_tenant_');
        $dbName = $dbPrefix . $data['tenant_id'];
        try {
            \Illuminate\Support\Facades\DB::connection($centralConn)->statement("DROP DATABASE IF EXISTS `{$dbName}`");
        } catch (\Throwable) {
        }

        // 1. Crear el registro del Tenant (gatilla la creación y migración automática de la BD)
        $planCode = strtolower(trim(!empty($data['plan']) ? (string) $data['plan'] : (!empty($data['plan_id']) ? (string) $data['plan_id'] : 'basic')));
        $planModel = null;
        try {
            if (\Illuminate\Support\Facades\Schema::connection($centralConn)->hasTable('saas_plans')) {
                $planModel = \App\Models\SaasPlan::where('code', $planCode)->first();
            }
        } catch (\Throwable) {
            $planModel = null;
        }

        $defaultPrice = $planModel !== null
            ? (float) $planModel->price_usd
            : ($planCode === 'pro' ? 50.0 : 30.0);
        $defaultMaxBranches = $planModel !== null
            ? max(1, (int) $planModel->max_branches)
            : ($planCode === 'pro' ? 5 : 1);

        $monthlyPrice = isset($data['monthly_price']) ? (float) $data['monthly_price'] : $defaultPrice;
        $rawStart = $data['starts_at'] ?? $data['start_date'] ?? null;
        $startCarbon = !empty($rawStart) ? \Carbon\Carbon::parse((string) $rawStart)->startOfDay() : \Carbon\Carbon::today();
        $billingCycleValue = (string) ($data['billing_cycle'] ?? $planModel?->billing_cycle ?? \App\Enums\SaasBillingCycleEnum::MONTHLY->value);
        $billingCycleEnum = \App\Enums\SaasBillingCycleEnum::tryFrom($billingCycleValue) ?? \App\Enums\SaasBillingCycleEnum::MONTHLY;
        $billingDate = !empty($data['billing_date'])
            ? (string) $data['billing_date']
            : ($billingCycleEnum->isRecurring()
                ? (clone $startCarbon)->addMonthsNoOverflow(max(1, $billingCycleEnum->monthsCount()))->format('Y-m-d')
                : null);
        $data['starts_at'] = $startCarbon->format('Y-m-d');
        $data['billing_date'] = $billingDate;
        $resolvedMaxBranches = (int) ($data['max_branches'] ?? $defaultMaxBranches);

        /** @var Tenant $tenant */
        $tenant = Tenant::create([
            'id' => $data['tenant_id'],
            'company_name' => $data['company_name'] ?? $data['tenant_id'],
            'vertical' => $data['vertical'] ?? \App\Enums\BusinessVerticalEnum::PHARMACY->value,
            'plan_id' => $planCode,
            'plan' => $planCode,
            'monthly_price' => $monthlyPrice,
            'billing_date' => $billingDate,
            'can_create_branches' => (bool) ($data['can_create_branches'] ?? ($resolvedMaxBranches > 1)),
            'max_branches' => $resolvedMaxBranches,
            'seller_id' => !empty($data['seller_id']) ? (int) $data['seller_id'] : null,
            'is_master' => false,
        ]);

        // 2. Asociar el dominio / subdominio
        $rawDomain = !empty($data['domain']) ? (string) $data['domain'] : (string) ($data['tenant_id'] ?? '');
        $domain = str_contains($rawDomain, '.') ? $rawDomain : "{$rawDomain}.tovaerp.com";

        try {
            \Stancl\Tenancy\Database\Models\Domain::where('domain', $domain)
                ->orWhereIn('tenant_id', [$data['tenant_id'], '0'])
                ->delete();

            $tenant->domains()->create([
                'domain' => $domain,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Error creando dominio {$domain} para tenant {$data['tenant_id']}: " . $e->getMessage());
        }

        // 3. Sembrar datos maestros y configurar usuario administrador dentro del contexto del Tenant
        $tenant->run(function () use ($data) {
            // 3.1 Sembrar roles primero
            try {
                if (class_exists(\Database\Seeders\RolesSeeder::class)) {
                    app(\Database\Seeders\RolesSeeder::class)->run();
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Error sembrando roles en tenant {$data['tenant_id']}: " . $e->getMessage());
            }

            // Asegurar que exista el rol 1 (Admin) en la tabla roles
            if (\Illuminate\Support\Facades\Schema::hasTable('roles')) {
                \Illuminate\Support\Facades\DB::table('roles')->updateOrInsert(
                    ['id' => 1],
                    [
                        'name' => 'Admin',
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );
                \Illuminate\Support\Facades\DB::table('roles')->updateOrInsert(
                    ['id' => 2],
                    [
                        'name' => 'Supervisor',
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );
            }

            // 3.2 Crear o actualizar usuario Administrador principal con credenciales por defecto si se omiten
            $adminUsername = !empty($data['admin_name']) ? $data['admin_name'] : 'Administrador';
            $adminEmail = !empty($data['admin_email']) ? $data['admin_email'] : 'Admin@tovaerp.com';
            $rawPassword = !empty($data['password']) ? $data['password'] : '12345678';
            $hashedPassword = \Illuminate\Support\Facades\Hash::needsRehash($rawPassword)
                ? \Illuminate\Support\Facades\Hash::make($rawPassword)
                : $rawPassword;

            $hasRequire2faColumn = \Illuminate\Support\Facades\Schema::hasColumn('users', 'require_2fa');
            $adminPayload = [
                'email'         => $adminEmail,
                'password_hash' => $hashedPassword,
                'role_id'       => 1, // Rol Admin
                'is_active'     => true,
                'token_login'   => null,
            ];
            if ($hasRequire2faColumn) {
                // El administrador inicial aprovisionado no debe exigir 2FA al iniciar sesión
                $adminPayload['require_2fa'] = false;
            }

            try {
                User::updateOrCreate(
                    ['username' => $adminUsername],
                    $adminPayload
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Error creando usuario admin con Eloquent en {$data['tenant_id']}: " . $e->getMessage());
                $fallbackAdminPayload = [
                    'email'         => $adminEmail,
                    'password_hash' => $hashedPassword,
                    'role_id'       => 1,
                    'is_active'     => 1,
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ];
                if ($hasRequire2faColumn) {
                    $fallbackAdminPayload['require_2fa'] = false;
                }
                \Illuminate\Support\Facades\DB::table('users')->updateOrInsert(
                    ['username' => $adminUsername],
                    $fallbackAdminPayload
                );
            }

            // 3.3 Crear usuario por defecto de tienda / cliente
            try {
                User::updateOrCreate(
                    ['username' => 'tienda'],
                    [
                        'email'         => "tienda@{$data['tenant_id']}.com",
                        'password_hash' => \Illuminate\Support\Facades\Hash::make('tienda123'),
                        'role_id'       => 2,
                        'is_active'     => true,
                        'token_login'   => null,
                    ]
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Error creando usuario tienda en tenant {$data['tenant_id']}: " . $e->getMessage());
            }

            // 3.4 Ejecutar seeders adicionales opcionales
            try {
                if (class_exists(\Database\Seeders\CourtSeeder::class)) {
                    app(\Database\Seeders\CourtSeeder::class)->run();
                }
            } catch (\Throwable $e) {}

            try {
                if (class_exists(\Database\Seeders\TelegramCommandSeeder::class)) {
                    app(\Database\Seeders\TelegramCommandSeeder::class)->run();
                }
            } catch (\Throwable $e) {}

            // 3.5 Aplicar preset de vertical de negocio seleccionado (o farmacia por defecto)
            try {
                $vertical = $data['vertical'] ?? \App\Enums\BusinessVerticalEnum::PHARMACY->value;
                app(\App\Contracts\VerticalPresetServiceInterface::class)->applyPreset($vertical, true);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Error aplicando preset de vertical en tenant {$data['tenant_id']}: " . $e->getMessage());
            }
        });

        // 4. Sincronizar datos maestros del central (orígenes, categorías, laboratorios) hacia el nuevo tenant
        try {
            $this->originSyncService->syncTenant($tenant);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Error sincronizando orígenes en nuevo tenant {$data['tenant_id']}: " . $e->getMessage());
        }

        try {
            $this->categorySyncService->syncTenant($tenant);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Error sincronizando categorías en nuevo tenant {$data['tenant_id']}: " . $e->getMessage());
        }

        try {
            $this->laboratorySyncService->syncTenant($tenant);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Error sincronizando laboratorios en nuevo tenant {$data['tenant_id']}: " . $e->getMessage());
        }

        try {
            $this->groupSyncService->syncTenant($tenant);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Error sincronizando grupos en nuevo tenant {$data['tenant_id']}: " . $e->getMessage());
        }

        try {
            $this->supplierSyncService->syncTenant($tenant);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Error sincronizando proveedores en nuevo tenant {$data['tenant_id']}: " . $e->getMessage());
        }

        // 5. Registrar suscripción SaaS y emitir llave de licencia automáticamente
        try {
            app(\App\Contracts\Tenancy\SaasSubscriptionServiceInterface::class)->syncTenantSubscription($tenant, $data);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Error registrando suscripción SaaS para tenant {$data['tenant_id']}: " . $e->getMessage());
        }

        // 6. Registrar trazabilidad de vendedor si se asignó en el alta de empresa
        if (
            !$tenant->isMaster()
            && $tenant->seller_id !== null
            && \Illuminate\Support\Facades\Schema::connection($centralConn)->hasTable('saas_seller_assignments')
        ) {
            try {
                $actor = auth()->user();
                \App\Models\SaasSellerAssignment::create([
                    'tenant_id' => (string) $tenant->id,
                    'previous_seller_id' => null,
                    'new_seller_id' => (int) $tenant->seller_id,
                    'reason' => !empty($data['seller_assignment_reason'])
                        ? (string) $data['seller_assignment_reason']
                        : 'Asignación inicial en alta de empresa',
                    'assigned_by' => $actor?->id ? (int) $actor->id : null,
                    'assigned_by_name' => $actor?->username ?? $actor?->name ?? $actor?->email ?? 'Sistema',
                    'assigned_at' => now(),
                ]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Error registrando asignación inicial de vendedor para tenant {$data['tenant_id']}: " . $e->getMessage());
            }
        }

        return $tenant;
    }
}
