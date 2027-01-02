<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\SaasMetaAdMetric;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface SaasMetaAdMetricRepositoryInterface
{
    /**
     * Inserta o actualiza una métrica diaria de anuncio usando la llave única (date, ad_id).
     *
     * @param array<string, mixed> $attributes
     */
    public function upsertDailyMetric(string $date, string $adId, array $attributes): SaasMetaAdMetric;

    /**
     * Obtiene el resumen agregado del período seleccionado.
     *
     * @return array<string, float|int>
     */
    public function getPeriodTotals(string $from, string $to, ?string $campaignId = null): array;

    /**
     * Obtiene el rendimiento paginado agrupado por anuncio / video.
     */
    public function paginateByAd(string $from, string $to, int $perPage = 15, ?string $campaignId = null): LengthAwarePaginator;

    /**
     * Obtiene el rendimiento diario en el rango para construir el Scorecard Semanal y Rolling Forecast.
     *
     * @return Collection<int, object>
     */
    public function getDailySeries(string $from, string $to, ?string $campaignId = null): Collection;

    /**
     * Lista las campañas con actividad en el rango de fechas para el selector de filtro.
     *
     * @return Collection<int, object>
     */
    public function getCampaignOptions(string $from, string $to): Collection;

    /**
     * Obtiene las métricas más recientes en formato tabular para consumo MCP de solo lectura.
     *
     * @return Collection<int, SaasMetaAdMetric>
     */
    public function getRecentRows(string $from, string $to, int $limit = 100): Collection;
}
