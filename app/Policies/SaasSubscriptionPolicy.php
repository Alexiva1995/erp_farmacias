<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\SaasSubscription;
use App\Models\User;

class SaasSubscriptionPolicy
{
    /**
     * Determina si la petición actual se ejecuta en contexto maestro (central o tenant is_master).
     */
    protected function isMasterContext(): bool
    {
        if (!function_exists('tenancy') || !tenancy()->initialized) {
            return true;
        }

        return (bool) (tenancy()->tenant?->is_master ?? false);
    }

    /**
     * Verifica si el usuario tiene un rol autorizado para operar licencias SaaS.
     *
     * @param array<int, int> $allowedRoleIds
     */
    protected function hasRole(User $user, array $allowedRoleIds): bool
    {
        return in_array((int) ($user->role_id ?? 0), $allowedRoleIds, true);
    }

    public function viewAny(User $user): bool
    {
        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
            RoleEnum::SUPERVISOR->value,
            RoleEnum::COBRANZAS->value,
        ]);
    }

    public function view(User $user, ?SaasSubscription $subscription = null): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, ?SaasSubscription $subscription = null): bool
    {
        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
        ]);
    }

    public function changeStatus(User $user, ?SaasSubscription $subscription = null): bool
    {
        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
        ]);
    }

    public function processExpirations(User $user): bool
    {
        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
        ]);
    }

    public function managePlans(User $user): bool
    {
        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
        ]);
    }

    public function managePayments(User $user): bool
    {
        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
            RoleEnum::COBRANZAS->value,
        ]);
    }

    public function deletePayment(User $user): bool
    {
        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
        ]);
    }

    public function sendBillingEmail(User $user): bool
    {
        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
            RoleEnum::COBRANZAS->value,
        ]);
    }

    /**
     * Valida acceso a comprobantes de pago SaaS: roles administrativos/cobranzas
     * o el ASESOR_COMERCIAL dueño de la cartera del cliente asociado al pago.
     */
    public function viewPaymentProof(User $user, ?\App\Models\SaasSubscriptionPayment $payment = null): bool
    {
        if (!$this->isMasterContext()) {
            return false;
        }

        if ($this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
            RoleEnum::SUPERVISOR->value,
            RoleEnum::COBRANZAS->value,
        ])) {
            return true;
        }

        if (!$payment || !$this->hasRole($user, [RoleEnum::ASESOR_COMERCIAL->value])) {
            return false;
        }

        $seller = \App\Models\SaasSeller::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->where('access_enabled', true)
            ->first();

        if (!$seller) {
            return false;
        }

        $payment->loadMissing('subscription:id,tenant_id,seller_id');
        $subscriptionSellerId = (int) ($payment->subscription?->seller_id ?? 0);
        if ($subscriptionSellerId === (int) $seller->id) {
            return true;
        }

        if (!empty($payment->tenant_id)) {
            $tenantSellerId = (int) (\App\Models\Tenant::query()
                ->where('id', (string) $payment->tenant_id)
                ->value('seller_id') ?? 0);

            return $tenantSellerId === (int) $seller->id;
        }

        return false;
    }
}
