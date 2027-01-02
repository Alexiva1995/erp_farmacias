<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSaasScorecardTargetRequest extends FormRequest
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
            'label' => ['sometimes', 'string', 'max:120'],
            'target_value' => ['required', 'numeric', 'min:0'],
            'warning_value' => ['required', 'numeric', 'min:0'],
            'direction' => ['sometimes', Rule::in(['higher_is_better', 'lower_is_better'])],
        ];
    }
}
