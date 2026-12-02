<?php

declare(strict_types=1);

namespace App\Http\Requests\CashClosure;

use App\Enums\ThirdPartyProvider;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreThirdPartyCollectionRequest extends FormRequest
{
    /**
     * Determinar si el usuario está autorizado a realizar esta solicitud.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para registrar un ingreso de efectivo por cuenta de terceros.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'provider' => ['required', 'string', Rule::in(array_column(ThirdPartyProvider::cases(), 'value'))],
            'reference' => ['required', 'string', 'max:100'],
            'currency' => ['required', 'string', Rule::in(['USD', 'COP', 'BS'])],
            'payment_method' => ['nullable', 'string', Rule::in(['CASH'])],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999.99'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Mensajes de validación personalizados en español.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'provider.required' => 'Debe seleccionar el aliado o proveedor.',
            'reference.required' => 'El número de guía o referencia es obligatorio.',
            'currency.required' => 'Debe seleccionar la moneda del efectivo recibido.',
            'currency.in' => 'La moneda debe ser USD, COP o BS.',
            'amount.required' => 'El monto es obligatorio.',
            'amount.gt' => 'El monto debe ser mayor a cero.',
        ];
    }
}
