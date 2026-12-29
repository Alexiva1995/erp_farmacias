<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\SaasSeller;
use App\Models\User;

class SaasSalesScriptPolicy
{
    protected function isMasterContext(): bool
    {
        if (!function_exists('tenancy') || !tenancy()->initialized) {
            return true;
        }

        return (bool) (tenancy()->tenant?->is_master ?? false);
    }

    protected function isGlobalAdmin(User $user): bool
    {
        return $this->isMasterContext() && in_array((int) ($user->role_id ?? 0), [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
        ], true);
    }

    public function viewAny(User $user): bool
    {
        if (!$this->isMasterContext()) {
            return false;
        }

        if ($this->isGlobalAdmin($user)) {
            return true;
        }

        if ((int) ($user->role_id ?? 0) !== RoleEnum::ASESOR_COMERCIAL->value) {
            return false;
        }

        return SaasSeller::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->where('access_enabled', true)
            ->exists();
    }

    public function manage(User $user): bool
    {
        return $this->isGlobalAdmin($user);
    }
}
