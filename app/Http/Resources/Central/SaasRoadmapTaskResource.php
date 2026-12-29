<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Enums\SaasRoadmapTaskStatusEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\SaasRoadmapTask
 */
class SaasRoadmapTaskResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = $this->status instanceof SaasRoadmapTaskStatusEnum
            ? $this->status
            : SaasRoadmapTaskStatusEnum::tryFrom((string) $this->status);

        $scheduledDate = $this->scheduled_date?->format('Y-m-d');
        $isDue = $scheduledDate !== null
            && $scheduledDate <= now()->toDateString()
            && !in_array($statusEnum, [SaasRoadmapTaskStatusEnum::DONE, SaasRoadmapTaskStatusEnum::SKIPPED], true);

        return [
            'id' => (int) $this->id,
            'phase_id' => (int) $this->phase_id,
            'title' => $this->title,
            'details' => $this->details,
            'day_label' => $this->day_label,
            'scheduled_date' => $scheduledDate,
            'is_due' => $isDue,
            'status' => $statusEnum?->value ?? (string) $this->status,
            'status_label' => $statusEnum?->label() ?? (string) $this->status,
            'status_color' => $statusEnum?->color() ?? 'secondary',
            'completed_at' => $this->completed_at?->toIso8601String(),
            'completed_by' => $this->completed_by ? (int) $this->completed_by : null,
            'completed_by_name' => $this->whenLoaded('completedByUser', fn () => $this->completedByUser?->name),
            'notes' => $this->notes,
            'sort_order' => (int) $this->sort_order,
        ];
    }
}
