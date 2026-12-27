<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\SaasSellerCommissionRepositoryInterface;
use App\Enums\SaasSellerCommissionStatusEnum;
use App\Models\SaasSellerCommission;
use App\Models\SaasSellerPayout;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\LengthAwarePaginator as ConcretePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SaasSellerCommissionRepository implements SaasSellerCommissionRepositoryInterface
{
    /**
     * Resuelve el nombre de la conexión central.
     */
    protected function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }

    /**
     * Verifica si la tabla saas_seller_commissions existe en la conexión central.
     */
    protected function hasCommissionsTable(): bool
    {
        return Schema::connection($this->centralConnection())->hasTable('saas_seller_commissions');
    }

    /**
     * @inheritDoc
     */
    public function paginateForSeller(int $sellerId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        if (!$this->hasCommissionsTable()) {
            return new ConcretePaginator([], 0, $perPage, 1);
        }

        $query = SaasSellerCommission::query()
            ->select([
                'id',
                'seller_id',
                'tenant_id',
                'client_name',
                'saas_invoice_id',
                'saas_subscription_payment_id',
                'route_log_id',
                'milestone_number',
                'concept',
                'description',
                'period',
                'earned_at',
                'cutoff_date',
                'base_amount_usd',
                'rate_percent',
                'commission_usd',
                'status',
                'payout_id',
                'created_at',
            ])
            ->with([
                'invoice:id,invoice_number',
                'payout:id,paid_at,payment_method,reference_number',
            ])
            ->where('seller_id', $sellerId);

        if (!empty($filters['only_unpaid'])) {
            $query->whereIn('status', SaasSellerCommissionStatusEnum::unpaidValues());
        } elseif (!empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        if (!empty($filters['concept'])) {
            $query->where('concept', (string) $filters['concept']);
        }

        if (!empty($filters['period'])) {
            $query->where('period', (string) $filters['period']);
        }

        if (!empty($filters['search'])) {
            $term = '%' . trim((string) $filters['search']) . '%';
            $query->where(static function ($q) use ($term): void {
                $q->where('client_name', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhere('tenant_id', 'like', $term);
            });
        }

        return $query
            ->orderByDesc('earned_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * @inheritDoc
     */
    public function getSummaryForSeller(int $sellerId): array
    {
        $empty = [
            'total_pending_usd' => 0.0,
            'ready_for_payout_usd' => 0.0,
            'in_progress_usd' => 0.0,
            'paid_total_usd' => 0.0,
            'unpaid_count' => 0,
        ];

        if (!$this->hasCommissionsTable()) {
            return $empty;
        }

        $rows = SaasSellerCommission::query()
            ->select([
                'status',
                DB::raw('SUM(commission_usd) as total_usd'),
                DB::raw('COUNT(*) as items_count'),
            ])
            ->where('seller_id', $sellerId)
            ->groupBy('status')
            ->get();

        $ready = 0.0;
        $inProgress = 0.0;
        $paid = 0.0;
        $unpaidCount = 0;

        foreach ($rows as $row) {
            $status = $row->status instanceof SaasSellerCommissionStatusEnum
                ? $row->status->value
                : (string) $row->status;
            $amount = (float) ($row->total_usd ?? 0);
            $count = (int) ($row->items_count ?? 0);

            if ($status === SaasSellerCommissionStatusEnum::CLOSED_FOR_PAYOUT->value) {
                $ready += $amount;
                $unpaidCount += $count;
            } elseif ($status === SaasSellerCommissionStatusEnum::PENDING->value) {
                $inProgress += $amount;
                $unpaidCount += $count;
            } elseif ($status === SaasSellerCommissionStatusEnum::PAID->value) {
                $paid += $amount;
            }
        }

        return [
            'total_pending_usd' => round($ready + $inProgress, 2),
            'ready_for_payout_usd' => round($ready, 2),
            'in_progress_usd' => round($inProgress, 2),
            'paid_total_usd' => round($paid, 2),
            'unpaid_count' => $unpaidCount,
        ];
    }

    /**
     * @inheritDoc
     */
    public function getUnpaidTotalsBySellerIds(array $sellerIds): array
    {
        if (empty($sellerIds) || !$this->hasCommissionsTable()) {
            return [];
        }

        return SaasSellerCommission::query()
            ->select(['seller_id', DB::raw('SUM(commission_usd) as total_usd')])
            ->whereIn('seller_id', $sellerIds)
            ->whereIn('status', SaasSellerCommissionStatusEnum::unpaidValues())
            ->groupBy('seller_id')
            ->pluck('total_usd', 'seller_id')
            ->map(static fn ($val): float => round((float) $val, 2))
            ->all();
    }

    /**
     * @inheritDoc
     */
    public function paginatePayouts(array $filters = [], int $perPage = 25): array
    {
        $query = SaasSellerPayout::query()
            ->select([
                'id',
                'seller_id',
                'period_from',
                'period_to',
                'first_month_usd',
                'recurring_usd',
                'bonuses_usd',
                'total_usd',
                'payment_method',
                'reference_number',
                'paid_at',
                'expense_id',
                'transaction_id',
                'notes',
                'paid_by',
                'created_at',
            ])
            ->with(['seller:id,name,code']);

        if ($this->hasCommissionsTable()) {
            $query->withCount('commissions');
        }

        if (!empty($filters['seller_id'])) {
            $query->where('seller_id', (int) $filters['seller_id']);
        }

        if (!empty($filters['payment_method'])) {
            $query->where('payment_method', (string) $filters['payment_method']);
        }

        if (!empty($filters['from'])) {
            $query->whereDate('paid_at', '>=', (string) $filters['from']);
        }

        if (!empty($filters['to'])) {
            $query->whereDate('paid_at', '<=', (string) $filters['to']);
        }

        if (!empty($filters['search'])) {
            $term = '%' . trim((string) $filters['search']) . '%';
            $query->where(static function ($q) use ($term): void {
                $q->where('reference_number', 'like', $term)
                    ->orWhere('notes', 'like', $term)
                    ->orWhereHas('seller', static function ($sq) use ($term): void {
                        $sq->where('name', 'like', $term)->orWhere('code', 'like', $term);
                    });
            });
        }

        $paidTotal = round((float) (clone $query)->sum('total_usd'), 2);
        $paginator = $query
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return [
            'paginator' => $paginator,
            'paid_total_usd' => $paidTotal,
        ];
    }
}
