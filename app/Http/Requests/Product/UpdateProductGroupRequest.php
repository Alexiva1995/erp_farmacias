<?php

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProductGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(\App\Services\Products\ProductPermissionService::class)
            ->hasCapability($this->user(), 'products.edit');
    }

    public function rules(): array
    {
        return [
            'group_id' => 'nullable|integer|exists:groups_products,id'
        ];
    }
}
