<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Enums\SaasRoadmapTaskStatusEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\SaasRoadmapPhase
 */
class SaasRoadmapPhaseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $tasks = $this->relationLoaded('tasks') ? $this->tasks : collect();
        $totalTasks = $tasks->count();
        $doneTasks = $tasks->filter(static function ($task): bool {
            $status = $task->status instanceof SaasRoadmapTaskStatusEnum
                ? $task->status->value
                : (string) $task->status;

            return $status === SaasRoadmapTaskStatusEnum::DONE->value;
        })->count();

        $progress = $totalTasks > 0 ? (int) round(($doneTasks / $totalTasks) * 100) : 0;

        return [
            'id' => (int) $this->id,
            'roadmap_id' => (int) $this->roadmap_id,
            'title' => $this->title,
            'date_range_label' => $this->date_range_label,
            'goal' => $this->goal,
            'start_date' => $this->start_date?->format('Y-m-d'),
            'end_date' => $this->end_date?->format('Y-m-d'),
            'color' => $this->color ?: 'primary',
            'sort_order' => (int) $this->sort_order,
            'total_tasks' => $totalTasks,
            'done_tasks' => $doneTasks,
            'progress' => $progress,
            'tasks' => SaasRoadmapTaskResource::collection($this->whenLoaded('tasks')),
        ];
    }
}
