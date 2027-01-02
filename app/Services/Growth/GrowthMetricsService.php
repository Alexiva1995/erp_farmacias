<?php

declare(strict_types=1);

namespace App\Services\Growth;

use App\Contracts\Repositories\SaasMetaAdMetricRepositoryInterface;
use App\Contracts\Repositories\SaasMetaIntegrationRepositoryInterface;
use App\Enums\SaasLeadStatusEnum;
use App\Models\SaasLead;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class GrowthMetricsService
{
    public function __construct(
        protected SaasMetaAdMetricRepositoryInterface $metricRepository,
        protected SaasMetaIntegrationRepositoryInterface $integrationRepository
    ) {
    }

    /**
     * Construye el paquete completo de métricas Growth: resumen, CPL, CAC real, Scorecard Semanal y Rolling Forecast.
     *
     * @return array<string, mixed>
     */
    public function getDashboardData(?string $from = null, ?string $to = null, int $perPage = 15, ?string $campaignId = null): array
    {
        $periodFrom = $from ? Carbon::parse($from)->toDateString() : Carbon::now()->startOfMonth()->toDateString();
        $periodTo = $to ? Carbon::parse($to)->toDateString() : Carbon::now()->endOfMonth()->toDateString();

        if ($periodFrom > $periodTo) {
            [$periodFrom, $periodTo] = [$periodTo, $periodFrom];
        }

        $normalizedCampaignId = $campaignId !== null && trim($campaignId) !== '' ? trim($campaignId) : null;

        $sourceKey = (string) config('meta_ads.lead_source_key', 'meta_ads');
        $totals = $this->metricRepository->getPeriodTotals($periodFrom, $periodTo, $normalizedCampaignId);
        $spendUsd = (float) $totals['spend_usd'];
        $conversations = (int) $totals['messaging_conversations_started'];

        $paidPharmaciesCount = $this->countPaidMetaAdsPharmacies($periodFrom, $periodTo, $sourceKey);
        $totalLeadsCount = $this->countMetaAdsLeads($periodFrom, $periodTo, $sourceKey);

        // Cálculo de CPL real y CAC real cruzando contra farmacias pagadas (status=cliente, source=meta_ads)
        $cplUsd = $conversations > 0 ? round($spendUsd / $conversations, 4) : 0.0;
        $cacUsd = $paidPharmaciesCount > 0 ? round($spendUsd / $paidPharmaciesCount, 4) : 0.0;

        // Carbon 3 retorna float en diffInDays(); convertir explícitamente a int por strict_types
        $daysInPeriod = max(1, (int) round(Carbon::parse($periodFrom)->startOfDay()->diffInDays(Carbon::parse($periodTo)->startOfDay())) + 1);
        $elapsedDays = $this->resolveElapsedDays($periodFrom, $periodTo);
        $avgDailySpendUsd = $elapsedDays > 0 ? round($spendUsd / $elapsedDays, 4) : 0.0;
        $avgDailyConversations = $elapsedDays > 0 ? round($conversations / $elapsedDays, 2) : 0.0;

        $dailySeries = $this->metricRepository->getDailySeries($periodFrom, $periodTo, $normalizedCampaignId);
        $scorecardWeekly = $this->buildWeeklyScorecard($dailySeries);
        $rollingForecast = $this->buildRollingForecast(
            $spendUsd,
            $conversations,
            $paidPharmaciesCount,
            $elapsedDays,
            $daysInPeriod
        );

        $adsPaginator = $this->metricRepository->paginateByAd($periodFrom, $periodTo, $perPage, $normalizedCampaignId);
        $campaigns = $this->metricRepository->getCampaignOptions($periodFrom, $periodTo)
            ->map(static fn (object $item): array => [
                'campaign_id' => (string) $item->campaign_id,
                'campaign_name' => (string) ($item->campaign_name ?: $item->campaign_id),
                'spend_usd' => round((float) ($item->spend_usd ?? 0), 2),
                'messaging_conversations_started' => (int) ($item->messaging_conversations_started ?? 0),
            ])
            ->values()
            ->all();

        $integration = $this->integrationRepository->findCentral();

        return [
            'period_from' => $periodFrom,
            'period_to' => $periodTo,
            'selected_campaign_id' => $normalizedCampaignId,
            'campaigns' => $campaigns,
            'source_key' => $sourceKey,
            'meta_ads_enabled' => (bool) ($integration?->meta_ads_enabled ?? false),
            'last_synced_at' => $integration?->last_synced_at?->toIso8601String(),
            'last_sync_status' => $integration?->last_sync_status,
            'last_sync_error' => $integration?->last_sync_error,
            'summary' => [
                'spend_usd' => round($spendUsd, 2),
                'avg_daily_spend_usd' => round($avgDailySpendUsd, 2),
                'impressions' => (int) $totals['impressions'],
                'reach' => (int) $totals['reach'],
                'clicks' => (int) $totals['clicks'],
                'video_plays' => (int) $totals['video_plays'],
                'messaging_conversations_started' => $conversations,
                'cpl_usd' => round($cplUsd, 2),
                'leads_meta_ads_count' => $totalLeadsCount,
                'paid_pharmacies_count' => $paidPharmaciesCount,
                'cac_usd' => round($cacUsd, 2),
                'active_days' => (int) $totals['active_days'],
                'elapsed_days' => $elapsedDays,
                'days_in_period' => $daysInPeriod,
                'avg_daily_conversations' => $avgDailyConversations,
            ],
            'scorecard_weekly' => $scorecardWeekly,
            'rolling_forecast' => $rollingForecast,
            'ads_paginator' => $adsPaginator,
        ];
    }

    /**
     * Genera un snapshot de solo lectura para consumo externo vía agente IA / MCP.
     *
     * @return array<string, mixed>
     */
    public function getReadOnlyMcpSnapshot(?string $from = null, ?string $to = null, int $limit = 100): array
    {
        $dashboard = $this->getDashboardData($from, $to, min(50, max(1, $limit)));
        $recentRows = $this->metricRepository->getRecentRows(
            (string) $dashboard['period_from'],
            (string) $dashboard['period_to'],
            $limit
        );

        /** @var LengthAwarePaginator $adsPaginator */
        $adsPaginator = $dashboard['ads_paginator'];

        return [
            'period_from' => $dashboard['period_from'],
            'period_to' => $dashboard['period_to'],
            'source_key' => $dashboard['source_key'],
            'summary' => $dashboard['summary'],
            'scorecard_weekly' => $dashboard['scorecard_weekly'],
            'rolling_forecast' => $dashboard['rolling_forecast'],
            'top_ads' => $adsPaginator->items(),
            'daily_rows' => $recentRows->values()->all(),
        ];
    }

    /**
     * Cuenta las farmacias pagadas (status=cliente) atribuidas a meta_ads en el período.
     */
    protected function countPaidMetaAdsPharmacies(string $from, string $to, string $sourceKey): int
    {
        return SaasLead::query()
            ->where('source', $sourceKey)
            ->where('status', SaasLeadStatusEnum::CLIENTE->value)
            ->whereBetween('created_at', [
                Carbon::parse($from)->startOfDay(),
                Carbon::parse($to)->endOfDay(),
            ])
            ->count();
    }

    /**
     * Cuenta el total de prospectos registrados con source=meta_ads en el período.
     */
    protected function countMetaAdsLeads(string $from, string $to, string $sourceKey): int
    {
        return SaasLead::query()
            ->where('source', $sourceKey)
            ->whereBetween('created_at', [
                Carbon::parse($from)->startOfDay(),
                Carbon::parse($to)->endOfDay(),
            ])
            ->count();
    }

    /**
     * Determina cuántos días han transcurrido dentro del período (tope en hoy si el rango es el mes en curso).
     */
    protected function resolveElapsedDays(string $from, string $to): int
    {
        $start = Carbon::parse($from)->startOfDay();
        $end = Carbon::parse($to)->startOfDay();
        $today = Carbon::today();

        if ($start->greaterThan($today)) {
            return 0;
        }

        $effectiveEnd = $end->greaterThan($today) ? $today : $end;

        // Carbon 3 retorna float en diffInDays(); convertir explícitamente a int por strict_types
        return max(1, (int) round($start->diffInDays($effectiveEnd)) + 1);
    }

    /**
     * Agrupa la serie diaria en semanas ISO para alimentar el Scorecard Semanal.
     *
     * @param Collection<int, object> $dailySeries
     * @return array<int, array<string, mixed>>
     */
    protected function buildWeeklyScorecard(Collection $dailySeries): array
    {
        $grouped = [];

        foreach ($dailySeries as $row) {
            $date = Carbon::parse((string) $row->date);
            $weekKey = $date->isoWeekYear() . '-W' . str_pad((string) $date->isoWeek(), 2, '0', STR_PAD_LEFT);

            if (!isset($grouped[$weekKey])) {
                $grouped[$weekKey] = [
                    'week' => $weekKey,
                    'week_start' => $date->copy()->startOfWeek()->toDateString(),
                    'week_end' => $date->copy()->endOfWeek()->toDateString(),
                    'spend_usd' => 0.0,
                    'impressions' => 0,
                    'clicks' => 0,
                    'video_plays' => 0,
                    'messaging_conversations_started' => 0,
                ];
            }

            $grouped[$weekKey]['spend_usd'] += (float) $row->spend_usd;
            $grouped[$weekKey]['impressions'] += (int) $row->impressions;
            $grouped[$weekKey]['clicks'] += (int) $row->clicks;
            $grouped[$weekKey]['video_plays'] += (int) $row->video_plays;
            $grouped[$weekKey]['messaging_conversations_started'] += (int) $row->messaging_conversations_started;
        }

        return array_values(array_map(static function (array $week): array {
            $spend = round($week['spend_usd'], 2);
            $conversations = $week['messaging_conversations_started'];
            $week['spend_usd'] = $spend;
            $week['cpl_usd'] = $conversations > 0 ? round($spend / $conversations, 2) : 0.0;

            return $week;
        }, $grouped));
    }

    /**
     * Proyecta el cierre del período en curso usando el ritmo diario promedio real (Rolling Forecast).
     *
     * @return array<string, float|int>
     */
    protected function buildRollingForecast(
        float $spendUsd,
        int $conversations,
        int $paidPharmaciesCount,
        int $elapsedDays,
        int $daysInPeriod
    ): array {
        $runRateMultiplier = $elapsedDays > 0 ? ($daysInPeriod / $elapsedDays) : 0.0;
        $projectedSpend = round($spendUsd * $runRateMultiplier, 2);
        $projectedConversations = (int) round($conversations * $runRateMultiplier);
        $projectedPaidPharmacies = (int) round($paidPharmaciesCount * $runRateMultiplier);

        $projectedCpl = $projectedConversations > 0
            ? round($projectedSpend / $projectedConversations, 2)
            : 0.0;
        $projectedCac = $projectedPaidPharmacies > 0
            ? round($projectedSpend / $projectedPaidPharmacies, 2)
            : 0.0;

        return [
            'elapsed_days' => $elapsedDays,
            'days_in_period' => $daysInPeriod,
            'remaining_days' => max(0, $daysInPeriod - $elapsedDays),
            'projected_spend_usd' => $projectedSpend,
            'projected_conversations' => $projectedConversations,
            'projected_paid_pharmacies' => $projectedPaidPharmacies,
            'projected_cpl_usd' => $projectedCpl,
            'projected_cac_usd' => $projectedCac,
        ];
    }
}
