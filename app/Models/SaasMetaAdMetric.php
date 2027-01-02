<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasMetaAdMetric extends Model
{
    use CentralConnection;

    protected $table = 'saas_meta_ad_metrics';

    protected $fillable = [
        'date',
        'campaign_id',
        'campaign_name',
        'adset_id',
        'adset_name',
        'ad_id',
        'ad_name',
        'objective',
        'spend_usd',
        'impressions',
        'reach',
        'clicks',
        'video_plays',
        'messaging_conversations_started',
        'cost_per_conversation',
        'raw_payload',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'spend_usd' => 'decimal:4',
        'impressions' => 'integer',
        'reach' => 'integer',
        'clicks' => 'integer',
        'video_plays' => 'integer',
        'messaging_conversations_started' => 'integer',
        'cost_per_conversation' => 'decimal:4',
        'raw_payload' => 'array',
    ];
}
