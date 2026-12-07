<?php

declare(strict_types=1);

namespace App\Http\Requests\Suppliers\Dronena;

use App\Enums\DronenaBranch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DronenaQueryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para consultas generales a la API de Droguería Nena.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'branch' => ['nullable', 'string', Rule::in(DronenaBranch::codes())],
            'date' => ['nullable', 'string', 'max:10'],
        ];
    }
}
