<?php

namespace App\Http\Requests\Lots;

use App\Enums\ProductLotStatusEnum;
use App\Models\ProductLot;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BatchUpdateLotRequest extends FormRequest
{
    public function authorize()
    {
        return $this->user()?->can('create', ProductLot::class) ?? false;
    }

    public function rules()
    {
        return [
            'product_id' => 'required|integer|exists:products,id',
            'lots' => 'required|array|min:1',
            'lots.*.id' => 'nullable|integer',
            'lots.*.product_variant_id' => 'nullable|integer',
            'lots.*.lot_number' => 'required|string|max:255',
            'lots.*.quantity' => 'required|numeric|min:0',
            'lots.*.expiration_date' => 'required|date',
            'lots.*.unit_cost' => 'nullable|numeric|min:0',
            'lots.*.location' => 'nullable|string|max:255',
            'lots.*.status' => ['nullable', 'string', Rule::in(ProductLotStatusEnum::values())],
            'lots.*.status_reason' => 'nullable|string|max:255',
        ];
    }
}
