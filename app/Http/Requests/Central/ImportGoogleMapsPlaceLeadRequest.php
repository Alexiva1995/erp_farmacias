<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class ImportGoogleMapsPlaceLeadRequest extends FormRequest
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
            'google_place_id' => ['required', 'string', 'max:191'],
            'name' => ['required', 'string', 'max:200'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:160'],
            'phone' => ['nullable', 'string', 'max:80'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'google_maps_url' => ['nullable', 'url', 'max:1000'],
            'vertical' => ['nullable', 'string', 'max:40'],
            'seller_id' => ['nullable', 'integer', 'exists:saas_sellers,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
