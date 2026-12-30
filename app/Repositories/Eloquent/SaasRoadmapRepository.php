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
                'owner:id,username,email,role_id',
                'assignedUsers:id,username,email,role_id',
                'phases:id,roadmap_id,title,color,sort_order',
                'phases.tasks:id,phase_id,status,scheduled_date',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (!$isAdmin && $userId !== null) {
            $query->where(static function (Builder $sub) use ($userId): void {
                $sub->where('owner_user_id', $userId)
                    ->orWhereHas('assignedUsers', static function (Builder $pivot) use ($userId): void {
                        $pivot->where('users.id', $userId);
                    });
            });
        } elseif ($isAdmin && $filterUserId !== null) {
            $query->where(static function (Builder $sub) use ($filterUserId): void {
                $sub->where('owner_user_id', $filterUserId)
                    ->orWhereHas('assignedUsers', static function (Builder $pivot) use ($filterUserId): void {
                        $pivot->where('users.id', $filterUserId);
                    });
            });
        }

        return $query->limit(100)->get();
    }

    public function findFullById(int $id): ?SaasRoadmap
    {
        return SaasRoadmap::query()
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
                'owner:id,username,email,role_id',
                'assignedUsers:id,username,email,role_id',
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
                'phases.tasks.completedByUser:id,username',
            ])
            ->find($id);
    }

    public function findPhaseById(int $phaseId): ?SaasRoadmapPhase
    {
        return SaasRoadmapPhase::query()
            ->with(['roadmap:id,owner_user_id,status'])
            ->find($phaseId);
    }

    public function findTaskById(int $taskId): ?SaasRoadmapTask
    {
        return SaasRoadmapTask::query()
            ->with(['phase:id,roadmap_id', 'phase.roadmap:id,owner_user_id,status', 'completedByUser:id,username'])
            ->find($taskId);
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

        return $task->load(['completedByUser:id,username']);
    }

    public function updateTask(SaasRoadmapTask $task, array $data): SaasRoadmapTask
    {
        $task->update($data);

        return $task->refresh()->load(['completedByUser:id,username']);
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
}
