<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\SaasMetaAdMetric;
use App\Models\User;

class SaasMetaAdMetricPolicy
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
     * Permite consultar métricas de Growth / Meta Ads a administradores globales en contexto maestro.
     */
    public function viewAny(User $user): bool
    {
        return $this->isMasterContext() && $this->hasRole($user, [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
        ]);
    }

    /**
     * Permite disparar la sincronización manual de solo lectura con Meta Ads.
     */
    public function sync(User $user, ?SaasMetaAdMetric $metric = null): bool
    {
        return $this->viewAny($user);
    }
}
