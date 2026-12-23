<?php

namespace App\Http\Requests\PendingPayments;

use Illuminate\Foundation\Http\FormRequest;

class UploadReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Permitir imágenes de comprobantes y documentos PDF
            'file' => 'required|file|mimes:jpg,jpeg,png,gif,webp,bmp,pdf|max:5120',
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'El archivo del comprobante es obligatorio.',
            'file.mimes' => 'El comprobante debe ser una imagen (JPG, PNG, GIF, WEBP, BMP) o un PDF.',
            'file.max' => 'El comprobante no debe superar los 5 MB.',
        ];
    }
}
