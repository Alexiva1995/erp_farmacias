<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSaasGoogleMapsIntegrationRequest extends FormRequest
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
            'enabled' => ['required', 'boolean'],
            'api_key' => ['nullable', 'string', 'max:512'],
            'clear_api_key' => ['nullable', 'boolean'],
            'browser_api_key' => ['nullable', 'string', 'max:512'],
            'clear_browser_api_key' => ['nullable', 'boolean'],
            'default_country' => ['nullable', 'string', 'size:2'],
            'default_city' => ['nullable', 'string', 'max:160'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'default_country.size' => 'El código de país debe ser ISO de 2 letras (ej. VE, CO).',
        ];
    }
}
