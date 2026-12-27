<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Contracts\Repositories\SaasSellerCommissionRepositoryInterface;
use App\Contracts\Tenancy\SaasSellerPayoutServiceInterface;
use App\Contracts\Tenancy\SaasSellerServiceInterface;
use App\Enums\SaasSellerCommissionConceptEnum;
use App\Enums\SaasSellerCommissionStatusEnum;
use App\Models\SaasSellerCommission;
use App\Models\SaasSellerMilestoneSettlement;
use App\Models\SaasSellerPayout;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class SaasSellerPayoutService implements SaasSellerPayoutServiceInterface
{
    public function __construct(
        protected SaasSellerCommissionRepositoryInterface $commissionRepository,
        protected SaasSellerServiceInterface $sellerService,
        protected SaasAccountingBridgeService $accountingBridge
    ) {}

    /**
     * Resuelve el nombre de la conexión central.
     */
    protected function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }

    /**
     * @inheritDoc
     */
    public function getPaginatedPayouts(array $filters = [], int $perPage = 25): array
    {
        return $this->commissionRepository->paginatePayouts($filters, $perPage);
    }

    /**
     * @inheritDoc
     */
    public function createPayout(int $sellerId, array $data, ?int $paidBy = null): SaasSellerPayout
    {
        $seller = $this->sellerService->getSellerById($sellerId);
        $centralConn = $this->centralConnection();
        $schema = Schema::connection($centralConn);
        $hasCommissionsTable = $schema->hasTable('saas_seller_commissions');

        return DB::connection($centralConn)->transaction(function () use ($seller, $data, $paidBy, $schema, $hasCommissionsTable): SaasSellerPayout {
            /** @var Collection<int, SaasSellerCommission> $commissionsToSettle */
            $commissionsToSettle = collect();

            if ($hasCommissionsTable) {
                $requestedIds = array_values(array_unique(array_map('intval', (array) ($data['commission_ids'] ?? []))));

                if (!empty($requestedIds)) {
                    $commissionsToSettle = SaasSellerCommission::query()
                        ->where('seller_id', $seller->id)
                        ->whereIn('id', $requestedIds)
                        ->whereIn('status', SaasSellerCommissionStatusEnum::unpaidValues())
                        ->lockForUpdate()
                        ->get();

                    if ($commissionsToSettle->count() !== count($requestedIds)) {
                        throw new DomainException('Una o más comisiones seleccionadas ya fueron liquidadas o no pertenecen a este vendedor.');
                    }
                } elseif (!empty($data['settle_all_pending'])) {
                    $commissionsToSettle = SaasSellerCommission::query()
                        ->where('seller_id', $seller->id)
                        ->whereIn('status', SaasSellerCommissionStatusEnum::unpaidValues())
                        ->lockForUpdate()
                        ->get();

                    if ($commissionsToSettle->isEmpty()) {
                        throw new DomainException('No existen comisiones pendientes por liquidar para este vendedor.');
                    }
                }
            }

            $firstMonthUsd = round((float) ($data['first_month_usd'] ?? 0), 2);
            $recurringUsd = round((float) ($data['recurring_usd'] ?? 0), 2);
            $bonusesUsd = round((float) ($data['bonuses_usd'] ?? 0), 2);
            $totalUsd = isset($data['total_usd']) ? round((float) $data['total_usd'], 2) : 0.0;

            $periodFrom = !empty($data['period_from']) ? (string) $data['period_from'] : null;
            $periodTo = !empty($data['period_to']) ? (string) $data['period_to'] : null;

            if ($commissionsToSettle->isNotEmpty()) {
                $firstMonthUsd = 0.0;
                $recurringUsd = 0.0;
                $bonusesUsd = 0.0;

                foreach ($commissionsToSettle as $commission) {
                    $amount = (float) $commission->commission_usd;
                    $concept = $commission->concept instanceof SaasSellerCommissionConceptEnum
                        ? $commission->concept
                        : SaasSellerCommissionConceptEnum::tryFrom((string) $commission->concept);

                    if ($concept === SaasSellerCommissionConceptEnum::FIRST_MONTH_CLOSING) {
                        $firstMonthUsd += $amount;
                    } elseif ($concept === SaasSellerCommissionConceptEnum::RECURRING) {
                        $recurringUsd += $amount;
                    } else {
                        $bonusesUsd += $amount;
                    }
                }

                $firstMonthUsd = round($firstMonthUsd, 2);
                $recurringUsd = round($recurringUsd, 2);
                $bonusesUsd = round($bonusesUsd, 2);
                $totalUsd = round($firstMonthUsd + $recurringUsd + $bonusesUsd, 2);

                $minEarned = $commissionsToSettle->min('earned_at');
                $maxEarned = $commissionsToSettle->max('earned_at');
                $periodFrom = $periodFrom ?: ($minEarned ? Carbon::parse($minEarned)->toDateString() : now()->startOfMonth()->toDateString());
                $periodTo = $periodTo ?: ($maxEarned ? Carbon::parse($maxEarned)->toDateString() : now()->toDateString());
            }

            if ($totalUsd <= 0) {
                throw new DomainException('El monto total a liquidar debe ser mayor a cero.');
            }

            $periodFrom = $periodFrom ?: now()->startOfMonth()->toDateString();
            $periodTo = $periodTo ?: now()->toDateString();
            if ($periodTo < $periodFrom) {
                $periodTo = $periodFrom;
            }

            $paidAt = !empty($data['paid_at']) ? Carbon::parse((string) $data['paid_at']) : now();

            $payout = SaasSellerPayout::create([
                'seller_id' => (int) $seller->id,
                'period_from' => $periodFrom,
                'period_to' => $periodTo,
                'first_month_usd' => $firstMonthUsd,
                'recurring_usd' => $recurringUsd,
                'bonuses_usd' => $bonusesUsd,
                'total_usd' => $totalUsd,
                'payment_method' => (string) $data['payment_method'],
                'reference_number' => $data['reference_number'] ?? null,
                'paid_at' => $paidAt,
                'notes' => $data['notes'] ?? null,
                'paid_by' => $paidBy,
            ]);

            if ($commissionsToSettle->isNotEmpty()) {
                SaasSellerCommission::query()
                    ->whereIn('id', $commissionsToSettle->pluck('id')->all())
                    ->update([
                        'status' => SaasSellerCommissionStatusEnum::PAID->value,
                        'payout_id' => (int) $payout->id,
                    ]);

                // Registrar hitos liquidados en saas_seller_milestone_settlements para trazabilidad histórica
                if ($schema->hasTable('saas_seller_milestone_settlements')) {
                    foreach ($commissionsToSettle as $commission) {
                        if ($commission->milestone_number !== null) {
                            SaasSellerMilestoneSettlement::firstOrCreate(
                                [
                                    'seller_id' => (int) $seller->id,
                                    'milestone_number' => (int) $commission->milestone_number,
                                ],
                                [
                                    'period' => (string) $commission->period,
                                    'active_clients_count' => 0,
                                    'bonus_usd' => (float) $commission->commission_usd,
                                    'settled_by' => $paidBy,
                                    'settled_at' => $paidAt,
                                ]
                            );
                        }
                    }
                }
            }

            $this->accountingBridge->createSellerPayoutAccounting($payout, $paidBy);

            return $payout->fresh(['seller:id,name,code'])->loadCount('commissions');
        });
    }

    /**
     * @inheritDoc
     */
    public function deletePayout(int $sellerId, int $payoutId): bool
    {
        $centralConn = $this->centralConnection();
        $schema = Schema::connection($centralConn);
        $hasCommissionsTable = $schema->hasTable('saas_seller_commissions');

        return DB::connection($centralConn)->transaction(function () use ($sellerId, $payoutId, $hasCommissionsTable): bool {
            $payout = SaasSellerPayout::query()
                ->where('seller_id', $sellerId)
                ->find($payoutId);

            if (!$payout) {
                throw new InvalidArgumentException('Liquidación no encontrada.');
            }

            $this->accountingBridge->removeSellerPayoutAccounting($payout);

            if ($hasCommissionsTable) {
                $todayStr = Carbon::now()->toDateString();
                $linked = SaasSellerCommission::query()
                    ->where('payout_id', $payout->id)
                    ->get();

                foreach ($linked as $commission) {
                    $isPastCutoff = $commission->cutoff_date !== null
                        && $commission->cutoff_date->toDateString() <= $todayStr;

                    $commission->update([
                        'payout_id' => null,
                        'status' => $isPastCutoff
                            ? SaasSellerCommissionStatusEnum::CLOSED_FOR_PAYOUT->value
                            : SaasSellerCommissionStatusEnum::PENDING->value,
                    ]);
                }
            }

            return (bool) $payout->delete();
        });
    }
}
