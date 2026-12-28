<?php

declare(strict_types=1);

namespace App\Http\Requests\Configuration;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ExecuteInvoicesJsonRequest extends FormRequest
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
            'dry_run' => ['sometimes', 'boolean'],
            'skip_duplicates' => ['sometimes', 'boolean'],
            'invoices' => ['required', 'array', 'min:1'],
            'invoices.*.supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'invoices.*.invoice_number' => ['required', 'string', 'max:100'],
            'invoices.*.control_number' => ['nullable', 'string', 'max:100'],
            'invoices.*.created_invoice_date' => ['required', 'date'],
            'invoices.*.received_date' => ['nullable', 'date'],
            'invoices.*.exp_date' => ['required', 'date'],
            'invoices.*.payment_date' => ['required', 'date'],
            'invoices.*.currency' => ['sometimes', 'nullable', 'string', Rule::in(['Bs', 'USD', 'COP'])],
            'invoices.*.exchange_rate' => ['nullable', 'numeric', 'min:0'],
            'invoices.*.temp_file_token' => ['sometimes', 'nullable', 'string', 'max:255'],
            'invoices.*.exempt_amount' => ['nullable', 'numeric', 'min:0'],
            'invoices.*.taxable_base' => ['nullable', 'numeric', 'min:0'],
            'invoices.*.tax_amount' => ['nullable', 'numeric', 'min:0'],
            'invoices.*.total_amount' => ['required', 'numeric', 'gt:0'],
            'invoices.*.total_usd' => ['nullable', 'numeric', 'min:0'],
            'invoices.*.items' => ['required', 'array', 'min:1'],
            'invoices.*.items.*.mode' => ['required', Rule::in(['link', 'create'])],
            'invoices.*.items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'invoices.*.items.*.new_barcode' => ['nullable', 'string', 'max:100'],
            'invoices.*.items.*.new_name' => ['nullable', 'string', 'max:255'],
            'invoices.*.items.*.new_active_ingredient' => ['nullable', 'string', 'max:255'],
            'invoices.*.items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'invoices.*.items.*.unit_cost_bs' => ['required', 'numeric', 'min:0'],
            'invoices.*.items.*.total_cost_bs' => ['required', 'numeric', 'min:0'],
            'invoices.*.items.*.lot_number' => ['nullable', 'string', 'max:100'],
            'invoices.*.items.*.expiration_date' => ['nullable', 'date'],
            'invoices.*.items.*.tax_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'invoices.required' => 'No se recibieron facturas para importar.',
            'invoices.*.supplier_id.required' => 'Todas las facturas deben tener un proveedor seleccionado.',
            'invoices.*.invoice_number.required' => 'Todas las facturas deben tener número de factura.',
            'invoices.*.exchange_rate.gt' => 'La tasa de cambio debe ser mayor a 0.',
            'invoices.*.items.required' => 'Cada factura debe tener al menos un renglón.',
        ];
    }
}
