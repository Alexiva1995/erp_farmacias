<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\SaasRoadmap;
use App\Models\SaasSeller;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class SaasRoadmapPolicy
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
     * Determina si el usuario tiene rol administrativo global.
     */
    public function isGlobalAdmin(User $user): bool
    {
        return $this->isMasterContext() && in_array((int) ($user->role_id ?? 0), [
            RoleEnum::ADMIN->value,
            RoleEnum::ADMINISTRADOR->value,
        ], true);
    }

    /**
     * Determina si el usuario es un asesor comercial activo y con acceso habilitado.
     */
    protected function isActiveSellerUser(User $user): bool
    {
        if ((int) ($user->role_id ?? 0) !== RoleEnum::ASESOR_COMERCIAL->value) {
            return false;
        }

        return SaasSeller::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->where('access_enabled', true)
            ->exists();
    }

    /**
     * Determina si el usuario puede acceder a la sección de hojas de ruta.
     */
    public function viewAny(User $user): bool
    {
        if (!$this->isMasterContext()) {
            return false;
        }

        return $this->isGlobalAdmin($user) || $this->isActiveSellerUser($user);
    }

    /**
     * Determina si el usuario puede ver una hoja de ruta específica.
     */
    public function view(User $user, SaasRoadmap $roadmap): bool
    {
        if (!$this->isMasterContext()) {
            return false;
        }

        if ($this->isGlobalAdmin($user)) {
            return true;
        }

        if (!$this->isActiveSellerUser($user)) {
            return false;
        }

        if ((int) ($roadmap->owner_user_id ?? 0) === (int) $user->id) {
            return true;
        }

        // Consultar directamente la tabla pivote central para evitar JOIN cruzado con la BD del tenant
        $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));

        return DB::connection($centralConn)->table('saas_roadmap_user')
            ->where('roadmap_id', $roadmap->id)
            ->where('user_id', $user->id)
            ->exists();
    }

    /**
     * Determina si el usuario puede crear hojas de ruta o administrar fases/asignaciones.
     */
    public function manage(User $user): bool
    {
        return $this->isGlobalAdmin($user);
    }

    /**
     * Determina si el usuario puede marcar/comentar tareas en una hoja de ruta.
     */
    public function updateTask(User $user, SaasRoadmap $roadmap): bool
    {
        if ($this->isGlobalAdmin($user)) {
            return true;
        }

        if (!$this->isMasterContext() || !$this->isActiveSellerUser($user)) {
            return false;
        }

        if ((int) ($roadmap->owner_user_id ?? 0) === (int) $user->id) {
            return true;
        }

        $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));

        return DB::connection($centralConn)->table('saas_roadmap_user')
            ->where('roadmap_id', $roadmap->id)
            ->where('user_id', $user->id)
            ->where('can_edit_tasks', true)
            ->exists();
    }
}
