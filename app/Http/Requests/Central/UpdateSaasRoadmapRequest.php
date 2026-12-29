<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Enums\SaasRoadmapStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSaasRoadmapRequest extends FormRequest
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
            'description' => ['nullable', 'string', 'max:2000'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'global_goal' => ['nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'string', Rule::in(SaasRoadmapStatusEnum::values())],
            'owner_user_id' => ['nullable', 'integer'],
        ];
    }
}
