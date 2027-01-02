<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Contracts\Repositories\SaasGrowthRepositoryInterface;
use App\Enums\SaasSubscriptionStatusEnum;
use App\Models\SaasLead;
use App\Models\SaasMetaAdMetric;
use App\Models\SaasMonthlySnapshot;
use App\Models\SaasSellerPayout;
use App\Models\SaasSubscription;
use App\Models\SaasSubscriptionPayment;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

class SaasRollingForecastService
{
    public const DEFAULT_REVENUE_GOAL_USD = 1000.0;
    public const DEFAULT_ARPU_USD = 30.0;

    public function __construct(
        protected SaasGrowthRepositoryInterface $growthRepository
    ) {}

    /**
     * Calcula los números reales de un mes (YYYY-MM) sin inventar datos.
     *
     * @return array<string, mixed>
     */
    public function calculateMonthlySnapshotData(string $period, float $fixedCostsUsd = 0.0): array
    {
        $monthStart = Carbon::createFromFormat('Y-m', $period)->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $prevPeriod = $monthStart->copy()->subMonthNoOverflow()->format('Y-m');

        $excludedTenantIds = Tenant::withTrashed()
            ->where(static function ($q): void {
                $q->where('is_master', true)->orWhere('is_demo', true);
            })
            ->pluck('id')
            ->map(static fn ($id): string => (string) $id)
            ->all();

        // Activas al inicio = cierre del mes previo si existe snapshot cerrado, o estimado real actual
        $prevSnapshot = $this->growthRepository->findSnapshotByPeriod($prevPeriod);
        $activeStart = $prevSnapshot ? (int) $prevSnapshot->active_end : 0;

        // Altas por fuente desde saas_leads (first_paid_at en el mes)
        $newFromAds = 0;
        $newFromReps = 0;
        $newOrganic = 0;

        if (Schema::hasColumn('saas_leads', 'first_paid_at')) {
            $paidLeads = SaasLead::query()
                ->select(['id', 'source', 'channel', 'seller_id', 'first_paid_at'])
                ->whereBetween('first_paid_at', [$monthStart->toDateString(), $monthEnd->toDateString()])
                ->get();

            foreach ($paidLeads as $lead) {
                $source = strtolower((string) ($lead->source ?? ''));
                $channel = strtolower((string) ($lead->channel?->value ?? $lead->channel ?? ''));

                if ($source === 'meta_ads' || $channel === 'meta_ads') {
                    $newFromAds++;
                } elseif ($source === 'field_rep' || $lead->seller_id !== null) {
                    $newFromReps++;
                } else {
                    $newOrganic++;
                }
            }
        }

        // Bajas / Churn en el mes
        $subsQuery = SaasSubscription::query()
            ->when(!empty($excludedTenantIds), static function ($q) use ($excludedTenantIds): void {
                $q->where(static function ($sq) use ($excludedTenantIds): void {
                    $sq->whereNull('tenant_id')->orWhereNotIn('tenant_id', $excludedTenantIds);
                });
            });

        $churned = (clone $subsQuery)
            ->whereIn('status', [
                SaasSubscriptionStatusEnum::SUSPENDED->value,
                SaasSubscriptionStatusEnum::CANCELLED->value,
            ])
            ->whereBetween('updated_at', [$monthStart, $monthEnd])
            ->count();

        $currentActiveCount = (clone $subsQuery)
            ->where('status', SaasSubscriptionStatusEnum::ACTIVE->value)
            ->count();

        $activeEnd = $prevSnapshot
            ? max(0, $activeStart + $newFromAds + $newFromReps + $newOrganic - $churned)
            : $currentActiveCount;

        // MRR real de suscripciones activas
        $mrrRealUsd = round((float) (clone $subsQuery)
            ->where('status', SaasSubscriptionStatusEnum::ACTIVE->value)
            ->sum('price_agreed_usd'), 2);

        // Recaudado real en el mes
        $collectedRealUsd = round((float) SaasSubscriptionPayment::query()
            ->where('status', 'approved')
            ->whereBetween('paid_at', [$monthStart, $monthEnd])
            ->when(!empty($excludedTenantIds), static function ($q) use ($excludedTenantIds): void {
                $q->where(static function ($sq) use ($excludedTenantIds): void {
                    $sq->whereNull('tenant_id')->orWhereNotIn('tenant_id', $excludedTenantIds);
                });
            })
            ->sum('amount_usd'), 2);

        // Gasto Meta Ads y leads Ads reales
        $metaAdsSpendUsd = 0.0;
        $leadsAdsCount = 0;
        if (Schema::hasTable('saas_meta_ad_metrics')) {
            $metaAdsSpendUsd = round((float) SaasMetaAdMetric::query()
                ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()])
                ->sum('spend_usd'), 2);
            $leadsAdsCount = (int) SaasMetaAdMetric::query()
                ->whereBetween('date', [$monthStart->toDateString(), $monthEnd->toDateString()])
                ->sum('messaging_conversations_started');
        }

        // Costo vendedoras real (payouts del período)
        $repsCostUsd = 0.0;
        if (Schema::hasTable('saas_seller_payouts')) {
            $repsCostUsd = round((float) SaasSellerPayout::query()
                ->whereBetween('paid_at', [$monthStart, $monthEnd])
                ->sum('total_usd'), 2);
        }

        $totalNew = $newFromAds + $newFromReps + $newOrganic;
        $netCashflowUsd = round($collectedRealUsd - $metaAdsSpendUsd - $repsCostUsd - $fixedCostsUsd, 2);
        $cplRealUsd = $leadsAdsCount > 0 ? round($metaAdsSpendUsd / $leadsAdsCount, 2) : 0.0;
        $cacRealUsd = $totalNew > 0 ? round(($metaAdsSpendUsd + $repsCostUsd) / $totalNew, 2) : 0.0;
        $churnBase = max(1, $activeStart > 0 ? $activeStart : $activeEnd + $churned);
        $churnRatePct = round(($churned / $churnBase) * 100, 2);

        return [
            'period' => $period,
            'active_start' => $activeStart,
            'new_from_ads' => $newFromAds,
            'new_from_reps' => $newFromReps,
            'new_organic' => $newOrganic,
            'churned' => $churned,
            'active_end' => $activeEnd,
            'mrr_real_usd' => $mrrRealUsd,
            'collected_real_usd' => $collectedRealUsd,
            'meta_ads_spend_usd' => $metaAdsSpendUsd,
            'reps_cost_usd' => $repsCostUsd,
            'fixed_costs_usd' => round($fixedCostsUsd, 2),
            'net_cashflow_usd' => $netCashflowUsd,
            'leads_ads_count' => $leadsAdsCount,
            'cpl_real_usd' => $cplRealUsd,
            'cac_real_usd' => $cacRealUsd,
            'churn_rate_pct' => $churnRatePct,
        ];
    }

    /**
     * Congela y guarda el cierre real del mes en saas_monthly_snapshots.
     */
    public function closeMonthlySnapshot(
        string $period,
        float $fixedCostsUsd = 0.0,
        ?string $notes = null,
        ?int $closedBy = null
    ): SaasMonthlySnapshot {
        $data = $this->calculateMonthlySnapshotData($period, $fixedCostsUsd);
        $data['is_closed'] = true;
        $data['closed_at'] = now();
        $data['closed_by'] = $closedBy;
        $data['notes'] = $notes;

        return $this->growthRepository->upsertMonthlySnapshot($period, $data);
    }

    /**
     * Construye el Rolling Forecast (próximos 3 meses) usando promedios reales de los
     * últimos 1–3 meses cerrados, permitiendo ajustes opcionales de simulación sin guardar en BD.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public function getRollingForecast(array $overrides = []): array
    {
        $closedSnapshots = $this->growthRepository->getLatestClosedSnapshots(3);
        $currentPeriod = Carbon::now()->format('Y-m');
        $liveCurrent = $this->calculateMonthlySnapshotData($currentPeriod, (float) ($overrides['fixed_costs_usd'] ?? 0));

        $goalUsd = max(1.0, (float) ($overrides['revenue_goal_usd'] ?? self::DEFAULT_REVENUE_GOAL_USD));
        $arpuUsd = max(1.0, (float) ($overrides['arpu_usd'] ?? self::DEFAULT_ARPU_USD));
        $goalClients = (int) ceil($goalUsd / $arpuUsd);

        // Promedios reales de 1–3 meses cerrados (sin inventar si no hay histórico)
        $hasClosedHistory = $closedSnapshots->isNotEmpty();
        $avgNewAds = $hasClosedHistory ? round((float) $closedSnapshots->avg('new_from_ads'), 1) : 0.0;
        $avgNewReps = $hasClosedHistory ? round((float) $closedSnapshots->avg('new_from_reps'), 1) : 0.0;
        $avgNewOrganic = $hasClosedHistory ? round((float) $closedSnapshots->avg('new_organic'), 1) : 0.0;
        $avgChurnRatePct = $hasClosedHistory ? round((float) $closedSnapshots->avg('churn_rate_pct'), 2) : 0.0;
        $avgCacUsd = $hasClosedHistory ? round((float) $closedSnapshots->avg('cac_real_usd'), 2) : 0.0;
        $avgAdsSpendUsd = $hasClosedHistory ? round((float) $closedSnapshots->avg('meta_ads_spend_usd'), 2) : 0.0;
        $avgRepsCostUsd = $hasClosedHistory ? round((float) $closedSnapshots->avg('reps_cost_usd'), 2) : 0.0;

        // Aplicar overrides de simulación (sliders) sin sobrescribir la BD
        $simNewAds = array_key_exists('new_from_ads', $overrides) ? (float) $overrides['new_from_ads'] : $avgNewAds;
        $simNewReps = array_key_exists('new_from_reps', $overrides) ? (float) $overrides['new_from_reps'] : $avgNewReps;
        $simNewOrganic = array_key_exists('new_organic', $overrides) ? (float) $overrides['new_organic'] : $avgNewOrganic;
        $simChurnRatePct = array_key_exists('churn_rate_pct', $overrides) ? (float) $overrides['churn_rate_pct'] : $avgChurnRatePct;
        $simAdsSpend = array_key_exists('meta_ads_spend_usd', $overrides) ? (float) $overrides['meta_ads_spend_usd'] : $avgAdsSpendUsd;
        $simRepsCost = array_key_exists('reps_cost_usd', $overrides) ? (float) $overrides['reps_cost_usd'] : $avgRepsCostUsd;
        $simFixedCosts = array_key_exists('fixed_costs_usd', $overrides) ? (float) $overrides['fixed_costs_usd'] : 0.0;

        // Proyección bottom-up a 90 días (3 meses)
        $projectedActive = (float) $liveCurrent['active_end'];
        $projections = [];

        for ($i = 1; $i <= 3; $i++) {
            $period = Carbon::now()->addMonthsNoOverflow($i)->format('Y-m');
            $start = (int) round($projectedActive);
            $newTotal = $simNewAds + $simNewReps + $simNewOrganic;
            $churned = round($projectedActive * ($simChurnRatePct / 100), 1);
            $projectedActive = max(0.0, $projectedActive + $newTotal - $churned);
            $end = (int) round($projectedActive);
            $mrr = round($end * $arpuUsd, 2);
            $net = round($mrr - $simAdsSpend - $simRepsCost - $simFixedCosts, 2);

            $projections[] = [
                'period' => $period,
                'active_start' => $start,
                'new_from_ads' => round($simNewAds, 1),
                'new_from_reps' => round($simNewReps, 1),
                'new_organic' => round($simNewOrganic, 1),
                'churned' => $churned,
                'active_end' => $end,
                'projected_mrr_usd' => $mrr,
                'projected_net_cashflow_usd' => $net,
                'goal_progress_pct' => min(100.0, round(($mrr / $goalUsd) * 100, 1)),
            ];
        }

        $currentMrr = (float) $liveCurrent['mrr_real_usd'];
        $currentProgressPct = min(100.0, round(($currentMrr / $goalUsd) * 100, 1));

        return [
            'has_closed_history' => $hasClosedHistory,
            'closed_months_used' => $closedSnapshots->count(),
            'goal' => [
                'revenue_goal_usd' => $goalUsd,
                'arpu_usd' => $arpuUsd,
                'target_active_clients' => $goalClients,
                'current_active_clients' => (int) $liveCurrent['active_end'],
                'current_mrr_usd' => $currentMrr,
                'progress_pct' => $currentProgressPct,
                'missing_clients' => max(0, $goalClients - (int) $liveCurrent['active_end']),
            ],
            'baseline_averages' => [
                'new_from_ads' => $avgNewAds,
                'new_from_reps' => $avgNewReps,
                'new_organic' => $avgNewOrganic,
                'churn_rate_pct' => $avgChurnRatePct,
                'cac_real_usd' => $avgCacUsd,
                'meta_ads_spend_usd' => $avgAdsSpendUsd,
                'reps_cost_usd' => $avgRepsCostUsd,
            ],
            'live_current_month' => $liveCurrent,
            'projections' => $projections,
            'snapshots' => $this->growthRepository->listMonthlySnapshots(12),
        ];
    }
}
