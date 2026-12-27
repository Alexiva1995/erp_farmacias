<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Contracts\Repositories\SaasSellerCommissionRepositoryInterface;
use App\Contracts\Tenancy\SaasSellerCommissionServiceInterface;
use App\Contracts\Tenancy\SaasSellerServiceInterface;
use App\Enums\SaasCommissionTypeEnum;
use App\Enums\SaasInvoiceStatusEnum;
use App\Enums\SaasSellerCommissionConceptEnum;
use App\Enums\SaasSellerCommissionStatusEnum;
use App\Enums\SaasSubscriptionStatusEnum;
use App\Models\SaasInvoice;
use App\Models\SaasSeller;
use App\Models\SaasSellerCommission;
use App\Models\SaasSellerMilestoneSettlement;
use App\Models\SaasSellerRouteLog;
use App\Models\SaasSubscription;
use App\Models\SaasSubscriptionPayment;
use App\Models\Tenant;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\Schema;

class SaasSellerCommissionService implements SaasSellerCommissionServiceInterface
{
    public function __construct(
        protected SaasSellerCommissionRepositoryInterface $commissionRepository,
        protected SaasSellerServiceInterface $sellerService,
        protected SaasCommercialCompensationService $compensationService
    ) {}

    /**
     * Resuelve el nombre de la conexión central.
     */
    protected function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }

    /**
     * Calcula la fecha de corte (día 5 del mes siguiente al mes devengado).
     */
    protected function resolveCutoffForEarnedAt(Carbon $earnedAt): Carbon
    {
        return $earnedAt->copy()->startOfMonth()->addMonthNoOverflow()->day(5);
    }

    /**
     * @inheritDoc
     */
    public function resolveNextCutoffDate(?Carbon $from = null): string
    {
        $now = ($from ?? Carbon::now())->copy()->startOfDay();
        $thisMonthFifth = $now->copy()->day(5);

        if ($now->lte($thisMonthFifth)) {
            return $thisMonthFifth->toDateString();
        }

        return $now->copy()->startOfMonth()->addMonthNoOverflow()->day(5)->toDateString();
    }

    /**
     * Obtiene los IDs de tenants excluidos de comisiones (maestro y demos).
     *
     * @return array<int, string>
     */
    protected function getExcludedTenantIds(): array
    {
        $schema = Schema::connection($this->centralConnection());
        if (!$schema->hasTable('tenants') || !$schema->hasColumn('tenants', 'is_master')) {
            return [];
        }

        $hasDemoCol = $schema->hasColumn('tenants', 'is_demo');

        return Tenant::withTrashed()
            ->where(static function ($q) use ($hasDemoCol): void {
                $q->where('is_master', true);
                if ($hasDemoCol) {
                    $q->orWhere('is_demo', true);
                }
            })
            ->pluck('id')
            ->map(static fn ($id): string => (string) $id)
            ->all();
    }

    /**
     * Cuenta los clientes activos actuales de un vendedor (excluyendo maestro/demos).
     *
     * @param array<int, string> $excludedTenantIds
     */
    protected function countActiveClientsForSeller(int $sellerId, array $excludedTenantIds): int
    {
        $schema = Schema::connection($this->centralConnection());
        if (!$schema->hasTable('saas_subscriptions')) {
            return 0;
        }

        $activeStatuses = [
            SaasSubscriptionStatusEnum::ACTIVE->value,
            SaasSubscriptionStatusEnum::TRIAL->value,
            SaasSubscriptionStatusEnum::GRACE->value,
        ];

        return SaasSubscription::query()
            ->where('seller_id', $sellerId)
            ->whereIn('status', $activeStatuses)
            ->when(!empty($excludedTenantIds), static function ($q) use ($excludedTenantIds): void {
                $q->where(static function ($sq) use ($excludedTenantIds): void {
                    $sq->whereNull('tenant_id')->orWhereNotIn('tenant_id', $excludedTenantIds);
                });
            })
            ->count();
    }

    /**
     * @inheritDoc
     */
    public function generatePendingCommissions(?int $sellerId = null, bool $recalculate = false): array
    {
        $schema = Schema::connection($this->centralConnection());
        if (!$schema->hasTable('saas_seller_commissions')) {
            throw new DomainException('La tabla saas_seller_commissions aún no ha sido migrada.');
        }

        $sellersQuery = SaasSeller::query()
            ->select([
                'id',
                'code',
                'name',
                'commission_type',
                'commission_value',
                'compensation_rules',
                'is_active',
            ]);

        if ($sellerId !== null) {
            $sellersQuery->where('id', $sellerId);
        }

        $sellers = $sellersQuery->get();
        $excludedTenantIds = $this->getExcludedTenantIds();
        $today = Carbon::now()->startOfDay();

        $createdCount = 0;
        $updatedCount = 0;
        $totalGeneratedUsd = 0.0;

        foreach ($sellers as $seller) {
            $result = $this->generateForSingleSeller($seller, $excludedTenantIds, $today, $recalculate);
            $createdCount += $result['created'];
            $updatedCount += $result['updated'];
            $totalGeneratedUsd += $result['total_usd'];
        }

        return [
            'sellers_processed' => $sellers->count(),
            'commissions_created' => $createdCount,
            'commissions_updated' => $updatedCount,
            'total_generated_usd' => round($totalGeneratedUsd, 2),
        ];
    }

    /**
     * Genera o corrige de forma idempotente todas las comisiones pendientes de un solo vendedor.
     *
     * @param array<int, string> $excludedTenantIds
     * @return array{created: int, updated: int, total_usd: float}
     */
    protected function generateForSingleSeller(
        SaasSeller $seller,
        array $excludedTenantIds,
        Carbon $today,
        bool $recalculate = false
    ): array {
        $schema = Schema::connection($this->centralConnection());
        $resolved = $this->compensationService->resolveForSeller($seller);
        $rules = $resolved['effective_rules'];
        $activeClients = $this->countActiveClientsForSeller((int) $seller->id, $excludedTenantIds);
        $commissionType = SaasCommissionTypeEnum::tryFrom((string) $seller->commission_type)
            ?? SaasCommissionTypeEnum::PERCENTAGE;

        $created = 0;
        $updated = 0;
        $totalUsd = 0.0;

        // 1. Comisiones por pagos aprobados (1.er mes y recurrentes)
        if ($schema->hasTable('saas_subscription_payments') && $commissionType !== SaasCommissionTypeEnum::FIXED) {
            $hasCycleCol = $schema->hasColumn('saas_subscription_payments', 'payment_cycle_type');
            $paymentCols = ['id', 'tenant_id', 'saas_subscription_id', 'saas_invoice_id', 'amount_usd', 'status', 'paid_at'];
            if ($hasCycleCol) {
                $paymentCols[] = 'payment_cycle_type';
            }

            $payments = SaasSubscriptionPayment::query()
                ->select($paymentCols)
                ->with([
                    'invoice:id,invoice_number,seller_id,tenant_id',
                    'subscription:id,company_name,tenant_id,seller_id',
                ])
                ->where('status', 'approved')
                ->when(!empty($excludedTenantIds), static function ($q) use ($excludedTenantIds): void {
                    $q->where(static function ($sq) use ($excludedTenantIds): void {
                        $sq->whereNull('tenant_id')->orWhereNotIn('tenant_id', $excludedTenantIds);
                    });
                })
                ->where(static function ($q) use ($seller): void {
                    $q->whereHas('invoice', static fn ($iq) => $iq->where('seller_id', $seller->id))
                        ->orWhere(static function ($sq) use ($seller): void {
                            $sq->whereNull('saas_invoice_id')
                                ->whereHas('subscription', static fn ($subQ) => $subQ->where('seller_id', $seller->id));
                        });
                })
                ->orderBy('paid_at', 'asc')
                ->orderBy('id', 'asc')
                ->get();

            if ($payments->isNotEmpty()) {
                $existingCommissionsByPayment = SaasSellerCommission::query()
                    ->where('seller_id', $seller->id)
                    ->whereNotNull('saas_subscription_payment_id')
                    ->get()
                    ->keyBy(static fn (SaasSellerCommission $c): int => (int) $c->saas_subscription_payment_id);

                $tenantIds = $payments
                    ->pluck('tenant_id')
                    ->filter()
                    ->map(static fn ($id): string => (string) $id)
                    ->unique()
                    ->values()
                    ->all();

                $firstApprovedPaymentByTenant = [];
                $tenantsWithReferencePaid = [];
                $tenantNamesById = [];
                if (!empty($tenantIds)) {
                    $tenantNamesById = Tenant::withTrashed()
                        ->whereIn('id', $tenantIds)
                        ->pluck('company_name', 'id')
                        ->map(static fn ($name): string => (string) ($name ?? ''))
                        ->all();

                    $firstApprovedPaymentByTenant = SaasSubscriptionPayment::query()
                        ->select(['id', 'tenant_id', 'paid_at'])
                        ->where('status', 'approved')
                        ->whereIn('tenant_id', $tenantIds)
                        ->orderBy('paid_at', 'asc')
                        ->orderBy('id', 'asc')
                        ->get()
                        ->groupBy('tenant_id')
                        ->map(static fn ($group): int => (int) $group->first()->id)
                        ->all();

                    if ($schema->hasTable('saas_invoices') && $schema->hasColumn('saas_invoices', 'is_reference_paid')) {
                        $tenantsWithReferencePaid = SaasInvoice::query()
                            ->whereIn('tenant_id', $tenantIds)
                            ->where('is_reference_paid', true)
                            ->where('status', '!=', SaasInvoiceStatusEnum::VOIDED->value)
                            ->pluck('tenant_id')
                            ->map(static fn ($id): string => (string) $id)
                            ->flip()
                            ->all();
                    }
                }

                $recurringRateInfo = $this->compensationService->resolveRecurringRate(
                    (array) ($rules['recurring'] ?? []),
                    $activeClients
                );

                // Para cierres de monto fijo, evitar pagar dos veces por el mismo tenant
                $tenantsWithFixedClosing = SaasSellerCommission::query()
                    ->where('seller_id', $seller->id)
                    ->where('concept', SaasSellerCommissionConceptEnum::FIRST_MONTH_CLOSING->value)
                    ->whereNotNull('tenant_id')
                    ->pluck('tenant_id')
                    ->map(static fn ($id): string => (string) $id)
                    ->flip()
                    ->all();

                foreach ($payments as $payment) {
                    $paymentId = (int) $payment->id;
                    /** @var SaasSellerCommission|null $existingCommission */
                    $existingCommission = $existingCommissionsByPayment->get($paymentId);
                    if ($existingCommission !== null && !$recalculate) {
                        continue;
                    }
                    if ($existingCommission !== null) {
                        $existingStatus = $existingCommission->status instanceof SaasSellerCommissionStatusEnum
                            ? $existingCommission->status
                            : SaasSellerCommissionStatusEnum::tryFrom((string) $existingCommission->status);
                        if ($existingStatus === null || !$existingStatus->isUnpaid()) {
                            continue;
                        }
                    }

                    $baseAmount = round((float) $payment->amount_usd, 2);
                    if ($baseAmount <= 0) {
                        continue;
                    }

                    $tenantId = (string) ($payment->tenant_id ?? '');
                    $cycleType = $hasCycleCol ? (string) ($payment->payment_cycle_type ?? '') : '';
                    if ($cycleType === 'first_month') {
                        $isFirstMonth = true;
                    } elseif ($cycleType === 'recurring') {
                        $isFirstMonth = false;
                    } else {
                        $hasRefPaid = $tenantId !== '' && isset($tenantsWithReferencePaid[$tenantId]);
                        $isFirstMonth = !$hasRefPaid
                            && $tenantId !== ''
                            && (($firstApprovedPaymentByTenant[$tenantId] ?? 0) === $paymentId);
                    }

                    $concept = $isFirstMonth
                        ? SaasSellerCommissionConceptEnum::FIRST_MONTH_CLOSING
                        : SaasSellerCommissionConceptEnum::RECURRING;

                    $ratePercent = null;
                    $commissionUsd = 0.0;

                    if ($commissionType === SaasCommissionTypeEnum::TIERED_PORTFOLIO) {
                        if ($isFirstMonth) {
                            if (empty($rules['closing']['enabled'])) {
                                continue;
                            }
                            if (($rules['closing']['type'] ?? 'percentage') === 'fixed') {
                                if ($existingCommission === null && $tenantId !== '' && isset($tenantsWithFixedClosing[$tenantId])) {
                                    continue;
                                }
                                $commissionUsd = round((float) ($rules['closing']['value'] ?? 0), 2);
                                if ($tenantId !== '') {
                                    $tenantsWithFixedClosing[$tenantId] = true;
                                }
                            } else {
                                $ratePercent = 100.0;
                                $commissionUsd = round($baseAmount * ($ratePercent / 100), 2);
                            }
                        } else {
                            if (empty($rules['recurring']['enabled'])) {
                                continue;
                            }
                            $ratePercent = (float) $recurringRateInfo['rate_percent'];
                            $commissionUsd = round($baseAmount * ($ratePercent / 100), 2);
                        }
                    } else {
                        // Regla comercial: cierre del primer mes es siempre 100%; mensualidades al porcentaje asignado
                        $ratePercent = $isFirstMonth
                            ? 100.0
                            : round((float) ($seller->commission_value ?? 0), 2);
                        $commissionUsd = round($baseAmount * ($ratePercent / 100), 2);
                    }

                    if ($commissionUsd <= 0) {
                        continue;
                    }

                    $earnedAt = $payment->paid_at ? Carbon::parse($payment->paid_at) : Carbon::now();
                    $cutoffDate = $this->resolveCutoffForEarnedAt($earnedAt);
                    $status = $cutoffDate->lte($today)
                        ? SaasSellerCommissionStatusEnum::CLOSED_FOR_PAYOUT
                        : SaasSellerCommissionStatusEnum::PENDING;

                    $clientName = $payment->subscription?->company_name
                        ?: (($tenantId !== '' && !empty($tenantNamesById[$tenantId]))
                            ? $tenantNamesById[$tenantId]
                            : ($tenantId !== '' ? $tenantId : 'Cliente SaaS'));
                    $description = $concept->label();

                    if ($existingCommission !== null) {
                        $changed = (string) ($existingCommission->concept instanceof SaasSellerCommissionConceptEnum ? $existingCommission->concept->value : $existingCommission->concept) !== $concept->value
                            || (string) $existingCommission->description !== $description
                            || round((float) $existingCommission->base_amount_usd, 2) !== $baseAmount
                            || ($existingCommission->rate_percent === null ? null : round((float) $existingCommission->rate_percent, 2)) !== ($ratePercent === null ? null : round($ratePercent, 2))
                            || round((float) $existingCommission->commission_usd, 2) !== $commissionUsd;

                        if ($changed) {
                            $existingCommission->update([
                                'concept' => $concept->value,
                                'description' => $description,
                                'base_amount_usd' => $baseAmount,
                                'rate_percent' => $ratePercent,
                                'commission_usd' => $commissionUsd,
                                'client_name' => $clientName,
                            ]);
                            $updated++;
                        }
                        continue;
                    }

                    SaasSellerCommission::create([
                        'seller_id' => (int) $seller->id,
                        'tenant_id' => $tenantId !== '' ? $tenantId : null,
                        'client_name' => $clientName,
                        'saas_invoice_id' => $payment->saas_invoice_id ? (int) $payment->saas_invoice_id : null,
                        'saas_subscription_payment_id' => $paymentId,
                        'concept' => $concept->value,
                        'description' => $description,
                        'period' => $earnedAt->format('Y-m'),
                        'earned_at' => $earnedAt,
                        'cutoff_date' => $cutoffDate->toDateString(),
                        'base_amount_usd' => $baseAmount,
                        'rate_percent' => $ratePercent,
                        'commission_usd' => $commissionUsd,
                        'status' => $status->value,
                    ]);

                    $created++;
                    $totalUsd += $commissionUsd;
                }
            }
        }

        // 2. Bonos por hitos de cartera activa (solo esquema Alianza y sin duplicar liquidados)
        if ($commissionType === SaasCommissionTypeEnum::TIERED_PORTFOLIO && !empty($rules['milestones']['enabled'])) {
            $settledMilestones = $schema->hasTable('saas_seller_milestone_settlements')
                ? SaasSellerMilestoneSettlement::query()
                    ->where('seller_id', $seller->id)
                    ->pluck('milestone_number')
                    ->map(static fn ($n): int => (int) $n)
                    ->flip()
                    ->all()
                : [];

            $existingMilestones = SaasSellerCommission::query()
                ->where('seller_id', $seller->id)
                ->whereNotNull('milestone_number')
                ->pluck('milestone_number')
                ->map(static fn ($n): int => (int) $n)
                ->flip()
                ->all();

            $steps = is_array($rules['milestones']['steps'] ?? null)
                ? array_values($rules['milestones']['steps'])
                : [];

            foreach ($steps as $index => $step) {
                $milestoneNumber = $index + 1;
                $minClients = (int) ($step['min_active_clients'] ?? 0);
                $bonusUsd = round((float) ($step['bonus_usd'] ?? 0), 2);

                if ($minClients <= 0 || $bonusUsd <= 0 || $activeClients < $minClients) {
                    continue;
                }
                if (isset($settledMilestones[$milestoneNumber]) || isset($existingMilestones[$milestoneNumber])) {
                    continue;
                }

                $earnedAt = Carbon::now();
                $cutoffDate = $this->resolveCutoffForEarnedAt($earnedAt);

                SaasSellerCommission::create([
                    'seller_id' => (int) $seller->id,
                    'tenant_id' => null,
                    'client_name' => 'Cartera SaaS',
                    'milestone_number' => $milestoneNumber,
                    'concept' => SaasSellerCommissionConceptEnum::MILESTONE_BONUS->value,
                    'description' => "Bono hito #{$milestoneNumber} ({$minClients} clientes activos)",
                    'period' => $earnedAt->format('Y-m'),
                    'earned_at' => $earnedAt,
                    'cutoff_date' => $cutoffDate->toDateString(),
                    'base_amount_usd' => $bonusUsd,
                    'rate_percent' => null,
                    'commission_usd' => $bonusUsd,
                    'status' => SaasSellerCommissionStatusEnum::PENDING->value,
                ]);

                $created++;
                $totalUsd += $bonusUsd;
            }
        }

        // 3. Viáticos por jornadas de ruta validadas (solo esquema Alianza)
        if (
            $commissionType === SaasCommissionTypeEnum::TIERED_PORTFOLIO
            && !empty($rules['per_diem']['enabled'])
            && $schema->hasTable('saas_seller_route_logs')
        ) {
            $minClientsToActivate = (int) ($rules['per_diem']['min_active_clients_to_activate'] ?? 0);
            $dailyAmount = round((float) ($rules['per_diem']['daily_amount_usd'] ?? 0), 2);

            if ($dailyAmount > 0 && $activeClients >= $minClientsToActivate) {
                $monthlyCap = $this->compensationService->resolvePerDiemMonthlyCap(
                    (array) ($rules['per_diem'] ?? []),
                    $activeClients
                );

                $existingRouteIds = SaasSellerCommission::query()
                    ->where('seller_id', $seller->id)
                    ->whereNotNull('route_log_id')
                    ->pluck('route_log_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->flip()
                    ->all();

                $existingCountByPeriod = SaasSellerCommission::query()
                    ->where('seller_id', $seller->id)
                    ->where('concept', SaasSellerCommissionConceptEnum::PER_DIEM->value)
                    ->selectRaw('period, COUNT(*) as cnt')
                    ->groupBy('period')
                    ->pluck('cnt', 'period')
                    ->map(static fn ($cnt): int => (int) $cnt)
                    ->all();

                $validatedLogs = SaasSellerRouteLog::query()
                    ->select(['id', 'seller_id', 'route_date', 'visits_count', 'zone', 'status'])
                    ->where('seller_id', $seller->id)
                    ->where('status', 'validated')
                    ->orderBy('route_date', 'asc')
                    ->get();

                foreach ($validatedLogs as $log) {
                    $logId = (int) $log->id;
                    if (isset($existingRouteIds[$logId])) {
                        continue;
                    }

                    $earnedAt = Carbon::parse($log->route_date);
                    $period = $earnedAt->format('Y-m');
                    $usedInPeriod = $existingCountByPeriod[$period] ?? 0;

                    if ($monthlyCap !== null && $usedInPeriod >= $monthlyCap) {
                        continue;
                    }

                    $cutoffDate = $this->resolveCutoffForEarnedAt($earnedAt);
                    $status = $cutoffDate->lte($today)
                        ? SaasSellerCommissionStatusEnum::CLOSED_FOR_PAYOUT
                        : SaasSellerCommissionStatusEnum::PENDING;

                    SaasSellerCommission::create([
                        'seller_id' => (int) $seller->id,
                        'tenant_id' => null,
                        'client_name' => $log->zone ?: 'Ruta comercial',
                        'route_log_id' => $logId,
                        'concept' => SaasSellerCommissionConceptEnum::PER_DIEM->value,
                        'description' => "Viático jornada {$earnedAt->format('Y-m-d')} ({$log->visits_count} visitas)",
                        'period' => $period,
                        'earned_at' => $earnedAt,
                        'cutoff_date' => $cutoffDate->toDateString(),
                        'base_amount_usd' => $dailyAmount,
                        'rate_percent' => null,
                        'commission_usd' => $dailyAmount,
                        'status' => $status->value,
                    ]);

                    $existingCountByPeriod[$period] = $usedInPeriod + 1;
                    $created++;
                    $totalUsd += $dailyAmount;
                }
            }
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'total_usd' => round($totalUsd, 2),
        ];
    }

    /**
     * @inheritDoc
     */
    public function runMonthlyCutoff(?Carbon $referenceDate = null): array
    {
        $generated = $this->generatePendingCommissions(null);

        $ref = ($referenceDate ?? Carbon::now())->copy();
        $cutoffDate = $ref->copy()->day(5)->startOfDay();
        $previousMonthEnd = $ref->copy()->startOfMonth()->subSecond();

        $query = SaasSellerCommission::query()
            ->where('status', SaasSellerCommissionStatusEnum::PENDING->value)
            ->where(static function ($q) use ($cutoffDate, $previousMonthEnd): void {
                $q->whereDate('cutoff_date', '<=', $cutoffDate->toDateString())
                    ->orWhere('earned_at', '<=', $previousMonthEnd);
            });

        $closedTotal = round((float) (clone $query)->sum('commission_usd'), 2);
        $closedCount = $query->update([
            'status' => SaasSellerCommissionStatusEnum::CLOSED_FOR_PAYOUT->value,
            'cutoff_date' => $cutoffDate->toDateString(),
        ]);

        return [
            'cutoff_date' => $cutoffDate->toDateString(),
            'generated' => $generated,
            'closed_count' => (int) $closedCount,
            'closed_total_usd' => $closedTotal,
        ];
    }

    /**
     * @inheritDoc
     */
    public function getPendingForSeller(int $sellerId, array $filters = [], int $perPage = 25): array
    {
        $seller = $this->sellerService->getSellerById($sellerId);
        $summary = $this->commissionRepository->getSummaryForSeller((int) $seller->id);
        $summary['next_cutoff_date'] = $this->resolveNextCutoffDate();

        $mergedFilters = array_merge($filters, ['only_unpaid' => true]);
        $paginator = $this->commissionRepository->paginateForSeller((int) $seller->id, $mergedFilters, $perPage);

        return [
            'seller' => [
                'id' => (int) $seller->id,
                'code' => (string) $seller->code,
                'name' => (string) $seller->name,
            ],
            'summary' => $summary,
            'paginator' => $paginator,
        ];
    }

    /**
     * @inheritDoc
     */
    public function getWalletForSeller(int $sellerId, array $filters = [], int $perPage = 25): array
    {
        $seller = $this->sellerService->getSellerById($sellerId);
        $summary = $this->commissionRepository->getSummaryForSeller((int) $seller->id);
        $summary['next_cutoff_date'] = $this->resolveNextCutoffDate();

        $paginator = $this->commissionRepository->paginateForSeller((int) $seller->id, $filters, $perPage);

        return [
            'seller' => [
                'id' => (int) $seller->id,
                'code' => (string) $seller->code,
                'name' => (string) $seller->name,
            ],
            'summary' => $summary,
            'paginator' => $paginator,
        ];
    }
}
