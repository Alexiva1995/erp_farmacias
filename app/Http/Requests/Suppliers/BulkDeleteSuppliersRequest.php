<?php

declare(strict_types=1);

namespace App\Http\Requests\Suppliers;

use Illuminate\Foundation\Http\FormRequest;

class BulkDeleteSuppliersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para eliminar múltiples proveedores.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'supplier_ids' => ['required', 'array', 'min:1'],
            'supplier_ids.*' => ['required', 'integer', 'distinct', 'exists:suppliers,id'],
        ];
    }

    /**
     * Mensajes de validación en español.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'supplier_ids.required' => 'Debes seleccionar al menos un proveedor para eliminar.',
            'supplier_ids.array' => 'El formato de proveedores seleccionados no es válido.',
            'supplier_ids.min' => 'Debes seleccionar al menos un proveedor para eliminar.',
            'supplier_ids.*.integer' => 'Uno de los proveedores seleccionados no es válido.',
            'supplier_ids.*.exists' => 'Uno de los proveedores seleccionados ya no existe.',
        ];
    }
}
