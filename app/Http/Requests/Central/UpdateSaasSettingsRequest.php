<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSaasSettingsRequest extends FormRequest
{
    /**
     * La autorización se delega a SaasSettingPolicy en las rutas/controlador.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para la configuración global SaaS.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'enforce_suspensions' => ['required', 'boolean'],
            'default_grace_days' => ['required', 'integer', 'min:0', 'max:90'],
            'past_due_days_before_suspension' => ['required', 'integer', 'min:0', 'max:180'],
            'default_cop_rate' => ['required', 'numeric', 'min:1', 'max:100000'],
            'admin_notify_email' => ['nullable', 'email', 'max:150'],
            'binance_email' => ['nullable', 'email', 'max:150'],
            'bs_banco' => ['nullable', 'string', 'max:120'],
            'bs_cuenta' => ['nullable', 'string', 'max:120'],
            'bs_titular' => ['nullable', 'string', 'max:150'],
            'bs_cedula' => ['nullable', 'string', 'max:40'],
            'cop_cuenta' => ['nullable', 'string', 'max:120'],
            'cop_titular' => ['nullable', 'string', 'max:150'],
            'cop_cc' => ['nullable', 'string', 'max:40'],
        ];
    }

    /**
     * Mensajes de validación en español.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'enforce_suspensions.required' => 'Debe indicar si las suspensiones automáticas están habilitadas.',
            'default_grace_days.min' => 'Los días de gracia no pueden ser negativos.',
            'default_grace_days.max' => 'Los días de gracia no pueden superar 90.',
            'past_due_days_before_suspension.min' => 'Los días en mora antes de suspensión no pueden ser negativos.',
            'past_due_days_before_suspension.max' => 'Los días en mora no pueden superar 180.',
            'default_cop_rate.min' => 'La tasa COP debe ser mayor o igual a 1.',
            'admin_notify_email.email' => 'El correo de notificaciones administrativas no es válido.',
            'binance_email.email' => 'El correo de Binance Pay no es válido.',
        ];
    }
}
