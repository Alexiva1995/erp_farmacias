<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTenantBillingRequest extends FormRequest
{
    /**
     * Determina si el usuario está autorizado para realizar esta solicitud.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para actualizar el plan y cobro de un tenant.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));

        return [
            'plan' => ['required', 'string', 'max:50'],
            'billing_cycle' => ['nullable', 'string', 'in:monthly,quarterly,semiannual,annual,lifetime'],
            'status' => ['nullable', 'string', 'in:trial,active,grace,past_due,suspended,cancelled'],
            'monthly_price' => ['required', 'numeric', 'min:0'],
            'billing_date' => ['nullable', 'date'],
            'grace_period_ends_at' => ['nullable', 'date'],
            'created_at' => ['nullable', 'date'],
            'max_users' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'max_branches' => ['nullable', 'integer', 'min:1', 'max:500'],
            'can_create_branches' => ['nullable', 'boolean'],
            'contact_name' => ['nullable', 'string', 'max:150'],
            'contact_email' => ['nullable', 'email', 'max:150'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'seller_id' => ['nullable', 'integer', Rule::exists("{$centralConn}.saas_sellers", 'id')->whereNull('deleted_at')],
            'seller_name' => ['nullable', 'string', 'max:100'],
            'seller_assignment_reason' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
