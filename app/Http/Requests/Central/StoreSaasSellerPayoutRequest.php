<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class StoreSaasSellerPayoutRequest extends FormRequest
{
    /**
     * Determina si el usuario está autorizado para realizar esta solicitud.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para registrar el pago de comisiones a un vendedor SaaS.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'period_from' => ['nullable', 'date'],
            'period_to' => ['nullable', 'date', 'after_or_equal:period_from'],
            'first_month_usd' => ['nullable', 'numeric', 'min:0'],
            'recurring_usd' => ['nullable', 'numeric', 'min:0'],
            'bonuses_usd' => ['nullable', 'numeric', 'min:0'],
            'total_usd' => ['required_without_all:commission_ids,settle_all_pending', 'nullable', 'numeric', 'gt:0'],
            'commission_ids' => ['nullable', 'array', 'min:1'],
            'commission_ids.*' => ['integer', 'min:1'],
            'settle_all_pending' => ['nullable', 'boolean'],
            'payment_method' => ['required', 'string', 'max:40'],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'paid_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
