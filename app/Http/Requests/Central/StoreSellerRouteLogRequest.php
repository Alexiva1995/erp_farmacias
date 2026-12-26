<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class StoreSellerRouteLogRequest extends FormRequest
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
            'route_date' => ['required', 'date'],
            'visits_count' => ['required', 'integer', 'min:0', 'max:200'],
            'zone' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'route_date.required' => 'La fecha de la jornada es obligatoria.',
            'route_date.date' => 'La fecha de la jornada debe tener un formato válido.',
            'visits_count.required' => 'Debe indicar la cantidad de visitas realizadas.',
            'visits_count.integer' => 'La cantidad de visitas debe ser un número entero.',
            'visits_count.min' => 'La cantidad de visitas no puede ser negativa.',
        ];
    }
}
