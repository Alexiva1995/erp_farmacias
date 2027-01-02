<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Contracts\Repositories\SaasGrowthRepositoryInterface;
use App\Enums\SaasSubscriptionStatusEnum;
use App\Enums\SaasTrafficLightEnum;
use App\Models\SaasLead;
use App\Models\SaasMetaAdMetric;
use App\Models\SaasScorecardTarget;
use App\Models\SaasSellerRouteVisit;
use App\Models\SaasSubscription;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

class SaasScorecardService
{
    public function __construct(
        protected SaasGrowthRepositoryInterface $growthRepository
    ) {}

    /**
     * Calcula el Scorecard Semanal EOS (Lunes a Domingo) para la fecha de referencia indicada.
     *
     * @return array<string, mixed>
     */
    public function getWeeklyScorecard(?string $weekStartDate = null): array
    {
        $weekStart = $weekStartDate
            ? Carbon::parse($weekStartDate)->startOfWeek(Carbon::MONDAY)->startOfDay()
            : Carbon::now()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $weekEnd = $weekStart->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();

        $excludedTenantIds = Tenant::withTrashed()
            ->where(static function ($q): void {
                $q->where('is_master', true)->orWhere('is_demo', true);
            })
            ->pluck('id')
            ->map(static fn ($id): string => (string) $id)
            ->all();

        // 1. Visitas en ruta validadas en la semana (con nombre, hora y foto)
        $validatedVisits = 0;
        if (Schema::hasTable('saas_seller_route_visits') && Schema::hasTable('saas_seller_route_logs')) {
            $validatedVisits = SaasSellerRouteVisit::query()
                ->whereHas('routeLog', static function ($q) use ($weekStart, $weekEnd): void {
                    $q->whereBetween('route_date', [$weekStart->toDateString(), $weekEnd->toDateString()]);
                })
                ->whereNotNull('photo_path')
                ->where('photo_path', '!=', '')
                ->whereNotNull('visited_at')
                ->where('visited_at', '!=', '')
                ->count();
        }

        // 2. Conversaciones calificadas (Meta Ads + WhatsApp en leads)
        $metaConversations = 0;
        if (Schema::hasTable('saas_meta_ad_metrics')) {
            $metaConversations = (int) SaasMetaAdMetric::query()
                ->whereBetween('date', [$weekStart->toDateString(), $weekEnd->toDateString()])
                ->sum('messaging_conversations_started');
        }

        $leadWhatsappConversations = SaasLead::query()
            ->whereBetween('created_at', [$weekStart, $weekEnd])
            ->whereIn('channel', ['whatsapp', 'meta_ads', 'instagram'])
            ->count();

        $qualifiedConversations = $metaConversations + $leadWhatsappConversations;

        // 3. Demos agendadas y demos realizadas
        $demosScheduled = SaasLead::query()
            ->whereBetween('demo_scheduled_at', [$weekStart, $weekEnd])
            ->count();

        $demosDone = Schema::hasColumn('saas_leads', 'demo_done_at')
            ? SaasLead::query()->whereBetween('demo_done_at', [$weekStart, $weekEnd])->count()
            : 0;

        // 4. Nuevas pruebas gratis (30d) y nuevos pagos efectivos
        $newTrials = Schema::hasColumn('saas_leads', 'trial_started_at')
            ? SaasLead::query()->whereBetween('trial_started_at', [$weekStart->toDateString(), $weekEnd->toDateString()])->count()
            : 0;

        $newPaidClients = Schema::hasColumn('saas_leads', 'first_paid_at')
            ? SaasLead::query()->whereBetween('first_paid_at', [$weekStart->toDateString(), $weekEnd->toDateString()])->count()
            : 0;

        // 5. Tasa de cierre en demo (%)
        $demoCloseRatePct = $demosDone > 0
            ? round(($newPaidClients / $demosDone) * 100, 1)
            : 0.0;

        // 6. Churn (%) y cobranza al día (%) desde suscripciones reales
        $subsQuery = SaasSubscription::query()
            ->when(!empty($excludedTenantIds), static function ($q) use ($excludedTenantIds): void {
                $q->where(static function ($sq) use ($excludedTenantIds): void {
                    $sq->whereNull('tenant_id')->orWhereNotIn('tenant_id', $excludedTenantIds);
                });
            });

        $activeCount = (clone $subsQuery)
            ->where('status', SaasSubscriptionStatusEnum::ACTIVE->value)
            ->count();

        $overdueCount = (clone $subsQuery)
            ->whereIn('status', [
                SaasSubscriptionStatusEnum::PAST_DUE->value,
                SaasSubscriptionStatusEnum::GRACE->value,
            ])
            ->count();

        $churnedThisWeek = (clone $subsQuery)
            ->whereIn('status', [
                SaasSubscriptionStatusEnum::SUSPENDED->value,
                SaasSubscriptionStatusEnum::CANCELLED->value,
            ])
            ->whereBetween('updated_at', [$weekStart, $weekEnd])
            ->count();

        $denominatorActive = max(1, $activeCount + $churnedThisWeek);
        $churnRatePct = round(($churnedThisWeek / $denominatorActive) * 100, 1);

        $collectionDenom = $activeCount + $overdueCount;
        $collectionOnTimePct = $collectionDenom > 0
            ? round(($activeCount / $collectionDenom) * 100, 1)
            : 100.0;

        $values = [
            'validated_route_visits' => (float) $validatedVisits,
            'qualified_conversations' => (float) $qualifiedConversations,
            'demos_scheduled' => (float) $demosScheduled,
            'demos_done' => (float) $demosDone,
            'demo_close_rate_pct' => $demoCloseRatePct,
            'new_trials' => (float) $newTrials,
            'new_paid_clients' => (float) $newPaidClients,
            'churn_rate_pct' => $churnRatePct,
            'collection_on_time_pct' => $collectionOnTimePct,
        ];

        $targets = $this->growthRepository->listScorecardTargets();
        $metrics = [];

        foreach ($targets as $target) {
            $actual = $values[$target->metric_key] ?? 0.0;
            $light = $this->resolveTrafficLight($actual, $target);

            $metrics[] = [
                'metric_key' => $target->metric_key,
                'label' => $target->label,
                'unit' => $target->unit,
                'actual_value' => $actual,
                'target_value' => $target->target_value,
                'warning_value' => $target->warning_value,
                'direction' => $target->direction,
                'traffic_light' => $light->value,
                'traffic_light_label' => $light->label(),
                'traffic_light_color' => $light->color(),
            ];
        }

        return [
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekEnd->toDateString(),
            'metrics' => $metrics,
            'meta_ads_conversations' => $metaConversations,
            'whatsapp_leads' => $leadWhatsappConversations,
        ];
    }

    /**
     * Determina el semáforo automático (verde / amarillo / rojo) según la dirección configurada.
     */
    public function resolveTrafficLight(float $actual, SaasScorecardTarget $target): SaasTrafficLightEnum
    {
        if ($target->direction === 'lower_is_better') {
            if ($actual <= $target->target_value) {
                return SaasTrafficLightEnum::GREEN;
            }
            if ($actual <= $target->warning_value) {
                return SaasTrafficLightEnum::YELLOW;
            }

            return SaasTrafficLightEnum::RED;
        }

        if ($actual >= $target->target_value) {
            return SaasTrafficLightEnum::GREEN;
        }
        if ($actual >= $target->warning_value) {
            return SaasTrafficLightEnum::YELLOW;
        }

        return SaasTrafficLightEnum::RED;
    }
}
