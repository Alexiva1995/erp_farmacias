<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class ToggleTenantInventoryCountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para excluir o incluir un tenant en el conteo de inventario y stock.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'exclude_from_inventory_count' => ['required', 'boolean'],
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
            'exclude_from_inventory_count.required' => 'Debe indicar si el cliente se excluye del conteo de inventario.',
            'exclude_from_inventory_count.boolean' => 'El valor debe ser verdadero o falso.',
        ];
    }
}
