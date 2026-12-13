import { computed, unref } from 'vue'
import { useBrandingStore } from '@/stores/useBrandingStore'

export const ACTIVE_VERTICALS = [
  'pharmacy',
  'restaurant',
  'minimarket',
  'saas_admin',
  'sports_rental',
]

export const DEFAULT_VERTICAL_FALLBACK = 'pharmacy'

/**
 * Matriz centralizada de capacidades permitidas por vertical activa.
 * Alinea las keys de configuración (GeneralSetting / VerticalPresetService),
 * tipos de producto (ProductTypesCard) y campos de formulario (ProductFormFieldsCard).
 */
export const VERTICAL_CAPABILITIES = {
  pharmacy: {
    allowedSettings: [
      'enable_product_types',
      'show_product_photos',
      'enable_favorites',
      'enable_bulk_toggle_active',
      'enable_ecommerce_toggle',
      'enable_merge',
      'enable_groups',
      'enable_expirations',
      'enable_donations',
      'enable_locations',
      'enable_optimization',
      'enable_lots',
      'enable_stock_control',
      'traceability_mode',
    ],
    allowedProductTypes: [
      'iva',
      'exento',
      'col',
      'pvp',
      'redundantes',
      'novaventa',
      'eliminados',
    ],
    allowedFormFields: [
      'name',
      'photo_url',
      'barcode',
      'description',
      'active_ingredient',
      'laboratory_id',
      'category_id',
      'origin_id',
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
    ],
  },

  restaurant: {
    allowedSettings: [
      'enable_product_types',
      'show_product_photos',
      'enable_bulk_toggle_active',
      'enable_ecommerce_toggle',
      'enable_groups',
      'enable_expirations',
      'enable_locations',
      'enable_optimization',
      'enable_lots',
      'enable_stock_control',
      'enable_dishes',
      'enable_tables',
      'enable_kds',
      'enable_live_simulator',
      'enable_modifiers',
      'enable_split_check',
      'enable_tips',
      'enable_sub_recipes',
      'enable_reservations',
      'traceability_mode',
    ],
    allowedProductTypes: [
      'pvp',
      'ingredients',
      'mixed',
      'iva',
      'exento',
      'eliminados',
    ],
    allowedFormFields: [
      'name',
      'photo_url',
      'barcode',
      'description',
      'laboratory_id',
      'category_id',
      'supplier_id',
      'unit_cost',
      'sale_price',
      'stock',
      'iva',
      'presentation',
      'unit_of_measure',
      'requires_cold_chain',
      'no_pvp',
    ],
  },

  minimarket: {
    allowedSettings: [
      'enable_product_types',
      'show_product_photos',
      'enable_favorites',
      'enable_bulk_toggle_active',
      'enable_ecommerce_toggle',
      'enable_variations',
      'enable_merge',
      'enable_groups',
      'enable_expirations',
      'enable_brand_groups',
      'enable_locations',
      'enable_optimization',
      'enable_lots',
      'enable_stock_control',
      'traceability_mode',
    ],
    allowedProductTypes: [
      'iva',
      'exento',
      'pvp',
      'eliminados',
    ],
    allowedFormFields: [
      'name',
      'photo_url',
      'barcode',
      'description',
      'laboratory_id',
      'category_id',
      'supplier_id',
      'unit_cost',
      'sale_price',
      'stock',
      'iva',
      'requires_cold_chain',
      'no_pvp',
    ],
  },

  saas_admin: {
    allowedSettings: [
      'enable_product_types',
      'show_product_photos',
      'enable_bulk_toggle_active',
      'enable_ecommerce_toggle',
    ],
    allowedProductTypes: [
      'iva',
      'exento',
      'eliminados',
    ],
    allowedFormFields: [
      'name',
      'photo_url',
      'description',
      'category_id',
      'sale_price',
      'iva',
    ],
  },

  sports_rental: {
    allowedSettings: [
      'enable_product_types',
      'show_product_photos',
      'enable_bulk_toggle_active',
      'enable_ecommerce_toggle',
      'enable_variations',
      'enable_groups',
      'enable_locations',
      'enable_stock_control',
      'enable_reservations',
      'traceability_mode',
    ],
    allowedProductTypes: [
      'iva',
      'exento',
      'eliminados',
    ],
    allowedFormFields: [
      'name',
      'photo_url',
      'barcode',
      'description',
      'laboratory_id',
      'category_id',
      'supplier_id',
      'unit_cost',
      'sale_price',
      'stock',
      'iva',
    ],
  },
}

/**
 * Resuelve una vertical válida con respaldo seguro a pharmacy.
 */
export function resolveVerticalKey(vertical) {
  const normalized = String(unref(vertical) || '').toLowerCase().trim()
  if (ACTIVE_VERTICALS.includes(normalized)) {
    return normalized
  }
  return DEFAULT_VERTICAL_FALLBACK
}

/**
 * Normaliza nombres de settings en camelCase a snake_case para comparación uniforme.
 */
function normalizeSettingKey(key) {
  if (!key) return ''
  return String(key)
    .trim()
    .replace(/([a-z0-9])([A-Z])/g, '$1_$2')
    .toLowerCase()
}

/**
 * Composable de capacidades permitidas por vertical activa.
 */
export function useVerticalCapabilities(verticalOverride = null) {
  const brandingStore = useBrandingStore()

  const currentVertical = computed(() => {
    const raw = verticalOverride !== null
      ? unref(verticalOverride)
      : (brandingStore.settings?.vertical || brandingStore.settings?.business_type)
    return resolveVerticalKey(raw)
  })

  const capabilities = computed(() => {
    return VERTICAL_CAPABILITIES[currentVertical.value] || VERTICAL_CAPABILITIES[DEFAULT_VERTICAL_FALLBACK]
  })

  const allowedSettings = computed(() => capabilities.value.allowedSettings)
  const allowedProductTypes = computed(() => capabilities.value.allowedProductTypes)
  const allowedFormFields = computed(() => capabilities.value.allowedFormFields)

  const getCapabilitiesFor = (vertical = null) => {
    const key = vertical !== null ? resolveVerticalKey(vertical) : currentVertical.value
    return VERTICAL_CAPABILITIES[key] || VERTICAL_CAPABILITIES[DEFAULT_VERTICAL_FALLBACK]
  }

  const isSettingAllowed = (settingKey, vertical = null) => {
    const normalizedKey = normalizeSettingKey(settingKey)
    if (!normalizedKey) return false
    return getCapabilitiesFor(vertical).allowedSettings.includes(normalizedKey)
  }

  const isProductTypeAllowed = (typeKey, vertical = null) => {
    const normalizedKey = String(typeKey || '').trim().toLowerCase()
    if (!normalizedKey) return false
    return getCapabilitiesFor(vertical).allowedProductTypes.includes(normalizedKey)
  }

  const isFormFieldAllowed = (fieldKey, vertical = null) => {
    const normalizedKey = String(fieldKey || '').trim().toLowerCase()
    if (!normalizedKey) return false
    return getCapabilitiesFor(vertical).allowedFormFields.includes(normalizedKey)
  }

  return {
    ACTIVE_VERTICALS,
    VERTICAL_CAPABILITIES,
    currentVertical,
    capabilities,
    allowedSettings,
    allowedProductTypes,
    allowedFormFields,
    isSettingAllowed,
    isProductTypeAllowed,
    isFormFieldAllowed,
  }
}
