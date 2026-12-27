<?php

declare(strict_types=1);

namespace App\Http\Requests\Master;

use Illuminate\Foundation\Http\FormRequest;

class ApproveMasterChangeRequest extends FormRequest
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
            'review_notes' => ['nullable', 'string', 'max:1000'],
            'new_laboratory_name' => ['nullable', 'string', 'max:255'],
            'new_group_name' => ['nullable', 'string', 'max:255'],
            'edited_changes' => ['nullable', 'array'],
            'edited_changes.name' => ['nullable', 'string', 'max:255'],
            'edited_changes.barcode' => ['nullable', 'string', 'max:100'],
            'edited_changes.active_ingredient' => ['nullable', 'string', 'max:255'],
            'edited_changes.laboratory_id' => ['nullable', 'integer'],
            'edited_changes.group_id' => ['nullable', 'integer'],
            'edited_changes.category_id' => ['nullable', 'integer'],
            'edited_changes.origin_id' => ['nullable', 'integer'],
            'edited_changes.presentation' => ['nullable', 'string', 'max:255'],
            'edited_changes.unit_of_measure' => ['nullable', 'string', 'max:100'],
            'edited_changes.photo_url' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
