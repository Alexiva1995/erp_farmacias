<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\SaasLead;
use App\Models\SaasSeller;
use App\Models\User;

class SaasLeadPolicy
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
     * Verifica si el usuario posee rol administrativo autorizado.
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
     * Determina si el usuario es asesor comercial activo y habilitado.
     */
    protected function isActiveSeller(User $user): bool
    {
        if (!$this->hasRole($user, [RoleEnum::ASESOR_COMERCIAL->value])) {
            return false;
        }

        return SaasSeller::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->where('access_enabled', true)
            ->exists();
    }

    public function viewAny(User $user): bool
    {
        return $this->isGlobalAdmin($user) || ($this->isMasterContext() && $this->isActiveSeller($user));
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, ?SaasLead $lead = null): bool
    {
        if ($this->isGlobalAdmin($user)) {
            return true;
        }

        if (!$this->isMasterContext() || !$this->isActiveSeller($user)) {
            return false;
        }

        if ($lead === null) {
            return true;
        }

        $sellerId = SaasSeller::query()
            ->where('user_id', $user->id)
            ->value('id');

        return $sellerId !== null && (int) $lead->seller_id === (int) $sellerId;
    }

    public function delete(User $user, ?SaasLead $lead = null): bool
    {
        return $this->isGlobalAdmin($user);
    }

    public function import(User $user): bool
    {
        return $this->isGlobalAdmin($user);
    }

    public function export(User $user): bool
    {
        return $this->isGlobalAdmin($user);
    }
}
