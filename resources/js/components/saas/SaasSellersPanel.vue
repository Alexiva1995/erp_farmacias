<script setup>
import { ref, reactive, computed, onMounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'
import SaasCompensationConfigDialog from '@/components/saas/SaasCompensationConfigDialog.vue'
import SaasSellerPayoutDialog from '@/components/saas/SaasSellerPayoutDialog.vue'
import SaasSellerFormDialog from '@/components/saas/SaasSellerFormDialog.vue'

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

const activeSubTab = ref('directory')
const hasLoadedSellers = ref(false)
const hasLoadedAssignments = ref(false)

// Directorio de vendedores (paginación server-side)
const sellers = ref([])
const sellerTotal = ref(0)
const sellerPage = ref(1)
const sellerPerPage = ref(25)
const isLoadingSellers = ref(false)
const sellerSearch = ref('')
const sellerActiveFilter = ref('all')

const itemsPerPageOptions = [
  { value: 15, title: '15' },
  { value: 25, title: '25' },
  { value: 50, title: '50' },
  { value: 100, title: '100' },
]

// Configurador global de compensación
const isCompensationConfigOpen = ref(false)
const isPayoutDialogOpen = ref(false)
const payoutTargetSeller = ref(null)
const globalCompensationRules = ref(null)

const openPayoutDialog = (seller) => {
  payoutTargetSeller.value = seller
  isPayoutDialogOpen.value = true
}

// Contraseña generada (copia única)
const isPasswordModalOpen = ref(false)
const generatedCredentials = reactive({
  name: '',
  email: '',
  username: '',
  password: '',
})

// Modal de estimación de compensación por vendedor
const isSummaryDialogOpen = ref(false)
const isLoadingSummary = ref(false)
const summaryData = ref(null)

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

const sellerHeaders = [
  { title: 'Código', key: 'code', sortable: true },
  { title: 'Vendedor', key: 'name', sortable: true },
  { title: 'Acceso', key: 'access_enabled', align: 'center', sortable: false },
  { title: 'Comisión', key: 'commission_value', sortable: false },
  { title: 'Meta Mensual', key: 'monthly_goal_usd', align: 'end', sortable: true },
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
    title: `${s.name} (${s.code})${s.is_active ? '' : ' [Inactivo]'}`,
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

const formatDateTime = (iso) => {
  if (!iso) return '—'
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  return date.toLocaleString('es-ES', { dateStyle: 'short', timeStyle: 'short' })
}

const commissionChipColor = (type) => {
  if (type === 'fixed') return 'info'
  if (type === 'tiered_portfolio') return 'success'
  return 'primary'
}

const commissionSummaryLabel = (item) => {
  if (item.commission_type === 'fixed') return `Fija: ${formatUsd(item.commission_value)}`
  if (item.commission_type === 'tiered_portfolio') {
    return item.has_custom_compensation ? 'Alianza (Personalizada)' : 'Alianza (Global)'
  }
  return `${Number(item.commission_value || 0).toFixed(2)}% sobre cobros`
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

const openCompensationSummary = async (seller) => {
  selectedSeller.value = seller
  summaryData.value = null
  isSummaryDialogOpen.value = true
  isLoadingSummary.value = true
  try {
    const { data } = await axios.get(`/central/saas/sellers/${seller.id}/compensation`)
    summaryData.value = data?.data || null
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo cargar la estimación de compensación.')
  } finally {
    isLoadingSummary.value = false
  }
}

const confirmDeleteSeller = async (seller) => {
  const confirmed = await confirmDialog({
    title: 'Eliminar vendedor',
    text: `¿Deseas eliminar lógicamente al vendedor "${seller.name}" (${seller.code})?`,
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
  const tab = typeof q.tab === 'string' && ['directory', 'history'].includes(q.tab) ? q.tab : 'directory'
  activeSubTab.value = tab

  if (tab === 'history') {
    historyTenantFilter.value = typeof q.tenant_id === 'string' && q.tenant_id ? q.tenant_id : null
    const sellerNum = typeof q.seller_id === 'string' && q.seller_id ? Number(q.seller_id) : null
    historySellerFilter.value = sellerNum && !Number.isNaN(sellerNum) ? sellerNum : null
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
  } else {
    if (sellerSearch.value) nextQuery.search = sellerSearch.value
    if (sellerActiveFilter.value && sellerActiveFilter.value !== 'all') {
      nextQuery.active = sellerActiveFilter.value
    }
  }

  router.replace({ query: nextQuery }).catch(() => {})
}

watch(activeSubTab, (nextTab) => {
  if (!props.syncQuery) return
  syncFiltersToQuery()
  if (nextTab === 'directory' && !hasLoadedSellers.value) {
    hasLoadedSellers.value = true
    fetchSellers()
  } else if (nextTab === 'history' && !hasLoadedAssignments.value) {
    hasLoadedAssignments.value = true
    fetchAssignments()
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

onMounted(async () => {
  if (props.syncQuery) {
    hydrateFromQuery()
    if (activeSubTab.value === 'history') {
      hasLoadedAssignments.value = true
      hasLoadedSellers.value = true
      await Promise.all([fetchAssignments(), fetchSellers()])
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
      return activeSubTab.value === 'history'
        ? fetchAssignments()
        : Promise.all([fetchSellers(), fetchGlobalRules()])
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
          Vendedores y Asignación de Cartera
        </h3>
        <p class="text-caption text-medium-emphasis mb-0">
          Gestiona vendedores SaaS, sus credenciales de acceso restringido, reglas de compensación comercial y reasignaciones.
        </p>
      </div>

      <div class="d-flex flex-wrap ga-2">
        <VBtn
          color="secondary"
          variant="outlined"
          prepend-icon="tabler-settings-dollar"
          @click="isCompensationConfigOpen = true"
        >
          Reglas de Compensación
        </VBtn>
        <VBtn
          color="primary"
          variant="outlined"
          prepend-icon="tabler-transfer"
          @click="openAssignDialog()"
        >
          Reasignar Cliente
        </VBtn>
        <VBtn
          color="primary"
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
              placeholder="Buscar por nombre, código o correo..."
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
          <template #item.code="{ item }">
            <VChip size="x-small" variant="tonal" color="primary" class="font-weight-bold">
              {{ item.code }}
            </VChip>
          </template>

          <template #item.name="{ item }">
            <div class="d-flex flex-column py-1">
              <span class="font-weight-bold">{{ item.name }}</span>
              <span class="text-caption text-medium-emphasis">
                {{ item.email || 'Sin correo' }}{{ item.phone ? ` · ${item.phone}` : '' }}
              </span>
            </div>
          </template>

          <template #item.access_enabled="{ item }">
            <VChip
              v-if="item.user_id && item.access_enabled"
              size="x-small"
              color="success"
              variant="tonal"
              prepend-icon="tabler-key"
            >
              {{ item.access_user?.username || 'Activo' }}
            </VChip>
            <VChip
              v-else-if="item.user_id"
              size="x-small"
              color="warning"
              variant="tonal"
            >
              Bloqueado
            </VChip>
            <VChip v-else size="x-small" color="secondary" variant="text">
              Sin acceso
            </VChip>
          </template>

          <template #item.commission_value="{ item }">
            <VChip
              size="small"
              variant="tonal"
              :color="commissionChipColor(item.commission_type)"
            >
              {{ commissionSummaryLabel(item) }}
            </VChip>
          </template>

          <template #item.monthly_goal_usd="{ item }">
            {{ formatUsd(item.monthly_goal_usd) }}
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
                icon="tabler-calculator"
                variant="text"
                size="small"
                color="success"
                title="Estimación de compensación"
                @click="openCompensationSummary(item)"
              />
              <VBtn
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
                icon="tabler-edit"
                variant="text"
                size="small"
                color="primary"
                title="Editar vendedor"
                @click="openEditSeller(item)"
              />
              <VBtn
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
            <span v-if="item.previous_seller">{{ item.previous_seller.name }} ({{ item.previous_seller.code }})</span>
            <span v-else class="text-medium-emphasis">Sin asignar</span>
          </template>

          <template #item.new_seller="{ item }">
            <VChip v-if="item.new_seller" size="x-small" color="success" variant="tonal">
              {{ item.new_seller.name }} ({{ item.new_seller.code }})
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

    <!-- MODAL: Crear / Editar Vendedor (componente dedicado) -->
    <SaasSellerFormDialog
      v-model="isSellerDialogOpen"
      :seller="editingSeller"
      :global-compensation-rules="globalCompensationRules"
      @saved="handleSellerSaved"
    />

    <!-- MODAL: Contraseña generada (copia única) -->
    <VDialog v-model="isPasswordModalOpen" max-width="460" persistent>
      <VCard class="rounded-lg">
        <VCardTitle class="pa-5 text-h6 font-weight-bold">
          Credenciales de Acceso (Copia Única)
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-5">
          <VAlert type="warning" variant="tonal" class="mb-4">
            Guarda o comparte esta contraseña ahora. Por seguridad no se volverá a mostrar.
          </VAlert>
          <div class="mb-2">
            <span class="text-caption text-medium-emphasis d-block">Vendedor</span>
            <span class="font-weight-bold">{{ generatedCredentials.name }}</span>
          </div>
          <div class="mb-2">
            <span class="text-caption text-medium-emphasis d-block">Usuario / Correo</span>
            <span>{{ generatedCredentials.username }} · {{ generatedCredentials.email }}</span>
          </div>
          <VTextField
            :model-value="generatedCredentials.password"
            label="Contraseña temporal"
            variant="outlined"
            density="compact"
            readonly
            append-inner-icon="tabler-copy"
            @click:append-inner="copyToClipboard(generatedCredentials.password)"
          />
        </VCardText>
        <VDivider />
        <VCardActions class="pa-4 justify-end">
          <VBtn color="primary" @click="isPasswordModalOpen = false">
            Entendido, ya la copié
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Estimación de Compensación del Vendedor -->
    <VDialog v-model="isSummaryDialogOpen" max-width="640">
      <VCard class="rounded-lg">
        <VCardTitle class="pa-5 d-flex align-center justify-space-between">
          <div>
            <div class="text-h6 font-weight-bold">
              Estimación de Compensación — {{ selectedSeller?.name }}
            </div>
            <div class="text-caption text-medium-emphasis">
              Código: {{ selectedSeller?.code }}
            </div>
          </div>
          <VBtn icon="tabler-x" variant="text" size="small" @click="isSummaryDialogOpen = false" />
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-5">
          <VSkeletonLoader v-if="isLoadingSummary" type="article, list-item-three-line" />
          <template v-else-if="summaryData">
            <VRow dense class="mb-4">
              <VCol cols="6" sm="3">
                <VCard variant="tonal" color="primary" class="pa-3 text-center">
                  <div class="text-caption">Asignados</div>
                  <div class="text-h6 font-weight-bold">{{ summaryData.metrics?.total_assigned_clients ?? 0 }}</div>
                </VCard>
              </VCol>
              <VCol cols="6" sm="3">
                <VCard variant="tonal" color="success" class="pa-3 text-center">
                  <div class="text-caption">Activos</div>
                  <div class="text-h6 font-weight-bold">{{ summaryData.metrics?.active_clients_count ?? 0 }}</div>
                </VCard>
              </VCol>
              <VCol cols="6" sm="3">
                <VCard variant="tonal" color="info" class="pa-3 text-center">
                  <div class="text-caption">Cobrado mes</div>
                  <div class="text-h6 font-weight-bold">{{ formatUsd(summaryData.metrics?.total_collected_usd) }}</div>
                </VCard>
              </VCol>
              <VCol cols="6" sm="3">
                <VCard variant="tonal" color="warning" class="pa-3 text-center">
                  <div class="text-caption">Estimado</div>
                  <div class="text-h6 font-weight-bold">{{ formatUsd(summaryData.compensation?.estimated_total_usd) }}</div>
                </VCard>
              </VCol>
            </VRow>

            <VList density="compact" class="border rounded mb-3">
              <VListItem title="Esquema vigente">
                <template #append>
                  <VChip size="x-small" color="primary" variant="tonal">
                    {{ summaryData.compensation?.commission_type_label }}
                    {{ summaryData.compensation?.has_custom_override ? '(Override)' : '(Global)' }}
                  </VChip>
                </template>
              </VListItem>
              <VListItem title="Comisión cierre inicial">
                <template #append>
                  {{ formatUsd(summaryData.compensation?.alliance_breakdown?.closing_commission_usd) }}
                </template>
              </VListItem>
              <VListItem :title="`Recurrente (${summaryData.compensation?.alliance_breakdown?.recurring_rate_percent ?? 0}%)`">
                <template #append>
                  {{ formatUsd(summaryData.compensation?.alliance_breakdown?.recurring_commission_usd) }}
                </template>
              </VListItem>
              <VListItem :title="`Bonos por hitos (${summaryData.compensation?.alliance_breakdown?.milestones_reached ?? 0} alcanzados)`">
                <template #append>
                  {{ formatUsd(summaryData.compensation?.alliance_breakdown?.milestone_bonus_usd) }}
                </template>
              </VListItem>
              <VListItem title="Viáticos por ruta validada">
                <template #append>
                  {{ formatUsd(summaryData.compensation?.alliance_breakdown?.per_diem_usd) }}
                </template>
              </VListItem>
            </VList>

            <VAlert type="info" variant="tonal" density="compact">
              <div class="text-caption font-weight-bold mb-1">
                Pendiente para cierre mensual formal:
              </div>
              <ul class="text-caption pl-4 mb-0">
                <li v-for="(item, idx) in summaryData.compensation?.pending_for_monthly_close || []" :key="idx">
                  {{ item }}
                </li>
              </ul>
            </VAlert>
          </template>
        </VCardText>
        <VDivider />
        <VCardActions class="pa-4 justify-end ga-2">
          <VBtn
            v-if="selectedSeller"
            color="primary"
            variant="tonal"
            prepend-icon="tabler-cash-banknote"
            @click="isSummaryDialogOpen = false; openPayoutDialog(selectedSeller)"
          >
            Liquidar comisiones
          </VBtn>
          <VBtn variant="outlined" @click="isSummaryDialogOpen = false">
            Cerrar
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Cartera asignada de vendedor -->
    <VDialog v-model="isPortfolioDialogOpen" max-width="820">
      <VCard class="rounded-lg">
        <VCardTitle class="pa-5 d-flex align-center justify-space-between">
          <div>
            <div class="text-h6 font-weight-bold">
              Cartera de {{ selectedSeller?.name }}
            </div>
            <div class="text-caption text-medium-emphasis">
              Código: {{ selectedSeller?.code }} · Clientes asignados: {{ portfolioTenants.length }}
            </div>
          </div>
          <VBtn icon="tabler-x" variant="text" size="small" @click="isPortfolioDialogOpen = false" />
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-4">
          <VDataTable
            :headers="portfolioHeaders"
            :items="portfolioTenants"
            :loading="isLoadingPortfolio"
            density="comfortable"
            no-data-text="Este vendedor aún no tiene clientes asignados."
          >
            <template #item.company_name="{ item }">
              <div class="d-flex flex-column">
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
        <VCardActions class="pa-4 justify-end">
          <VBtn variant="outlined" @click="isPortfolioDialogOpen = false">
            Cerrar
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Reasignar cliente a vendedor -->
    <VDialog v-model="isAssignDialogOpen" max-width="520" persistent>
      <VCard class="rounded-lg">
        <VCardTitle class="pa-5 d-flex align-center justify-space-between">
          <span class="text-h6 font-weight-bold">Asignar / Reasignar Cliente</span>
          <VBtn icon="tabler-x" variant="text" size="small" @click="isAssignDialogOpen = false" />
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
                :error-messages="assignErrors.tenant_id"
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
                :error-messages="assignErrors.seller_id"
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
                :error-messages="assignErrors.reason"
              />
            </VCol>
          </VRow>
        </VCardText>
        <VDivider />
        <VCardActions class="pa-4 justify-end ga-2">
          <VBtn variant="outlined" @click="isAssignDialogOpen = false">
            Cancelar
          </VBtn>
          <VBtn
            color="primary"
            :loading="isSavingAssign"
            :disabled="isSavingAssign"
            @click="submitAssignment"
          >
            Guardar Asignación
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Reglas Globales de Compensación Comercial -->
    <SaasCompensationConfigDialog
      v-model="isCompensationConfigOpen"
      @saved="handleGlobalRulesSaved"
    />

    <SaasSellerPayoutDialog
      v-model="isPayoutDialogOpen"
      :seller="payoutTargetSeller"
      @saved="fetchSellers"
    />
  </VCardText>
</template>
