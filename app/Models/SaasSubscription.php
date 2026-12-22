<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SaasBillingCycleEnum;
use App\Enums\SaasSubscriptionStatusEnum;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SaasSubscription extends Model
{
    use CentralConnection, SoftDeletes;

    protected $table = 'saas_subscriptions';

    protected $fillable = [
        'tenant_id',
        'company_name',
        'contact_name',
        'contact_email',
        'contact_phone',
        'domain',
        'vertical',
        'saas_plan_id',
        'plan_code',
        'billing_cycle',
        'license_key',
        'status',
        'price_agreed_usd',
        'starts_at',
        'trial_ends_at',
        'current_period_ends_at',
        'grace_period_ends_at',
        'suspended_at',
        'is_remote',
        'auto_renew',
        'max_users',
        'max_branches',
        'module_overrides',
        'seller_id',
        'seller_name',
        'notes',
    ];

    protected $casts = [
        'price_agreed_usd' => 'float',
        'starts_at' => 'date',
        'trial_ends_at' => 'date',
        'current_period_ends_at' => 'date',
        'grace_period_ends_at' => 'date',
        'suspended_at' => 'datetime',
        'is_remote' => 'boolean',
        'auto_renew' => 'boolean',
        'max_users' => 'integer',
        'max_branches' => 'integer',
        'module_overrides' => 'array',
        'seller_id' => 'integer',
    ];

    /**
     * Tenant asociado a esta suscripción.
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id', 'id');
    }

    /**
     * Vendedor formal asignado a esta suscripción.
     */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(SaasSeller::class, 'seller_id');
    }

    /**
     * Plan contratado.
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SaasPlan::class, 'saas_plan_id');
    }

    /**
     * Historial de pagos y renovaciones de la suscripción.
     */
    public function payments(): HasMany
    {
        return $this->hasMany(SaasSubscriptionPayment::class, 'saas_subscription_id');
    }

    /**
     * Cargos y facturas de licencia emitidas para la suscripción.
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(SaasInvoice::class, 'saas_subscription_id');
    }

    /**
     * Indica si la suscripción pertenece al Tenant Maestro (nunca vence ni se suspende).
     */
    public function isMasterTenant(): bool
    {
        if ($this->relationLoaded('tenant')) {
            return (bool) ($this->tenant?->is_master ?? false);
        }

        if (!$this->tenant_id) {
            return false;
        }

        return (bool) Tenant::where('id', $this->tenant_id)->value('is_master');
    }

    /**
     * Límite efectivo de usuarios (override de suscripción o valor del plan).
     */
    public function effectiveMaxUsers(): int
    {
        if ($this->max_users !== null && (int) $this->max_users > 0) {
            return (int) $this->max_users;
        }

        return (int) ($this->plan?->max_users ?? 5);
    }

    /**
     * Límite efectivo de sucursales (override de suscripción o valor del plan).
     */
    public function effectiveMaxBranches(): int
    {
        if ($this->max_branches !== null && (int) $this->max_branches > 0) {
            return (int) $this->max_branches;
        }

        return (int) ($this->plan?->max_branches ?? 1);
    }

    /**
     * Calcula los módulos efectivos combinando el plan base con module_overrides
     * y excluyendo módulos retirados del catálogo (ej. wholesale).
     *
     * Formatos soportados en module_overrides:
     * - Asociativo: {"bi": true, "telegram": false}
     * - Estructurado: {"enable": ["bi"], "disable": ["telegram"]}
     * - Lista simple (reemplaza los módulos del plan): ["tpv", "inventory"]
     *
     * @return array<int, string>
     */
    public function effectiveModules(): array
    {
        $retired = array_map(
            static fn (string $m): string => strtolower(trim($m)),
            (array) config('saas.retired_modules', ['wholesale'])
        );

        $baseModules = $this->plan ? $this->plan->sanitizedIncludedModules() : [];
        $overrides = $this->module_overrides;

        if (is_array($overrides) && !empty($overrides)) {
            if (array_is_list($overrides)) {
                $effective = $overrides;
            } elseif (array_key_exists('enable', $overrides) || array_key_exists('disable', $overrides)) {
                $effective = $baseModules;
                $toEnable = is_array($overrides['enable'] ?? null) ? $overrides['enable'] : [];
                $toDisable = array_map(
                    static fn (mixed $m): string => strtolower(trim((string) $m)),
                    is_array($overrides['disable'] ?? null) ? $overrides['disable'] : []
                );

                foreach ($toEnable as $module) {
                    if (is_string($module) && trim($module) !== '') {
                        $effective[] = strtolower(trim($module));
                    }
                }

                $effective = array_filter(
                    $effective,
                    static fn (string $m): bool => !in_array(strtolower(trim($m)), $toDisable, true)
                );
            } else {
                $map = [];
                foreach ($baseModules as $module) {
                    $map[strtolower(trim($module))] = true;
                }
                foreach ($overrides as $module => $enabled) {
                    $key = strtolower(trim((string) $module));
                    if ($key !== '') {
                        $map[$key] = (bool) $enabled;
                    }
                }
                $effective = array_keys(array_filter($map, static fn (bool $enabled): bool => $enabled));
            }
        } else {
            $effective = $baseModules;
        }

        $sanitized = [];
        foreach ($effective as $module) {
            if (!is_string($module)) {
                continue;
            }
            $normalized = strtolower(trim($module));
            if ($normalized !== '' && !in_array($normalized, $retired, true) && !in_array($normalized, $sanitized, true)) {
                $sanitized[] = $normalized;
            }
        }

        return $sanitized;
    }

    /**
     * Días restantes del periodo actual o prueba (negativo si ya venció).
     * Retorna null para tenants maestros o licencias vitalicias.
     */
    public function daysRemaining(?Carbon $referenceDate = null): ?int
    {
        if ($this->isMasterTenant()) {
            return null;
        }

        $cycle = SaasBillingCycleEnum::tryFrom((string) $this->billing_cycle) ?? SaasBillingCycleEnum::MONTHLY;
        if (!$cycle->isRecurring()) {
            return null;
        }

        $targetDate = ((string) $this->status === SaasSubscriptionStatusEnum::TRIAL->value && $this->trial_ends_at)
            ? $this->trial_ends_at
            : $this->current_period_ends_at;

        if (!$targetDate) {
            return null;
        }

        $today = ($referenceDate ? clone $referenceDate : Carbon::today())->startOfDay();

        return (int) $today->diffInDays(Carbon::parse($targetDate)->startOfDay(), false);
    }

    /**
     * Días restantes de la ventana de gracia (negativo si ya venció).
     * Retorna null para tenants maestros, licencias vitalicias o sin fecha de gracia.
     */
    public function graceDaysRemaining(?Carbon $referenceDate = null): ?int
    {
        if ($this->isMasterTenant()) {
            return null;
        }

        $cycle = SaasBillingCycleEnum::tryFrom((string) $this->billing_cycle) ?? SaasBillingCycleEnum::MONTHLY;
        if (!$cycle->isRecurring() || !$this->grace_period_ends_at) {
            return null;
        }

        $today = ($referenceDate ? clone $referenceDate : Carbon::today())->startOfDay();

        return (int) $today->diffInDays(Carbon::parse($this->grace_period_ends_at)->startOfDay(), false);
    }

    /**
     * Indica si la licencia tiene el periodo principal vencido respecto a la fecha de referencia.
     */
    public function isExpired(?Carbon $referenceDate = null): bool
    {
        $days = $this->daysRemaining($referenceDate);

        return $days !== null && $days < 0;
    }

    /**
     * Indica si la licencia se encuentra actualmente dentro de su ventana de gracia.
     */
    public function isInGracePeriod(?Carbon $referenceDate = null): bool
    {
        if ($this->isMasterTenant()) {
            return false;
        }

        if ((string) $this->status === SaasSubscriptionStatusEnum::GRACE->value) {
            return true;
        }

        $daysRemaining = $this->daysRemaining($referenceDate);
        $graceRemaining = $this->graceDaysRemaining($referenceDate);

        return $daysRemaining !== null
            && $daysRemaining < 0
            && $graceRemaining !== null
            && $graceRemaining >= 0;
    }
}
