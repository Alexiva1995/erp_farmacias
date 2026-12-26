<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class ReportSellerPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'saas_invoice_id' => ['required', 'integer', 'min:1'],
            'amount_usd' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'currency' => ['nullable', 'string', 'in:USD,VES,COP,USDT'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0'],
            'amount_paid_currency' => ['nullable', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'string', 'max:50'],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'paid_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'saas_invoice_id.required' => 'Debe seleccionar la factura a la cual se imputa el pago.',
            'amount_usd.required' => 'El monto en USD es obligatorio.',
            'amount_usd.gt' => 'El monto en USD debe ser mayor a cero.',
            'payment_method.required' => 'El método de pago es obligatorio.',
            'proof.mimes' => 'El comprobante debe ser JPG, PNG, WEBP o PDF.',
            'proof.max' => 'El comprobante no debe superar los 5 MB.',
        ];
    }
}
