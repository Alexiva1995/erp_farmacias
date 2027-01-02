<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Enums\SaasSubscriptionStatusEnum;
use App\Models\SaasSeller;
use App\Models\SaasSellerMilestoneSettlement;
use App\Models\SaasSellerRouteLog;
use App\Models\SaasSubscription;
use App\Models\SaasSubscriptionPayment;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class SalesRepSettlementService
{
    public function __construct(
        protected SaasCommercialCompensationService $compensationService
    ) {}

    /**
     * Evalúa si una jornada de ruta cumple la regla automática de día validado para viático:
     * mínimo N visitas (default 5) registradas ese mismo día con nombre, hora y foto.
     *
     * @return array{is_valid: bool, qualified_visits_count: int, required_visits: int, missing_evidence_count: int}
     */
    public function evaluateRouteDay(SaasSellerRouteLog $routeLog, int $minVisitsPerDay = 5): array
    {
        $routeLog->loadMissing('visits:id,route_log_id,pharmacy_name,visited_at,photo_path');

        $qualified = 0;
        $missing = 0;

        foreach ($routeLog->visits as $visit) {
            $hasName = trim((string) $visit->pharmacy_name) !== '';
            $hasTime = trim((string) $visit->visited_at) !== '';
            $hasPhoto = trim((string) $visit->photo_path) !== '';

            if ($hasName && $hasTime && $hasPhoto) {
                $qualified++;
            } else {
                $missing++;
            }
        }

        return [
            'is_valid' => $qualified >= $minVisitsPerDay,
            'qualified_visits_count' => $qualified,
            'required_visits' => $minVisitsPerDay,
            'missing_evidence_count' => $missing,
        ];
    }

    /**
     * Verifica si una suscripción califica como "farmacia activa" para comisión recurrente:
     * - No es tenant maestro ni demo.
     * - Está al día (estado active, sin mora/suspensión).
     * - Tiene al menos 2 meses consecutivos pagados y aprobados.
     *
     * @param Collection<int, SaasSubscriptionPayment> $approvedPayments
     * @return array{is_active: bool, is_overdue: bool, consecutive_paid_months: int, reason: string}
     */
    public function evaluateClientActiveStatus(SaasSubscription $subscription, Collection $approvedPayments, Carbon $periodEnd): array
    {
        $status = (string) $subscription->status;
        $isOverdue = in_array($status, [
            SaasSubscriptionStatusEnum::PAST_DUE->value,
            SaasSubscriptionStatusEnum::SUSPENDED->value,
            SaasSubscriptionStatusEnum::CANCELLED->value,
        ], true);

        if (!$isOverdue && $subscription->current_period_ends_at !== null) {
            $periodEndsAt = Carbon::parse($subscription->current_period_ends_at)->endOfDay();
            if ($status === SaasSubscriptionStatusEnum::GRACE->value && $periodEndsAt->lt($periodEnd->copy()->startOfMonth())) {
                $isOverdue = true;
            }
        }

        $months = $approvedPayments
            ->filter(static fn (SaasSubscriptionPayment $p): bool => $p->paid_at !== null)
            ->map(static fn (SaasSubscriptionPayment $p): string => Carbon::parse($p->paid_at)->format('Y-m'))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $consecutiveMonths = $this->countMaxConsecutiveMonths($months);

        if ($isOverdue) {
            return [
                'is_active' => false,
                'is_overdue' => true,
                'consecutive_paid_months' => $consecutiveMonths,
                'reason' => 'Suspendida automáticamente por mora o inactividad',
            ];
        }

        if ($consecutiveMonths < 2) {
            return [
                'is_active' => false,
                'is_overdue' => false,
                'consecutive_paid_months' => $consecutiveMonths,
                'reason' => 'Aún no cumple 2 meses consecutivos pagados',
            ];
        }

        return [
            'is_active' => true,
            'is_overdue' => false,
            'consecutive_paid_months' => $consecutiveMonths,
            'reason' => 'Activa y al día',
        ];
    }

    /**
     * Calcula la liquidación mensual completa de una vendedora para el período YYYY-MM.
     *
     * @return array<string, mixed>
     */
    public function calculateMonthlySettlement(SaasSeller $seller, string $period): array
    {
        $periodStart = Carbon::createFromFormat('Y-m', $period)->startOfMonth();
        $periodEnd = $periodStart->copy()->endOfMonth();
        $prevPeriodStart = $periodStart->copy()->subMonthNoOverflow()->startOfMonth();
        $prevPeriodEnd = $prevPeriodStart->copy()->endOfMonth();

        $resolved = $this->compensationService->resolveForSeller($seller);
        $rules = $resolved['effective_rules'];

        $excludedTenantIds = Tenant::withTrashed()
            ->where(static function ($q): void {
                $q->where('is_master', true)->orWhere('is_demo', true);
            })
            ->pluck('id')
            ->map(static fn ($id): string => (string) $id)
            ->all();

        $subscriptions = SaasSubscription::query()
            ->where('seller_id', $seller->id)
            ->when(!empty($excludedTenantIds), static function ($q) use ($excludedTenantIds): void {
                $q->where(static function ($sq) use ($excludedTenantIds): void {
                    $sq->whereNull('tenant_id')->orWhereNotIn('tenant_id', $excludedTenantIds);
                });
            })
            ->with(['payments' => static function ($q): void {
                $q->where('status', 'approved')->orderBy('paid_at');
            }])
            ->get();

        // Clasificar cierres del mes (1er pago aprobado en el período) y clientes activos
        $closingItems = [];
        $activeClients = [];
        $suspendedClients = [];
        $previousMonthClosingsCount = 0;

        $closingRule = $rules['closing'];
        $closingRatePct = (float) ($closingRule['value'] ?? 100.0);

        foreach ($subscriptions as $subscription) {
            $approvedPayments = $subscription->payments;
            $firstPayment = $approvedPayments->first();

            if ($firstPayment && $firstPayment->paid_at) {
                $firstPaidAt = Carbon::parse($firstPayment->paid_at);

                if ($firstPaidAt->betweenIncluded($prevPeriodStart, $prevPeriodEnd)) {
                    $previousMonthClosingsCount++;
                }

                if ($firstPaidAt->betweenIncluded($periodStart, $periodEnd) && ($closingRule['enabled'] ?? true)) {
                    $baseUsd = (float) $firstPayment->amount_usd;
                    $commissionUsd = ($closingRule['type'] ?? 'percentage') === 'fixed'
                        ? (float) ($closingRule['value'] ?? 0.0)
                        : round($baseUsd * ($closingRatePct / 100), 2);

                    $closingItems[] = [
                        'subscription_id' => $subscription->id,
                        'tenant_id' => $subscription->tenant_id,
                        'company_name' => $subscription->company_name,
                        'paid_at' => $firstPaidAt->toDateString(),
                        'base_amount_usd' => round($baseUsd, 2),
                        'rate_pct' => $closingRatePct,
                        'commission_usd' => $commissionUsd,
                    ];
                }
            }

            $activeEval = $this->evaluateClientActiveStatus($subscription, $approvedPayments, $periodEnd);
            $periodPayments = $approvedPayments->filter(static function (SaasSubscriptionPayment $p) use ($periodStart, $periodEnd): bool {
                return $p->paid_at !== null && Carbon::parse($p->paid_at)->betweenIncluded($periodStart, $periodEnd);
            });

            if ($activeEval['is_active']) {
                $activeClients[] = [
                    'subscription' => $subscription,
                    'period_payment' => $periodPayments->last(),
                    'consecutive_months' => $activeEval['consecutive_paid_months'],
                ];
            } elseif ($activeEval['is_overdue'] || $activeEval['consecutive_paid_months'] >= 1) {
                $suspendedClients[] = [
                    'subscription_id' => $subscription->id,
                    'tenant_id' => $subscription->tenant_id,
                    'company_name' => $subscription->company_name,
                    'status' => $subscription->status,
                    'is_overdue' => $activeEval['is_overdue'],
                    'consecutive_paid_months' => $activeEval['consecutive_paid_months'],
                    'reason' => $activeEval['reason'],
                ];
            }
        }

        // Tasa recurrente: 15% base, sube a 20% sobre TODA la cartera al cruzar 30 activas
        $activeCount = count($activeClients);
        $recurringRule = $rules['recurring'];
        $recurringRateInfo = $this->compensationService->resolveRecurringRate($recurringRule, $activeCount);
        $recurringRatePct = $recurringRateInfo['rate_percent'];

        $recurringItems = [];
        $recurringTotalUsd = 0.0;

        foreach ($activeClients as $entry) {
            /** @var SaasSubscription $sub */
            $sub = $entry['subscription'];
            /** @var SaasSubscriptionPayment|null $payment */
            $payment = $entry['period_payment'];

            // Solo comisiona si existe un pago aprobado en el período que NO sea el 1er pago (ya pagado como cierre)
            $firstPayment = $sub->payments->first();
            $isSecondOrLater = $payment !== null && $firstPayment !== null && $payment->id !== $firstPayment->id;

            $baseUsd = $isSecondOrLater ? (float) $payment->amount_usd : 0.0;
            $commissionUsd = ($isSecondOrLater && ($recurringRule['enabled'] ?? true))
                ? round($baseUsd * ($recurringRatePct / 100), 2)
                : 0.0;

            $recurringTotalUsd += $commissionUsd;

            $recurringItems[] = [
                'subscription_id' => $sub->id,
                'tenant_id' => $sub->tenant_id,
                'company_name' => $sub->company_name,
                'consecutive_paid_months' => $entry['consecutive_months'],
                'base_amount_usd' => round($baseUsd, 2),
                'rate_pct' => $recurringRatePct,
                'commission_usd' => $commissionUsd,
                'paid_in_period' => $isSecondOrLater,
            ];
        }

        // Viáticos: día validado >=5 visitas con nombre, hora y foto
        // Mes 1 garantizado; desde mes 2 requiere >=1 cierre pagado en el mes previo
        $perDiemRule = $rules['per_diem'];
        $dailyAmountUsd = (float) ($perDiemRule['daily_amount_usd'] ?? 15.0);
        $minVisitsPerDay = max(1, (int) ($perDiemRule['min_validated_visits'] ?? 5));
        $maxDaysCap = $this->compensationService->resolvePerDiemMonthlyCap($perDiemRule, $activeCount) ?? 4;

        $firstRouteDate = SaasSellerRouteLog::where('seller_id', $seller->id)->min('route_date');
        $isFirstMonth = !$firstRouteDate || Carbon::parse($firstRouteDate)->format('Y-m') === $period;
        $viaticumEligible = $isFirstMonth || $previousMonthClosingsCount >= 1;

        $routeLogs = SaasSellerRouteLog::query()
            ->where('seller_id', $seller->id)
            ->whereBetween('route_date', [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->with('visits:id,route_log_id,pharmacy_name,visited_at,photo_path')
            ->orderBy('route_date')
            ->get();

        $routeDays = [];
        $validDaysCount = 0;

        foreach ($routeLogs as $log) {
            $eval = $this->evaluateRouteDay($log, $minVisitsPerDay);
            if ($eval['is_valid']) {
                $validDaysCount++;
            }

            $routeDays[] = [
                'route_log_id' => $log->id,
                'route_date' => $log->route_date?->toDateString(),
                'status' => $log->status,
                'qualified_visits_count' => $eval['qualified_visits_count'],
                'required_visits' => $eval['required_visits'],
                'missing_evidence_count' => $eval['missing_evidence_count'],
                'is_valid_day' => $eval['is_valid'],
            ];
        }

        $payableDays = ($perDiemRule['enabled'] ?? true) && $viaticumEligible
            ? min($validDaysCount, $maxDaysCap)
            : 0;
        $viaticumTotalUsd = round($payableDays * $dailyAmountUsd, 2);

        // Escalera de bonos: hitos cada 10 activas hasta 50 ($50, $100, $150, $200, $250)
        // Pagaderos al mes siguiente de alcanzar el hito (no repetir hitos ya liquidados)
        $milestoneRule = $rules['milestones'];
        $steps = is_array($milestoneRule['steps'] ?? null) ? $milestoneRule['steps'] : [];
        $alreadySettled = SaasSellerMilestoneSettlement::where('seller_id', $seller->id)
            ->pluck('milestone_number')
            ->map(static fn ($n): int => (int) $n)
            ->all();

        $milestoneBonuses = [];
        $milestoneTotalUsd = 0.0;

        if ($milestoneRule['enabled'] ?? true) {
            foreach ($steps as $index => $step) {
                $milestoneNumber = $index + 1;
                $requiredActive = (int) ($step['min_active_clients'] ?? ($milestoneNumber * 10));
                $bonusUsd = (float) ($step['bonus_usd'] ?? ($milestoneNumber * 50));

                if ($activeCount >= $requiredActive && !in_array($milestoneNumber, $alreadySettled, true)) {
                    $milestoneTotalUsd += $bonusUsd;
                    $milestoneBonuses[] = [
                        'milestone_number' => $milestoneNumber,
                        'min_active_clients' => $requiredActive,
                        'bonus_usd' => round($bonusUsd, 2),
                        'payable_period' => $periodStart->copy()->addMonthNoOverflow()->format('Y-m'),
                    ];
                }
            }
        }

        $closingTotalUsd = round((float) array_sum(array_column($closingItems, 'commission_usd')), 2);
        $recurringTotalUsd = round($recurringTotalUsd, 2);
        $milestoneTotalUsd = round($milestoneTotalUsd, 2);
        $grandTotalUsd = round($closingTotalUsd + $recurringTotalUsd + $viaticumTotalUsd + $milestoneTotalUsd, 2);

        return [
            'period' => $period,
            'seller' => [
                'id' => $seller->id,
                'code' => $seller->code,
                'name' => $seller->name,
                'email' => $seller->email,
                'phone' => $seller->phone,
            ],
            'summary' => [
                'active_clients_count' => $activeCount,
                'recurring_rate_pct' => $recurringRatePct,
                'recurring_upgraded' => $recurringRateInfo['applied_tier_min_clients'] !== null,
                'closings_count' => count($closingItems),
                'previous_month_closings_count' => $previousMonthClosingsCount,
                'closing_total_usd' => $closingTotalUsd,
                'recurring_total_usd' => $recurringTotalUsd,
                'viaticum_eligible' => $viaticumEligible,
                'is_first_month' => $isFirstMonth,
                'valid_route_days' => $validDaysCount,
                'max_viaticum_days_cap' => $maxDaysCap,
                'payable_viaticum_days' => $payableDays,
                'viaticum_daily_usd' => $dailyAmountUsd,
                'viaticum_total_usd' => $viaticumTotalUsd,
                'milestone_bonus_total_usd' => $milestoneTotalUsd,
                'grand_total_usd' => $grandTotalUsd,
            ],
            'closings' => $closingItems,
            'recurring' => $recurringItems,
            'suspended_clients' => $suspendedClients,
            'route_days' => $routeDays,
            'milestone_bonuses' => $milestoneBonuses,
        ];
    }

    /**
     * Cuenta la racha máxima de meses consecutivos en formato YYYY-MM.
     *
     * @param array<int, string> $sortedPeriods
     */
    protected function countMaxConsecutiveMonths(array $sortedPeriods): int
    {
        if (empty($sortedPeriods)) {
            return 0;
        }

        $maxStreak = 1;
        $currentStreak = 1;

        for ($i = 1; $i < count($sortedPeriods); $i++) {
            $prev = Carbon::createFromFormat('Y-m', $sortedPeriods[$i - 1])->startOfMonth();
            $curr = Carbon::createFromFormat('Y-m', $sortedPeriods[$i])->startOfMonth();

            if ($prev->addMonthNoOverflow()->format('Y-m') === $curr->format('Y-m')) {
                $currentStreak++;
                $maxStreak = max($maxStreak, $currentStreak);
            } else {
                $currentStreak = 1;
            }
        }

        return $maxStreak;
    }
}
