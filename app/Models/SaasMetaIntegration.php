<?php

declare(strict_types=1);

namespace App\Models;

use App\Data\Growth\MetaIntegrationCredentials;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasMetaIntegration extends Model
{
    use CentralConnection;

    protected $table = 'saas_meta_integrations';

    protected $fillable = [
        'owner_scope',
        'tenant_id',
        'name',
        'meta_ads_enabled',
        'ad_account_id',
        'access_token',
        'api_version',
        'mcp_enabled',
        'mcp_server_url',
        'mcp_auth_token',
        'last_synced_at',
        'last_sync_status',
        'last_sync_error',
    ];

    /**
     * Oculta los secretos por defecto al serializar el modelo.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'access_token',
        'mcp_auth_token',
    ];

    protected $casts = [
        'meta_ads_enabled' => 'boolean',
        'access_token' => 'encrypted',
        'mcp_enabled' => 'boolean',
        'mcp_auth_token' => 'encrypted',
        'last_synced_at' => 'datetime',
    ];

    /**
     * Convierte la configuración persistida en un DTO inmutable de credenciales.
     */
    public function toCredentials(): MetaIntegrationCredentials
    {
        return MetaIntegrationCredentials::fromModel($this);
    }
}
