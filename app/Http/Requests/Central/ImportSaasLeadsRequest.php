<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Enums\SaasLeadChannelEnum;
use App\Enums\SaasLeadStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportSaasLeadsRequest extends FormRequest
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
            'leads' => ['required', 'array', 'min:1', 'max:2000'],
            'leads.*' => ['required', 'array'],
            'leads.*.pharmacy_name' => ['nullable', 'string', 'max:180'],
            'leads.*.farmacia' => ['nullable', 'string', 'max:180'],
            'leads.*.owner_name' => ['nullable', 'string', 'max:180'],
            'leads.*.dueno' => ['nullable', 'string', 'max:180'],
            'leads.*.dueño' => ['nullable', 'string', 'max:180'],
            'leads.*.phone' => ['nullable', 'string', 'max:40'],
            'leads.*.telefono' => ['nullable', 'string', 'max:40'],
            'leads.*.teléfono' => ['nullable', 'string', 'max:40'],
            'leads.*.channel' => ['nullable', 'string', 'max:40'],
            'leads.*.canal' => ['nullable', 'string', 'max:40'],
            'leads.*.status' => ['nullable', 'string', 'max:40'],
            'leads.*.estado' => ['nullable', 'string', 'max:40'],
            'leads.*.next_follow_up_at' => ['nullable', 'string', 'max:30'],
            'leads.*.proximo_seguimiento' => ['nullable', 'string', 'max:30'],
            'leads.*.notes' => ['nullable', 'string', 'max:2000'],
            'leads.*.notas' => ['nullable', 'string', 'max:2000'],
            'default_channel' => ['nullable', 'string', Rule::in(SaasLeadChannelEnum::values())],
            'default_status' => ['nullable', 'string', Rule::in(SaasLeadStatusEnum::values())],
            'update_existing' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'leads.required' => 'Debes proporcionar un arreglo JSON con al menos un contacto.',
            'leads.array' => 'El JSON debe ser una lista válida de contactos.',
            'leads.min' => 'El JSON no contiene contactos para importar.',
            'leads.max' => 'Se permite importar máximo 2.000 contactos por lote.',
        ];
    }
}
