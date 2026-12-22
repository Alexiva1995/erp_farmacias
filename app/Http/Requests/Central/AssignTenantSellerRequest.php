<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class AssignTenantSellerRequest extends FormRequest
{
    /**
     * Determina si el usuario está autorizado para realizar esta solicitud.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para asignar o reasignar un tenant a un vendedor.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));

        return [
            'tenant_id' => ['required', 'string', 'max:100'],
            'seller_id' => ['nullable', 'integer', "exists:{$centralConn}.saas_sellers,id"],
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }
}
