<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Enums\SaasRoadmapTaskStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MoveSaasRoadmapTaskRequest extends FormRequest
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
            'status' => ['required', 'string', Rule::in(SaasRoadmapTaskStatusEnum::values())],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:3000'],
        ];
    }
}
