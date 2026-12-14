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
        return $this->user()?->can('update', ProductLot::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $lots = $this->input('lots');
        if (!is_array($lots)) {
            return;
        }

        foreach ($lots as $index => $lot) {
            if (is_array($lot) && array_key_exists('expiration_date', $lot) && is_string($lot['expiration_date']) && trim($lot['expiration_date']) === '') {
                $lots[$index]['expiration_date'] = null;
            }
        }

        $this->merge(['lots' => $lots]);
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
            'lots.*.expiration_date' => 'nullable|date',
            'lots.*.unit_cost' => 'nullable|numeric|min:0',
            'lots.*.location' => 'nullable|string|max:255',
            'lots.*.status' => ['nullable', 'string', Rule::in(ProductLotStatusEnum::values())],
            'lots.*.status_reason' => 'nullable|string|max:255',
            'is_physical_adjustment' => 'nullable|boolean',
            'adjustment_reason' => 'nullable|string|max:255',
        ];
    }
}
