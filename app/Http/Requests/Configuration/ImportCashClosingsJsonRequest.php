<?php

declare(strict_types=1);

namespace App\Http\Requests\Configuration;

use Illuminate\Foundation\Http\FormRequest;

class ImportCashClosingsJsonRequest extends FormRequest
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
            'file' => ['required', 'file', 'extensions:json', 'max:20480'],
            'seller_id' => ['nullable', 'integer', 'exists:users,id'],
            'dry_run' => ['sometimes', 'boolean'],
            'skip_duplicates' => ['sometimes', 'boolean'],
            'consolidate_daily' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'Debe seleccionar un archivo JSON de cierres de caja.',
            'file.file' => 'El archivo subido no es válido.',
            'file.extensions' => 'El archivo debe tener extensión .json.',
            'file.max' => 'El archivo JSON no debe superar los 20 MB.',
            'seller_id.integer' => 'El vendedor seleccionado no es válido.',
            'seller_id.exists' => 'El vendedor seleccionado no existe en el sistema.',
        ];
    }
}
