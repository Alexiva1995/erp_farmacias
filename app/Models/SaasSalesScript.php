<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasSalesScript extends Model
{
    use CentralConnection;

    protected $table = 'saas_sales_scripts';

    protected $fillable = [
        'title',
        'stage',
        'body',
        'media_url',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];
}
