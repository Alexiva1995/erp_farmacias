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
            RoleEnum::ASESOR_COMERCIAL->value,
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
            RoleEnum::ASESOR_COMERCIAL->value,
        ]);
    }
}
