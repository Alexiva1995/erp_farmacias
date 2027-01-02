<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\SaasMetaIntegration;
use App\Models\User;

class SaasMetaIntegrationPolicy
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
     * Verifica si el usuario posee rol administrativo central autorizado.
     */
    protected function isCentralAdmin(User $user): bool
    {
        return $this->isMasterContext() && in_array((int) ($user->role_id ?? 0), [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
        ], true);
    }

    /**
     * Permite consultar la configuración de Meta Ads & MCP (con tokens enmascarados).
     */
    public function view(User $user, ?SaasMetaIntegration $integration = null): bool
    {
        return $this->isCentralAdmin($user);
    }

    /**
     * Permite actualizar credenciales y opciones de Meta Ads & MCP.
     */
    public function update(User $user, ?SaasMetaIntegration $integration = null): bool
    {
        return $this->isCentralAdmin($user);
    }

    /**
     * Permite ejecutar pruebas de conectividad de solo lectura contra Meta Graph API y MCP.
     */
    public function test(User $user, ?SaasMetaIntegration $integration = null): bool
    {
        return $this->isCentralAdmin($user);
    }
}
