<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\SaasMetaAdMetricRepositoryInterface;
use App\Models\SaasMetaAdMetric;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SaasMetaAdMetricRepository implements SaasMetaAdMetricRepositoryInterface
{
    /**
     * Inserta o actualiza de forma idempotente una métrica diaria por anuncio.
     *
     * @param array<string, mixed> $attributes
     */
    public function upsertDailyMetric(string $date, string $adId, array $attributes): SaasMetaAdMetric
    {
        return SaasMetaAdMetric::query()->updateOrCreate(
            [
                'date' => $date,
                'ad_id' => $adId,
            ],
            $attributes
        );
    }

    /**
     * Calcula los totales agregados de gasto y embudo en un rango de fechas.
     *
     * @return array<string, float|int>
     */
    public function getPeriodTotals(string $from, string $to, ?string $campaignId = null): array
    {
        $row = SaasMetaAdMetric::query()
            ->whereBetween('date', [$from, $to])
            ->when($campaignId !== null && $campaignId !== '', static fn ($q) => $q->where('campaign_id', $campaignId))
            ->selectRaw('
                COALESCE(SUM(spend_usd), 0) AS spend_usd,
                COALESCE(SUM(impressions), 0) AS impressions,
                COALESCE(SUM(reach), 0) AS reach,
                COALESCE(SUM(clicks), 0) AS clicks,
                COALESCE(SUM(video_plays), 0) AS video_plays,
                COALESCE(SUM(messaging_conversations_started), 0) AS messaging_conversations_started,
                COUNT(DISTINCT date) AS active_days
            ')
            ->first();

        return [
            'spend_usd' => round((float) ($row?->spend_usd ?? 0), 4),
            'impressions' => (int) ($row?->impressions ?? 0),
            'reach' => (int) ($row?->reach ?? 0),
            'clicks' => (int) ($row?->clicks ?? 0),
            'video_plays' => (int) ($row?->video_plays ?? 0),
            'messaging_conversations_started' => (int) ($row?->messaging_conversations_started ?? 0),
            'active_days' => (int) ($row?->active_days ?? 0),
        ];
    }

    /**
     * Obtiene el ranking paginado de rendimiento agrupado por anuncio / video.
     */
    public function paginateByAd(string $from, string $to, int $perPage = 15, ?string $campaignId = null): LengthAwarePaginator
    {
        $safePerPage = max(1, min(100, $perPage));

        return SaasMetaAdMetric::query()
            ->whereBetween('date', [$from, $to])
            ->when($campaignId !== null && $campaignId !== '', static fn ($q) => $q->where('campaign_id', $campaignId))
            ->select([
                'ad_id',
                DB::raw('MAX(ad_name) AS ad_name'),
                DB::raw('MAX(campaign_id) AS campaign_id'),
                DB::raw('MAX(campaign_name) AS campaign_name'),
                DB::raw('MAX(adset_id) AS adset_id'),
                DB::raw('MAX(adset_name) AS adset_name'),
                DB::raw('MAX(objective) AS objective'),
                DB::raw('SUM(spend_usd) AS spend_usd'),
                DB::raw('SUM(impressions) AS impressions'),
                DB::raw('SUM(reach) AS reach'),
                DB::raw('SUM(clicks) AS clicks'),
                DB::raw('SUM(video_plays) AS video_plays'),
                DB::raw('SUM(messaging_conversations_started) AS messaging_conversations_started'),
                DB::raw('COUNT(DISTINCT date) AS active_days'),
                DB::raw('MAX(date) AS last_date'),
            ])
            ->groupBy('ad_id')
            ->orderByDesc(DB::raw('SUM(messaging_conversations_started)'))
            ->orderBy(DB::raw('CASE WHEN SUM(messaging_conversations_started) > 0 THEN SUM(spend_usd) / SUM(messaging_conversations_started) ELSE 999999999 END'), 'asc')
            ->orderByDesc(DB::raw('SUM(spend_usd)'))
            ->paginate($safePerPage);
    }

    /**
     * Serie diaria agregada para Scorecard Semanal y Rolling Forecast.
     *
     * @return Collection<int, object>
     */
    public function getDailySeries(string $from, string $to, ?string $campaignId = null): Collection
    {
        return SaasMetaAdMetric::query()
            ->whereBetween('date', [$from, $to])
            ->when($campaignId !== null && $campaignId !== '', static fn ($q) => $q->where('campaign_id', $campaignId))
            ->select([
                'date',
                DB::raw('SUM(spend_usd) AS spend_usd'),
                DB::raw('SUM(impressions) AS impressions'),
                DB::raw('SUM(clicks) AS clicks'),
                DB::raw('SUM(video_plays) AS video_plays'),
                DB::raw('SUM(messaging_conversations_started) AS messaging_conversations_started'),
            ])
            ->groupBy('date')
            ->orderBy('date')
            ->get();
    }

    /**
     * Lista las campañas con métricas registradas en el período seleccionado.
     *
     * @return Collection<int, object>
     */
    public function getCampaignOptions(string $from, string $to): Collection
    {
        return SaasMetaAdMetric::query()
            ->whereBetween('date', [$from, $to])
            ->whereNotNull('campaign_id')
            ->select([
                'campaign_id',
                DB::raw('MAX(campaign_name) AS campaign_name'),
                DB::raw('SUM(spend_usd) AS spend_usd'),
                DB::raw('SUM(messaging_conversations_started) AS messaging_conversations_started'),
            ])
            ->groupBy('campaign_id')
            ->orderByDesc(DB::raw('SUM(spend_usd)'))
            ->get();
    }

    /**
     * Obtiene filas individuales de solo lectura limitadas para el puente MCP.
     *
     * @return Collection<int, SaasMetaAdMetric>
     */
    public function getRecentRows(string $from, string $to, int $limit = 100): Collection
    {
        $safeLimit = max(1, min(500, $limit));

        return SaasMetaAdMetric::query()
            ->select([
                'id',
                'date',
                'campaign_id',
                'campaign_name',
                'adset_id',
                'adset_name',
                'ad_id',
                'ad_name',
                'objective',
                'spend_usd',
                'impressions',
                'reach',
                'clicks',
                'video_plays',
                'messaging_conversations_started',
                'cost_per_conversation',
            ])
            ->whereBetween('date', [$from, $to])
            ->orderByDesc('date')
            ->orderByDesc('spend_usd')
            ->limit($safeLimit)
            ->get();
    }
}
