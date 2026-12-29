<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Enums\SaasLeadChannelEnum;
use App\Enums\SaasLeadPriorityEnum;
use App\Enums\SaasLeadStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class QuickUpdateSaasLeadRequest extends FormRequest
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
            'pharmacy_name' => ['sometimes', 'nullable', 'string', 'max:180'],
            'channel' => ['sometimes', 'string', Rule::in(SaasLeadChannelEnum::values())],
            'status' => ['sometimes', 'string', Rule::in(SaasLeadStatusEnum::values())],
            'priority' => ['sometimes', 'string', Rule::in(SaasLeadPriorityEnum::values())],
            'next_follow_up_at' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'seller_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }
}
