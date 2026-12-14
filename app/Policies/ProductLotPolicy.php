<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ProductLot;
use App\Models\User;
use App\Services\Products\ProductPermissionService;

class ProductLotPolicy
{
    public function __construct(
        private ProductPermissionService $permissionService
    ) {}

    /**
     * Determina si el usuario puede listar o consultar lotes.
     */
    public function viewAny(User $user): bool
    {
        return $this->permissionService->hasCapability($user, 'products.view');
    }

    /**
     * Determina si el usuario puede ver un lote específico.
     */
    public function view(User $user, ?ProductLot $productLot = null): bool
    {
        return $this->permissionService->hasCapability($user, 'products.view');
    }

    /**
     * Determina si el usuario puede crear o ajustar lotes (incluye Supervisor y Almacén y Despacho).
     */
    public function create(User $user): bool
    {
        return $this->permissionService->hasAnyCapability($user, ['products.create', 'products.edit']);
    }

    /**
     * Determina si el usuario puede actualizar un lote.
     */
    public function update(User $user, ?ProductLot $productLot = null): bool
    {
        return $this->permissionService->hasCapability($user, 'products.edit');
    }

    /**
     * Determina si el usuario puede eliminar lotes.
     */
    public function delete(User $user, ?ProductLot $productLot = null): bool
    {
        return $this->permissionService->hasCapability($user, 'products.delete');
    }

    /**
     * Determina si el usuario puede visualizar costos del lote.
     */
    public function viewCost(User $user): bool
    {
        return $this->permissionService->hasCapability($user, 'products.view_cost');
    }

    /**
     * Determina si el usuario puede exportar lotes.
     */
    public function export(User $user): bool
    {
        return $this->permissionService->hasCapability($user, 'products.export');
    }
}
