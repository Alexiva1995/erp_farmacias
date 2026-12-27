<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Contracts\Repositories\SaasSellerCommissionRepositoryInterface;
use App\Contracts\Repositories\SaasSellerRepositoryInterface;
use App\Contracts\Tenancy\SaasSellerServiceInterface;
use App\Enums\RoleEnum;
use App\Enums\SaasInvoiceStatusEnum;
use App\Enums\SaasSubscriptionStatusEnum;
use App\Models\SaasInvoice;
use App\Models\SaasSeller;
use App\Models\SaasSellerAssignment;
use App\Models\SaasSellerMilestoneSettlement;
use App\Models\SaasSellerRouteLog;
use App\Models\SaasSubscription;
use App\Models\SaasSubscriptionPayment;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SaasSellerService implements SaasSellerServiceInterface
{
    public function __construct(
        protected SaasSellerRepositoryInterface $repository,
        protected SaasCommercialCompensationService $compensationService,
        protected SaasSellerCommissionRepositoryInterface $commissionRepository
    ) {}

    /**
     * Resuelve el nombre de la conexión central de Tenancy.
     */
    protected function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }

    /**
     * Precarga en una sola consulta los datos básicos del usuario de acceso para evitar N+1.
     */
    protected function hydrateAccessUsers(LengthAwarePaginator $paginator): LengthAwarePaginator
    {
        $items = $paginator->getCollection();
        $userIds = $items
            ->pluck('user_id')
            ->filter(fn ($id) => $id !== null)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (empty($userIds)) {
            return $paginator;
        }

        $users = User::query()
            ->select(['id', 'username', 'email', 'role_id', 'is_active'])
            ->whereIn('id', $userIds)
            ->get()
            ->keyBy('id');

        $items->each(function (SaasSeller $seller) use ($users): void {
            if ($seller->user_id !== null && $users->has((int) $seller->user_id)) {
                $user = $users->get((int) $seller->user_id);
                $seller->setAttribute('access_user_summary', [
                    'id' => (int) $user->id,
                    'username' => (string) $user->username,
                    'email' => $user->email,
                    'role_id' => (int) $user->role_id,
                    'is_active' => (bool) $user->is_active,
                ]);
            }
        });

        return $paginator;
    }

    /**
     * Precarga en una sola consulta los totales pendientes por liquidar para evitar N+1.
     */
    protected function hydratePendingCommissions(LengthAwarePaginator $paginator): LengthAwarePaginator
    {
        $items = $paginator->getCollection();
        $sellerIds = $items
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (empty($sellerIds)) {
            return $paginator;
        }

        $totalsBySeller = $this->commissionRepository->getUnpaidTotalsBySellerIds($sellerIds);

        $items->each(static function (SaasSeller $seller) use ($totalsBySeller): void {
            $seller->setAttribute('pending_commissions_usd', $totalsBySeller[(int) $seller->id] ?? 0.0);
        });

        return $paginator;
    }

    /**
     * @inheritDoc
     */
    public function getPaginatedSellers(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $paginator = $this->repository->paginate($filters, $perPage);
        $paginator = $this->hydrateAccessUsers($paginator);

        return $this->hydratePendingCommissions($paginator);
    }

    /**
     * @inheritDoc
     */
    public function getSellerById(int $id): SaasSeller
    {
        $seller = $this->repository->findById($id);
        if (!$seller) {
            throw new InvalidArgumentException("El vendedor #{$id} no existe.");
        }

        return $seller;
    }

    /**
     * @inheritDoc
     */
    public function findSellerByUserId(int $userId): ?SaasSeller
    {
        return $this->repository->findByUserId($userId);
    }

    /**
     * Genera o normaliza un username único para el usuario de acceso del vendedor.
     */
    protected function resolveUniqueUsername(?string $requested, string $code, ?string $email): string
    {
        $base = trim((string) ($requested ?? ''));
        if ($base === '' && $email) {
            $base = Str::before($email, '@');
        }
        if ($base === '') {
            $base = 'seller_' . Str::lower($code);
        }

        $base = Str::slug($base, '_');
        if ($base === '') {
            $base = 'seller_' . Str::lower($code);
        }

        $candidate = Str::limit($base, 40, '');
        $suffix = 1;
        while (User::query()->where('username', $candidate)->exists()) {
            $candidate = Str::limit($base, 36, '') . '_' . $suffix;
            $suffix++;
        }

        return $candidate;
    }

    /**
     * Garantiza que el rol Asesor Comercial exista en la conexión actual de users
     * antes de crear el acceso del vendedor.
     */
    protected function ensureAsesorComercialRoleExists(): void
    {
        $conn = (new User())->getConnectionName() ?: DB::getDefaultConnection();
        $db = DB::connection($conn);
        $schema = $db->getSchemaBuilder();

        if (!$schema->hasTable('roles')) {
            return;
        }

        $roleId = RoleEnum::ASESOR_COMERCIAL->value;
        if (!$db->table('roles')->where('id', $roleId)->exists()) {
            $payload = [
                'id' => $roleId,
                'name' => RoleEnum::ASESOR_COMERCIAL->label(),
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if ($schema->hasColumn('roles', 'menu_permissions')) {
                $payload['menu_permissions'] = null;
            }
            $db->table('roles')->insertOrIgnore($payload);
        }
    }

    /**
     * Resuelve la creación o actualización del usuario de acceso de un vendedor SaaS.
     *
     * @param array<string, mixed> $data
     * @return array{user_id: int|null, access_enabled: bool, generated_password: string|null}
     */
    protected function resolveAccessAccount(array $data, ?SaasSeller $existingSeller = null): array
    {
        $accessEnabled = array_key_exists('access_enabled', $data)
            ? (bool) $data['access_enabled']
            : (bool) ($existingSeller?->access_enabled ?? true);

        $accessMode = (string) ($data['access_mode'] ?? ($existingSeller ? 'none' : 'create'));
        $currentUserId = $existingSeller?->user_id ? (int) $existingSeller->user_id : null;
        $generatedPassword = null;

        if ($accessMode === 'link' || (array_key_exists('user_id', $data) && $data['user_id'] !== null && $accessMode !== 'create')) {
            $targetUserId = (int) $data['user_id'];
            $user = User::query()->find($targetUserId);
            if (!$user) {
                throw new InvalidArgumentException("El usuario #{$targetUserId} no existe en el contexto Maestro.");
            }

            $duplicate = SaasSeller::query()
                ->where('user_id', $targetUserId)
                ->when($existingSeller, fn ($q) => $q->where('id', '!=', $existingSeller->id))
                ->exists();
            if ($duplicate) {
                throw new DomainException('Este usuario ya está vinculado a otro vendedor SaaS.');
            }

            if (array_key_exists('access_enabled', $data)) {
                $user->is_active = $accessEnabled;
                $user->save();
            }

            return [
                'user_id' => (int) $user->id,
                'access_enabled' => $accessEnabled,
                'generated_password' => null,
            ];
        }

        if ($accessMode === 'create' || (!empty($data['create_access_user']) && $currentUserId === null)) {
            $email = trim((string) ($data['access_email'] ?? $data['email'] ?? ''));
            if ($email === '') {
                throw new DomainException('Debe indicar un correo electrónico para crear el usuario de acceso del vendedor.');
            }

            if (User::query()->where('email', $email)->exists()) {
                throw new DomainException("Ya existe un usuario registrado con el correo '{$email}'.");
            }

            $rawDocument = trim((string) ($data['document_number'] ?? $existingSeller?->document_number ?? ''));
            $cleanDocument = preg_replace('/\D+/', '', $rawDocument) ?: $rawDocument;
            $explicitPassword = isset($data['access_password']) ? (string) $data['access_password'] : '';

            if ($explicitPassword !== '') {
                $plainPassword = $explicitPassword;
            } elseif (!empty($data['generate_password'])) {
                $plainPassword = Str::password(14, letters: true, numbers: true, symbols: false);
                $generatedPassword = $plainPassword;
            } elseif ($cleanDocument !== '' && strlen($cleanDocument) >= 6) {
                $plainPassword = $cleanDocument;
            } else {
                throw new DomainException('Debe indicar una cédula válida (mínimo 6 caracteres) como contraseña inicial del vendedor.');
            }

            $username = $this->resolveUniqueUsername(
                isset($data['access_username']) ? (string) $data['access_username'] : null,
                (string) ($data['code'] ?? $existingSeller?->code ?? 'VEND'),
                $email
            );

            $this->ensureAsesorComercialRoleExists();

            $user = User::create([
                'username' => $username,
                'email' => $email,
                'password_hash' => $plainPassword,
                'role_id' => RoleEnum::ASESOR_COMERCIAL->value,
                'is_active' => $accessEnabled,
                'require_2fa' => false,
                'is_corporate_admin' => false,
            ]);

            return [
                'user_id' => (int) $user->id,
                'access_enabled' => $accessEnabled,
                'generated_password' => $generatedPassword,
            ];
        }

        // Si ya tiene usuario y solo cambió el estado de acceso, sincronizamos is_active en el usuario
        if ($currentUserId !== null && array_key_exists('access_enabled', $data)) {
            $user = User::query()->find($currentUserId);
            if ($user) {
                $user->is_active = $accessEnabled;
                $user->save();
            }
        }

        return [
            'user_id' => $currentUserId,
            'access_enabled' => $accessEnabled,
            'generated_password' => null,
        ];
    }

    /**
     * Extrae únicamente columnas persistibles del modelo SaasSeller.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function extractSellerAttributes(array $data): array
    {
        $allowed = [
            'code',
            'name',
            'document_number',
            'email',
            'phone',
            'commission_type',
            'commission_value',
            'monthly_goal_usd',
            'is_active',
            'notes',
        ];

        $payload = [];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }

        return $payload;
    }

    /**
     * Genera un código único correlativo para el vendedor (ej. VEND-01) evitando colisiones con soft-deletes.
     */
    protected function generateUniqueCode(): string
    {
        $prefix = 'VEND-';
        $lastNumber = 0;

        $existingCodes = SaasSeller::withTrashed()
            ->where('code', 'like', $prefix . '%')
            ->pluck('code');

        foreach ($existingCodes as $code) {
            $suffix = substr((string) $code, strlen($prefix));
            if (ctype_digit($suffix)) {
                $num = (int) $suffix;
                if ($num > $lastNumber) {
                    $lastNumber = $num;
                }
            }
        }

        $next = $lastNumber + 1;
        do {
            $candidate = $prefix . str_pad((string) $next, 2, '0', STR_PAD_LEFT);
            $next++;
        } while (SaasSeller::withTrashed()->where('code', $candidate)->exists());

        return $candidate;
    }

    /**
     * @inheritDoc
     */
    public function createSeller(array $data): SaasSeller
    {
        $payload = $this->extractSellerAttributes($data);
        $rawCode = strtoupper(trim((string) ($payload['code'] ?? '')));
        $payload['code'] = $rawCode !== '' ? $rawCode : $this->generateUniqueCode();
        $data['code'] = $payload['code'];
        $payload['commission_value'] = (float) ($payload['commission_value'] ?? 0);
        $payload['monthly_goal_usd'] = (float) ($payload['monthly_goal_usd'] ?? 0);
        $payload['is_active'] = (bool) ($payload['is_active'] ?? true);

        if (!empty($data['use_custom_compensation']) && is_array($data['compensation_rules'] ?? null)) {
            $payload['compensation_rules'] = $this->compensationService->normalizeRules(
                $data['compensation_rules'],
                $this->compensationService->getGlobalRules()
            );
        } else {
            $payload['compensation_rules'] = null;
        }

        $access = $this->resolveAccessAccount($data, null);
        $payload['user_id'] = $access['user_id'];
        $payload['access_enabled'] = $access['access_enabled'];

        $seller = $this->repository->create($payload);
        if ($access['generated_password'] !== null) {
            $seller->setAttribute('generated_access_password', $access['generated_password']);
        }

        return $seller->loadCount(['tenants' => fn ($q) => $q->where('is_master', false)]);
    }

    /**
     * @inheritDoc
     */
    public function updateSeller(int $id, array $data): SaasSeller
    {
        $seller = $this->getSellerById($id);
        $payload = $this->extractSellerAttributes($data);

        if (array_key_exists('code', $payload)) {
            $normalizedCode = strtoupper(trim((string) ($payload['code'] ?? '')));
            if ($normalizedCode === '') {
                unset($payload['code']);
            } else {
                $payload['code'] = $normalizedCode;
            }
        }
        if (array_key_exists('commission_value', $payload)) {
            $payload['commission_value'] = (float) $payload['commission_value'];
        }
        if (array_key_exists('monthly_goal_usd', $payload)) {
            $payload['monthly_goal_usd'] = (float) $payload['monthly_goal_usd'];
        }
        if (array_key_exists('is_active', $payload)) {
            $payload['is_active'] = (bool) $payload['is_active'];
        }

        if (array_key_exists('use_custom_compensation', $data)) {
            if (!empty($data['use_custom_compensation']) && is_array($data['compensation_rules'] ?? null)) {
                $payload['compensation_rules'] = $this->compensationService->normalizeRules(
                    $data['compensation_rules'],
                    $this->compensationService->getGlobalRules()
                );
            } else {
                $payload['compensation_rules'] = null;
            }
        } elseif (array_key_exists('compensation_rules', $data)) {
            $payload['compensation_rules'] = is_array($data['compensation_rules'])
                ? $this->compensationService->normalizeRules($data['compensation_rules'], $this->compensationService->getGlobalRules())
                : null;
        }

        $access = $this->resolveAccessAccount($data, $seller);
        $payload['user_id'] = $access['user_id'];
        $payload['access_enabled'] = $access['access_enabled'];

        $updated = $this->repository->update($seller, $payload);

        // Si el vendedor se desactiva, desactivar también el acceso de su usuario vinculado
        if (array_key_exists('is_active', $payload) && !$payload['is_active'] && $updated->user_id !== null) {
            User::query()->where('id', $updated->user_id)->update(['is_active' => false]);
        }

        // Mantener sincronizado seller_name en suscripciones activas para retrocompatibilidad
        $centralSchema = Schema::connection($this->centralConnection());
        if (isset($payload['name']) && $centralSchema->hasTable('saas_subscriptions') && $centralSchema->hasColumn('saas_subscriptions', 'seller_id')) {
            SaasSubscription::where('seller_id', $updated->id)->update(['seller_name' => $updated->name]);
        }

        if ($access['generated_password'] !== null) {
            $updated->setAttribute('generated_access_password', $access['generated_password']);
        }

        return $updated->loadCount(['tenants' => fn ($q) => $q->where('is_master', false)]);
    }

    /**
     * @inheritDoc
     */
    public function resetSellerAccessPassword(int $id, ?string $newPassword = null, bool $autoGenerate = true): array
    {
        $seller = $this->getSellerById($id);
        if (!$seller->user_id) {
            throw new DomainException('Este vendedor no tiene un usuario de acceso vinculado.');
        }

        $user = User::query()->find($seller->user_id);
        if (!$user) {
            throw new InvalidArgumentException("El usuario #{$seller->user_id} vinculado al vendedor ya no existe.");
        }

        $generated = null;
        if ($autoGenerate || empty($newPassword)) {
            $plainPassword = Str::password(14, letters: true, numbers: true, symbols: false);
            $generated = $plainPassword;
        } else {
            $plainPassword = $newPassword;
        }

        $user->password_hash = $plainPassword;
        $user->save();

        return [
            'user_id' => (int) $user->id,
            'username' => (string) $user->username,
            'email' => $user->email,
            'generated_password' => $generated,
        ];
    }

    /**
     * @inheritDoc
     */
    public function getAvailableAccessUsers(?int $includeUserId = null): array
    {
        $linkedIds = SaasSeller::query()
            ->whereNotNull('user_id')
            ->when($includeUserId !== null, fn ($q) => $q->where('user_id', '!=', $includeUserId))
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $users = User::query()
            ->select(['id', 'username', 'email', 'role_id', 'is_active'])
            ->where('role_id', RoleEnum::ASESOR_COMERCIAL->value)
            ->when(!empty($linkedIds), fn ($q) => $q->whereNotIn('id', $linkedIds))
            ->orderBy('username')
            ->limit(100)
            ->get();

        return $users->map(fn (User $u) => [
            'id' => (int) $u->id,
            'username' => (string) $u->username,
            'email' => $u->email,
            'role_id' => (int) $u->role_id,
            'is_active' => (bool) $u->is_active,
        ])->values()->all();
    }

    /**
     * @inheritDoc
     */
    public function getSellerCompensationSummary(int $sellerId, ?string $period = null, int $validatedRouteDays = 0): array
    {
        $seller = $this->getSellerById($sellerId);

        try {
            $refDate = $period ? Carbon::createFromFormat('Y-m', $period)->startOfMonth() : Carbon::now()->startOfMonth();
        } catch (\Throwable) {
            $refDate = Carbon::now()->startOfMonth();
        }
        $periodStart = (clone $refDate)->startOfMonth();
        $periodEnd = (clone $refDate)->endOfMonth();
        $periodKey = $periodStart->format('Y-m');

        $centralSchema = Schema::connection($this->centralConnection());
        $hasDemoCol = $centralSchema->hasTable('tenants') && $centralSchema->hasColumn('tenants', 'is_demo');
        $masterTenantIds = ($centralSchema->hasTable('tenants') && $centralSchema->hasColumn('tenants', 'is_master'))
            ? Tenant::withTrashed()
                ->where(static function ($q) use ($hasDemoCol): void {
                    $q->where('is_master', true);
                    if ($hasDemoCol) {
                        $q->orWhere('is_demo', true);
                    }
                })
                ->pluck('id')
                ->map(static fn ($id): string => (string) $id)
                ->all()
            : [];

        $totalAssignedQuery = Tenant::query()
            ->where('seller_id', $seller->id)
            ->where('is_master', false);
        if ($hasDemoCol) {
            $totalAssignedQuery->where(static function ($q): void {
                $q->where('is_demo', false)->orWhereNull('is_demo');
            });
        }
        $totalAssigned = $totalAssignedQuery->count();

        $activeClients = 0;
        if ($centralSchema->hasTable('saas_subscriptions')) {
            $activeStatuses = [
                SaasSubscriptionStatusEnum::ACTIVE->value,
                SaasSubscriptionStatusEnum::TRIAL->value,
                SaasSubscriptionStatusEnum::GRACE->value,
            ];
            $activeClients = SaasSubscription::query()
                ->where('seller_id', $seller->id)
                ->whereIn('status', $activeStatuses)
                ->when(!empty($masterTenantIds), static function ($q) use ($masterTenantIds): void {
                    $q->where(static function ($sq) use ($masterTenantIds): void {
                        $sq->whereNull('tenant_id')->orWhereNotIn('tenant_id', $masterTenantIds);
                    });
                })
                ->count();
        }

        // Cobros reales: únicamente pagos approved filtrados por paid_at en el período
        $firstMonthCollectedUsd = 0.0;
        $recurringCollectedUsd = 0.0;
        $totalCollectedUsd = 0.0;
        $newClientsCount = 0;

        if ($centralSchema->hasTable('saas_subscription_payments')) {
            $hasCycleCol = $centralSchema->hasColumn('saas_subscription_payments', 'payment_cycle_type');
            $paymentCols = ['id', 'tenant_id', 'saas_subscription_id', 'saas_invoice_id', 'amount_usd', 'status', 'paid_at'];
            if ($hasCycleCol) {
                $paymentCols[] = 'payment_cycle_type';
            }

            $periodPayments = SaasSubscriptionPayment::query()
                ->select($paymentCols)
                ->with([
                    'invoice:id,seller_id',
                    'subscription:id,seller_id',
                ])
                ->where('status', 'approved')
                ->whereBetween('paid_at', [$periodStart, $periodEnd])
                ->when(!empty($masterTenantIds), static function ($q) use ($masterTenantIds): void {
                    $q->where(static function ($sq) use ($masterTenantIds): void {
                        $sq->whereNull('tenant_id')->orWhereNotIn('tenant_id', $masterTenantIds);
                    });
                })
                ->where(function ($q) use ($seller) {
                    $q->whereHas('invoice', fn ($iq) => $iq->where('seller_id', $seller->id))
                        ->orWhere(function ($sq) use ($seller) {
                            $sq->whereNull('saas_invoice_id')
                                ->whereHas('subscription', fn ($subQ) => $subQ->where('seller_id', $seller->id));
                        });
                })
                ->get();

            $tenantIdsInPeriod = $periodPayments
                ->pluck('tenant_id')
                ->filter()
                ->map(static fn ($id): string => (string) $id)
                ->unique()
                ->values()
                ->all();

            // Determinar el primer pago aprobado cronológicamente por tenant para clasificar first_month vs recurring
            $firstApprovedPaymentIds = [];
            $tenantsWithReferencePaidInvoice = [];
            if (!empty($tenantIdsInPeriod)) {
                $firstApprovedPaymentIds = SaasSubscriptionPayment::query()
                    ->select(['id', 'tenant_id', 'paid_at'])
                    ->where('status', 'approved')
                    ->whereIn('tenant_id', $tenantIdsInPeriod)
                    ->orderBy('paid_at', 'asc')
                    ->orderBy('id', 'asc')
                    ->get()
                    ->groupBy('tenant_id')
                    ->map(static fn ($group): int => (int) $group->first()->id)
                    ->all();

                if ($centralSchema->hasTable('saas_invoices') && $centralSchema->hasColumn('saas_invoices', 'is_reference_paid')) {
                    $tenantsWithReferencePaidInvoice = \App\Models\SaasInvoice::query()
                        ->whereIn('tenant_id', $tenantIdsInPeriod)
                        ->where('is_reference_paid', true)
                        ->where('status', '!=', \App\Enums\SaasInvoiceStatusEnum::VOIDED->value)
                        ->pluck('tenant_id')
                        ->map(static fn ($id): string => (string) $id)
                        ->flip()
                        ->all();
                }
            }

            $firstMonthTenants = [];
            foreach ($periodPayments as $payment) {
                $amount = (float) $payment->amount_usd;
                $totalCollectedUsd += $amount;

                $cycleType = $hasCycleCol ? (string) ($payment->payment_cycle_type ?? '') : '';
                if ($cycleType === 'first_month') {
                    $isFirstMonth = true;
                } elseif ($cycleType === 'recurring') {
                    $isFirstMonth = false;
                } else {
                    $tid = (string) ($payment->tenant_id ?? '');
                    $hasRefPaid = $tid !== '' && array_key_exists($tid, $tenantsWithReferencePaidInvoice);
                    $isFirstMonth = !$hasRefPaid && $tid !== '' && (($firstApprovedPaymentIds[$tid] ?? 0) === (int) $payment->id);
                }

                if ($isFirstMonth) {
                    $firstMonthCollectedUsd += $amount;
                    if (!empty($payment->tenant_id)) {
                        $firstMonthTenants[(string) $payment->tenant_id] = true;
                    }
                } else {
                    $recurringCollectedUsd += $amount;
                }
            }

            $newClientsCount = count($firstMonthTenants);
        }

        // Fallback si no hubo pagos first_month pero sí altas en el mes
        if ($newClientsCount === 0) {
            $newClientsQuery = Tenant::query()
                ->where('seller_id', $seller->id)
                ->where('is_master', false)
                ->whereBetween('created_at', [$periodStart, $periodEnd]);
            if ($hasDemoCol) {
                $newClientsQuery->where(static function ($q): void {
                    $q->where('is_demo', false)->orWhereNull('is_demo');
                });
            }
            $newClientsCount = $newClientsQuery->count();
        }

        // Jornadas de ruta validadas reales (si no se pasó un valor explícito > 0)
        $resolvedRouteDays = max(0, $validatedRouteDays);
        if ($resolvedRouteDays === 0 && $centralSchema->hasTable('saas_seller_route_logs')) {
            $resolvedRouteDays = SaasSellerRouteLog::query()
                ->where('seller_id', $seller->id)
                ->where('status', 'validated')
                ->whereBetween('route_date', [$periodStart->toDateString(), $periodEnd->toDateString()])
                ->count();
        }

        // Hitos ya liquidados para evitar doble pago
        $alreadySettledMilestones = [];
        if ($centralSchema->hasTable('saas_seller_milestone_settlements')) {
            $alreadySettledMilestones = SaasSellerMilestoneSettlement::query()
                ->where('seller_id', $seller->id)
                ->pluck('milestone_number')
                ->map(static fn ($num): int => (int) $num)
                ->all();
        }

        $metrics = [
            'period' => $periodKey,
            'total_assigned_clients' => $totalAssigned,
            'active_clients_count' => $activeClients,
            'new_clients_count' => $newClientsCount,
            'total_collected_usd' => round($totalCollectedUsd, 2),
            'first_month_collected_usd' => round($firstMonthCollectedUsd, 2),
            'recurring_collected_usd' => round($recurringCollectedUsd, 2),
            'validated_route_days' => $resolvedRouteDays,
            'already_settled_milestones' => $alreadySettledMilestones,
        ];

        $estimate = $this->compensationService->estimateForSeller($seller, $metrics);

        return [
            'seller' => [
                'id' => (int) $seller->id,
                'code' => (string) $seller->code,
                'name' => (string) $seller->name,
                'commission_type' => (string) $seller->commission_type,
                'commission_value' => (float) $seller->commission_value,
            ],
            'metrics' => $metrics,
            'compensation' => $estimate,
        ];
    }

    /**
     * @inheritDoc
     */
    public function deleteSeller(int $id): bool
    {
        $seller = $this->getSellerById($id);

        if ($seller->user_id !== null) {
            User::query()->where('id', $seller->user_id)->update(['is_active' => false]);
        }

        return $this->repository->delete($seller);
    }

    /**
     * @inheritDoc
     */
    public function getSellerPortfolio(int $sellerId, int $perPage = 25): LengthAwarePaginator
    {
        // Validar que el vendedor exista
        $this->getSellerById($sellerId);

        return $this->repository->paginatePortfolio($sellerId, $perPage);
    }

    /**
     * @inheritDoc
     */
    public function assignTenantToSeller(
        string $tenantId,
        ?int $newSellerId,
        ?string $reason = null,
        ?int $assignedBy = null,
        ?string $assignedByName = null
    ): SaasSellerAssignment {
        $centralConn = $this->centralConnection();

        return DB::connection($centralConn)->transaction(function () use ($centralConn, $tenantId, $newSellerId, $reason, $assignedBy, $assignedByName) {
            $tenant = Tenant::find($tenantId);
            if (!$tenant) {
                throw new InvalidArgumentException("La empresa '{$tenantId}' no existe.");
            }

            if ($tenant->isMaster()) {
                throw new DomainException('No se puede asignar cartera comercial al Tenant Maestro.');
            }

            $newSeller = null;
            if ($newSellerId !== null) {
                $newSeller = SaasSeller::find($newSellerId);
                if (!$newSeller) {
                    throw new InvalidArgumentException("El vendedor #{$newSellerId} no existe.");
                }
            }

            $previousSellerId = $tenant->seller_id ? (int) $tenant->seller_id : null;

            $tenant->seller_id = $newSeller?->id;
            $tenant->save();

            // Sincronizar también en saas_subscriptions para mantener consistencia con vistas existentes
            $centralSchema = Schema::connection($centralConn);
            if ($centralSchema->hasTable('saas_subscriptions')) {
                $updatePayload = [
                    'seller_name' => $newSeller?->name,
                ];
                if ($centralSchema->hasColumn('saas_subscriptions', 'seller_id')) {
                    $updatePayload['seller_id'] = $newSeller?->id;
                }
                SaasSubscription::where('tenant_id', $tenant->id)->update($updatePayload);
            }

            $assignment = $this->repository->createAssignment([
                'tenant_id' => (string) $tenant->id,
                'previous_seller_id' => $previousSellerId,
                'new_seller_id' => $newSeller?->id,
                'reason' => $reason,
                'assigned_by' => $assignedBy,
                'assigned_by_name' => $assignedByName,
                'assigned_at' => now(),
            ]);

            return $assignment->load([
                'tenant:id,company_name,vertical',
                'previousSeller:id,code,name',
                'newSeller:id,code,name',
            ]);
        });
    }

    /**
     * @inheritDoc
     */
    public function getAssignmentHistory(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        return $this->repository->paginateAssignments($filters, $perPage);
    }
}
