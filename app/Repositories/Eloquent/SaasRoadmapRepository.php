<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\SaasRoadmapRepositoryInterface;
use App\Enums\RoleEnum;
use App\Enums\SaasLeadStatusEnum;
use App\Models\SaasLead;
use App\Models\SaasRoadmap;
use App\Models\SaasRoadmapPhase;
use App\Models\SaasRoadmapTask;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SaasRoadmapRepository implements SaasRoadmapRepositoryInterface
{
    public function listAccessible(?int $userId, bool $isAdmin, ?int $filterUserId = null): Collection
    {
        $query = SaasRoadmap::query()
            ->select([
                'id',
                'title',
                'description',
                'start_date',
                'end_date',
                'global_goal',
                'status',
                'owner_user_id',
                'created_by',
                'created_at',
                'updated_at',
            ])
            ->with([
                'phases:id,roadmap_id,title,color,sort_order',
                'phases.tasks:id,phase_id,status,scheduled_date',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (!$isAdmin && $userId !== null) {
            $query->where(static function (Builder $sub) use ($userId): void {
                $sub->where('owner_user_id', $userId)
                    ->orWhereExists(static function ($pivot) use ($userId): void {
                        $pivot->select(DB::raw(1))
                            ->from('saas_roadmap_user')
                            ->whereColumn('saas_roadmap_user.roadmap_id', 'saas_roadmaps.id')
                            ->where('saas_roadmap_user.user_id', $userId);
                    });
            });
        } elseif ($isAdmin && $filterUserId !== null) {
            $query->where(static function (Builder $sub) use ($filterUserId): void {
                $sub->where('owner_user_id', $filterUserId)
                    ->orWhereExists(static function ($pivot) use ($filterUserId): void {
                        $pivot->select(DB::raw(1))
                            ->from('saas_roadmap_user')
                            ->whereColumn('saas_roadmap_user.roadmap_id', 'saas_roadmaps.id')
                            ->where('saas_roadmap_user.user_id', $filterUserId);
                    });
            });
        }

        $roadmaps = $query->limit(100)->get();
        $this->hydrateUsersForRoadmaps($roadmaps);

        return $roadmaps;
    }

    public function findFullById(int $id): ?SaasRoadmap
    {
        $roadmap = SaasRoadmap::query()
            ->select([
                'id',
                'title',
                'description',
                'start_date',
                'end_date',
                'global_goal',
                'status',
                'owner_user_id',
                'created_by',
                'created_at',
                'updated_at',
            ])
            ->with([
                'phases' => static function ($q): void {
                    $q->select([
                        'id',
                        'roadmap_id',
                        'title',
                        'date_range_label',
                        'goal',
                        'start_date',
                        'end_date',
                        'color',
                        'sort_order',
                    ])->orderBy('sort_order')->orderBy('id');
                },
                'phases.tasks' => static function ($q): void {
                    $q->select([
                        'id',
                        'phase_id',
                        'title',
                        'details',
                        'day_label',
                        'scheduled_date',
                        'status',
                        'completed_at',
                        'completed_by',
                        'notes',
                        'sort_order',
                        'updated_at',
                    ])->orderBy('sort_order')->orderBy('id');
                },
            ])
            ->find($id);

        if ($roadmap !== null) {
            $this->hydrateUsersForRoadmaps(collect([$roadmap]));
        }

        return $roadmap;
    }

    public function findPhaseById(int $phaseId): ?SaasRoadmapPhase
    {
        return SaasRoadmapPhase::query()
            ->with(['roadmap:id,owner_user_id,status'])
            ->find($phaseId);
    }

    public function findTaskById(int $taskId): ?SaasRoadmapTask
    {
        $task = SaasRoadmapTask::query()
            ->with(['phase:id,roadmap_id', 'phase.roadmap:id,owner_user_id,status'])
            ->find($taskId);

        if ($task !== null) {
            $this->hydrateUsersForTasks(collect([$task]));
        }

        return $task;
    }

    public function create(array $data): SaasRoadmap
    {
        return SaasRoadmap::query()->create($data);
    }

    public function update(SaasRoadmap $roadmap, array $data): SaasRoadmap
    {
        $roadmap->update($data);

        return $roadmap->refresh();
    }

    public function delete(SaasRoadmap $roadmap): bool
    {
        return (bool) $roadmap->delete();
    }

    public function createPhase(array $data): SaasRoadmapPhase
    {
        return SaasRoadmapPhase::query()->create($data);
    }

    public function updatePhase(SaasRoadmapPhase $phase, array $data): SaasRoadmapPhase
    {
        $phase->update($data);

        return $phase->refresh();
    }

    public function deletePhase(SaasRoadmapPhase $phase): bool
    {
        return (bool) $phase->delete();
    }

    public function createTask(array $data): SaasRoadmapTask
    {
        $task = SaasRoadmapTask::query()->create($data);
        $this->hydrateUsersForTasks(collect([$task]));

        return $task;
    }

    public function updateTask(SaasRoadmapTask $task, array $data): SaasRoadmapTask
    {
        $task->update($data);
        $fresh = $task->refresh();
        $this->hydrateUsersForTasks(collect([$fresh]));

        return $fresh;
    }

    public function deleteTask(SaasRoadmapTask $task): bool
    {
        return (bool) $task->delete();
    }

    public function getLeadMetricsForRoadmap(?string $startDate, ?string $endDate, ?int $sellerId = null): array
    {
        $today = Carbon::today()->toDateString();

        $baseQuery = SaasLead::query();
        if ($sellerId !== null) {
            $baseQuery->where('seller_id', $sellerId);
        }

        if ($startDate !== null) {
            $baseQuery->whereDate('created_at', '>=', $startDate);
        }

        if ($endDate !== null) {
            $baseQuery->whereDate('created_at', '<=', $endDate);
        }

        $totals = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $followUpDueQuery = SaasLead::query()
            ->whereNotNull('next_follow_up_at')
            ->whereDate('next_follow_up_at', '<=', $today)
            ->whereNotIn('status', [SaasLeadStatusEnum::CLIENTE->value, SaasLeadStatusEnum::DESCARTADO->value]);

        if ($sellerId !== null) {
            $followUpDueQuery->where('seller_id', $sellerId);
        }

        // Se conservan las claves históricas del tablero, mapeadas a los estados del Centro de Leads
        $contacted = (int) ($totals[SaasLeadStatusEnum::CONTACTADO->value] ?? 0);
        $demo = (int) ($totals[SaasLeadStatusEnum::DEMO_AGENDADA->value] ?? 0);
        $installed = (int) ($totals[SaasLeadStatusEnum::EN_SEGUIMIENTO->value] ?? 0);
        $paying = (int) ($totals[SaasLeadStatusEnum::CLIENTE->value] ?? 0);

        return [
            'total' => (int) $totals->sum(),
            'contacted' => $contacted,
            'demo' => $demo,
            'installed' => $installed,
            'paying' => $paying,
            'follow_up_due' => $followUpDueQuery->count(),
        ];
    }

    public function getAssignableUsers(): Collection
    {
        return User::query()
            ->select(['id', 'username', 'email', 'role_id'])
            ->whereIn('role_id', [
                RoleEnum::ADMIN->value,
                RoleEnum::ADMINISTRADOR->value,
                RoleEnum::ASESOR_COMERCIAL->value,
            ])
            ->orderBy('role_id')
            ->orderBy('username')
            ->limit(200)
            ->get();
    }

    /**
     * Hidrata owner, assignedUsers y completedByUser desde la conexión activa del tenant
     * evitando consultas cruzadas hacia la tabla users de la BD central.
     */
    protected function hydrateUsersForRoadmaps(Collection $roadmaps): void
    {
        if ($roadmaps->isEmpty()) {
            return;
        }

        $roadmapIds = $roadmaps->pluck('id')->filter()->values()->all();
        $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));

        $pivotRows = DB::connection($centralConn)->table('saas_roadmap_user')
            ->select(['roadmap_id', 'user_id', 'can_edit_tasks', 'assigned_by'])
            ->whereIn('roadmap_id', $roadmapIds)
            ->get();

        $userIds = collect();
        foreach ($roadmaps as $roadmap) {
            if ($roadmap->owner_user_id) {
                $userIds->push((int) $roadmap->owner_user_id);
            }
            if ($roadmap->relationLoaded('phases')) {
                foreach ($roadmap->phases as $phase) {
                    if ($phase->relationLoaded('tasks')) {
                        foreach ($phase->tasks as $task) {
                            if ($task->completed_by) {
                                $userIds->push((int) $task->completed_by);
                            }
                        }
                    }
                }
            }
        }

        foreach ($pivotRows as $row) {
            $userIds->push((int) $row->user_id);
        }

        $uniqueIds = $userIds->filter()->unique()->values()->all();
        $usersMap = empty($uniqueIds)
            ? collect()
            : User::query()
                ->select(['id', 'username', 'email', 'role_id'])
                ->whereIn('id', $uniqueIds)
                ->get()
                ->keyBy('id');

        $pivotByRoadmap = $pivotRows->groupBy('roadmap_id');

        foreach ($roadmaps as $roadmap) {
            $owner = $roadmap->owner_user_id ? $usersMap->get((int) $roadmap->owner_user_id) : null;
            $roadmap->setRelation('owner', $owner);

            $assigned = collect($pivotByRoadmap->get($roadmap->id, []))
                ->map(static function ($row) use ($usersMap) {
                    $user = $usersMap->get((int) $row->user_id);
                    if (!$user) {
                        return null;
                    }

                    $clone = clone $user;
                    $clone->setRelation('pivot', (object) [
                        'can_edit_tasks' => (bool) $row->can_edit_tasks,
                        'assigned_by' => $row->assigned_by ? (int) $row->assigned_by : null,
                    ]);

                    return $clone;
                })
                ->filter()
                ->values();

            $roadmap->setRelation('assignedUsers', $assigned);

            if ($roadmap->relationLoaded('phases')) {
                foreach ($roadmap->phases as $phase) {
                    if ($phase->relationLoaded('tasks')) {
                        foreach ($phase->tasks as $task) {
                            $completedBy = $task->completed_by ? $usersMap->get((int) $task->completed_by) : null;
                            $task->setRelation('completedByUser', $completedBy);
                        }
                    }
                }
            }
        }
    }

    /**
     * Hidrata completedByUser en una colección de tareas desde la conexión activa del tenant.
     */
    protected function hydrateUsersForTasks(Collection $tasks): void
    {
        $ids = $tasks->pluck('completed_by')->filter()->map(static fn ($id) => (int) $id)->unique()->values()->all();
        if (empty($ids)) {
            return;
        }

        $usersMap = User::query()
            ->select(['id', 'username'])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        foreach ($tasks as $task) {
            $task->setRelation('completedByUser', $task->completed_by ? $usersMap->get((int) $task->completed_by) : null);
        }
    }
}
