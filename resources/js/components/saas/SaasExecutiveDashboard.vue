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

const emit = defineEmits(['navigate-tab'])

const brandingStore = useBrandingStore()
const { isSaasAdmin } = useProductFormatting()

const totalClients = computed(() => Number(props.subscriptionMetrics?.total_subscriptions || 0))

const computePercentage = (count) => {
  const total = totalClients.value
  if (total <= 0) return 0
  return Math.round((Number(count || 0) / total) * 100)
}

// Semáforo humano de salud de suscripciones (paleta corporativa sobria sin morado ni cian chillón)
const portfolioHealthRows = computed(() => [
  {
    key: 'active',
    label: 'Al día',
    description: 'Operación activa y pagos vigentes',
    count: Number(props.subscriptionMetrics?.active_count || 0),
    percent: computePercentage(props.subscriptionMetrics?.active_count),
    color: 'success',
    barClass: '',
    chipClass: '',
    icon: 'tabler-circle-check',
  },
  {
    key: 'trial',
    label: 'En prueba',
    description: 'Evaluación comercial activa',
    count: Number(props.subscriptionMetrics?.trial_count || 0),
    percent: computePercentage(props.subscriptionMetrics?.trial_count),
    color: 'grey-700',
    barClass: 'saas-bar-navy',
    chipClass: 'saas-chip-navy',
    icon: 'tabler-clock-play',
  },
  {
    key: 'grace',
    label: 'En gracia',
    description: 'Corte cumplido dentro de días de tolerancia',
    count: Number(props.subscriptionMetrics?.grace_count || 0),
    percent: computePercentage(props.subscriptionMetrics?.grace_count),
    color: 'warning',
    barClass: '',
    chipClass: '',
    icon: 'tabler-clock-exclamation',
  },
  {
    key: 'past_due',
    label: 'Vencida',
    description: 'Fuera de ventana de gracia, gestión prioritaria',
    count: Number(props.subscriptionMetrics?.past_due_count || 0),
    percent: computePercentage(props.subscriptionMetrics?.past_due_count),
    color: 'error',
    barClass: '',
    chipClass: '',
    icon: 'tabler-alert-circle',
  },
  {
    key: 'suspended',
    label: 'Suspendida',
    description: 'Acceso restringido por mora acumulada',
    count: Number(props.subscriptionMetrics?.suspended_count || 0),
    percent: computePercentage(props.subscriptionMetrics?.suspended_count),
    color: 'grey-600',
    barClass: 'saas-bar-slate',
    chipClass: 'saas-chip-slate',
    icon: 'tabler-ban',
  },
])

const atRiskSubscriptionsCount = computed(() =>
  Number(props.subscriptionMetrics?.grace_count || 0)
  + Number(props.subscriptionMetrics?.past_due_count || 0)
  + Number(props.subscriptionMetrics?.suspended_count || 0),
)

const verticalMetaMap = {
  pharmacy: { label: 'Farmacia', icon: 'tabler-pill', color: 'primary', barClass: '' },
  restaurant: { label: 'Restaurante', icon: 'tabler-tools-kitchen-2', color: 'success', barClass: '' },
  minimarket: { label: 'Minimarket', icon: 'tabler-building-store', color: 'grey-700', barClass: 'saas-bar-navy' },
  sports_rental: { label: 'Alquiler deportivo', icon: 'tabler-ball-football', color: 'warning', barClass: '' },
  saas_admin: { label: 'Consola SaaS', icon: 'tabler-cloud-lock', color: 'grey-600', barClass: 'saas-bar-slate' },
}

const verticalDistribution = computed(() => {
  const entries = Object.entries(props.subscriptionMetrics?.by_vertical || {})
  return entries
    .map(([key, count]) => {
      const meta = verticalMetaMap[key] || { label: key, icon: 'tabler-building', color: 'grey-700', barClass: 'saas-bar-navy' }
      const numCount = Number(count || 0)
      return {
        key,
        label: meta.label,
        icon: meta.icon,
        color: meta.color,
        barClass: meta.barClass || '',
        count: numCount,
        percent: computePercentage(numCount),
      }
    })
    .filter(item => item.count > 0)
    .sort((a, b) => b.count - a.count)
})

const planMetaMap = {
  basic: { label: 'Esencial', color: 'grey-700', barClass: 'saas-bar-navy', icon: 'tabler-sparkles' },
  esencial: { label: 'Esencial', color: 'grey-700', barClass: 'saas-bar-navy', icon: 'tabler-sparkles' },
  pro: { label: 'Pro', color: 'primary', barClass: '', icon: 'tabler-rocket' },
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
        color: 'success',
        barClass: '',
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
      barClass: planMetaMap.basic.barClass,
      icon: planMetaMap.basic.icon,
      count: normalizedCounts.basic,
      percent: computePercentage(normalizedCounts.basic),
    },
    {
      key: 'pro',
      label: planMetaMap.pro.label,
      color: planMetaMap.pro.color,
      barClass: planMetaMap.pro.barClass,
      icon: planMetaMap.pro.icon,
      count: normalizedCounts.pro,
      percent: computePercentage(normalizedCounts.pro),
    },
  ]

  return [...base, ...extraPlans]
})

const commissionHeaders = [
  { title: 'Vendedor', key: 'seller_name', sortable: true },
  { title: 'Esquema comercial', key: 'commission_type', sortable: false },
  { title: 'Cobrado en el periodo', key: 'collected_usd', align: 'end', sortable: true },
  { title: 'Por aprobar', key: 'pending_usd', align: 'end', sortable: true },
  { title: 'Comisión devengada', key: 'earned_commission_usd', align: 'end', sortable: true },
  { title: 'Comisión estimada', key: 'estimated_commission_usd', align: 'end', sortable: true },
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

const formatClientsCount = (count) => {
  const num = Number(count || 0)
  return `${num} ${num === 1 ? 'cliente' : 'clientes'}`
}

const getCommissionTypeMeta = (type, value) => {
  if (type === 'fixed') {
    return {
      label: `Fija por periodo (${formatUsd(value)})`,
      color: 'default',
      chipClass: 'saas-chip-navy',
      icon: 'tabler-coin',
    }
  }
  if (type === 'tiered_portfolio') {
    return {
      label: `Alianza escalonada (${Number(value || 0).toFixed(0)}%)`,
      color: 'success',
      chipClass: '',
      icon: 'tabler-trending-up',
    }
  }
  return {
    label: `${Number(value || 0).toFixed(1)}% sobre cobros`,
    color: 'default',
    chipClass: 'saas-chip-neutral',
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
      <!-- Salud de cartera con semáforo real -->
      <VCol cols="12" lg="7">
        <VCard variant="outlined" elevation="0" class="pa-5 rounded-lg h-100 bg-surface d-flex flex-column justify-space-between">
          <div>
            <div class="d-flex flex-wrap align-center justify-space-between ga-2 mb-4">
              <div>
                <h3 class="text-subtitle-1 font-weight-semibold text-high-emphasis mb-0">
                  Salud y vigencia de cartera
                </h3>
                <p class="text-caption text-medium-emphasis mb-0">
                  Estado operativo de las suscripciones activas de clientes (excluye la instancia principal).
                </p>
              </div>

              <VChip
                size="small"
                :color="atRiskSubscriptionsCount > 0 ? 'warning' : 'success'"
                variant="tonal"
                :prepend-icon="atRiskSubscriptionsCount > 0 ? 'tabler-alert-triangle' : 'tabler-shield-check'"
                class="font-weight-medium"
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
                    <VAvatar
                      :color="row.chipClass ? undefined : row.color"
                      :class="row.chipClass"
                      variant="tonal"
                      size="28"
                      rounded
                    >
                      <VIcon :icon="row.icon" size="16" />
                    </VAvatar>
                    <div>
                      <span class="text-body-2 font-weight-semibold text-high-emphasis">
                        {{ row.label }}
                      </span>
                      <span class="text-caption text-medium-emphasis d-none d-sm-inline ms-2">
                        · {{ row.description }}
                      </span>
                    </div>
                  </div>

                  <div class="d-flex align-center ga-2">
                    <span class="text-body-2 font-weight-bold text-high-emphasis saas-tabular">
                      {{ row.count }}
                    </span>
                    <VChip
                      size="x-small"
                      :color="row.chipClass ? undefined : row.color"
                      :class="['font-weight-semibold saas-tabular', row.chipClass]"
                      variant="tonal"
                    >
                      {{ row.percent }}%
                    </VChip>
                  </div>
                </div>

                <VProgressLinear
                  :model-value="row.percent"
                  :color="row.barClass ? undefined : row.color"
                  :class="row.barClass"
                  height="6"
                  rounded
                />
              </div>
            </div>
          </div>

          <div class="d-flex flex-wrap align-center justify-space-between ga-3 pt-4 mt-4 border-t text-caption text-medium-emphasis saas-tabular">
            <div class="d-flex flex-wrap ga-4">
              <span>Facturas abiertas: <strong class="text-high-emphasis">{{ portfolioMetrics.open_invoices_count || 0 }}</strong></span>
              <span>Facturas vencidas: <strong :class="(portfolioMetrics.overdue_count || 0) > 0 ? 'text-error' : 'text-high-emphasis'">{{ portfolioMetrics.overdue_count || 0 }}</strong></span>
              <span>Por vencer (7 días): <strong :class="(subscriptionMetrics.expiring_soon_count || 0) > 0 ? 'text-warning' : 'text-high-emphasis'">{{ subscriptionMetrics.expiring_soon_count || 0 }}</strong></span>
            </div>
            <span>Total clientes: <strong class="text-high-emphasis">{{ totalClients }}</strong></span>
          </div>
        </VCard>
      </VCol>

      <!-- Distribución por plan y vertical con barras de progreso -->
      <VCol cols="12" lg="5">
        <VCard variant="outlined" elevation="0" class="pa-5 rounded-lg h-100 bg-surface d-flex flex-column justify-space-between">
          <div>
            <h3 class="text-subtitle-1 font-weight-semibold text-high-emphasis mb-1">
              Distribución por plan y vertical
            </h3>
            <p class="text-caption text-medium-emphasis mb-4">
              Participación de planes comerciales activos y verticales operativas.
            </p>

            <!-- Planes comerciales -->
            <div class="mb-4">
              <div class="d-flex align-center justify-space-between mb-2">
                <span class="text-body-2 font-weight-semibold text-high-emphasis">
                  Planes comerciales
                </span>
                <span class="text-caption text-medium-emphasis">
                  Esencial · Pro
                </span>
              </div>

              <div class="d-flex flex-column ga-3">
                <div v-for="plan in planDistribution" :key="plan.key">
                  <div class="d-flex align-center justify-space-between mb-1">
                    <div class="d-flex align-center ga-2">
                      <VIcon
                        :icon="plan.icon"
                        :color="plan.barClass ? undefined : plan.color"
                        :class="plan.barClass ? 'saas-icon-navy' : ''"
                        size="16"
                      />
                      <span class="text-body-2 font-weight-medium text-high-emphasis">{{ plan.label }}</span>
                    </div>
                    <span class="text-caption font-weight-semibold text-high-emphasis saas-tabular">
                      {{ formatClientsCount(plan.count) }} · {{ plan.percent }}%
                    </span>
                  </div>
                  <VProgressLinear
                    :model-value="plan.percent"
                    :color="plan.barClass ? undefined : plan.color"
                    :class="plan.barClass"
                    height="8"
                    rounded
                  />
                </div>
              </div>
            </div>

            <VDivider class="my-4" />

            <!-- Verticales de negocio -->
            <div>
              <div class="text-body-2 font-weight-semibold text-high-emphasis mb-2">
                Verticales activas
              </div>

              <div v-if="verticalDistribution.length" class="d-flex flex-column ga-3">
                <div v-for="vert in verticalDistribution" :key="vert.key">
                  <div class="d-flex align-center justify-space-between mb-1">
                    <div class="d-flex align-center ga-2">
                      <VIcon
                        :icon="vert.icon"
                        :color="vert.barClass ? undefined : vert.color"
                        :class="vert.barClass === 'saas-bar-navy' ? 'saas-icon-navy' : (vert.barClass === 'saas-bar-slate' ? 'text-medium-emphasis' : '')"
                        size="16"
                      />
                      <span class="text-body-2 font-weight-medium text-high-emphasis">{{ vert.label }}</span>
                    </div>
                    <span class="text-caption font-weight-semibold text-high-emphasis saas-tabular">
                      {{ vert.count }} · {{ vert.percent }}%
                    </span>
                  </div>
                  <VProgressLinear
                    :model-value="vert.percent"
                    :color="vert.barClass ? undefined : vert.color"
                    :class="vert.barClass"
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
              rounded="pill"
              class="text-none"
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
    <VCard variant="outlined" elevation="0" class="rounded-lg bg-surface">
      <VCardTitle class="pa-4 d-flex flex-wrap align-center justify-space-between ga-2">
        <div>
          <div class="text-subtitle-1 font-weight-semibold text-high-emphasis">
            Comisiones por vendedor
          </div>
          <div class="text-caption text-medium-emphasis saas-tabular">
            Periodo evaluado: <strong>{{ periodRangeLabel }}</strong> · Liquidación según esquema asignado a cada ejecutivo comercial.
          </div>
        </div>
        <div class="d-flex flex-wrap ga-2">
          <VChip color="success" variant="tonal" size="small" class="font-weight-semibold saas-tabular">
            Devengado: {{ formatUsd(portfolioMetrics.earned_commissions_usd) }}
          </VChip>
          <VChip variant="flat" size="small" class="font-weight-medium saas-chip-neutral saas-tabular">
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
            <span class="font-weight-semibold text-high-emphasis">{{ item.seller_name }}</span>
            <span class="text-caption text-medium-emphasis font-monospace">{{ item.seller_code }}</span>
          </div>
        </template>

        <template #item.commission_type="{ item }">
          <VChip
            size="small"
            variant="tonal"
            :color="getCommissionTypeMeta(item.commission_type, item.commission_value).chipClass ? undefined : getCommissionTypeMeta(item.commission_type, item.commission_value).color"
            :class="['font-weight-medium', getCommissionTypeMeta(item.commission_type, item.commission_value).chipClass]"
            :prepend-icon="getCommissionTypeMeta(item.commission_type, item.commission_value).icon"
          >
            {{ getCommissionTypeMeta(item.commission_type, item.commission_value).label }}
          </VChip>
        </template>

        <template #item.collected_usd="{ item }">
          <span class="font-weight-semibold text-success saas-tabular">{{ formatUsd(item.collected_usd) }}</span>
        </template>

        <template #item.pending_usd="{ item }">
          <span class="text-medium-emphasis saas-tabular">{{ formatUsd(item.pending_usd) }}</span>
        </template>

        <template #item.earned_commission_usd="{ item }">
          <span class="font-weight-semibold text-high-emphasis saas-tabular">{{ formatUsd(item.earned_commission_usd) }}</span>
        </template>

        <template #item.estimated_commission_usd="{ item }">
          <span class="text-medium-emphasis font-weight-medium saas-tabular">{{ formatUsd(item.estimated_commission_usd) }}</span>
        </template>

        <template #no-data>
          <div class="pa-8 text-center d-flex flex-column align-center">
            <VAvatar variant="tonal" size="48" class="mb-3 saas-avatar-neutral">
              <VIcon icon="tabler-award" size="26" class="text-medium-emphasis" />
            </VAvatar>
            <div class="text-subtitle-2 font-weight-semibold text-high-emphasis mb-1">
              Sin comisiones generadas en este periodo
            </div>
            <p class="text-caption text-medium-emphasis mb-4 saas-empty-copy">
              No se registran cobros asociados a vendedores entre las fechas seleccionadas. Asigna clientes a tu equipo comercial o registra un pago para calcular sus comisiones.
            </p>
            <div class="d-flex flex-wrap justify-center ga-2">
              <VBtn
                variant="outlined"
                color="default"
                size="small"
                rounded="pill"
                class="text-none saas-neutral-btn"
                prepend-icon="tabler-users"
                @click="emit('navigate-tab', 'sellers')"
              >
                Gestionar vendedores
              </VBtn>
              <VBtn
                color="primary"
                variant="tonal"
                size="small"
                rounded="pill"
                class="text-none"
                prepend-icon="tabler-receipt-2"
                @click="emit('navigate-tab', 'invoices', 'payments')"
              >
                Gestionar pagos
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

.saas-tabular {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.saas-neutral-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
  color: rgb(var(--v-theme-on-surface));
}

.saas-chip-neutral {
  background-color: rgba(var(--v-theme-on-surface), 0.08);
  color: rgba(var(--v-theme-on-surface), 0.85);
}

.saas-avatar-neutral {
  background-color: rgba(var(--v-theme-on-surface), 0.06);
}

/* Azul noche / pizarra corporativo compatible con modo claro y oscuro */
.saas-chip-navy {
  background-color: rgba(30, 58, 138, 0.1);
  color: rgb(30, 58, 138);
}

.saas-icon-navy {
  color: rgb(30, 58, 138);
}

:deep(.saas-bar-navy .v-progress-linear__determinate) {
  background-color: rgb(30, 58, 138);
}

.saas-chip-slate {
  background-color: rgba(var(--v-theme-on-surface), 0.1);
  color: rgba(var(--v-theme-on-surface), 0.72);
}

:deep(.saas-bar-slate .v-progress-linear__determinate) {
  background-color: rgba(var(--v-theme-on-surface), 0.55);
}

.v-theme--dark .saas-chip-navy {
  background-color: rgba(147, 197, 253, 0.16);
  color: rgb(147, 197, 253);
}

.v-theme--dark .saas-icon-navy {
  color: rgb(147, 197, 253);
}

.v-theme--dark :deep(.saas-bar-navy .v-progress-linear__determinate) {
  background-color: rgb(147, 197, 253);
}
</style>
