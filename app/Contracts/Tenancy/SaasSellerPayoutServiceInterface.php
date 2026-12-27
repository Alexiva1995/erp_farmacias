<?php

declare(strict_types=1);

namespace App\Contracts\Tenancy;

use App\Models\SaasSellerPayout;

interface SaasSellerPayoutServiceInterface
{
    /**
     * Listar historial paginado de liquidaciones (global o filtrado por vendedor).
     *
     * @param array<string, mixed> $filters
     * @return array{paginator: \Illuminate\Contracts\Pagination\LengthAwarePaginator, paid_total_usd: float}
     */
    public function getPaginatedPayouts(array $filters = [], int $perPage = 25): array;

    /**
     * Registrar una liquidación de comisiones, marcar comisiones como pagadas y contabilizar gasto/egreso.
     *
     * @param array<string, mixed> $data
     */
    public function createPayout(int $sellerId, array $data, ?int $paidBy = null): SaasSellerPayout;

    /**
     * Eliminar una liquidación, revertir gasto/egreso y reabrir las comisiones vinculadas.
     */
    public function deletePayout(int $sellerId, int $payoutId): bool;
}
