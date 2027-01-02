<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Enums\SaasRockStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSaasRockRequest extends FormRequest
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
            'title' => ['sometimes', 'required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'quarter' => ['sometimes', 'required', 'string', 'regex:/^\d{4}-Q[1-4]$/'],
            'owner_name' => ['sometimes', 'required', 'string', 'max:120'],
            'owner_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'due_date' => ['sometimes', 'required', 'date'],
            'status' => ['sometimes', Rule::in(SaasRockStatusEnum::values())],
            'progress_pct' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
