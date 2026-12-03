<?php

declare(strict_types=1);

namespace App\Http\Requests\Suppliers;

use Illuminate\Foundation\Http\FormRequest;

class ApplyBestPricesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'detail_ids'   => ['required', 'array', 'min:1'],
            'detail_ids.*' => ['required', 'integer', 'exists:auto_order_details,id'],
        ];
    }
}
