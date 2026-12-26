<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Central;

use App\Enums\SaasSubscriptionStatusEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Central\UpdateSaasSettingsRequest;
use App\Http\Resources\Central\SaasSettingResource;
use App\Models\SaasSetting;
use App\Models\SaasSubscription;
use App\Models\Tenant;
use App\Services\Tenancy\SaasSettingsService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Schema;

class SaasSettingsController extends Controller
{
    public function __construct(
        protected SaasSettingsService $settingsService
    ) {
    }

    /**
     * Obtiene la configuración global SaaS junto con la previsualización de impacto.
     */
    public function show(): JsonResponse
    {
        $payload = $this->settingsService->getAll();
        $record = SaasSetting::query()->orderBy('id')->first();

        $payload['updated_at'] = $record?->updated_at?->toIso8601String();
        $payload['updated_by'] = $record?->updated_by;
        $payload['impact_preview'] = $this->buildImpactPreview(
            (int) ($payload['default_grace_days'] ?? 5),
            (int) ($payload['past_due_days_before_suspension'] ?? 7)
        );

        return response()->json([
            'data' => new SaasSettingResource($payload),
        ]);
    }

    /**
     * Actualiza la configuración global SaaS en la base central e invalida caché.
     */
    public function update(UpdateSaasSettingsRequest $request): JsonResponse
    {
        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $record = $this->settingsService->update($request->validated(), $userId);

        $payload = $this->settingsService->getAll();
        $payload['updated_at'] = $record->updated_at?->toIso8601String();
        $payload['updated_by'] = $record->updated_by;
        $payload['impact_preview'] = $this->buildImpactPreview(
            (int) ($payload['default_grace_days'] ?? 5),
            (int) ($payload['past_due_days_before_suspension'] ?? 7)
        );

        return response()->json([
            'message' => 'Configuración global SaaS actualizada exitosamente.',
            'data' => new SaasSettingResource($payload),
        ]);
    }

    /**
     * Calcula cuántas suscripciones comerciales se moverían de estado si enforce_suspensions estuviera activo.
     *
     * @return array<string, int>
     */
    protected function buildImpactPreview(int $graceDays, int $pastDueDays): array
    {
        $preview = [
            'would_move_to_grace' => 0,
            'would_move_to_past_due' => 0,
            'would_move_to_suspended' => 0,
            'total_affected' => 0,
            'excluded_master_count' => 0,
        ];

        $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));
        if (!Schema::connection($centralConn)->hasTable('saas_subscriptions')) {
            return $preview;
        }

        $masterIds = [];
        if (Schema::connection($centralConn)->hasTable('tenants') && Schema::connection($centralConn)->hasColumn('tenants', 'is_master')) {
            $masterIds = Tenant::withTrashed()
                ->where('is_master', true)
                ->pluck('id')
                ->map(static fn ($id): string => strtolower((string) $id))
                ->all();
        }
        $preview['excluded_master_count'] = count($masterIds);

        $today = Carbon::today();
        $subscriptions = SaasSubscription::query()
            ->select(['id', 'tenant_id', 'status', 'current_period_ends_at', 'grace_period_ends_at'])
            ->whereIn('status', [
                SaasSubscriptionStatusEnum::ACTIVE->value,
                SaasSubscriptionStatusEnum::TRIAL->value,
                SaasSubscriptionStatusEnum::GRACE->value,
                SaasSubscriptionStatusEnum::PAST_DUE->value,
            ])
            ->whereNotNull('current_period_ends_at')
            ->get();

        foreach ($subscriptions as $sub) {
            if ($sub->tenant_id && in_array(strtolower((string) $sub->tenant_id), $masterIds, true)) {
                continue;
            }

            $end = Carbon::parse($sub->current_period_ends_at)->startOfDay();
            $graceEnd = $sub->grace_period_ends_at
                ? Carbon::parse($sub->grace_period_ends_at)->startOfDay()
                : (clone $end)->addDays($graceDays);
            $suspendAt = (clone $graceEnd)->addDays($pastDueDays);
            $status = (string) $sub->status;

            if (in_array($status, [SaasSubscriptionStatusEnum::ACTIVE->value, SaasSubscriptionStatusEnum::TRIAL->value], true) && $today->gt($end)) {
                if ($today->gt($suspendAt)) {
                    $preview['would_move_to_suspended']++;
                } elseif ($today->gt($graceEnd)) {
                    $preview['would_move_to_past_due']++;
                } else {
                    $preview['would_move_to_grace']++;
                }
            } elseif ($status === SaasSubscriptionStatusEnum::GRACE->value && $today->gt($graceEnd)) {
                if ($today->gt($suspendAt)) {
                    $preview['would_move_to_suspended']++;
                } else {
                    $preview['would_move_to_past_due']++;
                }
            } elseif ($status === SaasSubscriptionStatusEnum::PAST_DUE->value && $today->gt($suspendAt)) {
                $preview['would_move_to_suspended']++;
            }
        }

        $preview['total_affected'] = $preview['would_move_to_grace']
            + $preview['would_move_to_past_due']
            + $preview['would_move_to_suspended'];

        return $preview;
    }
}
