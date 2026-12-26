<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Enums\SaasCommissionTypeEnum;
use App\Models\SaasSeller;

class SaasCommercialCompensationService
{
    public function __construct(
        protected SaasSettingsService $settingsService
    ) {}

    /**
     * Estructura base de reglas de compensación comercial cuando no hay configuración guardada.
     *
     * @return array<string, mixed>
     */
    public static function defaultRules(): array
    {
        return [
            'closing' => [
                'enabled' => true,
                'type' => 'percentage', // 'percentage' | 'fixed'
                'value' => 50.0,
                'applies_to' => 'first_paid_month',
            ],
            'recurring' => [
                'enabled' => true,
                'base_rate_percent' => 15.0,
                'tiers' => [
                    [
                        'min_active_clients' => 20,
                        'rate_percent' => 20.0,
                    ],
                ],
            ],
            'milestones' => [
                'enabled' => true,
                'every_n_active_clients' => 10,
                'bonus_usd' => 100.0,
                'bonus_mode' => 'per_milestone', // 'per_milestone' | 'cumulative'
                'max_milestones' => null,
            ],
            'per_diem' => [
                'enabled' => false,
                'daily_amount_usd' => 0.0,
                'min_validated_visits' => 5,
                'min_active_clients_to_activate' => 0,
                'activation_condition' => 'Con al menos el mínimo de visitas validadas en la jornada.',
            ],
        ];
    }

    /**
     * Obtiene las reglas globales vigentes desde saas_settings (o fallback estándar).
     *
     * @return array<string, mixed>
     */
    public function getGlobalRules(): array
    {
        $stored = $this->settingsService->commercialCompensationRules();

        return $this->normalizeRules(is_array($stored) ? $stored : [], self::defaultRules());
    }

    /**
     * Guarda las reglas globales de compensación comercial en saas_settings.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateGlobalRules(array $input, ?int $updatedBy = null): array
    {
        $normalized = $this->normalizeRules($input, $this->getGlobalRules());
        $this->settingsService->update([
            'commercial_compensation_rules' => $normalized,
        ], $updatedBy);

        return $normalized;
    }

    /**
     * Resuelve las reglas efectivas para un vendedor (override propio sobre defaults globales).
     *
     * @return array{effective_rules: array<string, mixed>, has_custom_override: bool, global_rules: array<string, mixed>}
     */
    public function resolveForSeller(SaasSeller $seller): array
    {
        $globalRules = $this->getGlobalRules();
        $custom = is_array($seller->compensation_rules) ? $seller->compensation_rules : null;
        $hasOverride = !empty($custom);

        return [
            'effective_rules' => $hasOverride ? $this->normalizeRules($custom, $globalRules) : $globalRules,
            'has_custom_override' => $hasOverride,
            'global_rules' => $globalRules,
        ];
    }

    /**
     * Normaliza y sanitiza una estructura de reglas de compensación comercial.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $base
     * @return array<string, mixed>
     */
    public function normalizeRules(array $input, ?array $base = null): array
    {
        $defaults = $base ?? self::defaultRules();

        $closingIn = is_array($input['closing'] ?? null) ? $input['closing'] : [];
        $recurringIn = is_array($input['recurring'] ?? null) ? $input['recurring'] : [];
        $milestonesIn = is_array($input['milestones'] ?? null) ? $input['milestones'] : [];
        $perDiemIn = is_array($input['per_diem'] ?? null) ? $input['per_diem'] : [];

        $closingType = (string) ($closingIn['type'] ?? $defaults['closing']['type'] ?? 'percentage');
        if (!in_array($closingType, ['percentage', 'fixed'], true)) {
            $closingType = 'percentage';
        }

        $tiersRaw = array_key_exists('tiers', $recurringIn) && is_array($recurringIn['tiers'])
            ? $recurringIn['tiers']
            : (is_array($defaults['recurring']['tiers'] ?? null) ? $defaults['recurring']['tiers'] : []);

        $tiers = [];
        foreach ($tiersRaw as $tier) {
            if (!is_array($tier)) {
                continue;
            }
            $minClients = max(1, (int) ($tier['min_active_clients'] ?? 0));
            $ratePercent = max(0.0, min(100.0, round((float) ($tier['rate_percent'] ?? 0), 2)));
            $tiers[] = [
                'min_active_clients' => $minClients,
                'rate_percent' => $ratePercent,
            ];
        }

        usort($tiers, static fn (array $a, array $b): int => $a['min_active_clients'] <=> $b['min_active_clients']);

        $bonusMode = (string) ($milestonesIn['bonus_mode'] ?? $defaults['milestones']['bonus_mode'] ?? 'per_milestone');
        if (!in_array($bonusMode, ['per_milestone', 'cumulative'], true)) {
            $bonusMode = 'per_milestone';
        }

        $maxMilestonesRaw = $milestonesIn['max_milestones'] ?? $defaults['milestones']['max_milestones'] ?? null;
        $maxMilestones = ($maxMilestonesRaw === null || $maxMilestonesRaw === '')
            ? null
            : max(1, (int) $maxMilestonesRaw);

        $closingValue = max(0.0, round((float) ($closingIn['value'] ?? $defaults['closing']['value'] ?? 0), 2));
        if ($closingType === 'percentage') {
            $closingValue = min(100.0, $closingValue);
        }

        return [
            'closing' => [
                'enabled' => (bool) ($closingIn['enabled'] ?? $defaults['closing']['enabled'] ?? true),
                'type' => $closingType,
                'value' => $closingValue,
                'applies_to' => 'first_paid_month',
            ],
            'recurring' => [
                'enabled' => (bool) ($recurringIn['enabled'] ?? $defaults['recurring']['enabled'] ?? true),
                'base_rate_percent' => max(0.0, min(100.0, round((float) ($recurringIn['base_rate_percent'] ?? $defaults['recurring']['base_rate_percent'] ?? 15), 2))),
                'tiers' => $tiers,
            ],
            'milestones' => [
                'enabled' => (bool) ($milestonesIn['enabled'] ?? $defaults['milestones']['enabled'] ?? true),
                'every_n_active_clients' => max(1, (int) ($milestonesIn['every_n_active_clients'] ?? $defaults['milestones']['every_n_active_clients'] ?? 10)),
                'bonus_usd' => max(0.0, round((float) ($milestonesIn['bonus_usd'] ?? $defaults['milestones']['bonus_usd'] ?? 0), 2)),
                'bonus_mode' => $bonusMode,
                'max_milestones' => $maxMilestones,
            ],
            'per_diem' => [
                'enabled' => (bool) ($perDiemIn['enabled'] ?? $defaults['per_diem']['enabled'] ?? false),
                'daily_amount_usd' => max(0.0, round((float) ($perDiemIn['daily_amount_usd'] ?? $defaults['per_diem']['daily_amount_usd'] ?? 0), 2)),
                'min_validated_visits' => max(0, (int) ($perDiemIn['min_validated_visits'] ?? $defaults['per_diem']['min_validated_visits'] ?? 0)),
                'min_active_clients_to_activate' => max(0, (int) ($perDiemIn['min_active_clients_to_activate'] ?? $defaults['per_diem']['min_active_clients_to_activate'] ?? 0)),
                'activation_condition' => trim((string) ($perDiemIn['activation_condition'] ?? $defaults['per_diem']['activation_condition'] ?? '')),
            ],
        ];
    }

    /**
     * Determina la tasa recurrente aplicable según la cantidad de clientes activos.
     *
     * @param array<string, mixed> $recurringRules
     * @return array{rate_percent: float, applied_tier_min_clients: int|null}
     */
    public function resolveRecurringRate(array $recurringRules, int $activeClientsCount): array
    {
        $rate = (float) ($recurringRules['base_rate_percent'] ?? 0.0);
        $appliedMin = null;

        $tiers = is_array($recurringRules['tiers'] ?? null) ? $recurringRules['tiers'] : [];
        foreach ($tiers as $tier) {
            $minClients = (int) ($tier['min_active_clients'] ?? 0);
            if ($minClients > 0 && $activeClientsCount >= $minClients) {
                $rate = (float) ($tier['rate_percent'] ?? $rate);
                $appliedMin = $minClients;
            }
        }

        return [
            'rate_percent' => round($rate, 2),
            'applied_tier_min_clients' => $appliedMin,
        ];
    }

    /**
     * Calcula una estimación trazable de compensación para un vendedor y métricas del período.
     *
     * @param array<string, mixed> $metrics
     * @return array<string, mixed>
     */
    public function estimateForSeller(SaasSeller $seller, array $metrics): array
    {
        $resolved = $this->resolveForSeller($seller);
        $rules = $resolved['effective_rules'];

        $activeClients = max(0, (int) ($metrics['active_clients_count'] ?? 0));
        $totalCollectedUsd = max(0.0, (float) ($metrics['total_collected_usd'] ?? 0.0));
        $firstMonthCollectedUsd = max(0.0, (float) ($metrics['first_month_collected_usd'] ?? 0.0));
        $recurringCollectedUsd = max(0.0, (float) ($metrics['recurring_collected_usd'] ?? $totalCollectedUsd));
        $newClientsCount = max(0, (int) ($metrics['new_clients_count'] ?? 0));
        $validatedRouteDays = max(0, (int) ($metrics['validated_route_days'] ?? 0));

        // 1. Cierre inicial
        $closingUsd = 0.0;
        if (!empty($rules['closing']['enabled'])) {
            $closingUsd = ($rules['closing']['type'] ?? 'percentage') === 'fixed'
                ? round($newClientsCount * (float) ($rules['closing']['value'] ?? 0), 2)
                : round($firstMonthCollectedUsd * ((float) ($rules['closing']['value'] ?? 0) / 100), 2);
        }

        // 2. Recurrente escalonada por cartera activa
        $recurringRateInfo = $this->resolveRecurringRate((array) ($rules['recurring'] ?? []), $activeClients);
        $recurringUsd = 0.0;
        if (!empty($rules['recurring']['enabled'])) {
            $recurringUsd = round($recurringCollectedUsd * ($recurringRateInfo['rate_percent'] / 100), 2);
        }

        // 3. Bonos por hitos de cartera activa (evitando doble pago de hitos ya liquidados)
        $milestonesReached = 0;
        $alreadySettledNumbers = array_values(array_unique(array_map(
            'intval',
            is_array($metrics['already_settled_milestones'] ?? null) ? $metrics['already_settled_milestones'] : []
        )));
        $newMilestonesToPay = [];
        $milestoneBonusUsd = 0.0;
        if (!empty($rules['milestones']['enabled'])) {
            $everyN = max(1, (int) ($rules['milestones']['every_n_active_clients'] ?? 10));
            $milestonesReached = intdiv($activeClients, $everyN);
            $maxMilestones = $rules['milestones']['max_milestones'] ?? null;
            if ($maxMilestones !== null) {
                $milestonesReached = min($milestonesReached, (int) $maxMilestones);
            }
            $bonusUnit = (float) ($rules['milestones']['bonus_usd'] ?? 0);
            $isCumulative = ($rules['milestones']['bonus_mode'] ?? 'per_milestone') === 'cumulative';

            for ($m = 1; $m <= $milestonesReached; $m++) {
                if (in_array($m, $alreadySettledNumbers, true)) {
                    continue;
                }
                $newMilestonesToPay[] = $m;
                $milestoneBonusUsd += $isCumulative ? ($bonusUnit * $m) : $bonusUnit;
            }
            $milestoneBonusUsd = round($milestoneBonusUsd, 2);
        }

        // 4. Viáticos por día de ruta validado
        $perDiemMinClients = (int) ($rules['per_diem']['min_active_clients_to_activate'] ?? 0);
        $perDiemEligible = !empty($rules['per_diem']['enabled']) && $activeClients >= $perDiemMinClients;
        $perDiemUsd = $perDiemEligible
            ? round($validatedRouteDays * (float) ($rules['per_diem']['daily_amount_usd'] ?? 0), 2)
            : 0.0;

        $allianceTotalUsd = round($closingUsd + $recurringUsd + $milestoneBonusUsd + $perDiemUsd, 2);

        // Esquema legado (percentage / fixed) para total retrocompatibilidad
        $commissionType = SaasCommissionTypeEnum::tryFrom((string) $seller->commission_type)
            ?? SaasCommissionTypeEnum::PERCENTAGE;

        $legacyTotalUsd = match ($commissionType) {
            SaasCommissionTypeEnum::FIXED => round((float) ($seller->commission_value ?? 0), 2),
            SaasCommissionTypeEnum::PERCENTAGE => round($totalCollectedUsd * ((float) ($seller->commission_value ?? 0) / 100), 2),
            SaasCommissionTypeEnum::TIERED_PORTFOLIO => $allianceTotalUsd,
        };

        return [
            'commission_type' => $commissionType->value,
            'commission_type_label' => $commissionType->label(),
            'has_custom_override' => $resolved['has_custom_override'],
            'effective_rules' => $rules,
            'estimated_total_usd' => $legacyTotalUsd,
            'effective_total_usd' => $legacyTotalUsd,
            'alliance_breakdown' => [
                'closing_commission_usd' => $closingUsd,
                'recurring_commission_usd' => $recurringUsd,
                'recurring_rate_percent' => $recurringRateInfo['rate_percent'],
                'applied_tier_min_clients' => $recurringRateInfo['applied_tier_min_clients'],
                'milestones_reached' => $milestonesReached,
                'already_settled_milestones' => $alreadySettledNumbers,
                'new_milestones_to_pay' => $newMilestonesToPay,
                'milestone_bonus_usd' => $milestoneBonusUsd,
                'per_diem_eligible' => $perDiemEligible,
                'validated_route_days' => $validatedRouteDays,
                'per_diem_usd' => $perDiemUsd,
                'alliance_total_usd' => $allianceTotalUsd,
            ],
        ];
    }
}
