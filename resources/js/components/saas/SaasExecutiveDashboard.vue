<script setup>
import { computed } from 'vue'
import { useBrandingStore } from '@/stores/useBrandingStore'
import { useProductFormatting } from '@/composables/useProductFormatting'

const props = defineProps({
  subscriptionMetrics: {
    type: Object,
    required: true,
  },
  portfolioMetrics: {
    type: Object,
    required: true,
  },
  filters: {
    type: Object,
    required: true,
  },
  isLoading: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['navigate-tab', 'register-payment'])

const brandingStore = useBrandingStore()
const { isSaasAdmin } = useProductFormatting()

const totalClients = computed(() => Number(props.subscriptionMetrics?.total_subscriptions || 0))

const computePercentage = (count) => {
  const total = totalClients.value
  if (total <= 0) return 0
  return Math.round((Number(count || 0) / total) * 100)
}

// Semáforo humano de salud de suscripciones (sin códigos técnicos expuestos)
const portfolioHealthRows = computed(() => [
  {
    key: 'active',
    label: 'Al día',
    description: 'Operación activa y pagos vigentes',
    count: Number(props.subscriptionMetrics?.active_count || 0),
    percent: computePercentage(props.subscriptionMetrics?.active_count),
    color: 'success',
    icon: 'tabler-circle-check',
  },
  {
    key: 'trial',
    label: 'En prueba',
    description: 'Evaluación comercial activa',
    count: Number(props.subscriptionMetrics?.trial_count || 0),
    percent: computePercentage(props.subscriptionMetrics?.trial_count),
    color: 'info',
    icon: 'tabler-clock-play',
  },
  {
    key: 'grace',
    label: 'En gracia',
    description: 'Corte cumplido dentro de días de tolerancia',
    count: Number(props.subscriptionMetrics?.grace_count || 0),
    percent: computePercentage(props.subscriptionMetrics?.grace_count),
    color: 'warning',
    icon: 'tabler-clock-exclamation',
  },
  {
    key: 'past_due',
    label: 'Vencida',
    description: 'Fuera de ventana de gracia, gestión prioritaria',
    count: Number(props.subscriptionMetrics?.past_due_count || 0),
    percent: computePercentage(props.subscriptionMetrics?.past_due_count),
    color: 'error',
    icon: 'tabler-alert-circle',
  },
  {
    key: 'suspended',
    label: 'Suspendida',
    description: 'Acceso restringido por mora acumulada',
    count: Number(props.subscriptionMetrics?.suspended_count || 0),
    percent: computePercentage(props.subscriptionMetrics?.suspended_count),
    color: 'secondary',
    icon: 'tabler-ban',
  },
])

const atRiskSubscriptionsCount = computed(() =>
  Number(props.subscriptionMetrics?.grace_count || 0)
  + Number(props.subscriptionMetrics?.past_due_count || 0)
  + Number(props.subscriptionMetrics?.suspended_count || 0),
)

const verticalMetaMap = {
  pharmacy: { label: 'Farmacia', icon: 'tabler-pill', color: 'primary' },
  restaurant: { label: 'Restaurante', icon: 'tabler-tools-kitchen-2', color: 'success' },
  minimarket: { label: 'Minimarket', icon: 'tabler-building-store', color: 'secondary' },
  sports_rental: { label: 'Alquiler Deportivo', icon: 'tabler-ball-football', color: 'info' },
  saas_admin: { label: 'Consola SaaS', icon: 'tabler-cloud-lock', color: 'primary' },
}

const verticalDistribution = computed(() => {
  const entries = Object.entries(props.subscriptionMetrics?.by_vertical || {})
  return entries
    .map(([key, count]) => {
      const meta = verticalMetaMap[key] || { label: key, icon: 'tabler-building', color: 'primary' }
      const numCount = Number(count || 0)
      return {
        key,
        label: meta.label,
        icon: meta.icon,
        color: meta.color,
        count: numCount,
        percent: computePercentage(numCount),
      }
    })
    .filter(item => item.count > 0)
    .sort((a, b) => b.count - a.count)
})

const planMetaMap = {
  basic: { label: 'Esencial', color: 'primary', icon: 'tabler-sparkles' },
  esencial: { label: 'Esencial', color: 'primary', icon: 'tabler-sparkles' },
  pro: { label: 'Pro', color: 'secondary', icon: 'tabler-rocket' },
}

const planDistribution = computed(() => {
  const rawByPlan = props.subscriptionMetrics?.by_plan || {}
  const normalizedCounts = {
    basic: 0,
    pro: 0,
  }
  const extraPlans = []

  Object.entries(rawByPlan).forEach(([rawKey, rawCount]) => {
    const key = String(rawKey || '').toLowerCase()
    const count = Number(rawCount || 0)
    if (key === 'basic' || key === 'esencial') {
      normalizedCounts.basic += count
    } else if (key === 'pro') {
      normalizedCounts.pro += count
    } else if (count > 0) {
      extraPlans.push({
        key,
        label: rawKey,
        color: 'info',
        icon: 'tabler-tag',
        count,
        percent: computePercentage(count),
      })
    }
  })

  const base = [
    {
      key: 'basic',
      label: planMetaMap.basic.label,
      color: planMetaMap.basic.color,
      icon: planMetaMap.basic.icon,
      count: normalizedCounts.basic,
      percent: computePercentage(normalizedCounts.basic),
    },
    {
      key: 'pro',
      label: planMetaMap.pro.label,
      color: planMetaMap.pro.color,
      icon: planMetaMap.pro.icon,
      count: normalizedCounts.pro,
      percent: computePercentage(normalizedCounts.pro),
    },
  ]

  return [...base, ...extraPlans]
})

const commissionHeaders = [
  { title: 'Vendedor', key: 'seller_name', sortable: true },
  { title: 'Esquema Comercial', key: 'commission_type', sortable: false },
  { title: 'Cobrado en Periodo', key: 'collected_usd', align: 'end', sortable: true },
  { title: 'Por Aprobar', key: 'pending_usd', align: 'end', sortable: true },
  { title: 'Comisión Devengada', key: 'earned_commission_usd', align: 'end', sortable: true },
  { title: 'Comisión Estimada', key: 'estimated_commission_usd', align: 'end', sortable: true },
]

const sellerCommissionItems = computed(() =>
  Array.isArray(props.portfolioMetrics?.by_seller) ? props.portfolioMetrics.by_seller : [],
)

const periodRangeLabel = computed(() => {
  const from = props.portfolioMetrics?.period_from || props.filters?.from || 'Inicio de mes'
  const to = props.portfolioMetrics?.period_to || props.filters?.to || 'Fin de mes'
  return `${from} al ${to}`
})

const formatUsd = (value) => {
  const num = Number(value || 0)
  return `$${num.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
}

const getCommissionTypeMeta = (type, value) => {
  if (type === 'fixed') {
    return {
      label: `Fija por periodo (${formatUsd(value)})`,
      color: 'info',
      icon: 'tabler-coin',
    }
  }
  if (type === 'tiered_portfolio') {
    return {
      label: `Alianza escalonada (${Number(value || 0).toFixed(0)}%)`,
      color: 'success',
      icon: 'tabler-trending-up',
    }
  }
  return {
    label: `${Number(value || 0).toFixed(1)}% sobre cobros`,
    color: 'primary',
    icon: 'tabler-percentage',
  }
}
</script>

<template>
  <VCardText class="pa-5">
    <!-- Estado de carga inicial -->
    <VRow v-if="isLoading && !totalClients && !sellerCommissionItems.length" class="mb-4">
      <VCol cols="12" md="7">
        <VSkeletonLoader type="article, list-item-two-line, list-item-two-line" />
      </VCol>
      <VCol cols="12" md="5">
        <VSkeletonLoader type="article, list-item-two-line" />
      </VCol>
    </VRow>

    <!-- Salud de cartera y distribución comercial -->
    <VRow v-else class="mb-5">
      <!-- Salud de Cartera con semáforo visual -->
      <VCol cols="12" lg="7">
        <VCard variant="outlined" class="pa-5 rounded-lg h-100 d-flex flex-column justify-space-between">
          <div>
            <div class="d-flex flex-wrap align-center justify-space-between ga-2 mb-4">
              <div>
                <div class="d-flex align-center ga-2">
                  <h3 class="text-subtitle-1 font-weight-bold mb-0">
                    Salud y Vigencia de Cartera
                  </h3>
                  <VChip
                    v-if="brandingStore.isMaster || isSaasAdmin"
                    size="x-small"
                    color="primary"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    Cartera Comercial
                  </VChip>
                </div>
                <p class="text-caption text-medium-emphasis mb-0">
                  Estado operativo de las suscripciones activas de clientes (excluye la instancia principal).
                </p>
              </div>

              <VChip
                size="small"
                :color="atRiskSubscriptionsCount > 0 ? 'warning' : 'success'"
                variant="tonal"
                :prepend-icon="atRiskSubscriptionsCount > 0 ? 'tabler-alert-triangle' : 'tabler-shield-check'"
                class="font-weight-bold"
              >
                {{ atRiskSubscriptionsCount > 0 ? `${atRiskSubscriptionsCount} en seguimiento` : 'Cartera al día' }}
              </VChip>
            </div>

            <div class="d-flex flex-column ga-3">
              <div
                v-for="row in portfolioHealthRows"
                :key="row.key"
                class="pa-3 rounded-lg border"
              >
                <div class="d-flex align-center justify-space-between mb-2">
                  <div class="d-flex align-center ga-2">
                    <VAvatar :color="row.color" variant="tonal" size="28" rounded>
                      <VIcon :icon="row.icon" size="16" />
                    </VAvatar>
                    <div>
                      <span class="text-body-2 font-weight-bold text-high-emphasis">
                        {{ row.label }}
                      </span>
                      <span class="text-caption text-medium-emphasis d-none d-sm-inline ms-2">
                        · {{ row.description }}
                      </span>
                    </div>
                  </div>

                  <div class="d-flex align-center ga-2">
                    <span class="text-body-2 font-weight-black">
                      {{ row.count }}
                    </span>
                    <VChip size="x-small" :color="row.color" variant="tonal" class="font-weight-bold">
                      {{ row.percent }}%
                    </VChip>
                  </div>
                </div>

                <VProgressLinear
                  :model-value="row.percent"
                  :color="row.color"
                  height="6"
                  rounded
                />
              </div>
            </div>
          </div>

          <div class="d-flex flex-wrap align-center justify-space-between ga-3 pt-4 mt-4 border-t text-caption text-medium-emphasis">
            <div class="d-flex flex-wrap ga-4">
              <span>Facturas abiertas: <strong class="text-high-emphasis">{{ portfolioMetrics.open_invoices_count || 0 }}</strong></span>
              <span>Facturas vencidas: <strong class="text-error">{{ portfolioMetrics.overdue_count || 0 }}</strong></span>
              <span>Por vencer (7 días): <strong class="text-warning">{{ subscriptionMetrics.expiring_soon_count || 0 }}</strong></span>
            </div>
            <span>Total clientes: <strong class="text-high-emphasis">{{ totalClients }}</strong></span>
          </div>
        </VCard>
      </VCol>

      <!-- Distribución por Plan y Vertical con barras de progreso -->
      <VCol cols="12" lg="5">
        <VCard variant="outlined" class="pa-5 rounded-lg h-100 d-flex flex-column justify-space-between">
          <div>
            <h3 class="text-subtitle-1 font-weight-bold mb-1">
              Distribución por Plan y Vertical
            </h3>
            <p class="text-caption text-medium-emphasis mb-4">
              Participación de planes comerciales activos y verticales operativas.
            </p>

            <!-- Planes Comerciales -->
            <div class="mb-4">
              <div class="d-flex align-center justify-space-between mb-2">
                <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
                  Planes Comerciales
                </span>
                <span class="text-caption text-medium-emphasis">
                  Esencial · Pro
                </span>
              </div>

              <div class="d-flex flex-column ga-3">
                <div v-for="plan in planDistribution" :key="plan.key">
                  <div class="d-flex align-center justify-space-between mb-1">
                    <div class="d-flex align-center ga-2">
                      <VIcon :icon="plan.icon" :color="plan.color" size="16" />
                      <span class="text-body-2 font-weight-bold">{{ plan.label }}</span>
                    </div>
                    <span class="text-caption font-weight-bold">
                      {{ plan.count }} cliente(s) · {{ plan.percent }}%
                    </span>
                  </div>
                  <VProgressLinear
                    :model-value="plan.percent"
                    :color="plan.color"
                    height="8"
                    rounded
                  />
                </div>
              </div>
            </div>

            <VDivider class="my-4" />

            <!-- Verticales de Negocio -->
            <div>
              <div class="text-caption font-weight-bold text-uppercase text-medium-emphasis mb-2">
                Verticales Activas
              </div>

              <div v-if="verticalDistribution.length" class="d-flex flex-column ga-3">
                <div v-for="vert in verticalDistribution" :key="vert.key">
                  <div class="d-flex align-center justify-space-between mb-1">
                    <div class="d-flex align-center ga-2">
                      <VIcon :icon="vert.icon" :color="vert.color" size="16" />
                      <span class="text-body-2 font-weight-medium">{{ vert.label }}</span>
                    </div>
                    <span class="text-caption font-weight-bold">
                      {{ vert.count }} · {{ vert.percent }}%
                    </span>
                  </div>
                  <VProgressLinear
                    :model-value="vert.percent"
                    :color="vert.color"
                    height="6"
                    rounded
                  />
                </div>
              </div>

              <div v-else class="pa-4 rounded-lg border text-center">
                <div class="text-caption text-medium-emphasis">
                  Aún no hay empresas clientes registradas para mostrar distribución por vertical.
                </div>
              </div>
            </div>
          </div>

          <div class="pt-4 mt-4 border-t d-flex justify-end">
            <VBtn
              size="small"
              variant="text"
              color="primary"
              append-icon="tabler-arrow-right"
              @click="emit('navigate-tab', 'tenants')"
            >
              Ver directorio de empresas
            </VBtn>
          </div>
        </VCard>
      </VCol>
    </VRow>

    <!-- Comisiones por vendedor con estado vacío accionable -->
    <VCard variant="outlined" class="rounded-lg">
      <VCardTitle class="pa-4 d-flex flex-wrap align-center justify-space-between ga-2">
        <div>
          <div class="text-subtitle-1 font-weight-bold">
            Comisiones por Vendedor
          </div>
          <div class="text-caption text-medium-emphasis">
            Periodo evaluado: <strong>{{ periodRangeLabel }}</strong> · Liquidación según esquema asignado a cada ejecutivo comercial.
          </div>
        </div>
        <div class="d-flex flex-wrap ga-2">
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
        :items="sellerCommissionItems"
        :loading="isLoading"
        density="comfortable"
        hover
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

        <template #no-data>
          <div class="pa-8 text-center d-flex flex-column align-center">
            <VAvatar color="primary" variant="tonal" size="48" class="mb-3">
              <VIcon icon="tabler-award" size="26" />
            </VAvatar>
            <div class="text-subtitle-2 font-weight-bold text-high-emphasis mb-1">
              Sin comisiones generadas en este periodo
            </div>
            <p class="text-caption text-medium-emphasis mb-4 saas-empty-copy">
              No se registran cobros asociados a vendedores entre las fechas seleccionadas. Asigna clientes a tu equipo comercial o registra un pago para calcular sus comisiones.
            </p>
            <div class="d-flex flex-wrap justify-center ga-2">
              <VBtn
                color="primary"
                variant="outlined"
                size="small"
                prepend-icon="tabler-users"
                @click="emit('navigate-tab', 'sellers')"
              >
                Gestionar Vendedores
              </VBtn>
              <VBtn
                color="primary"
                variant="flat"
                size="small"
                prepend-icon="tabler-cash-banknote"
                @click="emit('register-payment')"
              >
                Registrar Pago
              </VBtn>
            </div>
          </div>
        </template>
      </VDataTable>
    </VCard>
  </VCardText>
</template>

<style scoped>
.saas-empty-copy {
  max-inline-size: 460px;
}
</style>
