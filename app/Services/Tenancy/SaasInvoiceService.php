<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Contracts\Repositories\SaasInvoiceRepositoryInterface;
use App\Contracts\Tenancy\SaasInvoiceServiceInterface;
use App\Contracts\Tenancy\SaasSubscriptionServiceInterface;
use App\Enums\SaasBillingCycleEnum;
use App\Enums\SaasCommissionTypeEnum;
use App\Enums\SaasInvoiceStatusEnum;
use App\Enums\SaasSubscriptionStatusEnum;
use App\Models\SaasInvoice;
use App\Models\SaasPlan;
use App\Models\SaasSeller;
use App\Models\SaasSubscription;
use App\Models\SaasSubscriptionPayment;
use App\Models\Tenant;
use Carbon\Carbon;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SaasInvoiceService implements SaasInvoiceServiceInterface
{
    public function __construct(
        protected SaasInvoiceRepositoryInterface $repository,
        protected SaasSubscriptionServiceInterface $subscriptionService,
        protected ?SaasSettingsService $settingsService = null
    ) {
        $this->settingsService ??= app(SaasSettingsService::class);
    }

    /**
     * Resuelve el nombre de la conexión central de Tenancy.
     */
    protected function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }

    /**
     * @inheritDoc
     */
    public function getPaginatedInvoices(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        return $this->repository->paginate($filters, max(1, min($perPage, 100)));
    }

    /**
     * @inheritDoc
     */
    public function getInvoiceById(int $id): SaasInvoice
    {
        $invoice = $this->repository->findById($id);
        if (!$invoice) {
            throw new InvalidArgumentException("No se encontró la factura #{$id}.");
        }

        return $invoice;
    }

    /**
     * @inheritDoc
     */
    public function createInvoice(array $data, ?int $userId = null): SaasInvoice
    {
        return DB::connection($this->centralConnection())->transaction(function () use ($data, $userId): SaasInvoice {
            $subscription = null;
            if (!empty($data['saas_subscription_id'])) {
                $subscription = SaasSubscription::with('plan')->find((int) $data['saas_subscription_id']);
            }

            $tenantId = (string) ($data['tenant_id'] ?? $subscription?->tenant_id ?? '');
            if ($tenantId === '') {
                throw new InvalidArgumentException('Debe especificar el tenant o suscripción para emitir la factura.');
            }

            $tenant = Tenant::find($tenantId);
            if ($tenant && $tenant->isMaster()) {
                throw new DomainException('No se pueden emitir facturas de licencia para el Tenant Maestro.');
            }

            if (!$subscription && $tenant) {
                $subscription = SaasSubscription::with('plan')
                    ->where('tenant_id', $tenantId)
                    ->first();
            }

            $subtotalUsd = round(max(0.0, (float) ($data['subtotal_usd'] ?? 0)), 2);
            $discountUsd = round(max(0.0, (float) ($data['discount_usd'] ?? 0)), 2);
            if ($discountUsd > $subtotalUsd) {
                $discountUsd = $subtotalUsd;
            }
            $totalUsd = round(max(0.0, $subtotalUsd - $discountUsd), 2);

            $dueDate = !empty($data['due_date'])
                ? Carbon::parse((string) $data['due_date'])->startOfDay()
                : Carbon::today()->addDays($this->settingsService->defaultGraceDays())->startOfDay();

            // Snapshot de vendedor al momento de emisión
            $sellerId = array_key_exists('seller_id', $data) && $data['seller_id'] !== null
                ? (int) $data['seller_id']
                : ($subscription?->seller_id ?? $tenant?->seller_id);
            $sellerName = $data['seller_name'] ?? null;
            if ($sellerId !== null && empty($sellerName)) {
                $sellerName = SaasSeller::where('id', $sellerId)->value('name') ?? $subscription?->seller_name;
            }

            $initialStatus = $dueDate->lt(Carbon::today())
                ? ($totalUsd <= 0.009 ? SaasInvoiceStatusEnum::PAID->value : SaasInvoiceStatusEnum::OVERDUE->value)
                : ($totalUsd <= 0.009 ? SaasInvoiceStatusEnum::PAID->value : SaasInvoiceStatusEnum::PENDING->value);

            $invoice = $this->repository->create([
                'invoice_number' => $data['invoice_number'] ?? $this->generateUniqueInvoiceNumber(),
                'tenant_id' => $tenantId,
                'saas_subscription_id' => $subscription?->id,
                'seller_id' => $sellerId,
                'seller_name' => $sellerName,
                'period_start' => !empty($data['period_start']) ? Carbon::parse((string) $data['period_start'])->format('Y-m-d') : null,
                'period_end' => !empty($data['period_end']) ? Carbon::parse((string) $data['period_end'])->format('Y-m-d') : null,
                'due_date' => $dueDate->format('Y-m-d'),
                'subtotal_usd' => $subtotalUsd,
                'discount_usd' => $discountUsd,
                'total_usd' => $totalUsd,
                'paid_usd' => 0.00,
                'balance_usd' => $totalUsd,
                'status' => $initialStatus,
                'notes' => $data['notes'] ?? null,
                'issued_by' => $userId,
            ]);

            return $this->getInvoiceById((int) $invoice->id);
        });
    }

    /**
     * @inheritDoc
     */
    public function createInvoiceFromSubscription(string|int $subscriptionOrTenant, array $overrides = [], ?int $userId = null): SaasInvoice
    {
        $subscription = null;
        if (is_numeric($subscriptionOrTenant)) {
            $subscription = SaasSubscription::with('plan')->find((int) $subscriptionOrTenant);
        }

        if (!$subscription) {
            $tenant = Tenant::find((string) $subscriptionOrTenant);
            if ($tenant && $tenant->isMaster()) {
                throw new DomainException('No se pueden emitir facturas de licencia para el Tenant Maestro.');
            }

            if ($tenant) {
                $subscription = $this->subscriptionService->syncTenantSubscription($tenant);
                $subscription->loadMissing('plan');
            } else {
                $subscription = SaasSubscription::with('plan')
                    ->where('tenant_id', (string) $subscriptionOrTenant)
                    ->first();
            }
        }

        if (!$subscription) {
            throw new InvalidArgumentException('No se encontró la suscripción o tenant especificado.');
        }

        if ($subscription->isMasterTenant()) {
            throw new DomainException('No se pueden emitir facturas de licencia para el Tenant Maestro.');
        }

        $cycle = SaasBillingCycleEnum::tryFrom((string) $subscription->billing_cycle) ?? SaasBillingCycleEnum::MONTHLY;
        $months = max(1, $cycle->monthsCount());

        $periodStart = !empty($overrides['period_start'])
            ? Carbon::parse((string) $overrides['period_start'])->startOfDay()
            : ($subscription->current_period_ends_at
                ? Carbon::parse($subscription->current_period_ends_at)->startOfDay()
                : Carbon::today());

        $periodEnd = !empty($overrides['period_end'])
            ? Carbon::parse((string) $overrides['period_end'])->startOfDay()
            : ($cycle->isRecurring() ? (clone $periodStart)->addMonthsNoOverflow($months) : clone $periodStart);

        $dueDate = !empty($overrides['due_date'])
            ? Carbon::parse((string) $overrides['due_date'])->startOfDay()
            : clone $periodEnd;

        $planListPrice = (float) ($subscription->plan?->price_usd
            ?? SaasPlan::where('code', strtolower((string) $subscription->plan_code))->value('price_usd')
            ?? $subscription->price_agreed_usd);
        $agreedPrice = (float) ($subscription->price_agreed_usd > 0 ? $subscription->price_agreed_usd : $planListPrice);

        $subtotalUsd = array_key_exists('subtotal_usd', $overrides)
            ? (float) $overrides['subtotal_usd']
            : max($planListPrice, $agreedPrice);
        $discountUsd = array_key_exists('discount_usd', $overrides)
            ? (float) $overrides['discount_usd']
            : max(0.0, round($subtotalUsd - $agreedPrice, 2));

        $pStart = $periodStart->format('Y-m-d');
        $pEnd = $periodEnd->format('Y-m-d');

        return DB::connection($this->centralConnection())->transaction(function () use (
            $subscription,
            $periodStart,
            $periodEnd,
            $pStart,
            $pEnd,
            $dueDate,
            $subtotalUsd,
            $discountUsd,
            $overrides,
            $userId
        ): SaasInvoice {
            // Bloquear emisión duplicada de facturas abiertas para el mismo tenant y periodo solapado
            $overlappingInvoice = SaasInvoice::query()
                ->where('tenant_id', $subscription->tenant_id)
                ->whereIn('status', [
                    SaasInvoiceStatusEnum::PENDING->value,
                    SaasInvoiceStatusEnum::PARTIAL->value,
                    SaasInvoiceStatusEnum::OVERDUE->value,
                ])
                ->whereNotNull('period_start')
                ->whereNotNull('period_end')
                ->whereDate('period_start', '<=', $pEnd)
                ->whereDate('period_end', '>=', $pStart)
                ->lockForUpdate()
                ->first();

            if ($overlappingInvoice) {
                $existingStart = $overlappingInvoice->period_start?->format('d/m/Y') ?? '—';
                $existingEnd = $overlappingInvoice->period_end?->format('d/m/Y') ?? '—';
                throw new DomainException(
                    "Ya existe una factura abierta ({$overlappingInvoice->invoice_number}) para este cliente con periodo solapado ({$existingStart} - {$existingEnd})."
                );
            }

            return $this->createInvoice([
                'tenant_id' => $subscription->tenant_id,
                'saas_subscription_id' => $subscription->id,
                'seller_id' => $overrides['seller_id'] ?? $subscription->seller_id,
                'seller_name' => $overrides['seller_name'] ?? $subscription->seller_name,
                'period_start' => $pStart,
                'period_end' => $pEnd,
                'due_date' => $dueDate->format('Y-m-d'),
                'subtotal_usd' => $subtotalUsd,
                'discount_usd' => $discountUsd,
                'notes' => $overrides['notes'] ?? "Cargo de licencia {$subscription->plan_code} ({$periodStart->format('d/m/Y')} - {$periodEnd->format('d/m/Y')})",
            ], $userId);
        });
    }

    /**
     * @inheritDoc
     */
    public function voidInvoice(int $invoiceId, ?string $reason = null, ?int $userId = null): SaasInvoice
    {
        return DB::connection($this->centralConnection())->transaction(function () use ($invoiceId, $reason, $userId): SaasInvoice {
            $invoice = $this->getInvoiceById($invoiceId);

            if ($invoice->isVoided()) {
                return $invoice;
            }

            $approvedPaid = (float) SaasSubscriptionPayment::query()
                ->where('saas_invoice_id', $invoice->id)
                ->where('status', 'approved')
                ->sum('amount_usd');

            if ($approvedPaid > 0.009) {
                throw new DomainException('No se puede anular una factura que ya tiene pagos aprobados. Rechace o revierta los pagos primero.');
            }

            return $this->repository->update($invoice, [
                'status' => SaasInvoiceStatusEnum::VOIDED->value,
                'balance_usd' => 0.00,
                'void_reason' => $reason ?: 'Anulada por administración',
                'voided_at' => now(),
                'voided_by' => $userId,
            ]);
        });
    }

    /**
     * @inheritDoc
     */
    public function markAsReferencePaid(int $invoiceId, ?string $reason = null, ?int $userId = null): SaasInvoice
    {
        return DB::connection($this->centralConnection())->transaction(function () use ($invoiceId, $reason, $userId): SaasInvoice {
            $invoice = $this->getInvoiceById($invoiceId);

            if ($invoice->isVoided()) {
                throw new DomainException('No se puede marcar como pagada una factura anulada.');
            }

            if ($invoice->isReferencePaid()) {
                return $invoice;
            }

            if ($invoice->isPaid()) {
                throw new DomainException('La factura ya se encuentra pagada.');
            }

            $approvedPaid = (float) SaasSubscriptionPayment::query()
                ->where('saas_invoice_id', $invoice->id)
                ->where('status', 'approved')
                ->sum('amount_usd');

            if ($approvedPaid > 0.009) {
                throw new DomainException('No se puede marcar como pagada por referencia una factura que ya tiene pagos aprobados.');
            }

            // No crear SaasSubscriptionPayment ni alterar la suscripción: cero impacto en montos, caja o comisiones.
            return $this->repository->update($invoice, [
                'status' => SaasInvoiceStatusEnum::PAID->value,
                'paid_usd' => 0.00,
                'balance_usd' => 0.00,
                'is_reference_paid' => true,
                'reference_paid_at' => now(),
                'reference_paid_by' => $userId,
                'reference_paid_reason' => $reason ?: 'Marcada como pagada por referencia',
            ]);
        });
    }

    /**
     * @inheritDoc
     */
    public function recalculateInvoice(int $invoiceId): SaasInvoice
    {
        return DB::connection($this->centralConnection())->transaction(function () use ($invoiceId): SaasInvoice {
            $invoice = $this->getInvoiceById($invoiceId);

            if ($invoice->isVoided() || $invoice->isReferencePaid()) {
                return $invoice;
            }

            $approvedPaid = round((float) SaasSubscriptionPayment::query()
                ->where('saas_invoice_id', $invoice->id)
                ->where('status', 'approved')
                ->sum('amount_usd'), 2);

            $totalUsd = round(max(0.0, (float) $invoice->total_usd), 2);
            $balanceUsd = round(max(0.0, $totalUsd - $approvedPaid), 2);
            $status = $invoice->resolveStatus($approvedPaid, $totalUsd)->value;

            return $this->repository->update($invoice, [
                'paid_usd' => $approvedPaid,
                'balance_usd' => $balanceUsd,
                'status' => $status,
            ]);
        });
    }

    /**
     * @inheritDoc
     */
    public function fixInvoiceDueDates(): array
    {
        $centralConn = $this->centralConnection();
        $schema = Schema::connection($centralConn);
        if (!$schema->hasTable('saas_invoices')) {
            return [
                'updated_due_dates' => 0,
                'restored_to_pending' => 0,
                'marked_overdue' => 0,
            ];
        }

        $today = Carbon::today()->format('Y-m-d');
        $hasRefCol = $schema->hasColumn('saas_invoices', 'is_reference_paid');

        $result = DB::connection($centralConn)->transaction(function () use ($today, $hasRefCol): array {
            $updatedCount = 0;

            // 1. Re-alinear en cascada las facturas no anuladas de cada tenant desde starts_at real de su suscripción
            $subscriptions = SaasSubscription::query()
                ->select(['id', 'tenant_id', 'billing_cycle', 'starts_at'])
                ->whereNotNull('tenant_id')
                ->whereNotNull('starts_at')
                ->get();

            foreach ($subscriptions as $subscription) {
                $cycle = SaasBillingCycleEnum::tryFrom((string) $subscription->billing_cycle) ?? SaasBillingCycleEnum::MONTHLY;
                if (!$cycle->isRecurring()) {
                    continue;
                }
                $months = max(1, $cycle->monthsCount());

                $invoices = SaasInvoice::query()
                    ->where('tenant_id', (string) $subscription->tenant_id)
                    ->where('status', '!=', SaasInvoiceStatusEnum::VOIDED->value)
                    ->whereNotNull('period_start')
                    ->whereNotNull('period_end')
                    ->orderBy('period_start', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                if ($invoices->isEmpty()) {
                    continue;
                }

                $cursor = Carbon::parse($subscription->starts_at)->startOfDay();

                foreach ($invoices as $invoice) {
                    $isPaidOrRef = (string) $invoice->status === SaasInvoiceStatusEnum::PAID->value
                        || ($hasRefCol && (bool) $invoice->is_reference_paid)
                        || (float) $invoice->paid_usd > 0.009;

                    $expectedStart = (clone $cursor)->format('Y-m-d');
                    $expectedEndDate = (clone $cursor)->addMonthsNoOverflow($months);
                    $expectedEnd = $expectedEndDate->format('Y-m-d');

                    if ($isPaidOrRef) {
                        // Respetar facturas ya pagadas/referenciales y continuar desde su cierre si existe
                        $currentEnd = $invoice->period_end ? Carbon::parse($invoice->period_end)->startOfDay() : $expectedEndDate;
                        $cursor = $currentEnd;
                        continue;
                    }

                    $needsUpdate = ($invoice->period_start?->format('Y-m-d') !== $expectedStart)
                        || ($invoice->period_end?->format('Y-m-d') !== $expectedEnd)
                        || ($invoice->due_date?->format('Y-m-d') !== $expectedEnd);

                    if ($needsUpdate) {
                        $invoice->update([
                            'period_start' => $expectedStart,
                            'period_end' => $expectedEnd,
                            'due_date' => $expectedEnd,
                        ]);
                        $updatedCount++;
                    }

                    $cursor = $expectedEndDate;
                }
            }

            // 2. Asegurar due_date = period_end en cualquier factura manual o sin starts_at
            $fallbackUpdated = SaasInvoice::query()
                ->where('status', '!=', SaasInvoiceStatusEnum::VOIDED->value)
                ->whereNotNull('period_start')
                ->whereNotNull('period_end')
                ->whereColumn('due_date', 'period_start')
                ->update([
                    'due_date' => DB::raw('period_end'),
                    'updated_at' => now(),
                ]);

            $updatedCount += (int) $fallbackUpdated;

            // 3. Devolver a pending las facturas sin pagos y no referenciales cuyo vencimiento es hoy o futuro
            $restoreQuery = SaasInvoice::query()
                ->where('status', SaasInvoiceStatusEnum::OVERDUE->value)
                ->where('paid_usd', '<=', 0.009)
                ->whereNotNull('due_date')
                ->whereDate('due_date', '>=', $today);

            if ($hasRefCol) {
                $restoreQuery->where(static function ($q): void {
                    $q->where('is_reference_paid', false)->orWhereNull('is_reference_paid');
                });
            }

            $restoredToPending = $restoreQuery->update([
                'status' => SaasInvoiceStatusEnum::PENDING->value,
                'updated_at' => now(),
            ]);

            return [
                'updated_due_dates' => $updatedCount,
                'restored_to_pending' => (int) $restoredToPending,
            ];
        });

        $overdueResult = $this->markOverdueInvoices();

        return [
            'updated_due_dates' => $result['updated_due_dates'],
            'restored_to_pending' => $result['restored_to_pending'],
            'marked_overdue' => (int) ($overdueResult['marked_overdue'] ?? 0),
        ];
    }

    /**
     * @inheritDoc
     */
    public function markOverdueInvoices(?Carbon $referenceDate = null): array
    {
        $today = ($referenceDate ? clone $referenceDate : Carbon::today())->startOfDay();
        $centralSchema = Schema::connection($this->centralConnection());

        if (!$centralSchema->hasTable('saas_invoices')) {
            return [
                'marked_overdue' => 0,
                'reference_date' => $today->format('Y-m-d'),
            ];
        }

        $query = SaasInvoice::query()
            ->where('status', SaasInvoiceStatusEnum::PENDING->value)
            ->where('balance_usd', '>', 0)
            ->where('paid_usd', '<=', 0.009)
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', $today->format('Y-m-d'));

        // Blindaje defensivo: excluir cualquier factura hipotética ligada a un Tenant Maestro
        if ($centralSchema->hasTable('tenants') && $centralSchema->hasColumn('tenants', 'is_master')) {
            $masterIds = Tenant::where('is_master', true)->pluck('id')->all();
            if (!empty($masterIds)) {
                $query->whereNotIn('tenant_id', $masterIds);
            }
        }

        $marked = $query->update([
            'status' => SaasInvoiceStatusEnum::OVERDUE->value,
            'updated_at' => now(),
        ]);

        return [
            'marked_overdue' => (int) $marked,
            'reference_date' => $today->format('Y-m-d'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function generateRecurringInvoices(?Carbon $referenceDate = null, int $daysAhead = 5, bool $dryRun = false): array
    {
        $today = ($referenceDate ? clone $referenceDate : Carbon::today())->startOfDay();
        $safeDaysAhead = max(0, $daysAhead);
        $cutoffDate = (clone $today)->addDays($safeDaysAhead)->startOfDay();

        $summary = [
            'evaluated_subscriptions' => 0,
            'generated_invoices' => 0,
            'skipped_subscriptions' => 0,
            'reference_date' => $today->format('Y-m-d'),
            'cutoff_date' => $cutoffDate->format('Y-m-d'),
            'dry_run' => $dryRun,
        ];

        $centralSchema = Schema::connection($this->centralConnection());
        if (!$centralSchema->hasTable('saas_invoices') || !$centralSchema->hasTable('saas_subscriptions')) {
            return $summary;
        }

        // Excluir tenants maestros y bases no comerciales
        $nonCommercialIds = array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): string => strtolower(trim((string) $id)),
            array_merge(['tovaerp_master', 'master', 'central'], (array) config('saas.non_commercial_tenants', []))
        ))));

        $masterTenantIds = [];
        $activeTenantIds = null;
        if ($centralSchema->hasTable('tenants')) {
            $hasMasterCol = $centralSchema->hasColumn('tenants', 'is_master');
            $hasDemoCol = $centralSchema->hasColumn('tenants', 'is_demo');
            if ($hasMasterCol) {
                $masterTenantIds = Tenant::withTrashed()
                    ->where('is_master', true)
                    ->pluck('id')
                    ->map(static fn ($id): string => strtolower((string) $id))
                    ->all();
            }
            if ($hasDemoCol) {
                $demoTenantIds = Tenant::withTrashed()
                    ->where('is_demo', true)
                    ->pluck('id')
                    ->map(static fn ($id): string => strtolower((string) $id))
                    ->all();
                $nonCommercialIds = array_values(array_unique(array_merge($nonCommercialIds, $demoTenantIds)));
            }

            $activeTenantsQuery = Tenant::query()->select(['id']);
            if ($hasDemoCol) {
                $activeTenantsQuery->where(static function ($q): void {
                    $q->where('is_demo', false)->orWhereNull('is_demo');
                });
            }
            $activeTenantIds = $activeTenantsQuery
                ->pluck('id')
                ->map(static fn ($id): string => (string) $id)
                ->all();
        }

        $excludedIds = array_values(array_unique(array_merge($nonCommercialIds, $masterTenantIds)));

        $subscriptions = SaasSubscription::query()
            ->select([
                'id',
                'tenant_id',
                'saas_plan_id',
                'plan_code',
                'billing_cycle',
                'status',
                'price_agreed_usd',
                'starts_at',
                'trial_ends_at',
                'current_period_ends_at',
                'seller_id',
                'seller_name',
            ])
            ->with(['plan:id,code,price_usd,billing_cycle'])
            ->whereNotNull('tenant_id')
            ->where('tenant_id', '!=', '')
            ->where('status', '!=', SaasSubscriptionStatusEnum::CANCELLED->value)
            ->get();

        // Precargar la última fecha period_end facturada (no anulada) por tenant en una sola consulta
        $latestPeriodEndByTenant = SaasInvoice::query()
            ->selectRaw('tenant_id, MAX(period_end) as max_period_end')
            ->where('status', '!=', SaasInvoiceStatusEnum::VOIDED->value)
            ->whereNotNull('period_end')
            ->groupBy('tenant_id')
            ->pluck('max_period_end', 'tenant_id')
            ->all();

        foreach ($subscriptions as $subscription) {
            $tenantId = (string) $subscription->tenant_id;
            if (in_array(strtolower($tenantId), $excludedIds, true)) {
                $summary['skipped_subscriptions']++;
                continue;
            }

            // Excluir suscripciones de tenants eliminados con SoftDeletes
            if ($activeTenantIds !== null && !in_array($tenantId, $activeTenantIds, true)) {
                $summary['skipped_subscriptions']++;
                continue;
            }

            $cycle = SaasBillingCycleEnum::tryFrom((string) $subscription->billing_cycle) ?? SaasBillingCycleEnum::MONTHLY;
            if (!$cycle->isRecurring()) {
                $summary['skipped_subscriptions']++;
                continue;
            }

            $planListPrice = (float) ($subscription->plan?->price_usd ?? 0.0);
            $agreedPrice = (float) ($subscription->price_agreed_usd > 0 ? $subscription->price_agreed_usd : $planListPrice);
            if ($agreedPrice <= 0.009) {
                $summary['skipped_subscriptions']++;
                continue;
            }

            // Resolver fecha de inicio del próximo periodo a facturar:
            // 1. Último period_end facturado (no anulado) para continuar el ciclo sin duplicar.
            // 2. Si nunca ha tenido factura, arrancar desde starts_at (fecha de inicio real).
            // 3. Respaldo: current_period_ends_at o trial_ends_at si starts_at no está definido.
            $latestInvoicedEnd = $latestPeriodEndByTenant[$tenantId] ?? null;
            $baseDate = null;
            if (!empty($latestInvoicedEnd)) {
                $baseDate = Carbon::parse((string) $latestInvoicedEnd)->startOfDay();
            } elseif ($subscription->starts_at) {
                $baseDate = Carbon::parse($subscription->starts_at)->startOfDay();
            } elseif ($subscription->current_period_ends_at) {
                $baseDate = Carbon::parse($subscription->current_period_ends_at)->startOfDay();
            } elseif ((string) $subscription->status === SaasSubscriptionStatusEnum::TRIAL->value && $subscription->trial_ends_at) {
                $baseDate = Carbon::parse($subscription->trial_ends_at)->startOfDay();
            }

            if (!$baseDate) {
                $summary['skipped_subscriptions']++;
                continue;
            }

            $summary['evaluated_subscriptions']++;

            $months = max(1, $cycle->monthsCount());
            $subtotalUsd = round(max($planListPrice, $agreedPrice), 2);
            $discountUsd = round(max(0.0, $subtotalUsd - $agreedPrice), 2);

            $cursorStart = clone $baseDate;
            $maxCyclesPerRun = 24;
            $cyclesProcessed = 0;

            // Generar una factura por cada periodo vencido o dentro de la ventana de anticipación
            while ($cursorStart->lte($cutoffDate) && $cyclesProcessed < $maxCyclesPerRun) {
                $cursorEnd = (clone $cursorStart)->addMonthsNoOverflow($months);
                $pStart = $cursorStart->format('Y-m-d');
                $pEnd = $cursorEnd->format('Y-m-d');

                if ($dryRun) {
                    $alreadyExists = SaasInvoice::query()
                        ->where('tenant_id', $tenantId)
                        ->where('status', '!=', SaasInvoiceStatusEnum::VOIDED->value)
                        ->whereNotNull('period_start')
                        ->whereNotNull('period_end')
                        ->whereDate('period_start', '<', $pEnd)
                        ->whereDate('period_end', '>', $pStart)
                        ->exists();

                    if (!$alreadyExists) {
                        $summary['generated_invoices']++;
                    }
                } else {
                    $created = DB::connection($this->centralConnection())->transaction(function () use (
                        $subscription,
                        $tenantId,
                        $cursorStart,
                        $cursorEnd,
                        $pStart,
                        $pEnd,
                        $subtotalUsd,
                        $discountUsd
                    ): bool {
                        $existing = SaasInvoice::query()
                            ->where('tenant_id', $tenantId)
                            ->where('status', '!=', SaasInvoiceStatusEnum::VOIDED->value)
                            ->whereNotNull('period_start')
                            ->whereNotNull('period_end')
                            ->whereDate('period_start', '<', $pEnd)
                            ->whereDate('period_end', '>', $pStart)
                            ->lockForUpdate()
                            ->first();

                        if ($existing) {
                            return false;
                        }

                        $this->createInvoice([
                            'tenant_id' => $tenantId,
                            'saas_subscription_id' => $subscription->id,
                            'seller_id' => $subscription->seller_id,
                            'seller_name' => $subscription->seller_name,
                            'period_start' => $pStart,
                            'period_end' => $pEnd,
                            'due_date' => $pEnd,
                            'subtotal_usd' => $subtotalUsd,
                            'discount_usd' => $discountUsd,
                            'notes' => "Cargo automático de licencia {$subscription->plan_code} ({$cursorStart->format('d/m/Y')} - {$cursorEnd->format('d/m/Y')})",
                        ], null);

                        return true;
                    });

                    if ($created) {
                        $summary['generated_invoices']++;
                    }
                }

                $cursorStart = $cursorEnd;
                $cyclesProcessed++;
            }
        }

        return $summary;
    }

    /**
     * @inheritDoc
     */
    public function registerInvoicePayment(
        int $invoiceId,
        array $data,
        ?UploadedFile $proofFile = null,
        ?int $userId = null
    ): SaasSubscriptionPayment {
        $autoApprove = (bool) ($data['auto_approve'] ?? true);

        $payment = DB::connection($this->centralConnection())->transaction(function () use ($invoiceId, $data, $proofFile, $userId, $autoApprove): SaasSubscriptionPayment {
            $invoice = $this->getInvoiceById($invoiceId);

            if ($invoice->isVoided()) {
                throw new DomainException('No se pueden registrar pagos sobre una factura anulada.');
            }

            if ($invoice->isReferencePaid()) {
                throw new DomainException('No se pueden registrar pagos sobre una factura marcada como pagada por referencia.');
            }

            $amountUsd = round((float) ($data['amount_usd'] ?? 0), 2);
            if ($amountUsd <= 0) {
                throw new InvalidArgumentException('El monto del pago en USD debe ser mayor a cero.');
            }

            $currentPaid = round((float) SaasSubscriptionPayment::query()
                ->where('saas_invoice_id', $invoice->id)
                ->where('status', 'approved')
                ->sum('amount_usd'), 2);
            $currentBalance = round(max(0.0, (float) $invoice->total_usd - $currentPaid), 2);

            if ($currentBalance <= 0.009) {
                throw new DomainException('La factura ya se encuentra pagada en su totalidad.');
            }

            if ($autoApprove && $amountUsd > ($currentBalance + 0.009)) {
                throw new DomainException(
                    'El monto del pago (' . number_format($amountUsd, 2) . ' USD) excede el saldo pendiente (' . number_format($currentBalance, 2) . ' USD).'
                );
            }

            $subscription = $invoice->subscription;
            if (!$subscription && $invoice->tenant_id) {
                $tenant = Tenant::find($invoice->tenant_id);
                if ($tenant) {
                    $subscription = $this->subscriptionService->syncTenantSubscription($tenant);
                    $invoice->update(['saas_subscription_id' => $subscription->id]);
                }
            }

            if (!$subscription) {
                throw new InvalidArgumentException('La factura no tiene una suscripción vinculada para imputar el pago.');
            }

            $proofPath = $data['proof_path'] ?? null;
            if ($proofFile !== null) {
                $proofPath = $proofFile->store('saas/payment-proofs', 'public');
            }

            $exchangeRate = (float) ($data['exchange_rate'] ?? 1.0);
            if ($exchangeRate <= 0) {
                $exchangeRate = 1.0;
            }
            $amountPaidCurrency = isset($data['amount_paid_currency'])
                ? (float) $data['amount_paid_currency']
                : round($amountUsd * $exchangeRate, 2);

            $receiptNumber = 'SAAS-' . now()->format('Ymd') . '-' . strtoupper(Str::random(5));

            $paymentPayload = [
                'saas_subscription_id' => $subscription->id,
                'saas_invoice_id' => $invoice->id,
                'tenant_id' => $invoice->tenant_id,
                'plan_code' => $data['plan_code'] ?? $subscription->plan_code,
                'receipt_number' => $receiptNumber,
                'amount_usd' => $amountUsd,
                'exchange_rate' => $exchangeRate,
                'amount_paid_currency' => $amountPaidCurrency,
                'currency' => strtoupper((string) ($data['currency'] ?? 'USD')),
                'payment_method' => (string) ($data['payment_method'] ?? 'transfer'),
                'reference_number' => $data['reference_number'] ?? null,
                'proof_path' => $proofPath,
                'status' => $autoApprove ? 'approved' : 'pending',
                'period_starts_at' => $invoice->period_start?->format('Y-m-d'),
                'period_ends_at' => $invoice->period_end?->format('Y-m-d'),
                'paid_at' => !empty($data['paid_at']) ? Carbon::parse((string) $data['paid_at']) : now(),
                'reported_by' => $data['reported_by'] ?? ($autoApprove ? 'Administrador Central' : $subscription->company_name),
                'approved_by' => $autoApprove ? $userId : null,
                'notes' => $data['notes'] ?? null,
            ];

            if (Schema::connection($this->centralConnection())->hasColumn('saas_subscription_payments', 'payment_cycle_type')) {
                $paymentPayload['payment_cycle_type'] = $this->resolvePaymentCycleType($invoice);
            }

            $payment = $this->repository->createPayment($paymentPayload);

            $updatedInvoice = $this->recalculateInvoice((int) $invoice->id);

            $renewSubscription = (bool) ($data['renew_subscription'] ?? true);
            if ($autoApprove && $renewSubscription && $updatedInvoice->isPaid() && $updatedInvoice->period_end) {
                $this->applyPaidInvoicePeriodToSubscription($subscription, $updatedInvoice);
            }

            return $payment->fresh(['subscription:id,tenant_id,company_name,license_key', 'invoice:id,invoice_number,total_usd,paid_usd,balance_usd,status']);
        });

        if ($autoApprove) {
            app(SaasAccountingBridgeService::class)->syncPaymentIncome($payment, $userId);
            $this->subscriptionService->sendPaymentProcessedEmail($payment);
        }

        return $payment;
    }

    /**
     * @inheritDoc
     */
    public function resolvePaymentCycleType(SaasInvoice $invoice): string
    {
        $tenantId = (string) ($invoice->tenant_id ?? '');
        if ($tenantId === '') {
            return 'recurring';
        }

        // 1. Verificar si existe una factura previa pagada (real o por referencia)
        $hasPreviousPaidInvoice = SaasInvoice::query()
            ->where('tenant_id', $tenantId)
            ->where('id', '!=', $invoice->id)
            ->where('status', SaasInvoiceStatusEnum::PAID->value)
            ->where(static function ($q) use ($invoice): void {
                if ($invoice->period_start) {
                    $q->whereDate('period_start', '<', $invoice->period_start->format('Y-m-d'))
                        ->orWhere(static function ($sub) use ($invoice): void {
                            $sub->whereNull('period_start')->where('id', '<', $invoice->id);
                        });
                } else {
                    $q->where('id', '<', $invoice->id);
                }
            })
            ->exists();

        if ($hasPreviousPaidInvoice) {
            return 'recurring';
        }

        // 2. Verificar si existe algún pago aprobado previo perteneciente a otra factura o pago directo anterior
        $hasPreviousApprovedPayment = SaasSubscriptionPayment::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'approved')
            ->where(static function ($q) use ($invoice): void {
                $q->where(static function ($other) use ($invoice): void {
                    $other->whereNotNull('saas_invoice_id')
                        ->where('saas_invoice_id', '!=', $invoice->id);
                })->orWhere(static function ($direct) use ($invoice): void {
                    $direct->whereNull('saas_invoice_id');
                    if ($invoice->period_start) {
                        $direct->whereDate('period_starts_at', '<', $invoice->period_start->format('Y-m-d'));
                    }
                });
            })
            ->exists();

        return $hasPreviousApprovedPayment ? 'recurring' : 'first_month';
    }

    /**
     * @inheritDoc
     */
    public function getPaginatedPayments(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        return $this->repository->paginatePayments($filters, max(1, min($perPage, 100)));
    }

    /**
     * @inheritDoc
     */
    public function getPortfolioMetrics(array $filters = []): array
    {
        if (!Schema::connection($this->centralConnection())->hasTable('saas_invoices')) {
            return [
                'period_from' => null,
                'period_to' => null,
                'accounts_receivable_usd' => 0.0,
                'overdue_usd' => 0.0,
                'overdue_count' => 0,
                'open_invoices_count' => 0,
                'paid_invoices_count' => 0,
                'voided_invoices_count' => 0,
                'collected_in_period_usd' => 0.0,
                'pending_payments_count' => 0,
                'earned_commissions_usd' => 0.0,
                'estimated_commissions_usd' => 0.0,
                'by_seller' => [],
            ];
        }

        $today = Carbon::today();
        $from = !empty($filters['from'])
            ? Carbon::parse((string) $filters['from'])->startOfDay()
            : Carbon::today()->startOfMonth();
        $to = !empty($filters['to'])
            ? Carbon::parse((string) $filters['to'])->endOfDay()
            : Carbon::today()->endOfMonth();

        $rawSeller = $filters['seller_id'] ?? null;
        $filterUnassigned = $rawSeller === 'unassigned' || $rawSeller === 'null';
        $sellerFilterId = (!$filterUnassigned && is_numeric($rawSeller) && (int) $rawSeller > 0)
            ? (int) $rawSeller
            : null;

        $centralSchema = Schema::connection($this->centralConnection());
        $masterTenantIds = ($centralSchema->hasTable('tenants') && $centralSchema->hasColumn('tenants', 'is_master'))
            ? Tenant::withTrashed()->where('is_master', true)->pluck('id')->map(static fn ($id): string => (string) $id)->all()
            : [];

        $invoiceQuery = SaasInvoice::query()
            ->select(['id', 'tenant_id', 'seller_id', 'due_date', 'total_usd', 'paid_usd', 'balance_usd', 'status']);

        if (!empty($masterTenantIds)) {
            $invoiceQuery->where(static function ($q) use ($masterTenantIds): void {
                $q->whereNull('tenant_id')->orWhereNotIn('tenant_id', $masterTenantIds);
            });
        }

        if ($filterUnassigned) {
            $invoiceQuery->whereNull('seller_id');
        } elseif ($sellerFilterId !== null) {
            $invoiceQuery->where('seller_id', $sellerFilterId);
        }

        $invoices = $invoiceQuery->get();

        $arUsd = 0.0;
        $overdueUsd = 0.0;
        $overdueCount = 0;
        $openCount = 0;
        $paidCount = 0;
        $voidedCount = 0;

        foreach ($invoices as $inv) {
            $status = (string) $inv->status;
            $balance = (float) $inv->balance_usd;

            if ($status === SaasInvoiceStatusEnum::VOIDED->value) {
                $voidedCount++;
                continue;
            }

            if ($status === SaasInvoiceStatusEnum::PAID->value) {
                $paidCount++;
                continue;
            }

            if (in_array($status, [
                SaasInvoiceStatusEnum::PENDING->value,
                SaasInvoiceStatusEnum::PARTIAL->value,
                SaasInvoiceStatusEnum::OVERDUE->value,
            ], true)) {
                $openCount++;
                $arUsd += $balance;

                $isOverdue = $status === SaasInvoiceStatusEnum::OVERDUE->value
                    || ($inv->due_date && Carbon::parse($inv->due_date)->startOfDay()->lt($today));

                if ($isOverdue) {
                    $overdueCount++;
                    $overdueUsd += $balance;
                }
            }
        }

        // Pagos aprobados en el periodo para cobrado real y comisiones devengadas
        $hasCycleCol = $centralSchema->hasTable('saas_subscription_payments')
            && $centralSchema->hasColumn('saas_subscription_payments', 'payment_cycle_type');
        $paymentSelect = ['id', 'tenant_id', 'saas_subscription_id', 'saas_invoice_id', 'amount_usd', 'status', 'paid_at'];
        if ($hasCycleCol) {
            $paymentSelect[] = 'payment_cycle_type';
        }

        $paymentsQuery = SaasSubscriptionPayment::query()
            ->select($paymentSelect)
            ->with([
                'invoice:id,seller_id,seller_name,status',
                'subscription:id,seller_id,seller_name',
            ])
            ->where(static function ($q): void {
                $q->whereNull('saas_invoice_id')
                    ->orWhereHas('invoice', static fn ($iq) => $iq->where('status', '!=', SaasInvoiceStatusEnum::VOIDED->value));
            })
            ->whereBetween('paid_at', [$from, $to]);

        if (!empty($masterTenantIds)) {
            $paymentsQuery->where(static function ($q) use ($masterTenantIds): void {
                $q->whereNull('tenant_id')->orWhereNotIn('tenant_id', $masterTenantIds);
            });
        }

        if ($filterUnassigned) {
            $paymentsQuery->where(function ($q) {
                $q->whereHas('invoice', fn ($iq) => $iq->whereNull('seller_id'))
                    ->orWhere(function ($sq) {
                        $sq->whereNull('saas_invoice_id')
                            ->whereHas('subscription', fn ($subQ) => $subQ->whereNull('seller_id'));
                    });
            });
        } elseif ($sellerFilterId !== null) {
            $paymentsQuery->where(function ($q) use ($sellerFilterId) {
                $q->whereHas('invoice', fn ($iq) => $iq->where('seller_id', $sellerFilterId))
                    ->orWhere(function ($sq) use ($sellerFilterId) {
                        $sq->whereNull('saas_invoice_id')
                            ->whereHas('subscription', fn ($subQ) => $subQ->where('seller_id', $sellerFilterId));
                    });
            });
        }

        $periodPayments = $paymentsQuery->get();

        // Identificar el primer pago aprobado cronológicamente por tenant para clasificar first_month vs recurring
        $tenantIdsInPeriod = $periodPayments
            ->pluck('tenant_id')
            ->filter()
            ->map(static fn ($id): string => (string) $id)
            ->unique()
            ->values()
            ->all();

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

            if ($centralSchema->hasColumn('saas_invoices', 'is_reference_paid')) {
                $tenantsWithReferencePaidInvoice = SaasInvoice::query()
                    ->whereIn('tenant_id', $tenantIdsInPeriod)
                    ->where('is_reference_paid', true)
                    ->where('status', '!=', SaasInvoiceStatusEnum::VOIDED->value)
                    ->pluck('tenant_id')
                    ->map(static fn ($id): string => (string) $id)
                    ->flip()
                    ->all();
            }
        }

        $collectedInPeriod = 0.0;
        $pendingPaymentsCount = 0;
        $collectedBySeller = [];
        $firstMonthBySeller = [];
        $recurringBySeller = [];
        $newClientsBySeller = [];
        $pendingBySeller = [];

        foreach ($periodPayments as $payment) {
            $sellerId = $payment->invoice?->seller_id ?? $payment->subscription?->seller_id;
            $amount = (float) $payment->amount_usd;

            if ((string) $payment->status === 'approved') {
                $collectedInPeriod += $amount;
                if ($sellerId !== null) {
                    $sid = (int) $sellerId;
                    $collectedBySeller[$sid] = ($collectedBySeller[$sid] ?? 0.0) + $amount;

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
                        $firstMonthBySeller[$sid] = ($firstMonthBySeller[$sid] ?? 0.0) + $amount;
                        if (!empty($payment->tenant_id)) {
                            $newClientsBySeller[$sid][(string) $payment->tenant_id] = true;
                        }
                    } else {
                        $recurringBySeller[$sid] = ($recurringBySeller[$sid] ?? 0.0) + $amount;
                    }
                }
            } elseif ((string) $payment->status === 'pending') {
                $pendingPaymentsCount++;
                if ($sellerId !== null) {
                    $pendingBySeller[(int) $sellerId] = ($pendingBySeller[(int) $sellerId] ?? 0.0) + $amount;
                }
            }
        }

        $sellerIds = array_values(array_unique(array_merge(array_keys($collectedBySeller), array_keys($pendingBySeller))));
        $sellers = !empty($sellerIds)
            ? SaasSeller::query()
                ->select(['id', 'code', 'name', 'commission_type', 'commission_value', 'compensation_rules'])
                ->whereIn('id', $sellerIds)
                ->get()
                ->keyBy('id')
            : collect();

        $activeCountsBySeller = [];
        if (!empty($sellerIds) && $centralSchema->hasTable('saas_subscriptions')) {
            $activeCountsBySeller = SaasSubscription::query()
                ->selectRaw('seller_id, COUNT(*) as aggregate_count')
                ->whereIn('seller_id', $sellerIds)
                ->whereIn('status', [
                    SaasSubscriptionStatusEnum::ACTIVE->value,
                    SaasSubscriptionStatusEnum::TRIAL->value,
                    SaasSubscriptionStatusEnum::GRACE->value,
                ])
                ->when(!empty($masterTenantIds), static function ($q) use ($masterTenantIds): void {
                    $q->where(static function ($sq) use ($masterTenantIds): void {
                        $sq->whereNull('tenant_id')->orWhereNotIn('tenant_id', $masterTenantIds);
                    });
                })
                ->groupBy('seller_id')
                ->pluck('aggregate_count', 'seller_id')
                ->map(static fn ($cnt): int => (int) $cnt)
                ->all();
        }

        $validatedRouteDaysBySeller = [];
        if (!empty($sellerIds) && $centralSchema->hasTable('saas_seller_route_logs')) {
            $validatedRouteDaysBySeller = \App\Models\SaasSellerRouteLog::query()
                ->selectRaw('seller_id, COUNT(*) as aggregate_count')
                ->whereIn('seller_id', $sellerIds)
                ->where('status', 'validated')
                ->whereBetween('route_date', [$from->toDateString(), $to->toDateString()])
                ->groupBy('seller_id')
                ->pluck('aggregate_count', 'seller_id')
                ->map(static fn ($cnt): int => (int) $cnt)
                ->all();
        }

        $settledMilestonesBySeller = [];
        if (!empty($sellerIds) && $centralSchema->hasTable('saas_seller_milestone_settlements')) {
            $settledMilestonesBySeller = \App\Models\SaasSellerMilestoneSettlement::query()
                ->select(['seller_id', 'milestone_number'])
                ->whereIn('seller_id', $sellerIds)
                ->get()
                ->groupBy('seller_id')
                ->map(static fn ($group): array => $group->pluck('milestone_number')->map(static fn ($n): int => (int) $n)->all())
                ->all();
        }

        $compService = app(SaasCommercialCompensationService::class);
        $earnedCommissions = 0.0;
        $estimatedCommissions = 0.0;
        $bySeller = [];

        foreach ($sellerIds as $sid) {
            $seller = $sellers->get($sid);
            if (!$seller) {
                continue;
            }

            $collected = round((float) ($collectedBySeller[$sid] ?? 0.0), 2);
            $firstMonth = round((float) ($firstMonthBySeller[$sid] ?? 0.0), 2);
            $recurring = round((float) ($recurringBySeller[$sid] ?? 0.0), 2);
            $pending = round((float) ($pendingBySeller[$sid] ?? 0.0), 2);
            $activeClientsForSeller = (int) ($activeCountsBySeller[$sid] ?? 0);
            $newClientsForSeller = count($newClientsBySeller[$sid] ?? []);
            $routeDaysForSeller = (int) ($validatedRouteDaysBySeller[$sid] ?? 0);
            $settledForSeller = (array) ($settledMilestonesBySeller[$sid] ?? []);

            // Cálculo real unificado con el Portal de Vendedores (SaasSellerService::getSellerCompensationSummary)
            $earnedEstimate = $compService->estimateForSeller($seller, [
                'active_clients_count' => $activeClientsForSeller,
                'new_clients_count' => $newClientsForSeller,
                'total_collected_usd' => $collected,
                'first_month_collected_usd' => $firstMonth,
                'recurring_collected_usd' => $recurring,
                'validated_route_days' => $routeDaysForSeller,
                'already_settled_milestones' => $settledForSeller,
            ]);
            $earned = (float) ($earnedEstimate['effective_total_usd'] ?? 0.0);

            $estimatedEstimate = $compService->estimateForSeller($seller, [
                'active_clients_count' => $activeClientsForSeller,
                'new_clients_count' => $newClientsForSeller,
                'total_collected_usd' => round($collected + $pending, 2),
                'first_month_collected_usd' => $firstMonth,
                'recurring_collected_usd' => round($recurring + $pending, 2),
                'validated_route_days' => $routeDaysForSeller,
                'already_settled_milestones' => $settledForSeller,
            ]);
            $estimated = (float) ($estimatedEstimate['effective_total_usd'] ?? 0.0);

            $earnedCommissions += $earned;
            $estimatedCommissions += $estimated;

            $effectiveValue = (float) $seller->commission_value;
            if ((string) $seller->commission_type === SaasCommissionTypeEnum::TIERED_PORTFOLIO->value) {
                $effectiveValue = (float) ($earnedEstimate['alliance_breakdown']['recurring_rate_percent'] ?? 0.0);
            }

            $bySeller[] = [
                'seller_id' => $seller->id,
                'seller_code' => $seller->code,
                'seller_name' => $seller->name,
                'commission_type' => $seller->commission_type,
                'commission_value' => $effectiveValue,
                'active_clients_count' => $activeClientsForSeller,
                'collected_usd' => $collected,
                'first_month_collected_usd' => $firstMonth,
                'recurring_collected_usd' => $recurring,
                'validated_route_days' => $routeDaysForSeller,
                'pending_usd' => $pending,
                'earned_commission_usd' => round($earned, 2),
                'estimated_commission_usd' => round($estimated, 2),
            ];
        }

        return [
            'period_from' => $from->format('Y-m-d'),
            'period_to' => $to->format('Y-m-d'),
            'accounts_receivable_usd' => round($arUsd, 2),
            'overdue_usd' => round($overdueUsd, 2),
            'overdue_count' => $overdueCount,
            'open_invoices_count' => $openCount,
            'paid_invoices_count' => $paidCount,
            'voided_invoices_count' => $voidedCount,
            'collected_in_period_usd' => round($collectedInPeriod, 2),
            'pending_payments_count' => $pendingPaymentsCount,
            'earned_commissions_usd' => round($earnedCommissions, 2),
            'estimated_commissions_usd' => round($estimatedCommissions, 2),
            'by_seller' => $bySeller,
        ];
    }

    /**
     * Calcula la comisión de un vendedor según su esquema (porcentaje, monto fijo o alianza escalonada).
     */
    protected function calculateSellerCommission(SaasSeller $seller, float $amountUsd, int $activeClientsCount = 0): float
    {
        $type = SaasCommissionTypeEnum::tryFrom((string) $seller->commission_type) ?? SaasCommissionTypeEnum::PERCENTAGE;
        $value = (float) $seller->commission_value;

        return match ($type) {
            SaasCommissionTypeEnum::PERCENTAGE => round($amountUsd * ($value / 100), 2),
            SaasCommissionTypeEnum::FIXED => round($value, 2),
            SaasCommissionTypeEnum::TIERED_PORTFOLIO => (static function () use ($seller, $amountUsd, $activeClientsCount): float {
                $compService = app(SaasCommercialCompensationService::class);
                $rules = $compService->resolveForSeller($seller)['effective_rules'];
                $rateInfo = $compService->resolveRecurringRate((array) ($rules['recurring'] ?? []), $activeClientsCount);

                return round($amountUsd * (((float) $rateInfo['rate_percent']) / 100), 2);
            })(),
        };
    }

    /**
     * Extiende la suscripción del tenant únicamente cuando la factura queda pagada totalmente.
     * Si el cliente aún mantiene otras facturas vencidas sin pagar, conserva su estado de mora.
     */
    protected function applyPaidInvoicePeriodToSubscription(SaasSubscription $subscription, SaasInvoice $invoice): void
    {
        $newEnd = Carbon::parse($invoice->period_end)->startOfDay();
        $currentEnd = $subscription->current_period_ends_at
            ? Carbon::parse($subscription->current_period_ends_at)->startOfDay()
            : null;

        $hasOtherOverdueInvoices = SaasInvoice::query()
            ->where('tenant_id', $subscription->tenant_id)
            ->where('id', '!=', $invoice->id)
            ->where('status', SaasInvoiceStatusEnum::OVERDUE->value)
            ->where('balance_usd', '>', 0.009)
            ->exists();

        $shouldAdvancePeriod = !$currentEnd || $newEnd->gt($currentEnd);
        $effectiveEnd = $shouldAdvancePeriod ? $newEnd : $currentEnd;

        $graceDays = (int) ($subscription->plan?->grace_days ?? $this->settingsService->defaultGraceDays());
        $graceEnd = $effectiveEnd ? (clone $effectiveEnd)->addDays($graceDays) : null;

        $updatePayload = [];
        if ($effectiveEnd) {
            $updatePayload['current_period_ends_at'] = $effectiveEnd->format('Y-m-d');
            $updatePayload['grace_period_ends_at'] = $graceEnd?->format('Y-m-d');
        }

        if (!$hasOtherOverdueInvoices) {
            $updatePayload['status'] = SaasSubscriptionStatusEnum::ACTIVE->value;
            $updatePayload['suspended_at'] = null;
        }

        if (!empty($updatePayload)) {
            $subscription->update($updatePayload);
        }

        if ($subscription->tenant_id) {
            $tenant = Tenant::find($subscription->tenant_id);
            if ($tenant) {
                if ($effectiveEnd) {
                    $tenant->billing_date = $effectiveEnd->format('Y-m-d');
                }
                if (!$hasOtherOverdueInvoices) {
                    $tenant->is_branch_active = true;
                }
                $tenant->save();
            }

            $this->subscriptionService->flushTenantSubscriptionCache((string) $subscription->tenant_id);
        }
    }

    /**
     * Genera un número de folio único para la factura de licencia.
     */
    protected function generateUniqueInvoiceNumber(): string
    {
        $prefix = 'INV-SAAS-' . now()->format('Ym');

        do {
            $candidate = $prefix . '-' . strtoupper(Str::random(5));
        } while (SaasInvoice::withTrashed()->where('invoice_number', $candidate)->exists());

        return $candidate;
    }
}
