<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\SaasSellerRepositoryInterface;
use App\Models\SaasSeller;
use App\Models\SaasSellerAssignment;
use App\Models\Tenant;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class SaasSellerRepository implements SaasSellerRepositoryInterface
{
    /**
     * @inheritDoc
     */
    public function paginate(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = SaasSeller::query()
            ->select([
                'id',
                'code',
                'name',
                'email',
                'phone',
                'user_id',
                'access_enabled',
                'commission_type',
                'commission_value',
                'compensation_rules',
                'monthly_goal_usd',
                'is_active',
                'notes',
                'created_at',
                'updated_at',
            ])
            ->withCount(['tenants' => fn ($q) => $q->where('is_master', false)]);

        if (isset($filters['is_active']) && $filters['is_active'] !== '' && $filters['is_active'] !== null) {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        if (!empty($filters['search'])) {
            $term = '%' . trim((string) $filters['search']) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('code', 'like', $term)
                    ->orWhere('name', 'like', $term)
                    ->orWhere('email', 'like', $term)
                    ->orWhere('phone', 'like', $term);
            });
        }

        return $query->orderBy('name', 'asc')->paginate($perPage);
    }

    /**
     * @inheritDoc
     */
    public function findById(int $id): ?SaasSeller
    {
        return SaasSeller::query()
            ->select([
                'id',
                'code',
                'name',
                'email',
                'phone',
                'user_id',
                'access_enabled',
                'commission_type',
                'commission_value',
                'compensation_rules',
                'monthly_goal_usd',
                'is_active',
                'notes',
                'created_at',
                'updated_at',
            ])
            ->withCount(['tenants' => fn ($q) => $q->where('is_master', false)])
            ->find($id);
    }

    /**
     * @inheritDoc
     */
    public function findByUserId(int $userId): ?SaasSeller
    {
        return SaasSeller::query()
            ->select([
                'id',
                'code',
                'name',
                'email',
                'phone',
                'user_id',
                'access_enabled',
                'commission_type',
                'commission_value',
                'compensation_rules',
                'monthly_goal_usd',
                'is_active',
                'notes',
                'created_at',
                'updated_at',
            ])
            ->withCount(['tenants' => fn ($q) => $q->where('is_master', false)])
            ->where('user_id', $userId)
            ->first();
    }

    /**
     * @inheritDoc
     */
    public function create(array $data): SaasSeller
    {
        return SaasSeller::create($data);
    }

    /**
     * @inheritDoc
     */
    public function update(SaasSeller $seller, array $data): SaasSeller
    {
        $seller->update($data);

        return $seller->fresh();
    }

    /**
     * @inheritDoc
     */
    public function delete(SaasSeller $seller): bool
    {
        return (bool) $seller->delete();
    }

    /**
     * @inheritDoc
     */
    public function paginatePortfolio(int $sellerId, int $perPage = 25): LengthAwarePaginator
    {
        return Tenant::query()
            ->select([
                'id',
                'parent_tenant_id',
                'company_name',
                'branch_code',
                'branch_phone',
                'can_create_branches',
                'max_branches',
                'is_branch_active',
                'is_master',
                'seller_id',
                'vertical',
                'plan_id',
                'data',
                'created_at',
                'updated_at',
            ])
            ->with([
                'domains:id,tenant_id,domain',
                'seller:id,code,name,is_active',
                'subscription',
            ])
            ->where('seller_id', $sellerId)
            ->where('is_master', false)
            ->orderBy('company_name', 'asc')
            ->paginate($perPage);
    }

    /**
     * @inheritDoc
     */
    public function createAssignment(array $data): SaasSellerAssignment
    {
        return SaasSellerAssignment::create($data);
    }

    /**
     * @inheritDoc
     */
    public function paginateAssignments(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = SaasSellerAssignment::query()
            ->select([
                'id',
                'tenant_id',
                'previous_seller_id',
                'new_seller_id',
                'reason',
                'assigned_by',
                'assigned_by_name',
                'assigned_at',
                'created_at',
            ])
            ->with([
                'tenant:id,company_name,vertical',
                'previousSeller:id,code,name',
                'newSeller:id,code,name',
            ]);

        if (!empty($filters['tenant_id'])) {
            $query->where('tenant_id', (string) $filters['tenant_id']);
        }

        if (!empty($filters['seller_id'])) {
            $sellerId = (int) $filters['seller_id'];
            $query->where(function ($q) use ($sellerId) {
                $q->where('new_seller_id', $sellerId)
                    ->orWhere('previous_seller_id', $sellerId);
            });
        }

        return $query->orderBy('assigned_at', 'desc')->orderBy('id', 'desc')->paginate($perPage);
    }
}
