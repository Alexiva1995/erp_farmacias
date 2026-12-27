<?php

declare(strict_types=1);

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;

class ApproveProductGroupsAiRequest extends FormRequest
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
            'approvals' => ['required', 'array', 'min:1', 'max:50'],
            'approvals.*.product_id' => ['required', 'integer', 'min:1'],
            'approvals.*.group_id' => ['nullable', 'integer', 'min:1'],
            'approvals.*.new_group_name' => ['nullable', 'string', 'max:255'],
            'approvals.*.active_ingredient' => ['nullable', 'string', 'max:255'],
            'approvals.*.change_request_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'approvals.required' => 'Debes seleccionar al menos una propuesta para aprobar.',
            'approvals.min' => 'Debes seleccionar al menos una propuesta para aprobar.',
            'approvals.max' => 'Solo se pueden aprobar hasta 50 propuestas por operación.',
            'approvals.*.product_id.required' => 'Falta el ID del producto en una de las propuestas.',
            'approvals.*.new_group_name.max' => 'El nombre del nuevo grupo no puede superar 255 caracteres.',
        ];
    }
}
