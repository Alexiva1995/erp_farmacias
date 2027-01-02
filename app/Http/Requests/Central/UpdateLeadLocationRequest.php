<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class UpdateLeadLocationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para corregir manualmente la ubicación de un lead.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'mode' => ['required', 'in:url,address,coords'],
            'google_maps_url' => ['required_if:mode,url', 'nullable', 'url', 'max:2000'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:160'],
            'latitude' => ['required_if:mode,coords', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['required_if:mode,coords', 'nullable', 'numeric', 'between:-180,180'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'mode.required' => 'Selecciona un método para corregir la ubicación.',
            'google_maps_url.required_if' => 'Pega un enlace válido de Google Maps.',
            'google_maps_url.url' => 'El enlace de Google Maps no tiene un formato válido.',
            'latitude.required_if' => 'Indica la latitud exacta.',
            'longitude.required_if' => 'Indica la longitud exacta.',
        ];
    }
}
