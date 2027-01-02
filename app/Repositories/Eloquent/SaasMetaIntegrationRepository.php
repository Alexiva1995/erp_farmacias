<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\SaasMetaIntegrationRepositoryInterface;
use App\Models\SaasMetaIntegration;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class SaasMetaIntegrationRepository implements SaasMetaIntegrationRepositoryInterface
{
    /**
     * Obtiene la integración central de Tova ERP o la inicializa con valores por defecto.
     */
    public function getOrCreateCentral(): SaasMetaIntegration
    {
        return SaasMetaIntegration::query()->firstOrCreate(
            [
                'owner_scope' => 'central',
                'tenant_id' => null,
            ],
            [
                'name' => 'Cuenta Tova ERP',
                'meta_ads_enabled' => false,
                'api_version' => (string) config('meta_ads.api_version', 'v21.0'),
                'mcp_enabled' => false,
            ]
        );
    }

    /**
     * Busca la integración central sin crearla.
     */
    public function findCentral(): ?SaasMetaIntegration
    {
        return SaasMetaIntegration::query()
            ->where('owner_scope', 'central')
            ->whereNull('tenant_id')
            ->first();
    }

    /**
     * Obtiene todas las integraciones con sincronización de Meta Ads habilitada.
     *
     * @return Collection<int, SaasMetaIntegration>
     */
    public function getActiveMetaAdsIntegrations(): Collection
    {
        return SaasMetaIntegration::query()
            ->where('meta_ads_enabled', true)
            ->orderBy('id')
            ->get();
    }

    /**
     * Actualiza una integración y retorna la instancia persistida.
     *
     * @param array<string, mixed> $attributes
     */
    public function updateIntegration(SaasMetaIntegration $integration, array $attributes): SaasMetaIntegration
    {
        $integration->fill($attributes);
        $integration->save();

        return $integration->refresh();
    }

    /**
     * Registra la marca de tiempo, estado y posible error del último sync.
     */
    public function recordSyncResult(SaasMetaIntegration $integration, string $status, ?string $error = null): SaasMetaIntegration
    {
        $integration->last_synced_at = Carbon::now();
        $integration->last_sync_status = $status;
        $integration->last_sync_error = $error;
        $integration->save();

        return $integration->refresh();
    }
}
