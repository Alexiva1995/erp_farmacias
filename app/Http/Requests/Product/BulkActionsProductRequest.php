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

    protected function prepareForValidation(): void
    {
        $action = (string) $this->input('action');
        if (in_array($action, ['set-active', 'set-cold-chain', 'set-exclude-promotions', 'set-no-pvp'], true) && $this->has('value')) {
            $bool = filter_var($this->input('value'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($bool !== null) {
                $this->merge(['value' => $bool]);
            }
        }
    }

    public function rules(): array
    {
        $action = (string) $this->input('action');

        $valueRules = ['nullable'];
        if ($action === 'change-category') {
            $valueRules = ['required', 'integer', 'exists:categories,id'];
        } elseif ($action === 'change-laboratory') {
            $valueRules = ['required', 'integer', 'exists:laboratories,id'];
        } elseif ($action === 'change-group') {
            $valueRules = ['nullable', 'integer', 'exists:groups_products,id'];
        } elseif (in_array($action, ['set-active', 'set-cold-chain', 'set-exclude-promotions', 'set-no-pvp'], true)) {
            $valueRules = ['required', 'boolean'];
        }

        return [
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:products,id',
            'action' => 'required|string|in:delete,change-category,change-laboratory,change-group,toggle-active,set-active,set-cold-chain,set-exclude-promotions,set-no-pvp',
            'value' => $valueRules,
        ];
    }
}
