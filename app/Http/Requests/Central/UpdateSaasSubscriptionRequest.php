<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Enums\SaasBillingCycleEnum;
use App\Enums\SaasSubscriptionStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSaasSubscriptionRequest extends FormRequest
{
    /**
     * Determina si el usuario está autorizado para realizar esta solicitud.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para editar vigencia, límites, overrides de módulos y vendedor de una licencia SaaS.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));

        return [
            'company_name' => ['sometimes', 'required', 'string', 'max:150'],
            'plan_code' => ['sometimes', 'required', 'string', 'max:50'],
            'billing_cycle' => ['sometimes', 'required', 'string', Rule::in(SaasBillingCycleEnum::values())],
            'status' => ['sometimes', 'required', 'string', Rule::in(SaasSubscriptionStatusEnum::values())],
            'price_agreed_usd' => ['sometimes', 'required', 'numeric', 'min:0'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'trial_ends_at' => ['sometimes', 'nullable', 'date'],
            'current_period_ends_at' => ['sometimes', 'nullable', 'date'],
            'grace_period_ends_at' => ['sometimes', 'nullable', 'date'],
            'grace_ends_at' => ['sometimes', 'nullable', 'date'],
            'auto_renew' => ['sometimes', 'boolean'],
            'is_remote' => ['sometimes', 'boolean'],
            'max_users' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'],
            'max_branches' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:500'],
            'can_create_branches' => ['sometimes', 'boolean'],
            'created_at' => ['sometimes', 'nullable', 'date'],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'module_overrides' => ['sometimes', 'nullable', 'array'],
            'seller_id' => ['sometimes', 'nullable', 'integer', Rule::exists("{$centralConn}.saas_sellers", 'id')->whereNull('deleted_at')],
            'seller_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'seller_assignment_reason' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
