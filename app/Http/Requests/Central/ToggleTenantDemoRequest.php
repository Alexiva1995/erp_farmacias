<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class ToggleTenantDemoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para marcar o desmarcar un tenant como entorno demo.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'is_demo' => ['required', 'boolean'],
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
            'is_demo.required' => 'Debe indicar si el entorno es demo o comercial.',
            'is_demo.boolean' => 'El valor de entorno demo debe ser verdadero o falso.',
        ];
    }
}
