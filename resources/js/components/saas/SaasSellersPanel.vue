<script setup>
import { ref, reactive, computed, onMounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'
import { useAuthStore } from '@/stores/auth'
import SaasCompensationConfigDialog from '@/components/saas/SaasCompensationConfigDialog.vue'
import SaasSellerPayoutDialog from '@/components/saas/SaasSellerPayoutDialog.vue'
import SaasSellerFormDialog from '@/components/saas/SaasSellerFormDialog.vue'
import SaasSellerPendingCommissionsDialog from '@/components/saas/SaasSellerPendingCommissionsDialog.vue'

const props = defineProps({
  tenants: {
    type: Array,
    default: () => [],
  },
  syncQuery: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['updated', 'sellers-loaded'])

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()

const isAdmin = computed(() => Boolean(authStore.isAdmin))

const activeSubTab = ref('directory')
const hasLoadedSellers = ref(false)
const hasLoadedAssignments = ref(false)
const hasLoadedPayouts = ref(false)

// Directorio de vendedores (paginación server-side)
const sellers = ref([])
const sellerTotal = ref(0)
const sellerPage = ref(1)
const sellerPerPage = ref(25)
const isLoadingSellers = ref(false)
const isGeneratingAllPending = ref(false)
const sellerSearch = ref('')
const sellerActiveFilter = ref('all')

const itemsPerPageOptions = [
  { value: 15, title: '15' },
  { value: 25, title: '25' },
  { value: 50, title: '50' },
  { value: 100, title: '100' },
]

// Configurador global de compensación y liquidación
const isCompensationConfigOpen = ref(false)
const isPayoutDialogOpen = ref(false)
const payoutTargetSeller = ref(null)
const globalCompensationRules = ref(null)

// Modal de comisiones por cobrar (desglose cliente, monto y concepto)
const isPendingDialogOpen = ref(false)
const pendingTargetSeller = ref(null)

// Contraseña generada (copia única)
const isPasswordModalOpen = ref(false)
const generatedCredentials = reactive({
  name: '',
  email: '',
  username: '',
  password: '',
})

// Modal CRUD de vendedor (componente dedicado)
const isSellerDialogOpen = ref(false)
const editingSeller = ref(null)

// Cartera asignada por vendedor
const isPortfolioDialogOpen = ref(false)
const isLoadingPortfolio = ref(false)
const selectedSeller = ref(null)
const portfolioTenants = ref([])

// Modal de reasignación de tenant
const isAssignDialogOpen = ref(false)
const isSavingAssign = ref(false)
const assignErrors = ref({})
const assignForm = reactive({
  tenant_id: '',
  seller_id: null,
  reason: '',
})

// Historial de reasignaciones (paginación server-side)
const assignments = ref([])
const assignmentTotal = ref(0)
const assignmentPage = ref(1)
const assignmentPerPage = ref(25)
const isLoadingAssignments = ref(false)
const historyTenantFilter = ref(null)
const historySellerFilter = ref(null)

// Historial de cobros / liquidaciones (solo Admin, paginación server-side)
const payoutsHistory = ref([])
const payoutsTotal = ref(0)
const payoutsPaidTotalUsd = ref(0)
const payoutsPage = ref(1)
const payoutsPerPage = ref(25)
const isLoadingPayouts = ref(false)
const payoutSellerFilter = ref(null)
const payoutMethodFilter = ref(null)
const payoutFromFilter = ref('')
const payoutToFilter = ref('')
const payoutSearch = ref('')

const paymentMethodOptions = [
  { title: 'Todos los métodos', value: null },
  { title: 'Transferencia', value: 'transfer' },
  { title: 'Zelle', value: 'zelle' },
  { title: 'Binance / USDT', value: 'binance' },
  { title: 'Pago Móvil', value: 'pago_movil' },
  { title: 'Efectivo', value: 'cash' },
  { title: 'Otro', value: 'other' },
]

const sellerHeaders = [
  { title: 'Vendedor', key: 'name', sortable: true },
  { title: 'Meta Mensual', key: 'monthly_goal_usd', align: 'end', sortable: true },
  { title: 'Comisiones Pendientes', key: 'pending_commissions_usd', align: 'end', sortable: false },
  { title: 'Cartera', key: 'tenants_count', align: 'center', sortable: true },
  { title: 'Estado', key: 'is_active', align: 'center', sortable: false },
  { title: 'Acciones', key: 'actions', align: 'end', sortable: false },
]

const portfolioHeaders = [
  { title: 'Empresa', key: 'company_name', sortable: true },
  { title: 'Vertical', key: 'vertical', sortable: false },
  { title: 'Plan', key: 'plan', sortable: false },
  { title: 'Estado', key: 'subscription_status', sortable: false },
  { title: 'Vencimiento', key: 'billing_date', sortable: false },
  { title: 'Acciones', key: 'actions', align: 'end', sortable: false },
]

const assignmentHeaders = [
  { title: 'Fecha', key: 'assigned_at', sortable: true },
  { title: 'Cliente (Tenant)', key: 'tenant', sortable: false },
  { title: 'Vendedor Anterior', key: 'previous_seller', sortable: false },
  { title: 'Nuevo Vendedor', key: 'new_seller', sortable: false },
  { title: 'Motivo', key: 'reason', sortable: false },
  { title: 'Responsable', key: 'assigned_by_name', sortable: false },
]

const payoutHistoryHeaders = [
  { title: 'Fecha Pago', key: 'paid_at', sortable: false },
  { title: 'Vendedor', key: 'seller_name', sortable: false },
  { title: 'Período', key: 'period_from', sortable: false },
  { title: 'Comisiones', key: 'commissions_count', align: 'center', sortable: false },
  { title: 'Método / Ref.', key: 'payment_method', sortable: false },
  { title: 'Total USD', key: 'total_usd', align: 'end', sortable: false },
  { title: 'Acciones', key: 'actions', align: 'end', sortable: false },
]

const selectableTenants = computed(() =>
  props.tenants
    .filter(t => !(t.is_orphan ?? t.raw?.is_orphan) && !(t.is_master ?? t.raw?.is_master))
    .map(t => ({
      title: `${t.company_name || t.id} (${t.id})`,
      value: t.id,
      seller_id: t.seller_id ?? null,
    })),
)

const sellerSelectItems = computed(() =>
  sellers.value.map(s => ({
    title: `${s.name}${s.is_active ? '' : ' [Inactivo]'}`,
    value: s.id,
  })),
)

const formatUsd = (val) =>
  `$${Number(val || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`

const formatPlanLabel = (planCode) => {
  const normalized = String(planCode || 'basic').toLowerCase()
  if (normalized === 'basic' || normalized === 'esencial') return 'Esencial'
  if (normalized === 'pro') return 'Pro'
  return planCode
}

const formatVerticalLabel = (vertical) => {
  const map = {
    pharmacy: 'Farmacia',
    restaurant: 'Restaurante',
    minimarket: 'Minimarket',
    sports_rental: 'Alquiler Deportivo',
    saas_admin: 'Consola SaaS',
  }
  return map[vertical] || 'Farmacia'
}

const formatPaymentMethod = (method) => {
  const map = {
    transfer: 'Transferencia',
    zelle: 'Zelle',
    binance: 'Binance / USDT',
    pago_movil: 'Pago Móvil',
    cash: 'Efectivo',
    other: 'Otro',
  }
  return map[method] || method || '—'
}

const formatDateTime = (iso) => {
  if (!iso) return '—'
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  return date.toLocaleString('es-ES', { dateStyle: 'short', timeStyle: 'short' })
}

const openPayoutDialog = (seller) => {
  payoutTargetSeller.value = seller
  isPayoutDialogOpen.value = true
}

const openPendingCommissions = (seller) => {
  pendingTargetSeller.value = seller
  isPendingDialogOpen.value = true
}

const fetchGlobalRules = async () => {
  try {
    const { data } = await axios.get('/central/saas/sellers/compensation-rules')
    globalCompensationRules.value = data?.data || null
  } catch {
    // Silencioso si el rol no tiene permiso
  }
}

const fetchSellers = async (resetPage = false) => {
  if (resetPage) sellerPage.value = 1
  isLoadingSellers.value = true
  try {
    const params = {
      page: sellerPage.value,
      per_page: sellerPerPage.value,
    }
    if (sellerSearch.value) params.search = sellerSearch.value
    if (sellerActiveFilter.value !== 'all') {
      params.is_active = sellerActiveFilter.value === 'active' ? 1 : 0
    }
    const { data } = await axios.get('/central/saas/sellers', { params })
    sellers.value = data?.data || []
    sellerTotal.value = Number(data?.meta?.total ?? sellers.value.length)
    emit('sellers-loaded', sellers.value)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar los vendedores SaaS.')
  } finally {
    isLoadingSellers.value = false
  }
}

const generateAllPendingCommissions = async (recalculate = false) => {
  const confirmed = await confirmDialog({
    title: recalculate ? 'Corregir y recalcular comisiones generadas' : 'Generar todas las comisiones pendientes',
    text: recalculate
      ? 'Se corregirán todas las comisiones no pagadas (cierre 1.er mes al 100%, mensualidades al porcentaje asignado y conceptos limpios) y se generarán las faltantes.'
      : 'Se sincronizarán todos los pagos aprobados sin comisión (cierre 1.er mes al 100%, mensualidades, hitos y viáticos validados) para todos los vendedores sin duplicar registros existentes.',
    confirmButtonText: recalculate ? 'Sí, corregir ahora' : 'Sí, generar ahora',
  })
  if (!confirmed) return

  isGeneratingAllPending.value = true
  try {
    const { data } = await axios.post('/central/saas/sellers/commissions/generate-pending', {
      recalculate,
    })
    const created = Number(data?.data?.commissions_created ?? 0)
    const updated = Number(data?.data?.commissions_updated ?? 0)
    const amount = Number(data?.data?.total_generated_usd ?? 0)
    if (recalculate) {
      if (updated > 0 || created > 0) {
        toast.success(`Corregidas ${updated} y generadas ${created} comisiones pendientes.`)
      } else {
        toast.info('Todas las comisiones ya tienen los montos y conceptos correctos.')
      }
    } else if (created > 0) {
      toast.success(`Generadas ${created} comisiones pendientes por ${formatUsd(amount)}.`)
    } else {
      toast.info('Todos los vendedores ya están al día; no había comisiones nuevas por generar.')
    }
    await fetchSellers()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudieron procesar las comisiones pendientes.')
  } finally {
    isGeneratingAllPending.value = false
  }
}

const onSellerTableOptions = (options) => {
  const nextPage = Number(options?.page || 1)
  const nextPerPage = Number(options?.itemsPerPage || 25)
  if (nextPage === sellerPage.value && nextPerPage === sellerPerPage.value && sellers.value.length > 0) {
    return
  }
  sellerPage.value = nextPage
  sellerPerPage.value = nextPerPage
  fetchSellers()
}

const fetchAssignments = async (resetPage = false) => {
  if (resetPage) assignmentPage.value = 1
  isLoadingAssignments.value = true
  try {
    const params = {
      page: assignmentPage.value,
      per_page: assignmentPerPage.value,
    }
    if (historyTenantFilter.value) params.tenant_id = historyTenantFilter.value
    if (historySellerFilter.value) params.seller_id = historySellerFilter.value
    const { data } = await axios.get('/central/saas/sellers/assignments', { params })
    assignments.value = data?.data || []
    assignmentTotal.value = Number(data?.meta?.total ?? assignments.value.length)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar el historial de reasignaciones.')
  } finally {
    isLoadingAssignments.value = false
  }
}

const onAssignmentTableOptions = (options) => {
  const nextPage = Number(options?.page || 1)
  const nextPerPage = Number(options?.itemsPerPage || 25)
  if (nextPage === assignmentPage.value && nextPerPage === assignmentPerPage.value && assignments.value.length > 0) {
    return
  }
  assignmentPage.value = nextPage
  assignmentPerPage.value = nextPerPage
  fetchAssignments()
}

const fetchPayoutsHistory = async (resetPage = false) => {
  if (!isAdmin.value) return
  if (resetPage) payoutsPage.value = 1
  isLoadingPayouts.value = true
  try {
    const params = {
      page: payoutsPage.value,
      per_page: payoutsPerPage.value,
    }
    if (payoutSellerFilter.value) params.seller_id = payoutSellerFilter.value
    if (payoutMethodFilter.value) params.payment_method = payoutMethodFilter.value
    if (payoutFromFilter.value) params.from = payoutFromFilter.value
    if (payoutToFilter.value) params.to = payoutToFilter.value
    if (payoutSearch.value) params.search = payoutSearch.value

    const { data } = await axios.get('/central/saas/sellers/payouts', { params })
    payoutsHistory.value = Array.isArray(data?.data) ? data.data : []
    payoutsTotal.value = Number(data?.meta?.total ?? payoutsHistory.value.length)
    payoutsPaidTotalUsd.value = Number(data?.meta?.paid_total_usd ?? 0)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar el historial de cobros.')
  } finally {
    isLoadingPayouts.value = false
  }
}

const onPayoutsTableOptions = (options) => {
  const nextPage = Number(options?.page || 1)
  const nextPerPage = Number(options?.itemsPerPage || 25)
  if (nextPage === payoutsPage.value && nextPerPage === payoutsPerPage.value && payoutsHistory.value.length > 0) {
    return
  }
  payoutsPage.value = nextPage
  payoutsPerPage.value = nextPerPage
  fetchPayoutsHistory()
}

const revertPayoutFromHistory = async (payout) => {
  const confirmed = await confirmDialog({
    title: 'Revertir liquidación',
    text: `¿Eliminar el pago de ${formatUsd(payout.total_usd)} a ${payout.seller_name || 'vendedor'}, revertir gasto/egreso y reabrir sus comisiones?`,
    icon: 'warning',
    confirmButtonText: 'Eliminar y revertir',
  })
  if (!confirmed) return

  try {
    const { data } = await axios.delete(`/central/saas/sellers/${payout.seller_id}/payouts/${payout.id}`)
    toast.success(data?.message || 'Liquidación eliminada y comisiones reabiertas.')
    await Promise.all([fetchPayoutsHistory(), fetchSellers()])
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo revertir la liquidación.')
  }
}

const openCreateSeller = () => {
  editingSeller.value = null
  isSellerDialogOpen.value = true
}

const openEditSeller = (seller) => {
  editingSeller.value = seller
  isSellerDialogOpen.value = true
}

const copyToClipboard = async (text) => {
  try {
    await navigator.clipboard.writeText(text)
    toast.success('Contraseña copiada al portapapeles.')
  } catch {
    toast.error('No se pudo copiar automáticamente; selecciónala manualmente.')
  }
}

const handleSellerSaved = async (payload) => {
  if (payload?.passwordOnly && payload?.credentials) {
    Object.assign(generatedCredentials, payload.credentials)
    isPasswordModalOpen.value = true
    return
  }

  const savedSeller = payload?.seller
  if (savedSeller?.generated_password) {
    Object.assign(generatedCredentials, {
      name: savedSeller.name || payload.fallbackName || '',
      email: savedSeller.access_user?.email || payload.fallbackEmail || '',
      username: savedSeller.access_user?.username || '',
      password: savedSeller.generated_password,
    })
    isPasswordModalOpen.value = true
  }

  await fetchSellers()
  emit('updated')
}

const handlePayoutSaved = async () => {
  await fetchSellers()
  if (hasLoadedPayouts.value && isAdmin.value) {
    await fetchPayoutsHistory()
  }
}

const confirmDeleteSeller = async (seller) => {
  const confirmed = await confirmDialog({
    title: 'Eliminar vendedor',
    text: `¿Deseas eliminar lógicamente al vendedor "${seller.name}"?`,
    confirmButtonText: 'Sí, eliminar',
  })
  if (!confirmed) return

  try {
    await axios.delete(`/central/saas/sellers/${seller.id}`)
    toast.success('Vendedor eliminado exitosamente.')
    await fetchSellers()
    emit('updated')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo eliminar el vendedor.')
  }
}

const openPortfolioDialog = async (seller) => {
  selectedSeller.value = seller
  portfolioTenants.value = []
  isPortfolioDialogOpen.value = true
  isLoadingPortfolio.value = true
  try {
    const { data } = await axios.get(`/central/saas/sellers/${seller.id}/portfolio`, {
      params: { per_page: 100 },
    })
    portfolioTenants.value = data?.data || []
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar la cartera del vendedor.')
  } finally {
    isLoadingPortfolio.value = false
  }
}

const openAssignDialog = (tenantId = '', currentSellerId = null) => {
  assignErrors.value = {}
  assignForm.tenant_id = tenantId || ''
  assignForm.seller_id = currentSellerId ?? null
  assignForm.reason = ''
  isAssignDialogOpen.value = true
}

const submitAssignment = async () => {
  if (!assignForm.tenant_id) {
    toast.error('Selecciona el cliente (tenant) a asignar.')
    return
  }
  isSavingAssign.value = true
  assignErrors.value = {}
  try {
    await axios.post('/central/saas/sellers/assign-tenant', {
      tenant_id: assignForm.tenant_id,
      seller_id: assignForm.seller_id || null,
      reason: assignForm.reason || null,
    })
    toast.success('Cartera del cliente actualizada exitosamente.')
    isAssignDialogOpen.value = false
    await Promise.all([fetchSellers(), fetchAssignments()])
    if (isPortfolioDialogOpen.value && selectedSeller.value) {
      await openPortfolioDialog(selectedSeller.value)
    }
    emit('updated')
  } catch (error) {
    if (error?.response?.status === 422 && error?.response?.data?.errors) {
      assignErrors.value = error.response.data.errors
    }
    toast.error(error?.response?.data?.message || 'No se pudo actualizar la asignación.')
  } finally {
    isSavingAssign.value = false
  }
}

const handleGlobalRulesSaved = (rules) => {
  globalCompensationRules.value = rules || null
}

const hydrateFromQuery = () => {
  if (!props.syncQuery) return
  const q = route.query || {}
  const allowedTabs = isAdmin.value ? ['directory', 'payouts', 'history'] : ['directory', 'history']
  const tab = typeof q.tab === 'string' && allowedTabs.includes(q.tab) ? q.tab : 'directory'
  activeSubTab.value = tab

  if (tab === 'history') {
    historyTenantFilter.value = typeof q.tenant_id === 'string' && q.tenant_id ? q.tenant_id : null
    const sellerNum = typeof q.seller_id === 'string' && q.seller_id ? Number(q.seller_id) : null
    historySellerFilter.value = sellerNum && !Number.isNaN(sellerNum) ? sellerNum : null
  } else if (tab === 'payouts') {
    const sellerNum = typeof q.seller_id === 'string' && q.seller_id ? Number(q.seller_id) : null
    payoutSellerFilter.value = sellerNum && !Number.isNaN(sellerNum) ? sellerNum : null
  } else {
    sellerSearch.value = typeof q.search === 'string' ? q.search : ''
    sellerActiveFilter.value = typeof q.active === 'string' && ['all', 'active', 'inactive'].includes(q.active)
      ? q.active
      : 'all'
  }
}

const syncFiltersToQuery = () => {
  if (!props.syncQuery) return
  const nextQuery = {}
  if (activeSubTab.value && activeSubTab.value !== 'directory') {
    nextQuery.tab = activeSubTab.value
  }

  if (activeSubTab.value === 'history') {
    if (historyTenantFilter.value) nextQuery.tenant_id = String(historyTenantFilter.value)
    if (historySellerFilter.value) nextQuery.seller_id = String(historySellerFilter.value)
  } else if (activeSubTab.value === 'payouts') {
    if (payoutSellerFilter.value) nextQuery.seller_id = String(payoutSellerFilter.value)
  } else {
    if (sellerSearch.value) nextQuery.search = sellerSearch.value
    if (sellerActiveFilter.value && sellerActiveFilter.value !== 'all') {
      nextQuery.active = sellerActiveFilter.value
    }
  }

  router.replace({ query: nextQuery }).catch(() => {})
}

watch(activeSubTab, (nextTab) => {
  if (props.syncQuery) syncFiltersToQuery()
  if (nextTab === 'directory' && !hasLoadedSellers.value) {
    hasLoadedSellers.value = true
    fetchSellers()
  } else if (nextTab === 'history' && !hasLoadedAssignments.value) {
    hasLoadedAssignments.value = true
    fetchAssignments()
  } else if (nextTab === 'payouts' && isAdmin.value && !hasLoadedPayouts.value) {
    hasLoadedPayouts.value = true
    fetchPayoutsHistory()
  }
})

watch([sellerSearch, sellerActiveFilter], () => {
  if (props.syncQuery && activeSubTab.value === 'directory') {
    syncFiltersToQuery()
  }
})

watch([historyTenantFilter, historySellerFilter], () => {
  if (props.syncQuery && activeSubTab.value === 'history') {
    syncFiltersToQuery()
  }
})

watch(payoutSellerFilter, () => {
  if (props.syncQuery && activeSubTab.value === 'payouts') {
    syncFiltersToQuery()
  }
})

onMounted(async () => {
  if (props.syncQuery) {
    hydrateFromQuery()
    if (activeSubTab.value === 'history') {
      hasLoadedAssignments.value = true
      hasLoadedSellers.value = true
      await Promise.all([fetchAssignments(), fetchSellers()])
    } else if (activeSubTab.value === 'payouts' && isAdmin.value) {
      hasLoadedPayouts.value = true
      hasLoadedSellers.value = true
      await Promise.all([fetchPayoutsHistory(), fetchSellers()])
    } else {
      hasLoadedSellers.value = true
      await Promise.all([fetchSellers(), fetchGlobalRules()])
    }
    return
  }

  hasLoadedSellers.value = true
  hasLoadedAssignments.value = true
  await Promise.all([fetchSellers(), fetchAssignments(), fetchGlobalRules()])
})

defineExpose({
  reload: () => {
    if (props.syncQuery) {
      if (activeSubTab.value === 'history') return fetchAssignments()
      if (activeSubTab.value === 'payouts' && isAdmin.value) return fetchPayoutsHistory()
      return Promise.all([fetchSellers(), fetchGlobalRules()])
    }
    return Promise.all([fetchSellers(), fetchAssignments(), fetchGlobalRules()])
  },
})
</script>

<template>
  <VCardText class="pa-5">
    <div class="d-flex flex-wrap align-center justify-space-between ga-3 mb-4">
      <div>
        <h3 class="text-h6 font-weight-bold mb-0">
          Vendedores y Comisiones Comerciales
        </h3>
        <p class="text-caption text-medium-emphasis mb-0">
          Control de metas, comisiones pendientes por liquidar (cierre día 5 de cada mes) y cartera asignada.
        </p>
      </div>

      <div class="d-flex flex-wrap ga-2">
        <VBtn
          v-if="isAdmin"
          size="small"
          color="secondary"
          variant="outlined"
          prepend-icon="tabler-refresh-alert"
          :loading="isGeneratingAllPending"
          :disabled="isGeneratingAllPending"
          @click="generateAllPendingCommissions(true)"
        >
          Corregir Ya Generadas
        </VBtn>
        <VBtn
          v-if="isAdmin"
          size="small"
          color="secondary"
          variant="outlined"
          prepend-icon="tabler-sparkles"
          :loading="isGeneratingAllPending"
          :disabled="isGeneratingAllPending"
          @click="generateAllPendingCommissions(false)"
        >
          Generar Pendientes
        </VBtn>
        <VBtn
          v-if="isAdmin"
          size="small"
          color="secondary"
          variant="outlined"
          prepend-icon="tabler-settings-dollar"
          @click="isCompensationConfigOpen = true"
        >
          Reglas de Compensación
        </VBtn>
        <VBtn
          v-if="isAdmin"
          size="small"
          color="secondary"
          variant="outlined"
          prepend-icon="tabler-transfer"
          @click="openAssignDialog()"
        >
          Reasignar Cliente
        </VBtn>
        <VBtn
          v-if="isAdmin"
          size="small"
          color="primary"
          variant="flat"
          prepend-icon="tabler-user-plus"
          @click="openCreateSeller"
        >
          Nuevo Vendedor
        </VBtn>
      </div>
    </div>

    <VTabs v-model="activeSubTab" color="primary" density="compact" class="mb-4 border-b">
      <VTab value="directory" prepend-icon="tabler-users">
        Directorio ({{ sellerTotal }})
      </VTab>
      <VTab v-if="isAdmin" value="payouts" prepend-icon="tabler-receipt-dollar">
        Historial de Cobros ({{ payoutsTotal }})
      </VTab>
      <VTab value="history" prepend-icon="tabler-history">
        Historial de Reasignaciones ({{ assignmentTotal }})
      </VTab>
    </VTabs>

    <VWindow v-model="activeSubTab">
      <!-- Subpestaña: Directorio -->
      <VWindowItem value="directory">
        <VRow align="center" class="mb-3">
          <VCol cols="12" sm="5">
            <VTextField
              v-model="sellerSearch"
              density="compact"
              variant="outlined"
              placeholder="Buscar vendedor por nombre..."
              prepend-inner-icon="tabler-search"
              hide-details
              clearable
              @keyup.enter="fetchSellers(true)"
              @click:clear="fetchSellers(true)"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VSelect
              v-model="sellerActiveFilter"
              :items="[
                { title: 'Todos', value: 'all' },
                { title: 'Solo activos', value: 'active' },
                { title: 'Solo inactivos', value: 'inactive' },
              ]"
              density="compact"
              variant="outlined"
              hide-details
              @update:model-value="fetchSellers(true)"
            />
          </VCol>
          <VCol cols="12" sm="3" class="d-flex justify-end">
            <VBtn
              variant="tonal"
              color="primary"
              prepend-icon="tabler-refresh"
              :loading="isLoadingSellers"
              @click="fetchSellers(true)"
            >
              Actualizar
            </VBtn>
          </VCol>
        </VRow>

        <VDataTableServer
          v-model:page="sellerPage"
          v-model:items-per-page="sellerPerPage"
          :headers="sellerHeaders"
          :items="sellers"
          :items-length="sellerTotal"
          :items-per-page-options="itemsPerPageOptions"
          :loading="isLoadingSellers"
          density="comfortable"
          hover
          no-data-text="No hay vendedores SaaS registrados todavía."
          @update:options="onSellerTableOptions"
        >
          <template #item.name="{ item }">
            <span class="font-weight-bold text-high-emphasis">{{ item.name }}</span>
          </template>

          <template #item.monthly_goal_usd="{ item }">
            {{ formatUsd(item.monthly_goal_usd) }}
          </template>

          <template #item.pending_commissions_usd="{ item }">
            <VBtn
              size="small"
              variant="tonal"
              :color="Number(item.pending_commissions_usd || 0) > 0 ? 'warning' : 'success'"
              prepend-icon="tabler-wallet"
              @click="openPendingCommissions(item)"
            >
              {{ formatUsd(item.pending_commissions_usd) }}
            </VBtn>
          </template>

          <template #item.tenants_count="{ item }">
            <VBtn
              size="small"
              variant="tonal"
              color="info"
              prepend-icon="tabler-building-store"
              @click="openPortfolioDialog(item)"
            >
              {{ item.tenants_count ?? 0 }}
            </VBtn>
          </template>

          <template #item.is_active="{ item }">
            <VChip
              size="x-small"
              :color="item.is_active ? 'success' : 'secondary'"
              variant="tonal"
            >
              {{ item.is_active ? 'Activo' : 'Inactivo' }}
            </VChip>
          </template>

          <template #item.actions="{ item }">
            <div class="d-flex justify-end ga-1">
              <VBtn
                icon="tabler-wallet"
                variant="text"
                size="small"
                color="warning"
                title="Ver comisiones por cobrar"
                @click="openPendingCommissions(item)"
              />
              <VBtn
                v-if="isAdmin"
                icon="tabler-cash-banknote"
                variant="text"
                size="small"
                color="primary"
                title="Liquidar comisiones (Gasto / Egreso)"
                @click="openPayoutDialog(item)"
              />
              <VBtn
                icon="tabler-briefcase"
                variant="text"
                size="small"
                color="info"
                title="Ver cartera asignada"
                @click="openPortfolioDialog(item)"
              />
              <VBtn
                v-if="isAdmin"
                icon="tabler-edit"
                variant="text"
                size="small"
                color="primary"
                title="Editar vendedor"
                @click="openEditSeller(item)"
              />
              <VBtn
                v-if="isAdmin"
                icon="tabler-trash"
                variant="text"
                size="small"
                color="error"
                title="Eliminar vendedor"
                @click="confirmDeleteSeller(item)"
              />
            </div>
          </template>
        </VDataTableServer>
      </VWindowItem>

      <!-- Subpestaña: Historial de Cobros / Liquidaciones (solo Admin) -->
      <VWindowItem v-if="isAdmin" value="payouts">
        <VRow dense align="center" class="mb-3">
          <VCol cols="12" sm="3">
            <VSelect
              v-model="payoutSellerFilter"
              :items="sellerSelectItems"
              label="Vendedor"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="fetchPayoutsHistory(true)"
            />
          </VCol>
          <VCol cols="12" sm="2">
            <VSelect
              v-model="payoutMethodFilter"
              :items="paymentMethodOptions"
              label="Método"
              density="compact"
              variant="outlined"
              hide-details
              @update:model-value="fetchPayoutsHistory(true)"
            />
          </VCol>
          <VCol cols="6" sm="2">
            <VTextField
              v-model="payoutFromFilter"
              label="Desde"
              type="date"
              density="compact"
              variant="outlined"
              hide-details
              @change="fetchPayoutsHistory(true)"
            />
          </VCol>
          <VCol cols="6" sm="2">
            <VTextField
              v-model="payoutToFilter"
              label="Hasta"
              type="date"
              density="compact"
              variant="outlined"
              hide-details
              @change="fetchPayoutsHistory(true)"
            />
          </VCol>
          <VCol cols="12" sm="3" class="d-flex align-center justify-end ga-2">
            <VChip color="success" variant="tonal" size="small" class="font-weight-bold">
              Total: {{ formatUsd(payoutsPaidTotalUsd) }}
            </VChip>
            <VBtn
              variant="tonal"
              color="primary"
              size="small"
              icon="tabler-refresh"
              :loading="isLoadingPayouts"
              title="Actualizar"
              @click="fetchPayoutsHistory(true)"
            />
          </VCol>
        </VRow>

        <VDataTableServer
          v-model:page="payoutsPage"
          v-model:items-per-page="payoutsPerPage"
          :headers="payoutHistoryHeaders"
          :items="payoutsHistory"
          :items-length="payoutsTotal"
          :items-per-page-options="itemsPerPageOptions"
          :loading="isLoadingPayouts"
          density="comfortable"
          hover
          no-data-text="No se han registrado cobros o liquidaciones de comisiones todavía."
          @update:options="onPayoutsTableOptions"
        >
          <template #item.paid_at="{ item }">
            <span class="text-caption">{{ formatDateTime(item.paid_at) }}</span>
          </template>

          <template #item.seller_name="{ item }">
            <span class="font-weight-medium">{{ item.seller_name || `Vendedor #${item.seller_id}` }}</span>
          </template>

          <template #item.period_from="{ item }">
            <span class="text-caption">{{ item.period_from }} → {{ item.period_to }}</span>
          </template>

          <template #item.commissions_count="{ item }">
            <VChip size="x-small" color="info" variant="tonal">
              {{ item.commissions_count ?? 0 }} ítems
            </VChip>
          </template>

          <template #item.payment_method="{ item }">
            <div class="d-flex flex-column py-1">
              <span class="text-body-2">{{ formatPaymentMethod(item.payment_method) }}</span>
              <span v-if="item.reference_number" class="text-caption text-medium-emphasis">
                Ref: {{ item.reference_number }}
              </span>
            </div>
          </template>

          <template #item.total_usd="{ item }">
            <span class="font-weight-bold text-success">{{ formatUsd(item.total_usd) }}</span>
          </template>

          <template #item.actions="{ item }">
            <VBtn
              icon="tabler-trash"
              variant="text"
              size="small"
              color="error"
              title="Revertir liquidación y gasto"
              @click="revertPayoutFromHistory(item)"
            />
          </template>
        </VDataTableServer>
      </VWindowItem>

      <!-- Subpestaña: Historial de reasignaciones -->
      <VWindowItem value="history">
        <VRow align="center" class="mb-3">
          <VCol cols="12" sm="5">
            <VSelect
              v-model="historyTenantFilter"
              :items="selectableTenants"
              label="Filtrar por cliente"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="fetchAssignments(true)"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VSelect
              v-model="historySellerFilter"
              :items="sellerSelectItems"
              label="Filtrar por vendedor"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="fetchAssignments(true)"
            />
          </VCol>
          <VCol cols="12" sm="3" class="d-flex justify-end">
            <VBtn
              variant="tonal"
              color="primary"
              prepend-icon="tabler-refresh"
              :loading="isLoadingAssignments"
              @click="fetchAssignments(true)"
            >
              Actualizar
            </VBtn>
          </VCol>
        </VRow>

        <VDataTableServer
          v-model:page="assignmentPage"
          v-model:items-per-page="assignmentPerPage"
          :headers="assignmentHeaders"
          :items="assignments"
          :items-length="assignmentTotal"
          :items-per-page-options="itemsPerPageOptions"
          :loading="isLoadingAssignments"
          density="comfortable"
          hover
          no-data-text="Sin movimientos de asignación de cartera registrados."
          @update:options="onAssignmentTableOptions"
        >
          <template #item.assigned_at="{ item }">
            <span class="text-caption">{{ formatDateTime(item.assigned_at) }}</span>
          </template>

          <template #item.tenant="{ item }">
            <div class="d-flex flex-column">
              <span class="font-weight-medium">{{ item.tenant?.company_name || item.tenant_id }}</span>
              <span class="text-caption text-medium-emphasis">{{ item.tenant_id }}</span>
            </div>
          </template>

          <template #item.previous_seller="{ item }">
            <span v-if="item.previous_seller">{{ item.previous_seller.name }}</span>
            <span v-else class="text-medium-emphasis">Sin asignar</span>
          </template>

          <template #item.new_seller="{ item }">
            <VChip v-if="item.new_seller" size="x-small" color="success" variant="tonal">
              {{ item.new_seller.name }}
            </VChip>
            <VChip v-else size="x-small" color="secondary" variant="tonal">
              Sin vendedor
            </VChip>
          </template>

          <template #item.reason="{ item }">
            <span class="text-body-2">{{ item.reason || '—' }}</span>
          </template>

          <template #item.assigned_by_name="{ item }">
            <span class="text-caption text-medium-emphasis">{{ item.assigned_by_name || 'Sistema' }}</span>
          </template>
        </VDataTableServer>
      </VWindowItem>
    </VWindow>

    <!-- MODAL: Crear / Editar Vendedor -->
    <SaasSellerFormDialog
      v-model="isSellerDialogOpen"
      :seller="editingSeller"
      :global-compensation-rules="globalCompensationRules"
      @saved="handleSellerSaved"
    />

    <!-- MODAL: Comisiones Por Cobrar (cliente, monto y concepto) -->
    <SaasSellerPendingCommissionsDialog
      v-model="isPendingDialogOpen"
      :seller="pendingTargetSeller"
      :can-manage="isAdmin"
      @open-payout="openPayoutDialog"
      @generated="fetchSellers"
    />

    <!-- MODAL: Contraseña generada (copia única) -->
    <VDialog v-model="isPasswordModalOpen" max-width="500px" persistent content-class="d-flex">
      <VCard class="detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column">
        <VCardTitle class="pa-0 flex-shrink-0">
          <div class="py-3 px-5 header-gradient d-flex align-center shadow-sm">
            <VAvatar color="white" variant="flat" size="40" class="me-3 elevation-1 rounded-lg">
              <VIcon icon="tabler-key" size="24" class="modal-avatar-icon" />
            </VAvatar>
            <div class="d-flex flex-column leading-none">
              <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
                Credenciales de Acceso
              </h2>
              <div class="d-flex align-center gap-2 mt-1">
                <span class="text-white opacity-75 uppercase font-weight-bold" style="font-size: 0.65rem; letter-spacing: 0.05em;">
                  Contraseña temporal de un solo uso
                </span>
              </div>
            </div>
            <VSpacer />
            <VBtn icon="tabler-x" variant="tonal" color="white" size="small" class="rounded-lg" @click="isPasswordModalOpen = false" />
          </div>
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-5">
          <VAlert type="warning" variant="tonal" density="compact" class="mb-4">
            Guarda o comparte esta contraseña ahora. Por seguridad no se volverá a mostrar.
          </VAlert>
          <div class="mb-3">
            <span class="text-caption text-medium-emphasis d-block">Vendedor</span>
            <span class="font-weight-bold">{{ generatedCredentials.name }}</span>
          </div>
          <div class="mb-4">
            <span class="text-caption text-medium-emphasis d-block">Usuario / Correo</span>
            <span>{{ generatedCredentials.username }} · {{ generatedCredentials.email }}</span>
          </div>
          <VTextField
            :model-value="generatedCredentials.password"
            label="Contraseña temporal"
            variant="outlined"
            density="comfortable"
            readonly
            hide-details
            append-inner-icon="tabler-copy"
            @click:append-inner="copyToClipboard(generatedCredentials.password)"
          />
        </VCardText>
        <VDivider />
        <VCardActions class="py-3 px-5 bg-surface border-t flex-shrink-0">
          <div class="d-flex w-100 gap-3 flex-row">
            <div style="flex: 1 1 0;">
              <VBtn
                color="primary"
                variant="flat"
                :height="44"
                block
                class="font-weight-black rounded-lg shadow-primary text-button uppercase"
                @click="isPasswordModalOpen = false"
              >
                Entendido, ya la copié
              </VBtn>
            </div>
          </div>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Cartera asignada de vendedor -->
    <VDialog v-model="isPortfolioDialogOpen" max-width="880px" scrollable content-class="d-flex">
      <VCard class="detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column" style="max-block-size: 92vh;">
        <VCardTitle class="pa-0 flex-shrink-0">
          <div class="py-3 px-5 header-gradient d-flex align-center shadow-sm">
            <VAvatar color="white" variant="flat" size="40" class="me-3 elevation-1 rounded-lg">
              <VIcon icon="tabler-briefcase" size="24" class="modal-avatar-icon" />
            </VAvatar>
            <div class="d-flex flex-column leading-none">
              <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
                Cartera de {{ selectedSeller?.name }}
              </h2>
              <div class="d-flex align-center gap-2 mt-1">
                <span class="text-white opacity-75 uppercase font-weight-bold" style="font-size: 0.65rem; letter-spacing: 0.05em;">
                  Clientes asignados: {{ portfolioTenants.length }}
                </span>
              </div>
            </div>
            <VSpacer />
            <VBtn icon="tabler-x" variant="tonal" color="white" size="small" class="rounded-lg" @click="isPortfolioDialogOpen = false" />
          </div>
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-5 portfolio-dialog-body">
          <VDataTable
            :headers="portfolioHeaders"
            :items="portfolioTenants"
            :loading="isLoadingPortfolio"
            density="comfortable"
            no-data-text="Este vendedor aún no tiene clientes asignados."
          >
            <template #item.company_name="{ item }">
              <div class="d-flex flex-column py-1">
                <span class="font-weight-bold">{{ item.company_name || item.id }}</span>
                <span class="text-caption text-medium-emphasis">{{ item.id }}</span>
              </div>
            </template>

            <template #item.vertical="{ item }">
              <span class="text-body-2">{{ formatVerticalLabel(item.vertical) }}</span>
            </template>

            <template #item.plan="{ item }">
              <VChip size="x-small" color="primary" variant="tonal" class="font-weight-bold">
                {{ item.plan_label || formatPlanLabel(item.plan) }}
              </VChip>
            </template>

            <template #item.subscription_status="{ item }">
              <VChip
                size="x-small"
                variant="tonal"
                :color="item.subscription_status_color || 'success'"
              >
                {{ item.subscription_status_label || item.subscription_status }}
              </VChip>
            </template>

            <template #item.actions="{ item }">
              <VBtn
                v-if="isAdmin"
                size="small"
                variant="text"
                color="primary"
                prepend-icon="tabler-transfer"
                @click="openAssignDialog(item.id, selectedSeller?.id)"
              >
                Reasignar
              </VBtn>
            </template>
          </VDataTable>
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
                @click="isPortfolioDialogOpen = false"
              >
                Cerrar
              </VBtn>
            </div>
          </div>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Reasignar cliente a vendedor -->
    <VDialog v-model="isAssignDialogOpen" max-width="560px" persistent scrollable content-class="d-flex">
      <VCard class="detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column" style="max-block-size: 92vh;">
        <VCardTitle class="pa-0 flex-shrink-0">
          <div class="py-3 px-5 header-gradient d-flex align-center shadow-sm">
            <VAvatar color="white" variant="flat" size="40" class="me-3 elevation-1 rounded-lg">
              <VIcon icon="tabler-transfer" size="24" class="modal-avatar-icon" />
            </VAvatar>
            <div class="d-flex flex-column leading-none">
              <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
                Asignar / Reasignar Cliente
              </h2>
              <div class="d-flex align-center gap-2 mt-1">
                <span class="text-white opacity-75 uppercase font-weight-bold" style="font-size: 0.65rem; letter-spacing: 0.05em;">
                  Gestión de cartera comercial
                </span>
              </div>
            </div>
            <VSpacer />
            <VBtn icon="tabler-x" variant="tonal" color="white" size="small" class="rounded-lg" :disabled="isSavingAssign" @click="isAssignDialogOpen = false" />
          </div>
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-5">
          <VRow>
            <VCol cols="12">
              <VSelect
                v-model="assignForm.tenant_id"
                :items="selectableTenants"
                label="Cliente (Tenant) *"
                variant="outlined"
                density="comfortable"
                :disabled="isSavingAssign"
                :error-messages="assignErrors.tenant_id"
                hide-details="auto"
              />
            </VCol>
            <VCol cols="12">
              <VSelect
                v-model="assignForm.seller_id"
                :items="sellerSelectItems"
                label="Nuevo Vendedor (vacío para desasignar)"
                variant="outlined"
                density="comfortable"
                clearable
                :disabled="isSavingAssign"
                :error-messages="assignErrors.seller_id"
                hide-details="auto"
              />
            </VCol>
            <VCol cols="12">
              <VTextarea
                v-model="assignForm.reason"
                label="Motivo de la reasignación"
                placeholder="Ej. Cambio de zona comercial, rotación de equipo..."
                rows="3"
                variant="outlined"
                density="comfortable"
                :disabled="isSavingAssign"
                :error-messages="assignErrors.reason"
                hide-details="auto"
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
                :disabled="isSavingAssign"
                @click="isAssignDialogOpen = false"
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
                prepend-icon="tabler-device-floppy"
                :loading="isSavingAssign"
                :disabled="isSavingAssign"
                @click="submitAssignment"
              >
                Guardar Asignación
              </VBtn>
            </div>
          </div>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Reglas Globales de Compensación Comercial -->
    <SaasCompensationConfigDialog
      v-model="isCompensationConfigOpen"
      @saved="handleGlobalRulesSaved"
    />

    <!-- MODAL: Liquidación de Comisiones -->
    <SaasSellerPayoutDialog
      v-model="isPayoutDialogOpen"
      :seller="payoutTargetSeller"
      @saved="handlePayoutSaved"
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

.portfolio-dialog-body {
  max-block-size: 72vh;
}
</style>
