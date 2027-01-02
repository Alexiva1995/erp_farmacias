<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Enums\SaasLeadStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateGrowthProspectRequest extends FormRequest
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
        $centralConn = config('tenancy.database.central_connection', 'mysql');

        return [
            'pharmacy_name' => ['sometimes', 'required', 'string', 'max:200'],
            'vertical' => ['nullable', 'string', 'max:40'],
            'city' => ['nullable', 'string', 'max:120'],
            'zone' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'google_maps_url' => ['nullable', 'url', 'max:1000'],
            'owner_name' => ['nullable', 'string', 'max:150'],
            'whatsapp' => ['nullable', 'string', 'max:60'],
            'source' => ['nullable', Rule::in(['meta_ads', 'field_rep', 'organic', 'referral'])],
            'seller_id' => ['nullable', 'integer', Rule::exists("{$centralConn}.saas_sellers", 'id')->whereNull('deleted_at')],
            'status' => ['sometimes', Rule::in(SaasLeadStatusEnum::values())],
            'demo_scheduled_at' => ['nullable', 'date'],
            'demo_done_at' => ['nullable', 'date'],
            'trial_started_at' => ['nullable', 'date'],
            'first_paid_at' => ['nullable', 'date'],
            'converted_tenant_id' => ['nullable', 'string', 'max:100'],
            'lost_reason' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:3000'],
        ];
    }
}
