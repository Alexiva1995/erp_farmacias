<?php

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;

class BulkActionsProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        $perms = app(\App\Services\Products\ProductPermissionService::class);
        $user = $this->user();
        $action = (string) $this->input('action');

        if ($action === 'delete') {
            return $perms->hasCapability($user, 'products.delete');
        }

        return $perms->hasCapability($user, 'products.edit');
    }

    public function rules(): array
    {
        return [
            'ids' => 'required|array',
            'ids.*' => 'integer|exists:products,id',
            'action' => 'required|string|in:delete,change-category,change-laboratory,toggle-active',
            'value' => 'nullable|integer'
        ];
    }
}
