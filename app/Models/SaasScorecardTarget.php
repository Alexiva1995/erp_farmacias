<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasScorecardTarget extends Model
{
    use CentralConnection;

    protected $table = 'saas_scorecard_targets';

    protected $fillable = [
        'metric_key',
        'label',
        'unit',
        'target_value',
        'warning_value',
        'direction',
        'sort_order',
    ];

    protected $casts = [
        'target_value' => 'float',
        'warning_value' => 'float',
        'sort_order' => 'integer',
    ];
}
