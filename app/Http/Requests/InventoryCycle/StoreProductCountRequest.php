<?php

namespace App\Http\Requests\InventoryCycle;

use Illuminate\Foundation\Http\FormRequest;

class StoreProductCountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isSimple = filter_var($this->query('simple', false), FILTER_VALIDATE_BOOLEAN);
        $allowWithoutBarcode = $this->boolean('allow_without_barcode');

        $rules = [
            'counted_quantity' => 'required|numeric|min:0',
            'system_quantity' => 'required|numeric',
            'discrepancy' => 'required|numeric',
            'lots_breakdown' => 'nullable|array',
            'lots_breakdown.*.lot_id' => 'required_with:lots_breakdown|integer|exists:product_lots,id',
            'lots_breakdown.*.quantity' => 'required_with:lots_breakdown|numeric|min:0',
            'new_lots' => 'nullable|array',
            'new_lots.*.lot_number' => 'required_with:new_lots|string|max:255',
            'new_lots.*.expiration_date' => 'required_with:new_lots|date',
            'new_lots.*.location' => 'nullable|string|max:255',
            'new_lots.*.quantity' => 'required_with:new_lots|numeric|min:0',
            'variants_breakdown' => 'nullable|array',
            'variants_breakdown.*.variant_id' => 'required_with:variants_breakdown|integer|exists:product_variants,id',
            'variants_breakdown.*.quantity' => 'required_with:variants_breakdown|numeric|min:0',
        ];

        if (!$allowWithoutBarcode) {
            $rules['barcode'] = 'required|string';
        }

        if ($isSimple) {
            $rules['updated_lots'] = 'nullable|array';
            $rules['updated_lots.*.id'] = 'required_with:updated_lots|integer|exists:product_lots,id';
            $rules['updated_lots.*.quantity'] = 'required_with:updated_lots|numeric|min:0';
        }

        return $rules;
    }
}
