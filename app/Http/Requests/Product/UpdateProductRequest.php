<?php

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProductRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return app(\App\Services\Products\ProductPermissionService::class)
            ->hasAnyCapability($this->user(), ['products.edit', 'products.edit_price']);
    }

    /**
     * 
     *
     * 
     */
    protected function prepareForValidation()
    {
        if (!$this->hasFile('photo_url')) {
            $this->request->remove('photo_url');
            $this->offsetUnset('photo_url');
        }

        $canEditPrice = app(\App\Services\Products\ProductPermissionService::class)
            ->hasCapability($this->user(), 'products.edit_price');

        $merges = [];
        foreach (['is_colombian_origin', 'is_novaventa', 'psychotropic', 'is_scarce', 'is_unified_group'] as $boolField) {
            if ($this->has($boolField)) {
                $merges[$boolField] = filter_var($this->input($boolField), FILTER_VALIDATE_BOOLEAN);
            }
        }
        if ($this->has('is_chronic') && $this->input('is_chronic') !== null) {
            $merges['is_chronic'] = filter_var($this->input('is_chronic'), FILTER_VALIDATE_BOOLEAN);
        }
        foreach (['requires_cold_chain', 'exclude_from_promotions', 'allow_fractional_sale'] as $boolField) {
            if ($this->has($boolField) && $this->input($boolField) !== null) {
                $merges[$boolField] = filter_var($this->input($boolField), FILTER_VALIDATE_BOOLEAN);
            }
        }
        if ($this->has('alternate_barcodes')) {
            $rawBarcodes = $this->input('alternate_barcodes');
            if (is_string($rawBarcodes)) {
                $decoded = json_decode($rawBarcodes, true);
                $rawBarcodes = is_array($decoded) ? $decoded : [];
            }
            if (is_array($rawBarcodes)) {
                $merges['alternate_barcodes'] = array_values(array_map(function ($item) {
                    if (!is_array($item)) {
                        return ['barcode' => trim((string) $item), 'label' => null];
                    }
                    $label = isset($item['label']) ? trim((string) $item['label']) : null;
                    return [
                        'barcode' => isset($item['barcode']) ? trim((string) $item['barcode']) : '',
                        'label' => ($label === '' || $label === 'null') ? null : $label,
                    ];
                }, $rawBarcodes));
            }
        }

        if ($canEditPrice) {
            foreach (['iva', 'no_pvp'] as $finBoolField) {
                if ($this->has($finBoolField)) {
                    $merges[$finBoolField] = filter_var($this->input($finBoolField), FILTER_VALIDATE_BOOLEAN);
                }
            }
        } else {
            foreach (['sale_price', 'unit_cost', 'purchase_cost', 'iva', 'no_pvp'] as $financialField) {
                $this->request->remove($financialField);
                $this->offsetUnset($financialField);
            }
        }

        if ($this->has('group_id')) {
            $val = $this->input('group_id');
            $merges['group_id'] = (empty($val) || $val === 'null' || $val === 'undefined') ? null : (int) $val;
        }
        if ($this->has('laboratory_id') && (empty($this->input('laboratory_id')) || $this->input('laboratory_id') === 'null')) {
            $merges['laboratory_id'] = null;
        }
        if ($this->has('category_id') && (empty($this->input('category_id')) || $this->input('category_id') === 'null')) {
            $merges['category_id'] = null;
        }
        if ($this->has('origin_id') && (empty($this->input('origin_id')) || $this->input('origin_id') === 'null')) {
            $merges['origin_id'] = null;
        }
        if ($this->has('supplier_id') && (empty($this->input('supplier_id')) || $this->input('supplier_id') === 'null')) {
            $merges['supplier_id'] = null;
        }
        if ($this->has('unit_of_measure')) {
            $val = $this->input('unit_of_measure');
            $merges['unit_of_measure'] = (empty($val) || $val === 'null' || $val === 'undefined') ? null : trim((string) $val);
        }

        if ($this->has('barcode')) {
            $val = $this->input('barcode');
            $merges['barcode'] = ($val === null || $val === '' || $val === 'null' || $val === 'undefined') ? null : trim((string) $val);
        }

        $this->merge($merges);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules()
    {
        $productId = $this->route('product')->id ?? null;

        return [
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'active_ingredient' => 'nullable|string|max:255',
            'laboratory_id' => 'nullable|integer|exists:laboratories,id',
            'unit_cost' => 'nullable|numeric|min:0',
            'sale_price' => 'nullable|numeric|min:0',
            'origin_id' => 'nullable|integer|exists:origins,id',
            'category_id' => [
                'nullable',
                'integer',
                \App\Models\Category::ensureTypeColumn()
                    ? \Illuminate\Validation\Rule::exists('categories', 'id')->whereIn('type', \App\Enums\CategoryTypeEnum::inventoryValues())
                    : 'exists:categories,id',
            ],
            'barcode' => [
                'nullable',
                'string',
                'max:255',
                function ($attribute, $value, $fail) use ($productId) {
                    if (empty($value)) {
                        return;
                    }

                    // Buscar si otro producto tiene este código de barras
                    $existingProduct = \App\Models\Product::withoutGlobalScope('not_pending')
                        ->withTrashed()
                        ->with('laboratory')
                        ->where('barcode', $value)
                        ->where('id', '!=', $productId)
                        ->first();

                    if ($existingProduct) {
                        // Si el producto existente está eliminado, permitimos la validación para que se fusione automáticamente
                        if ($existingProduct->trashed()) {
                            return;
                        }

                        // Si está activo, informamos ID, nombre y laboratorio
                        $labName = $existingProduct->laboratory?->name ?? 'Sin Laboratorio';
                        $fail("El código de barras '{$value}' ya está asignado al producto ID #{$existingProduct->id} - {$existingProduct->name} (Lab: {$labName}).");
                        return;
                    }

                    if (\Illuminate\Support\Facades\Schema::hasTable('product_barcodes')) {
                        $altConflict = \App\Models\ProductBarcode::where('barcode', $value)
                            ->where('product_id', '!=', $productId)
                            ->first();
                        if ($altConflict) {
                            $fail("El código de barras '{$value}' ya está registrado como código alterno en el producto ID #{$altConflict->product_id}.");
                        }
                    }
                },
            ],
            'psychotropic' => 'sometimes|boolean',
            'iva' => 'sometimes|boolean',
            'is_colombian_origin' => 'sometimes|boolean',
            'is_novaventa' => 'sometimes|boolean',
            'is_scarce' => 'sometimes|boolean',
            'is_unified_group' => 'sometimes|boolean',
            'is_chronic' => ['nullable', 'boolean'],
            'treatment_duration_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'requires_cold_chain' => ['nullable', 'boolean'],
            'exclude_from_promotions' => ['nullable', 'boolean'],
            'min_stock' => ['nullable', 'numeric', 'min:0'],
            'max_stock' => [
                'nullable',
                'numeric',
                'min:0',
                function ($attribute, $value, $fail) use ($productId) {
                    $min = $this->has('min_stock')
                        ? $this->input('min_stock')
                        : \App\Models\Product::withoutGlobalScope('not_pending')->where('id', $productId)->value('min_stock');
                    if ($value !== null && $value !== '' && $min !== null && $min !== '' && (float) $value < (float) $min) {
                        $fail('El stock máximo debe ser mayor o igual al stock mínimo.');
                    }
                },
            ],
            'reorder_point' => ['nullable', 'numeric', 'min:0'],
            'allow_fractional_sale' => ['nullable', 'boolean'],
            'fraction_unit_name' => ['nullable', 'string', 'max:50', 'required_if:allow_fractional_sale,1,true'],
            'fractions_per_box' => ['nullable', 'integer', 'min:2', 'max:1000', 'required_if:allow_fractional_sale,1,true'],
            'fraction_sale_price' => ['nullable', 'numeric', 'min:0'],
            'alternate_barcodes' => ['nullable', 'array', 'max:15'],
            'alternate_barcodes.*.barcode' => [
                'required',
                'string',
                'max:100',
                'distinct',
                function ($attribute, $value, $fail) use ($productId) {
                    $code = trim((string) $value);
                    if ($code === '') {
                        return;
                    }
                    $mainBarcode = $this->has('barcode')
                        ? trim((string) ($this->input('barcode') ?? ''))
                        : trim((string) (\App\Models\Product::withoutGlobalScope('not_pending')->where('id', $productId)->value('barcode') ?? ''));
                    if ($mainBarcode !== '' && $code === $mainBarcode) {
                        $fail("El código alterno '{$code}' no puede ser igual al código de barras principal.");
                        return;
                    }
                    $existingMain = \App\Models\Product::withoutGlobalScope('not_pending')
                        ->where('barcode', $code)
                        ->where('id', '!=', $productId)
                        ->first();
                    if ($existingMain) {
                        $fail("El código alterno '{$code}' ya pertenece al producto ID #{$existingMain->id}.");
                        return;
                    }
                    if (\Illuminate\Support\Facades\Schema::hasTable('product_barcodes')) {
                        $existingAlt = \App\Models\ProductBarcode::where('barcode', $code)
                            ->where('product_id', '!=', $productId)
                            ->first();
                        if ($existingAlt) {
                            $fail("El código alterno '{$code}' ya está registrado en el producto ID #{$existingAlt->product_id}.");
                        }
                    }
                },
            ],
            'alternate_barcodes.*.label' => ['nullable', 'string', 'max:80'],
            'no_pvp' => 'sometimes|boolean',
            'group_id' => 'nullable|integer|exists:groups_products,id',
            'photo_url' => [
                'sometimes',
                'nullable',
                'image',
                'max:2048',
            ],
            'presentation' => 'nullable|numeric|min:0',
            'purchase_unit_name' => 'nullable|string|max:50',
            'pack_unit_name' => 'nullable|string|max:50',
            'units_per_inner_pack' => 'nullable|numeric|min:0.0001',
            'purchase_cost' => 'nullable|numeric|min:0',
            'unit_of_measure' => 'nullable|string|max:50',
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'supplier_ids' => 'sometimes|array',
            'supplier_ids.*' => 'integer|exists:suppliers,id',
            'variants' => 'nullable',
            'variant_photos' => 'nullable|array',
            'variant_photos.*' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg,webp|max:2048',
        ];
    }

    /**
     * Handle a failed validation attempt.
     */
    protected function failedValidation(\Illuminate\Contracts\Validation\Validator $validator): void
    {
        throw new \Illuminate\Http\Exceptions\HttpResponseException(
            response()->json([
                'message' => 'Error de validación',
                'errors' => $validator->errors()
            ], 422)
        );
    }
}
