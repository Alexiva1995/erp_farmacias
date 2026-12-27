<?php

declare(strict_types=1);

namespace App\Http\Requests\Master;

use Illuminate\Foundation\Http\FormRequest;

class BulkDeleteMasterLaboratoriesRequest extends FormRequest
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
            'laboratory_ids' => ['required', 'array', 'min:1', 'max:500'],
            'laboratory_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'protect_generales' => ['nullable', 'boolean'],
        ];
    }
}
