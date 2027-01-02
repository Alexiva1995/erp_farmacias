<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Enums\SaasLeadStatusEnum;
use App\Models\SaasLead;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Serializa un saas_lead con información mínima para pines y listado en el mapa.
 *
 * @mixin SaasLead
 */
class SaasLeadPinResource extends JsonResource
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
            'city' => $this->city,
            'address' => $this->address,
            'phone' => $this->whatsapp ?: $this->phone,
            'google_place_id' => $this->google_place_id,
            'google_maps_url' => $this->google_maps_url,
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            'status' => $status?->value ?? (string) $this->status,
            'status_label' => $status?->label() ?? (string) $this->status,
            'status_color' => $status?->color() ?? 'default',
            'seller_id' => $this->seller_id,
            'seller' => $this->whenLoaded('seller', static fn (): ?array => $this->seller ? [
                'id' => $this->seller->id,
                'name' => $this->seller->name,
                'code' => $this->seller->code,
            ] : null),
            'is_protected' => $isProtected,
            'protected_until' => $isProtected ? $this->protected_until?->toDateString() : null,
        ];
    }
}
