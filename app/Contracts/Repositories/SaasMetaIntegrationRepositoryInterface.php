<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\SaasMetaIntegration;
use Illuminate\Support\Collection;

interface SaasMetaIntegrationRepositoryInterface
{
    /**
     * Obtiene la configuración central o la crea con valores por defecto si no existe.
     */
    public function getOrCreateCentral(): SaasMetaIntegration;

    /**
     * Busca la configuración central sin crearla.
     */
    public function findCentral(): ?SaasMetaIntegration;

    /**
     * Lista todas las integraciones con Meta Ads habilitado.
     *
     * @return Collection<int, SaasMetaIntegration>
     */
    public function getActiveMetaAdsIntegrations(): Collection;

    /**
     * Actualiza los atributos de una integración y la retorna refrescada.
     *
     * @param array<string, mixed> $attributes
     */
    public function updateIntegration(SaasMetaIntegration $integration, array $attributes): SaasMetaIntegration;

    /**
     * Registra el resultado de la última sincronización en la integración.
     */
    public function recordSyncResult(SaasMetaIntegration $integration, string $status, ?string $error = null): SaasMetaIntegration;
}
