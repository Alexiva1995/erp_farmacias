<script setup>
import axios from '@/plugins/axios'
import { computed, onMounted, reactive, ref, watch } from 'vue'
import SellerRouteVisitDialog from '@/components/saas/SellerRouteVisitDialog.vue'

definePage({
  meta: {
    requiresAuth: true,
  },
})

const currentMonth = () => {
  const now = new Date()
  const month = String(now.getMonth() + 1).padStart(2, '0')
  return `${now.getFullYear()}-${month}`
}

const activeTab = ref('wallet')
const selectedPeriod = ref(currentMonth())
const isLoading = ref(false)
const accessDeniedMessage = ref('')

const snackbar = reactive({
  show: false,
  color: 'success',
  text: '',
})

const showToast = (text, color = 'success') => {
  snackbar.text = text
  snackbar.color = color
  snackbar.show = true
}

const seller = ref(null)
const summary = ref(null)

// Estado de Mi Wallet (comisiones del vendedor paginadas server-side)
const walletItems = ref([])
const walletTotal = ref(0)
const walletPage = ref(1)
const walletPerPage = ref(25)
const loadingWallet = ref(false)
const walletStatusFilter = ref(null)
const walletConceptFilter = ref(null)
const walletSearch = ref('')
const walletSummary = ref({
  total_pending_usd: 0,
  ready_for_payout_usd: 0,
  in_progress_usd: 0,
  paid_total_usd: 0,
  unpaid_count: 0,
  next_cutoff_date: null,
})

const portfolio = ref([])
const portfolioMeta = ref({ current_page: 1, last_page: 1, total: 0 })
const invoices = ref([])
const invoicesMeta = ref({ current_page: 1, last_page: 1, total: 0 })
const payments = ref([])
const paymentsMeta = ref({ current_page: 1, last_page: 1, total: 0 })
const routeLogs = ref([])

const loadingPortfolio = ref(false)
const loadingInvoices = ref(false)
const loadingPayments = ref(false)
const loadingRouteLogs = ref(false)

// Diálogo para reportar pago
const paymentDialog = ref(false)
const paymentSubmitting = ref(false)
const paymentErrors = ref({})
const paymentForm = reactive({
  saas_invoice_id: null,
  amount_usd: '',
  currency: 'USD',
  exchange_rate: 1,
  payment_method: 'transfer',
  reference_number: '',
  paid_at: new Date().toISOString().slice(0, 10),
  notes: '',
  proof: null,
})

// Formulario para registrar jornada de ruta
const routeDialog = ref(false)
const visitDialog = ref(false)
const routeSubmitting = ref(false)
const routeErrors = ref({})
const routeForm = reactive({
  route_date: new Date().toISOString().slice(0, 10),
  visits_count: 0,
  zone: '',
  notes: '',
})

const itemsPerPageOptions = [
  { value: 15, title: '15' },
  { value: 25, title: '25' },
  { value: 50, title: '50' },
]

const walletStatusOptions = [
  { title: 'Todos los estados', value: null },
  { title: 'Pendiente', value: 'pending' },
  { title: 'Corte día 5 (Listo)', value: 'closed_for_payout' },
  { title: 'Pagada', value: 'paid' },
]

const walletConceptOptions = [
  { title: 'Todos los conceptos', value: null },
  { title: 'Comisión Cierre', value: 'first_month_closing' },
  { title: 'Comisión Mensualidad', value: 'recurring' },
  { title: 'Bono por hito', value: 'milestone_bonus' },
  { title: 'Viático de ruta', value: 'per_diem' },
]

const formatMoney = (value) => {
  const num = Number(value || 0)
  return new Intl.NumberFormat('en-US', {
    style: 'currency',
    currency: 'USD',
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(num)
}

const formatDate = (iso) => {
  if (!iso) return '—'
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return String(iso).slice(0, 10)
  return date.toLocaleDateString('es-ES', { dateStyle: 'short' })
}

const statusLabels = {
  active: { text: 'Al día', color: 'success' },
  trial: { text: 'En prueba', color: 'info' },
  grace: { text: 'En gracia', color: 'warning' },
  past_due: { text: 'Vencida', color: 'error' },
  suspended: { text: 'Suspendida', color: 'secondary' },
  pending: { text: 'Pendiente', color: 'warning' },
  partial: { text: 'Parcial', color: 'info' },
  paid: { text: 'Pagada', color: 'success' },
  overdue: { text: 'Vencida', color: 'error' },
  voided: { text: 'Anulada', color: 'secondary' },
  approved: { text: 'Aprobado', color: 'success' },
  rejected: { text: 'Rechazado', color: 'error' },
  validated: { text: 'Validada', color: 'success' },
}

const resolveStatus = (status) => {
  return statusLabels[String(status || '').toLowerCase()] || { text: status || '—', color: 'default' }
}

const metrics = computed(() => summary.value?.metrics || {})
const compensation = computed(() => summary.value?.compensation || {})
const breakdown = computed(() => compensation.value?.alliance_breakdown || {})

const openInvoicesOptions = computed(() =>
  invoices.value
    .filter(inv => ['pending', 'partial', 'overdue'].includes(String(inv.status || '')))
    .map(inv => ({
      title: `${inv.invoice_number} — ${inv.company_name || inv.tenant_id} (Saldo: ${formatMoney(inv.balance_usd)})`,
      value: inv.id,
      balance: Number(inv.balance_usd || 0),
    })),
)

const walletHeaders = [
  { title: 'Fecha', key: 'earned_at', sortable: false },
  { title: 'Cliente', key: 'client_name', sortable: false },
  { title: 'Concepto', key: 'concept_label', sortable: false },
  { title: 'Comisión', key: 'commission_usd', align: 'end', sortable: false },
  { title: 'Estado', key: 'status', align: 'center', sortable: false },
]

const portfolioHeaders = [
  { title: 'Empresa', key: 'company_name' },
  { title: 'Vertical', key: 'vertical' },
  { title: 'Plan', key: 'plan_code' },
  { title: 'Estado', key: 'status' },
  { title: 'Vence', key: 'period_end' },
]

const invoiceHeaders = [
  { title: 'Factura', key: 'invoice_number' },
  { title: 'Cliente', key: 'company_name' },
  { title: 'Vencimiento', key: 'due_date' },
  { title: 'Total', key: 'total_usd' },
  { title: 'Pagado', key: 'paid_usd' },
  { title: 'Saldo', key: 'balance_usd' },
  { title: 'Estado', key: 'status' },
  { title: 'Acción', key: 'actions', sortable: false },
]

const paymentHeaders = [
  { title: 'Recibo', key: 'receipt_number' },
  { title: 'Factura', key: 'invoice_number' },
  { title: 'Cliente', key: 'company_name' },
  { title: 'Monto USD', key: 'amount_usd' },
  { title: 'Método', key: 'payment_method' },
  { title: 'Fecha', key: 'paid_at' },
  { title: 'Estado', key: 'status' },
]

const routeHeaders = [
  { title: 'Fecha', key: 'route_date' },
  { title: 'Visitas', key: 'visits_count' },
  { title: 'Zona', key: 'zone' },
  { title: 'Estado', key: 'status' },
  { title: 'Notas', key: 'notes' },
]

const fetchMe = async () => {
  isLoading.value = true
  accessDeniedMessage.value = ''
  try {
    const { data } = await axios.get('/central/saas/sellers/me', {
      params: { period: selectedPeriod.value },
    })
    seller.value = data?.data?.seller || null
    summary.value = data?.data?.summary || null
  } catch (error) {
    if (error.response?.status === 403 || error.response?.status === 404) {
      accessDeniedMessage.value = error.response?.data?.message || 'No tienes acceso al Portal de Vendedores.'
    } else {
      showToast(error.response?.data?.message || 'Error al cargar el resumen comercial.', 'error')
    }
  } finally {
    isLoading.value = false
  }
}

const fetchWallet = async (resetPage = false) => {
  if (resetPage) walletPage.value = 1
  loadingWallet.value = true
  try {
    const params = {
      page: walletPage.value,
      per_page: walletPerPage.value,
    }
    if (walletStatusFilter.value) params.status = walletStatusFilter.value
    if (walletConceptFilter.value) params.concept = walletConceptFilter.value
    if (walletSearch.value) params.search = walletSearch.value

    const { data } = await axios.get('/central/saas/sellers/me/wallet', { params })
    walletItems.value = Array.isArray(data?.data) ? data.data : []
    walletTotal.value = Number(data?.meta?.total ?? walletItems.value.length)
    if (data?.summary) {
      walletSummary.value = {
        total_pending_usd: Number(data.summary.total_pending_usd ?? 0),
        ready_for_payout_usd: Number(data.summary.ready_for_payout_usd ?? 0),
        in_progress_usd: Number(data.summary.in_progress_usd ?? 0),
        paid_total_usd: Number(data.summary.paid_total_usd ?? 0),
        unpaid_count: Number(data.summary.unpaid_count ?? 0),
        next_cutoff_date: data.summary.next_cutoff_date ?? null,
      }
    }
  } catch (error) {
    showToast(error.response?.data?.message || 'Error al cargar tu wallet de comisiones.', 'error')
  } finally {
    loadingWallet.value = false
  }
}

const onWalletTableOptions = (options) => {
  const nextPage = Number(options?.page || 1)
  const nextPerPage = Number(options?.itemsPerPage || 25)
  if (nextPage === walletPage.value && nextPerPage === walletPerPage.value && walletItems.value.length > 0) {
    return
  }
  walletPage.value = nextPage
  walletPerPage.value = nextPerPage
  fetchWallet()
}

const fetchPortfolio = async (page = 1) => {
  loadingPortfolio.value = true
  try {
    const { data } = await axios.get('/central/saas/sellers/me/portfolio', {
      params: { page, per_page: 25 },
    })
    portfolio.value = Array.isArray(data?.data) ? data.data : []
    portfolioMeta.value = data?.meta || { current_page: 1, last_page: 1, total: portfolio.value.length }
  } catch (error) {
    showToast(error.response?.data?.message || 'Error al cargar tu cartera.', 'error')
  } finally {
    loadingPortfolio.value = false
  }
}

const fetchInvoices = async (page = 1) => {
  loadingInvoices.value = true
  try {
    const { data } = await axios.get('/central/saas/sellers/me/invoices', {
      params: { page, per_page: 25 },
    })
    invoices.value = Array.isArray(data?.data) ? data.data : []
    invoicesMeta.value = data?.meta || { current_page: 1, last_page: 1, total: invoices.value.length }
  } catch (error) {
    showToast(error.response?.data?.message || 'Error al cargar las facturas.', 'error')
  } finally {
    loadingInvoices.value = false
  }
}

const fetchPayments = async (page = 1) => {
  loadingPayments.value = true
  try {
    const { data } = await axios.get('/central/saas/sellers/me/payments', {
      params: { page, per_page: 25 },
    })
    payments.value = Array.isArray(data?.data) ? data.data : []
    paymentsMeta.value = data?.meta || { current_page: 1, last_page: 1, total: payments.value.length }
  } catch (error) {
    showToast(error.response?.data?.message || 'Error al cargar los pagos.', 'error')
  } finally {
    loadingPayments.value = false
  }
}

const fetchRouteLogs = async () => {
  loadingRouteLogs.value = true
  try {
    const { data } = await axios.get('/central/saas/sellers/me/route-logs', {
      params: { period: selectedPeriod.value, per_page: 31 },
    })
    routeLogs.value = Array.isArray(data?.data) ? data.data : []
  } catch (error) {
    showToast(error.response?.data?.message || 'Error al cargar tus jornadas de ruta.', 'error')
  } finally {
    loadingRouteLogs.value = false
  }
}

const loadAll = async () => {
  await fetchMe()
  if (!accessDeniedMessage.value) {
    await Promise.all([
      fetchWallet(true),
      fetchPortfolio(),
      fetchInvoices(),
      fetchPayments(),
      fetchRouteLogs(),
    ])
  }
}

const openReportPayment = (invoice = null) => {
  paymentErrors.value = {}
  paymentForm.saas_invoice_id = invoice?.id ?? null
  paymentForm.amount_usd = invoice?.balance_usd ? Number(invoice.balance_usd).toFixed(2) : ''
  paymentForm.currency = 'USD'
  paymentForm.exchange_rate = 1
  paymentForm.payment_method = 'transfer'
  paymentForm.reference_number = ''
  paymentForm.paid_at = new Date().toISOString().slice(0, 10)
  paymentForm.notes = ''
  paymentForm.proof = null
  paymentDialog.value = true
}

const submitReportPayment = async () => {
  paymentErrors.value = {}
  paymentSubmitting.value = true
  try {
    const formData = new FormData()
    formData.append('saas_invoice_id', String(paymentForm.saas_invoice_id || ''))
    formData.append('amount_usd', String(paymentForm.amount_usd || ''))
    formData.append('currency', paymentForm.currency)
    formData.append('exchange_rate', String(paymentForm.exchange_rate || 1))
    formData.append('payment_method', paymentForm.payment_method)
    if (paymentForm.reference_number) formData.append('reference_number', paymentForm.reference_number)
    if (paymentForm.paid_at) formData.append('paid_at', paymentForm.paid_at)
    if (paymentForm.notes) formData.append('notes', paymentForm.notes)
    const file = Array.isArray(paymentForm.proof) ? paymentForm.proof[0] : paymentForm.proof
    if (file) formData.append('proof', file)

    await axios.post('/central/saas/sellers/me/report-payment', formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })
    paymentDialog.value = false
    showToast('Pago reportado correctamente. Quedó pendiente de aprobación.')
    await Promise.all([fetchInvoices(), fetchPayments(), fetchMe(), fetchWallet()])
  } catch (error) {
    if (error.response?.status === 422) {
      paymentErrors.value = error.response.data?.errors || {}
      if (!Object.keys(paymentErrors.value).length) {
        showToast(error.response.data?.message || 'Revisa los datos del pago.', 'error')
      }
    } else {
      showToast(error.response?.data?.message || 'Error al reportar el pago.', 'error')
    }
  } finally {
    paymentSubmitting.value = false
  }
}

const openRouteLogDialog = () => {
  routeErrors.value = {}
  routeForm.route_date = new Date().toISOString().slice(0, 10)
  routeForm.visits_count = 0
  routeForm.zone = ''
  routeForm.notes = ''
  routeDialog.value = true
}

const submitRouteLog = async () => {
  routeErrors.value = {}
  routeSubmitting.value = true
  try {
    await axios.post('/central/saas/sellers/me/route-logs', {
      route_date: routeForm.route_date,
      visits_count: Number(routeForm.visits_count || 0),
      zone: routeForm.zone || null,
      notes: routeForm.notes || null,
    })
    routeDialog.value = false
    showToast('Jornada de ruta registrada para validación.')
    await Promise.all([fetchRouteLogs(), fetchMe(), fetchWallet()])
  } catch (error) {
    if (error.response?.status === 422) {
      routeErrors.value = error.response.data?.errors || {}
      showToast(error.response.data?.message || 'Revisa los datos de la jornada.', 'error')
    } else {
      showToast(error.response?.data?.message || 'Error al registrar la jornada.', 'error')
    }
  } finally {
    routeSubmitting.value = false
  }
}

watch(selectedPeriod, () => {
  if (!accessDeniedMessage.value) {
    fetchMe()
    fetchRouteLogs()
  }
})

onMounted(() => {
  loadAll()
})
</script>

<template>
  <VContainer fluid class="pa-4">
    <VRow class="mb-4 align-center">
      <VCol cols="12" md="7">
        <h1 class="text-h4 font-weight-bold">
          Portal de Vendedores — Mi Wallet y Cartera
        </h1>
        <p v-if="seller" class="text-body-2 text-medium-emphasis mb-0">
          {{ seller.name }} · Cierre mensual de comisiones el día 5 de cada mes
        </p>
      </VCol>
      <VCol cols="12" md="5" class="d-flex justify-md-end align-center ga-3 flex-wrap">
        <VTextField
          v-model="selectedPeriod"
          type="month"
          label="Período"
          variant="outlined"
          density="compact"
          hide-details
          style="max-width: 190px;"
        />
        <VBtn
          color="primary"
          variant="flat"
          prepend-icon="tabler-receipt"
          :disabled="!!accessDeniedMessage || !openInvoicesOptions.length"
          @click="openReportPayment()"
        >
          Reportar Pago
        </VBtn>
      </VCol>
    </VRow>

    <VAlert
      v-if="accessDeniedMessage"
      type="error"
      variant="tonal"
      class="mb-4"
    >
      {{ accessDeniedMessage }}
    </VAlert>

    <template v-else>
      <VRow v-if="isLoading" class="mb-4">
        <VCol v-for="n in 4" :key="n" cols="12" sm="6" md="3">
          <VSkeletonLoader type="card" />
        </VCol>
      </VRow>

      <VRow v-else class="mb-4">
        <VCol cols="12" sm="6" md="3">
          <VCard variant="tonal" color="warning" class="rounded-lg">
            <VCardText>
              <div class="text-caption">Por Cobrar (Wallet)</div>
              <div class="text-h5 font-weight-bold">{{ formatMoney(walletSummary.total_pending_usd) }}</div>
              <div class="text-caption">{{ walletSummary.unpaid_count }} comisiones abiertas</div>
            </VCardText>
          </VCard>
        </VCol>
        <VCol cols="12" sm="6" md="3">
          <VCard variant="tonal" color="info" class="rounded-lg">
            <VCardText>
              <div class="text-caption">Listo (Corte Día 5)</div>
              <div class="text-h5 font-weight-bold">{{ formatMoney(walletSummary.ready_for_payout_usd) }}</div>
              <div class="text-caption">Próximo cierre: {{ walletSummary.next_cutoff_date || 'Día 5' }}</div>
            </VCardText>
          </VCard>
        </VCol>
        <VCol cols="12" sm="6" md="3">
          <VCard variant="tonal" color="success" class="rounded-lg">
            <VCardText>
              <div class="text-caption">Total Cobrado</div>
              <div class="text-h5 font-weight-bold">{{ formatMoney(walletSummary.paid_total_usd) }}</div>
              <div class="text-caption">Comisiones ya liquidadas</div>
            </VCardText>
          </VCard>
        </VCol>
        <VCol cols="12" sm="6" md="3">
          <VCard class="rounded-lg">
            <VCardText>
              <div class="text-caption text-medium-emphasis">Cartera Activa</div>
              <div class="text-h5 font-weight-bold">{{ metrics.active_clients_count || 0 }} / {{ metrics.total_assigned_clients || 0 }}</div>
              <div class="text-caption">Meta mensual: {{ formatMoney(seller?.monthly_goal_usd) }}</div>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>

      <VCard class="rounded-lg">
        <VTabs v-model="activeTab" color="primary">
          <VTab value="wallet" prepend-icon="tabler-wallet">
            Mi Wallet ({{ walletTotal }})
          </VTab>
          <VTab value="portfolio" prepend-icon="tabler-building-store">
            Mi Cartera ({{ portfolioMeta.total || portfolio.length }})
          </VTab>
          <VTab value="invoices" prepend-icon="tabler-file-invoice">
            Facturas ({{ invoicesMeta.total || invoices.length }})
          </VTab>
          <VTab value="payments" prepend-icon="tabler-cash">
            Pagos ({{ paymentsMeta.total || payments.length }})
          </VTab>
          <VTab value="route-logs" prepend-icon="tabler-map-pin">
            Jornadas de Ruta
          </VTab>
          <VTab value="summary" prepend-icon="tabler-chart-bar">
            Resumen del Período
          </VTab>
        </VTabs>

        <VDivider />

        <VWindow v-model="activeTab">
          <!-- Pestaña: Mi Wallet -->
          <VWindowItem value="wallet">
            <VCardText class="pb-0">
              <VRow dense align="center" class="mb-3">
                <VCol cols="12" sm="4">
                  <VTextField
                    v-model="walletSearch"
                    density="compact"
                    variant="outlined"
                    placeholder="Buscar cliente o concepto..."
                    prepend-inner-icon="tabler-search"
                    hide-details
                    clearable
                    @keyup.enter="fetchWallet(true)"
                    @click:clear="fetchWallet(true)"
                  />
                </VCol>
                <VCol cols="12" sm="3">
                  <VSelect
                    v-model="walletStatusFilter"
                    :items="walletStatusOptions"
                    density="compact"
                    variant="outlined"
                    hide-details
                    @update:model-value="fetchWallet(true)"
                  />
                </VCol>
                <VCol cols="12" sm="3">
                  <VSelect
                    v-model="walletConceptFilter"
                    :items="walletConceptOptions"
                    density="compact"
                    variant="outlined"
                    hide-details
                    @update:model-value="fetchWallet(true)"
                  />
                </VCol>
                <VCol cols="12" sm="2" class="d-flex justify-end">
                  <VBtn
                    variant="tonal"
                    color="primary"
                    prepend-icon="tabler-refresh"
                    :loading="loadingWallet"
                    @click="fetchWallet(true)"
                  >
                    Actualizar
                  </VBtn>
                </VCol>
              </VRow>
            </VCardText>

            <VDataTableServer
              v-model:page="walletPage"
              v-model:items-per-page="walletPerPage"
              :headers="walletHeaders"
              :items="walletItems"
              :items-length="walletTotal"
              :items-per-page-options="itemsPerPageOptions"
              :loading="loadingWallet"
              density="comfortable"
              hover
              @update:options="onWalletTableOptions"
            >
              <template #no-data>
                <div class="py-8 text-center">
                  <VIcon icon="tabler-wallet" size="36" color="secondary" class="mb-2" />
                  <div class="text-subtitle-2 font-weight-medium mb-1">
                    Aún no tienes comisiones registradas en tu wallet
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    Tus comisiones por cierres de 1.er mes, renovaciones recurrentes, bonos por hitos y viáticos aparecerán aquí automáticamente.
                  </div>
                </div>
              </template>

              <template #item.earned_at="{ item }">
                <span class="text-caption">{{ formatDate(item.earned_at) }}</span>
              </template>

              <template #item.client_name="{ item }">
                <span class="font-weight-medium">{{ item.client_name }}</span>
              </template>

              <template #item.concept_label="{ item }">
                <VChip
                  size="small"
                  :color="item.concept_color || 'primary'"
                  variant="tonal"
                  class="font-weight-medium"
                >
                  {{ item.concept_label }}
                </VChip>
              </template>

              <template #item.commission_usd="{ item }">
                <span class="font-weight-bold text-high-emphasis">{{ formatMoney(item.commission_usd) }}</span>
              </template>

              <template #item.status="{ item }">
                <div class="d-flex flex-column align-center">
                  <VChip size="x-small" :color="item.status_color || 'warning'" variant="tonal">
                    {{ item.status_label }}
                  </VChip>
                  <span v-if="item.payout?.paid_at" class="text-caption text-medium-emphasis mt-1">
                    {{ formatDate(item.payout.paid_at) }}
                  </span>
                </div>
              </template>
            </VDataTableServer>
          </VWindowItem>

          <!-- Pestaña: Mi Cartera -->
          <VWindowItem value="portfolio">
            <VDataTable
              :headers="portfolioHeaders"
              :items="portfolio"
              :loading="loadingPortfolio"
              no-data-text="Aún no tienes clientes asignados en tu cartera."
            >
              <template #item.plan_code="{ item }">
                {{ item.subscription?.plan_code || '—' }}
              </template>
              <template #item.status="{ item }">
                <VChip size="small" :color="resolveStatus(item.subscription?.status).color">
                  {{ resolveStatus(item.subscription?.status).text }}
                </VChip>
              </template>
              <template #item.period_end="{ item }">
                {{ item.subscription?.current_period_ends_at || '—' }}
              </template>
            </VDataTable>
          </VWindowItem>

          <!-- Pestaña: Facturas -->
          <VWindowItem value="invoices">
            <VDataTable
              :headers="invoiceHeaders"
              :items="invoices"
              :loading="loadingInvoices"
              no-data-text="No hay facturas emitidas para tu cartera."
            >
              <template #item.company_name="{ item }">
                {{ item.company_name || item.tenant_id }}
              </template>
              <template #item.total_usd="{ item }">
                {{ formatMoney(item.total_usd) }}
              </template>
              <template #item.paid_usd="{ item }">
                {{ formatMoney(item.paid_usd) }}
              </template>
              <template #item.balance_usd="{ item }">
                {{ formatMoney(item.balance_usd) }}
              </template>
              <template #item.status="{ item }">
                <VChip size="small" :color="resolveStatus(item.status).color">
                  {{ resolveStatus(item.status).text }}
                </VChip>
              </template>
              <template #item.actions="{ item }">
                <VBtn
                  v-if="['pending', 'partial', 'overdue'].includes(String(item.status || ''))"
                  size="small"
                  variant="outlined"
                  color="primary"
                  @click="openReportPayment(item)"
                >
                  Reportar
                </VBtn>
              </template>
            </VDataTable>
          </VWindowItem>

          <!-- Pestaña: Pagos -->
          <VWindowItem value="payments">
            <VDataTable
              :headers="paymentHeaders"
              :items="payments"
              :loading="loadingPayments"
              no-data-text="No hay pagos registrados para tu cartera."
            >
              <template #item.amount_usd="{ item }">
                {{ formatMoney(item.amount_usd) }}
              </template>
              <template #item.paid_at="{ item }">
                {{ item.paid_at ? String(item.paid_at).slice(0, 10) : '—' }}
              </template>
              <template #item.status="{ item }">
                <VChip size="small" :color="resolveStatus(item.status).color">
                  {{ resolveStatus(item.status).text }}
                </VChip>
              </template>
            </VDataTable>
          </VWindowItem>

          <!-- Pestaña: Jornadas de Ruta -->
          <VWindowItem value="route-logs">
            <VCardText class="d-flex justify-end flex-wrap ga-2 pb-0">
              <VBtn
                color="primary"
                prepend-icon="tabler-camera-plus"
                @click="visitDialog = true"
              >
                Subir Visita (Foto)
              </VBtn>
              <VBtn
                color="primary"
                variant="outlined"
                prepend-icon="tabler-map-pin-plus"
                @click="openRouteLogDialog"
              >
                Registrar Jornada
              </VBtn>
            </VCardText>
            <VDataTable
              :headers="routeHeaders"
              :items="routeLogs"
              :loading="loadingRouteLogs"
              no-data-text="No hay jornadas de ruta registradas en este período."
            >
              <template #item.visits_count="{ item }">
                <span>{{ item.visits_count }}</span>
                <VChip
                  v-if="(item.visits || []).length > 0"
                  size="x-small"
                  color="info"
                  variant="tonal"
                  class="ms-2"
                >
                  {{ item.visits.length }} fotos
                </VChip>
              </template>
              <template #item.status="{ item }">
                <VChip size="small" :color="resolveStatus(item.status).color">
                  {{ resolveStatus(item.status).text }}
                </VChip>
              </template>
            </VDataTable>
          </VWindowItem>

          <!-- Pestaña: Resumen del Período -->
          <VWindowItem value="summary">
            <VCardText>
              <VRow>
                <VCol cols="12" md="6">
                  <VList density="compact" class="border rounded-lg">
                    <VListItem title="Cobrado 1.er mes (período)" :subtitle="formatMoney(metrics.first_month_collected_usd)" />
                    <VListItem title="Cobrado recurrente (período)" :subtitle="formatMoney(metrics.recurring_collected_usd)" />
                    <VListItem title="Comisión por cierre (1.er mes)" :subtitle="formatMoney(breakdown.closing_commission_usd)" />
                    <VListItem title="Comisión recurrente" :subtitle="`${formatMoney(breakdown.recurring_commission_usd)} (${breakdown.recurring_rate_percent || 0}%)`" />
                    <VListItem title="Bono por nuevos hitos" :subtitle="formatMoney(breakdown.milestone_bonus_usd)" />
                    <VListItem title="Viáticos por jornadas validadas" :subtitle="`${formatMoney(breakdown.per_diem_usd)} (${breakdown.validated_route_days || 0} días)`" />
                  </VList>
                </VCol>
                <VCol cols="12" md="6">
                  <VAlert type="info" variant="tonal" class="mb-3">
                    <div class="font-weight-medium mb-1">Control de hitos sin doble pago</div>
                    <div class="text-body-2">
                      Hitos alcanzados: <strong>{{ breakdown.milestones_reached || 0 }}</strong><br>
                      Ya liquidados: <strong>{{ (breakdown.already_settled_milestones || []).length }}</strong><br>
                      Nuevos por liquidar: <strong>{{ (breakdown.new_milestones_to_pay || []).length }}</strong>
                    </div>
                  </VAlert>
                </VCol>
              </VRow>
            </VCardText>
          </VWindowItem>
        </VWindow>
      </VCard>
    </template>

    <!-- Diálogo Subir Visita con Evidencia Fotográfica -->
    <SellerRouteVisitDialog
      v-model="visitDialog"
      @saved="fetchRouteLogs"
    />

    <!-- Diálogo Reportar Pago -->
    <VDialog v-model="paymentDialog" max-width="580" persistent scrollable>
      <VCard class="rounded-lg">
        <VCardTitle class="pa-4 d-flex align-center justify-space-between">
          <div class="d-flex align-center ga-2">
            <VIcon icon="tabler-receipt" color="primary" />
            <span class="text-h6 font-weight-bold">Reportar Pago de Cartera</span>
          </div>
          <VBtn icon="tabler-x" variant="text" size="small" :disabled="paymentSubmitting" @click="paymentDialog = false" />
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-5">
          <VForm @submit.prevent="submitReportPayment">
            <VRow>
              <VCol cols="12">
                <VSelect
                  v-model="paymentForm.saas_invoice_id"
                  :items="openInvoicesOptions"
                  label="Factura *"
                  variant="outlined"
                  density="comfortable"
                  :disabled="paymentSubmitting"
                  :error-messages="paymentErrors.saas_invoice_id"
                  hide-details="auto"
                />
              </VCol>
              <VCol cols="12" sm="6">
                <VTextField
                  v-model="paymentForm.amount_usd"
                  type="number"
                  step="0.01"
                  prefix="$"
                  label="Monto USD *"
                  variant="outlined"
                  density="comfortable"
                  :disabled="paymentSubmitting"
                  :error-messages="paymentErrors.amount_usd"
                  hide-details="auto"
                />
              </VCol>
              <VCol cols="12" sm="6">
                <VSelect
                  v-model="paymentForm.payment_method"
                  :items="[
                    { title: 'Transferencia', value: 'transfer' },
                    { title: 'Zelle', value: 'zelle' },
                    { title: 'Binance / USDT', value: 'binance' },
                    { title: 'Pago Móvil', value: 'mobile_payment' },
                    { title: 'Efectivo', value: 'cash' },
                  ]"
                  label="Método de pago *"
                  variant="outlined"
                  density="comfortable"
                  :disabled="paymentSubmitting"
                  :error-messages="paymentErrors.payment_method"
                  hide-details="auto"
                />
              </VCol>
              <VCol cols="12" sm="6">
                <VTextField
                  v-model="paymentForm.reference_number"
                  label="Referencia"
                  variant="outlined"
                  density="comfortable"
                  :disabled="paymentSubmitting"
                  :error-messages="paymentErrors.reference_number"
                  hide-details="auto"
                />
              </VCol>
              <VCol cols="12" sm="6">
                <VTextField
                  v-model="paymentForm.paid_at"
                  type="date"
                  label="Fecha del pago"
                  variant="outlined"
                  density="comfortable"
                  :disabled="paymentSubmitting"
                  :error-messages="paymentErrors.paid_at"
                  hide-details="auto"
                />
              </VCol>
              <VCol cols="12">
                <VFileInput
                  v-model="paymentForm.proof"
                  label="Comprobante (opcional)"
                  accept="image/*,application/pdf"
                  variant="outlined"
                  density="comfortable"
                  :disabled="paymentSubmitting"
                  :error-messages="paymentErrors.proof"
                  hide-details="auto"
                />
              </VCol>
              <VCol cols="12">
                <VTextarea
                  v-model="paymentForm.notes"
                  label="Notas"
                  rows="2"
                  variant="outlined"
                  density="comfortable"
                  :disabled="paymentSubmitting"
                  :error-messages="paymentErrors.notes"
                  hide-details="auto"
                />
              </VCol>
            </VRow>
          </VForm>
        </VCardText>
        <VDivider />
        <VCardActions class="pa-4 justify-end ga-2">
          <VBtn variant="outlined" :disabled="paymentSubmitting" @click="paymentDialog = false">
            Cancelar
          </VBtn>
          <VBtn
            color="primary"
            variant="flat"
            prepend-icon="tabler-send"
            :loading="paymentSubmitting"
            :disabled="paymentSubmitting"
            @click="submitReportPayment"
          >
            Enviar Reporte
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Diálogo Registrar Jornada -->
    <VDialog v-model="routeDialog" max-width="500" persistent scrollable>
      <VCard class="rounded-lg">
        <VCardTitle class="pa-4 d-flex align-center justify-space-between">
          <div class="d-flex align-center ga-2">
            <VIcon icon="tabler-map-pin-plus" color="primary" />
            <span class="text-h6 font-weight-bold">Registrar Jornada de Ruta</span>
          </div>
          <VBtn icon="tabler-x" variant="text" size="small" :disabled="routeSubmitting" @click="routeDialog = false" />
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-5">
          <VRow>
            <VCol cols="12" sm="6">
              <VTextField
                v-model="routeForm.route_date"
                type="date"
                label="Fecha *"
                variant="outlined"
                density="comfortable"
                :disabled="routeSubmitting"
                :error-messages="routeErrors.route_date"
                hide-details="auto"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model="routeForm.visits_count"
                type="number"
                min="0"
                label="Visitas realizadas *"
                variant="outlined"
                density="comfortable"
                :disabled="routeSubmitting"
                :error-messages="routeErrors.visits_count"
                hide-details="auto"
              />
            </VCol>
            <VCol cols="12">
              <VTextField
                v-model="routeForm.zone"
                label="Zona / Sector"
                variant="outlined"
                density="comfortable"
                :disabled="routeSubmitting"
                :error-messages="routeErrors.zone"
                hide-details="auto"
              />
            </VCol>
            <VCol cols="12">
              <VTextarea
                v-model="routeForm.notes"
                label="Notas de la jornada"
                rows="2"
                variant="outlined"
                density="comfortable"
                :disabled="routeSubmitting"
                :error-messages="routeErrors.notes"
                hide-details="auto"
              />
            </VCol>
          </VRow>
        </VCardText>
        <VDivider />
        <VCardActions class="pa-4 justify-end ga-2">
          <VBtn variant="outlined" :disabled="routeSubmitting" @click="routeDialog = false">
            Cancelar
          </VBtn>
          <VBtn
            color="primary"
            variant="flat"
            prepend-icon="tabler-device-floppy"
            :loading="routeSubmitting"
            :disabled="routeSubmitting"
            @click="submitRouteLog"
          >
            Guardar Jornada
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VSnackbar v-model="snackbar.show" :color="snackbar.color" location="top end">
      {{ snackbar.text }}
    </VSnackbar>
  </VContainer>
</template>
