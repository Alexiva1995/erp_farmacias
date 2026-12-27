<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Http\Resources\TenantResource;
use App\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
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
     * Lista de bases de datos e identificadores no comerciales excluidos del listado.
     *
     * @return array<int, string>
     */
    protected function excludedDatabaseNames(string $centralConn): array
    {
        $centralDb = strtolower((string) config("database.connections.{$centralConn}.database", ''));

        return array_values(array_unique(array_filter(array_merge(
            [$centralDb, 'tovaerp_master', 'tovaerp_central', 'information_schema', 'mysql', 'performance_schema', 'sys'],
            array_map('strtolower', (array) config('saas.excluded_databases', []))
        ))));
    }

    /**
     * Pagina y filtra tenants comerciales directamente en la base central.
     * Solo escanea MySQL con SHOW DATABASES cuando se solicita explícitamente el filtro de huérfanas.
     *
     * @param array<string, mixed> $filters
     */
    public function paginateTenants(array $filters = []): LengthAwarePaginator
    {
        $centralConn = $this->centralConnection();
        $perPage = max(1, min((int) ($filters['per_page'] ?? 25), 100));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $sortBy = strtolower(trim((string) ($filters['sort_by'] ?? 'created_at')));
        $sortDir = strtolower(trim((string) ($filters['sort_dir'] ?? 'desc'))) === 'asc' ? 'asc' : 'desc';

        $statusFilter = trim((string) ($filters['status'] ?? ''));
        $verticalFilter = trim((string) ($filters['vertical'] ?? ''));

        // Solo ejecutar SHOW DATABASES cuando se filtran explícitamente bases huérfanas
        if ($statusFilter === 'orphan' || $verticalFilter === 'orphan') {
            return $this->paginateOrphanDatabases($filters, $perPage, $page, $sortBy, $sortDir);
        }

        if (!Schema::connection($centralConn)->hasTable('tenants')) {
            return new LengthAwarePaginator([], 0, $perPage, $page, [
                'path' => request()->url(),
                'query' => request()->query(),
            ]);
        }

        $excludedIds = $this->excludedDatabaseNames($centralConn);
        $hasSubscriptionsTable = Schema::connection($centralConn)->hasTable('saas_subscriptions');
        $hasSellersTable = Schema::connection($centralConn)->hasTable('saas_sellers');
        $hasDomainsTable = Schema::connection($centralConn)->hasTable('domains');
        $hasInvoicesTable = Schema::connection($centralConn)->hasTable('saas_invoices');

        $selectColumns = [
            'tenants.id',
            'tenants.parent_tenant_id',
            'tenants.company_name',
            'tenants.branch_code',
            'tenants.branch_address',
            'tenants.branch_phone',
            'tenants.can_create_branches',
            'tenants.max_branches',
            'tenants.is_branch_active',
            'tenants.is_master',
            'tenants.seller_id',
            'tenants.vertical',
            'tenants.plan_id',
            'tenants.data',
            'tenants.created_at',
            'tenants.updated_at',
            'tenants.deleted_at',
        ];

        $hasDemoCol = Schema::connection($centralConn)->hasColumn('tenants', 'is_demo');
        $hasExcludeInventoryCol = Schema::connection($centralConn)->hasColumn('tenants', 'exclude_from_inventory_count');
        if (Schema::connection($centralConn)->hasColumn('tenants', 'logo_path')) {
            $selectColumns[] = 'tenants.logo_path';
        }
        if ($hasDemoCol) {
            $selectColumns[] = 'tenants.is_demo';
        }
        if ($hasExcludeInventoryCol) {
            $selectColumns[] = 'tenants.exclude_from_inventory_count';
        }

        if ($hasInvoicesTable) {
            $selectColumns[] = DB::raw('COALESCE(inv_stats.open_invoices_count, 0) as open_invoices_count');
            $selectColumns[] = DB::raw('COALESCE(inv_stats.overdue_invoices_count, 0) as overdue_invoices_count');
        }

        $query = Tenant::on($centralConn)
            ->select($selectColumns)
            ->where(function ($q): void {
                $q->where('tenants.is_master', false)
                    ->orWhereNull('tenants.is_master');
            })
            ->whereNotIn(DB::raw('LOWER(tenants.id)'), $excludedIds)
            ->with([
                'domains:id,domain,tenant_id',
                'parentTenant:id,company_name',
                'seller:id,code,name,is_active',
                'subscription:id,tenant_id,company_name,contact_name,contact_email,contact_phone,domain,vertical,saas_plan_id,plan_code,billing_cycle,license_key,status,price_agreed_usd,current_period_ends_at,grace_period_ends_at,is_remote,max_users,max_branches,seller_id,seller_name,notes',
            ])
            ->withCount('branches');

        if ($hasSubscriptionsTable) {
            // Subconsulta agrupada para unir como máximo la suscripción activa más reciente por tenant sin duplicar filas
            $latestSubQuery = DB::connection($centralConn)
                ->table('saas_subscriptions')
                ->selectRaw('tenant_id, MAX(id) as latest_id')
                ->whereNull('deleted_at')
                ->groupBy('tenant_id');

            $query->leftJoinSub($latestSubQuery, 'latest_sub', function ($join): void {
                $join->on('latest_sub.tenant_id', '=', 'tenants.id');
            })->leftJoin('saas_subscriptions', 'saas_subscriptions.id', '=', 'latest_sub.latest_id');
        }

        if ($hasSellersTable) {
            $query->leftJoin('saas_sellers', 'saas_sellers.id', '=', 'tenants.seller_id');
        }

        if ($hasInvoicesTable) {
            // Conteo agregado de facturas abiertas y vencidas por tenant sin subconsultas correlacionadas
            $invoiceStatsSub = DB::connection($centralConn)
                ->table('saas_invoices')
                ->selectRaw("tenant_id, SUM(CASE WHEN status IN ('pending', 'partial', 'overdue') THEN 1 ELSE 0 END) as open_invoices_count, SUM(CASE WHEN status = 'overdue' THEN 1 ELSE 0 END) as overdue_invoices_count")
                ->whereNull('deleted_at')
                ->groupBy('tenant_id');

            $query->leftJoinSub($invoiceStatsSub, 'inv_stats', function ($join): void {
                $join->on('inv_stats.tenant_id', '=', 'tenants.id');
            });
        }

        if ($hasDemoCol) {
            if ($statusFilter === 'demo') {
                $query->where('tenants.is_demo', true);
            } else {
                // Excluir entornos demo del listado comercial por defecto
                $query->where(function ($q): void {
                    $q->where('tenants.is_demo', false)
                        ->orWhereNull('tenants.is_demo');
                });
            }
        } elseif ($statusFilter === 'demo') {
            $query->whereRaw('1 = 0');
        }

        // Filtro por estado de suscripción (incluye filtros compuestos de KPIs)
        if ($statusFilter === 'demo') {
            // Ya filtrado por tenants.is_demo = true
        } elseif ($statusFilter === 'at_risk') {
            if ($hasSubscriptionsTable) {
                $query->whereIn('saas_subscriptions.status', ['grace', 'past_due', 'suspended']);
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif ($statusFilter === 'expiring_soon') {
            if ($hasSubscriptionsTable) {
                $todayStart = now()->startOfDay();
                $inSevenDaysEnd = now()->addDays(7)->endOfDay();
                $query->whereRaw("LOWER(COALESCE(NULLIF(saas_subscriptions.billing_cycle, ''), 'monthly')) != 'lifetime'")
                    ->whereRaw("COALESCE(saas_subscriptions.status, 'active') IN ('active', 'trial')")
                    ->whereBetween('saas_subscriptions.current_period_ends_at', [$todayStart, $inSevenDaysEnd]);
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif ($statusFilter !== '' && $statusFilter !== 'all') {
            if ($hasSubscriptionsTable) {
                $query->whereRaw("COALESCE(saas_subscriptions.status, 'active') = ?", [$statusFilter]);
            } elseif ($statusFilter !== 'active') {
                $query->whereRaw('1 = 0');
            }
        }

        // Filtro por vertical comercial
        if ($verticalFilter !== '' && $verticalFilter !== 'all') {
            if ($hasSubscriptionsTable) {
                $query->whereRaw("COALESCE(NULLIF(tenants.vertical, ''), NULLIF(saas_subscriptions.vertical, ''), 'pharmacy') = ?", [$verticalFilter]);
            } else {
                $query->whereRaw("COALESCE(NULLIF(tenants.vertical, ''), 'pharmacy') = ?", [$verticalFilter]);
            }
        }

        // Filtro por plan contratado
        $planFilter = trim((string) ($filters['plan'] ?? ''));
        if ($planFilter !== '' && $planFilter !== 'all') {
            $normalizedPlan = strtolower($planFilter);
            if ($hasSubscriptionsTable) {
                $query->whereRaw("LOWER(COALESCE(NULLIF(saas_subscriptions.plan_code, ''), NULLIF(tenants.plan_id, ''), 'basic')) = ?", [$normalizedPlan]);
            } else {
                $query->whereRaw("LOWER(COALESCE(NULLIF(tenants.plan_id, ''), 'basic')) = ?", [$normalizedPlan]);
            }
        }

        // Filtro por vendedor asignado
        $sellerFilter = trim((string) ($filters['seller_id'] ?? ''));
        if ($sellerFilter !== '' && $sellerFilter !== 'all') {
            if ($sellerFilter === 'unassigned' || $sellerFilter === 'null') {
                $query->whereNull('tenants.seller_id');
                if ($hasSubscriptionsTable) {
                    $query->whereNull('saas_subscriptions.seller_id');
                }
            } elseif (is_numeric($sellerFilter) && (int) $sellerFilter > 0) {
                $sellerId = (int) $sellerFilter;
                $query->where(function ($q) use ($sellerId, $hasSubscriptionsTable): void {
                    $q->where('tenants.seller_id', $sellerId);
                    if ($hasSubscriptionsTable) {
                        $q->orWhere('saas_subscriptions.seller_id', $sellerId);
                    }
                });
            }
        }

        // Búsqueda libre sobre columnas centrales, dominios, suscripción y vendedor
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . mb_strtolower($search) . '%';
            $query->where(function ($q) use ($like, $hasSubscriptionsTable, $hasSellersTable, $hasDomainsTable): void {
                $q->whereRaw('LOWER(COALESCE(tenants.company_name, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(tenants.id) LIKE ?', [$like]);

                if ($hasDomainsTable) {
                    $q->orWhereExists(function ($sub) use ($like): void {
                        $sub->select(DB::raw(1))
                            ->from('domains')
                            ->whereColumn('domains.tenant_id', 'tenants.id')
                            ->whereRaw('LOWER(domains.domain) LIKE ?', [$like]);
                    });
                }

                if ($hasSubscriptionsTable) {
                    $q->orWhereRaw('LOWER(COALESCE(saas_subscriptions.license_key, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(saas_subscriptions.contact_email, \'\')) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(saas_subscriptions.seller_name, \'\')) LIKE ?', [$like]);
                }

                if ($hasSellersTable) {
                    $q->orWhereRaw('LOWER(COALESCE(saas_sellers.name, \'\')) LIKE ?', [$like]);
                }
            });
        }

        // Ordenamiento seguro con whitelist estricta
        $orderColumn = match ($sortBy) {
            'id' => 'tenants.id',
            'company_name' => 'tenants.company_name',
            'vertical' => 'tenants.vertical',
            'seller_name' => $hasSellersTable ? 'saas_sellers.name' : 'tenants.company_name',
            'updated_at' => 'tenants.updated_at',
            'branches_count' => 'branches_count',
            'plan' => $hasSubscriptionsTable ? 'saas_subscriptions.plan_code' : 'tenants.plan_id',
            'status', 'subscription_status' => $hasSubscriptionsTable ? 'saas_subscriptions.status' : 'tenants.is_branch_active',
            'billing_date', 'current_period_ends_at' => $hasSubscriptionsTable ? 'saas_subscriptions.current_period_ends_at' : 'tenants.created_at',
            'monthly_price', 'price_agreed_usd' => $hasSubscriptionsTable ? 'saas_subscriptions.price_agreed_usd' : 'tenants.created_at',
            default => 'tenants.created_at',
        };

        $query->orderBy($orderColumn, $sortDir)
            ->orderBy('tenants.id', 'asc');

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * Escanea y pagina únicamente bases de datos físicas sin registro en tenants.
     *
     * @param array<string, mixed> $filters
     */
    protected function paginateOrphanDatabases(
        array $filters,
        int $perPage,
        int $page,
        string $sortBy,
        string $sortDir
    ): LengthAwarePaginator {
        $centralConn = $this->centralConnection();
        $orphans = [];

        try {
            $registeredDbNames = [];
            if (Schema::connection($centralConn)->hasTable('tenants')) {
                $tenants = Tenant::on($centralConn)
                    ->withTrashed()
                    ->select(['id', 'data'])
                    ->get();

                foreach ($tenants as $tenant) {
                    /** @var Tenant $tenant */
                    if ((bool) ($tenant->is_remote ?? false)) {
                        continue;
                    }
                    $dbName = $tenant->database()->getName();
                    if ($dbName !== null && $dbName !== '') {
                        $registeredDbNames[] = strtolower($dbName);
                    }
                }
            }

            $prefix = (string) config('tenancy.database.prefix', 'tovaerp_tenant_');
            $excludedDbs = $this->excludedDatabaseNames($centralConn);
            $rawDatabases = collect(DB::connection($centralConn)->select('SHOW DATABASES'))->pluck('Database')->values();

            $tenantDatabases = $rawDatabases->filter(function (string $dbName) use ($prefix, $registeredDbNames, $excludedDbs): bool {
                $lower = strtolower($dbName);
                if (in_array($lower, $excludedDbs, true) || in_array($lower, $registeredDbNames, true)) {
                    return false;
                }

                return str_starts_with($lower, strtolower($prefix))
                    || str_starts_with($lower, 'tovaerp_')
                    || str_contains($lower, 'tenant');
            });

            foreach ($tenantDatabases as $dbName) {
                $cleanId = str_starts_with($dbName, $prefix)
                    ? substr($dbName, strlen($prefix))
                    : (str_starts_with($dbName, 'tovaerp_') ? substr($dbName, strlen('tovaerp_')) : $dbName);

                $orphans[] = [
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
        } catch (\Throwable $e) {
            Log::warning('No se pudieron escanear bases de datos de MySQL para tenants huérfanos: ' . $e->getMessage());
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $needle = mb_strtolower($search);
            $orphans = array_values(array_filter($orphans, static function (array $item) use ($needle): bool {
                $haystack = mb_strtolower(($item['company_name'] ?? '') . ' ' . ($item['id'] ?? '') . ' ' . ($item['database'] ?? ''));

                return str_contains($haystack, $needle);
            }));
        }

        $sortField = in_array($sortBy, ['id', 'company_name'], true) ? $sortBy : 'id';
        usort($orphans, static function (array $a, array $b) use ($sortField, $sortDir): int {
            $cmp = strcasecmp((string) ($a[$sortField] ?? ''), (string) ($b[$sortField] ?? ''));

            return $sortDir === 'asc' ? $cmp : -$cmp;
        });

        $total = count($orphans);
        $items = array_slice($orphans, ($page - 1) * $perPage, $perPage);

        return new LengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => request()->url(),
            'query' => request()->query(),
        ]);
    }

    /**
     * Compatibilidad con llamadas existentes: devuelve la página solicitada como arreglo serializado.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function listAllTenantsAndOrphans(array $filters = []): array
    {
        $paginator = $this->paginateTenants($filters);

        return TenantResource::collection($paginator->getCollection())->resolve();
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
     * Resuelve la ruta absoluta del archivo de logo de un tenant en almacenamiento central o prefijado.
     */
    public function resolveLogoFilePath(string $tenantId): ?string
    {
        $centralConn = $this->centralConnection();
        $tenant = Tenant::on($centralConn)->select(['id', 'logo_path'])->find($tenantId);
        if (!$tenant || empty($tenant->logo_path)) {
            return null;
        }

        $relativePath = ltrim(str_replace('\\', '/', (string) $tenant->logo_path), '/');
        if (str_contains($relativePath, '..')) {
            return null;
        }

        // Ruta central absoluta (inmune al prefijo de FilesystemTenancyBootstrapper)
        $centralAbsolute = base_path('storage/app/public/' . $relativePath);
        if (is_file($centralAbsolute)) {
            return $centralAbsolute;
        }

        // Respaldo: archivo guardado previamente bajo el disco prefijado del tenant actual
        try {
            $diskPath = Storage::disk('public')->path($relativePath);
            if (is_file($diskPath)) {
                return $diskPath;
            }
        } catch (\Throwable) {
            // Ignorar si el disco no está disponible
        }

        return null;
    }

    /**
     * Subir o reemplazar el logo de un tenant para visualización exclusiva en consola SaaS.
     */
    public function uploadLogo(string $tenantId, UploadedFile $file): Tenant
    {
        $centralConn = $this->centralConnection();
        $tenant = Tenant::on($centralConn)->findOrFail($tenantId);

        $this->deleteLogoFiles((string) ($tenant->logo_path ?? ''));

        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'png');
        $relativeDir = "tenants/{$tenant->id}";
        $filename = 'logo-' . time() . ".{$extension}";
        $targetDir = base_path('storage/app/public/' . $relativeDir);

        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0775, true);
        }

        $file->move($targetDir, $filename);
        $tenant->logo_path = "{$relativeDir}/{$filename}";
        $tenant->save();

        return $tenant->fresh(['domains:id,domain,tenant_id', 'seller:id,code,name,is_active', 'subscription']);
    }

    /**
     * Eliminar el logo de un tenant de la consola SaaS.
     */
    public function deleteLogo(string $tenantId): Tenant
    {
        $centralConn = $this->centralConnection();
        $tenant = Tenant::on($centralConn)->findOrFail($tenantId);

        $this->deleteLogoFiles((string) ($tenant->logo_path ?? ''));

        $tenant->logo_path = null;
        $tenant->save();

        return $tenant->fresh(['domains:id,domain,tenant_id', 'seller:id,code,name,is_active', 'subscription']);
    }

    /**
     * Marca o desmarca un tenant como entorno demo no comercial.
     */
    public function toggleDemo(string $id, bool $isDemo): Tenant
    {
        $centralConn = $this->centralConnection();
        if (!Schema::connection($centralConn)->hasColumn('tenants', 'is_demo')) {
            throw new \RuntimeException('La columna is_demo no existe en la tabla tenants. Ejecuta php artisan migrate.');
        }

        $tenant = Tenant::on($centralConn)->find($id);
        if (!$tenant) {
            throw new \InvalidArgumentException("Tenant '{$id}' no encontrado.");
        }

        if ($tenant->isMaster()) {
            throw new \DomainException('El Tenant Maestro no puede marcarse como entorno demo.');
        }

        $tenant->is_demo = $isDemo;
        $tenant->save();

        // Si pasa a demo, quitar caché de suscripción para reflejar el cambio de inmediato
        \Illuminate\Support\Facades\Cache::forget("saas_sub_status_{$tenant->id}");
        \App\Services\Catalog\MasterCatalogBranchService::forgetCache();

        return $tenant->fresh(['domains:id,domain,tenant_id', 'seller:id,code,name,is_active', 'subscription']);
    }

    /**
     * Activa o desactiva la exclusión de un tenant del conteo de inventario y stock del catálogo maestro.
     */
    public function toggleInventoryCount(string $id, bool $excluded): Tenant
    {
        $centralConn = $this->centralConnection();
        if (!Schema::connection($centralConn)->hasColumn('tenants', 'exclude_from_inventory_count')) {
            throw new \RuntimeException('La columna exclude_from_inventory_count no existe en la tabla tenants. Ejecuta php artisan migrate.');
        }

        $tenant = Tenant::on($centralConn)->find($id);
        if (!$tenant) {
            throw new \InvalidArgumentException("Tenant '{$id}' no encontrado.");
        }

        if ($tenant->isMaster()) {
            throw new \DomainException('El Tenant Maestro no requiere esta configuración.');
        }

        $tenant->exclude_from_inventory_count = $excluded;
        $tenant->save();

        \App\Services\Catalog\MasterCatalogBranchService::forgetCache();

        return $tenant->fresh(['domains:id,domain,tenant_id', 'seller:id,code,name,is_active', 'subscription']);
    }

    /**
     * Elimina el archivo de logo tanto en la ruta central como en el disco prefijado si existe.
     */
    protected function deleteLogoFiles(string $logoPath): void
    {
        if ($logoPath === '' || str_starts_with($logoPath, 'http')) {
            return;
        }

        $relativePath = ltrim(str_replace('\\', '/', $logoPath), '/');
        if (str_contains($relativePath, '..')) {
            return;
        }

        $centralAbsolute = base_path('storage/app/public/' . $relativePath);
        if (is_file($centralAbsolute)) {
            @unlink($centralAbsolute);
        }

        try {
            Storage::disk('public')->delete($relativePath);
        } catch (\Throwable) {
            // Ignorar si no existe o falla el borrado en disco prefijado
        }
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
