<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use Illuminate\Foundation\Http\FormRequest;

class ReplicateDemoTenantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'source_tenant' => ['nullable', 'string', 'max:100'],
            'sync_catalog' => ['nullable', 'boolean'],
        ];
    }
}
