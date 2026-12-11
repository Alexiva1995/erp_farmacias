<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Product;
use App\Models\User;
use App\Services\Products\ProductPermissionService;

class ProductPolicy
{
    public function __construct(
        private ProductPermissionService $permissionService
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->permissionService->hasCapability($user, 'products.view');
    }

    public function view(User $user, ?Product $product = null): bool
    {
        return $this->permissionService->hasCapability($user, 'products.view');
    }

    public function viewPrice(User $user): bool
    {
        return $this->permissionService->hasCapability($user, 'products.view_price');
    }

    public function create(User $user): bool
    {
        return $this->permissionService->hasCapability($user, 'products.create');
    }

    public function update(User $user, ?Product $product = null): bool
    {
        return $this->permissionService->hasCapability($user, 'products.edit');
    }

    public function updateOrEditPrice(User $user, ?Product $product = null): bool
    {
        return $this->permissionService->hasAnyCapability($user, ['products.edit', 'products.edit_price']);
    }

    public function editPrice(User $user): bool
    {
        return $this->permissionService->hasCapability($user, 'products.edit_price');
    }

    public function viewCost(User $user): bool
    {
        return $this->permissionService->hasCapability($user, 'products.view_cost');
    }

    public function delete(User $user, ?Product $product = null): bool
    {
        return $this->permissionService->hasCapability($user, 'products.delete');
    }

    public function restore(User $user, ?Product $product = null): bool
    {
        return $this->permissionService->hasCapability($user, 'products.delete');
    }

    public function merge(User $user): bool
    {
        return $this->permissionService->hasCapability($user, 'products.merge');
    }

    public function export(User $user): bool
    {
        return $this->permissionService->hasCapability($user, 'products.export');
    }
}
