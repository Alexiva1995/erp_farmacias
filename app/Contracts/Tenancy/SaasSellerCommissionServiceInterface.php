<?php

declare(strict_types=1);

namespace App\Contracts\Tenancy;

use Carbon\Carbon;

interface SaasSellerCommissionServiceInterface
{
    /**
     * Genera de forma idempotente todas las comisiones pendientes (históricas y actuales)
     * para un vendedor específico o para todos los vendedores.
     * Si $recalculate es true, corrige también las comisiones ya generadas no pagadas.
     *
     * @return array{sellers_processed: int, commissions_created: int, commissions_updated: int, total_generated_usd: float}
     */
    public function generatePendingCommissions(?int $sellerId = null, bool $recalculate = false): array;

    /**
     * Ejecuta el cierre mensual del día 5: genera pendientes faltantes y marca las comisiones
     * del ciclo cerrado como listas para liquidación (closed_for_payout).
     *
     * @return array{cutoff_date: string, generated: array<string, mixed>, closed_count: int, closed_total_usd: float}
     */
    public function runMonthlyCutoff(?Carbon $referenceDate = null): array;

    /**
     * Obtiene el desglose paginado de comisiones pendientes por cobrar de un vendedor.
     *
     * @param array<string, mixed> $filters
     * @return array{seller: array<string, mixed>, summary: array<string, mixed>, paginator: \Illuminate\Contracts\Pagination\LengthAwarePaginator}
     */
    public function getPendingForSeller(int $sellerId, array $filters = [], int $perPage = 25): array;

    /**
     * Obtiene la wallet del vendedor autenticado (saldos + historial paginado de comisiones).
     *
     * @param array<string, mixed> $filters
     * @return array{seller: array<string, mixed>, summary: array<string, mixed>, paginator: \Illuminate\Contracts\Pagination\LengthAwarePaginator}
     */
    public function getWalletForSeller(int $sellerId, array $filters = [], int $perPage = 25): array;

    /**
     * Calcula la próxima fecha de corte (día 5 del mes vigente o siguiente).
     */
    public function resolveNextCutoffDate(?Carbon $from = null): string;
}
