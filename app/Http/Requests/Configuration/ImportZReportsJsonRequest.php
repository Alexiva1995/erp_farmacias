<?php

declare(strict_types=1);

namespace App\Http\Requests\Configuration;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Form Request para validar la previsualización e importación de Reportes Z y Libros de Ventas en JSON.
 */
class ImportZReportsJsonRequest extends FormRequest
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
            'dry_run' => ['sometimes', 'boolean'],
            'duplicate_strategy' => ['sometimes', 'string', 'in:skip,update'],
            'sync_sales_books' => ['sometimes', 'boolean'],
            'close_sales_books' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'Debe seleccionar un archivo JSON de Reportes Z.',
            'file.file' => 'El archivo subido no es válido.',
            'file.extensions' => 'El archivo debe tener extensión .json.',
            'file.max' => 'El archivo JSON no debe superar los 20 MB.',
            'duplicate_strategy.in' => 'La estrategia ante duplicados debe ser "skip" o "update".',
        ];
    }
}
