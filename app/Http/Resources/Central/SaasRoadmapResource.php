<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Enums\SaasRoadmapStatusEnum;
use App\Enums\SaasRoadmapTaskStatusEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\SaasRoadmap
 */
class SaasRoadmapResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = $this->status instanceof SaasRoadmapStatusEnum
            ? $this->status
            : SaasRoadmapStatusEnum::tryFrom((string) $this->status);

        $totalTasks = 0;
        $doneTasks = 0;
        $inProgressTasks = 0;
        $dueTasks = 0;
        $today = now()->toDateString();

        if ($this->relationLoaded('phases')) {
            foreach ($this->phases as $phase) {
                if (!$phase->relationLoaded('tasks')) {
                    continue;
                }

                foreach ($phase->tasks as $task) {
                    $totalTasks++;
                    $taskStatus = $task->status instanceof SaasRoadmapTaskStatusEnum
                        ? $task->status->value
                        : (string) $task->status;

                    if ($taskStatus === SaasRoadmapTaskStatusEnum::DONE->value) {
                        $doneTasks++;
                    } elseif ($taskStatus === SaasRoadmapTaskStatusEnum::IN_PROGRESS->value) {
                        $inProgressTasks++;
                    }

                    $scheduled = $task->scheduled_date?->format('Y-m-d');
                    if (
                        $scheduled !== null
                        && $scheduled <= $today
                        && !in_array($taskStatus, [SaasRoadmapTaskStatusEnum::DONE->value, SaasRoadmapTaskStatusEnum::SKIPPED->value], true)
                    ) {
                        $dueTasks++;
                    }
                }
            }
        }

        $progress = $totalTasks > 0 ? (int) round(($doneTasks / $totalTasks) * 100) : 0;

        return [
            'id' => (int) $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'start_date' => $this->start_date?->format('Y-m-d'),
            'end_date' => $this->end_date?->format('Y-m-d'),
            'global_goal' => $this->global_goal,
            'status' => $statusEnum?->value ?? (string) $this->status,
            'status_label' => $statusEnum?->label() ?? (string) $this->status,
            'status_color' => $statusEnum?->color() ?? 'primary',
            'owner_user_id' => $this->owner_user_id ? (int) $this->owner_user_id : null,
            'owner' => $this->whenLoaded('owner', function () {
                if (!$this->owner) {
                    return null;
                }

                return [
                    'id' => (int) $this->owner->id,
                    'name' => $this->owner->name,
                    'email' => $this->owner->email,
                    'role_id' => (int) $this->owner->role_id,
                ];
            }),
            'assigned_users' => $this->whenLoaded('assignedUsers', function () {
                return $this->assignedUsers->map(static fn ($user) => [
                    'id' => (int) $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role_id' => (int) $user->role_id,
                    'can_edit_tasks' => (bool) ($user->pivot?->can_edit_tasks ?? true),
                ])->values();
            }),
            'total_tasks' => $totalTasks,
            'done_tasks' => $doneTasks,
            'in_progress_tasks' => $inProgressTasks,
            'due_tasks' => $dueTasks,
            'progress' => $progress,
            'phases' => SaasRoadmapPhaseResource::collection($this->whenLoaded('phases')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
