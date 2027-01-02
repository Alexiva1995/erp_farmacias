<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Serializa el rendimiento agregado de un anuncio / video de Meta Ads.
 */
class SaasMetaAdMetricResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $spendUsd = round((float) ($this->spend_usd ?? 0), 2);
        $conversations = (int) ($this->messaging_conversations_started ?? 0);
        $costPerConversation = $conversations > 0
            ? round($spendUsd / $conversations, 2)
            : 0.0;
        $impressions = (int) ($this->impressions ?? 0);
        $clicks = (int) ($this->clicks ?? 0);
        $ctrPercent = $impressions > 0 ? round(($clicks / $impressions) * 100, 2) : 0.0;

        return [
            'ad_id' => (string) ($this->ad_id ?? ''),
            'ad_name' => (string) ($this->ad_name ?? 'Sin nombre'),
            'campaign_id' => $this->campaign_id ? (string) $this->campaign_id : null,
            'campaign_name' => $this->campaign_name ? (string) $this->campaign_name : null,
            'adset_id' => $this->adset_id ? (string) $this->adset_id : null,
            'adset_name' => $this->adset_name ? (string) $this->adset_name : null,
            'objective' => $this->objective ? (string) $this->objective : null,
            'spend_usd' => $spendUsd,
            'impressions' => $impressions,
            'reach' => (int) ($this->reach ?? 0),
            'clicks' => $clicks,
            'ctr_percent' => $ctrPercent,
            'video_plays' => (int) ($this->video_plays ?? 0),
            'messaging_conversations_started' => $conversations,
            'cost_per_conversation' => $costPerConversation,
            'active_days' => (int) ($this->active_days ?? 0),
            'last_date' => $this->last_date ? (string) $this->last_date : null,
        ];
    }
}
