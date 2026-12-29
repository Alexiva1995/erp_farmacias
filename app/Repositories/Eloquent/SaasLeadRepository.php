<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\SaasLeadRepositoryInterface;
use App\Enums\SaasLeadStatusEnum;
use App\Models\SaasLead;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class SaasLeadRepository implements SaasLeadRepositoryInterface
{
    /**
     * Columnas permitidas para ordenamiento server-side.
     *
     * @var array<int, string>
     */
    private const ALLOWED_SORTS = [
        'id',
        'pharmacy_name',
        'owner_name',
        'phone',
        'channel',
        'status',
        'next_follow_up_at',
        'created_at',
        'updated_at',
    ];

    /**
     * Columnas explícitas seleccionadas en listados y exportaciones.
     *
     * @var array<int, string>
     */
    private const SELECT_COLUMNS = [
        'id',
        'pharmacy_name',
        'owner_name',
        'phone',
        'phone_normalized',
        'channel',
        'status',
        'next_follow_up_at',
        'seller_id',
        'converted_tenant_id',
        'notes',
        'current_system',
        'main_pain_point',
        'main_objection',
        'demo_scheduled_at',
        'source',
        'created_at',
        'updated_at',
    ];

    public function paginate(array $filters, int $perPage = 25, string $sortBy = 'created_at', string $sortDir = 'desc'): LengthAwarePaginator
    {
        $column = in_array($sortBy, self::ALLOWED_SORTS, true) ? $sortBy : 'created_at';
        $direction = strtolower($sortDir) === 'asc' ? 'asc' : 'desc';

        return $this->buildFilteredQuery($filters)
            ->orderBy($column, $direction)
            ->orderBy('id', 'desc')
            ->paginate($perPage);
    }

    public function getForExport(array $filters): Collection
    {
        return $this->buildFilteredQuery($filters)
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->limit(5000)
            ->get();
    }

    public function getMetrics(?int $sellerId = null): array
    {
        $today = Carbon::today()->toDateString();

        $baseQuery = SaasLead::query();
        if ($sellerId !== null) {
            $baseQuery->where('seller_id', $sellerId);
        }

        $totals = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $followUpPending = (clone $baseQuery)
            ->whereNotNull('next_follow_up_at')
            ->whereDate('next_follow_up_at', '<=', $today)
            ->where('status', '!=', SaasLeadStatusEnum::PAYING->value)
            ->count();

        $contacted = (int) ($totals[SaasLeadStatusEnum::CONTACTED->value] ?? 0);
        $demo = (int) ($totals[SaasLeadStatusEnum::DEMO->value] ?? 0);
        $installed = (int) ($totals[SaasLeadStatusEnum::INSTALLED->value] ?? 0);
        $paying = (int) ($totals[SaasLeadStatusEnum::PAYING->value] ?? 0);

        return [
            'total' => $contacted + $demo + $installed + $paying,
            'contacted' => $contacted,
            'demo' => $demo,
            'installed' => $installed,
            'paying' => $paying,
            'follow_up_due' => $followUpPending,
        ];
    }

    public function findById(int $id): ?SaasLead
    {
        return SaasLead::query()
            ->select(self::SELECT_COLUMNS)
            ->with(['seller:id,name,code'])
            ->find($id);
    }

    public function findByNormalizedPhone(string $phoneNormalized): ?SaasLead
    {
        return SaasLead::query()
            ->select(self::SELECT_COLUMNS)
            ->where('phone_normalized', $phoneNormalized)
            ->first();
    }

    public function create(array $data): SaasLead
    {
        $lead = SaasLead::query()->create($data);

        return $lead->load(['seller:id,name,code']);
    }

    public function update(SaasLead $lead, array $data): SaasLead
    {
        $lead->update($data);

        return $lead->refresh()->load(['seller:id,name,code']);
    }

    public function delete(SaasLead $lead): bool
    {
        return (bool) $lead->delete();
    }

    /**
     * Construye la consulta base aplicando filtros comunes sin N+1.
     *
     * @param array<string, mixed> $filters
     */
    protected function buildFilteredQuery(array $filters): Builder
    {
        $query = SaasLead::query()
            ->select(self::SELECT_COLUMNS)
            ->with(['seller:id,name,code']);

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $normalizedSearch = preg_replace('/\D+/', '', $search) ?? '';
            $query->where(static function (Builder $sub) use ($search, $normalizedSearch): void {
                $like = '%' . $search . '%';
                $sub->where('pharmacy_name', 'like', $like)
                    ->orWhere('owner_name', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('notes', 'like', $like);

                if ($normalizedSearch !== '') {
                    $sub->orWhere('phone_normalized', 'like', '%' . $normalizedSearch . '%');
                }
            });
        }

        $channel = trim((string) ($filters['channel'] ?? ''));
        if ($channel !== '' && $channel !== 'all') {
            $query->where('channel', $channel);
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $followUp = trim((string) ($filters['follow_up'] ?? ''));
        if ($followUp === 'due') {
            $query->whereNotNull('next_follow_up_at')
                ->whereDate('next_follow_up_at', '<=', Carbon::today()->toDateString())
                ->where('status', '!=', SaasLeadStatusEnum::PAYING->value);
        } elseif ($followUp === 'scheduled') {
            $query->whereNotNull('next_follow_up_at');
        } elseif ($followUp === 'missing') {
            $query->whereNull('next_follow_up_at');
        }

        if (isset($filters['seller_id']) && $filters['seller_id'] !== '' && $filters['seller_id'] !== 'all') {
            $query->where('seller_id', (int) $filters['seller_id']);
        }

        return $query;
    }
}
