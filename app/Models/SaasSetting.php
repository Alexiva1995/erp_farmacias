<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasSetting extends Model
{
    use CentralConnection;

    protected $table = 'saas_settings';

    protected $fillable = [
        'enforce_suspensions',
        'default_grace_days',
        'past_due_days_before_suspension',
        'default_cop_rate',
        'admin_notify_email',
        'binance_email',
        'bs_banco',
        'bs_cuenta',
        'bs_titular',
        'bs_cedula',
        'cop_cuenta',
        'cop_titular',
        'cop_cc',
        'commercial_compensation_rules',
        'updated_by',
    ];

    protected $casts = [
        'enforce_suspensions' => 'boolean',
        'default_grace_days' => 'integer',
        'past_due_days_before_suspension' => 'integer',
        'default_cop_rate' => 'float',
        'commercial_compensation_rules' => 'array',
        'updated_by' => 'integer',
    ];
}
