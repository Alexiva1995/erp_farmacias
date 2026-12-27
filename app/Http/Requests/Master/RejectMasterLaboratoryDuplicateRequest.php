<?php

declare(strict_types=1);

namespace App\Http\Requests\Master;

use Illuminate\Foundation\Http\FormRequest;

class RejectMasterLaboratoryDuplicateRequest extends FormRequest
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
            'laboratory_a_id' => ['required', 'integer', 'min:1'],
            'laboratory_b_ids' => ['required', 'array', 'min:1'],
            'laboratory_b_ids.*' => ['required', 'integer', 'min:1', 'different:laboratory_a_id'],
            'source' => ['nullable', 'string', 'in:fuzzy,ai,exact'],
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }
}
