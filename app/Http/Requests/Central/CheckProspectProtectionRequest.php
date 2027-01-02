<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class CheckProspectProtectionRequest extends FormRequest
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
            'pharmacy_name' => ['nullable', 'string', 'max:200'],
            'whatsapp' => ['nullable', 'string', 'max:60'],
            'exclude_lead_id' => ['nullable', 'integer'],
        ];
    }
}
