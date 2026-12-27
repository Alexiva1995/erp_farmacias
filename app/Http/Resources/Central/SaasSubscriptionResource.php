<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use App\Enums\SaasBillingCycleEnum;
use App\Enums\SaasSubscriptionStatusEnum;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaasSubscriptionResource extends JsonResource
{
    /**
     * Transformar el recurso en un arreglo.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = SaasSubscriptionStatusEnum::tryFrom((string) $this->status) ?? SaasSubscriptionStatusEnum::ACTIVE;
        $cycleEnum = SaasBillingCycleEnum::tryFrom((string) $this->billing_cycle) ?? SaasBillingCycleEnum::MONTHLY;

        $isMaster = $this->isMasterTenant();
        $tenant = $this->relationLoaded('tenant') ? $this->getRelation('tenant') : null;
        $isDemo = (bool) ($tenant?->is_demo ?? false);
        $excludeFromInventoryCount = (bool) ($tenant?->exclude_from_inventory_count ?? false);
        $daysRemaining = $this->daysRemaining();
        $graceDaysRemaining = $this->graceDaysRemaining();
        $effectiveModules = $this->effectiveModules();

        $planCode = strtolower((string) ($this->plan_code ?: 'basic'));
        $defaultPlanLabel = match ($planCode) {
            'basic', 'esencial' => 'Esencial',
            'pro' => 'Pro',
            default => ucfirst($planCode),
        };
        $loadedPlanName = $this->relationLoaded('plan') ? $this->plan?->name : null;
        $commercialPlanName = ($loadedPlanName && !in_array(strtolower(trim($loadedPlanName)), ['basic', 'plan basic', 'plan básico', 'básico'], true))
            ? $loadedPlanName
            : $defaultPlanLabel;

        $logoPath = $tenant?->logo_path ?? null;
        $logoUrl = !empty($logoPath)
            ? (str_starts_with((string) $logoPath, 'http')
                ? (string) $logoPath
                : '/api/public/tenants/' . urlencode((string) $this->tenant_id) . '/logo?v=' . substr(md5((string) $logoPath), 0, 8))
            : null;

        $domains = null;
        if ($tenant && $tenant->relationLoaded('domains')) {
            $domains = $tenant->domains->isEmpty() && !empty($tenant->id)
                ? [['id' => 0, 'domain' => "{$tenant->id}.tovaerp.com"]]
                : $tenant->domains->map(static fn ($d): array => [
                    'id' => $d->id,
                    'domain' => $d->domain,
                ])->values()->all();
        }

        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'is_master' => $isMaster,
            'is_demo' => $isDemo,
            'exclude_from_inventory_count' => $excludeFromInventoryCount,
            'company_name' => $this->company_name,
            'logo_url' => $logoUrl,
            'domains' => $domains,
            'contact_name' => $this->contact_name,
            'contact_email' => $this->contact_email,
            'contact_phone' => $this->contact_phone,
            'domain' => $this->domain,
            'vertical' => $this->vertical ?: 'pharmacy',
            'saas_plan_id' => $this->saas_plan_id,
            'plan_code' => $planCode,
            'plan_name' => $commercialPlanName,
            'billing_cycle' => $cycleEnum->value,
            'billing_cycle_label' => $cycleEnum->label(),
            'license_key' => $this->license_key,
            'status' => $statusEnum->value,
            'status_label' => $statusEnum->label(),
            'status_color' => $statusEnum->color(),
            'can_operate' => $isMaster ? true : $statusEnum->canOperate(),
            'is_expired' => $this->isExpired(),
            'is_in_grace' => $this->isInGracePeriod(),
            'price_agreed_usd' => (float) $this->price_agreed_usd,
            'mrr_equivalent_usd' => round((float) $this->price_agreed_usd / max(1, $cycleEnum->monthsCount()), 2),
            'starts_at' => $this->starts_at?->format('Y-m-d'),
            'trial_ends_at' => $this->trial_ends_at?->format('Y-m-d'),
            'current_period_ends_at' => $this->current_period_ends_at?->format('Y-m-d'),
            'grace_period_ends_at' => $this->grace_period_ends_at?->format('Y-m-d'),
            'grace_ends_at' => $this->grace_period_ends_at?->format('Y-m-d'),
            'days_remaining' => $daysRemaining,
            'grace_days_remaining' => $graceDaysRemaining,
            'suspended_at' => $this->suspended_at?->toIso8601String(),
            'is_remote' => (bool) $this->is_remote,
            'auto_renew' => (bool) $this->auto_renew,
            'max_users' => $this->max_users !== null ? (int) $this->max_users : null,
            'max_branches' => $this->max_branches !== null ? (int) $this->max_branches : null,
            'can_create_branches' => $this->relationLoaded('tenant') && $this->tenant
                ? (bool) $this->tenant->can_create_branches
                : ($this->effectiveMaxBranches() > 1),
            'tenant_created_at' => $this->relationLoaded('tenant') && $this->tenant?->created_at
                ? $this->tenant->created_at->format('Y-m-d')
                : $this->created_at?->format('Y-m-d'),
            'effective_max_users' => $this->effectiveMaxUsers(),
            'effective_max_branches' => $this->effectiveMaxBranches(),
            'module_overrides' => $this->module_overrides ?? [],
            'effective_modules' => $effectiveModules,
            'seller_id' => $this->seller_id ? (int) $this->seller_id : null,
            'seller_code' => $this->whenLoaded('seller', fn () => $this->seller?->code),
            'seller_name' => $this->whenLoaded('seller', fn () => $this->seller?->name ?? $this->seller_name, $this->seller_name),
            'notes' => $this->notes,
            'payments' => SaasSubscriptionPaymentResource::collection($this->whenLoaded('payments')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
