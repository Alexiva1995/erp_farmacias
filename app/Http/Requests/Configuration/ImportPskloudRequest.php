<?php

declare(strict_types=1);

namespace App\Http\Requests\Configuration;

use Illuminate\Foundation\Http\FormRequest;

class ImportPskloudRequest extends FormRequest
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
            'package' => ['required', 'file', 'mimes:zip', 'max:102400'],
            'dry_run' => ['sometimes', 'boolean'],
            'sync_master' => ['sometimes', 'boolean'],
            'skip_orders' => ['sometimes', 'boolean'],
            'skip_order_details' => ['sometimes', 'boolean'],
            'chunk' => ['sometimes', 'integer', 'min:100', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'package.required' => 'Debe seleccionar el paquete ZIP de PSKloud.',
            'package.file' => 'El archivo subido no es válido.',
            'package.mimes' => 'El paquete debe ser un archivo comprimido .zip.',
            'package.max' => 'El archivo ZIP no debe superar los 100 MB.',
        ];
    }
}
