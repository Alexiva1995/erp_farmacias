<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\SaasGoogleMapsIntegrationRepositoryInterface;
use App\Models\SaasGoogleMapsIntegration;
use Carbon\Carbon;

class SaasGoogleMapsIntegrationRepository implements SaasGoogleMapsIntegrationRepositoryInterface
{
    /**
     * Obtiene la integración central de Google Maps o la crea con valores por defecto.
     */
    public function getOrCreateCentral(): SaasGoogleMapsIntegration
    {
        return SaasGoogleMapsIntegration::query()->firstOrCreate(
            ['owner_scope' => 'central'],
            [
                'enabled' => false,
                'default_country' => 'VE',
                'default_city' => 'San Cristóbal, Táchira',
            ]
        );
    }

    /**
     * Busca la integración central sin crearla.
     */
    public function findCentral(): ?SaasGoogleMapsIntegration
    {
        return SaasGoogleMapsIntegration::query()
            ->where('owner_scope', 'central')
            ->first();
    }

    /**
     * Actualiza los campos de la integración y devuelve la instancia actualizada.
     *
     * @param array<string, mixed> $attributes
     */
    public function updateIntegration(SaasGoogleMapsIntegration $integration, array $attributes): SaasGoogleMapsIntegration
    {
        $integration->fill($attributes);
        $integration->save();

        return $integration->refresh();
    }

    /**
     * Registra fecha, estado y error (si aplica) de la última prueba de API key.
     */
    public function recordTestResult(
        SaasGoogleMapsIntegration $integration,
        string $status,
        ?string $error = null
    ): SaasGoogleMapsIntegration {
        $integration->last_tested_at = Carbon::now();
        $integration->last_test_status = $status;
        $integration->last_test_error = $error;
        $integration->save();

        return $integration->refresh();
    }
}
