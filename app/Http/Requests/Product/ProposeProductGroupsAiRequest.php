<?php

declare(strict_types=1);

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;

class ProposeProductGroupsAiRequest extends FormRequest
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
            'product_ids' => ['nullable', 'array', 'max:50'],
            'product_ids.*' => ['integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'product_ids.array' => 'Los productos seleccionados deben enviarse como una lista válida.',
            'product_ids.max' => 'Solo se pueden analizar hasta 50 productos por lote.',
            'product_ids.*.integer' => 'Cada ID de producto debe ser un número entero.',
            'limit.integer' => 'El límite del lote debe ser un número entero.',
            'limit.min' => 'El límite mínimo del lote es 1 producto.',
            'limit.max' => 'El límite máximo del lote es 50 productos.',
        ];
    }
}
