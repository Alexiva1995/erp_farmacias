<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasGoogleMapsIntegration extends Model
{
    use CentralConnection;

    protected $table = 'saas_google_maps_integrations';

    protected $fillable = [
        'owner_scope',
        'enabled',
        'api_key',
        'browser_api_key',
        'default_country',
        'default_city',
        'last_tested_at',
        'last_test_status',
        'last_test_error',
    ];

    /**
     * Oculta las claves secretas por defecto al serializar el modelo.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'api_key',
        'browser_api_key',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'api_key' => 'encrypted',
        'browser_api_key' => 'encrypted',
        'last_tested_at' => 'datetime',
    ];
}
