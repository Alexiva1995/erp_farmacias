<?php

namespace App\Http\Resources\Configuration;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GeneralSettingResource extends JsonResource
{
    /**
     * Transformar el recurso en un array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $defaultPaymentMethods = [
            'COP' => [
                'enabled' => true,
                'methods' => [
                    ['label' => 'Efectivo', 'value' => 'cash', 'enabled' => true, 'description' => 'Pago directo en pesos COP en caja.'],
                    ['label' => 'Transferencia', 'value' => 'bank_transfer', 'enabled' => true, 'description' => 'Bancolombia Cuenta Ahorros: 123-456789-01.'],
                    ['label' => 'Tarjeta Débito/Crédito', 'value' => 'card', 'enabled' => true, 'description' => 'Punto de venta físico en tienda.'],
                ]
            ],
            'USD' => [
                'enabled' => true,
                'methods' => [
                    ['label' => 'Efectivo', 'value' => 'cash', 'enabled' => true, 'description' => 'Pago en dólares en efectivo (billetes en buen estado).'],
                    ['label' => 'Binance Pay', 'value' => 'binance', 'enabled' => true, 'description' => 'Pay ID: 987654321.'],
                    ['label' => 'PayPal', 'value' => 'paypal', 'enabled' => true, 'description' => 'Correo: pagos@tova.com (sumar comisión del 5%).'],
                    ['label' => 'Zelle', 'value' => 'zelle', 'enabled' => true, 'description' => 'Correo: zelle@tova.com - Titular: Tova Group.'],
                    ['label' => 'Transferencia', 'value' => 'bank_transfer', 'enabled' => true, 'description' => 'Bank of America Ruta: 026009593 - Cuenta: 987654321.'],
                    ['label' => 'Venta a Crédito', 'value' => 'credit', 'enabled' => true, 'description' => 'Límite de crédito sujeto a aprobación previa.'],
                ]
            ],
            'BS' => [
                'enabled' => true,
                'methods' => [
                    ['label' => 'Efectivo Bs', 'value' => 'cash_bs', 'enabled' => true, 'description' => 'Efectivo en Bolívares en caja.'],
                    ['label' => 'Pago Móvil', 'value' => 'mobile_payment', 'enabled' => true, 'description' => 'Banco: 0102 - Teléfono: 0414-1234567 - RIF: J-12345678-0.'],
                    ['label' => 'Tarjeta de Débito', 'value' => 'debit_card', 'enabled' => true, 'description' => 'Punto de venta débito nacional.'],
                    ['label' => 'Tarjeta de Crédito', 'value' => 'credit_card', 'enabled' => true, 'description' => 'Punto de venta crédito nacional.'],
                    ['label' => 'Transferencia Bs', 'value' => 'bank_transfer_bs', 'enabled' => true, 'description' => 'Banco de Venezuela Cuenta Corriente: 0102-XXXX-XX-XXXXXXXXXX.'],
                    ['label' => 'BIOPAGO', 'value' => 'biopago', 'enabled' => true, 'description' => 'Pago biométrico BiopagoBDV en Bolívares.'],
                    ['label' => 'Venta a Crédito', 'value' => 'credit', 'enabled' => true, 'description' => 'Venta a crédito en Bolívares.'],
                ]
            ]
        ];

        $defaultShippingMethods = [
            'local' => [
                'pickup' => [
                    'id' => 'pickup',
                    'title' => 'Recogida en Tienda',
                    'enabled' => true,
                    'cost' => 0.00,
                    'estimated_time' => 'Inmediato / Horario comercial',
                    'description' => 'Retira tu pedido directamente en nuestra sucursal principal sin costo adicional.'
                ],
                'delivery' => [
                    'id' => 'delivery',
                    'title' => 'Envío a Domicilio / Delivery Local',
                    'enabled' => true,
                    'cost' => 2.00,
                    'estimated_time' => '1 a 3 horas',
                    'description' => 'Servicio de entrega local motorizado directo a tu ubicación.'
                ],
                'cod' => [
                    'id' => 'cod',
                    'title' => 'Pago Contra Entrega (Delivery + Cobro al Recibir)',
                    'enabled' => true,
                    'cost' => 3.00,
                    'estimated_time' => 'Mismo día / Coordinar entrega',
                    'description' => 'Paga en efectivo, pago móvil o punto de venta al recibir tus productos en la comodidad de tu hogar.'
                ]
            ],
            'national' => [
                'mrw' => [
                    'id' => 'mrw',
                    'title' => 'MRW (Nacional)',
                    'enabled' => true,
                    'cost' => 0.00,
                    'is_cod' => true, // Cobro en destino
                    'estimated_time' => '24 a 48 horas hábiles',
                    'description' => 'Envío nacional a través de agencia MRW con cobro en destino.'
                ],
                'tealca' => [
                    'id' => 'tealca',
                    'title' => 'Tealca (Nacional)',
                    'enabled' => true,
                    'cost' => 0.00,
                    'is_cod' => true,
                    'estimated_time' => '24 a 48 horas hábiles',
                    'description' => 'Envío nacional a través de agencia Tealca con cobro en destino.'
                ],
                'zoom' => [
                    'id' => 'zoom',
                    'title' => 'ZOOM (Nacional)',
                    'enabled' => true,
                    'cost' => 0.00,
                    'is_cod' => true,
                    'estimated_time' => '24 a 48 horas hábiles',
                    'description' => 'Envío nacional asegurado a través de encomiendas ZOOM.'
                ]
            ]
        ];

        $paymentMethods = $this->tpv_payment_methods;
        if (is_string($paymentMethods)) {
            $paymentMethods = json_decode($paymentMethods, true);
        }
        if (empty($paymentMethods)) {
            $paymentMethods = $defaultPaymentMethods;
        } elseif (isset($paymentMethods['BS']['methods']) && is_array($paymentMethods['BS']['methods'])) {
            $hasBsBiopago = collect($paymentMethods['BS']['methods'])->contains(function ($m) {
                return ($m['value'] ?? '') === 'biopago';
            });
            if (!$hasBsBiopago) {
                $paymentMethods['BS']['methods'][] = [
                    'label' => 'BIOPAGO',
                    'value' => 'biopago',
                    'enabled' => true,
                    'description' => 'Pago biométrico BiopagoBDV en Bolívares.',
                ];
            }

            $hasBsCredit = collect($paymentMethods['BS']['methods'])->contains(function ($m) {
                return ($m['value'] ?? '') === 'credit';
            });
            if (!$hasBsCredit) {
                $paymentMethods['BS']['methods'][] = [
                    'label' => 'Venta a Crédito',
                    'value' => 'credit',
                    'enabled' => true,
                    'description' => 'Venta a crédito en Bolívares.',
                ];
            }
        }

        // Inyectar método Cashea en BS y USD si no está presente en la estructura guardada
        foreach (['BS', 'USD'] as $currKey) {
            if (isset($paymentMethods[$currKey]['methods']) && is_array($paymentMethods[$currKey]['methods'])) {
                $hasCashea = collect($paymentMethods[$currKey]['methods'])->contains(function ($m) {
                    return ($m['value'] ?? '') === 'cashea';
                });
                if (!$hasCashea) {
                    $paymentMethods[$currKey]['methods'][] = [
                        'label' => 'Cashea (BNPL)',
                        'value' => 'cashea',
                        'enabled' => (bool) ($this->enable_cashea ?? false),
                        'description' => 'Pago financiado en cuotas con Cashea.',
                    ];
                }
            }
        }

        $shippingMethods = $this->ecommerce_shipping_methods;
        if (is_string($shippingMethods)) {
            $shippingMethods = json_decode($shippingMethods, true);
        }
        if (empty($shippingMethods)) {
            $shippingMethods = $defaultShippingMethods;
        } else {
            // Asegurar que contenga las claves esperadas fusionando con defaults
            $shippingMethods = array_replace_recursive($defaultShippingMethods, $shippingMethods);
        }

        $data = [
            'id' => $this->id,
            'fiscal_mode' => $this->fiscal_mode,
            'special_taxpayer_status' => $this->special_taxpayer_status,
            'enable_ce' => (bool) ($this->enable_ce ?? false),
            'all_foreign_sales_spe' => (bool) $this->all_foreign_sales_spe,
            'app_name' => $this->app_name ?? 'Tova - Cerebro Operativo',
            'app_rif' => $this->app_rif,
            'address' => $this->address,
            'fiscal_printer_serial' => $this->fiscal_printer_serial,
            'fiscal_machine_type' => $this->fiscal_machine_type ?? 'pnp',
            'factory_printer_ip' => $this->factory_printer_ip ?? '127.0.0.1',
            'factory_printer_port' => (int) ($this->factory_printer_port ?? 8090),
            'app_logo' => $this->formatAssetUrl($this->app_logo),
            'app_favicon' => $this->formatAssetUrl($this->app_favicon),
            'app_signature_stamp' => $this->formatAssetUrl($this->app_signature_stamp),
            'primary_color' => $this->primary_color ?? '#E20074',
            'secondary_color' => $this->secondary_color ?? '#7A0099',
            'tertiary_color' => $this->tertiary_color ?? '#F5C842',
            'footer_text' => $this->footer_text ?? 'Todos los derechos reservados de Tova',
            'blind_cash_closure' => (bool) $this->blind_cash_closure,
            'business_type' => $this->business_type ?? 'pharmacy',
            'vertical' => (function_exists('tenancy') && tenancy()->initialized && tenancy()->tenant?->vertical)
                ? tenancy()->tenant->vertical
                : ($this->business_type ?? 'pharmacy'),
            'default_currency' => $this->default_currency ?? 'COP',
            'ecommerce_menu' => $this->ecommerce_menu ?? [],
            'ecommerce_default_category_id' => $this->ecommerce_default_category_id ? (int) $this->ecommerce_default_category_id : null,
            'ecommerce_shipping_methods' => $shippingMethods,
            'hero_title' => $this->hero_title ?? 'YOUR NEW BOMB NUDES',
            'hero_subtitle' => $this->hero_subtitle ?? 'Tonos sofisticados, texturas sedosas y fórmulas de alta gama diseñadas para realzar tu belleza natural con un acabado impecable de pasarela.',
            'hero_tagline' => $this->hero_tagline ?? 'NUEVA COLECCIÓN',
            'hero_image' => $this->hero_image ?? '/tova_editorial_campaign_1782228591006.png',
            'hero_button_text' => $this->hero_button_text ?? 'COMPRAR AHORA',
            'section2_title' => $this->section2_title ?? 'MEET YOUR DONE-IN-ONE TINTED MOISTURIZER',
            'section2_subtitle' => $this->section2_subtitle ?? 'Nuestra fórmula ultraligera que unifica el tono de la piel, hidrata profundamente y aporta una luminosidad natural y fresca durante todo el día. Disponible en 25 tonos flexibles.',
            'section2_tagline' => $this->section2_tagline ?? 'PIEL RADIANTE',
            'section2_image' => $this->section2_image ?? '/tova_product_tint_1782228603853.png',
            'section2_button_text' => $this->section2_button_text ?? 'DESCUBRIR TONOS',
            'section3_title' => $this->section3_title ?? 'SUN STALK\'R SOUFFLÉ PRESSED MOUSSE BRONZER',
            'section3_subtitle' => $this->section3_subtitle ?? 'El bronceador definitivo que aporta calidez instantánea a tu rostro con un acabado sedoso y de larga duración. Su textura mousse prensada se funde perfectamente sobre la piel sin esfuerzo.',
            'section3_tagline' => $this->section3_tagline ?? 'EFECTO SOL',
            'section3_image' => $this->section3_image ?? '/tova_product_bronzer_1782228617577.png',
            'section3_button_text' => $this->section3_button_text ?? 'COMPRAR BRONCEADOR',
            'cyclic_inventory_mode' => $this->cyclic_inventory_mode ?? 'double',
            'cyclic_inventory_barcode_required' => $this->cyclic_inventory_barcode_required ?? true,
            'cyclic_inventory_scope' => $this->cyclic_inventory_scope ?? 'all',
            'cyclic_inventory_daily_quota' => (int) ($this->cyclic_inventory_daily_quota ?? 50),
            'enable_lots' => (bool) ($this->enable_lots ?? true),
            'return_window_days' => (int) ($this->return_window_days ?? 2),
            'require_return_approval' => (bool) ($this->require_return_approval ?? true),
            'tpv_mode' => $this->tpv_mode ?? 'complete',
            'tpv_sales_flow' => $this->tpv_sales_flow ?? 'classic',
            'enable_product_types' => (bool) ($this->enable_product_types ?? true),
            'show_product_photos' => (bool) ($this->show_product_photos ?? false),
            'enabled_product_types' => $this->enabled_product_types ?? ['redundantes', 'col', 'iva', 'exento', 'novaventa', 'eliminados', 'pvp', 'ingredients', 'mixed'],
            'enable_favorites' => (bool) ($this->enable_favorites ?? true),
            'enable_bulk_toggle_active' => (bool) ($this->enable_bulk_toggle_active ?? true),
            'enable_ecommerce_toggle' => (bool) ($this->enable_ecommerce_toggle ?? true),
            'enable_variations' => (bool) ($this->enable_variations ?? true),
            'enable_merge'      => (bool) ($this->enable_merge      ?? false),
            'enable_groups'     => (bool) ($this->enable_groups     ?? true),
            'enable_stock_control' => (bool) ($this->enable_stock_control ?? true),
            'enable_expirations' => (bool) ($this->enable_expirations ?? true),
            'enable_brand_groups' => (bool) ($this->enable_brand_groups ?? false),
            'enable_donations' => (bool) ($this->enable_donations ?? true),
            'enable_locations' => (bool) ($this->enable_locations ?? true),
            'enable_optimization' => (bool) ($this->enable_optimization ?? true),
            'traceability_mode' => $this->traceability_mode ?? 'units',
            'enable_dishes' => (bool) ($this->enable_dishes ?? true),
            'enable_tables' => (bool) ($this->enable_tables ?? false),
            'enable_kds' => (bool) ($this->enable_kds ?? false),
            'enable_live_simulator' => (bool) ($this->enable_live_simulator ?? false),
            'enable_modifiers' => (bool) ($this->enable_modifiers ?? false),
            'enable_split_check' => (bool) ($this->enable_split_check ?? false),
            'enable_tips' => (bool) ($this->enable_tips ?? false),
            'default_service_fee_pct' => (float) ($this->default_service_fee_pct ?? 10.00),
            'enable_sub_recipes' => (bool) ($this->enable_sub_recipes ?? false),
            'enable_reservations' => (bool) ($this->enable_reservations ?? true),
            'enable_quotations' => (bool) ($this->enable_quotations ?? true),
            'quotation_style' => $this->quotation_style ?? 'pharmacy',
            'tpv_style' => $this->tpv_style ?? 'pharmacy',
            'enable_flash_checkout' => (bool) $this->enable_flash_checkout,
            'enable_zoom' => (bool) ($this->enable_zoom ?? false),
            'enable_cashea' => (bool) ($this->enable_cashea ?? false),
            'cashea_mode' => $this->cashea_mode ?? 'manual',
            'cashea_environment' => $this->cashea_environment ?? 'sandbox',
            'cashea_client_id' => $this->cashea_client_id ?? '',
            'cashea_public_key' => $this->cashea_public_key ?? '',
            'cashea_private_key' => $this->cashea_private_key ?? '',
            'cashea_installments_count' => (int) ($this->cashea_installments_count ?? 3),
            'cashea_installment_days' => (int) ($this->cashea_installment_days ?? 14),
            'tpv_payment_methods' => $paymentMethods,
            'tpv_rate_type' => $this->tpv_rate_type ?? 'bcv',
            'enabled_offer_types' => $this->enabled_offer_types ?? ['general', 'individual', 'category', 'pack', 'company', 'doctor', 'prescription', 'expiration'],
            'enabled_crm_views' => $this->enabled_crm_views ?? ['clients', 'companies', 'doctors', 'lottery'],
            'enabled_rrhh_views' => $this->enabled_rrhh_views ?? ['employees', 'social_benefits', 'resignations', 'cleaning', 'laboratory', 'product', 'employee_task', 'employee_month'],
            'enabled_supplier_views' => $this->enabled_supplier_views ?? ['list', 'purchase_orders'],
            'enabled_supplier_types' => $this->enabled_supplier_types ?? ['inventory', 'expenses'],
            'supplier_form_fields' => $this->supplier_form_fields ?? ['name', 'social_reason', 'rif', 'address', 'sales_phone', 'collections_phone', 'payment_due_type', 'invoice_date_reference', 'custom_due_days', 'payment_due_reference', 'payment_method', 'is_indexed', 'logistics_dispatch'],
            'expense_supplier_form_fields' => $this->expense_supplier_form_fields ?? ['name', 'social_reason', 'rif', 'address', 'sales_phone', 'payment_method', 'is_indexed'],
            'product_form_fields' => $this->product_form_fields ?? ['name', 'barcode', 'description', 'active_ingredient', 'laboratory_id', 'origin_id', 'category_id', 'unit_cost', 'sale_price', 'stock', 'iva', 'is_colombian_origin', 'is_novaventa', 'psychotropic', 'requires_cold_chain', 'exclude_from_promotions', 'no_pvp', 'presentation', 'unit_of_measure', 'photo_url'],
            'enabled_finance_views' => $this->enabled_finance_views ?? ['profitability', 'exchangerate', 'pending-payments', 'payment-history', 'cashout', 'payslips', 'cash-closure', 'cash-closure-user', 'income-statement', 'expense-expenses', 'balance-general', 'furnitures-list', 'loans-list'],
            'profitability_calculation_type' => $this->profitability_calculation_type ?? 'simple',
            'round_usd_up' => (bool) ($this->round_usd_up ?? false),
            'enable_custom_change_currency' => (bool) ($this->enable_custom_change_currency ?? false),
            'enable_manual_change_entry' => (bool) ($this->enable_manual_change_entry ?? false),
            'tpv_optional_client_contact' => (bool) ($this->tpv_optional_client_contact ?? false),
            'expense_mode' => $this->expense_mode ?? 'real',
            'expense_auto_approve' => (bool) ($this->expense_auto_approve ?? false),
            'enabled_ia_assistant_views' => $this->enabled_ia_assistant_views ?? ['pedidos', 'reporte', 'oportunidad', 'comparador', 'automatizacion'],
            'enabled_telegram_views' => $this->enabled_telegram_views ?? ['configuration', 'generales', 'farmacia', 'restaurante', 'cosmeticos', 'alquileres'],
            'enable_invoices' => (bool) ($this->enable_invoices ?? true),
            'enable_invoice_locations' => (bool) ($this->enable_invoice_locations ?? true),
            'enabled_bi_views' => $this->enabled_bi_views ?? ['abc', 'dead-stock', 'sku', 'products', 'expiry', 'laboratories', 'pos', 'cyclic', 'customer', 'performance'],
            'active_bot_suppliers' => \App\Models\Supplier::whereNull('deleted_at')
                ->where(function ($q) {
                    $q->whereNull('is_active')
                      ->orWhere('is_active', true)
                      ->orWhere('is_active', 1);
                })
                ->where(function ($q) {
                    $q->where('name', 'like', '%DRONENA%')
                      ->orWhere('name', 'like', '%NENA%')
                      ->orWhere('name', 'like', '%DROCERCA%')
                      ->orWhere('name', 'like', '%CERCA%')
                      ->orWhere('name', 'like', '%MAFARTA%')
                      ->orWhere('name', 'like', '%COBECA%')
                      ->orWhere('name', 'like', '%CRIST%')
                      ->orWhere('name', 'like', '%DROMEGA%')
                      ->orWhere('name', 'like', '%MEGA%')
                      ->orWhere('name', 'like', '%DROSYMCA%')
                      ->orWhere('name', 'like', '%SYMCA%')
                      ->orWhereIn('id', [3, 9, 15, 21, 23, 38, 1002, 1005, 1006, 1014]);
                })
                ->pluck('name')
                ->map(fn($n) => strtoupper($n))
                ->toArray(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];

        if ($request->has('only')) {
            $fields = explode(',', $request->query('only'));
            return array_intersect_key($data, array_flip($fields));
        }

        return $data;
    }

    /**
     * Resuelve la URL pública o de tenant para un recurso estático / imagen.
     *
     * @param string|null $path
     * @return string|null
     */
    protected function formatAssetUrl(?string $path): ?string
    {
        if (empty($path)) {
            return null;
        }

        // Si contiene /tenancy/assets/ o /storage/, extraer la ruta relativa limpia
        $cleanPath = $path;
        if (str_contains($cleanPath, '/tenancy/assets/')) {
            $parts = explode('/tenancy/assets/', $cleanPath);
            $cleanPath = end($parts);
        } elseif (str_contains($cleanPath, 'tenancy/assets/')) {
            $parts = explode('tenancy/assets/', $cleanPath);
            $cleanPath = end($parts);
        } elseif (str_contains($cleanPath, '/storage/')) {
            $parts = explode('/storage/', $cleanPath);
            $cleanPath = end($parts);
        }

        $cleanPath = ltrim($cleanPath, '/');
        if (str_starts_with($cleanPath, 'storage/')) {
            $cleanPath = substr($cleanPath, 8);
        }

        // Si era una URL externa y no era de almacenamiento local/tenant
        if ((str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) && !str_contains($path, '/storage/') && !str_contains($path, '/tenancy/assets/')) {
            return $path;
        }

        // Si estamos en un tenant activo
        if (function_exists('tenancy') && tenancy()->initialized && function_exists('tenant_asset')) {
            return tenant_asset($cleanPath);
        }

        return \Illuminate\Support\Facades\Storage::disk('public')->url($cleanPath);
    }
}
