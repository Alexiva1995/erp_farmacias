<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Contracts\Repositories\SaasSellerRepositoryInterface;
use App\Contracts\Tenancy\SaasSellerServiceInterface;
use App\Models\SaasSeller;
use App\Models\SaasSellerAssignment;
use App\Models\SaasSubscription;
use App\Models\Tenant;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class SaasSellerService implements SaasSellerServiceInterface
{
    public function __construct(
        protected SaasSellerRepositoryInterface $repository
    ) {}

    /**
     * Resuelve el nombre de la conexión central de Tenancy.
     */
    protected function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }

    /**
     * @inheritDoc
     */
    public function getPaginatedSellers(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        return $this->repository->paginate($filters, $perPage);
    }

    /**
     * @inheritDoc
     */
    public function getSellerById(int $id): SaasSeller
    {
        $seller = $this->repository->findById($id);
        if (!$seller) {
            throw new InvalidArgumentException("El vendedor #{$id} no existe.");
        }

        return $seller;
    }

    /**
     * @inheritDoc
     */
    public function createSeller(array $data): SaasSeller
    {
        $data['code'] = strtoupper(trim((string) $data['code']));
        $data['commission_value'] = (float) ($data['commission_value'] ?? 0);
        $data['monthly_goal_usd'] = (float) ($data['monthly_goal_usd'] ?? 0);
        $data['is_active'] = (bool) ($data['is_active'] ?? true);

        return $this->repository->create($data);
    }

    /**
     * @inheritDoc
     */
    public function updateSeller(int $id, array $data): SaasSeller
    {
        $seller = $this->getSellerById($id);

        if (isset($data['code'])) {
            $data['code'] = strtoupper(trim((string) $data['code']));
        }
        if (array_key_exists('commission_value', $data)) {
            $data['commission_value'] = (float) $data['commission_value'];
        }
        if (array_key_exists('monthly_goal_usd', $data)) {
            $data['monthly_goal_usd'] = (float) $data['monthly_goal_usd'];
        }
        if (array_key_exists('is_active', $data)) {
            $data['is_active'] = (bool) $data['is_active'];
        }

        $updated = $this->repository->update($seller, $data);

        // Mantener sincronizado seller_name en suscripciones activas para retrocompatibilidad
        $centralSchema = Schema::connection($this->centralConnection());
        if (isset($data['name']) && $centralSchema->hasTable('saas_subscriptions') && $centralSchema->hasColumn('saas_subscriptions', 'seller_id')) {
            SaasSubscription::where('seller_id', $updated->id)->update(['seller_name' => $updated->name]);
        }

        return $updated->loadCount(['tenants' => fn ($q) => $q->where('is_master', false)]);
    }

    /**
     * @inheritDoc
     */
    public function deleteSeller(int $id): bool
    {
        $seller = $this->getSellerById($id);

        return $this->repository->delete($seller);
    }

    /**
     * @inheritDoc
     */
    public function getSellerPortfolio(int $sellerId, int $perPage = 25): LengthAwarePaginator
    {
        // Validar que el vendedor exista
        $this->getSellerById($sellerId);

        return $this->repository->paginatePortfolio($sellerId, $perPage);
    }

    /**
     * @inheritDoc
     */
    public function assignTenantToSeller(
        string $tenantId,
        ?int $newSellerId,
        ?string $reason = null,
        ?int $assignedBy = null,
        ?string $assignedByName = null
    ): SaasSellerAssignment {
        $centralConn = $this->centralConnection();

        return DB::connection($centralConn)->transaction(function () use ($centralConn, $tenantId, $newSellerId, $reason, $assignedBy, $assignedByName) {
            $tenant = Tenant::find($tenantId);
            if (!$tenant) {
                throw new InvalidArgumentException("La empresa '{$tenantId}' no existe.");
            }

            if ($tenant->isMaster()) {
                throw new DomainException('No se puede asignar cartera comercial al Tenant Maestro.');
            }

            $newSeller = null;
            if ($newSellerId !== null) {
                $newSeller = SaasSeller::find($newSellerId);
                if (!$newSeller) {
                    throw new InvalidArgumentException("El vendedor #{$newSellerId} no existe.");
                }
            }

            $previousSellerId = $tenant->seller_id ? (int) $tenant->seller_id : null;

            $tenant->seller_id = $newSeller?->id;
            $tenant->save();

            // Sincronizar también en saas_subscriptions para mantener consistencia con vistas existentes
            $centralSchema = Schema::connection($centralConn);
            if ($centralSchema->hasTable('saas_subscriptions')) {
                $updatePayload = [
                    'seller_name' => $newSeller?->name,
                ];
                if ($centralSchema->hasColumn('saas_subscriptions', 'seller_id')) {
                    $updatePayload['seller_id'] = $newSeller?->id;
                }
                SaasSubscription::where('tenant_id', $tenant->id)->update($updatePayload);
            }

            $assignment = $this->repository->createAssignment([
                'tenant_id' => (string) $tenant->id,
                'previous_seller_id' => $previousSellerId,
                'new_seller_id' => $newSeller?->id,
                'reason' => $reason,
                'assigned_by' => $assignedBy,
                'assigned_by_name' => $assignedByName,
                'assigned_at' => now(),
            ]);

            return $assignment->load([
                'tenant:id,company_name,vertical',
                'previousSeller:id,code,name',
                'newSeller:id,code,name',
            ]);
        });
    }

    /**
     * @inheritDoc
     */
    public function getAssignmentHistory(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        return $this->repository->paginateAssignments($filters, $perPage);
    }
}
