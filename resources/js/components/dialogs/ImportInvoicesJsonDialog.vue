<script setup>
import { ref, reactive, computed, watch, nextTick, onUnmounted } from 'vue'
import axios from '@axios'
import Swal from 'sweetalert2'
import { toast } from '@/plugins/sweetalert'
import InvoicePdfSidePanel from '@/pages/invoice/components/InvoicePdfSidePanel.vue'
import InvoicePhotoPreviewDialog from '@/components/InvoicePhotoPreviewDialog.vue'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  initialMode: {
    type: String,
    default: 'json',
    validator: value => ['json', 'document'].includes(value),
  },
  initialFiles: {
    type: Array,
    default: () => [],
  },
  autoAnalyze: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'imported'])

const inputMode = ref(props.initialMode || 'json')
const jsonFile = ref(null)
const docFiles = ref([])
const isAnalyzing = ref(false)
const isImporting = ref(false)
const errorMessage = ref('')
const warnings = ref([])
const aiWarnings = ref([])
const modelUsed = ref('')
const tempDocuments = ref([])
const activePreviewUrl = ref('')
const activePreviewMime = ref('')
const isLoadingPreview = ref(false)
const isFullscreenPreviewOpen = ref(false)
const previewBlobCache = new Map()

const suppliers = ref([])
const invoices = ref([])
const expandedPanels = ref([0])
const importResult = ref(null)

const searchResultsByRow = reactive({})
const searchingRowKey = ref('')
const scanningRowKey = ref('')
const scanInputs = reactive({})
const barcodeInputRefs = new Map()
let searchTimer = null

const options = reactive({
  dry_run: true,
  skip_duplicates: true,
})

const dialogOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const selectedFile = computed(() => {
  if (!jsonFile.value) return null
  return Array.isArray(jsonFile.value) ? (jsonFile.value[0] || null) : jsonFile.value
})

const selectedDocFiles = computed(() => {
  if (!docFiles.value) return []
  return Array.isArray(docFiles.value) ? docFiles.value.filter(Boolean) : [docFiles.value]
})

const currencySymbol = currency => {
  if (currency === 'USD') return '$'
  if (currency === 'COP') return 'COP'
  return 'Bs'
}

const activeInvoices = computed(() => {
  if (options.skip_duplicates) {
    return invoices.value.filter(inv => !inv.is_duplicate)
  }
  return invoices.value
})

const reviewCounters = computed(() => {
  let totalInvoices = invoices.value.length
  let duplicates = 0
  let missingSupplier = 0
  let totalItems = 0
  let linkedItems = 0
  let createReady = 0
  let pendingResolve = 0

  for (const inv of invoices.value) {
    if (inv.is_duplicate) duplicates++
    if (!inv.is_duplicate && !inv.supplier_id) missingSupplier++

    if (options.skip_duplicates && inv.is_duplicate) continue

    for (const item of inv.items || []) {
      totalItems++
      if (item.mode === 'link') {
        if (item.product_id) {
          linkedItems++
        } else {
          pendingResolve++
        }
      } else {
        const hasBarcode = Boolean(String(item.new_barcode || '').trim())
        const hasName = Boolean(String(item.new_name || '').trim())
        if (hasBarcode && hasName) {
          createReady++
        } else {
          pendingResolve++
        }
      }
    }
  }

  return {
    totalInvoices,
    duplicates,
    missingSupplier,
    totalItems,
    linkedItems,
    createReady,
    pendingResolve,
  }
})

const summaryCards = computed(() => [
  { key: 'invoices', label: 'Facturas', value: reviewCounters.value.totalInvoices, color: 'primary' },
  { key: 'linked', label: 'Enlazados', value: reviewCounters.value.linkedItems, color: 'success' },
  { key: 'create', label: 'Nuevos listos', value: reviewCounters.value.createReady, color: 'info' },
  {
    key: 'pending',
    label: 'Por resolver / código',
    value: reviewCounters.value.pendingResolve,
    color: reviewCounters.value.pendingResolve > 0 ? 'warning' : 'secondary',
  },
  {
    key: 'duplicates',
    label: 'Duplicadas',
    value: reviewCounters.value.duplicates,
    color: reviewCounters.value.duplicates > 0 ? 'error' : 'secondary',
  },
])

const canAnalyze = computed(() => Boolean(selectedFile.value) && !isAnalyzing.value && !isImporting.value)
const canAnalyzeDocuments = computed(() => (
  selectedDocFiles.value.length > 0
  && selectedDocFiles.value.length <= 5
  && !isAnalyzing.value
  && !isImporting.value
))
const blockingReasons = computed(() => {
  const reasons = []
  if (invoices.value.length > 0 && activeInvoices.value.length === 0) {
    reasons.push('Todas las facturas del archivo ya existen en la base de datos.')
  }
  if (reviewCounters.value.missingSupplier > 0) {
    reasons.push(`Falta seleccionar proveedor en ${reviewCounters.value.missingSupplier} factura(s).`)
  }
  if (reviewCounters.value.pendingResolve > 0) {
    reasons.push(`Falta enlazar o asignar código de barras en ${reviewCounters.value.pendingResolve} renglón(es).`)
  }
  return reasons
})

const canExecute = computed(() => (
  activeInvoices.value.length > 0
  && reviewCounters.value.missingSupplier === 0
  && reviewCounters.value.pendingResolve === 0
  && !isAnalyzing.value
  && !isImporting.value
))

const resultRows = computed(() => {
  const stats = importResult.value?.stats
  if (!stats) return []

  const labels = {
    invoices_processed: 'Facturas procesadas',
    invoices_created: 'Facturas creadas',
    skipped_duplicates: 'Omitidas por duplicado',
    products_linked: 'Renglones enlazados a inventario',
    products_created: 'Productos nuevos creados',
    details_created: 'Renglones guardados',
  }

  return Object.entries(stats).map(([key, value]) => ({
    key,
    label: labels[key] || key,
    value: Number(value || 0).toLocaleString('es-VE'),
  }))
})

const formatAmount = (val, decimals = 2) => Number(val || 0).toLocaleString('es-VE', {
  minimumFractionDigits: decimals,
  maximumFractionDigits: decimals,
})

const setBarcodeInputRef = (rowKey, el) => {
  if (el) {
    barcodeInputRefs.set(rowKey, el)
  } else {
    barcodeInputRefs.delete(rowKey)
  }
}

const revokePreviewBlobs = () => {
  for (const entry of previewBlobCache.values()) {
    URL.revokeObjectURL(entry.blobUrl)
  }
  previewBlobCache.clear()
  activePreviewUrl.value = ''
  activePreviewMime.value = ''
}

const resetState = () => {
  invoices.value = []
  suppliers.value = []
  warnings.value = []
  aiWarnings.value = []
  modelUsed.value = ''
  tempDocuments.value = []
  importResult.value = null
  errorMessage.value = ''
  expandedPanels.value = [0]
  revokePreviewBlobs()
}

const onFileChange = () => {
  resetState()
}

const openDocumentPreview = async invoice => {
  const url = invoice?.preview_url
  if (!url) return

  if (previewBlobCache.has(url)) {
    const cached = previewBlobCache.get(url)
    activePreviewUrl.value = cached.blobUrl
    activePreviewMime.value = cached.mimeType
    return
  }

  isLoadingPreview.value = true
  try {
    // Remover prefijo /api si axios ya lo incluye en baseURL
    const requestUrl = url.startsWith('/api/') ? url.slice(4) : url
    const { data, headers } = await axios.get(requestUrl, { responseType: 'blob' })
    const mimeType = headers?.['content-type'] || data?.type || (url.toLowerCase().endsWith('.pdf') ? 'application/pdf' : 'image/jpeg')
    const blobUrl = URL.createObjectURL(data)
    previewBlobCache.set(url, { blobUrl, mimeType })
    activePreviewUrl.value = blobUrl
    activePreviewMime.value = mimeType
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo cargar la vista previa del documento.')
  } finally {
    isLoadingPreview.value = false
  }
}

const getRowProductOptions = item => {
  const map = new Map()
  if (item.selected_product && item.selected_product.id) {
    map.set(item.selected_product.id, item.selected_product)
  }
  for (const candidate of item.candidates || []) {
    if (candidate && candidate.id) {
      map.set(candidate.id, candidate)
    }
  }
  for (const searched of searchResultsByRow[item.row_key] || []) {
    if (searched && searched.id) {
      map.set(searched.id, searched)
    }
  }
  return Array.from(map.values())
}

const isItemResolved = item => {
  if (item.mode === 'link') return Boolean(item.product_id)
  return Boolean(String(item.new_barcode || '').trim() && String(item.new_name || '').trim())
}

const getItemStatusChip = item => {
  if (item.mode === 'create') {
    const ready = Boolean(String(item.new_barcode || '').trim())
    return {
      color: ready ? 'info' : 'warning',
      text: ready ? 'Crear nuevo' : 'Falta código',
    }
  }

  if (!item.product_id) {
    return { color: 'warning', text: 'Sin enlazar' }
  }
  if (item.match_status === 'review') {
    return { color: 'warning', text: `Revisar (${item.match_score}%)` }
  }
  return { color: 'success', text: 'Enlazado' }
}

const onSelectProduct = (item, productId) => {
  item.product_id = productId || null
  if (!productId) {
    item.selected_product = null
    return
  }

  const found = getRowProductOptions(item).find(p => p.id === productId) || null
  item.selected_product = found
  item.match_status = 'matched'
  item.mode = 'link'
}

const onSearchProducts = (rowKey, term) => {
  if (searchTimer) clearTimeout(searchTimer)
  const q = String(term || '').trim()
  if (q.length < 2) return

  searchTimer = setTimeout(async () => {
    searchingRowKey.value = rowKey
    try {
      const { data } = await axios.get('/configuration/data-import/ensalud/invoices/search-products', {
        params: { q, limit: 20 },
      })
      const payload = data?.data || data
      searchResultsByRow[rowKey] = payload?.products || []
    } catch {
      // Silenciar errores transitorios de búsqueda
    } finally {
      searchingRowKey.value = ''
    }
  }, 260)
}

const focusNextPendingBarcode = currentRowKey => {
  const flatItems = []
  for (const inv of activeInvoices.value) {
    for (const item of inv.items || []) {
      flatItems.push(item)
    }
  }

  const currentIdx = flatItems.findIndex(i => i.row_key === currentRowKey)
  const nextItem = flatItems.slice(currentIdx + 1).find(i => !isItemResolved(i))
  if (!nextItem) return

  nextTick(() => {
    const componentRef = barcodeInputRefs.get(nextItem.row_key)
    const input = componentRef?.$el?.querySelector('input')
    if (input) input.focus()
  })
}

const scanBarcodeForRow = async item => {
  const code = String(scanInputs[item.row_key] ?? item.new_barcode ?? '').trim()
  if (!code) {
    toast.warning('Escanea o escribe un código de barras primero.')
    return
  }

  scanningRowKey.value = item.row_key
  try {
    const { data } = await axios.get('/configuration/data-import/ensalud/invoices/lookup-barcode', {
      params: { barcode: code },
    })
    const payload = data?.data || data
    const lookup = payload?.lookup || {}

    if (lookup.found && lookup.source === 'inventory' && lookup.product) {
      item.mode = 'link'
      item.product_id = lookup.product.id
      item.selected_product = lookup.product
      item.match_status = 'matched'
      item.candidates = [lookup.product, ...(item.candidates || []).filter(c => c.id !== lookup.product.id)]
      scanInputs[item.row_key] = ''
      toast.success(`Enlazado a inventario: ${lookup.product.name}`)
      focusNextPendingBarcode(item.row_key)
      return
    }

    item.mode = 'create'
    item.product_id = null
    item.new_barcode = code

    if (lookup.found && lookup.source === 'master' && lookup.product) {
      item.new_name = lookup.product.name || item.new_name
      item.new_active_ingredient = lookup.product.active_ingredient || ''
      item.barcode_source = 'master'
      toast.info(`Encontrado en Catálogo Maestro: ${item.new_name}. Listo para crear.`)
    } else {
      item.barcode_source = 'manual'
      toast.info(`Código ${code} asignado para crear producto nuevo.`)
    }

    scanInputs[item.row_key] = ''
    focusNextPendingBarcode(item.row_key)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error consultando el código de barras.')
  } finally {
    scanningRowKey.value = ''
  }
}

const analyzeJson = async () => {
  if (!selectedFile.value) return

  isAnalyzing.value = true
  errorMessage.value = ''
  importResult.value = null

  try {
    const formData = new FormData()
    formData.append('file', selectedFile.value)
    const { data } = await axios.post('/configuration/data-import/ensalud/invoices/preview', formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })

    const payload = data?.data || data
    invoices.value = payload?.invoices || []
    suppliers.value = payload?.suppliers || []
    warnings.value = payload?.warnings || []
    expandedPanels.value = invoices.value.length > 0 ? [0] : []

    toast.success('Facturas analizadas. Revisa los enlaces o escanea códigos de barras.')
  } catch (error) {
    resetState()
    errorMessage.value = error?.response?.data?.message || 'No se pudo analizar el archivo JSON.'
    toast.error(errorMessage.value)
  } finally {
    isAnalyzing.value = false
  }
}

const analyzeDocuments = async () => {
  if (!canAnalyzeDocuments.value) return

  isAnalyzing.value = true
  errorMessage.value = ''
  importResult.value = null
  revokePreviewBlobs()

  try {
    const formData = new FormData()
    for (const file of selectedDocFiles.value) {
      formData.append('files[]', file)
    }

    const { data } = await axios.post(
      '/configuration/data-import/ensalud/invoices/preview-document',
      formData,
      {
        headers: { 'Content-Type': 'multipart/form-data' },
        timeout: 180000,
      },
    )

    const payload = data?.data || data
    invoices.value = payload?.invoices || []
    suppliers.value = payload?.suppliers || []
    warnings.value = (payload?.warnings || []).filter(w => !(payload?.ai_warnings || []).includes(w))
    aiWarnings.value = payload?.ai_warnings || []
    modelUsed.value = payload?.model_used || ''
    tempDocuments.value = payload?.temp_documents || []
    expandedPanels.value = invoices.value.length > 0 ? [0] : []

    if (invoices.value[0]?.preview_url) {
      openDocumentPreview(invoices.value[0])
    }

    toast.success('Documento(s) analizados con IA. Revisa los montos y enlaces antes de importar.')
  } catch (error) {
    resetState()
    errorMessage.value = error?.response?.data?.message || 'No se pudo analizar el documento con IA.'
    toast.error(errorMessage.value)
  } finally {
    isAnalyzing.value = false
  }
}

const buildExecutePayload = () => ({
  dry_run: options.dry_run,
  skip_duplicates: options.skip_duplicates,
  invoices: activeInvoices.value.map(inv => ({
    supplier_id: inv.supplier_id,
    invoice_number: inv.invoice_number,
    control_number: inv.control_number,
    created_invoice_date: inv.created_invoice_date,
    received_date: inv.received_date || inv.created_invoice_date,
    exp_date: inv.exp_date,
    payment_date: inv.payment_date,
    currency: inv.currency || 'Bs',
    exchange_rate: Number(inv.exchange_rate || 0),
    temp_file_token: inv.temp_file_token || null,
    exempt_amount: Number(inv.exempt_amount || 0),
    taxable_base: Number(inv.taxable_base || 0),
    tax_amount: Number(inv.tax_amount || 0),
    total_amount: Number(inv.total_amount),
    total_usd: Number(inv.total_usd || 0),
    items: (inv.items || []).map(item => ({
      mode: item.mode,
      product_id: item.mode === 'link' ? item.product_id : null,
      new_barcode: item.mode === 'create' ? String(item.new_barcode || '').trim() : null,
      new_name: item.mode === 'create' ? String(item.new_name || '').trim() : null,
      new_active_ingredient: item.mode === 'create' ? String(item.new_active_ingredient || '').trim() : null,
      quantity: Number(item.quantity),
      unit_cost_bs: Number(item.unit_cost_bs),
      total_cost_bs: Number(item.total_cost_bs),
      lot_number: item.lot_number || null,
      expiration_date: item.expiration_date || null,
      tax_enabled: Boolean(item.tax_enabled),
    })),
  })),
})

const executeImport = async () => {
  if (!canExecute.value) return

  if (!options.dry_run) {
    const confirmation = await Swal.fire({
      title: 'Importar facturas',
      text: `Se crearán ${activeInvoices.value.length} facturas en estado pendiente y ${reviewCounters.value.createReady} productos nuevos.`,
      icon: 'warning',
      showCancelButton: true,
      confirmButtonText: 'Sí, importar ahora',
      cancelButtonText: 'Cancelar',
    })
    if (!confirmation.isConfirmed) return
  }

  isImporting.value = true
  errorMessage.value = ''

  try {
    const { data } = await axios.post('/configuration/data-import/ensalud/invoices/execute', buildExecutePayload())
    const payload = data?.data || data
    importResult.value = payload
    toast.success(payload?.message || 'Facturas importadas con éxito.')
    if (!options.dry_run) {
      emit('imported', payload)
    }
  } catch (error) {
    errorMessage.value = error?.response?.data?.message || 'Ocurrió un error al importar las facturas.'
    toast.error(errorMessage.value)
  } finally {
    isImporting.value = false
  }
}

watch(dialogOpen, open => {
  if (!open) {
    revokePreviewBlobs()
    return
  }

  errorMessage.value = ''
  inputMode.value = props.initialMode || 'json'

  if (inputMode.value === 'document' && Array.isArray(props.initialFiles) && props.initialFiles.length > 0) {
    docFiles.value = [...props.initialFiles]
    if (props.autoAnalyze) {
      nextTick(() => {
        analyzeDocuments()
      })
    }
  }
})

watch(inputMode, () => {
  resetState()
})

onUnmounted(() => {
  if (searchTimer) clearTimeout(searchTimer)
  revokePreviewBlobs()
})
</script>

<template>
  <VDialog
    v-model="dialogOpen"
    max-width="1440"
    persistent
    scrollable
  >
    <VCard>
      <VCardItem>
        <VCardTitle class="text-h5">
          Importar facturas de compra
        </VCardTitle>
        <VCardSubtitle>
          Sube la foto o PDF para extraer encabezado y renglones con IA, o carga un JSON; luego enlaza con tu inventario o escanea códigos.
        </VCardSubtitle>
        <template #append>
          <div class="d-flex align-center gap-2">
            <VChip
              v-if="modelUsed"
              size="x-small"
              color="secondary"
              variant="tonal"
              prepend-icon="tabler-sparkles"
            >
              {{ modelUsed }}
            </VChip>
            <VBtn
              icon="tabler-x"
              variant="text"
              :disabled="isAnalyzing || isImporting"
              @click="dialogOpen = false"
            />
          </div>
        </template>
      </VCardItem>

      <VDivider />

      <VCardText>
        <VTabs
          v-model="inputMode"
          color="primary"
          class="mb-4"
        >
          <VTab value="document" prepend-icon="tabler-sparkles">
            Subir Foto / PDF (IA)
          </VTab>
          <VTab value="json" prepend-icon="tabler-file-code">
            Subir JSON
          </VTab>
        </VTabs>

        <VRow v-if="inputMode === 'document'" class="align-center mb-2">
          <VCol cols="12" md="8">
            <VFileInput
              v-model="docFiles"
              label="Foto o PDF de factura (hasta 5 archivos, máx. 10 MB c/u)"
              accept=".pdf,application/pdf,image/jpeg,image/png,image/webp"
              prepend-icon="tabler-file-type-pdf"
              variant="outlined"
              density="compact"
              multiple
              chips
              show-size
              clearable
              hide-details
              :disabled="isAnalyzing || isImporting"
              @update:model-value="onFileChange"
            />
          </VCol>
          <VCol cols="12" md="4">
            <VBtn
              color="primary"
              variant="flat"
              block
              prepend-icon="tabler-sparkles"
              :loading="isAnalyzing"
              :disabled="!canAnalyzeDocuments"
              @click="analyzeDocuments"
            >
              Analizar con IA
            </VBtn>
          </VCol>
        </VRow>

        <VRow v-else class="align-center mb-2">
          <VCol cols="12" md="8">
            <VFileInput
              v-model="jsonFile"
              label="Archivo de facturas (.json)"
              accept=".json,application/json"
              prepend-icon="tabler-file-code"
              variant="outlined"
              density="compact"
              show-size
              clearable
              hide-details
              :disabled="isAnalyzing || isImporting"
              @update:model-value="onFileChange"
            />
          </VCol>
          <VCol cols="12" md="4">
            <VBtn
              color="primary"
              variant="outlined"
              block
              :loading="isAnalyzing"
              :disabled="!canAnalyze"
              @click="analyzeJson"
            >
              Analizar facturas
            </VBtn>
          </VCol>
        </VRow>

        <VAlert
          v-if="errorMessage"
          type="error"
          variant="tonal"
          class="my-3"
          closable
          @click:close="errorMessage = ''"
        >
          {{ errorMessage }}
        </VAlert>

        <div v-if="isAnalyzing" class="mt-4">
          <VProgressLinear
            indeterminate
            color="primary"
            class="mb-2"
          />
          <div v-if="inputMode === 'document'" class="text-body-2 text-medium-emphasis mb-2">
            Analizando factura con IA... Esto puede tardar entre 15 y 60 segundos según la cantidad de renglones y páginas.
          </div>
          <VSkeletonLoader type="article, table-row@6" />
        </div>

        <template v-else-if="invoices.length">
          <VRow class="my-3">
            <VCol
              v-for="card in summaryCards"
              :key="card.key"
              cols="6"
              sm="4"
              md="2"
            >
              <VCard variant="tonal" :color="card.color">
                <VCardText class="py-3 text-center">
                  <div class="text-caption">{{ card.label }}</div>
                  <div class="text-h6 font-weight-bold">{{ card.value }}</div>
                </VCardText>
              </VCard>
            </VCol>
          </VRow>

          <VAlert
            v-if="aiWarnings.length"
            type="warning"
            variant="tonal"
            class="mb-4"
          >
            <div class="font-weight-medium mb-1">Verificaciones de IA (revisar antes de confirmar):</div>
            <ul class="pl-4 mb-0">
              <li v-for="(warn, idx) in aiWarnings" :key="`ai-${idx}`">{{ warn }}</li>
            </ul>
          </VAlert>

          <VAlert
            v-if="warnings.length"
            type="info"
            variant="tonal"
            class="mb-4"
          >
            <div class="font-weight-medium mb-1">Observaciones detectadas:</div>
            <ul class="pl-4 mb-0">
              <li v-for="(warn, idx) in warnings" :key="idx">{{ warn }}</li>
            </ul>
          </VAlert>

          <VRow>
            <VCol cols="12" :lg="activePreviewUrl ? 8 : 12">
              <VExpansionPanels
                v-model="expandedPanels"
                multiple
                variant="accordion"
                class="mb-4"
              >
                <VExpansionPanel
                  v-for="(invoice, invIdx) in invoices"
                  :key="invoice.invoice_key"
                  :value="invIdx"
                >
                  <VExpansionPanelTitle>
                    <div class="d-flex flex-wrap align-center gap-3 w-100 pr-4">
                      <span class="font-weight-bold">Factura #{{ invoice.invoice_number }}</span>
                      <VChip size="small" color="secondary" variant="tonal">
                        {{ invoice.created_invoice_date }}
                      </VChip>
                      <VChip size="small" color="info" variant="tonal">
                        Pago: {{ invoice.payment_date }}
                      </VChip>
                      <VChip size="small" color="primary" variant="tonal">
                        {{ currencySymbol(invoice.currency) }} {{ formatAmount(invoice.total_amount) }}
                        <template v-if="invoice.currency !== 'USD'"> (Ref: ${{ formatAmount(invoice.total_usd) }})</template>
                      </VChip>
                      <VBtn
                        v-if="invoice.preview_url"
                        size="x-small"
                        variant="tonal"
                        color="primary"
                        prepend-icon="tabler-eye"
                        :loading="isLoadingPreview"
                        @click.stop="openDocumentPreview(invoice)"
                      >
                        Ver documento
                      </VBtn>
                      <VChip
                        v-if="invoice.is_duplicate"
                        size="small"
                        color="error"
                        variant="flat"
                      >
                        Ya existe en BD
                      </VChip>
                      <VChip
                        v-else-if="!invoice.supplier_id"
                        size="small"
                        color="warning"
                        variant="flat"
                      >
                        Falta proveedor
                      </VChip>
                    </div>
                  </VExpansionPanelTitle>

                  <VExpansionPanelText>
                    <VRow class="mb-3 pt-2">
                      <VCol cols="12" md="4">
                        <VAutocomplete
                          v-model="invoice.supplier_id"
                          :items="suppliers"
                          item-title="label"
                          item-value="id"
                          label="Proveedor"
                          variant="outlined"
                          density="compact"
                          hide-details
                        />
                      </VCol>
                      <VCol cols="6" md="2">
                        <VTextField
                          v-model="invoice.control_number"
                          label="Nº Control"
                          variant="outlined"
                          density="compact"
                          hide-details
                        />
                      </VCol>
                      <VCol cols="6" md="2">
                        <VTextField
                          v-model="invoice.created_invoice_date"
                          type="date"
                          label="Fecha emisión"
                          variant="outlined"
                          density="compact"
                          hide-details
                        />
                      </VCol>
                      <VCol cols="6" md="2">
                        <VTextField
                          v-model="invoice.payment_date"
                          type="date"
                          label="Fecha pago (+1 mes)"
                          variant="outlined"
                          density="compact"
                          hide-details
                          @update:model-value="invoice.exp_date = invoice.payment_date"
                        />
                      </VCol>
                      <VCol cols="6" md="2">
                        <VTextField
                          v-model.number="invoice.exchange_rate"
                          type="number"
                          step="0.0001"
                          :label="invoice.currency === 'USD' ? 'Tasa (USD=1)' : `Tasa (${currencySymbol(invoice.currency)}/$)`"
                          :disabled="invoice.currency === 'USD'"
                          variant="outlined"
                          density="compact"
                          hide-details
                        />
                      </VCol>
                    </VRow>

                    <VTable density="compact">
                      <thead>
                        <tr>
                          <th>Producto en factura</th>
                          <th class="text-right">Cant</th>
                          <th class="text-right">Costo {{ currencySymbol(invoice.currency) }}</th>
                          <th>Estado</th>
                          <th>Escanear código de barra</th>
                          <th>Enlazar a inventario / Crear nuevo</th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr v-for="item in invoice.items" :key="item.row_key">
                          <td>
                            <div class="font-weight-medium">{{ item.description }}</div>
                            <div class="text-caption text-medium-emphasis">
                              Cód: {{ item.supplier_code || 'N/A' }} | Lote: {{ item.lot_number || 'N/A' }} | Venc: {{ item.expiration_date || 'N/A' }}
                            </div>
                          </td>
                          <td class="text-right">{{ item.quantity }}</td>
                          <td class="text-right">
                            <div>{{ currencySymbol(invoice.currency) }} {{ formatAmount(item.unit_cost_bs) }}</div>
                            <div v-if="invoice.currency !== 'USD'" class="text-caption text-medium-emphasis">${{ formatAmount(item.unit_cost_usd_ref) }}</div>
                          </td>
                          <td>
                            <VChip
                              size="small"
                              :color="getItemStatusChip(item).color"
                              variant="tonal"
                            >
                              {{ getItemStatusChip(item).text }}
                            </VChip>
                          </td>
                          <td>
                            <VTextField
                              :ref="el => setBarcodeInputRef(item.row_key, el)"
                              v-model="scanInputs[item.row_key]"
                              placeholder="Escanear + Enter"
                              variant="outlined"
                              density="compact"
                              hide-details
                              :loading="scanningRowKey === item.row_key"
                              @keydown.enter.prevent="scanBarcodeForRow(item)"
                            >
                              <template #append-inner>
                                <VBtn
                                  icon="tabler-barcode"
                                  size="x-small"
                                  variant="text"
                                  @click="scanBarcodeForRow(item)"
                                />
                              </template>
                            </VTextField>
                          </td>
                          <td>
                            <div class="d-flex flex-column gap-2 py-1">
                              <div class="d-flex align-center gap-2">
                                <VBtnToggle
                                  v-model="item.mode"
                                  mandatory
                                  density="compact"
                                  color="primary"
                                  variant="outlined"
                                >
                                  <VBtn value="link" size="x-small">Inventario</VBtn>
                                  <VBtn value="create" size="x-small">Crear nuevo</VBtn>
                                </VBtnToggle>
                              </div>

                              <VAutocomplete
                                v-if="item.mode === 'link'"
                                :model-value="item.product_id"
                                :items="getRowProductOptions(item)"
                                item-title="label"
                                item-value="id"
                                placeholder="Buscar en tu inventario..."
                                variant="outlined"
                                density="compact"
                                clearable
                                hide-details
                                no-filter
                                :loading="searchingRowKey === item.row_key"
                                @update:search="val => onSearchProducts(item.row_key, val)"
                                @update:model-value="val => onSelectProduct(item, val)"
                              />

                              <VRow v-else dense>
                                <VCol cols="5">
                                  <VTextField
                                    v-model="item.new_barcode"
                                    label="Código de barras *"
                                    variant="outlined"
                                    density="compact"
                                    hide-details
                                  />
                                </VCol>
                                <VCol cols="7">
                                  <VTextField
                                    v-model="item.new_name"
                                    label="Nombre del producto *"
                                    variant="outlined"
                                    density="compact"
                                    hide-details
                                  />
                                </VCol>
                              </VRow>
                            </div>
                          </td>
                        </tr>
                      </tbody>
                    </VTable>
                  </VExpansionPanelText>
                </VExpansionPanel>
              </VExpansionPanels>
            </VCol>

            <VCol v-if="activePreviewUrl" cols="12" lg="4">
              <InvoicePdfSidePanel
                :preview-image-url="activePreviewUrl"
                :mime-type="activePreviewMime"
                @open-modal="isFullscreenPreviewOpen = true"
                @close="activePreviewUrl = ''; activePreviewMime = ''"
              />
            </VCol>
          </VRow>

          <VCard variant="outlined" class="mb-4">
            <VCardText class="d-flex flex-wrap align-center justify-space-between gap-4">
              <div class="d-flex flex-wrap gap-6">
                <VSwitch
                  v-model="options.dry_run"
                  color="warning"
                  label="Simulación (Dry-run, no escribe en BD)"
                  hide-details
                />
                <VSwitch
                  v-model="options.skip_duplicates"
                  color="primary"
                  label="Omitir facturas duplicadas"
                  hide-details
                />
              </div>

              <VBtn
                color="primary"
                size="large"
                :loading="isImporting"
                :disabled="!canExecute"
                @click="executeImport"
              >
                {{ options.dry_run ? 'Simular importación' : 'Importar facturas' }}
              </VBtn>
            </VCardText>

            <VAlert
              v-if="blockingReasons.length"
              type="warning"
              variant="tonal"
              density="compact"
              class="mx-4 mb-4"
            >
              Para habilitar el botón: {{ blockingReasons.join(' ') }}
            </VAlert>
          </VCard>
        </template>

        <VCard v-else variant="outlined" class="mt-4">
          <VCardText class="text-center py-8 text-medium-emphasis">
            <VIcon icon="tabler-file-invoice" size="42" class="mb-2" />
            <div class="text-subtitle-1 font-weight-medium">Sin archivo de facturas cargado</div>
            <div class="text-body-2">
              {{ inputMode === 'document'
                ? 'Sube una foto o PDF de la factura para extraer automáticamente sus datos y renglones con IA.'
                : 'Selecciona el JSON de facturas para previsualizar, escanear códigos y enlazar productos.' }}
            </div>
          </VCardText>
        </VCard>

        <VCard v-if="importResult" variant="outlined" class="mt-4">
          <VCardItem>
            <VCardTitle>
              {{ importResult.dry_run ? 'Resultado de simulación' : 'Resultado de importación' }}
            </VCardTitle>
            <VCardSubtitle>{{ importResult.message }}</VCardSubtitle>
          </VCardItem>
          <VDivider />
          <VTable density="compact">
            <thead>
              <tr>
                <th>Métrica</th>
                <th class="text-right">Total</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in resultRows" :key="row.key">
                <td>{{ row.label }}</td>
                <td class="text-right font-weight-medium">{{ row.value }}</td>
              </tr>
            </tbody>
          </VTable>
        </VCard>
      </VCardText>
    </VCard>

    <InvoicePhotoPreviewDialog
      v-model="isFullscreenPreviewOpen"
      :preview-image-url="activePreviewUrl"
    />
  </VDialog>
</template>
