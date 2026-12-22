<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'

const props = defineProps({
  tenants: {
    type: Array,
    default: () => [],
  },
  sellers: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['updated'])

const activeSubTab = ref('invoices')

// Listado de facturas
const invoices = ref([])
const isLoadingInvoices = ref(false)
const invoiceFilters = reactive({
  search: '',
  tenant_id: null,
  seller_id: null,
  status: null,
  due_from: '',
  due_to: '',
})

// Listado de historial de pagos
const payments = ref([])
const isLoadingPayments = ref(false)
const paymentFilters = reactive({
  search: '',
  tenant_id: null,
  saas_invoice_id: '',
  seller_id: null,
  status: null,
})

// Emitir factura (manual o desde suscripción)
const isCreateDialogOpen = ref(false)
const createMode = ref('subscription')
const isSavingInvoice = ref(false)
const invoiceErrors = ref({})
const invoiceForm = reactive({
  tenant_id: '',
  seller_id: null,
  period_start: '',
  period_end: '',
  due_date: '',
  subtotal_usd: 30,
  discount_usd: 0,
  notes: '',
})

// Anulación de factura
const isVoidDialogOpen = ref(false)
const isVoiding = ref(false)
const voidTarget = ref(null)
const voidReason = ref('')

// Registro de abono parcial/total con comprobante
const isPayDialogOpen = ref(false)
const isSavingPayment = ref(false)
const payTarget = ref(null)
const payErrors = ref({})
const proofFile = ref(null)
const payForm = reactive({
  amount_usd: 0,
  currency: 'USD',
  exchange_rate: 1,
  amount_paid_currency: 0,
  payment_method: 'transfer',
  reference_number: '',
  paid_at: new Date().toISOString().slice(0, 10),
  auto_approve: true,
  renew_subscription: true,
  notes: '',
})

// Preview de comprobante
const isProofPreviewOpen = ref(false)
const proofPreviewUrl = ref('')
const proofPreviewTitle = ref('')

const recalculatingId = ref(null)

const statusOptions = [
  { title: 'Pendiente', value: 'pending' },
  { title: 'Abono Parcial', value: 'partial' },
  { title: 'Pagada', value: 'paid' },
  { title: 'Vencida', value: 'overdue' },
  { title: 'Anulada', value: 'voided' },
]

const paymentStatusOptions = [
  { title: 'Aprobado', value: 'approved' },
  { title: 'Pendiente', value: 'pending' },
  { title: 'Rechazado', value: 'rejected' },
]

const paymentMethodOptions = [
  { title: 'Transferencia', value: 'transfer' },
  { title: 'Zelle', value: 'zelle' },
  { title: 'Binance / USDT', value: 'binance' },
  { title: 'Pago Móvil', value: 'pago_movil' },
  { title: 'Efectivo', value: 'cash' },
  { title: 'Otro', value: 'other' },
]

const invoiceHeaders = [
  { title: 'Factura', key: 'invoice_number', sortable: true },
  { title: 'Cliente', key: 'company_name', sortable: true },
  { title: 'Vendedor', key: 'seller_name', sortable: false },
  { title: 'Vencimiento', key: 'due_date', sortable: true },
  { title: 'Total', key: 'total_usd', align: 'end', sortable: true },
  { title: 'Pagado', key: 'paid_usd', align: 'end', sortable: true },
  { title: 'Saldo', key: 'balance_usd', align: 'end', sortable: true },
  { title: 'Estado', key: 'status', align: 'center', sortable: false },
  { title: 'Acciones', key: 'actions', align: 'end', sortable: false },
]

const paymentHeaders = [
  { title: 'Recibo', key: 'receipt_number', sortable: true },
  { title: 'Factura', key: 'invoice_number', sortable: false },
  { title: 'Cliente', key: 'company_name', sortable: false },
  { title: 'Fecha Pago', key: 'paid_at', sortable: true },
  { title: 'Método / Ref.', key: 'payment_method', sortable: false },
  { title: 'Monto USD', key: 'amount_usd', align: 'end', sortable: true },
  { title: 'Estado', key: 'status', align: 'center', sortable: false },
  { title: 'Comprobante', key: 'proof_url', align: 'center', sortable: false },
]

const billableTenants = computed(() =>
  props.tenants
    .filter(t => !(t.is_orphan ?? t.raw?.is_orphan) && !(t.is_master ?? t.raw?.is_master))
    .map(t => ({
      title: `${t.company_name || t.id} (${t.id})`,
      value: t.id,
      monthly_price: Number(t.monthly_price ?? 30),
      seller_id: t.seller_id ?? null,
    })),
)

const sellerSelectItems = computed(() =>
  props.sellers.map(s => ({
    title: `${s.name} (${s.code})`,
    value: s.id,
  })),
)

const isPdfProof = computed(() =>
  String(proofPreviewUrl.value || '').toLowerCase().endsWith('.pdf'),
)

const formatUsd = (val) =>
  `$${Number(val || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`

const formatDateTime = (iso) => {
  if (!iso) return '—'
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  return date.toLocaleString('es-ES', { dateStyle: 'short', timeStyle: 'short' })
}

const getPaymentStatusColor = (status) => {
  if (status === 'approved') return 'success'
  if (status === 'rejected') return 'error'
  return 'warning'
}

const getPaymentStatusLabel = (status) => {
  if (status === 'approved') return 'Aprobado'
  if (status === 'rejected') return 'Rechazado'
  return 'Pendiente'
}

const canReceivePayment = (invoice) =>
  ['pending', 'partial', 'overdue'].includes(String(invoice?.status || ''))

const fetchInvoices = async () => {
  isLoadingInvoices.value = true
  try {
    const params = {
      per_page: 50,
      search: invoiceFilters.search || undefined,
      tenant_id: invoiceFilters.tenant_id || undefined,
      seller_id: invoiceFilters.seller_id || undefined,
      status: invoiceFilters.status || undefined,
      due_from: invoiceFilters.due_from || undefined,
      due_to: invoiceFilters.due_to || undefined,
    }
    const { data } = await axios.get('/central/saas/invoices', { params })
    invoices.value = data?.data || []
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar facturas SaaS.')
  } finally {
    isLoadingInvoices.value = false
  }
}

const fetchPayments = async () => {
  isLoadingPayments.value = true
  try {
    const params = {
      per_page: 50,
      search: paymentFilters.search || undefined,
      tenant_id: paymentFilters.tenant_id || undefined,
      saas_invoice_id: paymentFilters.saas_invoice_id || undefined,
      seller_id: paymentFilters.seller_id || undefined,
      status: paymentFilters.status || undefined,
    }
    const { data } = await axios.get('/central/saas/invoices/payments', { params })
    payments.value = data?.data || []
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar historial de pagos.')
  } finally {
    isLoadingPayments.value = false
  }
}

const openCreateDialog = (mode = 'subscription') => {
  createMode.value = mode
  invoiceErrors.value = {}
  Object.assign(invoiceForm, {
    tenant_id: '',
    seller_id: null,
    period_start: '',
    period_end: '',
    due_date: '',
    subtotal_usd: 30,
    discount_usd: 0,
    notes: '',
  })
  isCreateDialogOpen.value = true
}

const onInvoiceTenantChange = (tenantId) => {
  const found = billableTenants.value.find(t => t.value === tenantId)
  if (!found) return
  invoiceForm.subtotal_usd = found.monthly_price
  invoiceForm.seller_id = found.seller_id
}

const submitCreateInvoice = async () => {
  if (!invoiceForm.tenant_id) {
    toast.error('Selecciona el cliente (tenant) a facturar.')
    return
  }
  isSavingInvoice.value = true
  invoiceErrors.value = {}
  try {
    if (createMode.value === 'subscription') {
      await axios.post(`/central/saas/invoices/from-subscription/${invoiceForm.tenant_id}`, {
        period_start: invoiceForm.period_start || undefined,
        period_end: invoiceForm.period_end || undefined,
        due_date: invoiceForm.due_date || undefined,
        subtotal_usd: invoiceForm.subtotal_usd !== '' ? Number(invoiceForm.subtotal_usd) : undefined,
        discount_usd: Number(invoiceForm.discount_usd || 0),
        seller_id: invoiceForm.seller_id || undefined,
        notes: invoiceForm.notes || undefined,
      })
      toast.success('Factura generada desde suscripción exitosamente.')
    } else {
      await axios.post('/central/saas/invoices', {
        tenant_id: invoiceForm.tenant_id,
        seller_id: invoiceForm.seller_id || null,
        period_start: invoiceForm.period_start || null,
        period_end: invoiceForm.period_end || null,
        due_date: invoiceForm.due_date || null,
        subtotal_usd: Number(invoiceForm.subtotal_usd || 0),
        discount_usd: Number(invoiceForm.discount_usd || 0),
        notes: invoiceForm.notes || null,
      })
      toast.success('Factura emitida exitosamente.')
    }
    isCreateDialogOpen.value = false
    await fetchInvoices()
    emit('updated')
  } catch (error) {
    if (error?.response?.status === 422 && error?.response?.data?.errors) {
      invoiceErrors.value = error.response.data.errors
    }
    toast.error(error?.response?.data?.message || 'No se pudo emitir la factura.')
  } finally {
    isSavingInvoice.value = false
  }
}

const openVoidDialog = (invoice) => {
  voidTarget.value = invoice
  voidReason.value = ''
  isVoidDialogOpen.value = true
}

const submitVoidInvoice = async () => {
  if (!voidTarget.value) return
  isVoiding.value = true
  try {
    await axios.post(`/central/saas/invoices/${voidTarget.value.id}/void`, {
      reason: voidReason.value || null,
    })
    toast.success('Factura anulada exitosamente.')
    isVoidDialogOpen.value = false
    await fetchInvoices()
    emit('updated')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo anular la factura.')
  } finally {
    isVoiding.value = false
  }
}

const handleRecalculate = async (invoice) => {
  const confirmed = await confirmDialog({
    title: 'Recalcular saldos',
    text: `¿Recalcular paid_usd, balance_usd y estado de la factura ${invoice.invoice_number} (útil tras pagos aprobados por ruta legada)?`,
    confirmButtonText: 'Recalcular',
  })
  if (!confirmed) return

  recalculatingId.value = invoice.id
  try {
    await axios.post(`/central/saas/invoices/${invoice.id}/recalculate`)
    toast.success('Saldos de la factura recalculados.')
    await fetchInvoices()
    emit('updated')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo recalcular la factura.')
  } finally {
    recalculatingId.value = null
  }
}

const openPayDialog = (invoice) => {
  payTarget.value = invoice
  payErrors.value = {}
  proofFile.value = null
  Object.assign(payForm, {
    amount_usd: Number(invoice.balance_usd || invoice.total_usd || 0),
    currency: 'USD',
    exchange_rate: 1,
    amount_paid_currency: Number(invoice.balance_usd || invoice.total_usd || 0),
    payment_method: 'transfer',
    reference_number: '',
    paid_at: new Date().toISOString().slice(0, 10),
    auto_approve: true,
    renew_subscription: true,
    notes: '',
  })
  isPayDialogOpen.value = true
}

const submitInvoicePayment = async () => {
  if (!payTarget.value) return
  isSavingPayment.value = true
  payErrors.value = {}
  try {
    const fd = new FormData()
    fd.append('amount_usd', String(Number(payForm.amount_usd || 0)))
    fd.append('currency', payForm.currency || 'USD')
    fd.append('exchange_rate', String(Number(payForm.exchange_rate || 1)))
    fd.append('amount_paid_currency', String(Number(payForm.amount_paid_currency || payForm.amount_usd || 0)))
    fd.append('payment_method', payForm.payment_method || 'transfer')
    if (payForm.reference_number) fd.append('reference_number', payForm.reference_number)
    if (payForm.paid_at) fd.append('paid_at', payForm.paid_at)
    fd.append('auto_approve', payForm.auto_approve ? '1' : '0')
    fd.append('renew_subscription', payForm.renew_subscription ? '1' : '0')
    if (payForm.notes) fd.append('notes', payForm.notes)

    const file = Array.isArray(proofFile.value) ? proofFile.value[0] : proofFile.value
    if (file) {
      fd.append('proof', file)
    }

    await axios.post(`/central/saas/invoices/${payTarget.value.id}/payments`, fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })

    toast.success('Abono registrado exitosamente.')
    isPayDialogOpen.value = false
    await Promise.all([fetchInvoices(), fetchPayments()])
    emit('updated')
  } catch (error) {
    if (error?.response?.status === 422 && error?.response?.data?.errors) {
      payErrors.value = error.response.data.errors
    }
    toast.error(error?.response?.data?.message || 'No se pudo registrar el abono.')
  } finally {
    isSavingPayment.value = false
  }
}

const filterPaymentsByInvoice = (invoice) => {
  paymentFilters.saas_invoice_id = String(invoice.id)
  paymentFilters.tenant_id = invoice.tenant_id
  activeSubTab.value = 'payments'
  fetchPayments()
}

const openProofPreview = (payment) => {
  proofPreviewUrl.value = payment.proof_url || ''
  proofPreviewTitle.value = payment.receipt_number || `Pago #${payment.id}`
  isProofPreviewOpen.value = true
}

onMounted(async () => {
  await Promise.all([fetchInvoices(), fetchPayments()])
})

defineExpose({
  reload: () => Promise.all([fetchInvoices(), fetchPayments()]),
})
</script>

<template>
  <VCardText class="pa-5">
    <div class="d-flex flex-wrap align-center justify-space-between ga-3 mb-4">
      <div>
        <h3 class="text-h6 font-weight-bold mb-0">
          Facturación e Historial de Pagos SaaS
        </h3>
        <p class="text-caption text-medium-emphasis mb-0">
          Emite cargos manuales o desde suscripción, registra abonos con comprobante y recalcula saldos de pagos legados.
        </p>
      </div>

      <div class="d-flex flex-wrap ga-2">
        <VBtn
          color="primary"
          variant="outlined"
          prepend-icon="tabler-file-plus"
          @click="openCreateDialog('manual')"
        >
          Cargo Manual
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-file-invoice"
          @click="openCreateDialog('subscription')"
        >
          Emitir desde Suscripción
        </VBtn>
      </div>
    </div>

    <VTabs v-model="activeSubTab" color="primary" density="compact" class="mb-4 border-b">
      <VTab value="invoices" prepend-icon="tabler-file-invoice">
        Facturas y Cargos ({{ invoices.length }})
      </VTab>
      <VTab value="payments" prepend-icon="tabler-receipt-2">
        Historial de Pagos ({{ payments.length }})
      </VTab>
    </VTabs>

    <VWindow v-model="activeSubTab">
      <!-- Subpestaña: Facturas -->
      <VWindowItem value="invoices">
        <VRow align="center" class="mb-3">
          <VCol cols="12" sm="4" md="3">
            <VTextField
              v-model="invoiceFilters.search"
              label="Buscar factura..."
              density="compact"
              variant="outlined"
              prepend-inner-icon="tabler-search"
              clearable
              hide-details
              @keyup.enter="fetchInvoices"
              @click:clear="fetchInvoices"
            />
          </VCol>
          <VCol cols="12" sm="4" md="3">
            <VSelect
              v-model="invoiceFilters.tenant_id"
              :items="billableTenants"
              label="Cliente"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="fetchInvoices"
            />
          </VCol>
          <VCol cols="12" sm="4" md="2">
            <VSelect
              v-model="invoiceFilters.seller_id"
              :items="sellerSelectItems"
              label="Vendedor"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="fetchInvoices"
            />
          </VCol>
          <VCol cols="12" sm="6" md="2">
            <VSelect
              v-model="invoiceFilters.status"
              :items="statusOptions"
              label="Estado"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="fetchInvoices"
            />
          </VCol>
          <VCol cols="12" sm="6" md="2" class="d-flex justify-end">
            <VBtn
              color="primary"
              variant="tonal"
              prepend-icon="tabler-refresh"
              :loading="isLoadingInvoices"
              @click="fetchInvoices"
            >
              Filtrar
            </VBtn>
          </VCol>
        </VRow>

        <VDataTable
          :headers="invoiceHeaders"
          :items="invoices"
          :loading="isLoadingInvoices"
          density="comfortable"
          hover
          no-data-text="No se encontraron facturas SaaS para los filtros seleccionados."
        >
          <template #item.invoice_number="{ item }">
            <div class="d-flex flex-column py-1">
              <span class="font-weight-bold text-primary">{{ item.invoice_number }}</span>
              <span v-if="item.period_start || item.period_end" class="text-caption text-medium-emphasis">
                {{ item.period_start || '—' }} → {{ item.period_end || '—' }}
              </span>
            </div>
          </template>

          <template #item.company_name="{ item }">
            <div class="d-flex flex-column">
              <span class="font-weight-medium">{{ item.company_name || item.tenant_id }}</span>
              <span class="text-caption text-medium-emphasis">{{ item.tenant_id }}</span>
            </div>
          </template>

          <template #item.seller_name="{ item }">
            <span v-if="item.seller_name">{{ item.seller_name }}</span>
            <span v-else class="text-medium-emphasis">—</span>
          </template>

          <template #item.total_usd="{ item }">
            {{ formatUsd(item.total_usd) }}
          </template>

          <template #item.paid_usd="{ item }">
            <span class="text-success">{{ formatUsd(item.paid_usd) }}</span>
          </template>

          <template #item.balance_usd="{ item }">
            <span :class="Number(item.balance_usd) > 0 ? 'font-weight-bold text-error' : 'text-medium-emphasis'">
              {{ formatUsd(item.balance_usd) }}
            </span>
          </template>

          <template #item.status="{ item }">
            <VChip size="small" variant="tonal" :color="item.status_color || 'warning'" class="font-weight-bold">
              {{ item.status_label || item.status }}
            </VChip>
          </template>

          <template #item.actions="{ item }">
            <div class="d-flex justify-end ga-1">
              <VBtn
                v-if="canReceivePayment(item)"
                icon="tabler-cash-plus"
                variant="text"
                size="small"
                color="success"
                title="Registrar abono o pago total"
                @click="openPayDialog(item)"
              />
              <VBtn
                icon="tabler-calculator"
                variant="text"
                size="small"
                color="info"
                :loading="recalculatingId === item.id"
                title="Recalcular saldos (pagos aprobados por ruta legada)"
                @click="handleRecalculate(item)"
              />
              <VBtn
                icon="tabler-receipt"
                variant="text"
                size="small"
                color="primary"
                title="Ver pagos de esta factura"
                @click="filterPaymentsByInvoice(item)"
              />
              <VBtn
                v-if="item.status !== 'voided' && Number(item.paid_usd || 0) <= 0"
                icon="tabler-ban"
                variant="text"
                size="small"
                color="error"
                title="Anular factura"
                @click="openVoidDialog(item)"
              />
            </div>
          </template>
        </VDataTable>
      </VWindowItem>

      <!-- Subpestaña: Historial de pagos -->
      <VWindowItem value="payments">
        <VRow align="center" class="mb-3">
          <VCol cols="12" sm="4" md="3">
            <VTextField
              v-model="paymentFilters.search"
              label="Buscar recibo / ref."
              density="compact"
              variant="outlined"
              prepend-inner-icon="tabler-search"
              clearable
              hide-details
              @keyup.enter="fetchPayments"
              @click:clear="fetchPayments"
            />
          </VCol>
          <VCol cols="12" sm="4" md="3">
            <VSelect
              v-model="paymentFilters.tenant_id"
              :items="billableTenants"
              label="Cliente"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="fetchPayments"
            />
          </VCol>
          <VCol cols="12" sm="4" md="2">
            <VTextField
              v-model="paymentFilters.saas_invoice_id"
              label="ID Factura"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @keyup.enter="fetchPayments"
              @click:clear="fetchPayments"
            />
          </VCol>
          <VCol cols="12" sm="4" md="2">
            <VSelect
              v-model="paymentFilters.seller_id"
              :items="sellerSelectItems"
              label="Vendedor"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="fetchPayments"
            />
          </VCol>
          <VCol cols="12" sm="4" md="2">
            <div class="d-flex ga-2 align-center">
              <VSelect
                v-model="paymentFilters.status"
                :items="paymentStatusOptions"
                label="Estado"
                density="compact"
                variant="outlined"
                clearable
                hide-details
                @update:model-value="fetchPayments"
              />
              <VBtn
                icon="tabler-refresh"
                variant="tonal"
                color="primary"
                :loading="isLoadingPayments"
                @click="fetchPayments"
              />
            </div>
          </VCol>
        </VRow>

        <VDataTable
          :headers="paymentHeaders"
          :items="payments"
          :loading="isLoadingPayments"
          density="comfortable"
          hover
          no-data-text="No se encontraron pagos para los filtros seleccionados."
        >
          <template #item.receipt_number="{ item }">
            <span class="font-weight-bold">{{ item.receipt_number || `#${item.id}` }}</span>
          </template>

          <template #item.invoice_number="{ item }">
            <span v-if="item.invoice_number" class="text-primary font-weight-medium">{{ item.invoice_number }}</span>
            <span v-else class="text-medium-emphasis">Ruta legada</span>
          </template>

          <template #item.company_name="{ item }">
            <div class="d-flex flex-column">
              <span>{{ item.company_name || item.tenant_id }}</span>
              <span class="text-caption text-medium-emphasis">{{ item.tenant_id }}</span>
            </div>
          </template>

          <template #item.paid_at="{ item }">
            <span class="text-caption">{{ formatDateTime(item.paid_at || item.created_at) }}</span>
          </template>

          <template #item.payment_method="{ item }">
            <div class="d-flex flex-column">
              <span class="text-body-2">{{ item.payment_method }}</span>
              <span v-if="item.reference_number" class="text-caption text-medium-emphasis">
                Ref: {{ item.reference_number }}
              </span>
            </div>
          </template>

          <template #item.amount_usd="{ item }">
            <div class="d-flex flex-column align-end">
              <span class="font-weight-bold text-success">{{ formatUsd(item.amount_usd) }}</span>
              <span v-if="item.currency && item.currency !== 'USD'" class="text-caption text-medium-emphasis">
                {{ Number(item.amount_paid_currency || 0).toFixed(2) }} {{ item.currency }}
              </span>
            </div>
          </template>

          <template #item.status="{ item }">
            <VChip size="x-small" variant="tonal" :color="getPaymentStatusColor(item.status)">
              {{ getPaymentStatusLabel(item.status) }}
            </VChip>
          </template>

          <template #item.proof_url="{ item }">
            <div v-if="item.proof_url" class="d-flex justify-center ga-1">
              <VBtn
                icon="tabler-eye"
                variant="text"
                size="small"
                color="primary"
                title="Previsualizar comprobante"
                @click="openProofPreview(item)"
              />
              <VBtn
                icon="tabler-external-link"
                variant="text"
                size="small"
                color="info"
                :href="item.proof_url"
                target="_blank"
                rel="noopener"
                title="Abrir comprobante en nueva pestaña"
              />
            </div>
            <span v-else class="text-caption text-medium-emphasis">—</span>
          </template>
        </VDataTable>
      </VWindowItem>
    </VWindow>

    <!-- MODAL: Emitir Factura -->
    <VDialog v-model="isCreateDialogOpen" max-width="600" persistent>
      <VCard class="rounded-lg">
        <VCardTitle class="pa-5 d-flex align-center justify-space-between">
          <span class="text-h6 font-weight-bold">
            {{ createMode === 'subscription' ? 'Emitir Factura desde Suscripción' : 'Emitir Cargo / Factura Manual' }}
          </span>
          <VBtn icon="tabler-x" variant="text" size="small" @click="isCreateDialogOpen = false" />
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-5">
          <VRow>
            <VCol cols="12">
              <VSelect
                v-model="invoiceForm.tenant_id"
                :items="billableTenants"
                label="Cliente (excluye Tenant Maestro) *"
                variant="outlined"
                density="comfortable"
                :error-messages="invoiceErrors.tenant_id"
                @update:model-value="onInvoiceTenantChange"
              />
            </VCol>
            <VCol cols="12">
              <VSelect
                v-model="invoiceForm.seller_id"
                :items="sellerSelectItems"
                label="Vendedor (opcional, snapshot al emitir)"
                variant="outlined"
                density="comfortable"
                clearable
              />
            </VCol>
            <VCol cols="12" sm="4">
              <VTextField
                v-model="invoiceForm.period_start"
                label="Inicio periodo"
                type="date"
                variant="outlined"
                density="comfortable"
                :error-messages="invoiceErrors.period_start"
              />
            </VCol>
            <VCol cols="12" sm="4">
              <VTextField
                v-model="invoiceForm.period_end"
                label="Fin periodo"
                type="date"
                variant="outlined"
                density="comfortable"
                :error-messages="invoiceErrors.period_end"
              />
            </VCol>
            <VCol cols="12" sm="4">
              <VTextField
                v-model="invoiceForm.due_date"
                label="Fecha vencimiento"
                type="date"
                variant="outlined"
                density="comfortable"
                :error-messages="invoiceErrors.due_date"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model.number="invoiceForm.subtotal_usd"
                label="Subtotal (USD) *"
                type="number"
                min="0"
                step="0.01"
                variant="outlined"
                density="comfortable"
                :error-messages="invoiceErrors.subtotal_usd"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model.number="invoiceForm.discount_usd"
                label="Descuento (USD)"
                type="number"
                min="0"
                step="0.01"
                variant="outlined"
                density="comfortable"
                :error-messages="invoiceErrors.discount_usd"
              />
            </VCol>
            <VCol cols="12">
              <VTextarea
                v-model="invoiceForm.notes"
                label="Notas / Concepto"
                rows="2"
                variant="outlined"
                density="comfortable"
              />
            </VCol>
          </VRow>
        </VCardText>
        <VDivider />
        <VCardActions class="pa-4 justify-end ga-2">
          <VBtn variant="outlined" @click="isCreateDialogOpen = false">Cancelar</VBtn>
          <VBtn
            color="primary"
            :loading="isSavingInvoice"
            :disabled="isSavingInvoice"
            @click="submitCreateInvoice"
          >
            Emitir Factura
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Anular Factura -->
    <VDialog v-model="isVoidDialogOpen" max-width="480" persistent>
      <VCard class="rounded-lg">
        <VCardTitle class="pa-5 d-flex align-center justify-space-between">
          <span class="text-h6 font-weight-bold text-error">Anular Factura</span>
          <VBtn icon="tabler-x" variant="text" size="small" @click="isVoidDialogOpen = false" />
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-5">
          <p class="text-body-2 mb-3">
            Se anulará la factura <strong>{{ voidTarget?.invoice_number }}</strong>. Solo permitido si no tiene pagos aprobados.
          </p>
          <VTextarea
            v-model="voidReason"
            label="Motivo de anulación"
            rows="3"
            variant="outlined"
            density="comfortable"
          />
        </VCardText>
        <VDivider />
        <VCardActions class="pa-4 justify-end ga-2">
          <VBtn variant="outlined" @click="isVoidDialogOpen = false">Cancelar</VBtn>
          <VBtn color="error" :loading="isVoiding" :disabled="isVoiding" @click="submitVoidInvoice">
            Confirmar Anulación
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Registrar Abono / Pago Total con Comprobante -->
    <VDialog v-model="isPayDialogOpen" max-width="600" persistent>
      <VCard class="rounded-lg">
        <VCardTitle class="pa-5 d-flex align-center justify-space-between">
          <div>
            <div class="text-h6 font-weight-bold">Registrar Abono / Pago</div>
            <div class="text-caption text-medium-emphasis">
              {{ payTarget?.invoice_number }} · Saldo pendiente: <strong>{{ formatUsd(payTarget?.balance_usd) }}</strong>
            </div>
          </div>
          <VBtn icon="tabler-x" variant="text" size="small" @click="isPayDialogOpen = false" />
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-5">
          <VRow>
            <VCol cols="12" sm="6">
              <VTextField
                v-model.number="payForm.amount_usd"
                label="Monto aplicado en USD *"
                type="number"
                min="0.01"
                step="0.01"
                variant="outlined"
                density="comfortable"
                :error-messages="payErrors.amount_usd"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VSelect
                v-model="payForm.currency"
                :items="['USD', 'BS', 'COP', 'EUR']"
                label="Moneda de pago"
                variant="outlined"
                density="comfortable"
                :error-messages="payErrors.currency"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model.number="payForm.exchange_rate"
                label="Tasa de cambio"
                type="number"
                min="0.0001"
                step="0.0001"
                variant="outlined"
                density="comfortable"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model.number="payForm.amount_paid_currency"
                label="Monto en moneda pagada"
                type="number"
                min="0"
                step="0.01"
                variant="outlined"
                density="comfortable"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VSelect
                v-model="payForm.payment_method"
                :items="paymentMethodOptions"
                label="Método de pago *"
                variant="outlined"
                density="comfortable"
                :error-messages="payErrors.payment_method"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model="payForm.reference_number"
                label="Nro. de referencia"
                variant="outlined"
                density="comfortable"
                :error-messages="payErrors.reference_number"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model="payForm.paid_at"
                label="Fecha de pago"
                type="date"
                variant="outlined"
                density="comfortable"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VFileInput
                v-model="proofFile"
                label="Comprobante (JPG, PNG, WEBP, PDF)"
                accept="image/jpeg,image/png,image/webp,application/pdf"
                variant="outlined"
                density="comfortable"
                prepend-icon="tabler-paperclip"
                show-size
                :error-messages="payErrors.proof"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VSwitch
                v-model="payForm.auto_approve"
                label="Aprobar inmediatamente"
                color="success"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VSwitch
                v-model="payForm.renew_subscription"
                label="Renovar suscripción al saldar"
                color="primary"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol cols="12">
              <VTextarea
                v-model="payForm.notes"
                label="Notas del abono"
                rows="2"
                variant="outlined"
                density="comfortable"
              />
            </VCol>
          </VRow>
        </VCardText>
        <VDivider />
        <VCardActions class="pa-4 justify-end ga-2">
          <VBtn variant="outlined" @click="isPayDialogOpen = false">Cancelar</VBtn>
          <VBtn
            color="success"
            :loading="isSavingPayment"
            :disabled="isSavingPayment"
            @click="submitInvoicePayment"
          >
            Registrar Abono
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Preview de comprobante -->
    <VDialog v-model="isProofPreviewOpen" max-width="760">
      <VCard class="rounded-lg">
        <VCardTitle class="pa-4 d-flex align-center justify-space-between">
          <span class="text-h6 font-weight-bold">Comprobante: {{ proofPreviewTitle }}</span>
          <div class="d-flex ga-2">
            <VBtn
              v-if="proofPreviewUrl"
              variant="tonal"
              color="primary"
              size="small"
              prepend-icon="tabler-external-link"
              :href="proofPreviewUrl"
              target="_blank"
              rel="noopener"
            >
              Abrir archivo
            </VBtn>
            <VBtn icon="tabler-x" variant="text" size="small" @click="isProofPreviewOpen = false" />
          </div>
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-4 text-center">
          <iframe
            v-if="isPdfProof"
            :src="proofPreviewUrl"
            width="100%"
            height="520"
            class="border-0 rounded"
            title="Vista previa de comprobante PDF"
          />
          <VImg
            v-else-if="proofPreviewUrl"
            :src="proofPreviewUrl"
            max-height="520"
            contain
            class="rounded"
          />
        </VCardText>
      </VCard>
    </VDialog>
  </VCardText>
</template>
