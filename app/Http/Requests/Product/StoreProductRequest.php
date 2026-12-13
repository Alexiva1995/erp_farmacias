<?php

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return app(\App\Services\Products\ProductPermissionService::class)
            ->hasCapability($this->user(), 'products.create');
    }

    /**
     * Prepare data before validation
     */
    protected function prepareForValidation(): void
    {
        if (!$this->hasFile('photo_url')) {
            $this->request->remove('photo_url');
            $this->offsetUnset('photo_url');
        }

        $canEditPrice = app(\App\Services\Products\ProductPermissionService::class)
            ->hasCapability($this->user(), 'products.edit_price');

        $merges = [
            'is_colombian_origin' => filter_var($this->input('is_colombian_origin'), FILTER_VALIDATE_BOOLEAN),
            'is_novaventa' => filter_var($this->input('is_novaventa'), FILTER_VALIDATE_BOOLEAN),
            'psychotropic' => filter_var($this->input('psychotropic'), FILTER_VALIDATE_BOOLEAN),
            'is_scarce' => filter_var($this->input('is_scarce'), FILTER_VALIDATE_BOOLEAN),
            'is_unified_group' => filter_var($this->input('is_unified_group'), FILTER_VALIDATE_BOOLEAN),
        ];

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
        if ($this->has('initial_lot_number')) {
            $val = $this->input('initial_lot_number');
            $merges['initial_lot_number'] = ($val === null || $val === '' || $val === 'null' || $val === 'undefined') ? null : trim((string) $val);
        }
        if ($this->has('initial_expiration_date')) {
            $val = $this->input('initial_expiration_date');
            $merges['initial_expiration_date'] = ($val === null || $val === '' || $val === 'null' || $val === 'undefined') ? null : trim((string) $val);
        }

        if ($canEditPrice) {
            // Normalizar iva a booleano (false por defecto) para alinear campos habilitados en presets
            $merges['iva'] = filter_var($this->input('iva'), FILTER_VALIDATE_BOOLEAN);
            if ($this->has('no_pvp')) {
                $merges['no_pvp'] = filter_var($this->input('no_pvp'), FILTER_VALIDATE_BOOLEAN);
            }
        } else {
            // Sin permiso edit_price: descartar campos financieros para usar defaults de BD/sistema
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

        // Si se envía stock en vez de initial_stock (o viceversa), asegurar mapeo consistente
        if ($this->has('stock') && !$this->has('initial_stock')) {
            $val = $this->input('stock');
            $merges['initial_stock'] = ($val !== null && $val !== '' && is_numeric($val)) ? (float) $val : null;
        } elseif ($this->has('initial_stock')) {
            $val = $this->input('initial_stock');
            $merges['initial_stock'] = ($val !== null && $val !== '' && is_numeric($val)) ? (float) $val : null;
        }

        $this->merge($merges);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $productId    = $this->route('product') ? $this->route('product')->id : null;
        $setting    = \App\Models\GeneralSetting::first();
        $isPharmacy = ($setting?->business_type ?? 'pharmacy') === 'pharmacy';

        // Campos habilitados según configuración; si no hay configuración, habilitamos todos
        $enabledFields = $setting?->product_form_fields ?? null;
        $fieldEnabled  = fn(string $key): bool => $enabledFields === null || in_array($key, $enabledFields, true);

        $canEditPrice = app(\App\Services\Products\ProductPermissionService::class)
            ->hasCapability($this->user(), 'products.edit_price');

        return [
            // Nombre: siempre requerido si está habilitado
            'name' => $fieldEnabled('name') ? ['required', 'string', 'max:255'] : ['nullable', 'string', 'max:255'],

            'description' => ['nullable', 'string'],

            // Principio Activo: solo required en farmacia y si está habilitado en config
            'active_ingredient' => (!$isPharmacy || !$fieldEnabled('active_ingredient'))
                ? ['nullable', 'string', 'max:255']
                : ['required', 'string', 'max:255'],

            // Laboratorio: required si está habilitado
            'laboratory_id' => $fieldEnabled('laboratory_id')
                ? ['required', 'exists:laboratories,id']
                : ['nullable', 'exists:laboratories,id'],

            // Categoría: required si está habilitado
            'category_id' => $fieldEnabled('category_id')
                ? ['required', \App\Models\Category::ensureTypeColumn() ? \Illuminate\Validation\Rule::exists('categories', 'id')->whereIn('type', \App\Enums\CategoryTypeEnum::inventoryValues()) : 'exists:categories,id']
                : ['nullable', \App\Models\Category::ensureTypeColumn() ? \Illuminate\Validation\Rule::exists('categories', 'id')->whereIn('type', \App\Enums\CategoryTypeEnum::inventoryValues()) : 'exists:categories,id'],

            // Origen: solo required en farmacia y si está habilitado en config
            'origin_id' => (!$isPharmacy || !$fieldEnabled('origin_id'))
                ? ['nullable', 'exists:origins,id']
                : ['required', 'exists:origins,id'],

            'unit_cost'     => ['nullable', 'numeric', 'min:0'],
            'sale_price'    => ['nullable', 'numeric', 'min:0'],
            'initial_stock' => ['nullable', 'numeric', 'min:0'],
            'stock'         => ['nullable', 'numeric', 'min:0'],

            'barcode' => [
                'nullable',
                'string',
                'max:255',
                function ($attribute, $value, $fail) use ($productId) {
                    if (empty($value)) {
                        return;
                    }

                    $existingProduct = \App\Models\Product::withoutGlobalScope('not_pending')
                        ->withTrashed()
                        ->with('laboratory')
                        ->where('barcode', $value)
                        ->when($productId, fn($q) => $q->where('id', '!=', $productId))
                        ->first();

                    if ($existingProduct) {
                        if ($existingProduct->trashed()) {
                            return;
                        }

                        $labName = $existingProduct->laboratory?->name ?? 'Sin Laboratorio';
                        $fail("El código de barras '{$value}' ya está asignado al producto ID #{$existingProduct->id} - {$existingProduct->name} (Lab: {$labName}).");
                        return;
                    }

                    if (\Illuminate\Support\Facades\Schema::hasTable('product_barcodes')) {
                        $altConflict = \App\Models\ProductBarcode::where('barcode', $value)
                            ->when($productId, fn ($q) => $q->where('product_id', '!=', $productId))
                            ->first();
                        if ($altConflict) {
                            $fail("El código de barras '{$value}' ya está registrado como código alterno en el producto ID #{$altConflict->product_id}.");
                        }
                    }
                },
            ],

            // Booleanos: required solo si el campo está habilitado en config y el rol puede editar precios
            'iva'              => ($canEditPrice && $fieldEnabled('iva')) ? ['required', 'boolean'] : ['sometimes', 'boolean'],
            'psychotropic'     => $fieldEnabled('psychotropic')     ? ['required', 'boolean'] : ['sometimes', 'boolean'],
            'is_colombian_origin' => $fieldEnabled('is_colombian_origin') ? ['required', 'boolean'] : ['sometimes', 'boolean'],
            'is_novaventa'     => ['sometimes', 'boolean'],
            'no_pvp'           => ['sometimes', 'boolean'],

            'photo_url'        => ['sometimes', 'nullable', 'image', 'mimes:jpeg,png,jpg,gif,svg,webp', 'max:2048'],
            'group_id'         => 'nullable|integer|exists:groups_products,id',
            'is_scarce'        => ['sometimes', 'boolean'],
            'is_unified_group' => ['sometimes', 'boolean'],
            'is_chronic'       => ['nullable', 'boolean'],
            'treatment_duration_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'requires_cold_chain'     => ['nullable', 'boolean'],
            'exclude_from_promotions' => ['nullable', 'boolean'],
            'initial_lot_number'      => ['nullable', 'string', 'max:100'],
            'initial_expiration_date' => ['nullable', 'date'],
            'min_stock'               => ['nullable', 'numeric', 'min:0'],
            'max_stock'               => [
                'nullable',
                'numeric',
                'min:0',
                function ($attribute, $value, $fail) {
                    $min = $this->input('min_stock');
                    if ($value !== null && $value !== '' && $min !== null && $min !== '' && (float) $value < (float) $min) {
                        $fail('El stock máximo debe ser mayor o igual al stock mínimo.');
                    }
                },
            ],
            'reorder_point'           => ['nullable', 'numeric', 'min:0'],
            'allow_fractional_sale'   => ['nullable', 'boolean'],
            'fraction_unit_name'      => ['nullable', 'string', 'max:50', 'required_if:allow_fractional_sale,1,true'],
            'fractions_per_box'       => ['nullable', 'integer', 'min:2', 'max:1000', 'required_if:allow_fractional_sale,1,true'],
            'fraction_sale_price'     => ['nullable', 'numeric', 'min:0'],
            'alternate_barcodes'      => ['nullable', 'array', 'max:15'],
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
                    $mainBarcode = trim((string) ($this->input('barcode') ?? ''));
                    if ($mainBarcode !== '' && $code === $mainBarcode) {
                        $fail("El código alterno '{$code}' no puede ser igual al código de barras principal.");
                        return;
                    }
                    $existingMain = \App\Models\Product::withoutGlobalScope('not_pending')
                        ->where('barcode', $code)
                        ->when($productId, fn ($q) => $q->where('id', '!=', $productId))
                        ->first();
                    if ($existingMain) {
                        $fail("El código alterno '{$code}' ya pertenece al producto ID #{$existingMain->id}.");
                        return;
                    }
                    if (\Illuminate\Support\Facades\Schema::hasTable('product_barcodes')) {
                        $existingAlt = \App\Models\ProductBarcode::where('barcode', $code)
                            ->when($productId, fn ($q) => $q->where('product_id', '!=', $productId))
                            ->first();
                        if ($existingAlt) {
                            $fail("El código alterno '{$code}' ya está registrado en el producto ID #{$existingAlt->product_id}.");
                        }
                    }
                },
            ],
            'alternate_barcodes.*.label' => ['nullable', 'string', 'max:80'],
            'presentation'     => ['nullable', 'numeric', 'min:0'],
            'purchase_unit_name' => ['nullable', 'string', 'max:50'],
            'pack_unit_name'     => ['nullable', 'string', 'max:50'],
            'units_per_inner_pack' => ['nullable', 'numeric', 'min:0.0001'],
            'purchase_cost'      => ['nullable', 'numeric', 'min:0'],
            'unit_of_measure'  => ['nullable', 'string', 'max:50'],
            'supplier_id'      => ['nullable', 'integer', 'exists:suppliers,id'],
            'supplier_ids'     => ['sometimes', 'array'],
            'supplier_ids.*'   => ['integer', 'exists:suppliers,id'],
            'master_id'        => ['nullable', 'integer'],
            'variants'         => ['nullable'],
            'variant_photos'   => ['nullable', 'array'],
            'variant_photos.*' => ['nullable', 'image', 'mimes:jpeg,png,jpg,gif,svg,webp', 'max:2048'],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array
     */
    public function messages(): array
    {
        $canEditPrice = app(\App\Services\Products\ProductPermissionService::class)
            ->hasCapability($this->user(), 'products.edit_price');

        return [
            'name.required' => 'El nombre del producto es obligatorio.',
            'name.string' => 'El nombre del producto debe ser texto.',
            'name.max' => 'El nombre no puede exceder los 255 caracteres.',

            'active_ingredient.required' => 'El principio activo es obligatorio.',
            'active_ingredient.string' => 'El principio activo debe ser texto.',
            'active_ingredient.max' => 'El principio activo no puede exceder los 255 caracteres.',

            'laboratory_id.required' => 'Debe seleccionar un laboratorio.',
            'laboratory_id.exists' => 'El laboratorio seleccionado no es válido.',

            'category_id.required' => 'Debe seleccionar una categoría.',
            'category_id.exists' => 'La categoría seleccionada no es válida.',

            'origin_id.required' => 'Debe seleccionar un origen.',
            'origin_id.exists' => 'El origen seleccionado no es válido.',

            'unit_cost.numeric' => 'El costo de compra debe ser un número.',
            'unit_cost.min' => 'El costo de compra no puede ser negativo.',

            'sale_price.numeric' => 'El precio de venta debe ser un número.',
            'sale_price.min' => 'El precio de venta no puede ser negativo.',

            'barcode.string' => 'El código de barras debe ser texto.',
            'barcode.max' => 'El código de barras no puede exceder los 255 caracteres.',
            'barcode.unique' => 'Este código de barras ya está asignado a otro producto.',

            'iva.required' => 'Debe indicar si el producto aplica IVA.',
            'iva.boolean' => 'El valor para IVA no es válido.',
            'psychotropic.required' => 'Debe indicar si el producto es psicotrópico.',
            'psychotropic.boolean' => 'El valor para Psicotrópico no es válido.',
            'is_colombian_origin.required' => 'Debe indicar si el producto es de Plan Colombia.',
            'is_colombian_origin.boolean' => 'El valor para P.Colombia no es válido.',

            'photo_url.required' => 'La imagen del producto es obligatoria.',
            'photo_url.image' => 'El archivo debe ser una imagen válida.',
            'photo_url.mimes' => 'La imagen debe ser de tipo: jpeg, png, jpg, gif, svg o webp.',
            'photo_url.max' => 'La imagen no debe pesar más de 2MB.',

            'related_product_ids.array' => 'Los productos relacionados deben ser una lista.',
            'related_product_ids.*.exists' => 'Uno de los productos alternativos seleccionados no es válido.',
        ];
    }
}
