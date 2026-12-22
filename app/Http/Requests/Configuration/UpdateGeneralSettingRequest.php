<?php

namespace App\Http\Requests\Configuration;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateGeneralSettingRequest extends FormRequest
{
    /**
     * Tipos de producto válidos en el sistema.
     *
     * @var array<int, string>
     */
    private const ALLOWED_PRODUCT_TYPES = [
        'redundantes',
        'col',
        'iva',
        'exento',
        'novaventa',
        'eliminados',
        'pvp',
        'ingredients',
        'mixed',
    ];

    /**
     * Campos permitidos para el formulario de productos.
     *
     * @var array<int, string>
     */
    private const ALLOWED_PRODUCT_FORM_FIELDS = [
        'barcode',
        'name',
        'description',
        'active_ingredient',
        'laboratory_id',
        'origin_id',
        'category_id',
        'supplier_id',
        'unit_cost',
        'sale_price',
        'stock',
        'iva',
        'is_colombian_origin',
        'is_novaventa',
        'psychotropic',
        'requires_cold_chain',
        'exclude_from_promotions',
        'no_pvp',
        'presentation',
        'unit_of_measure',
        'photo_url',
    ];
    /**
     * Determinar si el usuario está autorizado para realizar esta solicitud.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Preparar los datos para la validación.
     */
    protected function prepareForValidation(): void
    {
        $jsonFields = [
            'ecommerce_menu',
            'ecommerce_shipping_methods',
            'tpv_payment_methods',
            'enabled_product_types',
            'product_form_fields',
            'enabled_offer_types',
            'enabled_crm_views',
            'enabled_rrhh_views',
            'enabled_supplier_views',
            'enabled_supplier_types',
            'supplier_form_fields',
            'expense_supplier_form_fields',
            'enabled_finance_views',
            'enabled_ia_assistant_views',
            'enabled_telegram_views',
            'enabled_bi_views',
        ];

        $mergeData = [];
        foreach ($jsonFields as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $decoded = json_decode($this->input($field), true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $mergeData[$field] = $decoded;
                }
            }
        }

        if (!empty($mergeData)) {
            $this->merge($mergeData);
        }

        // Garantizar 'name' como campo base si se envía product_form_fields como arreglo
        if ($this->has('product_form_fields') && is_array($this->input('product_form_fields'))) {
            $fields = array_values(array_unique($this->input('product_form_fields'), SORT_REGULAR));
            if (!in_array('name', $fields, true)) {
                array_unshift($fields, 'name');
            }
            $this->merge(['product_form_fields' => $fields]);
        }
    }

    /**
     * Obtener las reglas de validación que se aplican a la solicitud.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'fiscal_mode' => 'nullable|string|in:demo,activa',
            'special_taxpayer_status' => 'nullable|string|in:activa,desactivada',
            'enable_ce' => 'nullable|boolean',
            'all_foreign_sales_spe' => 'nullable|boolean',
            'app_name' => 'nullable|string|max:255',
            'app_rif' => 'nullable|string|max:255',
            'address' => 'nullable|string',
            'fiscal_printer_serial' => 'nullable|string|max:50',
            'fiscal_machine_type' => 'nullable|string|max:50',
            'factory_printer_ip' => 'nullable|string|max:100',
            'factory_printer_port' => 'nullable|integer|min:1|max:65535',
            'app_logo' => 'nullable',
            'app_favicon' => 'nullable',
            'app_signature_stamp' => 'nullable',
            'primary_color' => ['nullable', 'string', 'regex:/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/'],
            'secondary_color' => ['nullable', 'string', 'regex:/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/'],
            'tertiary_color' => ['nullable', 'string', 'regex:/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/'],
            'footer_text' => 'nullable|string|max:500',
            'blind_cash_closure' => 'nullable|boolean',
            'business_type' => 'nullable|string|in:pharmacy,restaurant,sports_rental,minimarket,saas_admin',
            'default_currency' => 'nullable|string|in:COP,USD,BS',
            'ecommerce_menu' => 'nullable',
            'ecommerce_default_category_id' => 'nullable|integer',
            'ecommerce_shipping_methods' => 'nullable',
            'hero_title' => 'nullable|string|max:255',
            'hero_subtitle' => 'nullable|string',
            'hero_tagline' => 'nullable|string|max:255',
            'hero_image' => 'nullable',
            'hero_button_text' => 'nullable|string|max:255',
            'section2_title' => 'nullable|string|max:255',
            'section2_subtitle' => 'nullable|string',
            'section2_tagline' => 'nullable|string|max:255',
            'section2_image' => 'nullable',
            'section2_button_text' => 'nullable|string|max:255',
            'section3_title' => 'nullable|string|max:255',
            'section3_subtitle' => 'nullable|string',
            'section3_tagline' => 'nullable|string|max:255',
            'section3_image' => 'nullable',
            'section3_button_text' => 'nullable|string|max:255',
            'cyclic_inventory_mode' => 'nullable|string|in:simple,double',
            'cyclic_inventory_barcode_required' => 'nullable|boolean',
            'cyclic_inventory_scope' => 'nullable|string|in:all,quota',
            'cyclic_inventory_daily_quota' => 'nullable|integer|min:1|max:10000',
            'enable_lots' => 'nullable|boolean',
            'return_window_days' => 'nullable|integer|min:1|max:365',
            'require_return_approval' => 'nullable|boolean',
            'tpv_mode' => 'nullable|string|in:simple,complete',
            'tpv_sales_flow' => 'nullable|string|in:classic,pre_quotation,hybrid',
            'enable_product_types' => 'nullable|boolean',
            'show_product_photos' => 'nullable|boolean',
            'enabled_product_types' => 'nullable|array',
            'enabled_product_types.*' => ['string', Rule::in(self::ALLOWED_PRODUCT_TYPES)],
            'enable_favorites' => 'nullable|boolean',
            'enable_bulk_toggle_active' => 'nullable|boolean',
            'enable_ecommerce_toggle' => 'nullable|boolean',
            'enable_variations' => 'nullable|boolean',
            'enable_groups' => 'nullable|boolean',
            'enable_merge' => 'nullable|boolean',
            'product_form_fields' => 'nullable|array|min:1',
            'product_form_fields.*' => ['string', Rule::in(self::ALLOWED_PRODUCT_FORM_FIELDS)],
            'enable_stock_control' => 'nullable|boolean',
            'enable_expirations' => 'nullable|boolean',
            'enable_brand_groups' => 'nullable|boolean',
            'enable_donations' => 'nullable|boolean',
            'enable_locations' => 'nullable|boolean',
            'enable_optimization' => 'nullable|boolean',
            'traceability_mode' => 'nullable|string|in:units,consumption',
            'enable_dishes' => 'nullable|boolean',
            'enable_tables' => 'nullable|boolean',
            'enable_kds' => 'nullable|boolean',
            'kds_multi_station' => 'nullable|boolean',
            'kds_courses' => 'nullable|array',
            'enable_live_simulator' => 'nullable|boolean',
            'enable_modifiers' => 'nullable|boolean',
            'enable_split_check' => 'nullable|boolean',
            'enable_tips' => 'nullable|boolean',
            'default_service_fee_pct' => 'nullable|numeric|min:0|max:100',
            'enable_sub_recipes' => 'nullable|boolean',
            'enable_reservations' => 'nullable|boolean',
            'enable_quotations' => 'nullable|boolean',
            'quotation_style' => 'nullable|string|in:pharmacy,restaurant,cosmetic',
            'tpv_style' => 'nullable|string|in:pharmacy,restaurant,sports_rental',
            'enable_flash_checkout' => 'nullable|boolean',
            'enable_zoom' => 'nullable|boolean',
            'enable_cashea' => 'nullable|boolean',
            'cashea_mode' => 'nullable|string|in:manual,api',
            'cashea_environment' => 'nullable|string|in:sandbox,production',
            'cashea_client_id' => 'nullable|string|max:255',
            'cashea_public_key' => 'nullable|string|max:255',
            'cashea_private_key' => 'nullable|string',
            'cashea_installments_count' => 'nullable|integer|min:1|max:12',
            'cashea_installment_days' => 'nullable|integer|min:1|max:90',
            'tpv_payment_methods' => 'nullable|array',
            'tpv_rate_type' => 'nullable|string|in:bcv,eur,binance',
            'enabled_offer_types' => 'nullable|array',
            'enabled_crm_views' => 'nullable|array',
            'enabled_rrhh_views' => 'nullable|array',
            'enabled_supplier_views' => 'nullable|array',
            'enabled_supplier_types' => 'nullable|array',
            'supplier_form_fields' => 'nullable|array',
            'expense_supplier_form_fields' => 'nullable|array',
            'enabled_finance_views' => 'nullable|array',
            'profitability_calculation_type' => 'nullable|string|in:simple,compound',
            'round_usd_up' => 'nullable|boolean',
            'enable_custom_change_currency' => 'nullable|boolean',
            'enable_manual_change_entry' => 'nullable|boolean',
            'tpv_optional_client_contact' => 'nullable|boolean',
            'expense_mode' => 'nullable|string|in:simple,real',
            'expense_auto_approve' => 'nullable|boolean',
            'enabled_ia_assistant_views' => 'nullable|array',
            'enabled_telegram_views' => 'nullable|array',
            'enable_invoices' => 'nullable|boolean',
            'enable_invoice_locations' => 'nullable|boolean',
            'enabled_bi_views' => 'nullable|array',
        ];
    }
}
