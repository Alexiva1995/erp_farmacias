<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Models\SaasSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class SaasSettingsService
{
    public const CACHE_KEY = 'saas_settings:central';
    public const CACHE_TTL_SECONDS = 300;

    /**
     * Obtiene la configuración SaaS consolidada desde la BD central con fallback a config/saas.php.
     */
    public function getAll(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, function (): array {
            $defaults = $this->getConfigDefaults();

            $record = $this->fetchCentralRecord();
            if (!$record) {
                return $defaults;
            }

            return [
                'enforce_suspensions' => (bool) ($record->enforce_suspensions ?? $defaults['enforce_suspensions']),
                'default_grace_days' => max(0, (int) ($record->default_grace_days ?? $defaults['default_grace_days'])),
                'past_due_days_before_suspension' => max(0, (int) ($record->past_due_days_before_suspension ?? $defaults['past_due_days_before_suspension'])),
                'billing' => [
                    'default_cop_rate' => (float) ($record->default_cop_rate !== null && $record->default_cop_rate > 0
                        ? $record->default_cop_rate
                        : $defaults['billing']['default_cop_rate']),
                    'admin_notify_email' => $this->stringOrFallback($record->admin_notify_email, $defaults['billing']['admin_notify_email']),
                    'binance_email' => $this->stringOrFallback($record->binance_email, $defaults['billing']['binance_email']),
                    'bs_banco' => $this->stringOrFallback($record->bs_banco, $defaults['billing']['bs_banco']),
                    'bs_cuenta' => $this->stringOrFallback($record->bs_cuenta, $defaults['billing']['bs_cuenta']),
                    'bs_titular' => $this->stringOrFallback($record->bs_titular, $defaults['billing']['bs_titular']),
                    'bs_cedula' => $this->stringOrFallback($record->bs_cedula, $defaults['billing']['bs_cedula']),
                    'cop_cuenta' => $this->stringOrFallback($record->cop_cuenta, $defaults['billing']['cop_cuenta']),
                    'cop_titular' => $this->stringOrFallback($record->cop_titular, $defaults['billing']['cop_titular']),
                    'cop_cc' => $this->stringOrFallback($record->cop_cc, $defaults['billing']['cop_cc']),
                ],
            ];
        });
    }

    /**
     * Indica si el bloqueo/transición automática por mora está habilitado.
     */
    public function enforceSuspensions(): bool
    {
        return (bool) ($this->getAll()['enforce_suspensions'] ?? false);
    }

    /**
     * Obtiene los días de gracia por defecto cuando el plan no los especifica.
     */
    public function defaultGraceDays(): int
    {
        return max(0, (int) ($this->getAll()['default_grace_days'] ?? 5));
    }

    /**
     * Obtiene los días adicionales en estado past_due antes de suspender.
     */
    public function pastDueDaysBeforeSuspension(): int
    {
        return max(0, (int) ($this->getAll()['past_due_days_before_suspension'] ?? 7));
    }

    /**
     * Obtiene la tasa COP por defecto para correos y cálculos de cobro.
     */
    public function defaultCopRate(): float
    {
        $rate = (float) ($this->getAll()['billing']['default_cop_rate'] ?? 3400);

        return $rate > 0 ? $rate : 3400.0;
    }

    /**
     * Obtiene el bloque de datos comerciales y cuentas receptoras para facturación SaaS.
     */
    public function billing(): array
    {
        $all = $this->getAll();

        return (array) ($all['billing'] ?? $this->getConfigDefaults()['billing']);
    }

    /**
     * Crea o actualiza el registro único de configuración SaaS en BD central e invalida caché.
     */
    public function update(array $data, ?int $updatedBy = null): SaasSetting
    {
        $existing = SaasSetting::query()->orderBy('id')->first();
        $payload = $data;

        if ($updatedBy !== null) {
            $payload['updated_by'] = $updatedBy;
        }

        if ($existing) {
            $existing->update($payload);
            $record = $existing->fresh();
        } else {
            $record = SaasSetting::create($payload);
        }

        $this->flushCache();

        return $record;
    }

    /**
     * Invalida la caché de configuración SaaS central.
     */
    public function flushCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Consulta segura del registro único en la conexión central.
     */
    protected function fetchCentralRecord(): ?SaasSetting
    {
        try {
            $centralConnection = (string) config('tenancy.database.central_connection', config('database.default'));
            if (!Schema::connection($centralConnection)->hasTable('saas_settings')) {
                return null;
            }

            return SaasSetting::query()->orderBy('id')->first();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Valores de respaldo leídos desde config/saas.php.
     */
    protected function getConfigDefaults(): array
    {
        return [
            'enforce_suspensions' => (bool) config('saas.enforce_suspensions', false),
            'default_grace_days' => max(0, (int) config('saas.default_grace_days', 5)),
            'past_due_days_before_suspension' => max(0, (int) config('saas.past_due_days_before_suspension', 7)),
            'billing' => [
                'default_cop_rate' => (float) config('saas.billing.default_cop_rate', 3400),
                'admin_notify_email' => (string) config('saas.billing.admin_notify_email', ''),
                'binance_email' => (string) config('saas.billing.binance_email', ''),
                'bs_banco' => (string) config('saas.billing.bs_banco', ''),
                'bs_cuenta' => (string) config('saas.billing.bs_cuenta', ''),
                'bs_titular' => (string) config('saas.billing.bs_titular', ''),
                'bs_cedula' => (string) config('saas.billing.bs_cedula', ''),
                'cop_cuenta' => (string) config('saas.billing.cop_cuenta', ''),
                'cop_titular' => (string) config('saas.billing.cop_titular', ''),
                'cop_cc' => (string) config('saas.billing.cop_cc', ''),
            ],
        ];
    }

    /**
     * Retorna el valor de BD si no es nulo ni vacío; en caso contrario el respaldo de config.
     */
    protected function stringOrFallback(?string $value, string $fallback): string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed !== '' ? $trimmed : $fallback;
    }
}
