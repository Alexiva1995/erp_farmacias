<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\SaasInvoice;
use App\Models\Tenant;
use App\Models\User;

class SaasInvoicePolicy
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
     * Verifica si el usuario tiene un rol autorizado para operar facturación SaaS.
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

    public function view(User $user, ?SaasInvoice $invoice = null): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Excluye explícitamente a los tenants maestros de la emisión de facturas.
     */
    public function create(User $user, ?Tenant $tenant = null): bool
    {
        if ($tenant && $tenant->isMaster()) {
            return false;
        }

        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
            RoleEnum::COBRANZAS->value,
        ]);
    }

    public function update(User $user, ?SaasInvoice $invoice = null): bool
    {
        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
            RoleEnum::COBRANZAS->value,
        ]);
    }

    public function void(User $user, ?SaasInvoice $invoice = null): bool
    {
        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
        ]);
    }

    public function registerPayment(User $user, ?SaasInvoice $invoice = null): bool
    {
        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
            RoleEnum::COBRANZAS->value,
        ]);
    }

    public function delete(User $user, ?SaasInvoice $invoice = null): bool
    {
        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
        ]);
    }
}
