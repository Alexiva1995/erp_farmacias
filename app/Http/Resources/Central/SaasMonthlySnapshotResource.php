<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaasMonthlySnapshotResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'period' => $this->period,
            'active_start' => (int) $this->active_start,
            'new_from_ads' => (int) $this->new_from_ads,
            'new_from_reps' => (int) $this->new_from_reps,
            'new_organic' => (int) $this->new_organic,
            'churned' => (int) $this->churned,
            'active_end' => (int) $this->active_end,
            'mrr_real_usd' => (float) $this->mrr_real_usd,
            'collected_real_usd' => (float) $this->collected_real_usd,
            'meta_ads_spend_usd' => (float) $this->meta_ads_spend_usd,
            'reps_cost_usd' => (float) $this->reps_cost_usd,
            'fixed_costs_usd' => (float) $this->fixed_costs_usd,
            'net_cashflow_usd' => (float) $this->net_cashflow_usd,
            'leads_ads_count' => (int) $this->leads_ads_count,
            'cpl_real_usd' => (float) $this->cpl_real_usd,
            'cac_real_usd' => (float) $this->cac_real_usd,
            'churn_rate_pct' => (float) $this->churn_rate_pct,
            'is_closed' => (bool) $this->is_closed,
            'closed_at' => $this->closed_at?->toISOString(),
            'notes' => $this->notes,
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
