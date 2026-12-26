<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class GenerateSaasRecurringInvoicesRequest extends FormRequest
{
    /**
     * Determina si el usuario está autorizado para realizar esta solicitud.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para la generación masiva de facturas recurrentes SaaS.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'days_ahead' => ['nullable', 'integer', 'min:0', 'max:90'],
            'dry_run' => ['nullable', 'boolean'],
        ];
    }
}
