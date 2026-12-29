<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\SaasSellerRouteLog
 */
class SaasSellerRouteLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'seller_id' => (int) $this->seller_id,
            'seller_name' => $this->whenLoaded('seller', fn () => $this->seller?->name),
            'seller_code' => $this->whenLoaded('seller', fn () => $this->seller?->code),
            'route_date' => $this->route_date?->format('Y-m-d'),
            'visits_count' => (int) $this->visits_count,
            'zone' => $this->zone,
            'notes' => $this->notes,
            'status' => (string) ($this->status ?: 'pending'),
            'validated_by' => $this->validated_by !== null ? (int) $this->validated_by : null,
            'validated_by_name' => $this->whenLoaded('validator', fn () => $this->validator?->name),
            'validated_at' => $this->validated_at?->toIso8601String(),
            'visits' => SaasSellerRouteVisitResource::collection($this->whenLoaded('visits')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
