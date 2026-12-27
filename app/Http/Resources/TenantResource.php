<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TenantResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Permitir serializar entradas de bases huérfanas sin intentar acceder a relaciones de modelo
        if (is_array($this->resource)) {
            return $this->resource;
        }

        $isRemote = (bool) ($this->is_remote ?? false);

        $domains = $this->whenLoaded('domains', function () {
            if ($this->domains->isEmpty() && !empty($this->id)) {
                return [
                    [
                        'id' => 0,
                        'domain' => "{$this->id}.tovaerp.com",
                    ],
                ];
            }

            return $this->domains->map(fn($d) => [
                'id' => $d->id,
                'domain' => $d->domain,
            ])->values()->all();
        });

        $plan = $this->plan ?? 'basic';
        $defaultPrice = $plan === 'pro' ? 50.0 : ($plan === 'enterprise' ? 499.0 : 30.0);

        $subscription = $this->relationLoaded('subscription') ? $this->getRelation('subscription') : null;
        if (!$this->relationLoaded('subscription')) {
            try {
                $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));
                if (\Illuminate\Support\Facades\Schema::connection($centralConn)->hasTable('saas_subscriptions')) {
                    $subscription = \App\Models\SaasSubscription::on($centralConn)
                        ->where('tenant_id', (string) $this->id)
                        ->first();
                }
            } catch (\Throwable) {
                $subscription = null;
            }
        }

        // Resolver vertical estrictamente desde datos centrales o metadata ya cargada (sin conectar a la BD del tenant)
        $vertical = $this->vertical
            ?: ($subscription?->vertical
                ?: ($this->business_type ?? 'pharmacy'));

        $seller = $this->relationLoaded('seller') ? $this->getRelation('seller') : null;

        $isMaster = (bool) ($this->is_master ?? false);
        $isDemo = (bool) ($this->is_demo ?? false);
        $excludeFromInventoryCount = (bool) ($this->exclude_from_inventory_count ?? false);
        $resolvedPlanCode = strtolower((string) ($subscription?->plan_code ?: $plan));
        $planLabel = match ($resolvedPlanCode) {
            'basic', 'esencial' => 'Esencial',
            'pro' => 'Pro',
            default => ucfirst($resolvedPlanCode),
        };

        $statusVal = $isMaster ? 'active' : ($subscription?->status ?? 'active');
        $statusEnum = \App\Enums\SaasSubscriptionStatusEnum::tryFrom((string) $statusVal) ?? \App\Enums\SaasSubscriptionStatusEnum::ACTIVE;
        $billingDate = $isMaster ? null : ($subscription?->current_period_ends_at?->format('Y-m-d') ?? $this->billing_date ?? null);

        $daysRemaining = null;
        if (!$isMaster && $billingDate) {
            try {
                $daysRemaining = (int) \Carbon\Carbon::today()->diffInDays(\Carbon\Carbon::parse((string) $billingDate)->startOfDay(), false);
            } catch (\Throwable) {
                $daysRemaining = null;
            }
        }

        return [
            'id' => $this->id,
            'company_name' => $this->company_name ?? $this->id,
            'logo_url' => !empty($this->logo_path)
                ? (str_starts_with((string) $this->logo_path, 'http')
                    ? (string) $this->logo_path
                    : '/api/public/tenants/' . urlencode((string) $this->id) . '/logo?v=' . substr(md5((string) $this->logo_path), 0, 8))
                : null,
            'database' => $isRemote ? null : $this->database()->getName(),
            'is_remote' => $isRemote,
            'is_master' => $isMaster,
            'is_demo' => $isDemo,
            'exclude_from_inventory_count' => $excludeFromInventoryCount,
            'is_orphan' => false,
            'vertical' => $vertical,
            'plan_id' => $this->plan_id ?? $subscription?->plan_code ?? $plan,
            'plan' => $resolvedPlanCode,
            'plan_label' => $planLabel,
            'billing_cycle' => $subscription?->billing_cycle ?: 'monthly',
            'monthly_price' => isset($this->monthly_price) ? (float) $this->monthly_price : ($subscription ? (float) $subscription->price_agreed_usd : $defaultPrice),
            'billing_date' => $billingDate,
            'grace_period_ends_at' => $subscription?->grace_period_ends_at?->format('Y-m-d'),
            'days_remaining' => $daysRemaining,
            'license_key' => $subscription?->license_key,
            'subscription_id' => $subscription?->id,
            'subscription_status' => $statusEnum->value,
            'subscription_status_label' => $statusEnum->label(),
            'subscription_status_color' => $statusEnum->color(),
            'can_operate' => $statusEnum->canOperate(),
            'contact_name' => $subscription?->contact_name,
            'contact_email' => $subscription?->contact_email,
            'contact_phone' => $subscription?->contact_phone ?? $this->branch_phone,
            'seller_id' => $this->seller_id ? (int) $this->seller_id : ($subscription?->seller_id ? (int) $subscription->seller_id : null),
            'seller' => $seller ? [
                'id' => $seller->id,
                'code' => $seller->code,
                'name' => $seller->name,
                'is_active' => (bool) $seller->is_active,
            ] : null,
            'seller_name' => $seller?->name ?? $subscription?->seller_name,
            'notes' => $subscription?->notes,
            'max_users' => (int) ($subscription?->max_users ?? 5),
            'parent_tenant_id' => $this->parent_tenant_id,
            'parent_company_name' => $this->whenLoaded('parentTenant', fn() => $this->parentTenant?->company_name ?? $this->parentTenant?->id),
            'branches_count' => $this->whenCounted('branches', fn() => (int) $this->branches_count, 0),
            'open_invoices_count' => (int) ($this->open_invoices_count ?? 0),
            'overdue_invoices_count' => (int) ($this->overdue_invoices_count ?? 0),
            'branch_code' => $this->branch_code,
            'can_create_branches' => (bool) ($this->can_create_branches ?? false),
            'max_branches' => (int) ($this->max_branches ?? $subscription?->max_branches ?? 5),
            'is_branch_active' => (bool) ($this->is_branch_active ?? true),
            'domains' => $domains,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
