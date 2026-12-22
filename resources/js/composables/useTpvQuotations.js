import axios from '@/plugins/axios'
import { toast } from '@/plugins/sweetalert'

export function useTpvQuotations({
  addOrden,
  selectedClient,
  selectedDisplayCurrency,
  openOrderData,
  hasOpenOrder,
  orderItems,
  pendingQuotationProducts,
  verifyClient,
  addProductToOrder,
  fetchProducts,
  fetchOpenOrder,
  onQuotationsChanged,
}) {
  // Agrega productos de una cotización al pedido activo (compatibilidad para uso directo)
  const handleAddQuotationProducts = async (productsFromQuotation) => {
    if (!productsFromQuotation || productsFromQuotation.length === 0) {
      toast.info('La cotización no tiene productos o está vacía.')
      return
    }

    for (const product of productsFromQuotation) {
      try {
        await addProductToOrder({
          productId: product.product_id,
          quantity: product.units,
        })
      } catch (error) {
        console.error(`Error al agregar el producto con ID ${product.product_id}:`, error)
      }
    }

    toast.success('Productos de la cotización agregados al pedido.')
    await fetchProducts()
  }

  // Carga atómica de una precotización en caja conservando su moneda exacta (USD, BS o COP)
  const handleLoadQuotation = async (quotationId) => {
    const cleanId = String(quotationId || '').trim().replace(/^(?:#|COT-?)/i, '')
    if (!cleanId || !/^\d+$/.test(cleanId)) return false

    try {
      const response = await axios.post(`/tpv/quotations/${cleanId}/checkout`)
      const { order, currency, warnings } = response.data || {}

      // Sincronizar la moneda exactamente con la guardada en la precotización
      if (currency && selectedDisplayCurrency) {
        const normalized = String(currency).toUpperCase() === 'VES'
          ? 'BS'
          : String(currency).toUpperCase()
        selectedDisplayCurrency.value = normalized
      }

      if (order) {
        if (openOrderData) openOrderData.value = order
        if (hasOpenOrder) hasOpenOrder.value = true
        if (selectedClient && order.client) selectedClient.value = order.client
      }

      if (fetchOpenOrder) {
        await fetchOpenOrder()
      }

      // Asegurar que la moneda de la precotización prevalezca tras recargar la orden
      if (currency && selectedDisplayCurrency) {
        const normalized = String(currency).toUpperCase() === 'VES'
          ? 'BS'
          : String(currency).toUpperCase()
        selectedDisplayCurrency.value = normalized
      }

      if (Array.isArray(warnings) && warnings.length > 0) {
        warnings.forEach((msg) => toast.warning(msg))
      }

      toast.success(`Precotización #${cleanId} abierta en caja (${selectedDisplayCurrency?.value || currency || 'USD'}).`)
      await fetchProducts()
      if (onQuotationsChanged) onQuotationsChanged()
      return true
    } catch (error) {
      const status = error.response?.status
      if (status === 404) {
        return false
      }
      const message = error.response?.data?.message || 'No se pudo cargar la precotización en caja.'
      toast.error(message)
      return true
    }
  }

  // Devuelve la precotización actualmente cargada en caja a estado abierta (para editar/agregar ítems)
  const handleReopenActiveQuotation = async () => {
    const quotationId = openOrderData?.value?.quotation_id
    if (!quotationId) return false

    try {
      const response = await axios.post(`/tpv/quotations/${quotationId}/reopen`)
      toast.success(response.data?.message || `Precotización #${quotationId} devuelta a abiertas.`)
      if (orderItems) orderItems.value = []
      if (openOrderData) openOrderData.value = null
      if (hasOpenOrder) hasOpenOrder.value = false
      if (selectedClient) selectedClient.value = null
      if (fetchOpenOrder) await fetchOpenOrder()
      if (onQuotationsChanged) onQuotationsChanged()
      return true
    } catch (error) {
      toast.error(error.response?.data?.message || 'No se pudo devolver la precotización a abiertas.')
      return false
    }
  }

  const handleIdentifyAndStart = async (value) => {
    const trimmed = String(value || '').trim()
    if (!trimmed) return

    // Prefijo explícito de cotización (#123 o COT-123)
    const quotationMatch = trimmed.match(/^(?:#|COT-?)(\d+)$/i)
    if (quotationMatch) {
      const isQuotation = await handleLoadQuotation(quotationMatch[1])
      if (isQuotation) return
    }

    // Si empieza por letra de documento o tiene 6+ dígitos, es cédula/RIF de cliente: no consultar cotizaciones
    const isClientDocument = /^[VEJGP]/i.test(trimmed) || trimmed.replace(/\D/g, '').length >= 6
    if (!isClientDocument && /^\d{1,5}$/.test(trimmed)) {
      const isQuotation = await handleLoadQuotation(trimmed)
      if (isQuotation) return
    }

    await verifyClient(trimmed)
  }

  return {
    handleLoadQuotation,
    handleReopenActiveQuotation,
    handleIdentifyAndStart,
    handleAddQuotationProducts,
  }
}
