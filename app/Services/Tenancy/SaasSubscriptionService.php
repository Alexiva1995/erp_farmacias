<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Contracts\Repositories\SaasSubscriptionRepositoryInterface;
use App\Contracts\Tenancy\SaasInvoiceServiceInterface;
use App\Contracts\Tenancy\SaasSubscriptionServiceInterface;
use App\Enums\SaasBillingCycleEnum;
use App\Enums\SaasSubscriptionStatusEnum;
use App\Helpers\FtpCrypt;
use App\Mail\PaymentProcessedMail;
use App\Models\GeneralSetting;
use App\Models\SaasPlan;
use App\Models\SaasSeller;
use App\Models\SaasSellerAssignment;
use App\Models\SaasSubscription;
use App\Models\SaasSubscriptionPayment;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SaasSubscriptionService implements SaasSubscriptionServiceInterface
{
    public function __construct(
        protected SaasSubscriptionRepositoryInterface $repository,
        protected ?SaasSettingsService $settingsService = null
    ) {
        $this->settingsService ??= app(SaasSettingsService::class);
    }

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
    public function getPlans(bool $onlyActive = false): Collection
    {
        if (!$this->hasSaasTables()) {
            return new Collection();
        }

        return $this->repository->getAllPlans($onlyActive);
    }

    /**
     * @inheritDoc
     */
    public function savePlan(array $data, ?int $id = null): SaasPlan
    {
        $data['code'] = strtolower(trim((string) $data['code']));
        $data['setup_fee_usd'] = (float) ($data['setup_fee_usd'] ?? 0);
        $data['trial_days'] = (int) ($data['trial_days'] ?? 14);
        $data['grace_days'] = (int) ($data['grace_days'] ?? $this->settingsService->defaultGraceDays());
        $data['is_active'] = (bool) ($data['is_active'] ?? true);

        if (isset($data['included_modules']) && is_array($data['included_modules'])) {
            $retired = array_map(
                static fn (string $m): string => strtolower(trim($m)),
                (array) config('saas.retired_modules', ['wholesale'])
            );

            $data['included_modules'] = array_values(array_filter(
                array_map(
                    static fn (mixed $m): string => is_string($m) ? strtolower(trim($m)) : '',
                    $data['included_modules']
                ),
                static fn (string $m): bool => $m !== '' && !in_array($m, $retired, true)
            ));
        }

        return $this->repository->savePlan($data, $id);
    }

    /**
     * @inheritDoc
     */
    public function deletePlan(int $id): bool
    {
        return $this->repository->deletePlan($id);
    }

    /**
     * @inheritDoc
     */
    public function syncTenantSubscription(Tenant $tenant, array $overrides = []): SaasSubscription
    {
        $existing = $this->repository->findByTenantId((string) $tenant->id);

        $planCode = strtolower((string) ($overrides['plan'] ?? $overrides['plan_code'] ?? $tenant->plan ?? $existing?->plan_code ?? 'basic'));
        $planModel = $this->repository->findPlanByCodeOrId($planCode);

        $defaultPrice = $planModel ? (float) $planModel->price_usd : ($planCode === 'pro' ? 50.0 : 30.0);
        $priceAgreed = isset($overrides['monthly_price'])
            ? (float) $overrides['monthly_price']
            : (isset($overrides['price_agreed_usd'])
                ? (float) $overrides['price_agreed_usd']
                : (isset($tenant->monthly_price) ? (float) $tenant->monthly_price : ($existing?->price_agreed_usd ?? $defaultPrice)));

        $billingCycle = (string) ($overrides['billing_cycle'] ?? $existing?->billing_cycle ?? $planModel?->billing_cycle ?? SaasBillingCycleEnum::MONTHLY->value);
        $billingCycleEnum = SaasBillingCycleEnum::tryFrom($billingCycle) ?? SaasBillingCycleEnum::MONTHLY;

        $rawStart = $overrides['starts_at'] ?? $overrides['start_date'] ?? null;
        $startsAt = !empty($rawStart)
            ? Carbon::parse((string) $rawStart)->format('Y-m-d')
            : ($existing?->starts_at
                ? Carbon::parse($existing->starts_at)->format('Y-m-d')
                : ($tenant->created_at ? $tenant->created_at->format('Y-m-d') : Carbon::today()->format('Y-m-d')));

        $periodEnd = $overrides['billing_date']
            ?? $overrides['current_period_ends_at']
            ?? $tenant->billing_date
            ?? ($existing?->current_period_ends_at
                ? $existing->current_period_ends_at->format('Y-m-d')
                : ($billingCycleEnum->isRecurring()
                    ? Carbon::parse($startsAt)->addMonthsNoOverflow(max(1, $billingCycleEnum->monthsCount()))->format('Y-m-d')
                    : null));

        $graceDays = (int) ($planModel?->grace_days ?? 5);
        $graceEnd = $overrides['grace_period_ends_at']
            ?? ($periodEnd ? Carbon::parse((string) $periodEnd)->addDays($graceDays)->format('Y-m-d') : null);

        $status = (string) ($overrides['status'] ?? $existing?->status ?? SaasSubscriptionStatusEnum::ACTIVE->value);

        $firstDomain = $overrides['domain']
            ?? ($tenant->relationLoaded('domains') ? $tenant->domains->first()?->domain : null)
            ?? $existing?->domain
            ?? "{$tenant->id}.tovaerp.com";

        $licenseKey = $existing?->license_key ?: $this->generateUniqueLicenseKey((string) $tenant->id, $planCode);

        $maxUsers = (int) ($overrides['max_users'] ?? $existing?->max_users ?? $planModel?->max_users ?? 5);
        $maxBranches = (int) ($overrides['max_branches'] ?? $tenant->max_branches ?? $existing?->max_branches ?? $planModel?->max_branches ?? 1);

        $resolvedSellerId = array_key_exists('seller_id', $overrides)
            ? (!empty($overrides['seller_id']) ? (int) $overrides['seller_id'] : null)
            : ($tenant->seller_id !== null ? (int) $tenant->seller_id : $existing?->seller_id);

        if ($resolvedSellerId !== null) {
            $resolvedSellerName = SaasSeller::where('id', $resolvedSellerId)->value('name')
                ?? (!empty($overrides['seller_name']) ? (string) $overrides['seller_name'] : $existing?->seller_name);
        } elseif (array_key_exists('seller_id', $overrides)) {
            // Limpiar siempre seller_name cuando se desasigna el vendedor
            $resolvedSellerName = null;
        } else {
            $resolvedSellerName = array_key_exists('seller_name', $overrides)
                ? ($overrides['seller_name'] ?: null)
                : $existing?->seller_name;
        }

        $attributes = [
            'company_name' => (string) ($overrides['company_name'] ?? $tenant->company_name ?? $tenant->id),
            'contact_name' => $overrides['contact_name'] ?? $overrides['admin_name'] ?? $existing?->contact_name,
            'contact_email' => $overrides['contact_email'] ?? $overrides['admin_email'] ?? $existing?->contact_email,
            'contact_phone' => $overrides['contact_phone'] ?? $tenant->branch_phone ?? $existing?->contact_phone,
            'domain' => $firstDomain,
            'vertical' => (string) ($overrides['vertical'] ?? $tenant->vertical ?? $existing?->vertical ?? 'pharmacy'),
            'saas_plan_id' => $planModel?->id ?? $existing?->saas_plan_id,
            'plan_code' => $planCode,
            'billing_cycle' => $billingCycle,
            'license_key' => $licenseKey,
            'status' => $status,
            'price_agreed_usd' => $priceAgreed,
            'starts_at' => $startsAt,
            'current_period_ends_at' => $periodEnd,
            'grace_period_ends_at' => $graceEnd,
            'suspended_at' => $status === SaasSubscriptionStatusEnum::SUSPENDED->value ? ($existing?->suspended_at ?? now()) : null,
            'is_remote' => (bool) ($overrides['is_remote'] ?? $tenant->is_remote ?? $existing?->is_remote ?? false),
            'max_users' => $maxUsers,
            'max_branches' => $maxBranches,
            'module_overrides' => array_key_exists('module_overrides', $overrides)
                ? $overrides['module_overrides']
                : $existing?->module_overrides,
            'seller_id' => $resolvedSellerId,
            'seller_name' => $resolvedSellerName,
            'notes' => $overrides['notes'] ?? $existing?->notes,
        ];

        $subscription = $this->repository->upsertForTenant((string) $tenant->id, $attributes);

        $this->flushTenantSubscriptionCache((string) $tenant->id);

        return $subscription;
    }

    /**
     * @inheritDoc
     */
    public function getDashboardMetrics(array $filters = []): array
    {
        $periodFrom = !empty($filters['from'])
            ? Carbon::parse((string) $filters['from'])->startOfDay()
            : Carbon::now()->startOfMonth();
        $periodTo = !empty($filters['to'])
            ? Carbon::parse((string) $filters['to'])->endOfDay()
            : Carbon::now()->endOfMonth();

        if (!$this->hasSaasTables()) {
            return [
                'period_from' => $periodFrom->format('Y-m-d'),
                'period_to' => $periodTo->format('Y-m-d'),
                'mrr_usd' => 0.0,
                'arr_usd' => 0.0,
                'collected_this_month_usd' => 0.0,
                'pending_approvals_count' => 0,
                'total_subscriptions' => 0,
                'active_count' => 0,
                'trial_count' => 0,
                'grace_count' => 0,
                'past_due_count' => 0,
                'suspended_count' => 0,
                'at_risk_count' => 0,
                'expiring_soon_count' => 0,
                'by_vertical' => [],
                'by_plan' => [],
            ];
        }

        // Leer tenants clientes (solo lectura, sin escrituras mutantes) excluyendo siempre is_master = true y bases no comerciales
        $nonCommercialIds = $this->nonCommercialTenantIds();
        $masterTenantIds = [];
        $validClientTenantIds = [];
        $centralSchema = Schema::connection($this->centralConnection());
        $hasTenantsTable = $centralSchema->hasTable('tenants');

        if ($hasTenantsTable) {
            $hasMasterCol = $centralSchema->hasColumn('tenants', 'is_master');
            $hasDemoCol = $centralSchema->hasColumn('tenants', 'is_demo');

            if ($hasMasterCol) {
                $masterTenantIds = Tenant::withTrashed()
                    ->where('is_master', true)
                    ->pluck('id')
                    ->map(static fn ($id): string => (string) $id)
                    ->all();
            }

            if ($hasDemoCol) {
                $demoTenantIds = Tenant::withTrashed()
                    ->where('is_demo', true)
                    ->pluck('id')
                    ->map(static fn ($id): string => strtolower((string) $id))
                    ->all();
                $nonCommercialIds = array_values(array_unique(array_merge($nonCommercialIds, $demoTenantIds)));
            }

            $tenantsQuery = Tenant::query()->select(['id']);
            if ($hasMasterCol) {
                $tenantsQuery->where(static function ($q): void {
                    $q->where('is_master', false)->orWhereNull('is_master');
                });
            }
            if ($hasDemoCol) {
                $tenantsQuery->where(static function ($q): void {
                    $q->where('is_demo', false)->orWhereNull('is_demo');
                });
            }

            $validClientTenantIds = $tenantsQuery
                ->pluck('id')
                ->map(static fn ($id): string => (string) $id)
                ->reject(static fn (string $id): bool => in_array(strtolower($id), $nonCommercialIds, true))
                ->values()
                ->all();
        }

        $excludedIds = array_values(array_unique(array_merge(
            array_map('strtolower', $masterTenantIds),
            $nonCommercialIds
        )));

        $subscriptions = $this->repository->getAllSubscriptions();
        $subscriptions = $subscriptions->reject(
            static function (SaasSubscription $sub) use ($excludedIds, $validClientTenantIds, $hasTenantsTable): bool {
                if ($sub->tenant_id === null || $sub->tenant_id === '') {
                    return false;
                }

                $tid = (string) $sub->tenant_id;
                if (in_array(strtolower($tid), $excludedIds, true)) {
                    return true;
                }

                // Excluir suscripciones huérfanas o ligadas a tenants eliminados con SoftDeletes
                if ($hasTenantsTable && !in_array($tid, $validClientTenantIds, true)) {
                    return true;
                }

                return false;
            }
        )->values();

        $sellerFilter = $filters['seller_id'] ?? null;
        $filterUnassigned = $sellerFilter === 'unassigned' || $sellerFilter === 'null';
        $sellerFilterId = (!$filterUnassigned && is_numeric($sellerFilter) && (int) $sellerFilter > 0)
            ? (int) $sellerFilter
            : null;

        if ($filterUnassigned) {
            $subscriptions = $subscriptions->filter(
                fn (SaasSubscription $sub) => ($sub->seller_id ?? $sub->tenant?->seller_id) === null
            )->values();
        } elseif ($sellerFilterId !== null) {
            $subscriptions = $subscriptions->filter(
                fn (SaasSubscription $sub) => (int) ($sub->seller_id ?? $sub->tenant?->seller_id ?? 0) === $sellerFilterId
            )->values();
        }

        $mrrUsd = 0.0;
        $activeCount = 0;
        $trialCount = 0;
        $graceCount = 0;
        $pastDueCount = 0;
        $suspendedCount = 0;
        $expiringSoonCount = 0;
        $byVertical = [];
        $byPlan = [];

        $today = Carbon::today();
        $inSevenDays = Carbon::today()->addDays(7);

        foreach ($subscriptions as $sub) {
            $status = (string) $sub->status;
            $cycle = SaasBillingCycleEnum::tryFrom((string) $sub->billing_cycle) ?? SaasBillingCycleEnum::MONTHLY;

            // MRR Operativo: solo sobre suscripciones activas o en periodo de gracia
            if (in_array($status, [
                SaasSubscriptionStatusEnum::ACTIVE->value,
                SaasSubscriptionStatusEnum::GRACE->value,
            ], true)) {
                $mrrUsd += (float) $sub->price_agreed_usd / max(1, $cycle->monthsCount());
            }

            if ($status === SaasSubscriptionStatusEnum::ACTIVE->value) {
                $activeCount++;
            } elseif ($status === SaasSubscriptionStatusEnum::TRIAL->value) {
                $trialCount++;
            } elseif ($status === SaasSubscriptionStatusEnum::GRACE->value) {
                $graceCount++;
            } elseif ($status === SaasSubscriptionStatusEnum::PAST_DUE->value) {
                $pastDueCount++;
            } elseif ($status === SaasSubscriptionStatusEnum::SUSPENDED->value) {
                $suspendedCount++;
            }

            if ($sub->current_period_ends_at) {
                $endDate = Carbon::parse($sub->current_period_ends_at)->startOfDay();
                if ($endDate->betweenIncluded($today, $inSevenDays) && $status !== SaasSubscriptionStatusEnum::CANCELLED->value) {
                    $expiringSoonCount++;
                }
            }

            $vKey = $this->resolveEffectiveVertical($sub);
            $byVertical[$vKey] = ($byVertical[$vKey] ?? 0) + 1;

            $pKey = strtolower((string) ($sub->plan_code ?: 'basic'));
            $byPlan[$pKey] = ($byPlan[$pKey] ?? 0) + 1;
        }

        $collectedQuery = SaasSubscriptionPayment::query()
            ->where('status', 'approved')
            ->whereBetween('paid_at', [$periodFrom, $periodTo]);

        $pendingQuery = SaasSubscriptionPayment::query()
            ->where('status', 'pending');

        if (!empty($excludedIds)) {
            $excludeNonCommercial = static function ($query) use ($excludedIds): void {
                $query->where(static function ($q) use ($excludedIds): void {
                    $q->whereNull('tenant_id')->orWhereNotIn(DB::raw('LOWER(tenant_id)'), $excludedIds);
                });
            };
            $excludeNonCommercial($collectedQuery);
            $excludeNonCommercial($pendingQuery);
        }

        if ($filterUnassigned) {
            $applyUnassigned = static function ($query): void {
                $query->where(function ($q) {
                    $q->whereHas('invoice', fn ($iq) => $iq->whereNull('seller_id'))
                        ->orWhere(function ($sq) {
                            $sq->whereNull('saas_invoice_id')
                                ->whereHas('subscription', fn ($subQ) => $subQ->whereNull('seller_id'));
                        });
                });
            };
            $applyUnassigned($collectedQuery);
            $applyUnassigned($pendingQuery);
        } elseif ($sellerFilterId !== null) {
            $applySeller = static function ($query) use ($sellerFilterId): void {
                $query->where(function ($q) use ($sellerFilterId) {
                    $q->whereHas('invoice', fn ($iq) => $iq->where('seller_id', $sellerFilterId))
                        ->orWhere(function ($sq) use ($sellerFilterId) {
                            $sq->whereNull('saas_invoice_id')
                                ->whereHas('subscription', fn ($subQ) => $subQ->where('seller_id', $sellerFilterId));
                        });
                });
            };
            $applySeller($collectedQuery);
            $applySeller($pendingQuery);
        }

        $collectedThisMonth = (float) $collectedQuery->sum('amount_usd');
        $pendingApprovalsCount = (int) $pendingQuery->count();

        return [
            'period_from' => $periodFrom->format('Y-m-d'),
            'period_to' => $periodTo->format('Y-m-d'),
            'mrr_usd' => round($mrrUsd, 2),
            'arr_usd' => round($mrrUsd * 12, 2),
            'collected_this_month_usd' => round($collectedThisMonth, 2),
            'pending_approvals_count' => $pendingApprovalsCount,
            'total_subscriptions' => $subscriptions->count(),
            'active_count' => $activeCount,
            'trial_count' => $trialCount,
            'grace_count' => $graceCount,
            'past_due_count' => $pastDueCount,
            'suspended_count' => $suspendedCount,
            'at_risk_count' => $graceCount + $pastDueCount + $suspendedCount,
            'expiring_soon_count' => $expiringSoonCount,
            'by_vertical' => $byVertical,
            'by_plan' => $byPlan,
        ];
    }

    /**
     * @inheritDoc
     */
    public function registerPaymentAndRenew(array $data, ?int $userId = null): SaasSubscriptionPayment
    {
        $autoApprove = (bool) ($data['auto_approve'] ?? true);

        $payment = DB::connection($this->centralConnection())->transaction(function () use ($data, $userId, $autoApprove) {
            $subscription = null;

            if (!empty($data['saas_subscription_id'])) {
                $subscription = $this->repository->findById((int) $data['saas_subscription_id']);
            }

            if (!$subscription && !empty($data['tenant_id'])) {
                $subscription = $this->repository->findByTenantId((string) $data['tenant_id']);
                if (!$subscription) {
                    $tenant = Tenant::find((string) $data['tenant_id']);
                    if ($tenant) {
                        $subscription = $this->syncTenantSubscription($tenant);
                    }
                }
            }

            if (!$subscription) {
                throw new InvalidArgumentException('No se encontró la suscripción o empresa especificada.');
            }

            $planCode = !empty($data['plan_code']) ? strtolower((string) $data['plan_code']) : $subscription->plan_code;
            $planModel = $this->repository->findPlanByCodeOrId($planCode);

            $cycle = SaasBillingCycleEnum::tryFrom((string) $subscription->billing_cycle) ?? SaasBillingCycleEnum::MONTHLY;
            $monthsToAdd = !empty($data['months_to_add']) ? (int) $data['months_to_add'] : $cycle->monthsCount();

            // Usar siempre la fecha de vencimiento acordada como base si existe (incluso si ya venció)
            $tenant = $subscription->tenant_id ? Tenant::find($subscription->tenant_id) : null;
            if ($tenant && $tenant->isMaster()) {
                throw new \DomainException('El Tenant Maestro no admite registro de pagos ni renovaciones comerciales.');
            }
            $baseEndDate = $subscription->current_period_ends_at ?? $tenant?->billing_date;

            $currentEnd = $baseEndDate
                ? Carbon::parse($baseEndDate)->startOfDay()
                : (!empty($data['paid_at']) ? Carbon::parse((string) $data['paid_at'])->startOfDay() : Carbon::today());

            $newEnd = !empty($data['period_ends_at'])
                ? Carbon::parse((string) $data['period_ends_at'])->startOfDay()
                : (clone $currentEnd)->addMonthsNoOverflow($monthsToAdd);
            $receiptNumber = 'SAAS-' . now()->format('Ymd') . '-' . strtoupper(Str::random(5));

            $exchangeRate = (float) ($data['exchange_rate'] ?? 1.0);
            $amountUsd = (float) $data['amount_usd'];
            $amountPaidCurrency = isset($data['amount_paid_currency'])
                ? (float) $data['amount_paid_currency']
                : round($amountUsd * $exchangeRate, 2);

            $paymentPayload = [
                'saas_subscription_id' => $subscription->id,
                'saas_invoice_id' => !empty($data['saas_invoice_id']) ? (int) $data['saas_invoice_id'] : null,
                'tenant_id' => $subscription->tenant_id,
                'plan_code' => $planCode,
                'receipt_number' => $receiptNumber,
                'amount_usd' => $amountUsd,
                'exchange_rate' => $exchangeRate,
                'amount_paid_currency' => $amountPaidCurrency,
                'currency' => (string) ($data['currency'] ?? 'USD'),
                'payment_method' => (string) ($data['payment_method'] ?? 'transfer'),
                'reference_number' => $data['reference_number'] ?? null,
                'status' => $autoApprove ? 'approved' : 'pending',
                'period_starts_at' => $currentEnd->format('Y-m-d'),
                'period_ends_at' => $newEnd->format('Y-m-d'),
                'paid_at' => !empty($data['paid_at']) ? Carbon::parse((string) $data['paid_at']) : now(),
                'reported_by' => $data['reported_by'] ?? ($autoApprove ? 'Administrador Central' : $subscription->company_name),
                'approved_by' => $autoApprove ? $userId : null,
                'notes' => $data['notes'] ?? null,
            ];

            if (!empty($data['saas_invoice_id'])) {
                $targetInvoice = \App\Models\SaasInvoice::find((int) $data['saas_invoice_id']);
                if ($targetInvoice && $targetInvoice->isVoided()) {
                    throw new \DomainException('No se pueden registrar pagos sobre una factura anulada.');
                }
            }

            if (Schema::connection($this->centralConnection())->hasColumn('saas_subscription_payments', 'payment_cycle_type')) {
                $cycleType = null;
                if (!empty($paymentPayload['saas_invoice_id'])) {
                    $linkedInv = \App\Models\SaasInvoice::find((int) $paymentPayload['saas_invoice_id']);
                    if ($linkedInv) {
                        $cycleType = app(SaasInvoiceServiceInterface::class)->resolvePaymentCycleType($linkedInv);
                    }
                }
                if ($cycleType === null) {
                    $hasPriorApproved = SaasSubscriptionPayment::query()
                        ->where('tenant_id', $subscription->tenant_id)
                        ->where('status', 'approved')
                        ->exists();
                    $hasPriorPaidInvoice = Schema::connection($this->centralConnection())->hasTable('saas_invoices')
                        && \App\Models\SaasInvoice::query()
                            ->where('tenant_id', $subscription->tenant_id)
                            ->where('status', 'paid')
                            ->exists();
                    $cycleType = ($hasPriorApproved || $hasPriorPaidInvoice) ? 'recurring' : 'first_month';
                }
                $paymentPayload['payment_cycle_type'] = $cycleType;
            }

            $payment = $this->repository->createPayment($paymentPayload);

            if ($autoApprove) {
                $agreedMonthlyPrice = $amountUsd > 0 ? round($amountUsd / max(1, $monthsToAdd), 2) : null;
                $this->applyRenewalToSubscription($subscription, $planModel, $planCode, $newEnd, $agreedMonthlyPrice);
                app(SaasAccountingBridgeService::class)->syncPaymentIncome($payment, $userId);
            }

            $this->syncLinkedInvoiceBalance($payment->saas_invoice_id ? (int) $payment->saas_invoice_id : null);

            return $payment->load('subscription');
        });

        if ($autoApprove) {
            $this->syncSellerCommissionForPayment($payment);
            $this->sendPaymentProcessedEmail($payment);
        }

        return $payment;
    }

    /**
     * @inheritDoc
     */
    public function approvePayment(int $paymentId, ?int $userId = null): SaasSubscriptionPayment
    {
        $shouldNotify = false;

        $payment = DB::connection($this->centralConnection())->transaction(function () use ($paymentId, $userId, &$shouldNotify) {
            $payment = $this->repository->findPaymentById($paymentId);
            if (!$payment || !$payment->subscription) {
                throw new InvalidArgumentException('Pago o suscripción no encontrada.');
            }

            if ($payment->status === 'approved') {
                return $payment;
            }

            $subscription = $payment->subscription;
            $planCode = $payment->plan_code ?: $subscription->plan_code;
            $planModel = $this->repository->findPlanByCodeOrId($planCode);

            $newEnd = $payment->period_ends_at
                ? Carbon::parse($payment->period_ends_at)
                : Carbon::today()->addMonth();

            $payment->update([
                'status' => 'approved',
                'approved_by' => $userId,
                'paid_at' => $payment->paid_at ?? now(),
            ]);

            $linkedInvoiceId = $payment->saas_invoice_id ? (int) $payment->saas_invoice_id : null;

            if ($linkedInvoiceId !== null && $linkedInvoiceId > 0) {
                // Si el pago está ligado a una SaasInvoice, recalcular saldo y renovar solo si la factura queda pagada
                // sin alterar price_agreed_usd por abonos parciales ni totales.
                $recalculatedInvoice = $this->syncLinkedInvoiceBalance($linkedInvoiceId);
                if ($recalculatedInvoice !== null && (string) $recalculatedInvoice->status === 'paid') {
                    $this->applyRenewalToSubscription($subscription, $planModel, $planCode, $newEnd, null);
                }
            } else {
                $monthsCovered = ($payment->period_starts_at && $payment->period_ends_at)
                    ? max(1, (int) Carbon::parse($payment->period_starts_at)->diffInMonths(Carbon::parse($payment->period_ends_at)))
                    : 1;
                $agreedMonthlyPrice = (float) $payment->amount_usd > 0
                    ? round((float) $payment->amount_usd / $monthsCovered, 2)
                    : null;

                $this->applyRenewalToSubscription($subscription, $planModel, $planCode, $newEnd, $agreedMonthlyPrice);
            }

            $shouldNotify = true;
            app(SaasAccountingBridgeService::class)->syncPaymentIncome($payment, $userId);

            return $payment->fresh(['subscription']);
        });

        if ($shouldNotify) {
            $this->syncSellerCommissionForPayment($payment);
            $this->sendPaymentProcessedEmail($payment);
        }

        return $payment;
    }

    /**
     * Genera automáticamente la comisión del vendedor asignado al aprobar o registrar un pago.
     */
    private function syncSellerCommissionForPayment(SaasSubscriptionPayment $payment): void
    {
        try {
            $sellerId = null;

            if (!empty($payment->saas_invoice_id)) {
                $sellerId = \App\Models\SaasInvoice::query()
                    ->where('id', (int) $payment->saas_invoice_id)
                    ->value('seller_id');
            }

            if (!$sellerId && $payment->subscription) {
                $sellerId = $payment->subscription->seller_id;
            }

            if (!$sellerId) {
                return;
            }

            app(\App\Contracts\Tenancy\SaasSellerCommissionServiceInterface::class)
                ->generatePendingCommissions((int) $sellerId, false);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('No se pudo generar automáticamente la comisión del vendedor tras el pago SaaS.', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @inheritDoc
     */
    public function rejectPayment(int $paymentId, ?string $notes = null): SaasSubscriptionPayment
    {
        $payment = $this->repository->findPaymentById($paymentId);
        if (!$payment) {
            throw new InvalidArgumentException('El registro de pago no existe.');
        }

        $payment->update([
            'status' => 'rejected',
            'notes' => $notes ?: $payment->notes,
        ]);

        app(SaasAccountingBridgeService::class)->removePaymentIncome($payment);
        $this->syncLinkedInvoiceBalance($payment->saas_invoice_id ? (int) $payment->saas_invoice_id : null);

        return $payment->fresh(['subscription']);
    }

    /**
     * @inheritDoc
     */
    public function updatePayment(int $paymentId, array $data): SaasSubscriptionPayment
    {
        $becameApproved = false;

        $payment = DB::connection($this->centralConnection())->transaction(function () use ($paymentId, $data, &$becameApproved) {
            $payment = $this->repository->findPaymentById($paymentId);
            if (!$payment) {
                throw new InvalidArgumentException('El registro de pago no existe.');
            }

            $previousStatus = (string) $payment->status;
            $newStatus = (string) ($data['status'] ?? $previousStatus);
            $syncSubscription = (bool) ($data['sync_subscription'] ?? true);

            $exchangeRate = (float) ($payment->exchange_rate ?: 1.0);
            $amountUsd = (float) $data['amount_usd'];

            $payment->update([
                'plan_code' => !empty($data['plan_code']) ? strtolower((string) $data['plan_code']) : $payment->plan_code,
                'amount_usd' => $amountUsd,
                'amount_paid_currency' => round($amountUsd * $exchangeRate, 2),
                'payment_method' => (string) $data['payment_method'],
                'reference_number' => $data['reference_number'] ?? null,
                'paid_at' => !empty($data['paid_at']) ? Carbon::parse((string) $data['paid_at']) : $payment->paid_at,
                'period_starts_at' => !empty($data['period_starts_at']) ? Carbon::parse((string) $data['period_starts_at'])->format('Y-m-d') : $payment->period_starts_at,
                'period_ends_at' => !empty($data['period_ends_at']) ? Carbon::parse((string) $data['period_ends_at'])->format('Y-m-d') : $payment->period_ends_at,
                'status' => $newStatus,
                'notes' => $data['notes'] ?? null,
            ]);

            $linkedInvoiceId = $payment->saas_invoice_id ? (int) $payment->saas_invoice_id : null;
            $recalculatedInvoice = $this->syncLinkedInvoiceBalance($linkedInvoiceId);

            $subscription = $payment->subscription;
            if ($syncSubscription && $subscription) {
                $planCode = (string) ($payment->plan_code ?: $subscription->plan_code);
                $planModel = $this->repository->findPlanByCodeOrId($planCode);

                if ($newStatus === 'approved' && $payment->period_ends_at) {
                    if ($linkedInvoiceId !== null && $linkedInvoiceId > 0) {
                        // Si el pago está ligado a una factura, renovar solo cuando quede totalmente saldada
                        // y sin alterar price_agreed_usd por abonos parciales ni totales.
                        if ($recalculatedInvoice !== null && (string) $recalculatedInvoice->status === 'paid') {
                            $this->applyRenewalToSubscription(
                                $subscription,
                                $planModel,
                                $planCode,
                                Carbon::parse($payment->period_ends_at)->startOfDay(),
                                null
                            );
                        }
                    } else {
                        $monthsCovered = ($payment->period_starts_at && $payment->period_ends_at)
                            ? max(1, (int) Carbon::parse($payment->period_starts_at)->diffInMonths(Carbon::parse($payment->period_ends_at)))
                            : 1;
                        $agreedMonthlyPrice = (float) $payment->amount_usd > 0
                            ? round((float) $payment->amount_usd / $monthsCovered, 2)
                            : null;

                        $this->applyRenewalToSubscription(
                            $subscription,
                            $planModel,
                            $planCode,
                            Carbon::parse($payment->period_ends_at)->startOfDay(),
                            $agreedMonthlyPrice
                        );
                    }
                } elseif ($previousStatus === 'approved' && $newStatus !== 'approved' && $payment->period_starts_at) {
                    $this->revertSubscriptionToPeriodDate($subscription, $payment->period_starts_at->format('Y-m-d'));
                }
            }

            if ($previousStatus !== 'approved' && $newStatus === 'approved') {
                $becameApproved = true;
            }

            app(SaasAccountingBridgeService::class)->syncPaymentIncome($payment);

            return $payment->fresh(['subscription']);
        });

        if ($becameApproved) {
            $this->sendPaymentProcessedEmail($payment);
        }

        return $payment;
    }

    /**
     * @inheritDoc
     */
    public function deletePayment(int $paymentId): bool
    {
        return DB::connection($this->centralConnection())->transaction(function () use ($paymentId) {
            $payment = $this->repository->findPaymentById($paymentId);
            if (!$payment) {
                throw new InvalidArgumentException('El registro de pago no existe.');
            }

            $subscription = $payment->subscription;
            $shouldRevert = $subscription
                && $payment->status === 'approved'
                && $payment->period_starts_at
                && $subscription->current_period_ends_at
                && $payment->period_ends_at
                && $subscription->current_period_ends_at->format('Y-m-d') === $payment->period_ends_at->format('Y-m-d');

            if ($shouldRevert) {
                $this->revertSubscriptionToPeriodDate($subscription, $payment->period_starts_at->format('Y-m-d'));
            }

            app(SaasAccountingBridgeService::class)->removePaymentIncome($payment);

            $linkedInvoiceId = $payment->saas_invoice_id ? (int) $payment->saas_invoice_id : null;
            $deleted = (bool) $payment->delete();

            if ($deleted) {
                $this->syncLinkedInvoiceBalance($linkedInvoiceId);
            }

            return $deleted;
        });
    }

    /**
     * Sincroniza y recalcula el saldo de una factura SaaS vinculada tras cambios en pagos.
     */
    protected function syncLinkedInvoiceBalance(?int $invoiceId): ?\App\Models\SaasInvoice
    {
        if ($invoiceId === null || $invoiceId <= 0) {
            return null;
        }

        try {
            $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));
            if (!Schema::connection($centralConn)->hasTable('saas_invoices')) {
                return null;
            }

            return app(SaasInvoiceServiceInterface::class)->recalculateInvoice($invoiceId);
        } catch (\Throwable $e) {
            Log::warning("[SaasSubscriptionService] No se pudo recalcular la factura SaaS #{$invoiceId}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Retorna identificadores de tenants o bases no comerciales que deben excluirse de KPIs.
     *
     * @return array<int, string>
     */
    protected function nonCommercialTenantIds(): array
    {
        $configured = (array) config('saas.non_commercial_tenants', []);

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): string => strtolower(trim((string) $id)),
            array_merge(['tovaerp_master', 'master', 'central'], $configured)
        ))));
    }

    /**
     * Revertir la fecha de vencimiento y estado de una suscripción al periodo anterior.
     */
    protected function revertSubscriptionToPeriodDate(SaasSubscription $subscription, string $dateStr): void
    {
        $revertedDate = Carbon::parse($dateStr)->startOfDay();
        $isExpired = $revertedDate->lt(Carbon::today());
        $graceDays = (int) ($subscription->plan?->grace_days ?? 5);
        $graceEnd = (clone $revertedDate)->addDays($graceDays);
        $nextStatus = $isExpired
            ? SaasSubscriptionStatusEnum::PAST_DUE->value
            : SaasSubscriptionStatusEnum::ACTIVE->value;

        $subscription->update([
            'status' => $nextStatus,
            'current_period_ends_at' => $revertedDate->format('Y-m-d'),
            'grace_period_ends_at' => $graceEnd->format('Y-m-d'),
        ]);

        if ($subscription->tenant_id) {
            $tenant = Tenant::find($subscription->tenant_id);
            if ($tenant) {
                $tenant->billing_date = $revertedDate->format('Y-m-d');
                $tenant->is_branch_active = true;
                $tenant->save();
            }

            $this->flushTenantSubscriptionCache((string) $subscription->tenant_id);
        }
    }

    /**
     * @inheritDoc
     */
    public function changeSubscriptionStatus(string $tenantId, string $status): SaasSubscription
    {
        $statusEnum = SaasSubscriptionStatusEnum::tryFrom($status);
        if (!$statusEnum) {
            throw new InvalidArgumentException("Estado de suscripción inválido: {$status}");
        }

        $tenant = Tenant::find($tenantId);
        if ($tenant && $tenant->isMaster() && !$statusEnum->canOperate()) {
            throw new \DomainException('El Tenant Maestro no puede ser suspendido ni cancelado.');
        }

        $subscription = $this->repository->findByTenantId($tenantId);

        if (!$subscription && $tenant) {
            $subscription = $this->syncTenantSubscription($tenant);
        }

        if (!$subscription) {
            throw new InvalidArgumentException("No existe suscripción para el tenant '{$tenantId}'.");
        }

        $subscription->update([
            'status' => $statusEnum->value,
            'suspended_at' => $statusEnum === SaasSubscriptionStatusEnum::SUSPENDED ? now() : null,
        ]);

        if ($tenant) {
            $tenant->is_branch_active = $statusEnum->canOperate();
            $tenant->save();
        }

        $this->flushTenantSubscriptionCache($tenantId);

        return $subscription->fresh(['plan', 'tenant:id,is_master,seller_id', 'seller:id,code,name']);
    }

    /**
     * @inheritDoc
     */
    public function updateSubscription(string $tenantId, array $data): SaasSubscription
    {
        return DB::connection($this->centralConnection())->transaction(function () use ($tenantId, $data): SaasSubscription {
            $tenant = Tenant::find($tenantId);
            $subscription = $this->repository->findByTenantId($tenantId);

            if (!$subscription && $tenant) {
                $subscription = $this->syncTenantSubscription($tenant);
            }

            if (!$subscription) {
                throw new InvalidArgumentException("No existe suscripción para el tenant '{$tenantId}'.");
            }

            $isMaster = $tenant ? $tenant->isMaster() : $subscription->isMasterTenant();
            $previousSellerId = $tenant?->seller_id !== null
                ? (int) $tenant->seller_id
                : ($subscription->seller_id !== null ? (int) $subscription->seller_id : null);
            $update = [];

            if (array_key_exists('plan_code', $data)) {
                $planCode = strtolower(trim((string) $data['plan_code']));
                $planModel = $this->repository->findPlanByCodeOrId($planCode);
                $update['plan_code'] = $planCode;
                if ($planModel) {
                    $update['saas_plan_id'] = $planModel->id;
                }
            }

            if (array_key_exists('billing_cycle', $data)) {
                $update['billing_cycle'] = (string) $data['billing_cycle'];
            }

            if (array_key_exists('price_agreed_usd', $data)) {
                $update['price_agreed_usd'] = (float) $data['price_agreed_usd'];
            }

            if (array_key_exists('starts_at', $data)) {
                $update['starts_at'] = $data['starts_at'] ? Carbon::parse((string) $data['starts_at'])->format('Y-m-d') : null;
            }

            if (array_key_exists('trial_ends_at', $data)) {
                $update['trial_ends_at'] = $data['trial_ends_at'] ? Carbon::parse((string) $data['trial_ends_at'])->format('Y-m-d') : null;
            }

            if (array_key_exists('current_period_ends_at', $data)) {
                $update['current_period_ends_at'] = $data['current_period_ends_at']
                    ? Carbon::parse((string) $data['current_period_ends_at'])->format('Y-m-d')
                    : null;
            }

            // Aceptar tanto grace_period_ends_at (columna existente) como alias grace_ends_at
            if (array_key_exists('grace_period_ends_at', $data) || array_key_exists('grace_ends_at', $data)) {
                $rawGrace = $data['grace_period_ends_at'] ?? $data['grace_ends_at'] ?? null;
                $update['grace_period_ends_at'] = $rawGrace ? Carbon::parse((string) $rawGrace)->format('Y-m-d') : null;
            }

            if (array_key_exists('auto_renew', $data)) {
                $update['auto_renew'] = (bool) $data['auto_renew'];
            }

            if (array_key_exists('is_remote', $data)) {
                $update['is_remote'] = (bool) $data['is_remote'];
            }

            if (array_key_exists('max_users', $data)) {
                $update['max_users'] = $data['max_users'] !== null ? (int) $data['max_users'] : null;
            }

            if (array_key_exists('max_branches', $data)) {
                $update['max_branches'] = $data['max_branches'] !== null ? (int) $data['max_branches'] : null;
            }

            if (array_key_exists('module_overrides', $data)) {
                $update['module_overrides'] = $data['module_overrides'];
            }

            if (array_key_exists('notes', $data)) {
                $update['notes'] = $data['notes'];
            }

            if (array_key_exists('company_name', $data) && trim((string) $data['company_name']) !== '') {
                $update['company_name'] = trim((string) $data['company_name']);
            }

            if (array_key_exists('contact_name', $data)) {
                $update['contact_name'] = $data['contact_name'];
            }

            if (array_key_exists('contact_email', $data)) {
                $update['contact_email'] = $data['contact_email'];
            }

            if (array_key_exists('contact_phone', $data)) {
                $update['contact_phone'] = $data['contact_phone'];
            }

            if (array_key_exists('status', $data)) {
                $statusEnum = SaasSubscriptionStatusEnum::tryFrom((string) $data['status']);
                if (!$statusEnum) {
                    throw new InvalidArgumentException("Estado de suscripción inválido: {$data['status']}");
                }

                if ($isMaster && !$statusEnum->canOperate()) {
                    throw new \DomainException('El Tenant Maestro no puede ser suspendido ni cancelado.');
                }

                $update['status'] = $statusEnum->value;
                $update['suspended_at'] = $statusEnum === SaasSubscriptionStatusEnum::SUSPENDED
                    ? ($subscription->suspended_at ?? now())
                    : null;
            }

            if (array_key_exists('seller_id', $data)) {
                $sellerId = $data['seller_id'] !== null ? (int) $data['seller_id'] : null;
                $update['seller_id'] = $sellerId;
                if ($sellerId !== null) {
                    $sellerName = SaasSeller::where('id', $sellerId)->value('name');
                    $update['seller_name'] = $data['seller_name'] ?? $sellerName ?? $subscription->seller_name;
                } else {
                    // Limpiar seller_name al desasignar vendedor
                    $update['seller_name'] = null;
                }
            } elseif (array_key_exists('seller_name', $data)) {
                $update['seller_name'] = $data['seller_name'];
            }

            if (!empty($update)) {
                $subscription->update($update);
            }

            if ($tenant) {
                $tenantChanged = false;
                if (array_key_exists('company_name', $update)) {
                    $tenant->company_name = $update['company_name'];
                    $tenantChanged = true;
                }
                if (array_key_exists('plan_code', $update)) {
                    $tenant->plan = $update['plan_code'];
                    $tenant->plan_id = $update['plan_code'];
                    $tenantChanged = true;
                }
                if (array_key_exists('price_agreed_usd', $update)) {
                    $tenant->monthly_price = (float) $update['price_agreed_usd'];
                    $tenantChanged = true;
                }
                if (array_key_exists('seller_id', $update)) {
                    $tenant->seller_id = $update['seller_id'];
                    $tenantChanged = true;
                }
                if (array_key_exists('max_branches', $update) && $update['max_branches'] !== null) {
                    $tenant->max_branches = (int) $update['max_branches'];
                    if (!array_key_exists('can_create_branches', $data)) {
                        $tenant->can_create_branches = ((int) $update['max_branches']) > 1;
                    }
                    $tenantChanged = true;
                }
                if (array_key_exists('can_create_branches', $data)) {
                    $tenant->can_create_branches = (bool) $data['can_create_branches'];
                    $tenantChanged = true;
                }
                if (!empty($data['created_at'])) {
                    $tenant->created_at = Carbon::parse((string) $data['created_at']);
                    $tenantChanged = true;
                }
                if (array_key_exists('current_period_ends_at', $update) && $update['current_period_ends_at'] !== null) {
                    $tenant->billing_date = $update['current_period_ends_at'];
                    $tenantChanged = true;
                }
                if (array_key_exists('status', $update)) {
                    $nextStatusEnum = SaasSubscriptionStatusEnum::from($update['status']);
                    $tenant->is_branch_active = $isMaster ? true : $nextStatusEnum->canOperate();
                    $tenantChanged = true;
                }
                if ($tenantChanged) {
                    $tenant->save();
                }
            }

            if (
                !$isMaster
                && array_key_exists('seller_id', $update)
                && $previousSellerId !== $update['seller_id']
                && Schema::connection($this->centralConnection())->hasTable('saas_seller_assignments')
            ) {
                $actor = auth()->user();
                SaasSellerAssignment::create([
                    'tenant_id' => (string) $subscription->tenant_id,
                    'previous_seller_id' => $previousSellerId,
                    'new_seller_id' => $update['seller_id'],
                    'reason' => !empty($data['seller_assignment_reason'])
                        ? (string) $data['seller_assignment_reason']
                        : 'Actualización desde Ficha de Licencia',
                    'assigned_by' => $actor?->id ? (int) $actor->id : null,
                    'assigned_by_name' => $actor?->username ?? $actor?->name ?? $actor?->email ?? 'Sistema',
                    'assigned_at' => now(),
                ]);
            }

            $this->flushTenantSubscriptionCache($tenantId);

            return $subscription->fresh(['plan', 'tenant:id,is_master,seller_id,can_create_branches,logo_path,created_at', 'tenant.domains:id,domain,tenant_id', 'seller:id,code,name']);
        });
    }

    /**
     * @inheritDoc
     */
    public function regenerateLicenseKey(string $tenantId): SaasSubscription
    {
        $subscription = $this->repository->findByTenantId($tenantId);
        if (!$subscription) {
            $tenant = Tenant::findOrFail($tenantId);
            $subscription = $this->syncTenantSubscription($tenant);
        }

        $newKey = $this->generateUniqueLicenseKey($tenantId, (string) $subscription->plan_code);
        $subscription->update(['license_key' => $newKey]);

        $this->flushTenantSubscriptionCache($tenantId);

        return $subscription->fresh(['plan', 'tenant:id,is_master,seller_id', 'seller:id,code,name']);
    }

    /**
     * @inheritDoc
     */
    public function verifyLicenseKey(string $licenseKey, ?string $domain = null, ?string $tenantId = null): array
    {
        $subscription = $this->repository->findByLicenseKey($licenseKey);

        if (!$subscription) {
            return [
                'valid' => false,
                'can_operate' => false,
                'status' => 'invalid',
                'message' => 'La llave de licencia proporcionada no existe o fue revocada.',
            ];
        }

        if (!empty($tenantId) && strtolower($tenantId) !== strtolower((string) $subscription->tenant_id)) {
            return [
                'valid' => false,
                'can_operate' => false,
                'status' => 'mismatch',
                'message' => 'La llave de licencia no corresponde al identificador de empresa indicado.',
            ];
        }

        $statusEnum = SaasSubscriptionStatusEnum::tryFrom((string) $subscription->status) ?? SaasSubscriptionStatusEnum::ACTIVE;
        $isMaster = $subscription->isMasterTenant();

        return [
            'valid' => true,
            'can_operate' => $isMaster ? true : $statusEnum->canOperate(),
            'is_master' => $isMaster,
            'status' => $statusEnum->value,
            'status_label' => $statusEnum->label(),
            'tenant_id' => $subscription->tenant_id,
            'company_name' => $subscription->company_name,
            'vertical' => $subscription->vertical,
            'plan_code' => $subscription->plan_code,
            'plan_name' => $subscription->plan?->name ?? strtoupper((string) $subscription->plan_code),
            'current_period_ends_at' => $subscription->current_period_ends_at?->format('Y-m-d'),
            'grace_period_ends_at' => $subscription->grace_period_ends_at?->format('Y-m-d'),
            'grace_ends_at' => $subscription->grace_period_ends_at?->format('Y-m-d'),
            'max_users' => $subscription->effectiveMaxUsers(),
            'max_branches' => $subscription->effectiveMaxBranches(),
            'included_modules' => $subscription->effectiveModules(),
            'effective_modules' => $subscription->effectiveModules(),
        ];
    }

    /**
     * Evalúa la siguiente transición automática según vigencia (active -> grace -> past_due -> suspended).
     * Retorna null si la suscripción es de un Tenant Maestro, vitalicia, cancelada o no cambia.
     */
    public function evaluateSubscriptionTransition(
        SaasSubscription $subscription,
        ?Carbon $referenceDate = null
    ): ?SaasSubscriptionStatusEnum {
        if ($subscription->isMasterTenant()) {
            return null;
        }

        $cycle = SaasBillingCycleEnum::tryFrom((string) $subscription->billing_cycle) ?? SaasBillingCycleEnum::MONTHLY;
        if (!$cycle->isRecurring()) {
            return null;
        }

        $currentStatus = SaasSubscriptionStatusEnum::tryFrom((string) $subscription->status);
        if (!$currentStatus || in_array($currentStatus, [SaasSubscriptionStatusEnum::CANCELLED, SaasSubscriptionStatusEnum::SUSPENDED], true)) {
            return null;
        }

        $today = ($referenceDate ? clone $referenceDate : Carbon::today())->startOfDay();
        $endDate = ($currentStatus === SaasSubscriptionStatusEnum::TRIAL && $subscription->trial_ends_at)
            ? Carbon::parse($subscription->trial_ends_at)->startOfDay()
            : ($subscription->current_period_ends_at ? Carbon::parse($subscription->current_period_ends_at)->startOfDay() : null);

        if (!$endDate) {
            return null;
        }

        $graceDays = (int) ($subscription->plan?->grace_days ?? $this->settingsService->defaultGraceDays());
        $graceEnd = $subscription->grace_period_ends_at
            ? Carbon::parse($subscription->grace_period_ends_at)->startOfDay()
            : (clone $endDate)->addDays($graceDays);

        $pastDueBufferDays = max(0, $this->settingsService->pastDueDaysBeforeSuspension());
        $suspendAfterDate = (clone $graceEnd)->addDays($pastDueBufferDays);

        if ($today->gt($suspendAfterDate)) {
            return $currentStatus !== SaasSubscriptionStatusEnum::SUSPENDED
                ? SaasSubscriptionStatusEnum::SUSPENDED
                : null;
        }

        if ($today->gt($graceEnd)) {
            return $currentStatus !== SaasSubscriptionStatusEnum::PAST_DUE
                ? SaasSubscriptionStatusEnum::PAST_DUE
                : null;
        }

        if ($today->gt($endDate)) {
            return in_array($currentStatus, [SaasSubscriptionStatusEnum::ACTIVE, SaasSubscriptionStatusEnum::TRIAL], true)
                ? SaasSubscriptionStatusEnum::GRACE
                : null;
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function processExpirationsAndSuspensions(): array
    {
        $summary = [
            'enforced' => $this->settingsService->enforceSuspensions(),
            'moved_to_grace' => 0,
            'moved_to_past_due' => 0,
            'moved_to_suspended' => 0,
        ];

        // Mantener desactivada la ejecución automática mientras SAAS_ENFORCE_SUSPENSIONS=false (hasta Paso 5)
        if (!$summary['enforced'] || !$this->hasSaasTables()) {
            return $summary;
        }

        $subscriptions = $this->repository->getAllSubscriptions();
        $today = Carbon::today();

        foreach ($subscriptions as $subscription) {
            $nextStatus = $this->evaluateSubscriptionTransition($subscription, $today);
            if ($nextStatus === null) {
                continue;
            }

            $subscription->update([
                'status' => $nextStatus->value,
                'suspended_at' => $nextStatus === SaasSubscriptionStatusEnum::SUSPENDED ? now() : null,
            ]);

            if ($nextStatus === SaasSubscriptionStatusEnum::GRACE) {
                $summary['moved_to_grace']++;
            } elseif ($nextStatus === SaasSubscriptionStatusEnum::PAST_DUE) {
                $summary['moved_to_past_due']++;
            } elseif ($nextStatus === SaasSubscriptionStatusEnum::SUSPENDED) {
                $summary['moved_to_suspended']++;
            }

            if ($subscription->tenant_id) {
                $tenant = Tenant::find($subscription->tenant_id);
                if ($tenant && !$tenant->isMaster()) {
                    $tenant->is_branch_active = $nextStatus->canOperate();
                    $tenant->save();
                }

                $this->flushTenantSubscriptionCache((string) $subscription->tenant_id);
            }
        }

        return $summary;
    }

    /**
     * @inheritDoc
     */
    public function getPaginatedPayments(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        return $this->repository->paginatePayments($filters, $perPage);
    }

    /**
     * Aplicar la renovación sobre la suscripción y el registro del Tenant.
     */
    protected function applyRenewalToSubscription(
        SaasSubscription $subscription,
        ?SaasPlan $planModel,
        string $planCode,
        Carbon $newEnd,
        ?float $agreedMonthlyPrice = null
    ): void {
        $graceDays = (int) ($planModel?->grace_days ?? 5);
        $graceEnd = (clone $newEnd)->addDays($graceDays);

        $updateData = [
            'saas_plan_id' => $planModel?->id ?? $subscription->saas_plan_id,
            'plan_code' => $planCode,
            'status' => SaasSubscriptionStatusEnum::ACTIVE->value,
            'current_period_ends_at' => $newEnd->format('Y-m-d'),
            'grace_period_ends_at' => $graceEnd->format('Y-m-d'),
            'suspended_at' => null,
        ];

        if ($planModel) {
            $updateData['max_users'] = $planModel->max_users;
            $updateData['max_branches'] = $planModel->max_branches;
        }

        if ($agreedMonthlyPrice !== null && $agreedMonthlyPrice > 0) {
            $updateData['price_agreed_usd'] = $agreedMonthlyPrice;
        } elseif ($planModel && (float) ($subscription->price_agreed_usd ?? 0) <= 0) {
            $updateData['price_agreed_usd'] = $planModel->price_usd;
        }

        $subscription->update($updateData);

        if ($subscription->tenant_id) {
            $tenant = Tenant::find($subscription->tenant_id);
            if ($tenant) {
                $tenant->plan = $planCode;
                $tenant->plan_id = $planCode;
                $tenant->monthly_price = (float) ($updateData['price_agreed_usd'] ?? $subscription->price_agreed_usd);
                $tenant->billing_date = $newEnd->format('Y-m-d');
                $tenant->is_branch_active = true;
                if ($planModel) {
                    $tenant->max_branches = (int) $planModel->max_branches;
                    $tenant->can_create_branches = ((int) $planModel->max_branches) > 1;
                }
                $tenant->save();
            }

            $this->flushTenantSubscriptionCache((string) $subscription->tenant_id);
        }
    }

    /**
     * Generar llave de licencia única con formato comercial legible.
     */
    protected function generateUniqueLicenseKey(string $tenantId, string $planCode): string
    {
        $prefix = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $tenantId), 0, 4) ?: 'TOVA');
        $planTag = strtoupper(substr($planCode, 0, 3) ?: 'STD');
        $year = date('Y');

        do {
            $block1 = strtoupper(Str::random(4));
            $block2 = strtoupper(Str::random(4));
            $candidate = "TOVA-{$prefix}-{$planTag}{$year}-{$block1}-{$block2}";
        } while ($this->hasSaasTables() && SaasSubscription::where('license_key', $candidate)->exists());

        return $candidate;
    }

    /**
     * Invalidar caché de estado de suscripción de un tenant.
     */
    public function flushTenantSubscriptionCache(string $tenantId): void
    {
        Cache::forget("saas_subscription_state:{$tenantId}");
    }

    /**
     * Enviar correo de confirmación de pago procesado y próxima fecha de pago al cliente.
     */
    /**
     * Enviar correo de confirmación de pago procesado al cliente del tenant.
     */
    public function sendPaymentProcessedEmail(SaasSubscriptionPayment $payment): void
    {
        try {
            $payment->loadMissing(['subscription.plan']);
            $subscription = $payment->subscription;
            if (!$subscription) {
                return;
            }

            $recipient = trim((string) ($subscription->contact_email ?? ''));
            if ($recipient === '') {
                Log::info("[SaasSubscriptionService] Pago #{$payment->id} procesado sin correo de contacto configurado para tenant {$subscription->tenant_id}.");
                return;
            }

            $tenant = $subscription->tenant_id
                ? Tenant::with('domains')->find($subscription->tenant_id)
                : null;
            $domain = $tenant?->domains->first()?->domain
                ?? ($subscription->tenant_id ? "{$subscription->tenant_id}.tovaerp.com" : 'tovaerp.com');

            $nextDateRaw = $subscription->current_period_ends_at ?? $payment->period_ends_at;
            $nextPaymentDate = $nextDateRaw
                ? Carbon::parse($nextDateRaw)->format('d/m/Y')
                : 'Por definir';

            $period = ($payment->period_starts_at && $payment->period_ends_at)
                ? Carbon::parse($payment->period_starts_at)->format('d/m/Y') . ' al ' . Carbon::parse($payment->period_ends_at)->format('d/m/Y')
                : null;

            $planName = $subscription->plan?->name
                ?? strtoupper((string) ($payment->plan_code ?: $subscription->plan_code ?: 'BASIC'));

            $data = [
                'company_name' => $subscription->company_name ?: ($tenant?->company_name ?: $subscription->tenant_id),
                'site_name' => $domain,
                'site_url' => "https://{$domain}/",
                'receipt_number' => $payment->receipt_number,
                'plan_name' => $planName,
                'amount_usd' => (float) $payment->amount_usd,
                'payment_method' => $this->formatPaymentMethodLabel((string) $payment->payment_method),
                'reference_number' => $payment->reference_number,
                'paid_at' => $payment->paid_at ? Carbon::parse($payment->paid_at)->format('d/m/Y H:i') : now()->format('d/m/Y H:i'),
                'period' => $period,
                'next_payment_date' => $nextPaymentDate,
            ];

            $this->configureDynamicMailer();
            Mail::to($recipient)->send(new PaymentProcessedMail($data));
        } catch (\Throwable $e) {
            Log::error("[SaasSubscriptionService] Error enviando correo de pago procesado (#{$payment->id}): " . $e->getMessage());
        }
    }

    /**
     * Formatear el nombre legible del método de pago.
     */
    protected function formatPaymentMethodLabel(string $method): string
    {
        return match (strtolower(trim($method))) {
            'transfer', 'bank_transfer' => 'Transferencia Bancaria',
            'binance', 'usdt', 'crypto' => 'Binance Pay (USDT)',
            'cash', 'efectivo' => 'Efectivo',
            'zelle' => 'Zelle',
            'pago_movil', 'pagomovil' => 'Pago Móvil',
            'card', 'credit_card' => 'Tarjeta',
            default => ucfirst(str_replace('_', ' ', $method)),
        };
    }

    /**
     * Configurar dinámicamente el mailer SMTP usando las credenciales Gmail de GeneralSetting si existen.
     */
    protected function configureDynamicMailer(): void
    {
        $settings = GeneralSetting::first();
        $syncEmail = trim((string) ($settings?->gmail_sync_email ?? ''));
        $rawSyncPass = (string) ($settings?->gmail_sync_password ?? '');

        if ($syncEmail !== '' && $rawSyncPass !== '') {
            try {
                $syncPass = FtpCrypt::decrypt($rawSyncPass);
            } catch (\Throwable) {
                $syncPass = $rawSyncPass;
            }

            config([
                'mail.default' => 'smtp',
                'mail.mailers.smtp.host' => 'smtp.gmail.com',
                'mail.mailers.smtp.port' => 465,
                'mail.mailers.smtp.encryption' => 'ssl',
                'mail.mailers.smtp.username' => $syncEmail,
                'mail.mailers.smtp.password' => $syncPass,
                'mail.from.address' => $syncEmail,
                'mail.from.name' => 'TOVA ERP',
            ]);
        }
    }

    /**
     * Resuelve la vertical efectiva de una suscripción priorizando tenants.vertical,
     * luego general_settings.business_type del tenant y finalmente saas_subscriptions.vertical.
     */
    private function resolveEffectiveVertical(SaasSubscription $sub): string
    {
        $tenantVertical = strtolower(trim((string) ($sub->tenant?->vertical ?? '')));
        if ($tenantVertical !== '') {
            return $tenantVertical;
        }

        if (!$sub->is_remote && $sub->tenant) {
            try {
                $dbName = $sub->tenant->database()->getName();
                $dbExists = $sub->tenant->database()->manager()->databaseExists($dbName);
                if ($dbExists) {
                    $businessType = null;
                    $sub->tenant->run(function () use (&$businessType): void {
                        $setting = GeneralSetting::select(['business_type'])->first();
                        if (!empty($setting?->business_type)) {
                            $businessType = strtolower(trim((string) $setting->business_type));
                        }
                    });
                    if ($businessType !== null && $businessType !== '') {
                        return $businessType;
                    }
                }
            } catch (\Throwable) {
                // Silencioso ante excepciones de conexión al tenant
            }
        }

        $subVertical = strtolower(trim((string) ($sub->vertical ?? '')));
        return $subVertical !== '' ? $subVertical : 'pharmacy';
    }

    /**
     * Verificar si las tablas SaaS existen en la conexión central.
     */
    protected function hasSaasTables(): bool
    {
        try {
            $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));
            return Schema::connection($centralConn)->hasTable('saas_subscriptions')
                && Schema::connection($centralConn)->hasTable('saas_plans');
        } catch (\Throwable) {
            return false;
        }
    }
}
