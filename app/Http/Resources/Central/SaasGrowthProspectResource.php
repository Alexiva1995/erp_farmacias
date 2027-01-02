<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Enums\SaasLeadStatusEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaasGrowthProspectResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $status = $this->status instanceof SaasLeadStatusEnum
            ? $this->status
            : SaasLeadStatusEnum::tryFrom((string) $this->status);

        $isProtected = $this->seller_id !== null
            && $this->protected_until !== null
            && $this->protected_until->startOfDay()->gte(now()->startOfDay());

        return [
            'id' => $this->id,
            'pharmacy_name' => $this->pharmacy_name,
            'vertical' => $this->vertical ?? 'pharmacy',
            'city' => $this->city,
            'zone' => $this->zone,
            'address' => $this->address,
            'google_maps_url' => $this->google_maps_url,
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            'owner_name' => $this->owner_name,
            'whatsapp' => $this->whatsapp ?: $this->phone,
            'source' => $this->source,
            'channel' => $this->channel?->value ?? $this->channel,
            'seller_id' => $this->seller_id,
            'seller' => $this->whenLoaded('seller', static fn (): ?array => $this->seller ? [
                'id' => $this->seller->id,
                'name' => $this->seller->name,
                'code' => $this->seller->code,
            ] : null),
            'status' => $status?->value ?? (string) $this->status,
            'status_label' => $status?->label() ?? (string) $this->status,
            'status_color' => $status?->color() ?? 'secondary',
            'demo_scheduled_at' => $this->demo_scheduled_at?->toISOString(),
            'demo_done_at' => $this->demo_done_at?->toISOString(),
            'trial_started_at' => $this->trial_started_at?->toDateString(),
            'first_paid_at' => $this->first_paid_at?->toDateString(),
            'protected_until' => $this->protected_until?->toDateString(),
            'is_protected' => $isProtected,
            'converted_tenant_id' => $this->converted_tenant_id,
            'lost_reason' => $this->lost_reason,
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
