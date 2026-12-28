<?php

declare(strict_types=1);

namespace App\Http\Requests\Configuration;

use Illuminate\Foundation\Http\FormRequest;

class PreviewInvoiceDocumentRequest extends FormRequest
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
            'files' => ['required', 'array', 'min:1', 'max:5'],
            'files.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'files.required' => 'Debe seleccionar al menos un archivo PDF o imagen de factura.',
            'files.array' => 'El envío de archivos no tiene un formato válido.',
            'files.min' => 'Debe seleccionar al menos un archivo.',
            'files.max' => 'Puede analizar un máximo de 5 archivos por solicitud.',
            'files.*.required' => 'Uno de los archivos enviados está vacío.',
            'files.*.file' => 'Uno de los archivos subidos no es válido.',
            'files.*.mimes' => 'Cada archivo debe ser PDF, JPG, JPEG, PNG o WEBP.',
            'files.*.max' => 'Cada archivo no debe superar los 10 MB.',
        ];
    }
}
