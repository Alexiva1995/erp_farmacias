<?php

declare(strict_types=1);

namespace App\Http\Requests\Configuration;

use Illuminate\Foundation\Http\FormRequest;

class PreviewInvoicesJsonRequest extends FormRequest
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
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'Debe seleccionar un archivo JSON de facturas.',
            'file.file' => 'El archivo subido no es válido.',
            'file.extensions' => 'El archivo debe tener extensión .json.',
            'file.max' => 'El archivo JSON no debe superar los 20 MB.',
        ];
    }
}
