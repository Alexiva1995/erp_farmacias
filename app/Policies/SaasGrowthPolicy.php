<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\User;

class SaasGrowthPolicy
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
     * Verifica si el usuario tiene rol administrativo central autorizado.
     */
    protected function isCentralAdmin(User $user): bool
    {
        return $this->isMasterContext() && in_array((int) ($user->role_id ?? 0), [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
        ], true);
    }

    /**
     * Permite consultar métricas, scorecard, pipeline y proyecciones de Growth.
     */
    public function view(User $user): bool
    {
        return $this->isCentralAdmin($user);
    }

    /**
     * Permite crear/editar rocas, umbrales del scorecard y congelar snapshots mensuales.
     */
    public function manage(User $user): bool
    {
        return $this->isCentralAdmin($user);
    }
}
