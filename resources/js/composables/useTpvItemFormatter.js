import axios from '@/plugins/axios'
import { roundUpToNearestHundred } from '@/utils/roundUpToNearesHundred.js'

export const getItemPriceByCurrency = (item, currency, useBase = false) => {
  if (!item) return 0

  if (item.fixed_price !== undefined && item.fixed_price !== null) {
    return Number(item.fixed_price) || 0
  }

  const curr = String(currency || 'USD').toUpperCase()

  if (curr === 'BS') {
    const val = useBase
      ? (item.base_price_bs ?? item.original_price_bs ?? item.price_bs ?? item.unit_price_bs)
      : (item.price_bs ?? item.unit_price_bs ?? item.base_price_bs)
    if (val !== undefined && val !== null) return Number(val) || 0
    const baseUsd = Number(item.price ?? item.unit_price ?? item.base_price ?? 0)
    const rateBs = Number(item.exchange_rate_bs ?? item.rate_bs ?? 1)
    return parseFloat((baseUsd * rateBs).toFixed(2))
  } else if (curr === 'COP') {
    const val = useBase
      ? (item.base_price_cop ?? item.original_price_cop ?? item.price_cop ?? item.unit_price_cop)
      : (item.price_cop ?? item.unit_price_cop ?? item.base_price_cop)
    if (val !== undefined && val !== null) return Number(val) || 0
    const baseUsd = Number(item.price ?? item.unit_price ?? item.base_price ?? 0)
    const rateCop = Number(item.exchange_rate_cop ?? item.rate_cop ?? 4000)
    return Math.round(baseUsd * rateCop)
  } else {
    const val = useBase
      ? (item.base_price ?? item.original_price_usd ?? item.price ?? item.unit_price_usd ?? item.unit_price)
      : (item.price ?? item.sale_price ?? item.unit_price_usd ?? item.unit_price ?? item.base_price)
    return Number(val) || 0
  }
}

export function formatOrderItemForFrontend(backendItem, getEffectiveRate) {
  // Ítem CANCHA
  if (backendItem.product_type === 'court' && backendItem.court) {
    const court = backendItem.court
    const rateCop = getEffectiveRate('USD', 'COP') || 1
    const rateBs = getEffectiveRate('USD', 'BS') || 1

    let priceUsd
    if (backendItem.unit_price_usd && parseFloat(backendItem.unit_price_usd) > 0) {
      priceUsd = parseFloat(backendItem.unit_price_usd)
    } else if (court.price && parseFloat(court.price) > 0) {
      priceUsd = parseFloat(court.price) / rateCop
    } else {
      priceUsd = 0
    }

    const priceCop = Math.round(priceUsd * rateCop)
    const priceBs = parseFloat((priceUsd * rateBs).toFixed(2))

    return {
      order_detail_id: backendItem.id,
      product_id: null,
      dish_id: null,
      court_id: court.id,
      title: court.name,
      active_ingredient: 'Cancha',
      itemCode: null,
      price: priceUsd,
      price_before_discount: priceUsd,
      price_bs: priceBs,
      price_cop: priceCop,
      base_price: priceUsd,
      base_price_bs: priceBs,
      base_price_cop: priceCop,
      unitCost: 0,
      basePrice: priceUsd,
      original_price_usd: priceUsd,
      original_price_bs: priceBs,
      original_price_cop: priceCop,
      availableQuantity: 9999,
      selectedQuantity: parseFloat(backendItem.quantity) || 0,
      laboratory: 'Alquiler Deportivo',
      taxRate: 0,
      pack_id: null,
      discount_percentage: 0,
      discount_type: null,
      discount_source_id: null,
      original_pack_config: null,
      has_pack_discount: false,
      is_dish: false,
      is_court: true,
    }
  }

  // Ítem PLATO
  if (backendItem.product_type === 'dish' && backendItem.dish) {
    const dish = backendItem.dish
    const rateCop = getEffectiveRate('USD', 'COP') || 4000
    const rateBs = getEffectiveRate('USD', 'BS') || 1

    // Si el backend envió unit_price_usd (con modificadores sumados), usarlo; si no, designated_price
    const priceUsd = parseFloat(backendItem.unit_price_usd ?? dish.designated_price ?? dish.price ?? 0)
    const designatedCop = parseFloat(dish.designated_price_cop || dish.price_cop || 0)
    let priceCop
    if (designatedCop > 0) {
      const baseUsd = parseFloat(dish.designated_price ?? dish.sale_price ?? dish.price ?? 0)
      const extraUsd = Math.max(0, priceUsd - baseUsd)
      const extraCop = extraUsd > 0 ? roundUpToNearestHundred(extraUsd * rateCop) : 0
      priceCop = designatedCop + extraCop
    } else {
      priceCop = roundUpToNearestHundred(priceUsd * rateCop)
    }
    const priceBs = parseFloat((priceUsd * rateBs).toFixed(2))
    const dishTax = dish.iva ? (parseFloat(dish.tax_rate || 16) / 100) : 0

    return {
      order_detail_id: backendItem.id,
      product_id: null,
      dish_id: dish.id,
      title: dish.name,
      active_ingredient: dish.category?.name || 'Plato',
      itemCode: null,
      price: priceUsd,
      price_before_discount: priceUsd,
      price_bs: priceBs,
      price_cop: priceCop,
      base_price: priceUsd,
      base_price_bs: priceBs,
      base_price_cop: priceCop,
      unitCost: parseFloat(backendItem.unit_cost ?? dish.cost_price ?? 0),
      basePrice: priceUsd,
      original_price_usd: priceUsd,
      original_price_bs: priceBs,
      original_price_cop: priceCop,
      availableQuantity: 9999,
      selectedQuantity: parseFloat(backendItem.quantity) || 0,
      laboratory: 'Restaurante',
      taxRate: dishTax,
      pack_id: null,
      discount_percentage: 0,
      discount_type: null,
      discount_source_id: null,
      original_pack_config: null,
      has_pack_discount: false,
      is_dish: true,
      has_designated_cop: designatedCop > 0,
      modifiers: backendItem.modifiers || [],
      notes: backendItem.notes || backendItem.observation || null,
      kitchen_status: backendItem.kitchen_status || null,
      course_number: backendItem.course_number || 1,
    }
  }

  // Ítem PRODUCTO NORMAL O SERVICIO ZOOM
  const product = backendItem.product || {}
  const isZoomItem =
    product.barcode === 'ZOOM-SERVICE' ||
    product.barcode === 'ZOOM-SERVICE-EXEMPT' ||
    (product.barcode && product.barcode.startsWith('ZOOM-SERVICE')) ||
    product.name === 'SERVICIO ZOOM' ||
    product.name === 'SERVICIO ZOOM EXENTO' ||
    (product.name && product.name.startsWith('SERVICIO ZOOM')) ||
    (parseFloat(product.sale_price ?? product.price ?? 0) <= 0 &&
      (parseFloat(backendItem.unit_price_usd ?? 0) > 0 || parseFloat(backendItem.price ?? 0) > 0))

  let originalPrice = 0
  let originalPriceBs = 0
  let originalPriceCop = 0

  if (isZoomItem) {
    const rateBs = (typeof getEffectiveRate === 'function' ? getEffectiveRate('USD', 'BS') : 0) || 1
    const rateCop = (typeof getEffectiveRate === 'function' ? getEffectiveRate('USD', 'COP') : 0) || 4000

    originalPrice = parseFloat(
      backendItem.unit_price_usd ?? backendItem.price_usd_unit ?? backendItem.price ?? 0
    )

    const savedBs = parseFloat(backendItem.price_bs ?? backendItem.price_before_discount_bs ?? 0)
    originalPriceBs = savedBs > 0 ? savedBs : parseFloat((originalPrice * rateBs).toFixed(2))

    const savedCop = parseFloat(backendItem.price_cop ?? 0)
    const rawDetailPrice = parseFloat(backendItem.price ?? 0)
    if (savedCop > 0) {
      originalPriceCop = savedCop
    } else if (rawDetailPrice > originalPrice * 100 && rateCop > 100) {
      // Si el precio guardado en el detalle ya está expresado en COP
      originalPriceCop = Math.round(rawDetailPrice)
    } else {
      originalPriceCop = Math.ceil((originalPrice * rateCop) / 100) * 100
    }
  } else {
    originalPrice = parseFloat(
      product.designated_price ?? product.price ?? product.sale_price ?? backendItem.price_usd_unit ?? backendItem.price_at_product ?? 0
    )
    originalPriceBs = parseFloat(product.price_bs ?? backendItem.price_bs ?? 0)
    const designatedProductCop = parseFloat(product.designated_price_cop ?? backendItem.designated_price_cop ?? 0)
    const rawCop = parseFloat(product.price_cop ?? backendItem.price_cop ?? 0)
    if (designatedProductCop > 0) {
      // Si el producto tiene Precio Designado en COP, cobrar exactamente ese monto sin redondear a centena
      originalPriceCop = Math.round(designatedProductCop)
    } else if (rawCop > 0) {
      // Producto individual en COP calculado por margen redondeado hacia arriba a la centena (100)
      originalPriceCop = roundUpToNearestHundred(rawCop)
    } else if (originalPrice > 0) {
      const rateCop = (typeof getEffectiveRate === 'function' ? getEffectiveRate('USD', 'COP') : 0) || 4000
      originalPriceCop = roundUpToNearestHundred(originalPrice * rateCop)
    } else {
      originalPriceCop = 0
    }
  }

  const hasProductDesignatedCop = !isZoomItem && parseFloat(product.designated_price_cop ?? backendItem.designated_price_cop ?? 0) > 0

  const backendDiscount = parseFloat(backendItem.discount_percentage) || 0
  const hasPackDiscount = !!(backendItem.pack_id || backendItem.pack_config)
  const discountFactor = backendDiscount > 0 ? 1 - backendDiscount / 100 : 1

  const discountedPrice = originalPrice * discountFactor
  const discountedPriceBs = originalPriceBs * discountFactor
  const discountedPriceCop = discountFactor < 1
    ? roundUpToNearestHundred(originalPriceCop * discountFactor)
    : originalPriceCop

  // Leer la tasa de impuesto: primero tax_rate numérico, luego el flag booleano `iva`, fallback 0
  const rawTaxRate = parseFloat(product.tax_rate)
  const taxMultiplier = !isNaN(rawTaxRate) ? rawTaxRate : (product.iva == 1 ? 0.16 : 0)

  const rawNotes = backendItem.notes || backendItem.observation || null
  const variantLabel = backendItem.variant?.attribute_value ? ` (${backendItem.variant.attribute_value})` : ''
  const displayTitle = (isZoomItem && rawNotes ? rawNotes : product.name) + variantLabel

  return {
    order_detail_id: backendItem.id,
    product_id: product.id,
    product_variant_id: backendItem.product_variant_id || backendItem.variant?.id || null,
    variant: backendItem.variant || null,
    dish_id: null,
    title: displayTitle,
    active_ingredient: product.active_ingredient,
    itemCode: product.barcode,
    price: discountedPrice,
    price_before_discount: originalPrice,
    price_bs: discountedPriceBs,
    price_cop: discountedPriceCop,
    base_price: discountedPrice,
    base_price_bs: discountedPriceBs,
    base_price_cop: discountedPriceCop,
    unitCost: parseFloat(product.unit_cost) || 0,
    basePrice: originalPrice,
    original_price_usd: originalPrice,
    original_price_bs: originalPriceBs,
    original_price_cop: originalPriceCop,
    availableQuantity:
      parseInt(product.valid_stock_sum) || parseInt(product.lots_sum_quantity),
    selectedQuantity: parseInt(backendItem.quantity) || 0,
    laboratory: product.laboratory ? product.laboratory.name : (isZoomItem ? 'ZOOM' : 'N/A'),
    taxRate: taxMultiplier,
    pack_id: backendItem.pack_id || null,
    discount_percentage: parseFloat(backendItem.discount_percentage) || 0,
    discount_type: backendItem.discount_type || null,
    discount_source_id: backendItem.discount_source_id || null,
    original_pack_config:
      backendItem.pack_config || backendItem.product?.pack_config || null,
    has_pack_discount: hasPackDiscount,
    is_dish: false,
    has_designated_cop: hasProductDesignatedCop,
    is_zoom: isZoomItem,
    notes: isZoomItem ? null : rawNotes,
  }
}
