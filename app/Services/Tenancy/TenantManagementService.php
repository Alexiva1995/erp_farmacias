<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Http\Resources\TenantResource;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Stancl\Tenancy\Database\Models\Domain;

class TenantManagementService
{
    /**
     * Resuelve el nombre de la conexión central de Tenancy.
     */
    protected function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }

    /**
     * Listar todos los tenants registrados y detectar bases de datos huérfanas en MySQL.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function listAllTenantsAndOrphans(array $filters = []): array
    {
        $result = [];
        $registeredDbNames = [];
        $centralConn = $this->centralConnection();

        // 1. Obtener tenants registrados
        if (Schema::connection($centralConn)->hasTable('tenants')) {
            $tenants = Tenant::with(['domains', 'parentTenant:id,company_name', 'seller:id,code,name,is_active', 'subscription'])
                ->withCount('branches')
                ->orderBy('created_at', 'desc')
                ->get();

            foreach ($tenants as $tenant) {
                /** @var Tenant $tenant */
                $isRemote = (bool) ($tenant->is_remote ?? false);
                $dbName = $isRemote ? null : $tenant->database()->getName();
                if ($dbName !== null) {
                    $registeredDbNames[] = strtolower($dbName);
                }

                $resource = (new TenantResource($tenant))->resolve();
                $resource['database'] = $dbName;
                $resource['is_orphan'] = false;

                $result[] = $resource;
            }
        }

        // 2. Obtener bases de datos físicas en MySQL
        try {
            $prefix = (string) config('tenancy.database.prefix', 'tovaerp_tenant_');
            $rawDatabases = collect(DB::connection($centralConn)->select('SHOW DATABASES'))->pluck('Database')->values();

            // Excluir bases centrales/maestras y no comerciales para no listarlas como sin vincular
            $centralDb = strtolower((string) config("database.connections.{$centralConn}.database", ''));
            $excludedDbs = array_values(array_unique(array_filter(array_merge(
                [$centralDb, 'tovaerp_master', 'tovaerp_central', 'information_schema', 'mysql', 'performance_schema', 'sys'],
                array_map('strtolower', (array) config('saas.excluded_databases', []))
            ))));

            // Filtrar bases de datos sospechosas de tenants del ERP
            $tenantDatabases = $rawDatabases->filter(function (string $dbName) use ($prefix, $registeredDbNames, $excludedDbs): bool {
                $lower = strtolower($dbName);
                if (in_array($lower, $excludedDbs, true)) {
                    return false;
                }

                return str_starts_with($lower, strtolower($prefix))
                    || str_starts_with($lower, 'tovaerp_')
                    || str_contains($lower, 'tenant')
                    || in_array($lower, $registeredDbNames, true);
            });

            // 3. Agregar como elementos virtuales las bases de datos sin vincular
            foreach ($tenantDatabases as $dbName) {
                if (!in_array(strtolower($dbName), $registeredDbNames, true)) {
                    // Deducir un identificador limpio
                    $cleanId = str_starts_with($dbName, $prefix)
                        ? substr($dbName, strlen($prefix))
                        : (str_starts_with($dbName, 'tovaerp_') ? substr($dbName, strlen('tovaerp_')) : $dbName);

                    $result[] = [
                        'id' => $cleanId,
                        'company_name' => "Base sin vincular ({$dbName})",
                        'database' => $dbName,
                        'vertical' => 'orphan',
                        'is_orphan' => true,
                        'domains' => [],
                        'created_at' => null,
                        'updated_at' => null,
                    ];
                }
            }
        } catch (\Throwable $e) {
            Log::warning('No se pudieron escanear bases de datos de MySQL para tenants: ' . $e->getMessage());
        }

        if (empty($filters)) {
            return $result;
        }

        return array_values(array_filter($result, static function (array $item) use ($filters): bool {
            $isOrphan = (bool) ($item['is_orphan'] ?? false);

            if (!empty($filters['status']) && $filters['status'] !== 'all') {
                if ($filters['status'] === 'orphan') {
                    if (!$isOrphan) {
                        return false;
                    }
                } elseif ($isOrphan || (string) ($item['subscription_status'] ?? '') !== (string) $filters['status']) {
                    return false;
                }
            }

            if (!empty($filters['vertical']) && $filters['vertical'] !== 'all') {
                if ((string) ($item['vertical'] ?? '') !== (string) $filters['vertical']) {
                    return false;
                }
            }

            if (!empty($filters['plan']) && $filters['plan'] !== 'all') {
                if ($isOrphan || strtolower((string) ($item['plan'] ?? '')) !== strtolower((string) $filters['plan'])) {
                    return false;
                }
            }

            if (!empty($filters['seller_id']) && $filters['seller_id'] !== 'all') {
                $rawSeller = $filters['seller_id'];
                if ($rawSeller === 'unassigned' || $rawSeller === 'null') {
                    if ($isOrphan || !empty($item['seller_id'])) {
                        return false;
                    }
                } elseif ($isOrphan || (int) ($item['seller_id'] ?? 0) !== (int) $rawSeller) {
                    return false;
                }
            }

            if (!empty($filters['search'])) {
                $needle = mb_strtolower(trim((string) $filters['search']));
                $haystack = mb_strtolower(implode(' ', [
                    (string) ($item['company_name'] ?? ''),
                    (string) ($item['id'] ?? ''),
                    (string) ($item['license_key'] ?? ''),
                    (string) ($item['seller_name'] ?? ''),
                ]));
                if (!str_contains($haystack, $needle)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * Eliminar un tenant, sus dominios y su base de datos física de MySQL.
     *
     * @param string $id
     * @param string|null $databaseName
     * @return array<string, mixed>
     */
    public function deleteTenantAndDatabase(string $id, ?string $databaseName = null): array
    {
        $tenant = Tenant::find($id);
        if ($tenant && $tenant->isMaster()) {
            throw new \DomainException('El Tenant Maestro no puede ser eliminado ni su base de datos destruida.');
        }

        $isRemote = (bool) ($tenant?->is_remote ?? false);

        // 1. Determinar el nombre exacto de la base de datos
        $dbPrefix = (string) config('tenancy.database.prefix', 'tovaerp_tenant_');
        $dbName = $databaseName;

        if (!$isRemote && empty($dbName)) {
            if ($tenant) {
                $dbName = $tenant->database()->getName();
            } else {
                $dbName = str_starts_with($id, 'tovaerp_') ? $id : $dbPrefix . $id;
            }
        }

        // 2. Eliminar dominios asociados en base central
        Domain::where('tenant_id', $id)->delete();

        // 3. Eliminar base de datos física en MySQL solo si no es remoto
        $centralConn = $this->centralConnection();
        if (!$isRemote && !empty($dbName)) {
            try {
                DB::connection($centralConn)->statement("DROP DATABASE IF EXISTS `{$dbName}`");
            } catch (\Throwable $e) {
                Log::error("Error al ejecutar DROP DATABASE para `{$dbName}`: " . $e->getMessage());
            }
        }

        // 4. Eliminar registro del tenant y su suscripción en base central
        try {
            if (Schema::connection($centralConn)->hasTable('saas_subscriptions')) {
                \App\Models\SaasSubscription::where('tenant_id', $id)->delete();
            }
        } catch (\Throwable) {
        }

        if ($tenant) {
            Tenant::withoutEvents(static fn () => $tenant->forceDelete());
        } else {
            Tenant::withoutEvents(static fn () => Tenant::withTrashed()->where('id', $id)->forceDelete());
        }

        return [
            'success' => true,
            'message' => "La empresa '{$id}' y su base de datos '{$dbName}' fueron eliminadas permanentemente.",
        ];
    }

    /**
     * Vincular una base de datos física existente a un tenant sin recrearla.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function linkExistingDatabase(array $data): array
    {
        $tenantId = strtolower(trim((string) $data['tenant_id']));
        $existingTarget = Tenant::withTrashed()->find($tenantId);
        if ($existingTarget && $existingTarget->isMaster()) {
            throw new \DomainException("No se puede revincular ni sobrescribir el Tenant Maestro '{$tenantId}'.");
        }

        $dbName = trim((string) $data['database']);
        $companyName = !empty($data['company_name']) ? (string) $data['company_name'] : ucfirst($tenantId);
        $vertical = !empty($data['vertical']) ? (string) $data['vertical'] : \App\Enums\BusinessVerticalEnum::PHARMACY->value;
        $rawDomain = !empty($data['domain']) ? (string) $data['domain'] : "{$tenantId}.tovaerp.com";
        $domain = str_contains($rawDomain, '.') ? $rawDomain : "{$rawDomain}.tovaerp.com";

        // 1. Crear o actualizar Tenant suprimiendo eventos destructivos
        /** @var Tenant $tenant */
        $tenant = Tenant::withoutEvents(function () use ($tenantId, $companyName, $dbName, $vertical) {
            return Tenant::updateOrCreate(
                ['id' => $tenantId],
                [
                    'company_name' => $companyName,
                    'tenancy_db_name' => $dbName,
                    'vertical' => $vertical,
                    'is_master' => false,
                ]
            );
        });

        // 2. Asociar dominio en tabla central
        Domain::updateOrCreate(
            ['tenant_id' => $tenantId],
            ['domain' => $domain]
        );

        // 3. Sincronizar suscripción SaaS inmediatamente en la BD central
        try {
            $tenant->load('domains');
            app(\App\Contracts\Tenancy\SaasSubscriptionServiceInterface::class)->syncTenantSubscription($tenant, [
                'domain' => $domain,
                'vertical' => $vertical,
            ]);
        } catch (\Throwable $e) {
            Log::warning("Advertencia al sincronizar suscripción de '{$tenant->id}': " . $e->getMessage());
        }

        // 4. Ejecutar migraciones pendientes en la base de datos vinculada
        try {
            \Illuminate\Support\Facades\Artisan::call('tenants:migrate', [
                '--tenants' => [$tenant->id],
                '--force' => true,
            ]);
        } catch (\Throwable $e) {
            Log::warning("Advertencia al migrar base de datos vinculada '{$dbName}': " . $e->getMessage());
        }

        return [
            'success' => true,
            'message' => "La empresa '{$companyName}' fue vinculada exitosamente a la base de datos '{$dbName}'.",
            'tenant' => (new TenantResource($tenant->fresh(['domains', 'subscription'])))->resolve(),
        ];
    }

    /**
     * Agregar un dominio a un tenant existente.
     *
     * @param string $tenantId
     * @param string $rawDomain
     * @return array<string, mixed>
     */
    public function addDomain(string $tenantId, string $rawDomain): array
    {
        $tenant = Tenant::findOrFail($tenantId);
        $cleanDomain = strtolower(trim($rawDomain));
        $domain = str_contains($cleanDomain, '.') ? $cleanDomain : "{$cleanDomain}.tovaerp.com";

        $createdDomain = Domain::create([
            'tenant_id' => $tenant->id,
            'domain' => $domain,
        ]);

        return [
            'success' => true,
            'message' => "Dominio '{$domain}' agregado exitosamente a la empresa '{$tenant->id}'.",
            'domain' => [
                'id' => $createdDomain->id,
                'domain' => $createdDomain->domain,
            ],
        ];
    }

    /**
     * Eliminar un dominio de un tenant.
     *
     * @param string $tenantId
     * @param string|int $domainId
     * @return array<string, mixed>
     */
    public function removeDomain(string $tenantId, string|int $domainId): array
    {
        $domain = Domain::where('tenant_id', $tenantId)
            ->where(function ($query) use ($domainId) {
                if (is_numeric($domainId)) {
                    $query->where('id', (int) $domainId);
                } else {
                    $query->where('domain', $domainId);
                }
            })
            ->firstOrFail();

        $domainName = $domain->domain;
        $domain->delete();

        return [
            'success' => true,
            'message' => "Dominio '{$domainName}' eliminado exitosamente.",
        ];
    }

    /**
     * Registrar un tenant externo (alojado en otro servidor/dominio sin BD local).
     *
     * @param array<string, mixed> $data
     */
    public function createExternalTenant(array $data): Tenant
    {
        $targetId = (string) $data['tenant_id'];
        $existingTarget = Tenant::withTrashed()->find($targetId);
        if ($existingTarget && $existingTarget->isMaster()) {
            throw new \DomainException("No se puede registrar un tenant externo usando el identificador del Tenant Maestro '{$targetId}'.");
        }

        $cleanDomain = preg_replace('#^https?://#i', '', trim((string) $data['domain']));
        $cleanDomain = rtrim((string) $cleanDomain, '/');

        // Crear el registro sin disparar eventos de creación de BD local
        $tenant = Tenant::withoutEvents(function () use ($data, $targetId) {
            return Tenant::create([
                'id' => $targetId,
                'company_name' => (string) $data['company_name'],
                'vertical' => (string) ($data['vertical'] ?? 'pharmacy'),
                'is_remote' => true,
                'is_master' => false,
                'seller_id' => !empty($data['seller_id']) ? (int) $data['seller_id'] : null,
                'plan' => (string) $data['plan'],
                'monthly_price' => (float) $data['monthly_price'],
                'billing_date' => (string) $data['billing_date'],
            ]);
        });

        Domain::where('domain', $cleanDomain)->delete();
        $tenant->domains()->create(['domain' => $cleanDomain]);
        $tenant->load('domains');

        try {
            $data['is_remote'] = true;
            $data['domain'] = $cleanDomain;
            app(\App\Contracts\Tenancy\SaasSubscriptionServiceInterface::class)->syncTenantSubscription($tenant, $data);
        } catch (\Throwable $e) {
            Log::warning("Error sincronizando suscripción de tenant externo {$tenant->id}: " . $e->getMessage());
        }

        // Registrar trazabilidad si se asignó vendedor en alta de tenant externo
        if (!$tenant->isMaster() && $tenant->seller_id !== null) {
            $this->recordSellerAssignment(
                (string) $tenant->id,
                null,
                (int) $tenant->seller_id,
                !empty($data['seller_assignment_reason'])
                    ? (string) $data['seller_assignment_reason']
                    : 'Asignación inicial en alta de empresa externa'
            );
        }

        return $tenant;
    }

    /**
     * Actualizar el plan, costo mensual y fecha de cobro de un tenant.
     *
     * @param string $id
     * @param array<string, mixed> $data
     */
    public function updateTenantBilling(string $id, array $data): Tenant
    {
        $tenant = Tenant::with('domains')->findOrFail($id);
        $previousSellerId = $tenant->seller_id ? (int) $tenant->seller_id : null;
        $sellerFieldProvided = array_key_exists('seller_id', $data);
        $newSellerId = $previousSellerId;

        $tenant->plan = (string) $data['plan'];
        $tenant->plan_id = (string) $data['plan'];
        $tenant->monthly_price = (float) $data['monthly_price'];
        $tenant->billing_date = $data['billing_date'] ?? null;
        if (isset($data['max_branches'])) {
            $tenant->max_branches = (int) $data['max_branches'];
        }
        if (isset($data['can_create_branches'])) {
            $tenant->can_create_branches = (bool) $data['can_create_branches'];
        }
        if ($sellerFieldProvided) {
            $newSellerId = !empty($data['seller_id']) ? (int) $data['seller_id'] : null;
            if ($tenant->isMaster() && $newSellerId !== null) {
                throw new \DomainException('El Tenant Maestro no puede ser asignado a un vendedor ni a una cartera comercial.');
            }
            $tenant->seller_id = $newSellerId;
            if ($newSellerId === null) {
                // Limpiar seller_name al desasignar vendedor
                $data['seller_name'] = null;
            }
        }
        if (isset($data['status'])) {
            $statusEnum = \App\Enums\SaasSubscriptionStatusEnum::tryFrom((string) $data['status']);
            if ($statusEnum) {
                if ($tenant->isMaster() && !$statusEnum->canOperate()) {
                    throw new \DomainException('El Tenant Maestro no puede ser suspendido ni cancelado.');
                }
                $tenant->is_branch_active = $statusEnum->canOperate();
            }
        }
        if (!empty($data['created_at'])) {
            $tenant->created_at = \Carbon\Carbon::parse((string) $data['created_at']);
        }
        $tenant->save();

        app(\App\Contracts\Tenancy\SaasSubscriptionServiceInterface::class)->syncTenantSubscription($tenant, $data);

        if (!$tenant->isMaster() && $sellerFieldProvided && $previousSellerId !== $newSellerId) {
            $this->recordSellerAssignment(
                (string) $tenant->id,
                $previousSellerId,
                $newSellerId,
                !empty($data['seller_assignment_reason'])
                    ? (string) $data['seller_assignment_reason']
                    : 'Actualización desde facturación de empresa'
            );
        }

        return $tenant;
    }

    /**
     * Registra en la tabla central saas_seller_assignments cualquier cambio de vendedor.
     */
    protected function recordSellerAssignment(
        string $tenantId,
        ?int $previousSellerId,
        ?int $newSellerId,
        string $reason
    ): void {
        try {
            $centralConn = $this->centralConnection();
            if (!Schema::connection($centralConn)->hasTable('saas_seller_assignments')) {
                return;
            }

            $actor = auth()->user();
            \App\Models\SaasSellerAssignment::create([
                'tenant_id' => $tenantId,
                'previous_seller_id' => $previousSellerId,
                'new_seller_id' => $newSellerId,
                'reason' => $reason,
                'assigned_by' => $actor?->id ? (int) $actor->id : null,
                'assigned_by_name' => $actor?->username ?? $actor?->name ?? $actor?->email ?? 'Sistema',
                'assigned_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning("Error registrando asignación de vendedor para tenant {$tenantId}: " . $e->getMessage());
        }
    }
}
