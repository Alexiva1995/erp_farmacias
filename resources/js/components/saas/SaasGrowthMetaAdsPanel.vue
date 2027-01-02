<script setup>
import { ref, reactive, computed, watch, onMounted } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'
import { formatUsd } from '@/composables/useSaasHelpers'
import SaasMetaIntegrationDialog from '@/components/saas/SaasMetaIntegrationDialog.vue'

const props = defineProps({
  from: {
    type: String,
    default: '',
  },
  to: {
    type: String,
    default: '',
  },
})

const isLoading = ref(false)
const isSyncing = ref(false)
const hasLoaded = ref(false)
const isConfigDialogOpen = ref(false)
const errorMessage = ref('')
const metaAdsEnabled = ref(false)
const lastSyncedAt = ref(null)
const lastSyncStatus = ref(null)
const lastSyncError = ref(null)
const sourceKey = ref('meta_ads')
const page = ref(1)
const perPage = ref(10)
const totalAds = ref(0)
const syncDays = ref(30)
const datePreset = ref('last_30_days')
const selectedCampaignId = ref(null)
const campaigns = ref([])
const activePeriodFrom = ref('')
const activePeriodTo = ref('')

const syncDaysOptions = [
  { title: 'Últimos 7 días', value: 7 },
  { title: 'Últimos 14 días', value: 14 },
  { title: 'Últimos 30 días', value: 30 },
  { title: 'Últimos 60 días', value: 60 },
  { title: 'Últimos 90 días', value: 90 },
]

const datePresetOptions = [
  { title: 'Filtro del dashboard', value: 'parent' },
  { title: 'Hoy', value: 'today' },
  { title: 'Últimos 7 días', value: 'last_7_days' },
  { title: 'Últimos 30 días', value: 'last_30_days' },
  { title: 'Este mes', value: 'this_month' },
  { title: 'Mes anterior', value: 'last_month' },
]

const campaignOptions = computed(() => [
  { title: 'Todas las campañas', value: null },
  ...campaigns.value.map(item => ({
    title: `${item.campaign_name} (${formatUsd(item.spend_usd)} · ${item.messaging_conversations_started} conv.)`,
    value: item.campaign_id,
  })),
])

const formatDateIso = (date) => {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')

  return `${year}-${month}-${day}`
}

const resolvedRange = computed(() => {
  const today = new Date()
  today.setHours(0, 0, 0, 0)

  if (datePreset.value === 'parent') {
    return {
      from: props.from || undefined,
      to: props.to || undefined,
    }
  }

  if (datePreset.value === 'today') {
    const iso = formatDateIso(today)
    return { from: iso, to: iso }
  }

  if (datePreset.value === 'last_7_days') {
    const start = new Date(today)
    start.setDate(start.getDate() - 6)
    return { from: formatDateIso(start), to: formatDateIso(today) }
  }

  if (datePreset.value === 'last_30_days') {
    const start = new Date(today)
    start.setDate(start.getDate() - 29)
    return { from: formatDateIso(start), to: formatDateIso(today) }
  }

  if (datePreset.value === 'this_month') {
    const start = new Date(today.getFullYear(), today.getMonth(), 1)
    const end = new Date(today.getFullYear(), today.getMonth() + 1, 0)
    return { from: formatDateIso(start), to: formatDateIso(end) }
  }

  if (datePreset.value === 'last_month') {
    const start = new Date(today.getFullYear(), today.getMonth() - 1, 1)
    const end = new Date(today.getFullYear(), today.getMonth(), 0)
    return { from: formatDateIso(start), to: formatDateIso(end) }
  }

  return { from: props.from || undefined, to: props.to || undefined }
})

const summary = reactive({
  spend_usd: 0,
  avg_daily_spend_usd: 0,
  impressions: 0,
  reach: 0,
  clicks: 0,
  video_plays: 0,
  messaging_conversations_started: 0,
  cpl_usd: 0,
  leads_meta_ads_count: 0,
  paid_pharmacies_count: 0,
  cac_usd: 0,
  active_days: 0,
  elapsed_days: 0,
  days_in_period: 0,
  avg_daily_conversations: 0,
})

const rollingForecast = reactive({
  elapsed_days: 0,
  days_in_period: 0,
  remaining_days: 0,
  projected_spend_usd: 0,
  projected_conversations: 0,
  projected_paid_pharmacies: 0,
  projected_cpl_usd: 0,
  projected_cac_usd: 0,
})

const scorecardWeekly = ref([])
const ads = ref([])
const mcpStatus = reactive({
  enabled: false,
  mode: 'read_only',
  has_server_url: false,
  has_stdio_command: false,
})

const adHeaders = [
  { title: 'Anuncio / Video', key: 'ad_name', sortable: false },
  { title: 'Campaña', key: 'campaign_name', sortable: false },
  { title: 'Gasto', key: 'spend_usd', align: 'end', sortable: false },
  { title: 'Reproducciones', key: 'video_plays', align: 'end', sortable: false },
  { title: 'Clics / CTR', key: 'clicks', align: 'end', sortable: false },
  { title: 'Conversaciones', key: 'messaging_conversations_started', align: 'end', sortable: false },
  { title: 'Costo / Conv. (CPL)', key: 'cost_per_conversation', align: 'end', sortable: false },
]

const scorecardHeaders = [
  { title: 'Semana', key: 'week', sortable: false },
  { title: 'Rango', key: 'range', sortable: false },
  { title: 'Gasto', key: 'spend_usd', align: 'end', sortable: false },
  { title: 'Conversaciones', key: 'messaging_conversations_started', align: 'end', sortable: false },
  { title: 'CPL', key: 'cpl_usd', align: 'end', sortable: false },
]

const bestAdId = computed(() => {
  const withConversations = ads.value.filter(ad => Number(ad.messaging_conversations_started || 0) > 0)
  if (!withConversations.length) return null

  const sorted = [...withConversations].sort((a, b) => Number(a.cost_per_conversation) - Number(b.cost_per_conversation))
  return sorted[0]?.ad_id || null
})

const totalPages = computed(() => Math.max(1, Math.ceil(totalAds.value / perPage.value)))

const formattedLastSyncedAt = computed(() => {
  if (!lastSyncedAt.value) return null
  const date = new Date(lastSyncedAt.value)
  if (Number.isNaN(date.getTime())) return lastSyncedAt.value

  return date.toLocaleString('es-VE', {
    dateStyle: 'short',
    timeStyle: 'short',
  })
})

const formatNumber = (value) => Number(value || 0).toLocaleString('es-VE')

const fetchGrowthMetrics = async () => {
  isLoading.value = true
  errorMessage.value = ''

  try {
    const { data } = await axios.get('/central/saas/growth/metrics', {
      params: {
        from: resolvedRange.value.from,
        to: resolvedRange.value.to,
        campaign_id: selectedCampaignId.value || undefined,
        page: page.value,
        per_page: perPage.value,
      },
    })

    const payload = data?.data || {}
    metaAdsEnabled.value = Boolean(payload.meta_ads_enabled)
    lastSyncedAt.value = payload.last_synced_at || null
    lastSyncStatus.value = payload.last_sync_status || null
    lastSyncError.value = payload.last_sync_error || null
    sourceKey.value = payload.source_key || 'meta_ads'
    activePeriodFrom.value = payload.period_from || ''
    activePeriodTo.value = payload.period_to || ''
    campaigns.value = Array.isArray(payload.campaigns) ? payload.campaigns : []

    if (selectedCampaignId.value && !campaigns.value.some(c => c.campaign_id === selectedCampaignId.value)) {
      selectedCampaignId.value = null
    }

    if (payload.summary) Object.assign(summary, payload.summary)
    if (payload.rolling_forecast) Object.assign(rollingForecast, payload.rolling_forecast)
    if (payload.mcp_status) Object.assign(mcpStatus, payload.mcp_status)

    scorecardWeekly.value = Array.isArray(payload.scorecard_weekly) ? payload.scorecard_weekly : []
    ads.value = Array.isArray(payload.ads) ? payload.ads : []
    totalAds.value = Number(data?.meta?.total || ads.value.length)
    hasLoaded.value = true
  } catch (error) {
    errorMessage.value = error?.response?.data?.message || 'No se pudieron cargar las métricas de Meta Ads.'
    toast.error(errorMessage.value)
  } finally {
    isLoading.value = false
  }
}

const syncMetaAdsNow = async () => {
  isSyncing.value = true
  try {
    const { data } = await axios.post('/central/saas/growth/sync-meta-ads', { days: syncDays.value })
    const status = data?.data?.status
    if (status === 'disabled') {
      toast.warning(data?.message || 'Meta Ads está deshabilitado en la configuración.')
    } else {
      toast.success(data?.message || 'Sincronización de Meta Ads completada.')
    }
    page.value = 1
    await fetchGrowthMetrics()
  } catch (error) {
    const msg = error?.response?.data?.message || 'Error al sincronizar con Meta Ads.'
    toast.error(msg)
  } finally {
    isSyncing.value = false
  }
}

const handlePageChange = (nextPage) => {
  page.value = nextPage
  fetchGrowthMetrics()
}

const handleDatePresetChange = () => {
  page.value = 1
  selectedCampaignId.value = null
  fetchGrowthMetrics()
}

const handleCampaignChange = () => {
  page.value = 1
  fetchGrowthMetrics()
}

watch(
  () => [props.from, props.to],
  () => {
    if (datePreset.value === 'parent') {
      page.value = 1
      fetchGrowthMetrics()
    }
  },
)

onMounted(() => {
  fetchGrowthMetrics()
})
</script>

<template>
  <VCard variant="outlined" class="rounded-lg bg-surface mt-5">
    <VCardTitle class="pa-4 d-flex flex-column flex-md-row align-start align-md-center justify-space-between ga-3">
      <div>
        <div class="d-flex align-center ga-2 flex-wrap">
          <VIcon icon="tabler-brand-meta" size="20" color="primary" />
          <h2 class="text-subtitle-1 font-weight-bold mb-0">
            Growth &amp; Meta Ads (Solo lectura)
          </h2>
          <VChip
            size="x-small"
            :color="metaAdsEnabled ? 'success' : 'secondary'"
            variant="tonal"
            class="font-weight-medium"
          >
            {{ metaAdsEnabled ? 'API Conectada' : 'API Deshabilitada' }}
          </VChip>
          <VChip
            v-if="mcpStatus.enabled"
            size="x-small"
            color="info"
            variant="tonal"
            class="font-weight-medium"
          >
            MCP Activo
          </VChip>
        </div>
        <p class="text-caption text-medium-emphasis mb-0 mt-1">
          CPL y CAC real cruzando gasto de Meta Ads contra farmacias pagadas con origen <code>{{ sourceKey }}</code>.
          <span v-if="activePeriodFrom && activePeriodTo" class="ms-2">
            · Rango: <strong>{{ activePeriodFrom }} → {{ activePeriodTo }}</strong>
          </span>
          <span v-if="formattedLastSyncedAt" class="ms-2">
            · Último sync: <strong>{{ formattedLastSyncedAt }}</strong>
          </span>
        </p>
      </div>

      <div class="d-flex align-center ga-2 flex-wrap">
        <VBtn
          variant="outlined"
          color="primary"
          size="small"
          prepend-icon="tabler-settings"
          class="text-none"
          @click="isConfigDialogOpen = true"
        >
          Configurar Meta Ads &amp; MCP
        </VBtn>
        <VBtn
          variant="outlined"
          color="secondary"
          size="small"
          prepend-icon="tabler-refresh"
          class="text-none"
          :loading="isLoading"
          @click="fetchGrowthMetrics"
        >
          Recargar
        </VBtn>
        <VSelect
          v-model="syncDays"
          :items="syncDaysOptions"
          item-title="title"
          item-value="value"
          density="compact"
          variant="outlined"
          hide-details
          style="min-width: 145px;"
        />
        <VBtn
          color="primary"
          variant="flat"
          size="small"
          prepend-icon="tabler-cloud-download"
          class="text-none"
          :loading="isSyncing"
          :disabled="isSyncing"
          @click="syncMetaAdsNow"
        >
          Sincronizar Meta Ads
        </VBtn>
      </div>
    </VCardTitle>

    <VDivider />

    <VCardText class="pa-4">
      <!-- Controles de período y campaña -->
      <VRow dense class="mb-4">
        <VCol cols="12" sm="4" md="3">
          <VSelect
            v-model="datePreset"
            :items="datePresetOptions"
            item-title="title"
            item-value="value"
            label="Período a visualizar"
            density="compact"
            variant="outlined"
            hide-details
            @update:model-value="handleDatePresetChange"
          />
        </VCol>
        <VCol cols="12" sm="8" md="5">
          <VSelect
            v-model="selectedCampaignId"
            :items="campaignOptions"
            item-title="title"
            item-value="value"
            label="Filtrar por campaña"
            density="compact"
            variant="outlined"
            hide-details
            clearable
            @update:model-value="handleCampaignChange"
          />
        </VCol>
      </VRow>
      <VAlert
        v-if="errorMessage"
        type="error"
        variant="tonal"
        density="compact"
        class="mb-4"
        closable
        @click:close="errorMessage = ''"
      >
        {{ errorMessage }}
      </VAlert>

      <VAlert
        v-if="lastSyncStatus === 'error' && lastSyncError"
        type="warning"
        variant="tonal"
        density="compact"
        class="mb-4"
      >
        Última sincronización con error: {{ lastSyncError }}
      </VAlert>

      <!-- Estado de carga inicial -->
      <VRow v-if="isLoading && !hasLoaded" class="mb-4">
        <VCol v-for="n in 4" :key="n" cols="12" sm="6" lg="3">
          <VSkeletonLoader type="article" class="rounded-lg border" />
        </VCol>
      </VRow>

      <!-- KPIs de Meta Ads -->
      <VRow v-else class="mb-4">
        <VCol cols="12" sm="6" lg="3">
          <VCard variant="outlined" class="pa-3 rounded-lg h-100">
            <div class="d-flex align-center justify-space-between mb-1">
              <span class="text-caption text-medium-emphasis">Gasto acumulado</span>
              <VIcon icon="tabler-coin" size="16" color="primary" />
            </div>
            <div class="text-h5 font-weight-bold text-high-emphasis">
              {{ formatUsd(summary.spend_usd) }}
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              Promedio diario: <strong>{{ formatUsd(summary.avg_daily_spend_usd) }}</strong>
            </div>
          </VCard>
        </VCol>

        <VCol cols="12" sm="6" lg="3">
          <VCard variant="outlined" class="pa-3 rounded-lg h-100">
            <div class="d-flex align-center justify-space-between mb-1">
              <span class="text-caption text-medium-emphasis">CPL real (costo / conv.)</span>
              <VIcon icon="tabler-message-circle-dollar" size="16" color="info" />
            </div>
            <div class="text-h5 font-weight-bold text-high-emphasis">
              {{ formatUsd(summary.cpl_usd) }}
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              Conversaciones: <strong>{{ formatNumber(summary.messaging_conversations_started) }}</strong>
            </div>
          </VCard>
        </VCol>

        <VCol cols="12" sm="6" lg="3">
          <VCard variant="outlined" class="pa-3 rounded-lg h-100">
            <div class="d-flex align-center justify-space-between mb-1">
              <span class="text-caption text-medium-emphasis">CAC real (Meta Ads)</span>
              <VIcon icon="tabler-target-arrow" size="16" color="success" />
            </div>
            <div class="text-h5 font-weight-bold text-high-emphasis">
              {{ formatUsd(summary.cac_usd) }}
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              Farmacias pagadas: <strong>{{ formatNumber(summary.paid_pharmacies_count) }}</strong>
              · Leads: <strong>{{ formatNumber(summary.leads_meta_ads_count) }}</strong>
            </div>
          </VCard>
        </VCol>

        <VCol cols="12" sm="6" lg="3">
          <VCard variant="outlined" class="pa-3 rounded-lg h-100">
            <div class="d-flex align-center justify-space-between mb-1">
              <span class="text-caption text-medium-emphasis">Rolling Forecast (cierre)</span>
              <VIcon icon="tabler-chart-line" size="16" color="warning" />
            </div>
            <div class="text-h5 font-weight-bold text-high-emphasis">
              {{ formatUsd(rollingForecast.projected_spend_usd) }}
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              Proy. conv.: <strong>{{ formatNumber(rollingForecast.projected_conversations) }}</strong>
              · Pagadas: <strong>{{ formatNumber(rollingForecast.projected_paid_pharmacies) }}</strong>
            </div>
          </VCard>
        </VCol>
      </VRow>

      <!-- Scorecard Semanal -->
      <VRow class="mb-4">
        <VCol cols="12">
          <VCard variant="outlined" class="rounded-lg">
            <VCardTitle class="pa-3 text-body-1 font-weight-bold d-flex align-center justify-space-between">
              <span>Scorecard Semanal</span>
              <span class="text-caption text-medium-emphasis">
                Días transcurridos: {{ rollingForecast.elapsed_days }} / {{ rollingForecast.days_in_period }}
                (restan {{ rollingForecast.remaining_days }})
              </span>
            </VCardTitle>
            <VDivider />
            <VDataTable
              :headers="scorecardHeaders"
              :items="scorecardWeekly"
              :loading="isLoading"
              density="compact"
              :items-per-page="8"
              hide-default-footer
            >
              <template #item.range="{ item }">
                <span class="text-caption text-medium-emphasis">{{ item.week_start }} → {{ item.week_end }}</span>
              </template>
              <template #item.spend_usd="{ item }">
                <span class="font-weight-medium">{{ formatUsd(item.spend_usd) }}</span>
              </template>
              <template #item.messaging_conversations_started="{ item }">
                <span>{{ formatNumber(item.messaging_conversations_started) }}</span>
              </template>
              <template #item.cpl_usd="{ item }">
                <VChip
                  size="x-small"
                  variant="tonal"
                  :color="item.messaging_conversations_started > 0 ? 'primary' : 'secondary'"
                >
                  {{ formatUsd(item.cpl_usd) }}
                </VChip>
              </template>
              <template #no-data>
                <div class="pa-4 text-center text-caption text-medium-emphasis">
                  Sin datos semanales registrados en el período seleccionado.
                </div>
              </template>
            </VDataTable>
          </VCard>
        </VCol>
      </VRow>

      <!-- Tabla de rendimiento por Anuncio / Video -->
      <VCard variant="outlined" class="rounded-lg">
        <VCardTitle class="pa-3 text-body-1 font-weight-bold d-flex flex-wrap align-center justify-space-between ga-2">
          <span>Rendimiento por Anuncio / Video</span>
          <span class="text-caption text-medium-emphasis">
            Ordenado por mayor volumen de conversaciones y menor costo por conversación
          </span>
        </VCardTitle>
        <VDivider />
        <VDataTable
          :headers="adHeaders"
          :items="ads"
          :loading="isLoading"
          density="comfortable"
          hover
          :items-per-page="perPage"
          hide-default-footer
        >
          <template #item.ad_name="{ item }">
            <div class="d-flex align-center ga-2 py-1">
              <div class="d-flex flex-column">
                <span class="font-weight-bold text-high-emphasis">{{ item.ad_name }}</span>
                <span class="text-caption text-medium-emphasis">ID: {{ item.ad_id }}</span>
              </div>
              <VChip
                v-if="bestAdId && item.ad_id === bestAdId"
                size="x-small"
                color="success"
                variant="tonal"
                prepend-icon="tabler-trophy"
              >
                Mejor CPL
              </VChip>
            </div>
          </template>

          <template #item.campaign_name="{ item }">
            <div class="d-flex flex-column py-1">
              <span>{{ item.campaign_name || 'Sin campaña' }}</span>
              <span v-if="item.adset_name" class="text-caption text-medium-emphasis">{{ item.adset_name }}</span>
            </div>
          </template>

          <template #item.spend_usd="{ item }">
            <span class="font-weight-medium">{{ formatUsd(item.spend_usd) }}</span>
          </template>

          <template #item.video_plays="{ item }">
            <span>{{ formatNumber(item.video_plays) }}</span>
          </template>

          <template #item.clicks="{ item }">
            <div class="d-flex flex-column align-end">
              <span>{{ formatNumber(item.clicks) }}</span>
              <span class="text-caption text-medium-emphasis">{{ Number(item.ctr_percent || 0).toFixed(2) }}%</span>
            </div>
          </template>

          <template #item.messaging_conversations_started="{ item }">
            <span class="font-weight-bold">{{ formatNumber(item.messaging_conversations_started) }}</span>
          </template>

          <template #item.cost_per_conversation="{ item }">
            <VChip
              size="small"
              variant="tonal"
              :color="item.ad_id === bestAdId ? 'success' : (item.messaging_conversations_started > 0 ? 'primary' : 'secondary')"
              class="font-weight-bold"
            >
              {{ formatUsd(item.cost_per_conversation) }}
            </VChip>
          </template>

          <template #no-data>
            <div class="pa-8 text-center d-flex flex-column align-center">
              <VAvatar color="primary" variant="tonal" size="44" class="mb-3">
                <VIcon icon="tabler-ad-off" size="24" />
              </VAvatar>
              <div class="text-subtitle-2 font-weight-bold mb-1">
                Sin métricas de anuncios en este período
              </div>
              <p class="text-caption text-medium-emphasis mb-3">
                Configura las credenciales de solo lectura en <strong>Configurar Meta Ads &amp; MCP</strong> y pulsa sincronizar para poblar el ranking por video.
              </p>
              <div class="d-flex align-center ga-2 flex-wrap justify-center">
                <VBtn
                  variant="outlined"
                  color="secondary"
                  size="small"
                  prepend-icon="tabler-settings"
                  class="text-none"
                  @click="isConfigDialogOpen = true"
                >
                  Configurar Meta Ads &amp; MCP
                </VBtn>
                <VBtn
                  color="primary"
                  variant="outlined"
                  size="small"
                  prepend-icon="tabler-cloud-download"
                  class="text-none"
                  :loading="isSyncing"
                  @click="syncMetaAdsNow"
                >
                  Sincronizar Meta Ads ahora
                </VBtn>
              </div>
            </div>
          </template>
        </VDataTable>

        <div v-if="totalPages > 1" class="d-flex justify-end pa-3 border-t">
          <VPagination
            :model-value="page"
            :length="totalPages"
            density="compact"
            total-visible="5"
            @update:model-value="handlePageChange"
          />
        </div>
      </VCard>
    </VCardText>

    <SaasMetaIntegrationDialog
      v-model="isConfigDialogOpen"
      @saved="fetchGrowthMetrics"
    />
  </VCard>
</template>
