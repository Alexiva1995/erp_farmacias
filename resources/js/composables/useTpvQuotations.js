import axios from '@/plugins/axios'
import { toast } from '@/plugins/sweetalert'

export function useTpvQuotations({
  addOrden,
  selectedClient,
  pendingQuotationProducts,
  verifyClient,
  addProductToOrder,
  fetchProducts,
}) {
  // Agrega productos de una cotización al pedido activo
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

  const handleLoadQuotation = async (quotationId) => {
    if (!quotationId?.trim()) return false
    try {
      const response = await axios.get(`/tpv/quotations/${quotationId}/products`)
      const { products, client } = response.data

      if (!products || products.length === 0) return false

      const hasClientWithId = Boolean(client?.id && String(client?.identification || '').trim())
      let targetClientId = hasClientWithId ? client.id : null

      // Si la cotización no tiene cliente o no tiene cédula, cargar con Consumidor Final
      if (!targetClientId) {
        try {
          const checkClientResp = await axios.get('/tpv/order/client/99999999')
          targetClientId = checkClientResp.data?.data?.client?.id || null
        } catch (clientError) {
          console.error('Error al obtener Consumidor Final para la cotización:', clientError)
        }
      }

      if (targetClientId) {
        const order = await addOrden(targetClientId)
        if (order) {
          selectedClient.value = order.client
        }
      } else {
        pendingQuotationProducts.value = products
        toast.warning('La cotización no tiene cliente. Ingrese la cédula del cliente.')
        return true
      }

      await handleAddQuotationProducts(products)
      toast.success(
        hasClientWithId
          ? 'Cotización cargada. Productos agregados al pedido.'
          : 'Cotización cargada a Consumidor Final. Productos agregados al pedido.'
      )
      return true
    } catch (error) {
      // Si la cotización no existe (404), falla silenciosamente para continuar la verificación por cédula de cliente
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
    handleIdentifyAndStart,
    handleAddQuotationProducts,
  }
}
