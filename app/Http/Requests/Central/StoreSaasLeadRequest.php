<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Enums\SaasLeadChannelEnum;
use App\Enums\SaasLeadStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSaasLeadRequest extends FormRequest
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
            'pharmacy_name' => ['nullable', 'string', 'max:180'],
            'owner_name' => ['nullable', 'string', 'max:180'],
            'phone' => ['nullable', 'string', 'max:40'],
            'channel' => ['required', 'string', Rule::in(SaasLeadChannelEnum::values())],
            'status' => ['required', 'string', Rule::in(SaasLeadStatusEnum::values())],
            'next_follow_up_at' => ['nullable', 'date_format:Y-m-d'],
            'demo_scheduled_at' => ['nullable', 'date'],
            'seller_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'current_system' => ['nullable', 'string', 'max:120'],
            'main_pain_point' => ['nullable', 'string', 'max:180'],
            'main_objection' => ['nullable', 'string', 'max:180'],
        ];
    }

    /**
     * Garantiza que al menos uno de los identificadores principales sea suministrado.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $pharmacy = trim((string) $this->input('pharmacy_name', ''));
            $owner = trim((string) $this->input('owner_name', ''));
            $phone = trim((string) $this->input('phone', ''));

            if ($pharmacy === '' && $owner === '' && $phone === '') {
                $validator->errors()->add('owner_name', 'Indica al menos la farmacia, el dueño o el teléfono.');
            }
        });
    }
}
