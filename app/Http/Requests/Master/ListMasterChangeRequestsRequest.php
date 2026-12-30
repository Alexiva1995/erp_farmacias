<?php

declare(strict_types=1);

namespace App\Http\Requests\Master;

use Illuminate\Foundation\Http\FormRequest;

class ListMasterChangeRequestsRequest extends FormRequest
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
            'status' => ['sometimes', 'nullable', 'string', 'in:pending,approved,rejected,all'],
            'tenant_id' => ['sometimes', 'nullable', 'string', 'max:120'],
            'product_tenant_id' => ['sometimes', 'nullable', 'string', 'max:120'],
            'origin' => ['sometimes', 'nullable', 'string', 'in:all,normalizer,tenants'],
            'quality' => ['sometimes', 'nullable', 'string', 'in:all,clean,alerts'],
            'q' => ['sometimes', 'nullable', 'string', 'max:255'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
