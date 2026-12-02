<?php

declare(strict_types=1);

namespace App\Http\Requests\Finances;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCashClosingDateRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (!$user) {
            return false;
        }

        $roleName = strtolower((string) ($user->role?->name ?? ''));
        return in_array((int) ($user->role_id ?? 0), [1, 4], true)
            || in_array($roleName, ['admin', 'administrador'], true);
    }

    public function rules(): array
    {
        return [
            'closing_date' => ['required', 'date'],
        ];
    }

    public function messages(): array
    {
        return [
            'closing_date.required' => 'La fecha de cierre es obligatoria.',
            'closing_date.date' => 'La fecha de cierre no tiene un formato válido.',
        ];
    }
}
