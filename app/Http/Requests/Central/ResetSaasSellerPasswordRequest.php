<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class ResetSaasSellerPasswordRequest extends FormRequest
{
    /**
     * Determina si el usuario está autorizado para restablecer la contraseña de acceso del vendedor.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para restablecer la contraseña del usuario vinculado a un vendedor.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'generate_password' => ['nullable', 'boolean'],
            'password' => ['nullable', 'string', 'min:8', 'max:100'],
        ];
    }
}
