<?php

declare(strict_types=1);

namespace App\Http\Requests\Configuration;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAiConfigurationRequest extends FormRequest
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
            'gemini_enabled' => ['sometimes', 'boolean'],
            'gemini_api_key' => ['nullable', 'string', 'max:500'],
            'gemini_backup_api_key' => ['nullable', 'string', 'max:500'],
            'clear_api_key' => ['sometimes', 'boolean'],
            'clear_backup_api_key' => ['sometimes', 'boolean'],
            'gemini_strategy' => ['sometimes', 'string', 'in:cost_first,balanced,quality_first'],
            'gemini_model_priority' => ['sometimes', 'array'],
            'gemini_model_priority.*' => ['string', 'max:120'],
            'gemini_disabled_models' => ['sometimes', 'array'],
            'gemini_disabled_models.*' => ['string', 'max:120'],
            'scope' => ['sometimes', 'string', 'in:current,master'],
        ];
    }
}
