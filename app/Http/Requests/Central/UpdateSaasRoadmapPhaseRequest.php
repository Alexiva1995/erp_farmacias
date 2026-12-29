<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSaasRoadmapPhaseRequest extends FormRequest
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
            'title' => ['sometimes', 'required', 'string', 'max:180'],
            'date_range_label' => ['nullable', 'string', 'max:100'],
            'goal' => ['nullable', 'string', 'max:255'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'color' => ['nullable', 'string', Rule::in(['primary', 'secondary', 'info', 'success', 'warning', 'error'])],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
