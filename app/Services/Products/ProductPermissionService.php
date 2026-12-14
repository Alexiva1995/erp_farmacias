<?php

declare(strict_types=1);

namespace App\Services\Products;

use App\Models\User;

class ProductPermissionService
{
    /**
     * Obtiene la lista de capacidades de productos habilitadas para el usuario según su role_id.
     *
     * @return array<int, string>
     */
    public function getCapabilitiesForUser(?User $user): array
    {
        if (!$user || !$user->role_id) {
            return [];
        }

        $rolesMap = config('product_permissions.roles', []);
        $roleId = (int) $user->role_id;

        if (isset($rolesMap[$roleId])) {
            return array_values($rolesMap[$roleId]);
        }

        // Respaldo para roles administrativos creados con un ID distinto al 1 o 4 (ej. en tests)
        $roleName = strtolower((string) ($user->role?->name ?? ''));
        if (in_array($roleName, ['admin', 'administrador'], true)) {
            return array_values($rolesMap[1] ?? []);
        }

        return [];
    }

    /**
     * Verifica si el usuario posee una capacidad específica sobre productos.
     */
    public function hasCapability(?User $user, string $capability): bool
    {
        if (!$user) {
            return false;
        }

        return in_array($capability, $this->getCapabilitiesForUser($user), true);
    }

    /**
     * Verifica si el usuario posee al menos una de las capacidades indicadas.
     *
     * @param array<int, string> $capabilities
     */
    public function hasAnyCapability(?User $user, array $capabilities): bool
    {
        $userCapabilities = $this->getCapabilitiesForUser($user);

        foreach ($capabilities as $capability) {
            if (in_array($capability, $userCapabilities, true)) {
                return true;
            }
        }

        return false;
    }
}
