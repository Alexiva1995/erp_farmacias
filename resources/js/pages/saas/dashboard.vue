<script setup>
import { ref, reactive, computed, onMounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'
import { useBrandingStore } from '@/stores/useBrandingStore'
import SaasExecutiveDashboard from '@/components/saas/SaasExecutiveDashboard.vue'
import SaasGrowthMetaAdsPanel from '@/components/saas/SaasGrowthMetaAdsPanel.vue'
import {
  formatUsd,
  formatUsdWhole,
  getCurrentMonthRange,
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

const { from: defaultPeriodFrom, to: defaultPeriodTo } = getCurrentMonthRange()

const isLoadingMetrics = ref(false)
const hasLoadedMetricsOnce = ref(false)
const sellers = ref([])

const executiveFilters = reactive({
  from: defaultPeriodFrom,
  to: defaultPeriodTo,
  seller_id: null,
})

const metrics = reactive({
  period_from: defaultPeriodFrom,
  period_to: defaultPeriodTo,
  mrr_usd: 0,
  arr_usd: 0,
  collected_this_month_usd: 0,
  pending_approvals_count: 0,
  total_subscriptions: 0,
  active_count: 0,
  trial_count: 0,
  grace_count: 0,
  past_due_count: 0,
  suspended_count: 0,
  at_risk_count: 0,
  expiring_soon_count: 0,
  by_vertical: {},
  by_plan: {},
})

const portfolioMetrics = reactive({
  period_from: defaultPeriodFrom,
  period_to: defaultPeriodTo,
  accounts_receivable_usd: 0,
  overdue_usd: 0,
  overdue_count: 0,
  open_invoices_count: 0,
  paid_invoices_count: 0,
  voided_invoices_count: 0,
  collected_in_period_usd: 0,
  pending_payments_count: 0,
  earned_commissions_usd: 0,
  estimated_commissions_usd: 0,
  by_seller: [],
})

const sellerSelectOptions = computed(() =>
  sellers.value.map(s => ({
    title: `${s.name} (${s.code})${s.is_active ? '' : ' [Inactivo]'}`,
    value: s.id,
  })),
)

const atRiskSubscriptionsCount = computed(() =>
  Number(metrics.grace_count || 0)
  + Number(metrics.past_due_count || 0)
  + Number(metrics.suspended_count || 0),
)

// Hidratar filtros de periodo y vendedor desde route.query
const hydrateFiltersFromQuery = () => {
  const fromParam = normalizeQueryString(route.query.from)
  const toParam = normalizeQueryString(route.query.to)
  const sellerParam = normalizeQueryString(route.query.seller_id)

  executiveFilters.from = fromParam || defaultPeriodFrom
  executiveFilters.to = toParam || defaultPeriodTo

  if (sellerParam) {
    const parsed = Number(sellerParam)
    executiveFilters.seller_id = Number.isNaN(parsed) ? null : parsed
  } else {
    executiveFilters.seller_id = null
  }
}

// Persistir filtros activos en route.query para sobrevivir recargas (F5)
const syncFiltersToQuery = () => {
  const nextQuery = {}
  if (executiveFilters.from && executiveFilters.from !== defaultPeriodFrom) {
    nextQuery.from = executiveFilters.from
  }
  if (executiveFilters.to && executiveFilters.to !== defaultPeriodTo) {
    nextQuery.to = executiveFilters.to
  }
  if (executiveFilters.seller_id) {
    nextQuery.seller_id = String(executiveFilters.seller_id)
  }

  router.replace({ query: nextQuery }).catch(() => {})
}

const fetchSellers = async () => {
  try {
    const { data } = await axios.get('/central/saas/sellers', { params: { per_page: 100 } })
    sellers.value = Array.isArray(data?.data) ? data.data : []
  } catch {
    sellers.value = []
  }
}

const fetchMetrics = async () => {
  isLoadingMetrics.value = true
  try {
    const queryParams = {
      from: executiveFilters.from || undefined,
      to: executiveFilters.to || undefined,
      seller_id: executiveFilters.seller_id || undefined,
    }
    const [subRes, invRes] = await Promise.all([
      axios.get('/central/saas/metrics', { params: queryParams }),
      axios.get('/central/saas/invoices/metrics', { params: queryParams }).catch(() => null),
    ])

    if (subRes?.data?.data) {
      Object.assign(metrics, subRes.data.data)
    }
    if (invRes?.data?.data) {
      Object.assign(portfolioMetrics, invRes.data.data)
    }
    hasLoadedMetricsOnce.value = true
  } catch (error) {
    console.error('Error cargando métricas SaaS:', error)
    toast.error(error?.response?.data?.message || 'Error al cargar el resumen ejecutivo SaaS')
  } finally {
    isLoadingMetrics.value = false
  }
}

const applyFilters = () => {
  syncFiltersToQuery()
  fetchMetrics()
}

const resetFilters = () => {
  executiveFilters.from = defaultPeriodFrom
  executiveFilters.to = defaultPeriodTo
  executiveFilters.seller_id = null
  syncFiltersToQuery()
  fetchMetrics()
}

// Navegación directa hacia vistas dedicadas desde accesos rápidos del resumen
const handleNavigateTab = (targetTab, subTab = null) => {
  if (targetTab === 'sellers') {
    router.push({ name: 'saas-sellers' })
    return
  }
  if (targetTab === 'invoices') {
    router.push({
      name: 'saas-invoices',
      query: subTab ? { tab: subTab } : undefined,
    })
    return
  }
  if (targetTab === 'tenants' || targetTab === 'clients') {
    router.push({ name: 'saas-clients' })
    return
  }
  if (targetTab === 'plans' || targetTab === 'settings') {
    router.push({ name: 'saas-settings' })
  }
}

watch(
  () => [route.query.from, route.query.to, route.query.seller_id],
  () => {
    const prevFrom = executiveFilters.from
    const prevTo = executiveFilters.to
    const prevSeller = executiveFilters.seller_id
    hydrateFiltersFromQuery()
    if (
      executiveFilters.from !== prevFrom
      || executiveFilters.to !== prevTo
      || executiveFilters.seller_id !== prevSeller
    ) {
      fetchMetrics()
    }
  },
)

onMounted(() => {
  if (isRestrictedTenant.value) return
  hydrateFiltersFromQuery()
  Promise.all([fetchMetrics(), fetchSellers()])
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
      El resumen ejecutivo SaaS solo está habilitado desde el dominio principal del sistema.
    </VAlert>
  </div>

  <div v-else>
    <!-- Encabezado principal -->
    <div class="d-flex flex-column flex-md-row align-stretch align-md-center justify-space-between mb-5 ga-3">
      <div>
        <h1 class="text-h5 font-weight-semibold text-high-emphasis mb-0">
          Resumen SaaS
        </h1>
        <p class="text-caption text-medium-emphasis mb-0 mt-1">
          Indicadores comerciales, salud de cartera y rendimiento de adquisición.
        </p>
      </div>

      <div class="d-flex align-center flex-wrap ga-2 justify-start justify-md-end">
        <VBtn
          variant="outlined"
          color="default"
          rounded="pill"
          prepend-icon="tabler-building-store"
          class="text-none saas-neutral-btn"
          :to="{ name: 'saas-clients' }"
        >
          Ver clientes
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          rounded="pill"
          prepend-icon="tabler-refresh"
          class="text-none"
          :loading="isLoadingMetrics"
          @click="fetchMetrics"
        >
          Actualizar
        </VBtn>
      </div>
    </div>

    <!-- Filtros de periodo y vendedor persistidos en URL -->
    <VCard variant="outlined" class="rounded-lg bg-surface mb-5">
      <VCardText class="pa-4">
        <VRow align="center">
          <VCol cols="12" sm="4" md="3">
            <VTextField
              v-model="executiveFilters.from"
              type="date"
              label="Desde"
              density="compact"
              variant="outlined"
              hide-details
              @update:model-value="applyFilters"
            />
          </VCol>
          <VCol cols="12" sm="4" md="3">
            <VTextField
              v-model="executiveFilters.to"
              type="date"
              label="Hasta"
              density="compact"
              variant="outlined"
              hide-details
              @update:model-value="applyFilters"
            />
          </VCol>
          <VCol cols="12" sm="4" md="4">
            <VSelect
              v-model="executiveFilters.seller_id"
              :items="sellerSelectOptions"
              item-title="title"
              item-value="value"
              label="Vendedor"
              placeholder="Todos los vendedores"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="applyFilters"
            />
          </VCol>
          <VCol cols="12" md="2" class="d-flex justify-end">
            <VBtn
              variant="outlined"
              color="default"
              size="small"
              rounded="pill"
              prepend-icon="tabler-filter-off"
              class="text-none saas-neutral-btn"
              @click="resetFilters"
            >
              Mes actual
            </VBtn>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- Fila superior de 4 KPIs -->
    <VRow v-if="isLoadingMetrics && !hasLoadedMetricsOnce" class="mb-5">
      <VCol v-for="n in 4" :key="n" cols="12" sm="6" lg="3">
        <VSkeletonLoader type="article" class="rounded-lg border bg-surface" />
      </VCol>
    </VRow>

    <VRow v-else class="mb-5">
      <VCol cols="12" sm="6" lg="3">
        <VCard variant="outlined" elevation="0" class="pa-4 rounded-lg h-100 bg-surface">
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-caption font-weight-medium text-medium-emphasis">
              MRR
            </span>
            <VIcon icon="tabler-trending-up" size="18" class="text-medium-emphasis" />
          </div>
          <div class="text-h4 font-weight-bold text-high-emphasis saas-tabular">
            {{ formatUsd(metrics.mrr_usd) }}
          </div>
          <div class="text-caption text-medium-emphasis mt-1 saas-tabular">
            ARR: <span class="font-weight-medium text-high-emphasis">{{ formatUsdWhole(metrics.arr_usd) }}/año</span>
          </div>
        </VCard>
      </VCol>

      <VCol cols="12" sm="6" lg="3">
        <VCard variant="outlined" elevation="0" class="pa-4 rounded-lg h-100 bg-surface">
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-caption font-weight-medium text-medium-emphasis">
              Cobrado en el periodo
            </span>
            <VIcon icon="tabler-cash" size="18" color="success" />
          </div>
          <div class="text-h4 font-weight-bold text-high-emphasis saas-tabular">
            {{ formatUsd(metrics.collected_this_month_usd) }}
          </div>
          <div class="text-caption text-medium-emphasis mt-1 saas-tabular">
            Por aprobar:
            <span
              class="font-weight-medium"
              :class="metrics.pending_approvals_count > 0 ? 'text-warning' : 'text-high-emphasis'"
            >
              {{ metrics.pending_approvals_count }}
            </span>
          </div>
        </VCard>
      </VCol>

      <VCol cols="12" sm="6" lg="3">
        <VCard variant="outlined" elevation="0" class="pa-4 rounded-lg h-100 bg-surface">
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-caption font-weight-medium text-medium-emphasis">
              Licencias activas
            </span>
            <VIcon icon="tabler-certificate" size="18" class="text-medium-emphasis" />
          </div>
          <div class="text-h4 font-weight-bold text-high-emphasis saas-tabular">
            {{ metrics.active_count }}
            <span class="text-h6 text-medium-emphasis font-weight-regular">/ {{ metrics.total_subscriptions }}</span>
          </div>
          <div class="text-caption text-medium-emphasis mt-1 saas-tabular">
            En prueba: <span class="font-weight-medium text-high-emphasis">{{ metrics.trial_count }}</span>
          </div>
        </VCard>
      </VCol>

      <VCol cols="12" sm="6" lg="3">
        <VCard variant="outlined" elevation="0" class="pa-4 rounded-lg h-100 bg-surface">
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-caption font-weight-medium text-medium-emphasis">
              Riesgo y mora
            </span>
            <VIcon
              :icon="atRiskSubscriptionsCount > 0 ? 'tabler-alert-triangle' : 'tabler-shield-check'"
              size="18"
              :color="atRiskSubscriptionsCount > 0 ? 'warning' : 'success'"
            />
          </div>
          <div
            class="text-h4 font-weight-bold saas-tabular"
            :class="atRiskSubscriptionsCount > 0 ? 'text-warning' : 'text-high-emphasis'"
          >
            {{ atRiskSubscriptionsCount }}
          </div>
          <div class="text-caption text-medium-emphasis mt-1 saas-tabular">
            En gracia: <span class="font-weight-medium text-high-emphasis">{{ metrics.grace_count }}</span>
            · Vencidas: <span class="font-weight-medium" :class="metrics.past_due_count > 0 ? 'text-error' : 'text-high-emphasis'">{{ metrics.past_due_count }}</span>
            · Suspendidas: <span class="font-weight-medium" :class="metrics.suspended_count > 0 ? 'text-error' : 'text-high-emphasis'">{{ metrics.suspended_count }}</span>
          </div>
        </VCard>
      </VCol>
    </VRow>

    <!-- Panel ejecutivo detallado -->
    <VCard variant="outlined" elevation="0" class="rounded-lg bg-surface overflow-hidden">
      <SaasExecutiveDashboard
        :subscription-metrics="metrics"
        :portfolio-metrics="portfolioMetrics"
        :filters="executiveFilters"
        :is-loading="isLoadingMetrics"
        @navigate-tab="handleNavigateTab"
      />
    </VCard>

    <!-- Panel de Growth & Meta Ads (solo lectura) -->
    <SaasGrowthMetaAdsPanel
      :from="executiveFilters.from"
      :to="executiveFilters.to"
    />
  </div>
</template>

<style scoped>
.saas-tabular {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.saas-neutral-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
  color: rgb(var(--v-theme-on-surface));
}
</style>
