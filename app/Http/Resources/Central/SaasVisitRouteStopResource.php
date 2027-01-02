<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Enums\SaasVisitRouteStopStatusEnum;
use App\Models\SaasVisitRouteStop;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SaasVisitRouteStop
 */
class SaasVisitRouteStopResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $status = $this->status instanceof SaasVisitRouteStopStatusEnum
            ? $this->status
            : SaasVisitRouteStopStatusEnum::tryFrom((string) $this->status);

        return [
            'id' => $this->id,
            'visit_route_id' => $this->visit_route_id,
            'lead_id' => $this->lead_id,
            'google_place_id' => $this->google_place_id,
            'place_name' => $this->place_name,
            'address' => $this->address,
            'phone' => $this->phone,
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            'stop_order' => (int) $this->stop_order,
            'status' => $status?->value ?? (string) $this->status,
            'status_label' => $status?->label() ?? (string) $this->status,
            'status_color' => $status?->color() ?? 'default',
            'visited_at' => $this->visited_at?->toIso8601String(),
            'seller_route_visit_id' => $this->seller_route_visit_id,
            'notes' => $this->notes,
            'lead' => $this->whenLoaded('lead', static fn (): ?array => $this->lead ? [
                'id' => $this->lead->id,
                'pharmacy_name' => $this->lead->pharmacy_name,
                'status' => $this->lead->status?->value ?? $this->lead->status,
                'seller_id' => $this->lead->seller_id,
                'protected_until' => $this->lead->protected_until?->toDateString(),
            ] : null),
        ];
    }
}
