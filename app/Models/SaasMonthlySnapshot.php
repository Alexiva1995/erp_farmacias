<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasMonthlySnapshot extends Model
{
    use CentralConnection;

    protected $table = 'saas_monthly_snapshots';

    protected $fillable = [
        'period',
        'active_start',
        'new_from_ads',
        'new_from_reps',
        'new_organic',
        'churned',
        'active_end',
        'mrr_real_usd',
        'collected_real_usd',
        'meta_ads_spend_usd',
        'reps_cost_usd',
        'fixed_costs_usd',
        'net_cashflow_usd',
        'leads_ads_count',
        'cpl_real_usd',
        'cac_real_usd',
        'churn_rate_pct',
        'is_closed',
        'closed_at',
        'closed_by',
        'notes',
    ];

    protected $casts = [
        'active_start' => 'integer',
        'new_from_ads' => 'integer',
        'new_from_reps' => 'integer',
        'new_organic' => 'integer',
        'churned' => 'integer',
        'active_end' => 'integer',
        'mrr_real_usd' => 'float',
        'collected_real_usd' => 'float',
        'meta_ads_spend_usd' => 'float',
        'reps_cost_usd' => 'float',
        'fixed_costs_usd' => 'float',
        'net_cashflow_usd' => 'float',
        'leads_ads_count' => 'integer',
        'cpl_real_usd' => 'float',
        'cac_real_usd' => 'float',
        'churn_rate_pct' => 'float',
        'is_closed' => 'boolean',
        'closed_at' => 'datetime',
        'closed_by' => 'integer',
    ];

    /**
     * Usuario administrador que congeló el cierre del mes.
     */
    public function closedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
