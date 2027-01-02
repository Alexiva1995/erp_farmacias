<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\SaasGrowthRepositoryInterface;
use App\Models\SaasMonthlySnapshot;
use App\Models\SaasRock;
use App\Models\SaasScorecardTarget;
use Illuminate\Database\Eloquent\Collection;

class SaasGrowthRepository implements SaasGrowthRepositoryInterface
{
    /**
     * @inheritDoc
     */
    public function listRocks(array $filters = []): Collection
    {
        return SaasRock::query()
            ->select([
                'id',
                'title',
                'description',
                'quarter',
                'owner_name',
                'owner_user_id',
                'due_date',
                'status',
                'progress_pct',
                'notes',
                'created_at',
                'updated_at',
            ])
            ->when(!empty($filters['quarter']), static function ($q) use ($filters): void {
                $q->where('quarter', (string) $filters['quarter']);
            })
            ->when(!empty($filters['status']), static function ($q) use ($filters): void {
                $q->where('status', (string) $filters['status']);
            })
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * @inheritDoc
     */
    public function createRock(array $data): SaasRock
    {
        return SaasRock::create($data);
    }

    /**
     * @inheritDoc
     */
    public function updateRock(SaasRock $rock, array $data): SaasRock
    {
        $rock->fill($data);
        $rock->save();

        return $rock->fresh();
    }

    /**
     * @inheritDoc
     */
    public function findRockOrFail(int $id): SaasRock
    {
        return SaasRock::findOrFail($id);
    }

    /**
     * @inheritDoc
     */
    public function deleteRock(SaasRock $rock): bool
    {
        return (bool) $rock->delete();
    }

    /**
     * @inheritDoc
     */
    public function listScorecardTargets(): Collection
    {
        return SaasScorecardTarget::query()
            ->select([
                'id',
                'metric_key',
                'label',
                'unit',
                'target_value',
                'warning_value',
                'direction',
                'sort_order',
                'updated_at',
            ])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * @inheritDoc
     */
    public function updateScorecardTarget(SaasScorecardTarget $target, array $data): SaasScorecardTarget
    {
        $target->fill($data);
        $target->save();

        return $target->fresh();
    }

    /**
     * @inheritDoc
     */
    public function findScorecardTargetByKey(string $metricKey): ?SaasScorecardTarget
    {
        return SaasScorecardTarget::where('metric_key', $metricKey)->first();
    }

    /**
     * @inheritDoc
     */
    public function listMonthlySnapshots(int $limit = 12): Collection
    {
        return SaasMonthlySnapshot::query()
            ->select([
                'id',
                'period',
                'active_start',
                'new_from_ads',
                'new_from_reps',
                'new_organic',
                'churned',
                'active_end',
                'mrr_real_usd',
                'collected_real_usd',
                'meta_ads_spend_usd',
                'reps_cost_usd',
                'fixed_costs_usd',
                'net_cashflow_usd',
                'leads_ads_count',
                'cpl_real_usd',
                'cac_real_usd',
                'churn_rate_pct',
                'is_closed',
                'closed_at',
                'closed_by',
                'notes',
                'updated_at',
            ])
            ->orderByDesc('period')
            ->limit(max(1, min(60, $limit)))
            ->get();
    }

    /**
     * @inheritDoc
     */
    public function findSnapshotByPeriod(string $period): ?SaasMonthlySnapshot
    {
        return SaasMonthlySnapshot::where('period', $period)->first();
    }

    /**
     * @inheritDoc
     */
    public function upsertMonthlySnapshot(string $period, array $data): SaasMonthlySnapshot
    {
        return SaasMonthlySnapshot::updateOrCreate(
            ['period' => $period],
            $data
        );
    }

    /**
     * @inheritDoc
     */
    public function getLatestClosedSnapshots(int $limit = 3): Collection
    {
        return SaasMonthlySnapshot::query()
            ->where('is_closed', true)
            ->orderByDesc('period')
            ->limit(max(1, min(12, $limit)))
            ->get();
    }
}
