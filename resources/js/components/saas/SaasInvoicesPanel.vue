<script setup>
import { ref, reactive, computed, onMounted, onUnmounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'
import SaasBillingEmailDialog from '@/components/saas/SaasBillingEmailDialog.vue'

const props = defineProps({
  tenants: {
    type: Array,
    default: () => [],
  },
  sellers: {
    type: Array,
    default: () => [],
  },
  initialSubTab: {
    type: String,
    default: 'invoices',
  },
  syncQuery: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['updated', 'edit-payment'])

const route = useRoute()
const router = useRouter()

const activeSubTab = ref(props.initialSubTab || 'invoices')
const hasLoadedInvoices = ref(false)
const hasLoadedPayments = ref(false)

// Tasas de cambio configuradas del sistema (/public/exchange-rates)
const systemExchangeRates = ref({})
const isBillingEmailDialogOpen = ref(false)
const billingEmailTarget = ref(null)

// Listado de facturas (paginación server-side)
const invoices = ref([])
const invoiceTotal = ref(0)
const invoicePage = ref(1)
const invoicePerPage = ref(25)
const isLoadingInvoices = ref(false)
const invoiceFilters = reactive({
  search: '',
  tenant_id: null,
  seller_id: null,
  status: null,
  due_from: '',
  due_to: '',
})

// Listado de historial de pagos (paginación server-side)
const payments = ref([])
const paymentTotal = ref(0)
const paymentPage = ref(1)
const paymentPerPage = ref(25)
const isLoadingPayments = ref(false)
const paymentFilters = reactive({
  search: '',
  tenant_id: null,
  saas_invoice_id: '',
  seller_id: null,
  status: null,
})

const itemsPerPageOptions = [
  { value: 15, title: '15' },
  { value: 25, title: '25' },
  { value: 50, title: '50' },
  { value: 100, title: '100' },
]

// Emitir factura (manual, suscripción individual o generación masiva)
const isCreateDialogOpen = ref(false)
const createMode = ref('subscription')
const subscriptionScope = ref('all')
const isSavingInvoice = ref(false)
const isSimulatingRecurring = ref(false)
const recurringDaysAhead = ref(5)
const recurringSummary = ref(null)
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

// Marcar factura como pagada por referencia (sin ingresos ni comisiones)
const isRefPaidDialogOpen = ref(false)
const isMarkingRefPaid = ref(false)
const refPaidTarget = ref(null)
const refPaidReason = ref('')

// Detalle de factura
const isDetailDialogOpen = ref(false)
const isLoadingDetail = ref(false)
const detailInvoice = ref(null)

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

// Preview de comprobante (vía endpoint autenticado)
const isProofPreviewOpen = ref(false)
const isLoadingProof = ref(false)
const proofPreviewUrl = ref('')
const proofPreviewMime = ref('')
const proofPreviewTitle = ref('')
let activeProofObjectUrl = null

const revokeProofObjectUrl = () => {
  if (activeProofObjectUrl) {
    URL.revokeObjectURL(activeProofObjectUrl)
    activeProofObjectUrl = null
  }
}

// Timers de búsqueda con debounce y etiqueta de factura filtrada en pagos
let invoiceSearchTimer = null
let paymentSearchTimer = null
const activePaymentInvoiceLabel = ref('')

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
  { title: 'Acciones', key: 'actions', align: 'end', sortable: false },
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

const sellerFilterItems = computed(() => [
  { title: 'Sin asignar', value: 'unassigned' },
  ...sellerSelectItems.value,
])

const isPdfProof = computed(() =>
  String(proofPreviewMime.value || '').toLowerCase().includes('pdf')
  || String(proofPreviewUrl.value || '').toLowerCase().endsWith('.pdf'),
)

const formatUsd = (val) =>
  `$${Number(val || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`

const formatDateTime = (iso) => {
  if (!iso) return '—'
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  return date.toLocaleString('es-ES', { dateStyle: 'short', timeStyle: 'short' })
}

const formatDateOnly = (iso) => {
  if (!iso) return '—'
  const match = String(iso).match(/^(\d{4}-\d{2}-\d{2})/)
  if (match) return match[1]
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  return date.toISOString().slice(0, 10)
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

const formatPaymentMethodLabel = (method) => {
  const map = {
    transfer: 'Transferencia',
    bank_transfer: 'Transferencia',
    zelle: 'Zelle',
    binance: 'Binance / USDT',
    pago_movil: 'Pago Móvil',
    cash: 'Efectivo',
    cash_usd: 'Efectivo USD',
    other: 'Otro',
  }
  const key = String(method || '').trim().toLowerCase()
  return map[key] || method || 'Transferencia'
}

const isFixingDueDates = ref(false)

const handleFixDueDates = async () => {
  const confirmed = await confirmDialog({
    title: 'Corregir fechas de vencimiento',
    text: 'Se actualizará la fecha de vencimiento al fin del periodo en todas las facturas no anuladas que tengan vencimiento igual al inicio, y se recalculará su estado (Pendiente / Vencida).',
    confirmButtonText: 'Corregir',
  })
  if (!confirmed) return

  isFixingDueDates.value = true
  try {
    const { data } = await axios.post('/central/saas/invoices/fix-due-dates')
    toast.success(data?.message || 'Vencimientos corregidos correctamente.')
    await fetchInvoices(true)
    emit('updated')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudieron corregir los vencimientos.')
  } finally {
    isFixingDueDates.value = false
  }
}

const getInvoiceDisplayNumber = (invoice) =>
  invoice?.display_number || (invoice?.id ? `#${String(invoice.id).padStart(4, '0')}` : invoice?.invoice_number || '—')

const canReceivePayment = (invoice) =>
  ['pending', 'partial', 'overdue'].includes(String(invoice?.status || ''))
  && !invoice?.is_reference_paid

const canMarkReferencePaid = (invoice) =>
  ['pending', 'overdue'].includes(String(invoice?.status || ''))
  && !invoice?.is_reference_paid
  && Number(invoice?.paid_usd || 0) <= 0.009

const canVoidInvoice = (invoice) =>
  invoice?.status !== 'voided'
  && !invoice?.is_reference_paid
  && Number(invoice?.paid_usd || 0) <= 0.009

const openDetailDialog = async (invoice) => {
  detailInvoice.value = invoice
  isDetailDialogOpen.value = true
  isLoadingDetail.value = true
  try {
    const { data } = await axios.get(`/central/saas/invoices/${invoice.id}`)
    detailInvoice.value = data?.data || invoice
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo cargar el detalle de la factura.')
  } finally {
    isLoadingDetail.value = false
  }
}

const openRefPaidDialog = (invoice) => {
  refPaidTarget.value = invoice
  refPaidReason.value = ''
  isRefPaidDialogOpen.value = true
}

const submitMarkReferencePaid = async () => {
  if (!refPaidTarget.value) return
  isMarkingRefPaid.value = true
  try {
    const { data } = await axios.post(`/central/saas/invoices/${refPaidTarget.value.id}/mark-reference-paid`, {
      reason: refPaidReason.value || null,
    })
    toast.success(data?.message || 'Factura marcada como pagada por referencia.')
    isRefPaidDialogOpen.value = false
    if (isDetailDialogOpen.value && detailInvoice.value?.id === refPaidTarget.value.id) {
      detailInvoice.value = data?.data || detailInvoice.value
    }
    await fetchInvoices()
    emit('updated')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo marcar la factura como pagada.')
  } finally {
    isMarkingRefPaid.value = false
  }
}

const fetchInvoices = async (resetPage = false) => {
  if (resetPage) invoicePage.value = 1
  isLoadingInvoices.value = true
  try {
    const params = {
      page: invoicePage.value,
      per_page: invoicePerPage.value,
      search: invoiceFilters.search || undefined,
      tenant_id: invoiceFilters.tenant_id || undefined,
      seller_id: invoiceFilters.seller_id || undefined,
      status: invoiceFilters.status || undefined,
      due_from: invoiceFilters.due_from || undefined,
      due_to: invoiceFilters.due_to || undefined,
    }
    const { data } = await axios.get('/central/saas/invoices', { params })
    invoices.value = data?.data || []
    invoiceTotal.value = Number(data?.meta?.total ?? invoices.value.length)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar facturas SaaS.')
  } finally {
    isLoadingInvoices.value = false
  }
}

const onInvoiceTableOptions = (options) => {
  const nextPage = Number(options?.page || 1)
  const nextPerPage = Number(options?.itemsPerPage || 25)
  if (nextPage === invoicePage.value && nextPerPage === invoicePerPage.value && invoices.value.length > 0) {
    return
  }
  invoicePage.value = nextPage
  invoicePerPage.value = nextPerPage
  fetchInvoices()
}

const fetchPayments = async (resetPage = false) => {
  if (resetPage) paymentPage.value = 1
  isLoadingPayments.value = true
  try {
    const params = {
      page: paymentPage.value,
      per_page: paymentPerPage.value,
      search: paymentFilters.search || undefined,
      tenant_id: paymentFilters.tenant_id || undefined,
      saas_invoice_id: paymentFilters.saas_invoice_id || undefined,
      seller_id: paymentFilters.seller_id || undefined,
      status: paymentFilters.status || undefined,
    }
    const { data } = await axios.get('/central/saas/invoices/payments', { params })
    payments.value = data?.data || []
    paymentTotal.value = Number(data?.meta?.total ?? payments.value.length)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar historial de pagos.')
  } finally {
    isLoadingPayments.value = false
  }
}

const onPaymentTableOptions = (options) => {
  const nextPage = Number(options?.page || 1)
  const nextPerPage = Number(options?.itemsPerPage || 25)
  if (nextPage === paymentPage.value && nextPerPage === paymentPerPage.value && payments.value.length > 0) {
    return
  }
  paymentPage.value = nextPage
  paymentPerPage.value = nextPerPage
  fetchPayments()
}

const openCreateDialog = (mode = 'subscription') => {
  createMode.value = mode
  subscriptionScope.value = 'all'
  recurringDaysAhead.value = 5
  recurringSummary.value = null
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

const isBulkSubscriptionMode = computed(() =>
  createMode.value === 'subscription' && subscriptionScope.value === 'all',
)

const runRecurringGeneration = async (dryRun = false) => {
  if (dryRun) {
    isSimulatingRecurring.value = true
  } else {
    isSavingInvoice.value = true
  }
  invoiceErrors.value = {}
  try {
    const { data } = await axios.post('/central/saas/invoices/generate-recurring', {
      days_ahead: Math.max(0, Math.min(90, Number(recurringDaysAhead.value ?? 5))),
      dry_run: dryRun,
    })
    recurringSummary.value = data?.data || null
    if (dryRun) {
      toast.info(data?.message || 'Simulación completada.')
    } else {
      toast.success(data?.message || 'Facturas generadas exitosamente.')
      await fetchInvoices(true)
      emit('updated')
    }
  } catch (error) {
    if (error?.response?.status === 422 && error?.response?.data?.errors) {
      invoiceErrors.value = error.response.data.errors
    }
    toast.error(error?.response?.data?.message || 'No se pudieron generar las facturas recurrentes.')
  } finally {
    isSimulatingRecurring.value = false
    isSavingInvoice.value = false
  }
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

const getPaymentDisplayNumber = (payment) =>
  payment?.display_number || (payment?.id ? `#${String(payment.id).padStart(4, '0')}` : payment?.receipt_number || '—')

const getPaymentInvoiceDisplayNumber = (payment) =>
  payment?.invoice_display_number
  || (payment?.saas_invoice_id ? `#${String(payment.saas_invoice_id).padStart(4, '0')}` : payment?.invoice_number || null)

const filterPaymentsByInvoice = (invoice) => {
  paymentFilters.saas_invoice_id = String(invoice.id)
  paymentFilters.tenant_id = invoice.tenant_id
  activePaymentInvoiceLabel.value = getInvoiceDisplayNumber(invoice)
  activeSubTab.value = 'payments'
  fetchPayments(true)
}

const clearInvoicePaymentFilter = () => {
  paymentFilters.saas_invoice_id = ''
  activePaymentInvoiceLabel.value = ''
  fetchPayments(true)
}

const onInvoiceSearchInput = () => {
  if (invoiceSearchTimer) clearTimeout(invoiceSearchTimer)
  invoiceSearchTimer = setTimeout(() => {
    fetchInvoices(true)
  }, 350)
}

const onPaymentSearchInput = () => {
  if (paymentSearchTimer) clearTimeout(paymentSearchTimer)
  paymentSearchTimer = setTimeout(() => {
    fetchPayments(true)
  }, 350)
}

const handleApprovePayment = async (payment) => {
  const confirmed = await confirmDialog({
    title: 'Aprobar pago',
    text: `¿Aprobar el pago ${payment.receipt_number || `#${payment.id}`} por ${formatUsd(payment.amount_usd)}? Si la factura queda saldada, se renovará la vigencia.`,
    confirmButtonText: 'Aprobar',
  })
  if (!confirmed) return

  try {
    const { data } = await axios.post(`/central/saas/payments/${payment.id}/approve`)
    toast.success(data?.message || 'Pago aprobado correctamente.')
    await Promise.all([fetchPayments(), fetchInvoices()])
    emit('updated')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo aprobar el pago.')
  }
}

const handleRejectPayment = async (payment) => {
  const confirmed = await confirmDialog({
    title: 'Rechazar pago',
    text: `¿Rechazar el pago ${payment.receipt_number || `#${payment.id}`}?`,
    confirmButtonText: 'Rechazar',
    icon: 'warning',
  })
  if (!confirmed) return

  try {
    const { data } = await axios.post(`/central/saas/payments/${payment.id}/reject`)
    toast.success(data?.message || 'Pago rechazado.')
    await Promise.all([fetchPayments(), fetchInvoices()])
    emit('updated')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo rechazar el pago.')
  }
}

const handleDeletePayment = async (payment) => {
  const raw = payment?.raw ?? payment
  const confirmed = await confirmDialog({
    title: `¿Eliminar pago "${raw.receipt_number || `#${raw.id}`}"?`,
    text: raw.status === 'approved' && raw.period_starts_at
      ? `Si corresponde al último pago aprobado, la fecha de vencimiento de "${raw.company_name || raw.tenant_id}" se revertirá a ${raw.period_starts_at}.`
      : 'Se eliminará este registro del historial de pagos.',
    icon: 'warning',
    confirmButtonText: 'Sí, eliminar pago',
    cancelButtonText: 'Cancelar',
  })
  if (!confirmed) return

  try {
    const { data } = await axios.delete(`/central/saas/payments/${raw.id}`)
    toast.success(data?.message || 'Pago eliminado exitosamente.')
    await Promise.all([fetchPayments(), fetchInvoices()])
    emit('updated')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al eliminar el pago.')
  }
}

const loadSystemExchangeRates = async () => {
  try {
    const { data } = await axios.get('/public/exchange-rates')
    const rates = Array.isArray(data) ? data : (Array.isArray(data?.data) ? data.data : [])
    const map = {}
    rates.forEach((row) => {
      const code = String(row?.currency_code || row?.code || '').toUpperCase()
      const rate = Number(row?.rate)
      if (code && Number.isFinite(rate) && rate > 0) {
        map[code] = rate
      }
    })
    systemExchangeRates.value = map
  } catch {
    systemExchangeRates.value = {}
  }
}

const getSystemRateForCurrency = (currency) => {
  const code = String(currency || 'USD').toUpperCase()
  if (code === 'USD') return 1
  if (systemExchangeRates.value[code]) return systemExchangeRates.value[code]
  if (code === 'BS' && systemExchangeRates.value.VES) return systemExchangeRates.value.VES
  if (code === 'VES' && systemExchangeRates.value.BS) return systemExchangeRates.value.BS
  return 1
}

const openBillingEmailDialog = (invoice) => {
  const raw = invoice?.raw ?? invoice ?? {}
  const tenantId = raw.tenant_id
  const matchedTenant = props.tenants.find(t => String(t?.id ?? t?.raw?.id) === String(tenantId))
  const tRaw = matchedTenant?.raw ?? matchedTenant ?? {}
  billingEmailTarget.value = {
    id: tenantId,
    company_name: tRaw.company_name || raw.company_name || tenantId,
    contact_email: tRaw.contact_email || raw.contact_email || '',
    plan: tRaw.plan || raw.plan_code || 'basic',
    monthly_price: Number(Number(raw.balance_usd || 0) > 0 ? raw.balance_usd : (raw.total_usd || tRaw.monthly_price || 30)),
    billing_date: raw.due_date || tRaw.billing_date || '',
  }
  isBillingEmailDialogOpen.value = true
}

const openPayDialog = (invoice) => {
  payTarget.value = invoice
  payErrors.value = {}
  proofFile.value = null
  const amountUsd = Number(invoice.balance_usd || invoice.total_usd || 0)
  Object.assign(payForm, {
    amount_usd: amountUsd,
    currency: 'USD',
    exchange_rate: getSystemRateForCurrency('USD'),
    amount_paid_currency: amountUsd,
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

const fetchProtectedProofBlob = async (payment, download = false) => {
  const endpoint = `/central/saas/payments/${payment.id}/proof`
  const response = await axios.get(endpoint, {
    responseType: 'blob',
    params: download ? { download: 1 } : undefined,
  })
  return {
    blob: response.data,
    mime: response.headers?.['content-type'] || response.data?.type || '',
  }
}

const openProofPreview = async (payment) => {
  revokeProofObjectUrl()
  proofPreviewUrl.value = ''
  proofPreviewMime.value = ''
  proofPreviewTitle.value = payment.receipt_number || `Pago #${payment.id}`
  isProofPreviewOpen.value = true
  isLoadingProof.value = true
  try {
    const { blob, mime } = await fetchProtectedProofBlob(payment, false)
    activeProofObjectUrl = URL.createObjectURL(blob)
    proofPreviewUrl.value = activeProofObjectUrl
    proofPreviewMime.value = mime
  } catch (error) {
    isProofPreviewOpen.value = false
    toast.error(error.response?.data?.message || 'No se pudo abrir el comprobante protegido')
  } finally {
    isLoadingProof.value = false
  }
}

const openProofExternal = async (payment) => {
  try {
    const { blob } = await fetchProtectedProofBlob(payment, false)
    const objectUrl = URL.createObjectURL(blob)
    window.open(objectUrl, '_blank', 'noopener,noreferrer')
    setTimeout(() => URL.revokeObjectURL(objectUrl), 60000)
  } catch (error) {
    toast.error(error.response?.data?.message || 'No se pudo abrir el comprobante protegido')
  }
}

const hydrateFromQuery = () => {
  if (!props.syncQuery) return
  const q = route.query || {}
  const tab = typeof q.tab === 'string' && ['invoices', 'payments'].includes(q.tab) ? q.tab : 'invoices'
  activeSubTab.value = tab

  const parseSeller = (val) => {
    if (typeof val !== 'string' || !val) return null
    if (val === 'unassigned') return 'unassigned'
    const num = Number(val)
    return Number.isNaN(num) ? null : num
  }

  if (tab === 'payments') {
    paymentFilters.search = typeof q.search === 'string' ? q.search : ''
    paymentFilters.tenant_id = typeof q.tenant_id === 'string' && q.tenant_id ? q.tenant_id : null
    paymentFilters.saas_invoice_id = typeof q.invoice_id === 'string' ? q.invoice_id : ''
    paymentFilters.seller_id = parseSeller(q.seller_id)
    paymentFilters.status = typeof q.status === 'string' && q.status ? q.status : null
  } else {
    invoiceFilters.search = typeof q.search === 'string' ? q.search : ''
    invoiceFilters.tenant_id = typeof q.tenant_id === 'string' && q.tenant_id ? q.tenant_id : null
    invoiceFilters.seller_id = parseSeller(q.seller_id)
    invoiceFilters.status = typeof q.status === 'string' && q.status ? q.status : null
    invoiceFilters.due_from = typeof q.due_from === 'string' ? q.due_from : ''
    invoiceFilters.due_to = typeof q.due_to === 'string' ? q.due_to : ''
  }
}

const syncFiltersToQuery = () => {
  if (!props.syncQuery) return
  const nextQuery = {}
  if (activeSubTab.value && activeSubTab.value !== 'invoices') {
    nextQuery.tab = activeSubTab.value
  }

  if (activeSubTab.value === 'payments') {
    if (paymentFilters.search) nextQuery.search = paymentFilters.search
    if (paymentFilters.tenant_id) nextQuery.tenant_id = String(paymentFilters.tenant_id)
    if (paymentFilters.saas_invoice_id) nextQuery.invoice_id = String(paymentFilters.saas_invoice_id)
    if (paymentFilters.seller_id) nextQuery.seller_id = String(paymentFilters.seller_id)
    if (paymentFilters.status) nextQuery.status = paymentFilters.status
  } else {
    if (invoiceFilters.search) nextQuery.search = invoiceFilters.search
    if (invoiceFilters.tenant_id) nextQuery.tenant_id = String(invoiceFilters.tenant_id)
    if (invoiceFilters.seller_id) nextQuery.seller_id = String(invoiceFilters.seller_id)
    if (invoiceFilters.status) nextQuery.status = invoiceFilters.status
    if (invoiceFilters.due_from) nextQuery.due_from = invoiceFilters.due_from
    if (invoiceFilters.due_to) nextQuery.due_to = invoiceFilters.due_to
  }

  router.replace({ query: nextQuery }).catch(() => {})
}

watch(activeSubTab, (nextTab) => {
  if (!props.syncQuery) return
  syncFiltersToQuery()
  if (nextTab === 'invoices' && !hasLoadedInvoices.value) {
    hasLoadedInvoices.value = true
    fetchInvoices()
  } else if (nextTab === 'payments' && !hasLoadedPayments.value) {
    hasLoadedPayments.value = true
    fetchPayments()
  }
})

watch(invoiceFilters, () => {
  if (props.syncQuery && activeSubTab.value === 'invoices') {
    syncFiltersToQuery()
  }
}, { deep: true })

watch(paymentFilters, () => {
  if (props.syncQuery && activeSubTab.value === 'payments') {
    syncFiltersToQuery()
  }
}, { deep: true })

const generateCashReference = () => {
  const datePart = (payForm.paid_at || new Date().toISOString().slice(0, 10)).replace(/-/g, '')
  const randomPart = Math.random().toString(36).substring(2, 6).toUpperCase()
  return `EFECTIVO-${datePart}-${randomPart}`
}

watch(() => payForm.payment_method, (method) => {
  if (method === 'cash') {
    if (!payForm.reference_number || String(payForm.reference_number).startsWith('EFECTIVO-')) {
      payForm.reference_number = generateCashReference()
    }
  } else if (String(payForm.reference_number || '').startsWith('EFECTIVO-')) {
    payForm.reference_number = ''
  }
})

watch(() => payForm.currency, (currency) => {
  const rate = getSystemRateForCurrency(currency)
  payForm.exchange_rate = rate
  payForm.amount_paid_currency = Number((Number(payForm.amount_usd || 0) * rate).toFixed(2))
})

watch([() => payForm.amount_usd, () => payForm.exchange_rate], ([amount, rate]) => {
  payForm.amount_paid_currency = Number((Number(amount || 0) * Number(rate || 1)).toFixed(2))
})

onMounted(async () => {
  loadSystemExchangeRates()
  if (props.syncQuery) {
    hydrateFromQuery()
    if (activeSubTab.value === 'payments') {
      hasLoadedPayments.value = true
      await fetchPayments()
    } else {
      hasLoadedInvoices.value = true
      await fetchInvoices()
    }
    return
  }

  hasLoadedInvoices.value = true
  hasLoadedPayments.value = true
  await Promise.all([fetchInvoices(), fetchPayments()])
})

onUnmounted(() => {
  revokeProofObjectUrl()
  if (invoiceSearchTimer) {
    clearTimeout(invoiceSearchTimer)
    invoiceSearchTimer = null
  }
  if (paymentSearchTimer) {
    clearTimeout(paymentSearchTimer)
    paymentSearchTimer = null
  }
})

defineExpose({
  reload: () => {
    if (props.syncQuery) {
      return activeSubTab.value === 'payments' ? fetchPayments() : fetchInvoices()
    }
    return Promise.all([fetchInvoices(), fetchPayments()])
  },
  setSubTab: (tab) => {
    if (tab) {
      activeSubTab.value = tab
    }
  },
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
          Emite cargos manuales o desde suscripción, registra abonos con comprobante y aprueba o rechaza pagos reportados.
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
        Facturas y Cargos ({{ invoiceTotal }})
      </VTab>
      <VTab value="payments" prepend-icon="tabler-receipt-2">
        Historial de Pagos ({{ paymentTotal }})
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
              @update:model-value="onInvoiceSearchInput"
              @keyup.enter="fetchInvoices(true)"
              @click:clear="fetchInvoices(true)"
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
              @update:model-value="fetchInvoices(true)"
            />
          </VCol>
          <VCol cols="12" sm="4" md="2">
            <VSelect
              v-model="invoiceFilters.seller_id"
              :items="sellerFilterItems"
              label="Vendedor"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="fetchInvoices(true)"
            />
          </VCol>
          <VCol cols="12" sm="6" md="3">
            <VSelect
              v-model="invoiceFilters.status"
              :items="statusOptions"
              label="Estado"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="fetchInvoices(true)"
            />
          </VCol>
          <VCol cols="12" sm="6" md="1" class="d-flex justify-end ga-1">
            <VBtn
              icon="tabler-calendar-check"
              color="warning"
              variant="tonal"
              :loading="isFixingDueDates"
              :disabled="isFixingDueDates"
              title="Corregir fechas de vencimiento al fin del periodo"
              @click="handleFixDueDates"
            />
            <VBtn
              icon="tabler-refresh"
              color="primary"
              variant="tonal"
              :loading="isLoadingInvoices"
              title="Actualizar listado"
              @click="fetchInvoices(true)"
            />
          </VCol>
        </VRow>

        <VDataTableServer
          v-model:page="invoicePage"
          v-model:items-per-page="invoicePerPage"
          :headers="invoiceHeaders"
          :items="invoices"
          :items-length="invoiceTotal"
          :items-per-page-options="itemsPerPageOptions"
          :loading="isLoadingInvoices"
          density="comfortable"
          hover
          no-data-text="No se encontraron facturas SaaS para los filtros seleccionados."
          @update:options="onInvoiceTableOptions"
        >
          <template #item.invoice_number="{ item }">
            <VBtn
              variant="text"
              color="primary"
              size="small"
              class="px-0 font-weight-bold text-none"
              @click="openDetailDialog(item)"
            >
              {{ getInvoiceDisplayNumber(item) }}
            </VBtn>
          </template>

          <template #item.company_name="{ item }">
            <span class="font-weight-medium">{{ item.company_name || item.tenant_id }}</span>
          </template>

          <template #item.seller_name="{ item }">
            <span v-if="item.seller_name">{{ item.seller_name }}</span>
            <span v-else class="text-medium-emphasis">—</span>
          </template>

          <template #item.total_usd="{ item }">
            <span class="font-weight-medium">{{ formatUsd(item.total_usd) }}</span>
          </template>

          <template #item.status="{ item }">
            <VChip size="small" variant="tonal" :color="item.status_color || 'warning'" class="font-weight-bold">
              {{ item.status_label || item.status }}
            </VChip>
          </template>

          <template #item.actions="{ item }">
            <VMenu location="bottom end">
              <template #activator="{ props: menuProps }">
                <VBtn
                  v-bind="menuProps"
                  icon="tabler-dots-vertical"
                  variant="text"
                  size="small"
                  color="secondary"
                  title="Acciones de la factura"
                />
              </template>
              <VList density="compact" min-width="225">
                <VListItem
                  prepend-icon="tabler-eye"
                  title="Ver detalle"
                  @click="openDetailDialog(item)"
                />
                <VListItem
                  v-if="canReceivePayment(item)"
                  prepend-icon="tabler-cash-plus"
                  title="Registrar abono o pago"
                  @click="openPayDialog(item)"
                />
                <VListItem
                  v-if="canMarkReferencePaid(item)"
                  prepend-icon="tabler-circle-check"
                  title="Marcar como pagada (Ref.)"
                  base-color="success"
                  @click="openRefPaidDialog(item)"
                />
                <VListItem
                  prepend-icon="tabler-mail-forward"
                  title="Enviar correo de cobro"
                  @click="openBillingEmailDialog(item)"
                />
                <VListItem
                  prepend-icon="tabler-receipt"
                  title="Ver pagos asociados"
                  @click="filterPaymentsByInvoice(item)"
                />
                <template v-if="canVoidInvoice(item)">
                  <VDivider class="my-1" />
                  <VListItem
                    prepend-icon="tabler-ban"
                    title="Anular factura"
                    base-color="error"
                    @click="openVoidDialog(item)"
                  />
                </template>
              </VList>
            </VMenu>
          </template>
        </VDataTableServer>
      </VWindowItem>

      <!-- Subpestaña: Historial de pagos -->
      <VWindowItem value="payments">
        <div v-if="paymentFilters.saas_invoice_id" class="mb-3 d-flex align-center ga-2">
          <VChip
            color="primary"
            variant="tonal"
            size="small"
            closable
            prepend-icon="tabler-file-invoice"
            @click:close="clearInvoicePaymentFilter"
          >
            Filtrado por factura: {{ activePaymentInvoiceLabel || `#${paymentFilters.saas_invoice_id}` }}
          </VChip>
        </div>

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
              @update:model-value="onPaymentSearchInput"
              @keyup.enter="fetchPayments(true)"
              @click:clear="fetchPayments(true)"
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
              @update:model-value="fetchPayments(true)"
            />
          </VCol>
          <VCol cols="12" sm="4" md="3">
            <VSelect
              v-model="paymentFilters.seller_id"
              :items="sellerFilterItems"
              label="Vendedor"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="fetchPayments(true)"
            />
          </VCol>
          <VCol cols="12" sm="6" md="2">
            <VSelect
              v-model="paymentFilters.status"
              :items="paymentStatusOptions"
              label="Estado"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="fetchPayments(true)"
            />
          </VCol>
          <VCol cols="12" sm="6" md="1" class="d-flex justify-end">
            <VBtn
              icon="tabler-refresh"
              variant="tonal"
              color="primary"
              :loading="isLoadingPayments"
              title="Actualizar pagos"
              @click="fetchPayments(true)"
            />
          </VCol>
        </VRow>

        <VDataTableServer
          v-model:page="paymentPage"
          v-model:items-per-page="paymentPerPage"
          :headers="paymentHeaders"
          :items="payments"
          :items-length="paymentTotal"
          :items-per-page-options="itemsPerPageOptions"
          :loading="isLoadingPayments"
          density="comfortable"
          hover
          no-data-text="No se encontraron pagos para los filtros seleccionados."
          @update:options="onPaymentTableOptions"
        >
          <template #item.receipt_number="{ item }">
            <span class="font-weight-bold text-high-emphasis">{{ getPaymentDisplayNumber(item) }}</span>
          </template>

          <template #item.invoice_number="{ item }">
            <span v-if="getPaymentInvoiceDisplayNumber(item)" class="text-primary font-weight-bold">
              {{ getPaymentInvoiceDisplayNumber(item) }}
            </span>
            <span v-else class="text-medium-emphasis">Pago directo</span>
          </template>

          <template #item.company_name="{ item }">
            <span class="font-weight-medium">{{ item.company_name || item.tenant_id }}</span>
          </template>

          <template #item.paid_at="{ item }">
            <span class="text-caption">{{ formatDateOnly(item.paid_at || item.created_at) }}</span>
          </template>

          <template #item.payment_method="{ item }">
            <div class="d-flex flex-column">
              <span class="text-body-2">{{ formatPaymentMethodLabel(item.payment_method) }}</span>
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
                title="Abrir comprobante en nueva pestaña"
                @click="openProofExternal(item)"
              />
            </div>
            <span v-else class="text-caption text-medium-emphasis">—</span>
          </template>

          <template #item.actions="{ item }">
            <VMenu location="bottom end">
              <template #activator="{ props: menuProps }">
                <VBtn
                  v-bind="menuProps"
                  icon="tabler-dots-vertical"
                  variant="text"
                  size="small"
                  color="secondary"
                  title="Acciones del pago"
                />
              </template>
              <VList density="compact" min-width="190">
                <template v-if="item.status === 'pending'">
                  <VListItem
                    prepend-icon="tabler-check"
                    title="Aprobar pago"
                    base-color="success"
                    @click="handleApprovePayment(item)"
                  />
                  <VListItem
                    prepend-icon="tabler-x"
                    title="Rechazar pago"
                    base-color="error"
                    @click="handleRejectPayment(item)"
                  />
                  <VDivider class="my-1" />
                </template>
                <VListItem
                  prepend-icon="tabler-edit"
                  title="Editar pago y fechas"
                  @click="emit('edit-payment', item)"
                />
                <VListItem
                  prepend-icon="tabler-trash"
                  title="Eliminar pago"
                  base-color="error"
                  @click="handleDeletePayment(item)"
                />
              </VList>
            </VMenu>
          </template>
        </VDataTableServer>
      </VWindowItem>
    </VWindow>

    <!-- MODAL: Emitir Factura -->
    <VDialog v-model="isCreateDialogOpen" max-width="640px" persistent content-class="d-flex">
      <VCard class="detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column" style="max-block-size: 92vh;">
        <VCardTitle class="pa-0 flex-shrink-0">
          <div class="py-3 px-5 header-gradient d-flex align-center shadow-sm">
            <VAvatar color="white" variant="flat" size="40" class="me-3 elevation-1 rounded-lg">
              <VIcon icon="tabler-file-plus" size="24" class="modal-avatar-icon" />
            </VAvatar>
            <div class="d-flex flex-column leading-none">
              <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
                {{ createMode === 'subscription' ? 'Emitir Factura desde Suscripción' : 'Emitir Cargo / Factura Manual' }}
              </h2>
              <div class="d-flex align-center gap-2 mt-1">
                <span class="text-white opacity-75 uppercase font-weight-bold" style="font-size: 0.65rem; letter-spacing: 0.05em;">
                  Generación de facturación SaaS
                </span>
              </div>
            </div>
            <VSpacer />
            <VBtn icon="tabler-x" variant="tonal" color="white" size="small" class="rounded-lg" @click="isCreateDialogOpen = false" />
          </div>
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-5">
          <div v-if="createMode === 'subscription'" class="mb-4">
            <VBtnToggle
              v-model="subscriptionScope"
              color="primary"
              variant="outlined"
              density="compact"
              mandatory
              class="w-100"
            >
              <VBtn value="all" class="flex-grow-1" prepend-icon="tabler-users">
                Todas las suscripciones
              </VBtn>
              <VBtn value="single" class="flex-grow-1" prepend-icon="tabler-user">
                Un solo cliente
              </VBtn>
            </VBtnToggle>
          </div>

          <!-- Modo masivo: todas las suscripciones -->
          <template v-if="isBulkSubscriptionMode">
            <VAlert type="info" variant="tonal" density="compact" class="mb-4">
              Genera una factura por cada periodo vencido o dentro de los días de anticipación para todas las suscripciones activas o en mora. Omite clientes cancelados, de por vida, demos y periodos ya facturados.
            </VAlert>

            <VTextField
              v-model.number="recurringDaysAhead"
              label="Días de anticipación antes del corte"
              type="number"
              min="0"
              max="90"
              variant="outlined"
              density="comfortable"
              hint="Usa 5 para el corte próximo o 30 para emitir el mes completo."
              persistent-hint
              :error-messages="invoiceErrors.days_ahead"
            />

            <VAlert
              v-if="recurringSummary"
              :type="recurringSummary.dry_run ? 'warning' : 'success'"
              variant="tonal"
              density="compact"
              class="mt-4"
            >
              <div class="text-body-2 font-weight-bold mb-1">
                {{ recurringSummary.dry_run ? 'Resultado de la simulación' : 'Resultado de la generación' }}
              </div>
              <div class="text-caption">
                Corte hasta: <strong>{{ recurringSummary.cutoff_date }}</strong> ·
                Suscripciones evaluadas: <strong>{{ recurringSummary.evaluated_subscriptions }}</strong> ·
                Omitidas: <strong>{{ recurringSummary.skipped_subscriptions }}</strong> ·
                Facturas {{ recurringSummary.dry_run ? 'por generar' : 'generadas' }}: <strong>{{ recurringSummary.generated_invoices }}</strong>
                <span v-if="!recurringSummary.dry_run">
                  · Marcadas vencidas: <strong>{{ recurringSummary.marked_overdue ?? 0 }}</strong>
                </span>
              </div>
            </VAlert>
          </template>

          <!-- Modo individual: manual o un cliente -->
          <VRow v-else>
            <VCol cols="12">
              <VSelect
                v-model="invoiceForm.tenant_id"
                :items="billableTenants"
                label="Empresa / Cliente *"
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
        <VCardActions class="py-3 px-5 bg-surface border-t flex-shrink-0">
          <div class="d-flex w-100 gap-3 flex-row">
            <div style="flex: 1 1 0;">
              <VBtn
                color="secondary"
                variant="outlined"
                :height="44"
                block
                class="font-weight-black rounded-lg text-button uppercase"
                :disabled="isSavingInvoice || isSimulatingRecurring"
                @click="isCreateDialogOpen = false"
              >
                Cancelar
              </VBtn>
            </div>
            <template v-if="isBulkSubscriptionMode">
              <div style="flex: 1 1 0;">
                <VBtn
                  color="primary"
                  variant="tonal"
                  :height="44"
                  block
                  class="font-weight-black rounded-lg text-button uppercase"
                  :loading="isSimulatingRecurring"
                  :disabled="isSavingInvoice || isSimulatingRecurring"
                  prepend-icon="tabler-eye"
                  @click="runRecurringGeneration(true)"
                >
                  Simular
                </VBtn>
              </div>
              <div style="flex: 1 1 0;">
                <VBtn
                  color="primary"
                  variant="flat"
                  :height="44"
                  block
                  class="font-weight-black rounded-lg shadow-primary text-button uppercase"
                  :loading="isSavingInvoice"
                  :disabled="isSavingInvoice || isSimulatingRecurring"
                  prepend-icon="tabler-bolt"
                  @click="runRecurringGeneration(false)"
                >
                  Generar Todas
                </VBtn>
              </div>
            </template>
            <div v-else style="flex: 1 1 0;">
              <VBtn
                color="primary"
                variant="flat"
                :height="44"
                block
                class="font-weight-black rounded-lg shadow-primary text-button uppercase"
                :loading="isSavingInvoice"
                :disabled="isSavingInvoice"
                @click="submitCreateInvoice"
              >
                Emitir Factura
              </VBtn>
            </div>
          </div>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Anular Factura -->
    <VDialog v-model="isVoidDialogOpen" max-width="520px" persistent content-class="d-flex">
      <VCard class="detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column">
        <VCardTitle class="pa-0 flex-shrink-0">
          <div class="py-3 px-5 header-gradient d-flex align-center shadow-sm">
            <VAvatar color="white" variant="flat" size="40" class="me-3 elevation-1 rounded-lg">
              <VIcon icon="tabler-file-x" size="24" class="modal-avatar-icon" />
            </VAvatar>
            <div class="d-flex flex-column leading-none">
              <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
                Anular Factura
              </h2>
              <div class="d-flex align-center gap-2 mt-1">
                <span class="text-white opacity-75 uppercase font-weight-bold" style="font-size: 0.65rem; letter-spacing: 0.05em;">
                  Solo permitido si no tiene pagos aprobados
                </span>
              </div>
            </div>
            <VSpacer />
            <VBtn icon="tabler-x" variant="tonal" color="white" size="small" class="rounded-lg" @click="isVoidDialogOpen = false" />
          </div>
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
        <VCardActions class="py-3 px-5 bg-surface border-t flex-shrink-0">
          <div class="d-flex w-100 gap-3 flex-row">
            <div style="flex: 1 1 0;">
              <VBtn
                color="secondary"
                variant="outlined"
                :height="44"
                block
                class="font-weight-black rounded-lg text-button uppercase"
                @click="isVoidDialogOpen = false"
              >
                Cancelar
              </VBtn>
            </div>
            <div style="flex: 1 1 0;">
              <VBtn
                color="error"
                variant="flat"
                :height="44"
                block
                class="font-weight-black rounded-lg text-button uppercase"
                :loading="isVoiding"
                :disabled="isVoiding"
                @click="submitVoidInvoice"
              >
                Confirmar Anulación
              </VBtn>
            </div>
          </div>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Registrar Abono / Pago Total con Comprobante -->
    <VDialog v-model="isPayDialogOpen" max-width="660px" persistent content-class="d-flex">
      <VCard class="detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column" style="max-block-size: 92vh;">
        <VCardTitle class="pa-0 flex-shrink-0">
          <div class="py-3 px-5 header-gradient d-flex align-center shadow-sm">
            <VAvatar color="white" variant="flat" size="40" class="me-3 elevation-1 rounded-lg">
              <VIcon icon="tabler-cash-plus" size="24" class="modal-avatar-icon" />
            </VAvatar>
            <div class="d-flex flex-column leading-none">
              <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
                Registrar Abono / Pago
              </h2>
              <div class="d-flex align-center gap-2 mt-1">
                <span class="text-white opacity-75 uppercase font-weight-bold" style="font-size: 0.65rem; letter-spacing: 0.05em;">
                  {{ getInvoiceDisplayNumber(payTarget) }} · Saldo pendiente: {{ formatUsd(payTarget?.balance_usd) }}
                </span>
              </div>
            </div>
            <VSpacer />
            <VBtn
              icon="tabler-x"
              variant="tonal"
              color="white"
              size="small"
              class="rounded-lg"
              :disabled="isSavingPayment"
              @click="isPayDialogOpen = false"
            />
          </div>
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
                :readonly="payForm.payment_method === 'cash'"
                :hint="payForm.payment_method === 'cash' ? 'Generada automáticamente para efectivo.' : ''"
                :persistent-hint="payForm.payment_method === 'cash'"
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
        <VCardActions class="py-3 px-5 bg-surface border-t flex-shrink-0">
          <div class="d-flex w-100 gap-3 flex-row">
            <div style="flex: 1 1 0;">
              <VBtn
                color="secondary"
                variant="outlined"
                :height="44"
                block
                class="font-weight-black rounded-lg text-button uppercase"
                :disabled="isSavingPayment"
                @click="isPayDialogOpen = false"
              >
                Cancelar
              </VBtn>
            </div>
            <div style="flex: 1 1 0;">
              <VBtn
                color="primary"
                variant="flat"
                :height="44"
                block
                class="font-weight-black rounded-lg shadow-primary text-button uppercase"
                prepend-icon="tabler-check"
                :loading="isSavingPayment"
                :disabled="isSavingPayment"
                @click="submitInvoicePayment"
              >
                Registrar Abono
              </VBtn>
            </div>
          </div>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Preview de comprobante -->
    <VDialog v-model="isProofPreviewOpen" max-width="780px" content-class="d-flex">
      <VCard class="detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column">
        <VCardTitle class="pa-0 flex-shrink-0">
          <div class="py-3 px-5 header-gradient d-flex align-center shadow-sm">
            <VAvatar color="white" variant="flat" size="40" class="me-3 elevation-1 rounded-lg">
              <VIcon icon="tabler-paperclip" size="24" class="modal-avatar-icon" />
            </VAvatar>
            <div class="d-flex flex-column leading-none">
              <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
                Comprobante: {{ proofPreviewTitle }}
              </h2>
              <div class="d-flex align-center gap-2 mt-1">
                <span class="text-white opacity-75 uppercase font-weight-bold" style="font-size: 0.65rem; letter-spacing: 0.05em;">
                  Vista previa del soporte de pago
                </span>
              </div>
            </div>
            <VSpacer />
            <div class="d-flex align-center ga-2">
              <VBtn
                v-if="proofPreviewUrl"
                variant="tonal"
                color="white"
                size="small"
                class="rounded-lg font-weight-bold text-none"
                prepend-icon="tabler-external-link"
                :href="proofPreviewUrl"
                target="_blank"
                rel="noopener"
              >
                Abrir archivo
              </VBtn>
              <VBtn icon="tabler-x" variant="tonal" color="white" size="small" class="rounded-lg" @click="isProofPreviewOpen = false" />
            </div>
          </div>
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-4 text-center">
          <div v-if="isLoadingProof" class="py-10">
            <VProgressCircular indeterminate color="primary" size="40" />
          </div>
          <iframe
            v-else-if="isPdfProof"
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

    <!-- MODAL: Detalle de Factura -->
    <VDialog v-model="isDetailDialogOpen" max-width="720px" content-class="d-flex">
      <VCard class="detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column" style="max-block-size: 92vh;">
        <VCardTitle class="pa-0 flex-shrink-0">
          <div class="py-3 px-5 header-gradient d-flex align-center shadow-sm">
            <VAvatar color="white" variant="flat" size="40" class="me-3 elevation-1 rounded-lg">
              <VIcon icon="tabler-file-invoice" size="24" class="modal-avatar-icon" />
            </VAvatar>
            <div class="d-flex flex-column leading-none">
              <div class="d-flex align-center ga-2 flex-wrap">
                <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
                  Factura {{ getInvoiceDisplayNumber(detailInvoice) }}
                </h2>
                <VChip
                  v-if="detailInvoice"
                  size="small"
                  color="white"
                  variant="tonal"
                  class="font-weight-black rounded-lg"
                >
                  {{ detailInvoice.status_label || detailInvoice.status }}
                </VChip>
              </div>
              <div class="d-flex align-center gap-2 mt-1">
                <span class="text-white opacity-75 uppercase font-weight-bold" style="font-size: 0.65rem; letter-spacing: 0.05em;">
                  {{ detailInvoice?.invoice_number || 'Detalle del cargo SaaS' }}
                </span>
              </div>
            </div>
            <VSpacer />
            <VBtn
              icon="tabler-x"
              variant="tonal"
              color="white"
              size="small"
              class="rounded-lg"
              @click="isDetailDialogOpen = false"
            />
          </div>
        </VCardTitle>

        <VDivider />

        <VCardText v-if="isLoadingDetail" class="pa-10 text-center">
          <VProgressCircular indeterminate color="primary" size="40" />
        </VCardText>

        <VCardText v-else-if="detailInvoice" class="pa-5">
          <VAlert
            v-if="detailInvoice.is_reference_paid"
            type="success"
            variant="tonal"
            density="compact"
            class="mb-4 rounded-lg"
          >
            <strong>Pagada por referencia:</strong> no suma a ingresos, caja ni comisiones de vendedores.
            <div v-if="detailInvoice.reference_paid_reason" class="text-caption mt-1">
              Motivo: {{ detailInvoice.reference_paid_reason }}
            </div>
            <div v-if="detailInvoice.reference_paid_at" class="text-caption">
              Fecha: {{ formatDateTime(detailInvoice.reference_paid_at) }}
            </div>
          </VAlert>

          <VAlert
            v-if="detailInvoice.status === 'voided'"
            type="error"
            variant="tonal"
            density="compact"
            class="mb-4 rounded-lg"
          >
            <strong>Factura anulada.</strong>
            <div v-if="detailInvoice.void_reason" class="text-caption mt-1">
              Motivo: {{ detailInvoice.void_reason }}
            </div>
          </VAlert>

          <!-- Datos principales -->
          <VCard variant="outlined" class="rounded-lg pa-4 mb-4">
            <VRow dense>
              <VCol cols="12" sm="6">
                <div class="text-caption text-medium-emphasis">Cliente</div>
                <div class="text-body-2 font-weight-bold text-high-emphasis">
                  {{ detailInvoice.company_name || detailInvoice.tenant_id }}
                </div>
              </VCol>
              <VCol cols="12" sm="6">
                <div class="text-caption text-medium-emphasis">Vendedor</div>
                <div class="text-body-2 font-weight-medium text-high-emphasis">
                  {{ detailInvoice.seller_name || '—' }}
                </div>
              </VCol>
              <VCol cols="12" sm="6" class="mt-2">
                <div class="text-caption text-medium-emphasis">Periodo facturado</div>
                <div class="text-body-2 font-weight-medium text-high-emphasis">
                  {{ detailInvoice.period_start || '—' }} → {{ detailInvoice.period_end || '—' }}
                </div>
              </VCol>
              <VCol cols="12" sm="6" class="mt-2">
                <div class="text-caption text-medium-emphasis">Vencimiento</div>
                <div class="text-body-2 font-weight-medium text-high-emphasis">
                  {{ detailInvoice.due_date || '—' }}
                </div>
              </VCol>
              <VCol cols="12" sm="6" class="mt-2">
                <div class="text-caption text-medium-emphasis">Folio interno</div>
                <div class="text-body-2 text-high-emphasis">{{ detailInvoice.invoice_number }}</div>
              </VCol>
              <VCol cols="12" sm="6" class="mt-2">
                <div class="text-caption text-medium-emphasis">Plan / Ciclo</div>
                <div class="text-body-2 text-high-emphasis text-capitalize">
                  {{ detailInvoice.plan_code || '—' }} · {{ detailInvoice.billing_cycle || '—' }}
                </div>
              </VCol>
            </VRow>
          </VCard>

          <!-- Resumen financiero -->
          <VRow dense class="mb-4">
            <VCol cols="6" sm="4">
              <VCard variant="tonal" color="secondary" class="pa-3 rounded-lg">
                <div class="text-caption text-medium-emphasis">Subtotal</div>
                <div class="text-body-1 font-weight-bold text-high-emphasis">
                  {{ formatUsd(detailInvoice.subtotal_usd) }}
                </div>
              </VCard>
            </VCol>
            <VCol cols="6" sm="4">
              <VCard variant="tonal" color="secondary" class="pa-3 rounded-lg">
                <div class="text-caption text-medium-emphasis">Descuento</div>
                <div class="text-body-1 font-weight-bold text-high-emphasis">
                  {{ formatUsd(detailInvoice.discount_usd) }}
                </div>
              </VCard>
            </VCol>
            <VCol cols="12" sm="4">
              <VCard variant="tonal" color="primary" class="pa-3 rounded-lg">
                <div class="text-caption">Total factura</div>
                <div class="text-h6 font-weight-bold">
                  {{ formatUsd(detailInvoice.total_usd) }}
                </div>
              </VCard>
            </VCol>
            <VCol cols="6">
              <VCard variant="tonal" color="success" class="pa-3 rounded-lg">
                <div class="text-caption">Pagado</div>
                <div class="text-body-1 font-weight-bold">
                  {{ formatUsd(detailInvoice.paid_usd) }}
                </div>
              </VCard>
            </VCol>
            <VCol cols="6">
              <VCard
                variant="tonal"
                :color="Number(detailInvoice.balance_usd) > 0 ? 'error' : 'secondary'"
                class="pa-3 rounded-lg"
              >
                <div class="text-caption">Saldo pendiente</div>
                <div class="text-body-1 font-weight-bold">
                  {{ formatUsd(detailInvoice.balance_usd) }}
                </div>
              </VCard>
            </VCol>
          </VRow>

          <div v-if="detailInvoice.notes" class="mb-4">
            <div class="text-caption text-medium-emphasis mb-1">Notas</div>
            <div class="text-body-2 pa-3 rounded-lg border text-high-emphasis">
              {{ detailInvoice.notes }}
            </div>
          </div>

          <div v-if="Array.isArray(detailInvoice.payments) && detailInvoice.payments.length > 0">
            <div class="text-subtitle-2 font-weight-bold mb-2">Pagos asociados</div>
            <VList density="compact" class="border rounded-lg">
              <VListItem
                v-for="p in detailInvoice.payments"
                :key="p.id"
                :title="`${getPaymentDisplayNumber(p)} · ${formatPaymentMethodLabel(p.payment_method)}`"
                :subtitle="formatDateTime(p.paid_at || p.created_at)"
              >
                <template #append>
                  <div class="d-flex align-center ga-2">
                    <VChip
                      v-if="p.payment_cycle_label"
                      size="x-small"
                      variant="tonal"
                      :color="p.payment_cycle_type === 'first_month' ? 'info' : 'secondary'"
                    >
                      {{ p.payment_cycle_label }}
                    </VChip>
                    <span class="font-weight-bold text-success">{{ formatUsd(p.amount_usd) }}</span>
                    <VChip size="x-small" variant="tonal" :color="getPaymentStatusColor(p.status)">
                      {{ getPaymentStatusLabel(p.status) }}
                    </VChip>
                  </div>
                </template>
              </VListItem>
            </VList>
          </div>
          <VAlert
            v-else
            variant="tonal"
            color="secondary"
            density="compact"
            icon="tabler-receipt-off"
            class="rounded-lg text-caption"
          >
            Sin pagos registrados para esta factura.
          </VAlert>
        </VCardText>

        <VDivider />

        <!-- Botones inferiores al 100% con estilos explícitos del sistema -->
        <VCardActions class="py-3 px-5 bg-surface border-t flex-shrink-0">
          <div class="d-flex w-100 gap-3 flex-row">
            <div style="flex: 1 1 0;">
              <VBtn
                color="secondary"
                variant="outlined"
                :height="44"
                block
                class="font-weight-black rounded-lg text-button uppercase"
                @click="isDetailDialogOpen = false"
              >
                Cerrar
              </VBtn>
            </div>
            <div
              v-if="detailInvoice && canMarkReferencePaid(detailInvoice)"
              style="flex: 1 1 0;"
            >
              <VBtn
                color="success"
                variant="tonal"
                :height="44"
                block
                class="font-weight-black rounded-lg text-button uppercase"
                prepend-icon="tabler-circle-check"
                @click="openRefPaidDialog(detailInvoice)"
              >
                Marcar Pagada (Ref.)
              </VBtn>
            </div>
            <div
              v-if="detailInvoice && canReceivePayment(detailInvoice)"
              style="flex: 1 1 0;"
            >
              <VBtn
                color="primary"
                variant="flat"
                :height="44"
                block
                class="font-weight-black rounded-lg shadow-primary text-button uppercase"
                prepend-icon="tabler-cash-plus"
                @click="isDetailDialogOpen = false; openPayDialog(detailInvoice)"
              >
                Registrar Abono
              </VBtn>
            </div>
          </div>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Marcar como Pagada por Referencia -->
    <VDialog v-model="isRefPaidDialogOpen" max-width="520px" persistent content-class="d-flex">
      <VCard class="detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column">
        <VCardTitle class="pa-0 flex-shrink-0">
          <div class="py-3 px-5 header-gradient d-flex align-center shadow-sm">
            <VAvatar color="white" variant="flat" size="40" class="me-3 elevation-1 rounded-lg">
              <VIcon icon="tabler-circle-check" size="24" class="modal-avatar-icon" />
            </VAvatar>
            <div class="d-flex flex-column leading-none">
              <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
                Marcar como Pagada (Referencial)
              </h2>
              <div class="d-flex align-center gap-2 mt-1">
                <span class="text-white opacity-75 uppercase font-weight-bold" style="font-size: 0.65rem; letter-spacing: 0.05em;">
                  Sin impacto en caja, ingresos ni comisiones
                </span>
              </div>
            </div>
            <VSpacer />
            <VBtn icon="tabler-x" variant="tonal" color="white" size="small" class="rounded-lg" :disabled="isMarkingRefPaid" @click="isRefPaidDialogOpen = false" />
          </div>
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-5">
          <VAlert type="info" variant="tonal" density="compact" class="mb-4">
            La factura <strong>{{ getInvoiceDisplayNumber(refPaidTarget) }}</strong> quedará marcada como <strong>Pagada (Ref.)</strong>. No creará ningún pago, ni sumará a ingresos, caja ni comisiones de vendedores.
          </VAlert>
          <VTextarea
            v-model="refPaidReason"
            label="Motivo / observación (opcional)"
            placeholder="Ej. Cobrada antes de la migración"
            rows="3"
            variant="outlined"
            density="comfortable"
          />
        </VCardText>
        <VDivider />
        <VCardActions class="py-3 px-5 bg-surface border-t flex-shrink-0">
          <div class="d-flex w-100 gap-3 flex-row">
            <div style="flex: 1 1 0;">
              <VBtn
                color="secondary"
                variant="outlined"
                :height="44"
                block
                class="font-weight-black rounded-lg text-button uppercase"
                :disabled="isMarkingRefPaid"
                @click="isRefPaidDialogOpen = false"
              >
                Cancelar
              </VBtn>
            </div>
            <div style="flex: 1 1 0;">
              <VBtn
                color="primary"
                variant="flat"
                :height="44"
                block
                class="font-weight-black rounded-lg shadow-primary text-button uppercase"
                :loading="isMarkingRefPaid"
                :disabled="isMarkingRefPaid"
                prepend-icon="tabler-circle-check"
                @click="submitMarkReferencePaid"
              >
                Confirmar
              </VBtn>
            </div>
          </div>
        </VCardActions>
      </VCard>
    </VDialog>

    <SaasBillingEmailDialog
      v-model="isBillingEmailDialogOpen"
      :tenant="billingEmailTarget"
      @sent="fetchInvoices"
    />
  </VCardText>
</template>

<style scoped>
.header-gradient {
  background: linear-gradient(135deg, rgb(var(--v-theme-secondary)) 0%, rgb(var(--v-theme-primary)) 100%) !important;
}

.detail-dialog-card {
  border-radius: 12px !important;
}

.modal-avatar-icon {
  color: rgb(var(--v-theme-primary)) !important;
}

.shadow-primary {
  box-shadow: 0 4px 14px 0 rgba(var(--v-theme-primary), 0.39) !important;
}

.leading-none {
  line-height: 1 !important;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), 0.08) !important;
}

.text-button {
  font-size: 0.875rem !important;
  letter-spacing: 1px !important;
}

.uppercase {
  text-transform: uppercase;
}
</style>
