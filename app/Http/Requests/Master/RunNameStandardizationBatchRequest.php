<?php

declare(strict_types=1);

namespace App\Http\Requests\Master;

use Illuminate\Foundation\Http\FormRequest;

class RunNameStandardizationBatchRequest extends FormRequest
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
            'limit' => ['sometimes', 'integer', 'min:10', 'max:200'],
            'batch_size' => ['sometimes', 'integer', 'min:10', 'max:30'],
            'mode' => ['sometimes', 'string', 'in:ai,deterministic'],
            'continuous' => ['sometimes', 'boolean'],
        ];
    }
}
