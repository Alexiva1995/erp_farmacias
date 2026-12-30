import axios from '@/plugins/axios'
import { toast } from '@/plugins/sweetalert'
import { roundUpToNearestHundred } from '@/utils/roundUpToNearesHundred.js'

const normalizeDishModifiersPayload = (modifiers) => {
  if (!Array.isArray(modifiers)) return []
  return modifiers.map((m) => ({
    modifier_option_id: m.modifier_option_id || m.option_id || null,
    name: m.name,
    modifier_type: m.modifier_type,
    extra_price_usd: Number(m.extra_price_usd ?? 0),
    product_id: m.product_id || null,
    base_product_id: m.base_product_id || null,
    portion: Number(m.portion ?? 0),
  }))
}

export function useTpvCart({
  hasOpenOrder,
  openOrderData,
  orderItems,
  selectedDisplayCurrency,
  brandingStore,
  addOrden,
  fetchOpenOrder,
  getItemPriceByCurrency,
  formatOrderItemForFrontend,
  selectedDiscountType,
  selectedDoctorOffer,
  prescriptionFile,
  activePrescriptionOffers,
  validateAndApplyDoctorDiscount,
  validateAndApplyPrescriptionDiscount,
}) {
  const ensureOpenOrderWithGenericClient = async () => {
    if (hasOpenOrder.value && openOrderData.value?.id) return true

    try {
      const checkClientResp = await axios.get('/tpv/order/client/99999999')
      const genericClientId = checkClientResp.data?.data?.client?.id
      if (!genericClientId) return false
      const newOrder = await addOrden(genericClientId)
      return Boolean(newOrder)
    } catch {
      return false
    }
  }

  const updateOrderItemQuantity = async ({ productId, quantity, orderDetailId }) => {
    if (quantity <= 0) return

    if (!hasOpenOrder.value || !openOrderData.value?.id) {
      toast.error('Debe haber una orden abierta para modificar productos.')
      return
    }

    try {
      let currentItem = orderItems.value.find((item) => item.order_detail_id === orderDetailId)
      if (!currentItem) {
        currentItem = orderItems.value.find((item) => item.product_id === productId)
      }
      if (!currentItem) {
        toast.error('Producto no encontrado en la orden.')
        return
      }

      let computedTotalQuantity = quantity
      if (!currentItem.pack_id && !currentItem.is_dish && orderDetailId) {
        const otherItemsQuantity = orderItems.value
          .filter(
            (item) =>
              item.product_id === productId &&
              (item.product_variant_id || null) === (currentItem.product_variant_id || null) &&
              !item.pack_id &&
              item.order_detail_id !== orderDetailId
          )
          .reduce((sum, item) => sum + item.selectedQuantity, 0)
        computedTotalQuantity = otherItemsQuantity + quantity
      }

      const basePriceForPayload = currentItem.is_dish
        ? (currentItem.basePrice || currentItem.original_price_usd || currentItem.price || 0)
        : (currentItem.basePrice || currentItem.price)

      const normalizedVariantId = currentItem.is_dish ? null : (currentItem.product_variant_id || null)

      const payload = {
        order_detail_id: currentItem.is_dish ? currentItem.order_detail_id : undefined,
        product_id: currentItem.is_dish ? null : productId,
        product_variant_id: normalizedVariantId,
        dish_id: currentItem.is_dish ? currentItem.dish_id : null,
        quantity: computedTotalQuantity,
        price_usd_unit: basePriceForPayload,
        price_at_product: basePriceForPayload,
        currency_at_order: selectedDisplayCurrency.value,
        pack_id: currentItem.pack_id || null,
        ...(currentItem.is_dish
          ? {
              notes: currentItem.notes || null,
              modifiers: normalizeDishModifiersPayload(currentItem.modifiers),
            }
          : {}),
      }

      // 1. ACTUALIZACIÓN OPTIMISTA INMEDIATA (Respuesta instantánea a 0ms en pantalla)
      const previousQuantity = currentItem.selectedQuantity
      currentItem.selectedQuantity = quantity

      // 2. Envío asíncrono al backend en segundo plano
      axios.post(`/tpv/orders/${openOrderData.value.id}/items`, payload)
        .then((response) => {
          const updatedItem = response.data?.data?.order_item
          if (updatedItem) {
            const idx = orderItems.value.findIndex(
              (i) =>
                (orderDetailId && i.order_detail_id === orderDetailId) ||
                (!orderDetailId &&
                  productId &&
                  i.product_id === productId &&
                  (i.product_variant_id || null) === normalizedVariantId &&
                  (i.pack_id || null) === (currentItem.pack_id || null)) ||
                (!orderDetailId && updatedItem.dish_id && i.dish_id === updatedItem.dish_id)
            )
            if (idx !== -1) {
              orderItems.value[idx] = formatOrderItemForFrontend(updatedItem, (from, to) => 1)
            }
          }
          // Sincronizar en segundo plano la orden completa (totales, impuestos, lotes)
          fetchOpenOrder().catch((err) => console.error('Error al sincronizar orden:', err))
        })
        .catch((error) => {
          console.error('Error al actualizar cantidad:', error)
          // Revertir a la cantidad previa si el servidor falla
          currentItem.selectedQuantity = previousQuantity
          toast.error(error.response?.data?.message || 'Error al actualizar cantidad')
        })
    } catch (error) {
      console.error('Error al procesar la actualización:', error)
    }
  }

  const handleSaveOrderItemNote = async ({ product, notes }) => {
    if (!hasOpenOrder.value || !openOrderData.value?.id) {
      toast.error('Debe haber una orden abierta para agregar notas.')
      return
    }
    try {
      const basePriceForPayload = product.is_dish
        ? (product.basePrice || product.original_price_usd || product.price || 0)
        : (product.basePrice || product.price)

      const payload = {
        order_detail_id: product.is_dish ? product.order_detail_id : undefined,
        product_id: product.is_dish ? null : product.product_id,
        dish_id: product.is_dish ? product.dish_id : null,
        quantity: product.selectedQuantity,
        price_usd_unit: basePriceForPayload,
        price_at_product: basePriceForPayload,
        currency_at_order: selectedDisplayCurrency.value,
        pack_id: product.pack_id || null,
        notes: notes,
        ...(product.is_dish
          ? { modifiers: normalizeDishModifiersPayload(product.modifiers) }
          : {}),
      }

      await axios.post(`/tpv/orders/${openOrderData.value.id}/items`, payload)
      await fetchOpenOrder()
      toast.success('Nota del plato guardada exitosamente.')
    } catch (error) {
      console.error('Error al guardar anotación:', error)
      toast.error(error.response?.data?.message || 'Error al guardar la nota.')
    }
  }

  const addProductToOrder = async ({ productId, quantity, packId = null, customPrice = null, productData = null, variantId = null, variantData = null }) => {
    if (quantity <= 0) {
      toast.error('La cantidad a agregar debe ser mayor que cero.')
      return
    }

    if (!hasOpenOrder.value || !openOrderData.value?.id) {
      const isSimpleTpv = brandingStore.settings?.tpv_mode === 'simple'
      const isRestaurantTpv = brandingStore.settings?.tpv_style === 'restaurant'
      const isFlashTpv = Boolean(brandingStore.settings?.enable_flash_checkout)
      if (isSimpleTpv || isRestaurantTpv || isFlashTpv) {
        const started = await ensureOpenOrderWithGenericClient()
        if (!started) {
          toast.error('Debe haber una orden abierta para agregar productos.')
          return
        }
      } else {
        toast.error('Debe haber una orden abierta para agregar productos.')
        return
      }
    }

    try {
      // Si el catálogo ya pasó el objeto completo del producto, no hace falta un GET extra
      let productDetails = productData
      if (!productDetails || (productDetails.lots_sum_quantity === undefined && productDetails.valid_stock_sum === undefined)) {
        const response = await axios.get(`/product/${productId}`)
        productDetails = response.data
      }

      const activeVariants = Array.isArray(productDetails.variants)
        ? productDetails.variants.filter((v) => v && v.is_active !== false)
        : []

      // Resolver variante explícita recibida (sin auto-seleccionar silenciosamente)
      const resolvedVariantId = variantId ?? productDetails.selected_variant_id ?? null
      const resolvedVariant = variantData
        || (resolvedVariantId ? activeVariants.find((v) => Number(v.id) === Number(resolvedVariantId)) : null)
        || null

      if (!packId && activeVariants.length > 0 && !resolvedVariant) {
        toast.warning(`Seleccione una variación para "${productDetails.name}".`)
        return
      }

      const availableQuantity = resolvedVariant
        ? parseInt(resolvedVariant.available_stock ?? resolvedVariant.stock ?? 0)
        : parseInt(productDetails.valid_stock_sum ?? productDetails.lots_sum_quantity ?? 0)

      // Clave compuesta: (product_id, product_variant_id, pack_id)
      const targetVariantKey = resolvedVariant ? Number(resolvedVariant.id) : null
      const targetPackKey = packId || null
      const matchesCartItem = (item) =>
        item.product_id === productId &&
        (item.product_variant_id ? Number(item.product_variant_id) : null) === targetVariantKey &&
        (item.pack_id || null) === targetPackKey

      const currentItemInOrder = orderItems.value.find(matchesCartItem)
      const currentQuantityInOrder = orderItems.value
        .filter((i) =>
          i.product_id === productId &&
          (i.product_variant_id ? Number(i.product_variant_id) : null) === targetVariantKey &&
          !i.pack_id
        )
        .reduce((sum, i) => sum + i.selectedQuantity, 0)
      const newTotalQuantity = currentQuantityInOrder + quantity

      const displayLabel = resolvedVariant?.attribute_value
        ? `${productDetails.name} (${resolvedVariant.attribute_value})`
        : productDetails.name

      if (newTotalQuantity > availableQuantity) {
        toast.error(`No hay suficiente stock para "${displayLabel}". Disponible: ${availableQuantity}. Solicitado: ${newTotalQuantity}.`)
        return
      }

      const baseUsdPrice = parseFloat(productDetails.designated_price ?? productDetails.sale_price ?? productDetails.price ?? 0)
      const variantModifierUsd = resolvedVariant ? parseFloat(resolvedVariant.price_modifier ?? 0) : 0
      const adjustedUsdPrice = Math.max(0, baseUsdPrice + variantModifierUsd)
      const basePriceUsdForPayload = customPrice !== null ? parseFloat(customPrice) : adjustedUsdPrice

      let priceInSelectedCurrency
      if (customPrice !== null) {
        const customPriceUSD = parseFloat(customPrice)
        if (selectedDisplayCurrency.value === 'USD') {
          priceInSelectedCurrency = customPriceUSD
        } else if (selectedDisplayCurrency.value === 'BS') {
          const rate = baseUsdPrice > 0 ? productDetails.price_bs / baseUsdPrice : 1
          priceInSelectedCurrency = customPriceUSD * rate
        } else if (selectedDisplayCurrency.value === 'COP') {
          const rate = baseUsdPrice > 0 ? productDetails.price_cop / baseUsdPrice : 1
          priceInSelectedCurrency = customPriceUSD * rate
        } else {
          priceInSelectedCurrency = customPriceUSD
        }
      } else if (selectedDisplayCurrency.value === 'COP') {
        if (variantModifierUsd === 0 && Number(productDetails?.designated_price_cop) > 0) {
          priceInSelectedCurrency = Math.round(Number(productDetails.designated_price_cop))
        } else {
          const baseCop = getItemPriceByCurrency(productDetails, 'COP')
          const rateCop = baseUsdPrice > 0 && baseCop > 0 ? baseCop / baseUsdPrice : 1
          priceInSelectedCurrency = roundUpToNearestHundred(adjustedUsdPrice * rateCop)
        }
      } else if (selectedDisplayCurrency.value === 'BS') {
        const baseBs = getItemPriceByCurrency(productDetails, 'BS')
        const rateBs = baseUsdPrice > 0 && baseBs > 0 ? baseBs / baseUsdPrice : 1
        priceInSelectedCurrency = Number((adjustedUsdPrice * rateBs).toFixed(2))
      } else {
        priceInSelectedCurrency = Number(adjustedUsdPrice.toFixed(2))
      }

      const payload = {
        product_id: productDetails.id,
        product_variant_id: targetVariantKey,
        quantity: newTotalQuantity,
        price_usd_unit: basePriceUsdForPayload,
        price_at_product: priceInSelectedCurrency,
        tax_rate_at_order: productDetails.iva === 1 ? 0.16 : 0,
        currency_at_order: selectedDisplayCurrency.value,
        pack_id: packId,
      }

      // ── Optimistic UI: Actualización instantánea en la interfaz de usuario ──
      const isExisting = orderItems.value.some(matchesCartItem)
      const isGeneralPreDiscounted = productDetails.discount_type === 'general' || productDetails.discount_type === 'fixed_price'
      const rawUsdForCart = (isGeneralPreDiscounted
        ? (productDetails.original_price ?? productDetails.designated_price ?? productDetails.price ?? productDetails.sale_price)
        : (productDetails.designated_price ?? productDetails.price ?? productDetails.sale_price)) + variantModifierUsd
      const rateBsForCart = baseUsdPrice > 0 && productDetails.price_bs > 0 ? productDetails.price_bs / baseUsdPrice : 0
      const rateCopForCart = baseUsdPrice > 0 && productDetails.price_cop > 0 ? productDetails.price_cop / baseUsdPrice : 0
      const rawBsForCart = isGeneralPreDiscounted
        ? (productDetails.original_price_bs ?? productDetails.price_bs)
        : (variantModifierUsd !== 0 && rateBsForCart > 0 ? adjustedUsdPrice * rateBsForCart : productDetails.price_bs)
      const rawCopForCart = isGeneralPreDiscounted
        ? (productDetails.original_price_cop ?? productDetails.price_cop)
        : (variantModifierUsd !== 0 && rateCopForCart > 0 ? roundUpToNearestHundred(adjustedUsdPrice * rateCopForCart) : productDetails.price_cop)

      const formattedOptimisticItem = formatOrderItemForFrontend({
        id: currentItemInOrder?.order_detail_id || 'temp_' + Date.now(),
        quantity: newTotalQuantity,
        price_usd_unit: payload.price_usd_unit,
        price_at_product: payload.price_at_product,
        product_variant_id: targetVariantKey,
        variant: resolvedVariant,
        discount_percentage: currentItemInOrder?.discount_percentage || productDetails.discount_percentage || 0,
        discount_type: currentItemInOrder?.discount_type || productDetails.discount_type || null,
        product: {
          id: productDetails.id,
          name: productDetails.name,
          active_ingredient: productDetails.active_ingredient,
          barcode: resolvedVariant?.barcode || productDetails.barcode,
          price: rawUsdForCart,
          designated_price: variantModifierUsd === 0 ? (productDetails.designated_price ?? null) : null,
          designated_price_cop: variantModifierUsd === 0 ? (productDetails.designated_price_cop ?? null) : null,
          price_bs: rawBsForCart,
          price_cop: rawCopForCart,
          unit_cost: productDetails.unit_cost,
          valid_stock_sum: availableQuantity,
          lots_sum_quantity: availableQuantity,
          laboratory: productDetails.laboratory,
          iva: productDetails.iva,
          tax_rate: productDetails.tax_rate,
        }
      }, (from, to) => 1)

      if (isExisting) {
        orderItems.value = orderItems.value.map((item) =>
          matchesCartItem(item)
            ? { ...item, selectedQuantity: newTotalQuantity }
            : item
        )
      } else {
        orderItems.value = [...orderItems.value, formattedOptimisticItem]
      }

      toast.success(
        isExisting
          ? `Cantidad de "${displayLabel}" incrementada a ${newTotalQuantity}.`
          : `"${displayLabel}" agregado a la orden.`
      )

      // Guardar en servidor en segundo plano
      const backendResponse = await axios.post(`/tpv/orders/${openOrderData.value.id}/items`, payload)
      const savedItem = backendResponse.data?.data?.order_item
      if (savedItem) {
        const itemIndex = orderItems.value.findIndex(matchesCartItem)
        if (itemIndex !== -1) {
          orderItems.value[itemIndex] = formatOrderItemForFrontend(savedItem, (from, to) => 1)
        }
      }

      // Sincronizar silenciosamente los datos finales del backend
      fetchOpenOrder().catch((err) => console.error('Error al sincronizar orden:', err))

      if (selectedDiscountType.value === 'Medico' && selectedDoctorOffer.value) {
        validateAndApplyDoctorDiscount()
      } else if (selectedDiscountType.value === 'Recipe' && prescriptionFile.value && activePrescriptionOffers.value.length > 0) {
        validateAndApplyPrescriptionDiscount()
      }
    } catch (error) {
      console.error('Error al agregar el producto a la orden:', error)
      toast.error(error.response?.data?.message || 'Error al agregar el producto.')
    }
  }

  const addDishToOrder = async (dish, options = {}) => {
    if (!hasOpenOrder.value || !openOrderData.value?.id) {
      const started = await ensureOpenOrderWithGenericClient()
      if (!started) {
        toast.error('Debe haber una orden abierta para agregar platos.')
        return
      }
    }

    const orderDetailId = options.order_detail_id || null
    const modifiers = normalizeDishModifiersPayload(options.modifiers || [])
    const notes = options.notes || null

    const existing = orderDetailId
      ? orderItems.value.find((item) => item.order_detail_id === orderDetailId)
      : (modifiers.length === 0 && !notes ? orderItems.value.find((item) => item.dish_id === dish.id && (!item.modifiers || item.modifiers.length === 0) && !item.notes) : null)

    const newQty = orderDetailId
      ? (options.quantity || existing?.selectedQuantity || 1)
      : (existing ? existing.selectedQuantity + (options.quantity || 1) : (options.quantity || 1))
    const unitPrice = parseFloat(dish.designated_price) || parseFloat(dish.sale_price) || parseFloat(dish.price) || 0
    let priceAtProduct = unitPrice
    if (selectedDisplayCurrency.value === 'COP') {
      const designatedCop = parseFloat(dish.designated_price_cop || dish.price_cop || 0)
      if (designatedCop > 0) {
        priceAtProduct = designatedCop
      }
    }

    try {
      const payload = {
        order_detail_id: orderDetailId,
        dish_id: dish.id,
        quantity: newQty,
        price_at_product: priceAtProduct,
        price_usd_unit: unitPrice,
        currency_at_order: selectedDisplayCurrency.value,
        notes: notes,
        modifiers: modifiers,
      }

      await axios.post(`/tpv/orders/${openOrderData.value.id}/items`, payload)
      await fetchOpenOrder()
      toast.success(
        orderDetailId
          ? `"${dish.name}" actualizado en el pedido.`
          : `"${dish.name}" agregado al pedido.`
      )
    } catch (error) {
      toast.error(error.response?.data?.message || 'Error al agregar el plato.')
    }
  }

  const handleAddDishToOrder = async ({ dish, quantity, modifiers = [], notes = null, orderDetailId = null }) => {
    return addDishToOrder(dish, { quantity, modifiers, notes, order_detail_id: orderDetailId })
  }

  return {
    updateOrderItemQuantity,
    handleSaveOrderItemNote,
    addProductToOrder,
    addDishToOrder,
    handleAddDishToOrder,
  }
}
