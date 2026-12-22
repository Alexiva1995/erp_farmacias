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
                'sometimes',
                'required',
                'string',
                'max:50',
                'regex:/^[A-Za-z0-9_-]+$/',
                Rule::unique("{$centralConn}.saas_sellers", 'code')->ignore($sellerId),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:50'],
            'commission_type' => ['sometimes', 'required', 'string', Rule::in(SaasCommissionTypeEnum::values())],
            'commission_value' => ['sometimes', 'required', 'numeric', 'min:0'],
            'monthly_goal_usd' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
