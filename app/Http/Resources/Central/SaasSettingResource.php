<?php

declare(strict_types=1);

namespace App\Http\Resources\Central;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SaasSettingResource extends JsonResource
{
    /**
     * Transforma la configuración global SaaS consolidada en respuesta API.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = is_array($this->resource) ? $this->resource : [];
        $billing = (array) ($data['billing'] ?? []);

        return [
            'enforce_suspensions' => (bool) ($data['enforce_suspensions'] ?? false),
            'default_grace_days' => (int) ($data['default_grace_days'] ?? 5),
            'past_due_days_before_suspension' => (int) ($data['past_due_days_before_suspension'] ?? 7),
            'default_cop_rate' => (float) ($billing['default_cop_rate'] ?? 3400),
            'admin_notify_email' => (string) ($billing['admin_notify_email'] ?? ''),
            'binance_email' => (string) ($billing['binance_email'] ?? ''),
            'bs_banco' => (string) ($billing['bs_banco'] ?? ''),
            'bs_cuenta' => (string) ($billing['bs_cuenta'] ?? ''),
            'bs_titular' => (string) ($billing['bs_titular'] ?? ''),
            'bs_cedula' => (string) ($billing['bs_cedula'] ?? ''),
            'cop_cuenta' => (string) ($billing['cop_cuenta'] ?? ''),
            'cop_titular' => (string) ($billing['cop_titular'] ?? ''),
            'cop_cc' => (string) ($billing['cop_cc'] ?? ''),
            'updated_at' => $data['updated_at'] ?? null,
            'updated_by' => $data['updated_by'] ?? null,
            'impact_preview' => $data['impact_preview'] ?? null,
        ];
    }
}
