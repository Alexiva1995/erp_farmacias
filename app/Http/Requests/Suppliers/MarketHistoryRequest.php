<?php

declare(strict_types=1);

namespace App\Http\Requests\Suppliers;

use Illuminate\Foundation\Http\FormRequest;

class MarketHistoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para consultar el histórico semanal de precios de mercado.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'barcode'            => ['required', 'string', 'max:100'],
            'raw_supplier_price' => ['nullable', 'boolean'],
            'max_weeks'          => ['nullable', 'integer', 'min:1', 'max:26'],
            'include_offers'     => ['nullable', 'boolean'],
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
            'barcode.required' => 'El parámetro barcode es requerido.',
        ];
    }
}
