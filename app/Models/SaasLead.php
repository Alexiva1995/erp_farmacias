<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SaasLeadChannelEnum;
use App\Enums\SaasLeadStatusEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasLead extends Model
{
    use CentralConnection, SoftDeletes;

    protected $table = 'saas_leads';

    protected $fillable = [
        'pharmacy_name',
        'owner_name',
        'phone',
        'phone_normalized',
        'channel',
        'status',
        'next_follow_up_at',
        'seller_id',
        'converted_tenant_id',
        'notes',
        'current_system',
        'main_pain_point',
        'main_objection',
        'demo_scheduled_at',
        'source',
    ];

    protected $casts = [
        'channel' => SaasLeadChannelEnum::class,
        'status' => SaasLeadStatusEnum::class,
        'next_follow_up_at' => 'date:Y-m-d',
        'demo_scheduled_at' => 'datetime',
        'seller_id' => 'integer',
    ];

    /**
     * Vendedor comercial asignado al potencial cliente.
     */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(SaasSeller::class, 'seller_id');
    }

    /**
     * Tenant convertido en caso de que el prospecto haya sido instalado.
     */
    public function convertedTenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'converted_tenant_id');
    }
}
