<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Enums\SaasVisitRouteStatusEnum;
use App\Enums\SaasVisitRouteStopStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSaasVisitRouteRequest extends FormRequest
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
            'name' => ['sometimes', 'required', 'string', 'max:180'],
            'planned_date' => ['sometimes', 'required', 'date'],
            'seller_id' => ['nullable', 'integer', Rule::exists("{$centralConn}.saas_sellers", 'id')->whereNull('deleted_at')],
            'city' => ['nullable', 'string', 'max:160'],
            'status' => ['nullable', Rule::in(SaasVisitRouteStatusEnum::values())],
            'origin_address' => ['nullable', 'string', 'max:255'],
            'origin_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'origin_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'notes' => ['nullable', 'string', 'max:3000'],
            'stops' => ['sometimes', 'array', 'max:50'],
            'stops.*.id' => ['nullable', 'integer'],
            'stops.*.lead_id' => ['nullable', 'integer', Rule::exists("{$centralConn}.saas_leads", 'id')->whereNull('deleted_at')],
            'stops.*.google_place_id' => ['nullable', 'string', 'max:191'],
            'stops.*.place_name' => ['required_with:stops', 'string', 'max:200'],
            'stops.*.address' => ['nullable', 'string', 'max:255'],
            'stops.*.phone' => ['nullable', 'string', 'max:80'],
            'stops.*.latitude' => ['required_with:stops', 'numeric', 'between:-90,90'],
            'stops.*.longitude' => ['required_with:stops', 'numeric', 'between:-180,180'],
            'stops.*.stop_order' => ['nullable', 'integer', 'min:1'],
            'stops.*.status' => ['nullable', Rule::in(SaasVisitRouteStopStatusEnum::values())],
            'stops.*.notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
