<?php

namespace App\Http\Requests\Lots;

use App\Enums\ProductLotStatusEnum;
use App\Models\ProductLot;
use App\Rules\ValidateLotQuantity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLotRequest extends FormRequest
{
    public function authorize()
    {
        return $this->user()?->can('create', ProductLot::class) ?? false;
    }

    public function rules()
    {
        return [
            'product_id' => 'required|exists:products,id',
            'product_variant_id' => 'nullable|integer|exists:product_variants,id',
            'quantity' => ['required', 'numeric', 'gt:0', new ValidateLotQuantity($this->input('product_id'))],
            'expiration_date' => 'required|date',
            'lot_number' => 'nullable|string|max:255',
            'unit_cost' => 'nullable|numeric|min:0',
            'location' => 'nullable|string|max:255',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'status' => ['nullable', 'string', Rule::in(ProductLotStatusEnum::values())],
            'status_reason' => 'nullable|string|max:255',
        ];
    }
}
