<?php

declare(strict_types=1);

namespace App\Http\Requests\Suppliers;

use Illuminate\Foundation\Http\FormRequest;

class CompareProductOffersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_supplier_id' => ['nullable', 'integer', 'exists:product_suppliers,id'],
            'product_id'          => ['nullable', 'integer', 'exists:products,id'],
            'barcode'             => ['nullable', 'string', 'max:100'],
            'enable_discounts'    => ['nullable', 'boolean'],
        ];
    }
}
