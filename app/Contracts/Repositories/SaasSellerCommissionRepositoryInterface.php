<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface SaasSellerCommissionRepositoryInterface
{
    /**
     * Paginar comisiones individuales de un vendedor con filtros opcionales.
     *
     * @param array<string, mixed> $filters
     */
    public function paginateForSeller(int $sellerId, array $filters = [], int $perPage = 25): LengthAwarePaginator;

    /**
     * Obtener resumen agregado de saldos (pendiente, corte día 5, en curso, pagado) de un vendedor.
     *
     * @return array{total_pending_usd: float, ready_for_payout_usd: float, in_progress_usd: float, paid_total_usd: float, unpaid_count: int}
     */
    public function getSummaryForSeller(int $sellerId): array;

    /**
     * Obtener totales pendientes por liquidar agrupados por seller_id en una sola consulta.
     *
     * @param array<int, int> $sellerIds
     * @return array<int, float>
     */
    public function getUnpaidTotalsBySellerIds(array $sellerIds): array;

    /**
     * Paginar historial global de liquidaciones (payouts) con filtros y suma total del filtro.
     *
     * @param array<string, mixed> $filters
     * @return array{paginator: LengthAwarePaginator, paid_total_usd: float}
     */
    public function paginatePayouts(array $filters = [], int $perPage = 25): array;
}
