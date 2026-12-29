<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Enums\SaasRoadmapTaskStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSaasRoadmapTaskRequest extends FormRequest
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
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'details' => ['nullable', 'string', 'max:3000'],
            'day_label' => ['nullable', 'string', 'max:100'],
            'scheduled_date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['sometimes', 'string', Rule::in(SaasRoadmapTaskStatusEnum::values())],
            'notes' => ['nullable', 'string', 'max:3000'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
