<?php

namespace App\Http\Requests\Lots;

use App\Enums\ProductLotStatusEnum;
use App\Models\ProductLot;
use App\Rules\ValidateLotQuantity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateLotRequest extends FormRequest
{
    public function authorize()
    {
        $productLot = $this->route('product_lot');

        return $this->user()?->can('update', $productLot ?? ProductLot::class) ?? false;
    }

    public function rules()
    {
        $productLot = $this->route('product_lot');
        $productId = $productLot?->product_id ?? $this->input('product_id');
        $lotId = $productLot?->id;

        return [
            'supplier_id' => 'nullable|exists:suppliers,id',
            'quantity' => ['required', 'numeric', 'min:0', new ValidateLotQuantity($productId, $lotId)],
            'lot_number' => 'nullable|string|max:255',
            'expiration_date' => 'required|date',
            'location' => 'nullable|string|max:255',
            'unit_cost' => 'required|numeric|min:0',
            'status' => ['nullable', 'string', Rule::in(ProductLotStatusEnum::values())],
            'status_reason' => 'nullable|string|max:255',
        ];
    }
}
