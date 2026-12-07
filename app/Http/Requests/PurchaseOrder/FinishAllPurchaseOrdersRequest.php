<?php

declare(strict_types=1);

namespace App\Http\Requests\PurchaseOrder;

use Illuminate\Foundation\Http\FormRequest;

class FinishAllPurchaseOrdersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status'           => ['nullable', 'integer', 'in:0,1'],
            'selectedSupplier' => ['nullable', 'integer', 'exists:suppliers,id'],
            'search'           => ['nullable', 'string', 'max:255'],
            'start_date'       => ['nullable', 'date'],
            'end_date'         => ['nullable', 'date'],
        ];
    }
}
