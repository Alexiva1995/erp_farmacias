<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\SaasGoogleMapsIntegration;
use App\Models\User;

class SaasGoogleMapsIntegrationPolicy
{
    /**
     * Verifica que la petición se ejecute en contexto maestro (central o tenant is_master).
     */
    protected function isMasterContext(): bool
    {
        if (!function_exists('tenancy') || !tenancy()->initialized) {
            return true;
        }

        return (bool) (tenancy()->tenant?->is_master ?? false);
    }

    /**
     * Verifica que el usuario sea administrador central autorizado.
     */
    protected function isCentralAdmin(User $user): bool
    {
        return $this->isMasterContext() && in_array((int) ($user->role_id ?? 0), [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
        ], true);
    }

    public function view(User $user, ?SaasGoogleMapsIntegration $integration = null): bool
    {
        return $this->isCentralAdmin($user);
    }

    public function update(User $user, ?SaasGoogleMapsIntegration $integration = null): bool
    {
        return $this->isCentralAdmin($user);
    }

    public function test(User $user, ?SaasGoogleMapsIntegration $integration = null): bool
    {
        return $this->isCentralAdmin($user);
    }
}
