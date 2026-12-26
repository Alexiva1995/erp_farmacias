<?php

declare(strict_types=1);

namespace App\Http\Requests\Master;

use Illuminate\Foundation\Http\FormRequest;

class AnalyzeMasterLaboratoriesRequest extends FormRequest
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
            'include_ai' => ['nullable', 'boolean'],
            'protect_generales' => ['nullable', 'boolean'],
        ];
    }
}
