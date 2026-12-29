<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Contracts\Repositories\SaasRoadmapRepositoryInterface;
use App\Contracts\Tenancy\SaasRoadmapServiceInterface;
use App\Enums\RoleEnum;
use App\Enums\SaasRoadmapStatusEnum;
use App\Enums\SaasRoadmapTaskStatusEnum;
use App\Models\SaasRoadmap;
use App\Models\SaasRoadmapPhase;
use App\Models\SaasRoadmapTask;
use App\Models\SaasSeller;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SaasRoadmapService implements SaasRoadmapServiceInterface
{
    public function __construct(
        protected SaasRoadmapRepositoryInterface $repository
    ) {
    }

    public function listForUser(User $user, ?int $filterUserId = null): Collection
    {
        $isAdmin = $this->isAdminUser($user);

        return $this->repository->listAccessible((int) $user->id, $isAdmin, $filterUserId);
    }

    public function getDetail(int $roadmapId, User $user): array
    {
        $roadmap = $this->findRoadmapOrFail($roadmapId);

        $isAdmin = $this->isAdminUser($user);
        $sellerId = null;

        // Si es asesor comercial, filtrar los KPIs de leads a su propia cartera; si es admin y el propietario es asesor, mostrar los de ese asesor
        if (!$isAdmin) {
            $sellerId = $this->resolveSellerIdForUser((int) $user->id);
        } elseif ($roadmap->owner_user_id !== null) {
            $ownerSellerId = $this->resolveSellerIdForUser((int) $roadmap->owner_user_id);
            if ($ownerSellerId !== null && (int) ($roadmap->owner?->role_id ?? 0) === RoleEnum::ASESOR_COMERCIAL->value) {
                $sellerId = $ownerSellerId;
            }
        }

        $leadMetrics = $this->repository->getLeadMetricsForRoadmap(
            $roadmap->start_date?->format('Y-m-d'),
            $roadmap->end_date?->format('Y-m-d'),
            $sellerId
        );

        $weeklySync = $this->buildWeeklySync($sellerId);
        $summary = $this->buildSummary($roadmap);

        return [
            'roadmap' => $roadmap,
            'summary' => $summary,
            'lead_metrics' => $leadMetrics,
            'weekly_sync' => $weeklySync,
        ];
    }

    public function create(array $data, User $actor): SaasRoadmap
    {
        $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));

        return DB::connection($centralConn)->transaction(function () use ($data, $actor): SaasRoadmap {
            $ownerUserId = isset($data['owner_user_id']) && $data['owner_user_id'] !== ''
                ? (int) $data['owner_user_id']
                : (int) $actor->id;

            $roadmap = $this->repository->create([
                'title' => trim((string) $data['title']),
                'description' => $this->emptyToNull($data['description'] ?? null),
                'start_date' => $this->emptyToNull($data['start_date'] ?? null),
                'end_date' => $this->emptyToNull($data['end_date'] ?? null),
                'global_goal' => $this->emptyToNull($data['global_goal'] ?? null),
                'status' => $data['status'] ?? SaasRoadmapStatusEnum::ACTIVE->value,
                'owner_user_id' => $ownerUserId,
                'created_by' => (int) $actor->id,
            ]);

            $syncPayload = [
                $ownerUserId => [
                    'can_edit_tasks' => true,
                    'assigned_by' => (int) $actor->id,
                ],
            ];

            if (!empty($data['assigned_user_ids']) && is_array($data['assigned_user_ids'])) {
                foreach ($data['assigned_user_ids'] as $assignedId) {
                    $uid = (int) $assignedId;
                    if ($uid > 0) {
                        $syncPayload[$uid] = [
                            'can_edit_tasks' => true,
                            'assigned_by' => (int) $actor->id,
                        ];
                    }
                }
            }

            $roadmap->assignedUsers()->sync($syncPayload);

            return $this->findRoadmapOrFail((int) $roadmap->id);
        });
    }

    public function update(int $id, array $data): SaasRoadmap
    {
        $roadmap = $this->findRoadmapOrFail($id);
        $payload = [];

        if (array_key_exists('title', $data)) {
            $payload['title'] = trim((string) $data['title']);
        }
        if (array_key_exists('description', $data)) {
            $payload['description'] = $this->emptyToNull($data['description']);
        }
        if (array_key_exists('start_date', $data)) {
            $payload['start_date'] = $this->emptyToNull($data['start_date']);
        }
        if (array_key_exists('end_date', $data)) {
            $payload['end_date'] = $this->emptyToNull($data['end_date']);
        }
        if (array_key_exists('global_goal', $data)) {
            $payload['global_goal'] = $this->emptyToNull($data['global_goal']);
        }
        if (array_key_exists('status', $data)) {
            $payload['status'] = (string) $data['status'];
        }
        if (array_key_exists('owner_user_id', $data)) {
            $payload['owner_user_id'] = $data['owner_user_id'] ? (int) $data['owner_user_id'] : null;
        }

        $this->repository->update($roadmap, $payload);

        return $this->findRoadmapOrFail($id);
    }

    public function delete(int $id): bool
    {
        $roadmap = $this->findRoadmapOrFail($id);

        return $this->repository->delete($roadmap);
    }

    public function syncUsers(int $roadmapId, array $assignments, User $actor): SaasRoadmap
    {
        $roadmap = $this->findRoadmapOrFail($roadmapId);
        $syncPayload = [];

        foreach ($assignments as $entry) {
            $userId = (int) ($entry['user_id'] ?? 0);
            if ($userId <= 0) {
                continue;
            }

            $syncPayload[$userId] = [
                'can_edit_tasks' => (bool) ($entry['can_edit_tasks'] ?? true),
                'assigned_by' => (int) $actor->id,
            ];
        }

        $roadmap->assignedUsers()->sync($syncPayload);

        return $this->findRoadmapOrFail($roadmapId);
    }

    public function duplicateForUser(int $roadmapId, int $targetUserId, ?string $newTitle, User $actor): SaasRoadmap
    {
        $source = $this->findRoadmapOrFail($roadmapId);
        $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));

        return DB::connection($centralConn)->transaction(function () use ($source, $targetUserId, $newTitle, $actor): SaasRoadmap {
            $cloneTitle = $this->emptyToNull($newTitle) ?? ($source->title . ' (Copia)');

            $clone = $this->repository->create([
                'title' => $cloneTitle,
                'description' => $source->description,
                'start_date' => $source->start_date?->format('Y-m-d'),
                'end_date' => $source->end_date?->format('Y-m-d'),
                'global_goal' => $source->global_goal,
                'status' => SaasRoadmapStatusEnum::ACTIVE->value,
                'owner_user_id' => $targetUserId,
                'created_by' => (int) $actor->id,
            ]);

            $clone->assignedUsers()->sync([
                $targetUserId => [
                    'can_edit_tasks' => true,
                    'assigned_by' => (int) $actor->id,
                ],
            ]);

            foreach ($source->phases as $phase) {
                $clonedPhase = $this->repository->createPhase([
                    'roadmap_id' => $clone->id,
                    'title' => $phase->title,
                    'date_range_label' => $phase->date_range_label,
                    'goal' => $phase->goal,
                    'start_date' => $phase->start_date?->format('Y-m-d'),
                    'end_date' => $phase->end_date?->format('Y-m-d'),
                    'color' => $phase->color,
                    'sort_order' => $phase->sort_order,
                ]);

                foreach ($phase->tasks as $task) {
                    $this->repository->createTask([
                        'phase_id' => $clonedPhase->id,
                        'title' => $task->title,
                        'details' => $task->details,
                        'day_label' => $task->day_label,
                        'scheduled_date' => $task->scheduled_date?->format('Y-m-d'),
                        'status' => SaasRoadmapTaskStatusEnum::PENDING->value,
                        'completed_at' => null,
                        'completed_by' => null,
                        'notes' => null,
                        'sort_order' => $task->sort_order,
                    ]);
                }
            }

            return $this->findRoadmapOrFail((int) $clone->id);
        });
    }

    public function createPhase(int $roadmapId, array $data): SaasRoadmapPhase
    {
        $roadmap = $this->findRoadmapOrFail($roadmapId);
        $nextOrder = ((int) $roadmap->phases()->max('sort_order')) + 1;

        return $this->repository->createPhase([
            'roadmap_id' => $roadmap->id,
            'title' => trim((string) $data['title']),
            'date_range_label' => $this->emptyToNull($data['date_range_label'] ?? null),
            'goal' => $this->emptyToNull($data['goal'] ?? null),
            'start_date' => $this->emptyToNull($data['start_date'] ?? null),
            'end_date' => $this->emptyToNull($data['end_date'] ?? null),
            'color' => $this->emptyToNull($data['color'] ?? null) ?? 'primary',
            'sort_order' => isset($data['sort_order']) ? (int) $data['sort_order'] : $nextOrder,
        ]);
    }

    public function updatePhase(int $phaseId, array $data): SaasRoadmapPhase
    {
        $phase = $this->findPhaseOrFail($phaseId);
        $payload = [];

        if (array_key_exists('title', $data)) {
            $payload['title'] = trim((string) $data['title']);
        }
        if (array_key_exists('date_range_label', $data)) {
            $payload['date_range_label'] = $this->emptyToNull($data['date_range_label']);
        }
        if (array_key_exists('goal', $data)) {
            $payload['goal'] = $this->emptyToNull($data['goal']);
        }
        if (array_key_exists('start_date', $data)) {
            $payload['start_date'] = $this->emptyToNull($data['start_date']);
        }
        if (array_key_exists('end_date', $data)) {
            $payload['end_date'] = $this->emptyToNull($data['end_date']);
        }
        if (array_key_exists('color', $data)) {
            $payload['color'] = $this->emptyToNull($data['color']) ?? 'primary';
        }
        if (array_key_exists('sort_order', $data)) {
            $payload['sort_order'] = (int) $data['sort_order'];
        }

        return $this->repository->updatePhase($phase, $payload);
    }

    public function deletePhase(int $phaseId): bool
    {
        $phase = $this->findPhaseOrFail($phaseId);

        return $this->repository->deletePhase($phase);
    }

    public function createTask(int $phaseId, array $data): SaasRoadmapTask
    {
        $phase = $this->findPhaseOrFail($phaseId);
        $nextOrder = ((int) $phase->tasks()->max('sort_order')) + 1;

        return $this->repository->createTask([
            'phase_id' => $phase->id,
            'title' => trim((string) $data['title']),
            'details' => $this->emptyToNull($data['details'] ?? null),
            'day_label' => $this->emptyToNull($data['day_label'] ?? null),
            'scheduled_date' => $this->emptyToNull($data['scheduled_date'] ?? null),
            'status' => $data['status'] ?? SaasRoadmapTaskStatusEnum::PENDING->value,
            'notes' => $this->emptyToNull($data['notes'] ?? null),
            'sort_order' => isset($data['sort_order']) ? (int) $data['sort_order'] : $nextOrder,
        ]);
    }

    public function updateTask(int $taskId, array $data, User $actor): SaasRoadmapTask
    {
        $task = $this->findTaskOrFail($taskId);
        $payload = [];

        if (array_key_exists('title', $data)) {
            $payload['title'] = trim((string) $data['title']);
        }
        if (array_key_exists('details', $data)) {
            $payload['details'] = $this->emptyToNull($data['details']);
        }
        if (array_key_exists('day_label', $data)) {
            $payload['day_label'] = $this->emptyToNull($data['day_label']);
        }
        if (array_key_exists('scheduled_date', $data)) {
            $payload['scheduled_date'] = $this->emptyToNull($data['scheduled_date']);
        }
        if (array_key_exists('notes', $data)) {
            $payload['notes'] = $this->emptyToNull($data['notes']);
        }
        if (array_key_exists('sort_order', $data)) {
            $payload['sort_order'] = (int) $data['sort_order'];
        }
        if (array_key_exists('status', $data)) {
            $status = (string) $data['status'];
            $payload['status'] = $status;

            if ($status === SaasRoadmapTaskStatusEnum::DONE->value) {
                $payload['completed_at'] = $task->completed_at ?? now();
                $payload['completed_by'] = $task->completed_by ?? (int) $actor->id;
            } else {
                $payload['completed_at'] = null;
                $payload['completed_by'] = null;
            }
        }

        return $this->repository->updateTask($task, $payload);
    }

    public function moveTask(int $taskId, array $data, User $actor): SaasRoadmapTask
    {
        $task = $this->findTaskOrFail($taskId);
        $status = (string) $data['status'];

        $payload = [
            'status' => $status,
        ];

        if ($status === SaasRoadmapTaskStatusEnum::DONE->value) {
            $payload['completed_at'] = now();
            $payload['completed_by'] = (int) $actor->id;
        } else {
            $payload['completed_at'] = null;
            $payload['completed_by'] = null;
        }

        if (array_key_exists('sort_order', $data) && $data['sort_order'] !== null) {
            $payload['sort_order'] = (int) $data['sort_order'];
        }

        if (array_key_exists('notes', $data)) {
            $payload['notes'] = $this->emptyToNull($data['notes']);
        }

        return $this->repository->updateTask($task, $payload);
    }

    public function deleteTask(int $taskId): bool
    {
        $task = $this->findTaskOrFail($taskId);

        return $this->repository->deleteTask($task);
    }

    public function getAssignableUsers(): Collection
    {
        return $this->repository->getAssignableUsers();
    }

    /**
     * Construir resumen numérico para la reunión semanal de sincronización de viernes:
     * visitas validadas en la semana, demos agendadas próximas y top de objeciones repetidas.
     *
     * @return array{validated_visits_week: int, upcoming_demos_week: int, top_objections: array<int, array{objection: string, count: int}>}
     */
    protected function buildWeeklySync(?int $sellerId): array
    {
        $weekStart = now()->startOfWeek()->toDateString();
        $weekEnd = now()->endOfWeek()->toDateString();
        $nextWeekEnd = now()->addDays(10)->endOfDay()->toDateTimeString();

        $routeQuery = \App\Models\SaasSellerRouteLog::query()
            ->where('status', 'validated')
            ->whereBetween('route_date', [$weekStart, $weekEnd]);

        if ($sellerId !== null) {
            $routeQuery->where('seller_id', $sellerId);
        }

        $validatedVisitsWeek = (int) $routeQuery->sum('visits_count');

        $demoQuery = \App\Models\SaasLead::query()
            ->whereNotNull('demo_scheduled_at')
            ->where('demo_scheduled_at', '>=', now()->startOfDay()->toDateTimeString())
            ->where('demo_scheduled_at', '<=', $nextWeekEnd);

        if ($sellerId !== null) {
            $demoQuery->where('seller_id', $sellerId);
        }

        $upcomingDemosWeek = $demoQuery->count();

        $objectionQuery = \App\Models\SaasLead::query()
            ->selectRaw('main_objection, COUNT(*) as aggregate')
            ->whereNotNull('main_objection')
            ->where('main_objection', '!=', '')
            ->groupBy('main_objection')
            ->orderByDesc('aggregate')
            ->limit(5);

        if ($sellerId !== null) {
            $objectionQuery->where('seller_id', $sellerId);
        }

        $topObjections = $objectionQuery->get()
            ->map(static fn ($row) => [
                'objection' => (string) $row->main_objection,
                'count' => (int) $row->aggregate,
            ])
            ->values()
            ->all();

        return [
            'validated_visits_week' => $validatedVisitsWeek,
            'upcoming_demos_week' => $upcomingDemosWeek,
            'top_objections' => $topObjections,
        ];
    }

    /**
     * Construir resumen numérico de avance y fase activa.
     *
     * @return array<string, mixed>
     */
    protected function buildSummary(SaasRoadmap $roadmap): array
    {
        $total = 0;
        $done = 0;
        $inProgress = 0;
        $pending = 0;
        $skipped = 0;
        $due = 0;
        $today = now()->toDateString();
        $activePhaseTitle = null;

        foreach ($roadmap->phases as $phase) {
            $phaseHasPending = false;
            foreach ($phase->tasks as $task) {
                $total++;
                $status = $task->status instanceof SaasRoadmapTaskStatusEnum
                    ? $task->status->value
                    : (string) $task->status;

                if ($status === SaasRoadmapTaskStatusEnum::DONE->value) {
                    $done++;
                } elseif ($status === SaasRoadmapTaskStatusEnum::IN_PROGRESS->value) {
                    $inProgress++;
                    $phaseHasPending = true;
                } elseif ($status === SaasRoadmapTaskStatusEnum::SKIPPED->value) {
                    $skipped++;
                } else {
                    $pending++;
                    $phaseHasPending = true;
                }

                $scheduled = $task->scheduled_date?->format('Y-m-d');
                if (
                    $scheduled !== null
                    && $scheduled <= $today
                    && !in_array($status, [SaasRoadmapTaskStatusEnum::DONE->value, SaasRoadmapTaskStatusEnum::SKIPPED->value], true)
                ) {
                    $due++;
                }
            }

            if ($activePhaseTitle === null && $phaseHasPending) {
                $activePhaseTitle = $phase->title;
            }
        }

        return [
            'total_tasks' => $total,
            'done_tasks' => $done,
            'in_progress_tasks' => $inProgress,
            'pending_tasks' => $pending,
            'skipped_tasks' => $skipped,
            'due_tasks' => $due,
            'progress' => $total > 0 ? (int) round(($done / $total) * 100) : 0,
            'active_phase_title' => $activePhaseTitle ?? 'Completado',
        ];
    }

    protected function findRoadmapOrFail(int $id): SaasRoadmap
    {
        $roadmap = $this->repository->findFullById($id);
        if ($roadmap === null) {
            throw (new ModelNotFoundException())->setModel(SaasRoadmap::class, [$id]);
        }

        return $roadmap;
    }

    protected function findPhaseOrFail(int $phaseId): SaasRoadmapPhase
    {
        $phase = $this->repository->findPhaseById($phaseId);
        if ($phase === null) {
            throw (new ModelNotFoundException())->setModel(SaasRoadmapPhase::class, [$phaseId]);
        }

        return $phase;
    }

    protected function findTaskOrFail(int $taskId): SaasRoadmapTask
    {
        $task = $this->repository->findTaskById($taskId);
        if ($task === null) {
            throw (new ModelNotFoundException())->setModel(SaasRoadmapTask::class, [$taskId]);
        }

        return $task;
    }

    protected function isAdminUser(User $user): bool
    {
        return in_array((int) ($user->role_id ?? 0), [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
        ], true);
    }

    protected function resolveSellerIdForUser(int $userId): ?int
    {
        $sellerId = SaasSeller::query()
            ->where('user_id', $userId)
            ->value('id');

        return $sellerId !== null ? (int) $sellerId : null;
    }

    protected function emptyToNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
