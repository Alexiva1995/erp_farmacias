<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\SaasLeadRepositoryInterface;
use App\Enums\SaasLeadStatusEnum;
use App\Models\SaasLead;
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
        'priority',
        'chain',
        'city',
        'state_name',
        'last_contact_at',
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
        'external_id',
        'pharmacy_name',
        'owner_name',
        'legal_representative',
        'phone',
        'phone_normalized',
        'phone_secondary',
        'whatsapp',
        'email',
        'rif',
        'business_type',
        'category',
        'chain',
        'state_name',
        'city',
        'city_key',
        'zone',
        'region',
        'address',
        'google_maps_url',
        'channel',
        'status',
        'priority',
        'next_follow_up_at',
        'last_contact_at',
        'manually_edited_at',
        'seller_id',
        'converted_tenant_id',
        'notes',
        'extra',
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

        $query = $this->buildFilteredQuery($filters);

        // Prioridad: alta > media > baja (no alfabético)
        if ($column === 'priority') {
            $query->orderByRaw(
                "FIELD(priority, 'alta', 'media', 'baja') " . ($direction === 'asc' ? 'asc' : 'desc')
            );
        } else {
            $query->orderBy($column, $direction);
        }

        return $query->orderBy('id', 'desc')->paginate($perPage);
    }

    public function getForExport(array $filters): Collection
    {
        return $this->buildFilteredQuery($filters)
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->limit(10000)
            ->get();
    }

    public function getMetrics(array $filters = []): array
    {
        // Los contadores respetan todos los filtros salvo el de estado, para comparar el embudo completo
        $baseFilters = $filters;
        unset($baseFilters['statuses'], $baseFilters['status']);

        $totals = $this->buildFilteredQuery($baseFilters, false)
            ->reorder()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $count = static fn (SaasLeadStatusEnum $status): int => (int) ($totals[$status->value] ?? 0);

        return [
            'total' => (int) $totals->sum(),
            'sin_contactar' => $count(SaasLeadStatusEnum::SIN_CONTACTAR),
            'contactado' => $count(SaasLeadStatusEnum::CONTACTADO),
            'en_seguimiento' => $count(SaasLeadStatusEnum::EN_SEGUIMIENTO),
            'demo_agendada' => $count(SaasLeadStatusEnum::DEMO_AGENDADA),
            'cliente' => $count(SaasLeadStatusEnum::CLIENTE),
            'descartado' => $count(SaasLeadStatusEnum::DESCARTADO),
        ];
    }

    public function getCities(?int $sellerId = null, array $states = []): Collection
    {
        $query = SaasLead::query()
            ->whereNotNull('city_key')
            ->selectRaw('city_key, MIN(city) as city, COUNT(*) as aggregate')
            ->groupBy('city_key')
            ->orderBy('city');

        if ($sellerId !== null) {
            $query->where('seller_id', $sellerId);
        }

        $cleanStates = array_values(array_filter($states, static fn ($v) => $v !== '' && $v !== 'all'));
        if ($cleanStates !== []) {
            if (in_array('__none__', $cleanStates, true)) {
                $cleanStates = array_values(array_diff($cleanStates, ['__none__']));
                $query->where(static function (Builder $sub) use ($cleanStates): void {
                    $sub->whereNull('state_name')->orWhere('state_name', '');
                    if ($cleanStates !== []) {
                        $sub->orWhereIn('state_name', $cleanStates);
                    }
                });
            } else {
                $query->whereIn('state_name', $cleanStates);
            }
        }

        return $query->get();
    }

    public function getStates(?int $sellerId = null): Collection
    {
        $query = SaasLead::query()
            ->selectRaw("COALESCE(NULLIF(TRIM(state_name), ''), '__none__') as state_key, COUNT(*) as aggregate")
            ->groupBy('state_key')
            ->orderBy('state_key');

        if ($sellerId !== null) {
            $query->where('seller_id', $sellerId);
        }

        return $query->get();
    }

    public function getChains(?int $sellerId = null): Collection
    {
        $query = SaasLead::query()
            ->selectRaw("COALESCE(NULLIF(TRIM(chain), ''), '__none__') as chain_key, COUNT(*) as aggregate")
            ->groupBy('chain_key')
            ->orderBy('chain_key');

        if ($sellerId !== null) {
            $query->where('seller_id', $sellerId);
        }

        return $query->get();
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

    public function findByExternalId(string $externalId): ?SaasLead
    {
        return SaasLead::query()
            ->select(self::SELECT_COLUMNS)
            ->where('external_id', $externalId)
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
    protected function buildFilteredQuery(array $filters, bool $withSelect = true): Builder
    {
        $query = SaasLead::query();

        if ($withSelect) {
            $query->select(self::SELECT_COLUMNS)->with(['seller:id,name,code']);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $normalizedSearch = preg_replace('/\D+/', '', $search) ?? '';
            $query->where(static function (Builder $sub) use ($search, $normalizedSearch): void {
                $like = '%' . $search . '%';
                $sub->where('pharmacy_name', 'like', $like)
                    ->orWhere('owner_name', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('phone_secondary', 'like', $like)
                    ->orWhere('rif', 'like', $like)
                    ->orWhere('chain', 'like', $like)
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

        // Estados geográficos / provincias admiten selección múltiple
        $states = array_values(array_filter((array) ($filters['states'] ?? []), static fn ($v) => $v !== '' && $v !== 'all'));
        if ($states !== []) {
            if (in_array('__none__', $states, true)) {
                $states = array_values(array_diff($states, ['__none__']));
                $query->where(static function (Builder $sub) use ($states): void {
                    $sub->whereNull('state_name')->orWhere('state_name', '');
                    if ($states !== []) {
                        $sub->orWhereIn('state_name', $states);
                    }
                });
            } else {
                $query->whereIn('state_name', $states);
            }
        }

        // Grupos / cadenas admiten selección múltiple
        $chains = array_values(array_filter((array) ($filters['chains'] ?? []), static fn ($v) => $v !== '' && $v !== 'all'));
        if ($chains !== []) {
            if (in_array('__none__', $chains, true)) {
                $chains = array_values(array_diff($chains, ['__none__']));
                $query->where(static function (Builder $sub) use ($chains): void {
                    $sub->whereNull('chain')->orWhere('chain', '');
                    if ($chains !== []) {
                        $sub->orWhereIn('chain', $chains);
                    }
                });
            } else {
                $query->whereIn('chain', $chains);
            }
        }

        // Ciudades (claves normalizadas) y estados geográficos admiten selección múltiple
        $cities = array_values(array_filter((array) ($filters['cities'] ?? []), static fn ($v) => $v !== '' && $v !== 'all'));
        if ($cities !== []) {
            if (in_array('__none__', $cities, true)) {
                $cities = array_values(array_diff($cities, ['__none__']));
                $query->where(static function (Builder $sub) use ($cities): void {
                    $sub->whereNull('city_key');
                    if ($cities !== []) {
                        $sub->orWhereIn('city_key', $cities);
                    }
                });
            } else {
                $query->whereIn('city_key', $cities);
            }
        }

        $statuses = array_values(array_filter((array) ($filters['statuses'] ?? []), static fn ($v) => $v !== '' && $v !== 'all'));
        if ($statuses !== []) {
            $query->whereIn('status', $statuses);
        }

        $priority = trim((string) ($filters['priority'] ?? ''));
        if ($priority !== '' && $priority !== 'all') {
            $query->where('priority', $priority);
        }

        if (isset($filters['seller_id']) && $filters['seller_id'] !== '' && $filters['seller_id'] !== 'all') {
            $query->where('seller_id', (int) $filters['seller_id']);
        }

        return $query;
    }
}
