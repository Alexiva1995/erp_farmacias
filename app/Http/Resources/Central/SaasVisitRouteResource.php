<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Enums\SaasVisitRouteStatusEnum;
use App\Models\SaasVisitRoute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SaasVisitRoute
 */
class SaasVisitRouteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $status = $this->status instanceof SaasVisitRouteStatusEnum
            ? $this->status
            : SaasVisitRouteStatusEnum::tryFrom((string) $this->status);

        $stopsCount = isset($this->stops_count)
            ? (int) $this->stops_count
            : ($this->relationLoaded('stops') ? $this->stops->count() : 0);

        $visitedStopsCount = isset($this->visited_stops_count)
            ? (int) $this->visited_stops_count
            : ($this->relationLoaded('stops')
                ? $this->stops->where('status', 'visited')->count()
                : 0);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'planned_date' => $this->planned_date?->toDateString(),
            'seller_id' => $this->seller_id,
            'seller' => $this->whenLoaded('seller', static fn (): ?array => $this->seller ? [
                'id' => $this->seller->id,
                'name' => $this->seller->name,
                'code' => $this->seller->code,
            ] : null),
            'city' => $this->city,
            'status' => $status?->value ?? (string) $this->status,
            'status_label' => $status?->label() ?? (string) $this->status,
            'status_color' => $status?->color() ?? 'default',
            'origin_address' => $this->origin_address,
            'origin_lat' => $this->origin_lat !== null ? (float) $this->origin_lat : null,
            'origin_lng' => $this->origin_lng !== null ? (float) $this->origin_lng : null,
            'total_distance_meters' => $this->total_distance_meters !== null ? (int) $this->total_distance_meters : null,
            'total_duration_seconds' => $this->total_duration_seconds !== null ? (int) $this->total_duration_seconds : null,
            'encoded_polyline' => $this->encoded_polyline,
            'google_maps_share_url' => $this->google_maps_share_url,
            'notes' => $this->notes,
            'stops_count' => $stopsCount,
            'visited_stops_count' => $visitedStopsCount,
            'meets_per_diem_goal' => $stopsCount >= 5,
            'stops' => SaasVisitRouteStopResource::collection($this->whenLoaded('stops')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
