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
            'leads' => ['required', 'array', 'min:1', 'max:6000'],
            'leads.*' => ['required', 'array'],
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
            'leads.max' => 'Se permite importar máximo 6.000 contactos por lote.',
        ];
    }
}
