<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class StoreSaasInvoiceRequest extends FormRequest
{
    /**
     * Determina si el usuario está autorizado para realizar esta solicitud.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para emitir una factura de licencia SaaS.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'tenant_id' => ['required_without:saas_subscription_id', 'nullable', 'string', 'max:100'],
            'saas_subscription_id' => ['required_without:tenant_id', 'nullable', 'integer'],
            'seller_id' => ['nullable', 'integer'],
            'seller_name' => ['nullable', 'string', 'max:120'],
            'period_start' => ['nullable', 'date'],
            'period_end' => ['nullable', 'date', 'after_or_equal:period_start'],
            'due_date' => ['nullable', 'date'],
            'subtotal_usd' => ['required', 'numeric', 'min:0'],
            'discount_usd' => ['nullable', 'numeric', 'min:0', 'lte:subtotal_usd'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
