<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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
            'route_date' => $this->route_date?->format('Y-m-d'),
            'visits_count' => (int) $this->visits_count,
            'zone' => $this->zone,
            'notes' => $this->notes,
            'status' => (string) ($this->status ?: 'pending'),
            'validated_by' => $this->validated_by !== null ? (int) $this->validated_by : null,
            'validated_at' => $this->validated_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
