<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\MasterProductChangeRequest;
use App\Models\User;
use App\Services\Products\ProductPermissionService;

class MasterProductChangeRequestPolicy
{
    public function __construct(
        private ProductPermissionService $permissionService
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->permissionService->hasAnyCapability($user, ['products.edit', 'products.merge']);
    }

    public function approve(User $user, ?MasterProductChangeRequest $changeRequest = null): bool
    {
        return $this->permissionService->hasAnyCapability($user, ['products.edit', 'products.merge']);
    }

    public function reject(User $user, ?MasterProductChangeRequest $changeRequest = null): bool
    {
        return $this->permissionService->hasAnyCapability($user, ['products.edit', 'products.merge']);
    }
}
