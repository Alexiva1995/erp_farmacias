<?php

namespace App\Http\Requests\InventoryCycle;

use Illuminate\Foundation\Http\FormRequest;

class StoreSaleCountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Determinar si se permite contar sin código de barras
        $allowWithoutBarcode = $this->boolean('allow_without_barcode');

        $rules = [
            'counted_quantity' => 'required|numeric|min:0',
            'system_quantity'  => 'required|numeric',
            'discrepancy'      => 'required|numeric',
            'lots_breakdown'   => 'nullable|array',
            'lots_breakdown.*.lot_id' => 'required_with:lots_breakdown|integer|exists:product_lots,id',
            'lots_breakdown.*.quantity' => 'required_with:lots_breakdown|numeric|min:0',
            'new_lots'         => 'nullable|array',
            'new_lots.*.lot_number' => 'required_with:new_lots|string|max:255',
            'new_lots.*.expiration_date' => 'required_with:new_lots|date',
            'new_lots.*.location' => 'nullable|string|max:255',
            'new_lots.*.quantity' => 'required_with:new_lots|numeric|min:0',
        ];

        if (!$allowWithoutBarcode) {
            $rules['barcode'] = 'required|string';
        }

        return $rules;
    }
}
