<?php

declare(strict_types=1);

namespace App\Http\Requests\Fiscal;

use Illuminate\Foundation\Http\FormRequest;

class UpdateFiscalZReportRangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'report_number'               => ['nullable', 'integer', 'min:1'],
            'resequence_subsequent'       => ['nullable', 'boolean'],
            'cascade_subsequent_invoices' => ['nullable', 'boolean'],
            'first_invoice_number'        => ['nullable', 'string', 'max:50'],
            'last_invoice_number'         => ['nullable', 'string', 'max:50'],
            'recalculate'           => ['nullable', 'boolean'],
            'exempt_amount'         => ['nullable', 'numeric'],
            'base_16_amount'        => ['nullable', 'numeric'],
            'iva_amount'            => ['nullable', 'numeric'],
            'igtf_amount'           => ['nullable', 'numeric'],
            'total_amount'          => ['nullable', 'numeric'],
        ];
    }
}
