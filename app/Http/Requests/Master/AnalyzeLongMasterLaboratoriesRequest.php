<?php

declare(strict_types=1);

namespace App\Http\Requests\Master;

use Illuminate\Foundation\Http\FormRequest;

class AnalyzeLongMasterLaboratoriesRequest extends FormRequest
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
            'min_length' => ['nullable', 'integer', 'min:10', 'max:200'],
            'min_words' => ['nullable', 'integer', 'min:1', 'max:15'],
        ];
    }
}
