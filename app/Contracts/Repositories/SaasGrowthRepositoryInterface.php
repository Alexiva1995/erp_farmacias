<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\SaasMonthlySnapshot;
use App\Models\SaasRock;
use App\Models\SaasScorecardTarget;
use Illuminate\Database\Eloquent\Collection;

interface SaasGrowthRepositoryInterface
{
    /**
     * Lista las rocas trimestrales con filtro opcional por trimestre y estado.
     *
     * @param array<string, mixed> $filters
     * @return Collection<int, SaasRock>
     */
    public function listRocks(array $filters = []): Collection;

    /**
     * Crea una nueva roca trimestral EOS.
     *
     * @param array<string, mixed> $data
     */
    public function createRock(array $data): SaasRock;

    /**
     * Actualiza una roca trimestral existente.
     *
     * @param array<string, mixed> $data
     */
    public function updateRock(SaasRock $rock, array $data): SaasRock;

    /**
     * Obtiene una roca por ID o lanza excepción.
     */
    public function findRockOrFail(int $id): SaasRock;

    /**
     * Elimina lógicamente una roca trimestral.
     */
    public function deleteRock(SaasRock $rock): bool;

    /**
     * Lista las metas configurables del Scorecard Semanal ordenadas.
     *
     * @return Collection<int, SaasScorecardTarget>
     */
    public function listScorecardTargets(): Collection;

    /**
     * Actualiza los umbrales de una métrica del Scorecard Semanal.
     *
     * @param array<string, mixed> $data
     */
    public function updateScorecardTarget(SaasScorecardTarget $target, array $data): SaasScorecardTarget;

    /**
     * Obtiene una meta del Scorecard por metric_key.
     */
    public function findScorecardTargetByKey(string $metricKey): ?SaasScorecardTarget;

    /**
     * Lista snapshots mensuales ordenados cronológicamente descendente.
     *
     * @return Collection<int, SaasMonthlySnapshot>
     */
    public function listMonthlySnapshots(int $limit = 12): Collection;

    /**
     * Obtiene un snapshot mensual por período YYYY-MM.
     */
    public function findSnapshotByPeriod(string $period): ?SaasMonthlySnapshot;

    /**
     * Crea o actualiza un snapshot mensual para el período dado.
     *
     * @param array<string, mixed> $data
     */
    public function upsertMonthlySnapshot(string $period, array $data): SaasMonthlySnapshot;

    /**
     * Obtiene los últimos N snapshots cerrados reales.
     *
     * @return Collection<int, SaasMonthlySnapshot>
     */
    public function getLatestClosedSnapshots(int $limit = 3): Collection;
}
