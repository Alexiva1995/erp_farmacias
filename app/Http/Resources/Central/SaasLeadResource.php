<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Enums\SaasLeadChannelEnum;
use App\Enums\SaasLeadStatusEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\SaasLead
 */
class SaasLeadResource extends JsonResource
{
    /**
     * Serializa un potencial cliente para el panel Control SaaS.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $channelEnum = $this->channel instanceof SaasLeadChannelEnum
            ? $this->channel
            : SaasLeadChannelEnum::tryFrom((string) $this->channel);

        $statusEnum = $this->status instanceof SaasLeadStatusEnum
            ? $this->status
            : SaasLeadStatusEnum::tryFrom((string) $this->status);

        $followUpDate = $this->next_follow_up_at?->format('Y-m-d');
        $isFollowUpDue = $followUpDate !== null
            && $followUpDate <= now()->toDateString()
            && $statusEnum !== SaasLeadStatusEnum::PAYING;

        return [
            'id' => (int) $this->id,
            'pharmacy_name' => $this->pharmacy_name,
            'owner_name' => $this->owner_name,
            'phone' => $this->phone,
            'phone_normalized' => $this->phone_normalized,
            'channel' => $channelEnum?->value ?? (string) $this->channel,
            'channel_label' => $channelEnum?->label() ?? (string) $this->channel,
            'channel_color' => $channelEnum?->color() ?? 'secondary',
            'status' => $statusEnum?->value ?? (string) $this->status,
            'status_label' => $statusEnum?->label() ?? (string) $this->status,
            'status_color' => $statusEnum?->color() ?? 'secondary',
            'next_follow_up_at' => $followUpDate,
            'is_follow_up_due' => $isFollowUpDue,
            'seller_id' => $this->seller_id ? (int) $this->seller_id : null,
            'seller' => $this->whenLoaded('seller', function () {
                if (!$this->seller) {
                    return null;
                }

                return [
                    'id' => (int) $this->seller->id,
                    'name' => $this->seller->name,
                    'code' => $this->seller->code,
                ];
            }),
            'converted_tenant_id' => $this->converted_tenant_id,
            'notes' => $this->notes,
            'current_system' => $this->current_system,
            'main_pain_point' => $this->main_pain_point,
            'main_objection' => $this->main_objection,
            'demo_scheduled_at' => $this->demo_scheduled_at?->format('Y-m-d\TH:i'),
            'source' => $this->source,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
