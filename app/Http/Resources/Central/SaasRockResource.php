<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Enums\SaasRockStatusEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaasRockResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $status = $this->status instanceof SaasRockStatusEnum
            ? $this->status
            : SaasRockStatusEnum::tryFrom((string) $this->status) ?? SaasRockStatusEnum::ON_TRACK;

        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'quarter' => $this->quarter,
            'owner_name' => $this->owner_name,
            'owner_user_id' => $this->owner_user_id,
            'due_date' => $this->due_date?->toDateString(),
            'status' => $status->value,
            'status_label' => $status->label(),
            'status_color' => $status->color(),
            'progress_pct' => (int) $this->progress_pct,
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
