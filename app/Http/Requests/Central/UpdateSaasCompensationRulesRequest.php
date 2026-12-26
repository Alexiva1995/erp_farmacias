<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSaasCompensationRulesRequest extends FormRequest
{
    /**
     * Determina si el usuario está autorizado para actualizar las reglas globales de compensación.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para la configuración global de compensación comercial.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'closing' => ['required', 'array'],
            'closing.enabled' => ['required', 'boolean'],
            'closing.type' => ['required', 'string', Rule::in(['percentage', 'fixed'])],
            'closing.value' => ['required', 'numeric', 'min:0'],

            'recurring' => ['required', 'array'],
            'recurring.enabled' => ['required', 'boolean'],
            'recurring.base_rate_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'recurring.tiers' => ['nullable', 'array', 'max:20'],
            'recurring.tiers.*.min_active_clients' => ['required', 'integer', 'min:1'],
            'recurring.tiers.*.rate_percent' => ['required', 'numeric', 'min:0', 'max:100'],

            'milestones' => ['required', 'array'],
            'milestones.enabled' => ['required', 'boolean'],
            'milestones.every_n_active_clients' => ['required', 'integer', 'min:1'],
            'milestones.bonus_usd' => ['required', 'numeric', 'min:0'],
            'milestones.bonus_mode' => ['required', 'string', Rule::in(['per_milestone', 'cumulative'])],
            'milestones.max_milestones' => ['nullable', 'integer', 'min:1'],

            'per_diem' => ['required', 'array'],
            'per_diem.enabled' => ['required', 'boolean'],
            'per_diem.daily_amount_usd' => ['required', 'numeric', 'min:0'],
            'per_diem.min_validated_visits' => ['required', 'integer', 'min:0'],
            'per_diem.min_active_clients_to_activate' => ['required', 'integer', 'min:0'],
            'per_diem.activation_condition' => ['nullable', 'string', 'max:255'],
        ];
    }
}
