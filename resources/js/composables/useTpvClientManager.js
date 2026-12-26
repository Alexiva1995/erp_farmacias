import { ref, reactive } from 'vue'
import axios from '@/plugins/axios'
import { toast } from '@/plugins/sweetalert'
import { useBrandingStore } from '@/stores/useBrandingStore'

export function useTpvClientManager({
  selectedClient,
  showRegisterClientModal,
  hasOpenOrder,
  openOrderData,
  selectedDisplayCurrency,
  addOrden,
  handleAddQuotationProducts,
  pendingQuotationProducts,
} = {}) {
  const brandingStore = useBrandingStore()
  const clientIdentification = ref('')
  const companies = ref([])

  const newClientFormData = ref({
    id: null,
    identification_type: '',
    identification: '',
    name: '',
    last_name: '',
    email: '',
    phone: '',
    birthdate: '',
    company_id: null,
    address: '',
    is_spe: false,
  })

  const newClientFormErrors = reactive({
    id: '',
    identification: '',
    identification_type: '',
    name: '',
    last_name: '',
    email: '',
    phone: '',
    address: '',
    birthdate: '',
    company_id: '',
    is_spe: '',
  })

  const consultAllcomapanies = async () => {
    try {
      const companiesResponse = await axios.get('/crm/companies')
      companies.value = companiesResponse.data.data
    } catch (error) {
      console.error('Error al cargar empresas:', error)
    }
  }

  const clearFormErrors = () => {
    Object.keys(newClientFormErrors).forEach((key) => {
      newClientFormErrors[key] = ''
    })
  }

  const limpiarDatosFormulario = () => {
    newClientFormData.value = {
      id: null,
      identification_type: '',
      identification: '',
      name: '',
      last_name: '',
      email: '',
      phone: '',
      birthdate: '',
      company_id: null,
      address: '',
      is_spe: false,
    }
  }

  const cargarErrores = (errores) => {
    Object.keys(newClientFormErrors).forEach((key) => {
      newClientFormErrors[key] = errores[key] ? errores[key].join(', ') : ''
    })
  }

  const handleCloseRegisterModal = () => {
    if (showRegisterClientModal) showRegisterClientModal.value = false
    limpiarDatosFormulario()
    clearFormErrors()
  }

  const assignClientToCurrentOrder = async (clientData) => {
    if (!hasOpenOrder?.value || !openOrderData?.value?.id || !clientData?.id) return false
    try {
      const response = await axios.patch(`/tpv/orders/${openOrderData.value.id}/client`, {
        client_id: clientData.id,
      })
      const updatedClient = response.data?.data?.client || clientData
      if (selectedClient) selectedClient.value = updatedClient
      if (openOrderData.value) {
        openOrderData.value.client_id = updatedClient.id
        openOrderData.value.client = updatedClient
      }
      return true
    } catch (error) {
      toast.error(error.response?.data?.message || 'No se pudo asignar el cliente a la orden.')
      return false
    }
  }

  const handleSaveNewClient = async (formData) => {
    try {
      const clientId = newClientFormData.value.id
      const url = clientId ? `/crm/clients/edit/${clientId}` : '/crm/clients'
      const respuesApi = await axios.post(url, formData)
      if (respuesApi.status === 200) {
        toast.success(clientId ? 'Cliente actualizado' : 'Cliente creado')
        const savedClient = respuesApi.data?.data
        handleCloseRegisterModal()
        if (hasOpenOrder?.value && openOrderData?.value?.id && savedClient?.id) {
          await assignClientToCurrentOrder(savedClient)
        } else if (typeof addOrden === 'function' && savedClient?.id) {
          addOrden(savedClient.id)
        }
      }
    } catch (error) {
      const errors = error.response?.data?.data?.errors || error.response?.data?.errors
      if (errors) {
        cargarErrores(errors)
      }
      const firstValidationError = errors
        ? Object.values(errors).flat().find((msg) => typeof msg === 'string' && msg.trim().length > 0)
        : null
      toast.error(firstValidationError || error.response?.data?.message || 'Error al crear el cliente')
    }
  }

  const handleEditCliente = (client) => {
    newClientFormData.value = {
      ...newClientFormData.value,
      ...client,
      identification: client.identification,
      identification_type: client.identification_type,
    }
    if (showRegisterClientModal) showRegisterClientModal.value = true
  }

  const verifyClient = async (identification) => {
    clientIdentification.value = identification

    if (!identification) {
      toast.warning('Por favor, ingrese un número de identificación.')
      return false
    }

    try {
      const response = await axios.get(`/tpv/order/client/${identification}`)
      const responseData = response.data.data

      if (responseData.found === false) {
        const rawId = String(identification || '').trim().toUpperCase()
        let idType = 'V-'
        let idNumber = rawId.replace(/[^0-9]/g, '')
        for (const prefix of ['V', 'J', 'G', 'E', 'P']) {
          if (rawId.startsWith(prefix)) {
            idType = `${prefix}-`
            break
          }
        }

        newClientFormData.value = {
          ...newClientFormData.value,
          identification: idNumber || rawId,
          identification_type: idType,
        }

        // Solo consultar CNE para documentos venezolanos (V-)
        if (idNumber && idType === 'V-') {
          toast.info('Consultando identidad...')
          try {
            const cneResponse = await axios.post('/crm/clients/cne-verify', {
              identification: idNumber,
            })
            if (cneResponse.status === 200 && cneResponse.data.data) {
              const cneData = cneResponse.data.data
              newClientFormData.value = {
                ...newClientFormData.value,
                identification: idNumber,
                identification_type: 'V-',
                name: cneData.name,
                last_name: cneData.last_name,
              }
              toast.success('Datos precargados desde CNE.')
            }
          } catch (cneError) {
            // Sin resultados en CNE; se permite registro manual
          }
        }

        if (showRegisterClientModal) showRegisterClientModal.value = true
        return false
      } else {
        const clientData = responseData.client
        const isContactOptional = Boolean(brandingStore?.settings?.tpv_optional_client_contact)
        const rawPhone = (clientData.phone || '').trim()
        const cleanDigits = rawPhone.replace(/[^0-9]/g, '')
        const isRepeated = /^(\d)\1+$/.test(cleanDigits)
        const isValidVenezuelan = /^(0?)(412|414|424|416|426|2\d{2})\d{7}$/.test(cleanDigits)
        const isDummy = ['1234567890', '12345678', '01234567890', '0000000000', '00000000000'].includes(cleanDigits)
        const isInvalidPhone = !rawPhone || isRepeated || !isValidVenezuelan || isDummy

        // Si teléfono y dirección no son opcionales, exigir un teléfono válido antes de continuar
        if (!isContactOptional && isInvalidPhone) {
          toast.warning('El cliente no tiene un teléfono válido registrado. Por favor, ingréselo para continuar.')
          newClientFormData.value = {
            ...newClientFormData.value,
            ...clientData,
            phone: '',
            identification: clientData.identification,
            identification_type: clientData.identification_type,
          }
          if (showRegisterClientModal) showRegisterClientModal.value = true
          return false
        }

        if (hasOpenOrder?.value && openOrderData?.value?.id) {
          const assigned = await assignClientToCurrentOrder(clientData)
          if (assigned) {
            toast.success(`Cliente ${clientData.name} ${clientData.last_name} asignado a la orden.`)
          }
        } else {
          if (selectedClient) selectedClient.value = clientData
          toast.success(`Cliente ${clientData.name} ${clientData.last_name} encontrado.`)

          if (responseData.found_open_order) {
            if (hasOpenOrder) hasOpenOrder.value = true
            if (openOrderData) openOrderData.value = responseData.order
            if (openOrderData?.value?.currency && selectedDisplayCurrency) {
              selectedDisplayCurrency.value = openOrderData.value.currency.toUpperCase()
            }
          } else {
            if (hasOpenOrder) hasOpenOrder.value = false
            if (openOrderData) openOrderData.value = null
            const order = typeof addOrden === 'function' ? await addOrden(clientData.id) : null
            if (order && pendingQuotationProducts?.value?.length > 0) {
              await handleAddQuotationProducts(pendingQuotationProducts.value)
              pendingQuotationProducts.value = []
            }
          }
        }
        return true
      }
    } catch (error) {
      console.error('Error al verificar cliente:', error)
      toast.error('Error al verificar el cliente.')
      return false
    }
  }

  return {
    clientIdentification,
    companies,
    newClientFormData,
    newClientFormErrors,
    consultAllcomapanies,
    clearFormErrors,
    limpiarDatosFormulario,
    handleCloseRegisterModal,
    handleSaveNewClient,
    handleEditCliente,
    verifyClient,
  }
}
