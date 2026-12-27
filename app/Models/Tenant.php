<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Concerns\HasDomains;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

class Tenant extends BaseTenant implements TenantWithDatabase
{
    use HasDatabase, HasDomains, SoftDeletes;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $casts = [
        'is_master' => 'boolean',
        'is_demo' => 'boolean',
        'exclude_from_inventory_count' => 'boolean',
        'can_create_branches' => 'boolean',
        'is_branch_active' => 'boolean',
        'max_branches' => 'integer',
        'seller_id' => 'integer',
    ];

    /**
     * Garantiza a nivel de modelo que no pueda duplicarse is_master = 1 en la BD central.
     */
    protected static function booted(): void
    {
        static::saving(function (self $tenant): void {
            if (!($tenant->is_master ?? false)) {
                return;
            }

            $anotherMasterExists = self::query()
                ->where('is_master', true)
                ->when($tenant->id !== null && $tenant->id !== '', fn ($q) => $q->where('id', '!=', $tenant->id))
                ->exists();

            if ($anotherMasterExists) {
                throw new \DomainException('Solo puede existir un Tenant Maestro (is_master = 1) en la BD central.');
            }
        });
    }

    public function getIncrementing(): bool
    {
        return false;
    }

    public function getKeyType(): string
    {
        return 'string';
    }

    public static function getCustomColumns(): array
    {
        return [
            'id',
            'parent_tenant_id',
            'company_name',
            'logo_path',
            'branch_code',
            'branch_address',
            'branch_phone',
            'can_create_branches',
            'max_branches',
            'is_branch_active',
            'is_master',
            'is_demo',
            'exclude_from_inventory_count',
            'seller_id',
            'vertical',
            'plan_id',
            'created_at',
            'updated_at',
            'deleted_at',
        ];
    }

    /**
     * Indica si este registro corresponde al Tenant Maestro de control SaaS.
     */
    public function isMaster(): bool
    {
        return (bool) ($this->is_master ?? false);
    }

    /**
     * Indica si este registro corresponde a un entorno demo no comercial.
     */
    public function isDemo(): bool
    {
        return (bool) ($this->is_demo ?? false);
    }

    /**
     * Indica si este tenant se excluye del conteo de inventario y stock del catálogo maestro.
     */
    public function isExcludedFromInventoryCount(): bool
    {
        return (bool) ($this->exclude_from_inventory_count ?? false);
    }

    public function parentTenant(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_tenant_id');
    }

    public function branches(): HasMany
    {
        return $this->hasMany(self::class, 'parent_tenant_id');
    }

    /**
     * Vendedor / ejecutivo comercial asignado actualmente a este tenant.
     */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(SaasSeller::class, 'seller_id');
    }

    /**
     * Suscripción SaaS asociada al tenant.
     */
    public function subscription(): HasOne
    {
        return $this->hasOne(SaasSubscription::class, 'tenant_id', 'id');
    }

    /**
     * Historial auditable de asignaciones y reasignaciones de vendedor.
     */
    public function sellerAssignments(): HasMany
    {
        return $this->hasMany(SaasSellerAssignment::class, 'tenant_id', 'id');
    }

    /**
     * Obtiene todos los tenants del mismo grupo corporativo (casa matriz + sucursales).
     */
    public function getCorporateGroupTenants()
    {
        $rootId = $this->parent_tenant_id ?: $this->id;
        return self::where('id', $rootId)
            ->orWhere('parent_tenant_id', $rootId)
            ->get();
    }
}
