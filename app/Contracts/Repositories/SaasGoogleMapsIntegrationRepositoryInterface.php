<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\SaasGoogleMapsIntegration;

interface SaasGoogleMapsIntegrationRepositoryInterface
{
    /**
     * Obtiene la configuración central o la inicializa con valores por defecto.
     */
    public function getOrCreateCentral(): SaasGoogleMapsIntegration;

    /**
     * Busca la configuración central sin crearla.
     */
    public function findCentral(): ?SaasGoogleMapsIntegration;

    /**
     * Actualiza atributos de la integración y retorna la instancia refrescada.
     *
     * @param array<string, mixed> $attributes
     */
    public function updateIntegration(SaasGoogleMapsIntegration $integration, array $attributes): SaasGoogleMapsIntegration;

    /**
     * Persiste el resultado de la última prueba de conexión contra Google Maps Platform.
     */
    public function recordTestResult(
        SaasGoogleMapsIntegration $integration,
        string $status,
        ?string $error = null
    ): SaasGoogleMapsIntegration;
}
