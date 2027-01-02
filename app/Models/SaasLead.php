<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SaasLeadChannelEnum;
use App\Enums\SaasLeadPriorityEnum;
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
        'external_id',
        'pharmacy_name',
        'vertical',
        'owner_name',
        'legal_representative',
        'phone',
        'phone_normalized',
        'phone_secondary',
        'whatsapp',
        'email',
        'rif',
        'business_type',
        'category',
        'chain',
        'state_name',
        'city',
        'city_key',
        'zone',
        'region',
        'address',
        'google_maps_url',
        'google_place_id',
        'latitude',
        'longitude',
        'channel',
        'status',
        'priority',
        'next_follow_up_at',
        'last_contact_at',
        'manually_edited_at',
        'seller_id',
        'converted_tenant_id',
        'notes',
        'extra',
        'source',
        'current_system',
        'main_pain_point',
        'main_objection',
        'demo_scheduled_at',
        'demo_done_at',
        'trial_started_at',
        'first_paid_at',
        'protected_until',
        'lost_reason',
    ];

    protected $casts = [
        'channel' => SaasLeadChannelEnum::class,
        'status' => SaasLeadStatusEnum::class,
        'priority' => SaasLeadPriorityEnum::class,
        'next_follow_up_at' => 'date:Y-m-d',
        'last_contact_at' => 'datetime',
        'manually_edited_at' => 'datetime',
        'demo_scheduled_at' => 'datetime',
        'demo_done_at' => 'datetime',
        'trial_started_at' => 'date:Y-m-d',
        'first_paid_at' => 'date:Y-m-d',
        'protected_until' => 'date:Y-m-d',
        'seller_id' => 'integer',
        'latitude' => 'float',
        'longitude' => 'float',
        'extra' => 'array',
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

    /**
     * Indica si el prospecto mantiene protección comercial vigente para su vendedora.
     */
    public function isProtected(): bool
    {
        return $this->seller_id !== null
            && $this->protected_until !== null
            && $this->protected_until->startOfDay()->gte(now()->startOfDay());
    }
}
