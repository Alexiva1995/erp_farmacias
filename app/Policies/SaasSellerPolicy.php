<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\SaasSeller;
use App\Models\User;

class SaasSellerPolicy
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
     * Verifica si el usuario tiene un rol autorizado para administrar el módulo SaaS.
     *
     * @param array<int, int> $allowedRoleIds
     */
    protected function hasRole(User $user, array $allowedRoleIds): bool
    {
        return in_array((int) ($user->role_id ?? 0), $allowedRoleIds, true);
    }

    /**
     * Determina si el usuario es administrador global del Tenant Maestro.
     */
    public function isGlobalAdmin(User $user): bool
    {
        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
        ]);
    }

    /**
     * Determina si el usuario está vinculado a un vendedor SaaS específico.
     */
    protected function ownsSeller(User $user, ?SaasSeller $seller): bool
    {
        if (!$seller) {
            return false;
        }

        return $seller->user_id !== null && (int) $seller->user_id === (int) $user->id;
    }

    /**
     * Listado global de vendedores: solo roles administrativos/supervisión/cobranzas.
     * Un vendedor (ASESOR_COMERCIAL) accede a su cartera vía endpoint /me.
     */
    public function viewAny(User $user): bool
    {
        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
            RoleEnum::SUPERVISOR->value,
            RoleEnum::COBRANZAS->value,
        ]);
    }

    /**
     * Determina si el usuario tiene un perfil de vendedor activo y con acceso habilitado.
     */
    protected function hasActiveSellerAccess(User $user): bool
    {
        return SaasSeller::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->where('access_enabled', true)
            ->exists();
    }

    /**
     * Ver su propio perfil de vendedor (endpoint /me) o cualquier vendedor para admins.
     */
    public function viewSelf(User $user): bool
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

        return $this->hasRole($user, [RoleEnum::ASESOR_COMERCIAL->value])
            && $this->hasActiveSellerAccess($user);
    }

    public function view(User $user, ?SaasSeller $seller = null): bool
    {
        if ($this->viewAny($user)) {
            return true;
        }

        if ($this->isMasterContext() && $this->hasRole($user, [RoleEnum::ASESOR_COMERCIAL->value])) {
            if ($seller === null) {
                return $this->hasActiveSellerAccess($user);
            }

            return $this->ownsSeller($user, $seller)
                && (bool) $seller->is_active
                && (bool) ($seller->access_enabled ?? false);
        }

        return false;
    }

    public function create(User $user): bool
    {
        return $this->isGlobalAdmin($user);
    }

    public function update(User $user, ?SaasSeller $seller = null): bool
    {
        return $this->isGlobalAdmin($user);
    }

    public function delete(User $user, ?SaasSeller $seller = null): bool
    {
        return $this->isGlobalAdmin($user);
    }

    public function assignTenant(User $user): bool
    {
        return $this->isGlobalAdmin($user);
    }

    public function manageAccess(User $user): bool
    {
        return $this->isGlobalAdmin($user);
    }

    public function manageCompensation(User $user): bool
    {
        return $this->isGlobalAdmin($user);
    }
}
