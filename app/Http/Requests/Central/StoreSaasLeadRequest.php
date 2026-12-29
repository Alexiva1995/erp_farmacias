<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Enums\SaasLeadChannelEnum;
use App\Enums\SaasLeadPriorityEnum;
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
            'priority' => ['nullable', 'string', Rule::in(SaasLeadPriorityEnum::values())],
            'legal_representative' => ['nullable', 'string', 'max:180'],
            'phone_secondary' => ['nullable', 'string', 'max:40'],
            'whatsapp' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'string', 'email', 'max:180'],
            'rif' => ['nullable', 'string', 'max:30'],
            'business_type' => ['nullable', 'string', 'max:40'],
            'category' => ['nullable', 'string', 'max:60'],
            'chain' => ['nullable', 'string', 'max:120'],
            'state_name' => ['nullable', 'string', 'max:80'],
            'city' => ['nullable', 'string', 'max:120'],
            'zone' => ['nullable', 'string', 'max:120'],
            'region' => ['nullable', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:500'],
            'google_maps_url' => ['nullable', 'url', 'max:1000'],
            'next_follow_up_at' => ['nullable', 'date_format:Y-m-d'],
            'demo_scheduled_at' => ['nullable', 'date'],
            'seller_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:20000'],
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
                $validator->errors()->add('owner_name', 'Indica al menos el negocio, el contacto o el teléfono.');
            }
        });
    }
}
