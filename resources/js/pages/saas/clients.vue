<script setup>
import { ref, reactive, computed, onMounted, onUnmounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'
import { useBrandingStore } from '@/stores/useBrandingStore'
import SaasLicenseDrawer from '@/components/saas/SaasLicenseDrawer.vue'
import SaasRegisterPaymentDialog from '@/components/saas/SaasRegisterPaymentDialog.vue'
import SaasTenantFormDialog from '@/components/saas/SaasTenantFormDialog.vue'
import SaasTenantDomainsDialog from '@/components/saas/SaasTenantDomainsDialog.vue'
import SaasLinkOrphanDialog from '@/components/saas/SaasLinkOrphanDialog.vue'
import SaasDeleteTenantDialog from '@/components/saas/SaasDeleteTenantDialog.vue'
import SaasBillingEmailDialog from '@/components/saas/SaasBillingEmailDialog.vue'
import {
  DEFAULT_VERTICAL_OPTIONS,
  STATUS_FILTER_OPTIONS,
  PAYMENT_METHOD_OPTIONS,
  buildPlanOptions,
  formatBillingCycleSuffix,
  formatPlanLabel,
  getSubscriptionStatusMeta,
  getTenantDomain,
  getTenantUrl,
  getVerticalBadge,
  isDemoTenantRow,
  isMasterRow,
  normalizeQueryString,
} from '@/composables/useSaasHelpers'

definePage({
  meta: {
    requiresAuth: true,
  },
})

const route = useRoute()
const router = useRouter()
const brandingStore = useBrandingStore()

const isMasterContext = computed(() => Boolean(brandingStore.isMaster))
const isRestrictedTenant = computed(() => Boolean(brandingStore.settings.is_tenant) && !isMasterContext.value)

// Datos de la vista (cargados bajo demanda desde backend paginado)
const isLoading = ref(false)
const isLoadingMetrics = ref(false)
const isLoadingOrphans = ref(false)
const hasLoadedOnce = ref(false)
const isReplicatingDemoId = ref(null)
const tenants = ref([])
const orphanTenants = ref([])
const saasPlans = ref([])
const saasSellers = ref([])
const verticalOptions = ref([...DEFAULT_VERTICAL_OPTIONS])

// Paginación y ordenamiento server-side
const page = ref(1)
const perPage = ref(25)
const totalItems = ref(0)
const sortBy = ref([{ key: 'created_at', order: 'desc' }])
const itemsPerPageOptions = [10, 25, 50, 100]

// Métricas globales del SaaS obtenidas desde /central/saas/metrics
const metrics = reactive({
  total_subscriptions: 0,
  active_count: 0,
  trial_count: 0,
  expiring_soon_count: 0,
  at_risk_count: 0,
})

// Filtros persistidos en route.query (buscador con debounce)
const searchInput = ref('')
const debouncedSearchQuery = ref('')
const statusFilter = ref('all')
const planFilter = ref('all')
const sellerFilter = ref('all')
const verticalFilter = ref('all')
const isHydratingQuery = ref(false)
const isMoreFiltersOpen = ref(false)
const isOrphansExpanded = ref(false)

let searchDebounceTimer = null

// Estados de diálogos y drawer exclusivos de esta vista
const isCreateDialogOpen = ref(false)
const isPaymentDialogOpen = ref(false)
const paymentInitialTenant = ref(null)
const isDeleteDialogOpen = ref(false)
const tenantToDelete = ref(null)
const isLinkDialogOpen = ref(false)
const tenantToLink = ref(null)
const isManageDomainsDialogOpen = ref(false)
const tenantForDomains = ref(null)
const isSendBillingEmailDialogOpen = ref(false)
const billingEmailTarget = ref(null)
const isLicenseDrawerOpen = ref(false)
const licenseDrawerTenantId = ref('')

// Tabla compacta de 6 columnas para evitar scroll horizontal en 1366px
const headers = [
  { title: 'Empresa / Dominio', key: 'company_name', sortable: true },
  { title: 'Plan / Tarifa', key: 'plan', sortable: true },
  { title: 'Estado', key: 'subscription_status', sortable: true },
  { title: 'Vencimiento', key: 'billing_date', sortable: true },
  { title: 'Vendedor', key: 'seller_name', sortable: true },
  { title: 'Acciones', key: 'actions', sortable: false, align: 'end' },
]

const validStatusValues = new Set(STATUS_FILTER_OPTIONS.map(o => o.value))

const planOptions = computed(() => buildPlanOptions(saasPlans.value))

const sellerSelectOptions = computed(() =>
  saasSellers.value.map(s => ({
    title: `${s.name} (${s.code})${s.is_active ? '' : ' [Inactivo]'}`,
    value: s.id,
  })),
)

const showSellerFilter = computed(() => isMasterContext.value || saasSellers.value.length > 0)

const planFilterItems = computed(() => [
  { title: 'Todos los planes', value: 'all' },
  ...planOptions.value,
])

const sellerFilterItems = computed(() => [
  { title: 'Todos los vendedores', value: 'all' },
  { title: 'Sin asignar', value: 'unassigned' },
  ...sellerSelectOptions.value,
])

const verticalFilterItems = computed(() => [
  { title: 'Todas las verticales', value: 'all' },
  ...verticalOptions.value,
])

// Empresas vinculadas que devuelve la página actual del backend
const manageableTenants = computed(() =>
  tenants.value.filter(t => !(t.is_orphan ?? t.raw?.is_orphan)),
)

// Clientes comerciales de la página actual como respaldo para el diálogo de pagos
const nonOrphanTenants = computed(() =>
  tenants.value.filter(
    t => !(t.is_orphan ?? t.raw?.is_orphan) && !(t.is_master ?? t.raw?.is_master),
  ),
)

// KPIs globales del SaaS sincronizados con /central/saas/metrics
const kpiCards = computed(() => [
  {
    key: 'active',
    label: 'Activas',
    count: Number(metrics.active_count || 0),
    subtitle: 'Al día en suscripción',
    color: 'success',
    icon: 'tabler-circle-check',
  },
  {
    key: 'trial',
    label: 'En prueba',
    count: Number(metrics.trial_count || 0),
    subtitle: 'Periodo de evaluación',
    color: 'info',
    icon: 'tabler-clock-play',
  },
  {
    key: 'expiring_soon',
    label: 'Por vencer (≤7d)',
    count: Number(metrics.expiring_soon_count || 0),
    subtitle: 'Próximas a renovar',
    color: 'warning',
    icon: 'tabler-calendar-exclamation',
  },
  {
    key: 'at_risk',
    label: 'En riesgo / mora',
    count: Number(metrics.at_risk_count || 0),
    subtitle: 'Gracia, vencidas o suspendidas',
    color: 'error',
    icon: 'tabler-alert-triangle',
  },
])

const toggleKpiFilter = (key) => {
  statusFilter.value = statusFilter.value === key ? 'all' : key
}

const secondaryFiltersCount = computed(() => {
  let count = 0
  if (planFilter.value !== 'all') count += 1
  if (showSellerFilter.value && sellerFilter.value !== 'all') count += 1
  if (verticalFilter.value !== 'all') count += 1
  return count
})

const hasActiveFilters = computed(() =>
  Boolean(searchInput.value.trim())
  || Boolean(debouncedSearchQuery.value.trim())
  || statusFilter.value !== 'all'
  || secondaryFiltersCount.value > 0,
)

// Máximo 1 badge secundario en la columna Empresa / Dominio
const getPrimaryTenantBadge = (item) => {
  const raw = item?.raw ?? item ?? {}
  if (raw.is_master) {
    return {
      label: 'Principal',
      color: 'primary',
      variant: 'tonal',
      tooltip: 'Instancia Principal del sistema',
    }
  }
  if (raw.is_remote) {
    return {
      label: 'Externa',
      color: 'secondary',
      variant: 'outlined',
      tooltip: 'Instancia externa o híbrida',
    }
  }
  if (raw.parent_tenant_id) {
    const parentName = raw.parent_company_name || raw.parent_tenant_id
    return {
      label: 'Sucursal',
      color: 'info',
      variant: 'tonal',
      tooltip: `Sucursal de: ${parentName}`,
    }
  }
  return null
}

const isLifetimeBilling = (item) => {
  const raw = item?.raw ?? item ?? {}
  return String(raw.billing_cycle || 'monthly').toLowerCase() === 'lifetime'
}

const getDaysRemainingMeta = (item) => {
  const raw = item?.raw ?? item ?? {}
  if (raw.days_remaining === null || raw.days_remaining === undefined) return null
  const days = Number(raw.days_remaining)
  if (days < 0) {
    return {
      label: `Vencida hace ${Math.abs(days)}d`,
      colorClass: 'text-error',
    }
  }
  if (days === 0) {
    return {
      label: 'Vence hoy',
      colorClass: 'text-warning',
    }
  }
  if (days <= 7) {
    return {
      label: `Vence en ${days}d`,
      colorClass: 'text-warning',
    }
  }
  return {
    label: `${days}d restantes`,
    colorClass: 'text-medium-emphasis',
  }
}

// Hidratar filtros desde route.query (soporta recarga F5 y enlaces directos ej. ?status=at_risk)
const hydrateFiltersFromQuery = () => {
  isHydratingQuery.value = true
  const searchParam = normalizeQueryString(route.query.search)
  const statusParam = normalizeQueryString(route.query.status, 'all')
  const planParam = normalizeQueryString(route.query.plan, 'all')
  const sellerParam = normalizeQueryString(route.query.seller, 'all')
  const verticalParam = normalizeQueryString(route.query.vertical, 'all')

  searchInput.value = searchParam
  debouncedSearchQuery.value = searchParam
  statusFilter.value = validStatusValues.has(statusParam) ? statusParam : 'all'
  planFilter.value = planParam || 'all'
  verticalFilter.value = verticalParam || 'all'

  if (sellerParam === 'all' || sellerParam === 'unassigned') {
    sellerFilter.value = sellerParam
  } else {
    const parsed = Number(sellerParam)
    sellerFilter.value = Number.isNaN(parsed) ? 'all' : parsed
  }

  isHydratingQuery.value = false
}

const syncFiltersToQuery = () => {
  if (isHydratingQuery.value) return
  const nextQuery = {}
  const trimmedSearch = debouncedSearchQuery.value.trim()
  if (trimmedSearch) nextQuery.search = trimmedSearch
  if (statusFilter.value && statusFilter.value !== 'all') nextQuery.status = statusFilter.value
  if (planFilter.value && planFilter.value !== 'all') nextQuery.plan = planFilter.value
  if (sellerFilter.value && sellerFilter.value !== 'all') nextQuery.seller = String(sellerFilter.value)
  if (verticalFilter.value && verticalFilter.value !== 'all') nextQuery.vertical = verticalFilter.value

  router.replace({ query: nextQuery }).catch(() => {})
}

const clearSecondaryFilters = () => {
  planFilter.value = 'all'
  sellerFilter.value = 'all'
  verticalFilter.value = 'all'
}

const clearFilters = () => {
  if (searchDebounceTimer) {
    clearTimeout(searchDebounceTimer)
    searchDebounceTimer = null
  }
  searchInput.value = ''
  debouncedSearchQuery.value = ''
  statusFilter.value = 'all'
  clearSecondaryFilters()
}

// Mapeo de columnas ordenables del frontend hacia los keys permitidos en TenantManagementService
const mapSortKey = (key) => key || 'created_at'

// Carga paginada y filtrada directamente desde backend
const fetchTenants = async () => {
  isLoading.value = true
  try {
    const currentSort = sortBy.value?.[0] ?? { key: 'created_at', order: 'desc' }
    const params = {
      page: page.value,
      per_page: perPage.value,
      sort_by: mapSortKey(currentSort.key),
      sort_dir: currentSort.order === 'asc' ? 'asc' : 'desc',
    }

    const trimmedSearch = debouncedSearchQuery.value.trim()
    if (trimmedSearch) params.search = trimmedSearch
    if (statusFilter.value && statusFilter.value !== 'all') params.status = statusFilter.value
    if (planFilter.value && planFilter.value !== 'all') params.plan = planFilter.value
    if (sellerFilter.value && sellerFilter.value !== 'all') params.seller_id = String(sellerFilter.value)
    if (verticalFilter.value && verticalFilter.value !== 'all') params.vertical = verticalFilter.value

    const response = await axios.get('/central/tenants', { params })
    const data = response.data?.data ?? response.data
    tenants.value = Array.isArray(data) ? data : []
    totalItems.value = Number(response.data?.meta?.total ?? tenants.value.length)
    hasLoadedOnce.value = true
  } catch (error) {
    console.error('Error al cargar empresas:', error)
    tenants.value = []
    totalItems.value = 0
    toast.error(error.response?.data?.message || 'Error al conectar con el servidor central')
  } finally {
    isLoading.value = false
  }
}

// KPIs globales desde /central/saas/metrics (no dependen de la página actual)
const fetchMetrics = async () => {
  isLoadingMetrics.value = true
  try {
    const { data } = await axios.get('/central/saas/metrics')
    const payload = data?.data ?? {}
    metrics.total_subscriptions = Number(payload.total_subscriptions || 0)
    metrics.active_count = Number(payload.active_count || 0)
    metrics.trial_count = Number(payload.trial_count || 0)
    metrics.expiring_soon_count = Number(payload.expiring_soon_count || 0)
    metrics.at_risk_count = Number(payload.at_risk_count || 0)
  } catch {
    // Mantiene los valores actuales si falla la consulta de métricas
  } finally {
    isLoadingMetrics.value = false
  }
}

// Detección dedicada de bases de datos físicas sin vincular (ejecuta SHOW DATABASES solo con status=orphan)
const fetchOrphanTenants = async () => {
  isLoadingOrphans.value = true
  try {
    const response = await axios.get('/central/tenants', {
      params: { status: 'orphan', per_page: 100 },
    })
    const data = response.data?.data ?? response.data
    orphanTenants.value = Array.isArray(data) ? data : []
  } catch {
    orphanTenants.value = []
  } finally {
    isLoadingOrphans.value = false
  }
}

const refreshAll = async () => {
  await Promise.all([fetchTenants(), fetchMetrics()])
}

// Tras vincular una BD huérfana se refresca el listado comercial, métricas y la detección de huérfanas
const handleOrphanLinked = async () => {
  await Promise.all([fetchTenants(), fetchMetrics(), fetchOrphanTenants()])
}

const handleTableOptionsUpdate = (options) => {
  if (!hasLoadedOnce.value) return

  const nextPage = Number(options?.page || 1)
  const nextPerPage = Number(options?.itemsPerPage || 25)
  const incomingSort = Array.isArray(options?.sortBy) && options.sortBy.length > 0
    ? options.sortBy
    : [{ key: 'created_at', order: 'desc' }]

  const prevSort = sortBy.value?.[0] ?? { key: 'created_at', order: 'desc' }
  const nextSort = incomingSort[0] ?? { key: 'created_at', order: 'desc' }

  const changed =
    nextPage !== page.value
    || nextPerPage !== perPage.value
    || nextSort.key !== prevSort.key
    || nextSort.order !== prevSort.order

  if (!changed) return

  page.value = nextPage
  perPage.value = nextPerPage
  sortBy.value = [nextSort]
  fetchTenants()
}

const fetchPlans = async () => {
  try {
    const { data } = await axios.get('/central/saas/plans')
    saasPlans.value = Array.isArray(data?.data) ? data.data : []
  } catch {
    saasPlans.value = []
  }
}

const fetchSellers = async () => {
  try {
    const { data } = await axios.get('/central/saas/sellers', { params: { per_page: 100 } })
    saasSellers.value = Array.isArray(data?.data) ? data.data : []
  } catch {
    saasSellers.value = []
  }
}

const fetchVerticalPresets = async () => {
  try {
    const response = await axios.get('/public/general-settings/presets')
    const presets = response.data?.data ?? []
    if (Array.isArray(presets) && presets.length > 0) {
      const merged = [...DEFAULT_VERTICAL_OPTIONS]
      presets.forEach((p) => {
        if (!merged.some(item => item.value === p.key)) {
          merged.push({
            title: p.label,
            value: p.key,
            icon: 'tabler-building',
            color: 'primary',
            description: p.description || 'Vertical personalizada del sistema.',
          })
        }
      })
      verticalOptions.value = merged
    }
  } catch {
    // Mantiene el catálogo base
  }
}

// Apertura de diálogos y drawer
const openLicenseDrawer = (item) => {
  const raw = item?.raw ?? item
  licenseDrawerTenantId.value = String(raw?.id || '')
  if (licenseDrawerTenantId.value) {
    isLicenseDrawerOpen.value = true
  }
}

const openPaymentDialog = (item = null) => {
  paymentInitialTenant.value = item
  isPaymentDialogOpen.value = true
}

const openSendBillingEmailDialog = (item) => {
  billingEmailTarget.value = item
  isSendBillingEmailDialogOpen.value = true
}

const openLinkDialog = (item) => {
  tenantToLink.value = item
  isLinkDialogOpen.value = true
}

const confirmDeleteTenant = (tenant) => {
  tenantToDelete.value = tenant
  isDeleteDialogOpen.value = true
}

const openManageDomainsDialog = (tenant) => {
  tenantForDomains.value = tenant
  isManageDomainsDialogOpen.value = true
}

const handleDomainsUpdated = async (tenantId) => {
  await fetchTenants()
  const updated = tenants.value.find(t => (t.id ?? t.raw?.id) === tenantId)
  if (updated) {
    tenantForDomains.value = updated
  }
}

const handleToggleSubscriptionStatus = async (item) => {
  const raw = item?.raw ?? item
  const currentStatus = raw.subscription_status || 'active'
  const nextStatus = currentStatus === 'suspended' ? 'active' : 'suspended'
  const actionLabel = nextStatus === 'suspended' ? 'Suspender acceso de' : 'Reactivar licencia de'

  const confirmed = await confirmDialog({
    title: `¿${actionLabel} "${raw.company_name}"?`,
    text: nextStatus === 'suspended'
      ? 'La empresa pasará a modo restringido (solo lectura y pantalla de pago pendiente) de inmediato.'
      : 'La empresa recuperará el acceso operativo completo inmediatamente.',
    icon: nextStatus === 'suspended' ? 'warning' : 'question',
    confirmButtonText: nextStatus === 'suspended' ? 'Sí, suspender licencia' : 'Sí, reactivar licencia',
    cancelButtonText: 'Cancelar',
  })
  if (!confirmed) return

  try {
    await axios.patch(`/central/tenants/${raw.id}/status`, { status: nextStatus })
    toast.success(nextStatus === 'suspended' ? 'Licencia suspendida' : 'Licencia reactivada exitosamente')
    await Promise.all([fetchTenants(), fetchMetrics()])
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error cambiando el estado de la licencia')
  }
}

const handleReplicateDemo = async (item) => {
  const row = item?.raw ?? item ?? {}
  const tenantId = row.id
  if (!tenantId || isReplicatingDemoId.value) return

  const confirmed = await confirmDialog({
    title: '¿Replicar BD completa desde Farmacia BS?',
    text: 'Se copiarán todos los datos de Farmacia BS hacia este entorno Demo (preservando sus usuarios actuales) y se actualizarán Proveedores, Productos del Master y Comparador.',
    icon: 'warning',
    confirmButtonText: 'Sí, replicar todo',
    cancelButtonText: 'Cancelar',
  })
  if (!confirmed) return

  isReplicatingDemoId.value = tenantId
  try {
    const { data } = await axios.post(`/central/tenants/${tenantId}/replicate-demo`, {
      source_tenant: 'farmaciabs',
      sync_catalog: true,
    })
    toast.success(data?.message || 'Entorno Demo replicado exitosamente.')
    await fetchTenants()
  } catch (error) {
    console.error('Error al replicar BD hacia Demo:', error)
    toast.error(error?.response?.data?.message || 'No se pudo replicar la BD hacia Demo.')
  } finally {
    isReplicatingDemoId.value = null
  }
}

// Debounce del buscador para evitar filtrados innecesarios por pulsación
watch(searchInput, (val) => {
  if (searchDebounceTimer) {
    clearTimeout(searchDebounceTimer)
  }
  const normalized = typeof val === 'string' ? val : ''
  if (!normalized.trim()) {
    debouncedSearchQuery.value = ''
    return
  }
  searchDebounceTimer = setTimeout(() => {
    debouncedSearchQuery.value = normalized
  }, 250)
})

watch([debouncedSearchQuery, statusFilter, planFilter, sellerFilter, verticalFilter], () => {
  if (isHydratingQuery.value) return
  page.value = 1
  syncFiltersToQuery()
  if (hasLoadedOnce.value) {
    fetchTenants()
  }
})

watch(
  () => [route.query.search, route.query.status, route.query.plan, route.query.seller, route.query.vertical],
  () => {
    const prevSignature = `${debouncedSearchQuery.value}|${statusFilter.value}|${planFilter.value}|${sellerFilter.value}|${verticalFilter.value}`
    hydrateFiltersFromQuery()
    const nextSignature = `${debouncedSearchQuery.value}|${statusFilter.value}|${planFilter.value}|${sellerFilter.value}|${verticalFilter.value}`
    if (hasLoadedOnce.value && prevSignature !== nextSignature) {
      page.value = 1
      fetchTenants()
    }
  },
)

onMounted(() => {
  if (isRestrictedTenant.value) return
  hydrateFiltersFromQuery()
  Promise.all([
    fetchTenants(),
    fetchMetrics(),
    fetchPlans(),
    fetchSellers(),
    fetchVerticalPresets(),
  ])
})

onUnmounted(() => {
  if (searchDebounceTimer) {
    clearTimeout(searchDebounceTimer)
    searchDebounceTimer = null
  }
})
</script>

<template>
  <div v-if="isRestrictedTenant">
    <VAlert
      type="warning"
      variant="tonal"
      class="mb-6"
      title="Módulo Exclusivo de la Consola Central"
    >
      La gestión de clientes y licencias SaaS solo está habilitada desde el dominio principal del sistema.
    </VAlert>
  </div>

  <div v-else>
    <!-- Encabezado principal -->
    <div class="d-flex flex-column flex-md-row align-stretch align-md-center justify-space-between mb-5 ga-3">
      <div class="d-flex align-center ga-2 flex-wrap">
        <h1 class="text-h5 font-weight-bold text-high-emphasis mb-0">
          Clientes y Licencias
        </h1>
        <VChip
          size="x-small"
          color="primary"
          variant="tonal"
          class="font-weight-medium"
        >
          {{ metrics.total_subscriptions || totalItems }} clientes
        </VChip>
      </div>

      <div class="d-flex align-center flex-wrap ga-2 justify-start justify-md-end">
        <VBtn
          color="warning"
          variant="outlined"
          prepend-icon="tabler-database-search"
          :loading="isLoadingOrphans"
          class="font-weight-medium text-none"
          @click="fetchOrphanTenants"
        >
          Detectar BDs sin vincular
        </VBtn>

        <VBtn
          color="primary"
          variant="flat"
          prepend-icon="tabler-plus"
          class="font-weight-medium text-none"
          @click="isCreateDialogOpen = true"
        >
          Nueva Empresa
        </VBtn>
      </div>
    </div>

    <!-- KPIs propios de la vista (4 tarjetas clicables que filtran la tabla) -->
    <VRow v-if="(isLoadingMetrics || isLoading) && !hasLoadedOnce" class="mb-5">
      <VCol v-for="n in 4" :key="n" cols="12" sm="6" lg="3">
        <VSkeletonLoader type="article" class="rounded-lg border bg-surface" />
      </VCol>
    </VRow>

    <VRow v-else class="mb-5">
      <VCol
        v-for="kpi in kpiCards"
        :key="kpi.key"
        cols="12"
        sm="6"
        lg="3"
      >
        <VCard
          role="button"
          tabindex="0"
          :aria-pressed="statusFilter === kpi.key"
          :variant="statusFilter === kpi.key ? 'tonal' : 'outlined'"
          :color="statusFilter === kpi.key ? kpi.color : undefined"
          class="pa-4 rounded-lg h-100 saas-kpi-card"
          :class="statusFilter === kpi.key ? 'saas-kpi-card--active' : 'bg-surface'"
          @click="toggleKpiFilter(kpi.key)"
          @keydown.enter.prevent="toggleKpiFilter(kpi.key)"
          @keydown.space.prevent="toggleKpiFilter(kpi.key)"
        >
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-caption font-weight-semibold text-medium-emphasis">
              {{ kpi.label }}
            </span>
            <VIcon :icon="kpi.icon" size="18" :color="kpi.color" />
          </div>
          <div
            class="text-h4 font-weight-bold"
            :class="kpi.count > 0 && (kpi.key === 'at_risk' || kpi.key === 'expiring_soon') ? `text-${kpi.color}` : 'text-high-emphasis'"
          >
            {{ kpi.count }}
          </div>
          <div class="d-flex align-center justify-space-between mt-1">
            <span class="text-caption text-medium-emphasis">
              {{ kpi.subtitle }}
            </span>
            <VChip
              v-if="statusFilter === kpi.key"
              size="x-small"
              :color="kpi.color"
              variant="flat"
              class="font-weight-bold"
            >
              Activo
            </VChip>
          </div>
        </VCard>
      </VCol>
    </VRow>

    <!-- Banner superior para Bases de Datos sin vincular -->
    <VAlert
      v-if="orphanTenants.length > 0"
      type="warning"
      variant="tonal"
      border="start"
      icon="tabler-database-exclamation"
      class="mb-5 rounded-lg"
    >
      <div class="d-flex flex-column flex-sm-row align-start align-sm-center justify-space-between ga-2">
        <div>
          <div class="text-subtitle-2 font-weight-bold">
            {{ orphanTenants.length === 1
              ? '1 base de datos sin vincular detectada'
              : `${orphanTenants.length} bases de datos sin vincular detectadas`
            }}
          </div>
          <div class="text-caption">
            Se muestran fuera del listado comercial para vincularlas manualmente a un tenant.
          </div>
        </div>
        <VBtn
          variant="tonal"
          color="warning"
          size="small"
          class="text-none flex-shrink-0"
          :append-icon="isOrphansExpanded ? 'tabler-chevron-up' : 'tabler-chevron-down'"
          @click="isOrphansExpanded = !isOrphansExpanded"
        >
          {{ isOrphansExpanded ? 'Ocultar bases' : 'Revisar y vincular' }}
        </VBtn>
      </div>

      <VExpandTransition>
        <div v-if="isOrphansExpanded" class="mt-3 pt-3 border-t">
          <div class="d-flex flex-wrap ga-2">
            <VSheet
              v-for="orphan in orphanTenants"
              :key="orphan.id || orphan.database || orphan.company_name"
              border
              rounded="lg"
              class="px-3 py-2 d-flex align-center ga-3 bg-surface"
            >
              <div class="d-flex flex-column">
                <span class="text-body-2 font-weight-semibold text-high-emphasis">
                  {{ orphan.company_name || orphan.database || orphan.id }}
                </span>
                <span v-if="orphan.database" class="text-caption text-medium-emphasis">
                  BD: {{ orphan.database }}
                </span>
              </div>
              <VBtn
                variant="tonal"
                color="success"
                size="x-small"
                prepend-icon="tabler-link"
                class="text-none"
                @click="openLinkDialog(orphan)"
              >
                Vincular
              </VBtn>
            </VSheet>
          </div>
        </div>
      </VExpandTransition>
    </VAlert>

    <!-- Tarjeta principal: barra de filtros + tabla de 6 columnas -->
    <VCard class="rounded-lg border shadow-sm overflow-hidden">
      <VCardText class="pa-4">
        <div class="d-flex flex-column flex-md-row align-stretch align-md-center justify-space-between ga-3">
          <!-- Filtros siempre visibles: Buscador + Estado -->
          <div class="d-flex flex-column flex-sm-row align-stretch align-sm-center ga-2 flex-grow-1">
            <VTextField
              v-model="searchInput"
              density="compact"
              placeholder="Buscar empresa, dominio, llave, correo o vendedor..."
              prepend-inner-icon="tabler-search"
              variant="outlined"
              hide-details
              clearable
              class="saas-search-field flex-grow-1"
            />
            <VSelect
              v-model="statusFilter"
              :items="STATUS_FILTER_OPTIONS"
              density="compact"
              variant="outlined"
              hide-details
              class="saas-status-select"
            />
          </div>

          <!-- Popover Más filtros + Limpiar + Refresco acotado -->
          <div class="d-flex align-center flex-wrap ga-2 justify-end">
            <VMenu
              v-model="isMoreFiltersOpen"
              :close-on-content-click="false"
              location="bottom end"
            >
              <template #activator="{ props: menuProps }">
                <VBtn
                  v-bind="menuProps"
                  :variant="secondaryFiltersCount > 0 ? 'tonal' : 'outlined'"
                  :color="secondaryFiltersCount > 0 ? 'primary' : 'secondary'"
                  size="small"
                  prepend-icon="tabler-adjustments-horizontal"
                  class="text-none"
                >
                  Más filtros
                  <VChip
                    v-if="secondaryFiltersCount > 0"
                    size="x-small"
                    color="primary"
                    variant="flat"
                    class="ms-2 font-weight-bold"
                  >
                    {{ secondaryFiltersCount }}
                  </VChip>
                </VBtn>
              </template>

              <VCard width="320" class="pa-4 rounded-lg border">
                <div class="d-flex align-center justify-space-between mb-3">
                  <span class="text-subtitle-2 font-weight-bold">
                    Filtros adicionales
                  </span>
                  <VBtn
                    v-if="secondaryFiltersCount > 0"
                    variant="text"
                    size="x-small"
                    color="secondary"
                    class="text-none"
                    @click="clearSecondaryFilters"
                  >
                    Restablecer
                  </VBtn>
                </div>

                <div class="d-flex flex-column ga-3">
                  <VSelect
                    v-model="planFilter"
                    :items="planFilterItems"
                    item-title="title"
                    item-value="value"
                    label="Plan"
                    density="compact"
                    variant="outlined"
                    hide-details
                  />

                  <VSelect
                    v-if="showSellerFilter"
                    v-model="sellerFilter"
                    :items="sellerFilterItems"
                    item-title="title"
                    item-value="value"
                    label="Vendedor"
                    density="compact"
                    variant="outlined"
                    hide-details
                  />

                  <VSelect
                    v-model="verticalFilter"
                    :items="verticalFilterItems"
                    item-title="title"
                    item-value="value"
                    label="Vertical"
                    density="compact"
                    variant="outlined"
                    hide-details
                  />
                </div>

                <div class="d-flex justify-end mt-4">
                  <VBtn
                    variant="tonal"
                    color="primary"
                    size="small"
                    class="text-none"
                    @click="isMoreFiltersOpen = false"
                  >
                    Aplicar
                  </VBtn>
                </div>
              </VCard>
            </VMenu>

            <VBtn
              v-if="hasActiveFilters"
              variant="text"
              color="secondary"
              size="small"
              prepend-icon="tabler-filter-off"
              class="text-none"
              @click="clearFilters"
            >
              Limpiar filtros
            </VBtn>

            <VTooltip text="Actualizar clientes y KPIs" location="top">
              <template #activator="{ props: tooltipProps }">
                <VBtn
                  v-bind="tooltipProps"
                  variant="tonal"
                  color="primary"
                  size="small"
                  icon="tabler-refresh"
                  :loading="isLoading || isLoadingMetrics"
                  aria-label="Actualizar clientes y KPIs"
                  @click="refreshAll"
                />
              </template>
            </VTooltip>
          </div>
        </div>

        <!-- Contador de resultados -->
        <div class="d-flex align-center justify-space-between mt-3">
          <span class="text-caption text-medium-emphasis">
            Mostrando <strong class="text-high-emphasis">{{ manageableTenants.length }}</strong> de <strong class="text-high-emphasis">{{ totalItems }}</strong>
          </span>
          <span class="text-caption text-medium-emphasis d-none d-sm-inline">
            Paginación y filtros sincronizados con el servidor central
          </span>
        </div>
      </VCardText>

      <VDivider />

      <VDataTableServer
        v-model:page="page"
        v-model:items-per-page="perPage"
        v-model:sort-by="sortBy"
        :headers="headers"
        :items="manageableTenants"
        :items-length="totalItems"
        :items-per-page-options="itemsPerPageOptions"
        :loading="isLoading"
        loading-text="Cargando empresas y licencias..."
        no-data-text="No se encontraron empresas con los filtros seleccionados"
        hover
        class="elevation-0 saas-clients-table"
        @update:options="handleTableOptionsUpdate"
      >
        <!-- Columna 1: Empresa / Dominio -->
        <template #item.company_name="{ item }">
          <div class="py-2 saas-company-cell">
            <div class="d-flex align-center ga-2">
              <VTooltip
                :text="getVerticalBadge(item.vertical ?? item.raw?.vertical, verticalOptions).label"
                location="top"
              >
                <template #activator="{ props: tooltipProps }">
                  <VIcon
                    v-bind="tooltipProps"
                    :icon="getVerticalBadge(item.vertical ?? item.raw?.vertical, verticalOptions).icon"
                    :color="getVerticalBadge(item.vertical ?? item.raw?.vertical, verticalOptions).color"
                    size="18"
                    class="flex-shrink-0"
                  />
                </template>
              </VTooltip>

              <a
                :href="getTenantUrl(item)"
                target="_blank"
                rel="noopener noreferrer"
                class="font-weight-bold text-primary text-decoration-none d-inline-flex align-center ga-1 text-truncate"
              >
                <span class="text-truncate">{{ item.company_name ?? item.raw?.company_name }}</span>
                <VIcon icon="tabler-external-link" size="13" class="flex-shrink-0" />
              </a>

              <VTooltip
                v-if="getPrimaryTenantBadge(item)"
                :text="getPrimaryTenantBadge(item).tooltip"
                location="top"
              >
                <template #activator="{ props: badgeTooltip }">
                  <VChip
                    v-bind="badgeTooltip"
                    size="x-small"
                    :color="getPrimaryTenantBadge(item).color"
                    :variant="getPrimaryTenantBadge(item).variant"
                    class="flex-shrink-0 font-weight-medium"
                  >
                    {{ getPrimaryTenantBadge(item).label }}
                  </VChip>
                </template>
              </VTooltip>
            </div>
            <div class="text-caption text-medium-emphasis text-truncate ps-6">
              {{ getTenantDomain(item) }}
            </div>
          </div>
        </template>

        <!-- Columna 2: Plan / Tarifa -->
        <template #item.plan="{ item }">
          <div v-if="isMasterRow(item)" class="d-flex flex-column">
            <span class="text-body-2 font-weight-medium text-high-emphasis">Corporativo</span>
            <span class="text-caption text-medium-emphasis">Sin cargo</span>
          </div>
          <div v-else class="d-flex flex-column">
            <div class="d-flex align-center ga-1">
              <VChip
                size="x-small"
                variant="tonal"
                :color="String(item.plan ?? item.raw?.plan ?? 'basic').toLowerCase() === 'pro' ? 'secondary' : 'primary'"
                class="font-weight-bold"
              >
                {{ item.plan_label ?? item.raw?.plan_label ?? formatPlanLabel(item.plan ?? item.raw?.plan) }}
              </VChip>
            </div>
            <div class="text-body-2 font-weight-semibold text-high-emphasis mt-1 text-no-wrap">
              <template v-if="isLifetimeBilling(item)">
                <span>${{ Number(item.monthly_price ?? item.raw?.monthly_price ?? 0).toFixed(2) }}</span>
                <span class="text-caption text-medium-emphasis font-weight-regular ms-1">· Vitalicia</span>
              </template>
              <template v-else>
                <span>${{ Number(item.monthly_price ?? item.raw?.monthly_price ?? 30).toFixed(2) }}</span>
                <span class="text-caption text-medium-emphasis font-weight-regular">{{ formatBillingCycleSuffix(item.billing_cycle ?? item.raw?.billing_cycle) }}</span>
              </template>
            </div>
          </div>
        </template>

        <!-- Columna 3: Estado -->
        <template #item.subscription_status="{ item }">
          <VChip
            size="small"
            variant="tonal"
            :color="getSubscriptionStatusMeta(item).color"
            :prepend-icon="getSubscriptionStatusMeta(item).icon"
            class="font-weight-bold text-no-wrap"
          >
            {{ getSubscriptionStatusMeta(item).label }}
          </VChip>
        </template>

        <!-- Columna 4: Vencimiento -->
        <template #item.billing_date="{ item }">
          <div v-if="isMasterRow(item)" class="text-caption text-medium-emphasis">
            Permanente
          </div>
          <div v-else-if="isLifetimeBilling(item)" class="d-flex flex-column">
            <span class="text-body-2 font-weight-medium text-high-emphasis">Vitalicia</span>
            <span class="text-caption text-medium-emphasis">Sin vencimiento</span>
          </div>
          <div v-else class="d-flex flex-column text-no-wrap">
            <span class="text-body-2 font-weight-medium text-high-emphasis">
              {{ item.billing_date ?? item.raw?.billing_date ?? 'Sin definir' }}
            </span>
            <span
              v-if="getDaysRemainingMeta(item)"
              class="text-caption font-weight-bold"
              :class="getDaysRemainingMeta(item).colorClass"
            >
              {{ getDaysRemainingMeta(item).label }}
            </span>
          </div>
        </template>

        <!-- Columna 5: Vendedor (o Contacto) -->
        <template #item.seller_name="{ item }">
          <div class="saas-seller-cell">
            <template v-if="item.seller_name ?? item.raw?.seller_name">
              <div class="text-body-2 font-weight-medium text-high-emphasis text-truncate">
                {{ item.seller_name ?? item.raw?.seller_name }}
              </div>
              <div
                v-if="item.contact_email ?? item.raw?.contact_email"
                class="text-caption text-medium-emphasis text-truncate"
              >
                {{ item.contact_email ?? item.raw?.contact_email }}
              </div>
            </template>
            <template v-else-if="(item.contact_name ?? item.raw?.contact_name) || (item.contact_email ?? item.raw?.contact_email)">
              <div class="text-body-2 text-high-emphasis text-truncate">
                {{ item.contact_name ?? item.raw?.contact_name ?? item.contact_email ?? item.raw?.contact_email }}
              </div>
              <div
                v-if="(item.contact_name ?? item.raw?.contact_name) && (item.contact_email ?? item.raw?.contact_email)"
                class="text-caption text-medium-emphasis text-truncate"
              >
                {{ item.contact_email ?? item.raw?.contact_email }}
              </div>
            </template>
            <span v-else class="text-caption text-medium-emphasis">Sin asignar</span>
          </div>
        </template>

        <!-- Columna 6: Acciones -->
        <template #item.actions="{ item }">
          <div class="d-flex justify-end align-center ga-1 text-no-wrap">
            <VTooltip v-if="!isMasterRow(item)" text="Registrar cobro" location="top">
              <template #activator="{ props: tipProps }">
                <VBtn
                  v-bind="tipProps"
                  icon="tabler-cash-banknote"
                  variant="text"
                  color="success"
                  size="small"
                  aria-label="Registrar cobro"
                  @click="openPaymentDialog(item)"
                />
              </template>
            </VTooltip>

            <VTooltip v-if="isMasterContext" text="Ficha de licencia" location="top">
              <template #activator="{ props: tipProps }">
                <VBtn
                  v-bind="tipProps"
                  icon="tabler-license"
                  variant="text"
                  color="primary"
                  size="small"
                  aria-label="Ficha de licencia"
                  @click="openLicenseDrawer(item)"
                />
              </template>
            </VTooltip>

            <VMenu location="bottom end">
              <template #activator="{ props: menuProps }">
                <VBtn
                  v-bind="menuProps"
                  icon="tabler-dots-vertical"
                  variant="text"
                  color="secondary"
                  size="small"
                  :loading="isReplicatingDemoId === (item.id ?? item.raw?.id)"
                  aria-label="Más acciones"
                />
              </template>

              <VList density="compact" min-width="220" class="py-1">
                <template v-if="!isMasterRow(item)">
                  <VListItem
                    prepend-icon="tabler-mail-forward"
                    title="Enviar correo de cobro"
                    @click="openSendBillingEmailDialog(item)"
                  />
                  <VListItem
                    :prepend-icon="(item.subscription_status ?? item.raw?.subscription_status) === 'suspended' ? 'tabler-lock-open' : 'tabler-lock'"
                    :title="(item.subscription_status ?? item.raw?.subscription_status) === 'suspended' ? 'Reactivar licencia' : 'Suspender licencia'"
                    @click="handleToggleSubscriptionStatus(item)"
                  />
                </template>

                <VListItem
                  prepend-icon="tabler-world"
                  title="Gestionar dominios"
                  @click="openManageDomainsDialog(item)"
                />

                <VListItem
                  v-if="isDemoTenantRow(item)"
                  prepend-icon="tabler-database-share"
                  title="Replicar BD Demo"
                  :disabled="Boolean(isReplicatingDemoId)"
                  @click="handleReplicateDemo(item)"
                />

                <template v-if="!isMasterRow(item)">
                  <VDivider class="my-1" />
                  <VListItem
                    prepend-icon="tabler-trash"
                    title="Eliminar empresa"
                    base-color="error"
                    @click="confirmDeleteTenant(item)"
                  />
                </template>
              </VList>
            </VMenu>
          </div>
        </template>

        <template #no-data>
          <div class="pa-8 text-center d-flex flex-column align-center">
            <VAvatar color="primary" variant="tonal" size="48" class="mb-3">
              <VIcon icon="tabler-building-store" size="26" />
            </VAvatar>
            <div class="text-subtitle-2 font-weight-bold text-high-emphasis mb-1">
              No se encontraron empresas
            </div>
            <p class="text-caption text-medium-emphasis mb-4">
              Ajusta los filtros de búsqueda o aprovisiona una nueva empresa cliente.
            </p>
            <div class="d-flex ga-2 flex-wrap justify-center">
              <VBtn
                v-if="hasActiveFilters"
                variant="outlined"
                color="secondary"
                size="small"
                prepend-icon="tabler-filter-off"
                class="text-none"
                @click="clearFilters"
              >
                Limpiar filtros
              </VBtn>
              <VBtn
                color="primary"
                variant="flat"
                size="small"
                prepend-icon="tabler-plus"
                class="text-none"
                @click="isCreateDialogOpen = true"
              >
                Nueva Empresa
              </VBtn>
            </div>
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <!-- Diálogos y drawer exclusivos de Clientes y Licencias -->
    <SaasRegisterPaymentDialog
      v-model="isPaymentDialogOpen"
      :tenants="nonOrphanTenants"
      :plan-options="planOptions"
      :payment-method-options="PAYMENT_METHOD_OPTIONS"
      :initial-tenant="paymentInitialTenant"
      @saved="refreshAll"
    />

    <SaasTenantFormDialog
      v-model="isCreateDialogOpen"
      :vertical-options="verticalOptions"
      :plan-options="planOptions"
      :seller-select-options="sellerSelectOptions"
      @saved="refreshAll"
    />

    <SaasTenantDomainsDialog
      v-model="isManageDomainsDialogOpen"
      :tenant="tenantForDomains"
      @updated="handleDomainsUpdated"
    />

    <SaasLinkOrphanDialog
      v-model="isLinkDialogOpen"
      :tenant="tenantToLink"
      @saved="handleOrphanLinked"
    />

    <SaasDeleteTenantDialog
      v-model="isDeleteDialogOpen"
      :tenant="tenantToDelete"
      @deleted="refreshAll"
    />

    <SaasBillingEmailDialog
      v-model="isSendBillingEmailDialogOpen"
      :tenant="billingEmailTarget"
      @sent="fetchTenants"
    />

    <SaasLicenseDrawer
      v-model="isLicenseDrawerOpen"
      :tenant-id="licenseDrawerTenantId"
      :plans="saasPlans"
      :sellers="saasSellers"
      @saved="refreshAll"
    />
  </div>
</template>

<style scoped>
.saas-kpi-card {
  cursor: pointer;
  transition: transform 0.15s ease, border-color 0.15s ease;
}

.saas-kpi-card:hover {
  transform: translateY(-1px);
}

.saas-kpi-card--active {
  border-width: 1px;
  border-style: solid;
}

.saas-search-field {
  min-inline-size: 240px;
}

.saas-status-select {
  inline-size: 100%;
  max-inline-size: 210px;
}

.saas-company-cell {
  max-inline-size: 280px;
}

.saas-seller-cell {
  max-inline-size: 180px;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), 0.12);
}
</style>
