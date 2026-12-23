<script setup>
import { ref, reactive, computed, onMounted, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'
import { useBrandingStore } from '@/stores/useBrandingStore'
import { useProductFormatting } from '@/composables/useProductFormatting'

const props = defineProps({
  sellers: {
    type: Array,
    default: () => [],
  },
  refreshKey: {
    type: Number,
    default: 0,
  },
})

const brandingStore = useBrandingStore()
// Reutiliza composable de formateo para mantener consistencia con banderas de vertical
const { isSaasAdmin } = useProductFormatting()

const isLoading = ref(false)
const loadError = ref('')

// Rango del mes en curso por defecto
const now = new Date()
const firstDayOfMonth = new Date(now.getFullYear(), now.getMonth(), 1).toISOString().slice(0, 10)
const lastDayOfMonth = new Date(now.getFullYear(), now.getMonth() + 1, 0).toISOString().slice(0, 10)

const filters = reactive({
  from: firstDayOfMonth,
  to: lastDayOfMonth,
  seller_id: null,
})

const subscriptionMetrics = reactive({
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
  expiring_soon_count: 0,
  by_vertical: {},
  by_plan: {},
})

const portfolioMetrics = reactive({
  period_from: firstDayOfMonth,
  period_to: lastDayOfMonth,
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

const localSellers = ref([])

const sellerOptions = computed(() => {
  const source = props.sellers.length > 0 ? props.sellers : localSellers.value
  return source.map(s => ({
    title: `${s.name} (${s.code})`,
    value: s.id,
  }))
})

const verticalLabels = {
  pharmacy: 'Farmacia',
  restaurant: 'Restaurante',
  minimarket: 'Minimarket',
  sports_rental: 'Alquiler Deportivo',
  saas_admin: 'Control SaaS',
}

const verticalDistribution = computed(() => {
  const entries = Object.entries(subscriptionMetrics.by_vertical || {})
  return entries.map(([key, count]) => ({
    key,
    label: verticalLabels[key] || key,
    count: Number(count || 0),
  }))
})

const planDistribution = computed(() => {
  const entries = Object.entries(subscriptionMetrics.by_plan || {})
  return entries.map(([key, count]) => ({
    key,
    label: String(key).toUpperCase(),
    count: Number(count || 0),
  }))
})

const atRiskSubscriptionsCount = computed(() =>
  Number(subscriptionMetrics.grace_count || 0)
  + Number(subscriptionMetrics.past_due_count || 0)
  + Number(subscriptionMetrics.suspended_count || 0),
)

const commissionHeaders = [
  { title: 'Vendedor', key: 'seller_name', sortable: true },
  { title: 'Esquema de Comisión', key: 'commission_type', sortable: false },
  { title: 'Cobrado (Periodo)', key: 'collected_usd', align: 'end', sortable: true },
  { title: 'Por Aprobar', key: 'pending_usd', align: 'end', sortable: true },
  { title: 'Comisión Devengada', key: 'earned_commission_usd', align: 'end', sortable: true },
  { title: 'Comisión Estimada', key: 'estimated_commission_usd', align: 'end', sortable: true },
]

const formatUsd = (value) => {
  const num = Number(value || 0)
  return `$${num.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
}

const getCommissionTypeMeta = (type, value) => {
  if (type === 'fixed') {
    return {
      label: `Fija por periodo (${formatUsd(value)})`,
      short: 'Fija por periodo',
      color: 'info',
      icon: 'tabler-coin',
    }
  }
  return {
    label: `${Number(value || 0).toFixed(2)}% sobre cobros`,
    short: '% sobre cobros',
    color: 'primary',
    icon: 'tabler-percentage',
  }
}

const fetchSellersIfNeeded = async () => {
  if (props.sellers.length > 0) return
  try {
    const { data } = await axios.get('/central/saas/sellers', { params: { per_page: 100 } })
    localSellers.value = data?.data || []
  } catch {
    // Silencioso si el usuario no tiene permiso para listar vendedores
    localSellers.value = []
  }
}

const loadDashboard = async () => {
  isLoading.value = true
  loadError.value = ''
  try {
    const [subRes, invRes] = await Promise.all([
      axios.get('/central/saas/metrics', {
        params: {
          seller_id: filters.seller_id || undefined,
        },
      }),
      axios.get('/central/saas/invoices/metrics', {
        params: {
          from: filters.from || undefined,
          to: filters.to || undefined,
          seller_id: filters.seller_id || undefined,
        },
      }),
    ])

    if (subRes?.data?.data) {
      Object.assign(subscriptionMetrics, subRes.data.data)
    }
    if (invRes?.data?.data) {
      Object.assign(portfolioMetrics, invRes.data.data)
    }
  } catch (error) {
    const msg = error?.response?.data?.message || 'No se pudieron cargar las métricas ejecutivas SaaS.'
    loadError.value = msg
    toast.error(msg)
  } finally {
    isLoading.value = false
  }
}

const resetFilters = () => {
  filters.from = firstDayOfMonth
  filters.to = lastDayOfMonth
  filters.seller_id = null
  loadDashboard()
}

watch(() => props.refreshKey, () => {
  loadDashboard()
})

onMounted(async () => {
  await fetchSellersIfNeeded()
  await loadDashboard()
})

defineExpose({ reload: loadDashboard })
</script>

<template>
  <VCardText class="pa-5">
    <!-- Cabecera y filtros del periodo -->
    <VRow align="center" class="mb-4">
      <VCol cols="12" md="5">
        <div class="d-flex align-center ga-2">
          <h3 class="text-h6 font-weight-bold mb-0">
            Resumen Ejecutivo SaaS
          </h3>
          <VChip
            v-if="brandingStore.isMaster || isSaasAdmin"
            size="x-small"
            color="primary"
            variant="tonal"
            class="font-weight-bold"
          >
            Control Maestro
          </VChip>
        </div>
        <p class="text-caption text-medium-emphasis mb-0">
          Indicadores financieros, cartera vencida y comisiones. Los tenants maestros (<code>is_master = true</code>) se excluyen de las métricas de mora y riesgo.
        </p>
      </VCol>

      <VCol cols="12" sm="4" md="2">
        <VTextField
          v-model="filters.from"
          type="date"
          label="Desde"
          density="compact"
          variant="outlined"
          hide-details
        />
      </VCol>

      <VCol cols="12" sm="4" md="2">
        <VTextField
          v-model="filters.to"
          type="date"
          label="Hasta"
          density="compact"
          variant="outlined"
          hide-details
        />
      </VCol>

      <VCol cols="12" sm="4" md="3">
        <div class="d-flex align-center ga-2">
          <VSelect
            v-model="filters.seller_id"
            :items="sellerOptions"
            label="Vendedor"
            density="compact"
            variant="outlined"
            clearable
            hide-details
          />
          <VBtn
            color="primary"
            icon="tabler-refresh"
            variant="tonal"
            :loading="isLoading"
            title="Aplicar filtros y actualizar"
            @click="loadDashboard"
          />
          <VBtn
            icon="tabler-filter-off"
            variant="text"
            title="Restablecer periodo actual"
            @click="resetFilters"
          />
        </div>
      </VCol>
    </VRow>

    <VAlert
      v-if="loadError"
      type="error"
      variant="tonal"
      class="mb-4"
      closable
      @click:close="loadError = ''"
    >
      {{ loadError }}
    </VAlert>

    <!-- Estado de carga inicial -->
    <VRow v-if="isLoading && !subscriptionMetrics.total_subscriptions && !portfolioMetrics.by_seller.length" class="mb-4">
      <VCol v-for="n in 4" :key="n" cols="12" sm="6" lg="3">
        <VSkeletonLoader type="card" />
      </VCol>
    </VRow>

    <!-- Tarjetas KPI principales -->
    <VRow v-else class="mb-5">
      <VCol cols="12" sm="6" lg="3">
        <VCard variant="outlined" class="pa-4 rounded-lg h-100">
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
              MRR / ARR Proyectado
            </span>
            <VAvatar color="primary" variant="tonal" size="34" rounded>
              <VIcon icon="tabler-chart-area-line" size="20" />
            </VAvatar>
          </div>
          <div class="text-h5 font-weight-black text-primary">
            {{ formatUsd(subscriptionMetrics.mrr_usd) }}
          </div>
          <div class="text-caption text-medium-emphasis mt-1">
            ARR: <strong>{{ formatUsd(subscriptionMetrics.arr_usd) }}</strong> USD/año
          </div>
        </VCard>
      </VCol>

      <VCol cols="12" sm="6" lg="3">
        <VCard variant="outlined" class="pa-4 rounded-lg h-100">
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
              Cartera por Cobrar
            </span>
            <VAvatar color="info" variant="tonal" size="34" rounded>
              <VIcon icon="tabler-wallet" size="20" />
            </VAvatar>
          </div>
          <div class="text-h5 font-weight-black text-info">
            {{ formatUsd(portfolioMetrics.accounts_receivable_usd) }}
          </div>
          <div class="text-caption text-medium-emphasis mt-1">
            Facturas abiertas: <strong>{{ portfolioMetrics.open_invoices_count }}</strong> · Pagadas: <strong>{{ portfolioMetrics.paid_invoices_count }}</strong>
          </div>
        </VCard>
      </VCol>

      <VCol cols="12" sm="6" lg="3">
        <VCard variant="outlined" class="pa-4 rounded-lg h-100">
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
              Saldo Vencido
            </span>
            <VAvatar color="error" variant="tonal" size="34" rounded>
              <VIcon icon="tabler-alert-triangle" size="20" />
            </VAvatar>
          </div>
          <div class="text-h5 font-weight-black text-error">
            {{ formatUsd(portfolioMetrics.overdue_usd) }}
          </div>
          <div class="text-caption text-medium-emphasis mt-1">
            Facturas vencidas: <strong>{{ portfolioMetrics.overdue_count }}</strong> · Anuladas: <strong>{{ portfolioMetrics.voided_invoices_count }}</strong>
          </div>
        </VCard>
      </VCol>

      <VCol cols="12" sm="6" lg="3">
        <VCard variant="outlined" class="pa-4 rounded-lg h-100">
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
              Cobrado en Periodo
            </span>
            <VAvatar color="success" variant="tonal" size="34" rounded>
              <VIcon icon="tabler-cash" size="20" />
            </VAvatar>
          </div>
          <div class="text-h5 font-weight-black text-success">
            {{ formatUsd(portfolioMetrics.collected_in_period_usd) }}
          </div>
          <div class="text-caption text-medium-emphasis mt-1">
            Pagos por aprobar: <strong>{{ portfolioMetrics.pending_payments_count }}</strong>
          </div>
        </VCard>
      </VCol>
    </VRow>

    <!-- Estado de suscripciones excluyendo Tenant Maestro -->
    <VRow class="mb-5">
      <VCol cols="12" md="7">
        <VCard variant="outlined" class="pa-4 rounded-lg h-100">
          <div class="d-flex align-center justify-space-between mb-3">
            <span class="text-subtitle-2 font-weight-bold">
              Suscripciones en Seguimiento / Riesgo (excl. Tenant Maestro)
            </span>
            <VChip
              size="small"
              :color="atRiskSubscriptionsCount > 0 ? 'warning' : 'success'"
              variant="tonal"
              class="font-weight-bold"
            >
              {{ atRiskSubscriptionsCount }} en riesgo
            </VChip>
          </div>

          <VRow>
            <VCol cols="6" sm="4">
              <div class="pa-3 rounded border text-center">
                <div class="text-h5 font-weight-black text-warning">
                  {{ subscriptionMetrics.grace_count }}
                </div>
                <div class="text-caption text-medium-emphasis font-weight-medium">
                  En Gracia (<code>grace</code>)
                </div>
              </div>
            </VCol>
            <VCol cols="6" sm="4">
              <div class="pa-3 rounded border text-center">
                <div class="text-h5 font-weight-black text-deep-orange">
                  {{ subscriptionMetrics.past_due_count }}
                </div>
                <div class="text-caption text-medium-emphasis font-weight-medium">
                  Vencidas (<code>past_due</code>)
                </div>
              </div>
            </VCol>
            <VCol cols="12" sm="4">
              <div class="pa-3 rounded border text-center">
                <div class="text-h5 font-weight-black text-error">
                  {{ subscriptionMetrics.suspended_count }}
                </div>
                <div class="text-caption text-medium-emphasis font-weight-medium">
                  Suspendidas (<code>suspended</code>)
                </div>
              </div>
            </VCol>
          </VRow>

          <div class="d-flex flex-wrap ga-3 mt-3 text-caption text-medium-emphasis">
            <span>Activas: <strong>{{ subscriptionMetrics.active_count }}</strong></span>
            <span>Prueba: <strong>{{ subscriptionMetrics.trial_count }}</strong></span>
            <span>Por vencer (7 días): <strong>{{ subscriptionMetrics.expiring_soon_count }}</strong></span>
            <span>Total clientes: <strong>{{ subscriptionMetrics.total_subscriptions }}</strong></span>
          </div>
        </VCard>
      </VCol>

      <VCol cols="12" md="5">
        <VCard variant="outlined" class="pa-4 rounded-lg h-100">
          <div class="text-subtitle-2 font-weight-bold mb-3">
            Distribución por Vertical y Plan
          </div>

          <div class="mb-3">
            <div class="text-caption text-medium-emphasis mb-1">
              Por vertical activa
            </div>
            <div v-if="verticalDistribution.length" class="d-flex flex-wrap ga-2">
              <VChip
                v-for="item in verticalDistribution"
                :key="item.key"
                size="small"
                variant="tonal"
                color="primary"
              >
                {{ item.label }}: <strong class="ms-1">{{ item.count }}</strong>
              </VChip>
            </div>
            <div v-else class="text-caption text-medium-emphasis">
              Sin suscripciones registradas.
            </div>
          </div>

          <VDivider class="my-3" />

          <div>
            <div class="text-caption text-medium-emphasis mb-1">
              Por plan contratado
            </div>
            <div v-if="planDistribution.length" class="d-flex flex-wrap ga-2">
              <VChip
                v-for="item in planDistribution"
                :key="item.key"
                size="small"
                variant="tonal"
                color="secondary"
              >
                {{ item.label }}: <strong class="ms-1">{{ item.count }}</strong>
              </VChip>
            </div>
            <div v-else class="text-caption text-medium-emphasis">
              Sin planes asignados.
            </div>
          </div>
        </VCard>
      </VCol>
    </VRow>

    <!-- Comisiones por vendedor -->
    <VCard variant="outlined" class="rounded-lg">
      <VCardTitle class="pa-4 d-flex flex-wrap align-center justify-space-between ga-2">
        <div>
          <div class="text-subtitle-1 font-weight-bold">
            Comisiones por Vendedor
          </div>
          <div class="text-caption text-medium-emphasis">
            Periodo: {{ portfolioMetrics.period_from || filters.from }} al {{ portfolioMetrics.period_to || filters.to }} · Se indica explícitamente si la comisión es <strong>fija por periodo</strong> o <strong>% sobre cobros</strong>.
          </div>
        </div>
        <div class="d-flex ga-2">
          <VChip color="success" variant="tonal" size="small" class="font-weight-bold">
            Devengado: {{ formatUsd(portfolioMetrics.earned_commissions_usd) }}
          </VChip>
          <VChip color="info" variant="tonal" size="small" class="font-weight-bold">
            Estimado: {{ formatUsd(portfolioMetrics.estimated_commissions_usd) }}
          </VChip>
        </div>
      </VCardTitle>
      <VDivider />

      <VDataTable
        :headers="commissionHeaders"
        :items="portfolioMetrics.by_seller || []"
        :loading="isLoading"
        density="comfortable"
        hover
        no-data-text="No hay cobros asociados a vendedores en el periodo seleccionado."
      >
        <template #item.seller_name="{ item }">
          <div class="d-flex flex-column py-1">
            <span class="font-weight-bold">{{ item.seller_name }}</span>
            <span class="text-caption text-medium-emphasis">{{ item.seller_code }}</span>
          </div>
        </template>

        <template #item.commission_type="{ item }">
          <VChip
            size="small"
            variant="tonal"
            :color="getCommissionTypeMeta(item.commission_type, item.commission_value).color"
            :prepend-icon="getCommissionTypeMeta(item.commission_type, item.commission_value).icon"
            class="font-weight-medium"
          >
            {{ getCommissionTypeMeta(item.commission_type, item.commission_value).label }}
          </VChip>
        </template>

        <template #item.collected_usd="{ item }">
          <span class="font-weight-bold text-success">{{ formatUsd(item.collected_usd) }}</span>
        </template>

        <template #item.pending_usd="{ item }">
          <span class="text-medium-emphasis">{{ formatUsd(item.pending_usd) }}</span>
        </template>

        <template #item.earned_commission_usd="{ item }">
          <span class="font-weight-bold">{{ formatUsd(item.earned_commission_usd) }}</span>
        </template>

        <template #item.estimated_commission_usd="{ item }">
          <span class="text-info font-weight-medium">{{ formatUsd(item.estimated_commission_usd) }}</span>
        </template>
      </VDataTable>
    </VCard>
  </VCardText>
</template>
