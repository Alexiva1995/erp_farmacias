<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class StoreSellerRouteVisitRequest extends FormRequest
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
            'route_date' => ['required', 'date_format:Y-m-d'],
            'zone' => ['nullable', 'string', 'max:120'],
            'pharmacy_name' => ['required', 'string', 'max:180'],
            'visited_at' => ['nullable', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'photo' => ['required', 'image', 'max:5120'],
            'create_lead' => ['nullable', 'boolean'],
            'owner_name' => ['nullable', 'string', 'max:180'],
            'phone' => ['nullable', 'string', 'max:40'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'pharmacy_name.required' => 'Indica el nombre de la farmacia visitada.',
            'photo.required' => 'La foto de la fachada/visita es obligatoria para validar el viático.',
            'photo.image' => 'El archivo de evidencia debe ser una imagen válida.',
            'photo.max' => 'La foto no puede superar los 5 MB.',
        ];
    }
}
