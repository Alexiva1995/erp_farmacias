<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Enums\SaasCommissionTypeEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSaasSellerRequest extends FormRequest
{
    /**
     * Determina si el usuario está autorizado para realizar esta solicitud.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para actualizar un vendedor SaaS.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $sellerId = $this->route('id');
        $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));

        return [
            'code' => [
                'nullable',
                'string',
                'max:50',
                'regex:/^[A-Za-z0-9_-]+$/',
                Rule::unique("{$centralConn}.saas_sellers", 'code')->ignore($sellerId),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'document_number' => ['sometimes', 'nullable', 'string', 'min:6', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:50'],
            'commission_type' => ['sometimes', 'required', 'string', Rule::in(SaasCommissionTypeEnum::values())],
            'commission_value' => ['sometimes', 'required', 'numeric', 'min:0'],
            'monthly_goal_usd' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],

            // Campos opcionales de usuario de acceso en contexto Maestro
            'access_mode' => ['nullable', 'string', Rule::in(['none', 'create', 'link'])],
            'access_enabled' => ['nullable', 'boolean'],
            'create_access_user' => ['nullable', 'boolean'],
            'user_id' => [
                'nullable',
                'integer',
                'exists:users,id',
                Rule::unique("{$centralConn}.saas_sellers", 'user_id')->ignore($sellerId),
            ],
            'access_username' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9_.-]+$/', 'unique:users,username'],
            'access_email' => ['nullable', 'email', 'max:150', 'unique:users,email'],
            'generate_password' => ['nullable', 'boolean'],
            'access_password' => ['nullable', 'string', 'min:6', 'max:100'],

            // Override opcional de compensación comercial
            'use_custom_compensation' => ['nullable', 'boolean'],
            'compensation_rules' => ['nullable', 'array'],
            'compensation_rules.closing' => ['nullable', 'array'],
            'compensation_rules.closing.enabled' => ['nullable', 'boolean'],
            'compensation_rules.closing.type' => ['nullable', 'string', Rule::in(['percentage', 'fixed'])],
            'compensation_rules.closing.value' => ['nullable', 'numeric', 'min:0'],
            'compensation_rules.recurring' => ['nullable', 'array'],
            'compensation_rules.recurring.enabled' => ['nullable', 'boolean'],
            'compensation_rules.recurring.base_rate_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'compensation_rules.recurring.tiers' => ['nullable', 'array', 'max:20'],
            'compensation_rules.recurring.tiers.*.min_active_clients' => ['required_with:compensation_rules.recurring.tiers', 'integer', 'min:1'],
            'compensation_rules.recurring.tiers.*.rate_percent' => ['required_with:compensation_rules.recurring.tiers', 'numeric', 'min:0', 'max:100'],
            'compensation_rules.milestones' => ['nullable', 'array'],
            'compensation_rules.milestones.enabled' => ['nullable', 'boolean'],
            'compensation_rules.milestones.every_n_active_clients' => ['nullable', 'integer', 'min:1'],
            'compensation_rules.milestones.bonus_usd' => ['nullable', 'numeric', 'min:0'],
            'compensation_rules.milestones.bonus_mode' => ['nullable', 'string', Rule::in(['per_milestone', 'cumulative'])],
            'compensation_rules.milestones.max_milestones' => ['nullable', 'integer', 'min:1'],
            'compensation_rules.milestones.steps' => ['nullable', 'array', 'max:20'],
            'compensation_rules.milestones.steps.*.min_active_clients' => ['required_with:compensation_rules.milestones.steps', 'integer', 'min:1'],
            'compensation_rules.milestones.steps.*.bonus_usd' => ['required_with:compensation_rules.milestones.steps', 'numeric', 'min:0'],
            'compensation_rules.per_diem' => ['nullable', 'array'],
            'compensation_rules.per_diem.enabled' => ['nullable', 'boolean'],
            'compensation_rules.per_diem.daily_amount_usd' => ['nullable', 'numeric', 'min:0'],
            'compensation_rules.per_diem.min_validated_visits' => ['nullable', 'integer', 'min:0'],
            'compensation_rules.per_diem.min_active_clients_to_activate' => ['nullable', 'integer', 'min:0'],
            'compensation_rules.per_diem.base_monthly_days_cap' => ['nullable', 'integer', 'min:0'],
            'compensation_rules.per_diem.monthly_cap_tiers' => ['nullable', 'array', 'max:20'],
            'compensation_rules.per_diem.monthly_cap_tiers.*.min_active_clients' => ['required_with:compensation_rules.per_diem.monthly_cap_tiers', 'integer', 'min:1'],
            'compensation_rules.per_diem.monthly_cap_tiers.*.max_days_per_month' => ['required_with:compensation_rules.per_diem.monthly_cap_tiers', 'integer', 'min:0'],
            'compensation_rules.per_diem.activation_condition' => ['nullable', 'string', 'max:255'],
        ];
    }
}
