<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Central;

use App\Contracts\Repositories\SaasGrowthRepositoryInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Central\CheckProspectProtectionRequest;
use App\Http\Requests\Central\CloseSaasMonthlySnapshotRequest;
use App\Http\Requests\Central\GrowthMetricsFilterRequest;
use App\Http\Requests\Central\StoreGrowthProspectRequest;
use App\Http\Requests\Central\StoreSaasRockRequest;
use App\Http\Requests\Central\SyncMetaAdsRequest;
use App\Http\Requests\Central\UpdateGrowthProspectRequest;
use App\Http\Requests\Central\UpdateSaasRockRequest;
use App\Http\Requests\Central\UpdateSaasScorecardTargetRequest;
use App\Http\Resources\Central\SaasGrowthProspectResource;
use App\Http\Resources\Central\SaasMetaAdMetricResource;
use App\Http\Resources\Central\SaasMonthlySnapshotResource;
use App\Http\Resources\Central\SaasRockResource;
use App\Http\Resources\Central\SaasScorecardTargetResource;
use App\Models\SaasLead;
use App\Models\SaasSeller;
use App\Services\Growth\GrowthMetricsService;
use App\Services\Growth\MetaMcpClientService;
use App\Services\Growth\SaasMetaIntegrationService;
use App\Services\Tenancy\SaasProspectProtectionService;
use App\Services\Tenancy\SaasRollingForecastService;
use App\Services\Tenancy\SaasScorecardService;
use App\Services\Tenancy\SalesRepSettlementService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SaasGrowthController extends Controller
{
    public function __construct(
        protected SaasGrowthRepositoryInterface $growthRepository,
        protected SaasProspectProtectionService $protectionService,
        protected SalesRepSettlementService $settlementService,
        protected SaasScorecardService $scorecardService,
        protected SaasRollingForecastService $forecastService,
        protected GrowthMetricsService $growthMetricsService,
        protected SaasMetaIntegrationService $metaIntegrationService,
        protected MetaMcpClientService $metaMcpClientService,
    ) {}

    /**
     * Lista prospectos del pipeline comercial (reutilizando saas_leads).
     */
    public function prospects(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->query('per_page', 30)));
        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));
        $sellerId = $request->query('seller_id');
        $vertical = trim((string) $request->query('vertical', ''));
        $protectedOnly = filter_var($request->query('protected_only', false), FILTER_VALIDATE_BOOLEAN);

        $paginator = SaasLead::query()
            ->with(['seller:id,name,code'])
            ->select([
                'id',
                'pharmacy_name',
                'vertical',
                'city',
                'zone',
                'address',
                'google_maps_url',
                'latitude',
                'longitude',
                'owner_name',
                'whatsapp',
                'phone',
                'source',
                'channel',
                'seller_id',
                'status',
                'demo_scheduled_at',
                'demo_done_at',
                'trial_started_at',
                'first_paid_at',
                'protected_until',
                'converted_tenant_id',
                'lost_reason',
                'notes',
                'created_at',
            ])
            ->when($search !== '', static function ($q) use ($search): void {
                $q->where(static function ($sq) use ($search): void {
                    $sq->where('pharmacy_name', 'like', "%{$search}%")
                        ->orWhere('owner_name', 'like', "%{$search}%")
                        ->orWhere('whatsapp', 'like', "%{$search}%")
                        ->orWhere('city', 'like', "%{$search}%");
                });
            })
            ->when($status !== '' && $status !== 'all', static function ($q) use ($status): void {
                $q->where('status', $status);
            })
            ->when($sellerId !== null && $sellerId !== '' && $sellerId !== 'all', static function ($q) use ($sellerId): void {
                $q->where('seller_id', (int) $sellerId);
            })
            ->when($vertical !== '' && $vertical !== 'all', static function ($q) use ($vertical): void {
                $q->where('vertical', $vertical);
            })
            ->when($protectedOnly, static function ($q): void {
                $q->whereNotNull('seller_id')
                    ->whereNotNull('protected_until')
                    ->whereDate('protected_until', '>=', Carbon::today()->toDateString());
            })
            ->orderByDesc('updated_at')
            ->paginate($perPage);

        return response()->json([
            'data' => SaasGrowthProspectResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Verifica si una farmacia o WhatsApp ya tiene protección comercial activa (60 días).
     */
    public function checkProspectProtection(CheckProspectProtectionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $result = $this->protectionService->checkActiveProtection(
            $validated['pharmacy_name'] ?? null,
            $validated['whatsapp'] ?? null,
            isset($validated['exclude_lead_id']) ? (int) $validated['exclude_lead_id'] : null
        );

        return response()->json($result);
    }

    /**
     * Registra un nuevo prospecto aplicando bloqueo de duplicados y protección de 60 días.
     */
    public function storeProspect(StoreGrowthProspectRequest $request): JsonResponse
    {
        $data = $request->validated();
        $check = $this->protectionService->checkActiveProtection(
            $data['pharmacy_name'] ?? null,
            $data['whatsapp'] ?? null
        );

        if ($check['blocked']) {
            return response()->json([
                'message' => $check['message'],
                'protected_lead' => $check['lead'],
            ], 409);
        }

        $data['vertical'] = $data['vertical'] ?? 'pharmacy';
        $data['phone_normalized'] = $this->protectionService->normalizePhone($data['whatsapp'] ?? null);
        $data['channel'] = ($data['source'] ?? 'field_rep') === 'meta_ads' ? 'meta_ads' : 'whatsapp';
        $data = $this->protectionService->applyProtectionIfSellerAssigned($data);

        $lead = SaasLead::create($data);
        $lead->load('seller:id,name,code');

        return response()->json([
            'message' => 'Prospecto registrado correctamente.',
            'data' => new SaasGrowthProspectResource($lead),
        ], 201);
    }

    /**
     * Actualiza un prospecto respetando protección comercial y fechas del embudo.
     */
    public function updateProspect(UpdateGrowthProspectRequest $request, int $id): JsonResponse
    {
        $lead = SaasLead::findOrFail($id);
        $data = $request->validated();

        if (array_key_exists('whatsapp', $data)) {
            $data['phone_normalized'] = $this->protectionService->normalizePhone($data['whatsapp']);
        }

        if (!empty($data['seller_id']) && $lead->protected_until === null) {
            $data['protected_until'] = $this->protectionService->calculateProtectedUntil();
        }

        $lead->fill($data);
        $lead->save();
        $lead->load('seller:id,name,code');

        return response()->json([
            'message' => 'Prospecto actualizado.',
            'data' => new SaasGrowthProspectResource($lead),
        ]);
    }

    /**
     * Obtiene la liquidación mensual detallada de una vendedora (o todas si no se filtra).
     */
    public function settlement(Request $request): JsonResponse
    {
        $period = (string) $request->query('period', Carbon::now()->format('Y-m'));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            return response()->json(['message' => 'Formato de período inválido. Use YYYY-MM.'], 422);
        }

        $sellerId = $request->query('seller_id');
        if ($sellerId) {
            $seller = SaasSeller::findOrFail((int) $sellerId);

            return response()->json([
                'data' => $this->settlementService->calculateMonthlySettlement($seller, $period),
            ]);
        }

        $sellers = SaasSeller::query()
            ->select(['id', 'code', 'name', 'email', 'phone', 'compensation_rules', 'is_active'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $results = $sellers->map(fn (SaasSeller $s): array => $this->settlementService->calculateMonthlySettlement($s, $period));

        return response()->json([
            'period' => $period,
            'data' => $results->values(),
        ]);
    }

    /**
     * Obtiene el Scorecard Semanal EOS (Lunes-Domingo) con semáforo automático.
     */
    public function scorecard(Request $request): JsonResponse
    {
        $weekStart = $request->query('week_start');

        return response()->json([
            'data' => $this->scorecardService->getWeeklyScorecard(is_string($weekStart) ? $weekStart : null),
        ]);
    }

    /**
     * Actualiza los umbrales de semáforo para una métrica del Scorecard Semanal.
     */
    public function updateScorecardTarget(UpdateSaasScorecardTargetRequest $request, string $metricKey): JsonResponse
    {
        $target = $this->growthRepository->findScorecardTargetByKey($metricKey);
        if (!$target) {
            return response()->json(['message' => 'Métrica de Scorecard no encontrada.'], 404);
        }

        $updated = $this->growthRepository->updateScorecardTarget($target, $request->validated());

        return response()->json([
            'message' => 'Meta de Scorecard actualizada.',
            'data' => new SaasScorecardTargetResource($updated),
        ]);
    }

    /**
     * Lista las rocas trimestrales EOS (90 días).
     */
    public function rocks(Request $request): JsonResponse
    {
        $rocks = $this->growthRepository->listRocks([
            'quarter' => $request->query('quarter'),
            'status' => $request->query('status'),
        ]);

        return response()->json([
            'data' => SaasRockResource::collection($rocks),
        ]);
    }

    /**
     * Crea una nueva roca trimestral EOS.
     */
    public function storeRock(StoreSaasRockRequest $request): JsonResponse
    {
        $rock = $this->growthRepository->createRock($request->validated());

        return response()->json([
            'message' => 'Roca trimestral creada.',
            'data' => new SaasRockResource($rock),
        ], 201);
    }

    /**
     * Actualiza una roca trimestral EOS.
     */
    public function updateRock(UpdateSaasRockRequest $request, int $id): JsonResponse
    {
        $rock = $this->growthRepository->findRockOrFail($id);
        $updated = $this->growthRepository->updateRock($rock, $request->validated());

        return response()->json([
            'message' => 'Roca trimestral actualizada.',
            'data' => new SaasRockResource($updated),
        ]);
    }

    /**
     * Elimina una roca trimestral EOS.
     */
    public function destroyRock(int $id): JsonResponse
    {
        $rock = $this->growthRepository->findRockOrFail($id);
        $this->growthRepository->deleteRock($rock);

        return response()->json(['message' => 'Roca eliminada.']);
    }

    /**
     * Devuelve el Rolling Forecast (próximos 90 días) y snapshots históricos reales.
     */
    public function forecast(Request $request): JsonResponse
    {
        $overrides = array_filter([
            'revenue_goal_usd' => $request->query('revenue_goal_usd'),
            'arpu_usd' => $request->query('arpu_usd'),
            'new_from_ads' => $request->query('new_from_ads'),
            'new_from_reps' => $request->query('new_from_reps'),
            'new_organic' => $request->query('new_organic'),
            'churn_rate_pct' => $request->query('churn_rate_pct'),
            'meta_ads_spend_usd' => $request->query('meta_ads_spend_usd'),
            'reps_cost_usd' => $request->query('reps_cost_usd'),
            'fixed_costs_usd' => $request->query('fixed_costs_usd'),
        ], static fn ($value): bool => $value !== null && $value !== '');

        $payload = $this->forecastService->getRollingForecast($overrides);
        $payload['snapshots'] = SaasMonthlySnapshotResource::collection($payload['snapshots']);

        return response()->json(['data' => $payload]);
    }

    /**
     * Congela y guarda el snapshot real de cierre de un mes en saas_monthly_snapshots.
     */
    public function closeSnapshot(CloseSaasMonthlySnapshotRequest $request): JsonResponse
    {
        $data = $request->validated();
        $snapshot = $this->forecastService->closeMonthlySnapshot(
            $data['period'],
            (float) ($data['fixed_costs_usd'] ?? 0),
            $data['notes'] ?? null,
            $request->user()?->id
        );

        return response()->json([
            'message' => 'Cierre mensual congelado correctamente.',
            'data' => new SaasMonthlySnapshotResource($snapshot),
        ]);
    }

    /**
     * Retorna las métricas de Growth & Meta Ads (resumen, CPL, CAC, Scorecard y anuncios paginados).
     */
    public function metrics(GrowthMetricsFilterRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $dashboard = $this->growthMetricsService->getDashboardData(
            $validated['from'] ?? null,
            $validated['to'] ?? null,
            isset($validated['per_page']) ? (int) $validated['per_page'] : 15,
            $validated['campaign_id'] ?? null
        );

        $integration = $this->metaIntegrationService->getCentralIntegration();
        $adsPaginator = $dashboard['ads_paginator'];

        return response()->json([
            'data' => [
                'period_from' => $dashboard['period_from'],
                'period_to' => $dashboard['period_to'],
                'selected_campaign_id' => $dashboard['selected_campaign_id'],
                'campaigns' => $dashboard['campaigns'],
                'source_key' => $dashboard['source_key'],
                'meta_ads_enabled' => $dashboard['meta_ads_enabled'],
                'last_synced_at' => $dashboard['last_synced_at'],
                'last_sync_status' => $dashboard['last_sync_status'],
                'last_sync_error' => $dashboard['last_sync_error'],
                'summary' => $dashboard['summary'],
                'scorecard_weekly' => $dashboard['scorecard_weekly'],
                'rolling_forecast' => $dashboard['rolling_forecast'],
                'mcp_status' => $this->metaMcpClientService->getStatus($integration),
                'ads' => SaasMetaAdMetricResource::collection($adsPaginator->items()),
            ],
            'meta' => [
                'current_page' => $adsPaginator->currentPage(),
                'last_page' => $adsPaginator->lastPage(),
                'per_page' => $adsPaginator->perPage(),
                'total' => $adsPaginator->total(),
            ],
        ]);
    }

    /**
     * Ejecuta una sincronización manual de solo lectura contra Meta Ads usando las credenciales en BD.
     */
    public function syncMetaAds(SyncMetaAdsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $integration = $this->metaIntegrationService->getCentralIntegration();

        try {
            $result = $this->metaIntegrationService->syncIntegration(
                $integration,
                isset($validated['days']) ? (int) $validated['days'] : null
            );

            return response()->json([
                'message' => $result['message'],
                'data' => $result,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Devuelve un snapshot de solo lectura para consumo desde agentes IA / MCP.
     */
    public function mcpSnapshot(GrowthMetricsFilterRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $snapshot = $this->growthMetricsService->getReadOnlyMcpSnapshot(
            $validated['from'] ?? null,
            $validated['to'] ?? null,
            isset($validated['limit']) ? (int) $validated['limit'] : 100
        );

        return response()->json([
            'data' => $snapshot,
        ]);
    }
}
