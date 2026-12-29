<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Enums\SaasLeadChannelEnum;
use App\Enums\SaasLeadPriorityEnum;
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

        $priorityEnum = $this->priority instanceof SaasLeadPriorityEnum
            ? $this->priority
            : SaasLeadPriorityEnum::tryFrom((string) $this->priority);

        $followUpDate = $this->next_follow_up_at?->format('Y-m-d');
        $isFollowUpDue = $followUpDate !== null
            && $followUpDate <= now()->toDateString()
            && !in_array($statusEnum, [SaasLeadStatusEnum::CLIENTE, SaasLeadStatusEnum::DESCARTADO], true);

        return [
            'id' => (int) $this->id,
            'pharmacy_name' => $this->pharmacy_name,
            'owner_name' => $this->owner_name,
            'legal_representative' => $this->legal_representative,
            'phone' => $this->phone,
            'phone_normalized' => $this->phone_normalized,
            'phone_secondary' => $this->phone_secondary,
            'additional_phones' => array_values(array_filter(
                (array) ($this->extra['telefonos_adicionales'] ?? []),
                static fn ($p): bool => is_string($p) && trim($p) !== ''
            )),
            'whatsapp' => $this->whatsapp,
            'whatsapp_url' => $this->resolveWhatsAppUrl(),
            'email' => $this->email,
            'rif' => $this->rif,
            'business_type' => $this->business_type,
            'category' => $this->category,
            'chain' => $this->chain,
            'state_name' => $this->state_name,
            'city' => $this->city,
            'city_key' => $this->city_key,
            'zone' => $this->zone,
            'region' => $this->region,
            'address' => $this->address,
            'google_maps_url' => $this->google_maps_url,
            'channel' => $channelEnum?->value ?? (string) $this->channel,
            'channel_label' => $channelEnum?->label() ?? (string) $this->channel,
            'channel_color' => $channelEnum?->color() ?? 'secondary',
            'status' => $statusEnum?->value ?? (string) $this->status,
            'status_label' => $statusEnum?->label() ?? (string) $this->status,
            'status_color' => $statusEnum?->color() ?? 'secondary',
            'priority' => $priorityEnum?->value ?? 'media',
            'priority_label' => $priorityEnum?->label() ?? 'Media',
            'priority_color' => $priorityEnum?->color() ?? 'warning',
            'next_follow_up_at' => $followUpDate,
            'is_follow_up_due' => $isFollowUpDue,
            'last_contact_at' => $this->last_contact_at?->toIso8601String(),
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
            'extra' => $this->extra,
            'current_system' => $this->current_system,
            'main_pain_point' => $this->main_pain_point,
            'main_objection' => $this->main_objection,
            'demo_scheduled_at' => $this->demo_scheduled_at?->format('Y-m-d\TH:i'),
            'source' => $this->source,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Construye el enlace de WhatsApp desde el campo dedicado o desde un móvil venezolano válido.
     */
    protected function resolveWhatsAppUrl(): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) ($this->whatsapp ?: '')) ?? '';

        if ($digits === '') {
            foreach ([$this->phone, $this->phone_secondary] as $candidate) {
                $number = preg_replace('/\D+/', '', (string) $candidate) ?? '';
                if (preg_match('/^0(412|414|416|424|426)\d{7}$/', $number) === 1) {
                    $digits = '58' . substr($number, 1);
                    break;
                }
            }
        }

        return $digits !== '' ? 'https://wa.me/' . $digits : null;
    }
}
