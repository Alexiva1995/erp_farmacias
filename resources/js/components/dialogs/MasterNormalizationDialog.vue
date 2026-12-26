<script setup>
import { ref, reactive, computed, watch, onUnmounted } from 'vue'
import { useRouter } from 'vue-router'
import axios from 'axios'

const props = defineProps({
  modelValue: {
    type: Boolean,
    required: true,
  },
})

const emit = defineEmits(['update:modelValue', 'notify'])
const router = useRouter()

const activeTab = ref('images')
const loading = ref(false)
const triggeringImages = ref(false)
const resettingCycle = ref(false)
const triggeringNames = ref(false)

const imageBatchLimit = ref(50)
const nameBatchLimit = ref(60)
const nameBatchMode = ref('ai')

const statusData = reactive({
  images: null,
  names: null,
})

let pollTimer = null

const dialogOpen = computed({
  get: () => props.modelValue,
  set: value => emit('update:modelValue', value),
})

const imageBatchOptions = [
  { title: '20 productos', value: 20 },
  { title: '50 productos', value: 50 },
  { title: '100 productos', value: 100 },
]

const nameBatchOptions = [
  { title: '30 productos', value: 30 },
  { title: '60 productos', value: 60 },
  { title: '100 productos', value: 100 },
]

const nameModeOptions = [
  { title: 'IA (Gemini 2.5 Flash)', value: 'ai' },
  { title: 'Solo Reglas Deterministas', value: 'deterministic' },
]

const isImageRunning = computed(() => statusData.images?.runtime_status === 'running')
const isNameRunning = computed(() => ['queued', 'running'].includes(statusData.names?.runtime_status))
const hasActiveJob = computed(() => isImageRunning.value || isNameRunning.value)

const imageStatusBadge = computed(() => {
  const st = statusData.images?.runtime_status
  if (st === 'running') return { label: 'Procesando lote...', color: 'info' }
  if (st === 'rate_limited') return { label: 'Pausado por límite (403/429)', color: 'warning' }
  if (st === 'cycle_completed') return { label: 'Ciclo completado', color: 'success' }
  return { label: 'En espera (Cron cada 10 min)', color: 'primary' }
})

const nameStatusBadge = computed(() => {
  const st = statusData.names?.runtime_status
  if (st === 'running' || st === 'queued') return { label: 'Procesando lote...', color: 'info' }
  if (st === 'failed') return { label: 'Último lote con error', color: 'error' }
  if (st === 'cycle_completed') return { label: 'Ciclo completado', color: 'success' }
  return { label: 'En espera (Cron cada 30 min)', color: 'primary' }
})

const formatDate = value => {
  if (!value) return '—'
  return new Date(value).toLocaleString('es-VE')
}

const stopPolling = () => {
  if (pollTimer !== null) {
    clearInterval(pollTimer)
    pollTimer = null
  }
}

const startPolling = () => {
  stopPolling()
  pollTimer = setInterval(() => {
    if (dialogOpen.value && hasActiveJob.value) {
      fetchStatus(true)
    } else {
      stopPolling()
    }
  }, 4000)
}

const fetchStatus = async (silent = false) => {
  if (!silent) loading.value = true
  try {
    const { data } = await axios.get('/api/master-catalog/normalization/status')
    statusData.images = data?.data?.images || null
    statusData.names = data?.data?.names || null

    if (dialogOpen.value && hasActiveJob.value && pollTimer === null) {
      startPolling()
    }
  } catch (error) {
    if (!silent) {
      emit('notify', {
        color: 'error',
        text: error?.response?.data?.message || 'Error al consultar el estado de normalización.',
      })
    }
  } finally {
    if (!silent) loading.value = false
  }
}

const runImageBatch = async () => {
  if (triggeringImages.value || isImageRunning.value) return
  triggeringImages.value = true
  try {
    const { data } = await axios.post('/api/master-catalog/normalization/images/sync-batch', {
      limit: imageBatchLimit.value,
      force: false,
    })
    emit('notify', { color: 'info', text: data?.message || 'Lote de imágenes encolado.' })
    await fetchStatus(true)
    startPolling()
  } catch (error) {
    emit('notify', {
      color: 'error',
      text: error?.response?.data?.message || 'No se pudo iniciar el lote de imágenes.',
    })
  } finally {
    triggeringImages.value = false
  }
}

const resetImageCycle = async () => {
  if (resettingCycle.value || isImageRunning.value) return
  resettingCycle.value = true
  try {
    const { data } = await axios.post('/api/master-catalog/normalization/images/reset-cycle')
    emit('notify', { color: 'success', text: data?.message || 'Ciclo de imágenes reiniciado.' })
    await fetchStatus(true)
  } catch (error) {
    emit('notify', {
      color: 'error',
      text: error?.response?.data?.message || 'Error al reiniciar el ciclo de imágenes.',
    })
  } finally {
    resettingCycle.value = false
  }
}

const runNameBatch = async () => {
  if (triggeringNames.value || isNameRunning.value) return
  triggeringNames.value = true
  try {
    const { data } = await axios.post('/api/master-catalog/normalization/names/standardize-batch', {
      limit: nameBatchLimit.value,
      batch_size: 30,
      mode: nameBatchMode.value,
    })
    emit('notify', { color: 'info', text: data?.message || 'Lote de normalización de nombres encolado.' })
    await fetchStatus(true)
    startPolling()
  } catch (error) {
    emit('notify', {
      color: 'error',
      text: error?.response?.data?.message || 'No se pudo iniciar la normalización de nombres.',
    })
  } finally {
    triggeringNames.value = false
  }
}

const goToChangeRequests = () => {
  dialogOpen.value = false
  router.push('/master/change-requests')
}

watch(dialogOpen, open => {
  if (open) {
    fetchStatus(false)
  } else {
    stopPolling()
  }
})

onUnmounted(() => {
  stopPolling()
})
</script>

<template>
  <v-dialog v-model="dialogOpen" max-width="880" scrollable>
    <v-card rounded="lg">
      <v-card-title class="d-flex align-center justify-space-between pa-4 border-b">
        <div class="d-flex align-center ga-2">
          <v-icon icon="tabler-adjustments-check" color="primary" />
          <span class="text-subtitle-1 font-weight-bold">
            Estado de Normalización — Catálogo Maestro
          </span>
        </div>
        <div class="d-flex align-center ga-2">
          <v-btn
            icon="tabler-refresh"
            variant="text"
            size="small"
            :loading="loading"
            @click="fetchStatus(false)"
          />
          <v-btn icon="tabler-x" variant="text" size="small" @click="dialogOpen = false" />
        </div>
      </v-card-title>

      <v-tabs v-model="activeTab" color="primary" class="border-b px-4">
        <v-tab value="images" prepend-icon="tabler-photo-check">
          Imágenes
        </v-tab>
        <v-tab value="names" prepend-icon="tabler-sparkles">
          Nombres por Lotes
          <v-chip
            v-if="(statusData.names?.change_requests?.pending || 0) > 0"
            size="x-small"
            color="warning"
            variant="flat"
            class="ms-2"
          >
            {{ statusData.names.change_requests.pending }}
          </v-chip>
        </v-tab>
      </v-tabs>

      <v-card-text class="pa-4">
        <v-skeleton-loader v-if="loading && !statusData.images" type="article" />

        <v-window v-else v-model="activeTab">
          <!-- TAB 1: IMÁGENES -->
          <v-window-item value="images">
            <div v-if="statusData.images">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-4">
                <v-chip :color="imageStatusBadge.color" variant="tonal" size="small" class="font-weight-bold">
                  {{ imageStatusBadge.label }}
                </v-chip>
                <span class="text-caption text-medium-emphasis">
                  Ciclos completados: <strong>{{ statusData.images.cycles_completed }}</strong>
                  <template v-if="statusData.images.last_cycle_completed_at">
                    | Último ciclo: {{ formatDate(statusData.images.last_cycle_completed_at) }}
                  </template>
                </span>
              </div>

              <v-row class="mb-4">
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="primary" class="pa-3 text-center">
                    <div class="text-h6 font-weight-bold">{{ statusData.images.total_products }}</div>
                    <div class="text-caption">Total Productos</div>
                  </v-card>
                </v-col>
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="success" class="pa-3 text-center">
                    <div class="text-h6 font-weight-bold">
                      {{ statusData.images.with_image }}
                      <span class="text-caption">({{ statusData.images.coverage_percent }}%)</span>
                    </div>
                    <div class="text-caption">Con Imagen</div>
                  </v-card>
                </v-col>
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="warning" class="pa-3 text-center">
                    <div class="text-h6 font-weight-bold">{{ statusData.images.pending_in_cycle }}</div>
                    <div class="text-caption">Pendientes en Ciclo</div>
                  </v-card>
                </v-col>
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="secondary" class="pa-3 text-center">
                    <div class="text-h6 font-weight-bold">{{ statusData.images.checked_not_found }}</div>
                    <div class="text-caption">Revisados Sin Foto</div>
                  </v-card>
                </v-col>
              </v-row>

              <div class="mb-4">
                <div class="d-flex justify-space-between text-caption mb-1">
                  <span>Progreso del ciclo actual (sin re-consultar no encontrados)</span>
                  <strong>{{ statusData.images.cycle_progress_percent }}%</strong>
                </div>
                <v-progress-linear
                  :model-value="statusData.images.cycle_progress_percent"
                  :color="statusData.images.cycle_completed ? 'success' : 'primary'"
                  height="10"
                  rounded
                />
                <div class="text-caption text-medium-emphasis mt-1">
                  Productos sin código de barras válido (excluidos del ciclo): {{ statusData.images.without_barcode }}
                </div>
              </div>

              <v-alert
                v-if="statusData.images.last_run_stats"
                type="info"
                variant="tonal"
                density="compact"
                class="mb-4"
              >
                <div class="text-caption">
                  <strong>Último lote ({{ formatDate(statusData.images.finished_at) }}):</strong>
                  Procesados: {{ statusData.images.last_run_stats.processed }} |
                  Descargadas: {{ statusData.images.last_run_stats.updated }} |
                  No encontradas: {{ statusData.images.last_run_stats.not_found }} |
                  Errores: {{ statusData.images.last_run_stats.errors }}
                </div>
              </v-alert>

              <v-row align="center" class="pt-2 border-t">
                <v-col cols="12" sm="4">
                  <v-select
                    v-model="imageBatchLimit"
                    :items="imageBatchOptions"
                    label="Tamaño de lote manual"
                    density="compact"
                    hide-details
                  />
                </v-col>
                <v-col cols="12" sm="8" class="d-flex justify-end flex-wrap ga-2">
                  <v-btn
                    color="secondary"
                    variant="outlined"
                    size="small"
                    prepend-icon="tabler-rotate"
                    :loading="resettingCycle"
                    :disabled="isImageRunning || resettingCycle"
                    @click="resetImageCycle"
                  >
                    Reiniciar Ciclo
                  </v-btn>
                  <v-btn
                    color="primary"
                    variant="flat"
                    size="small"
                    prepend-icon="tabler-player-play"
                    :loading="triggeringImages || isImageRunning"
                    :disabled="triggeringImages || isImageRunning || statusData.images.pending_in_cycle === 0"
                    @click="runImageBatch"
                  >
                    Ejecutar Lote Ahora
                  </v-btn>
                </v-col>
              </v-row>
            </div>
          </v-window-item>

          <!-- TAB 2: NOMBRES -->
          <v-window-item value="names">
            <div v-if="statusData.names">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-4">
                <v-chip :color="nameStatusBadge.color" variant="tonal" size="small" class="font-weight-bold">
                  {{ nameStatusBadge.label }}
                </v-chip>
                <span class="text-caption text-medium-emphasis">
                  Cron automático: cada 30 minutos (lotes de 60)
                </span>
              </div>

              <v-row class="mb-4">
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="primary" class="pa-3 text-center">
                    <div class="text-h6 font-weight-bold">{{ statusData.names.total_products }}</div>
                    <div class="text-caption">Total Maestro</div>
                  </v-card>
                </v-col>
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="success" class="pa-3 text-center">
                    <div class="text-h6 font-weight-bold">{{ statusData.names.locked_count }}</div>
                    <div class="text-caption">Curados / Protegidos</div>
                  </v-card>
                </v-col>
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="info" class="pa-3 text-center">
                    <div class="text-h6 font-weight-bold">{{ statusData.names.analyzed_count }}</div>
                    <div class="text-caption">Analizados</div>
                  </v-card>
                </v-col>
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="warning" class="pa-3 text-center">
                    <div class="text-h6 font-weight-bold">{{ statusData.names.pending_to_analyze }}</div>
                    <div class="text-caption">Pendientes por Analizar</div>
                  </v-card>
                </v-col>
              </v-row>

              <div class="mb-4">
                <div class="d-flex justify-space-between text-caption mb-1">
                  <span>Progreso de análisis de nombres</span>
                  <strong>{{ statusData.names.progress_percent }}%</strong>
                </div>
                <v-progress-linear
                  :model-value="statusData.names.progress_percent"
                  :color="statusData.names.cycle_completed ? 'success' : 'primary'"
                  height="10"
                  rounded
                />
              </div>

              <v-alert type="info" variant="tonal" density="compact" class="mb-4">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                  <div class="text-caption">
                    <strong>Solicitudes de Cambio generadas:</strong>
                    Pendientes: <strong>{{ statusData.names.change_requests?.pending ?? 0 }}</strong> |
                    Aprobadas: <strong>{{ statusData.names.change_requests?.approved ?? 0 }}</strong> |
                    Rechazadas: <strong>{{ statusData.names.change_requests?.rejected ?? 0 }}</strong>
                  </div>
                  <v-btn
                    color="primary"
                    variant="outlined"
                    size="x-small"
                    prepend-icon="tabler-external-link"
                    @click="goToChangeRequests"
                  >
                    Revisar y Aprobar
                  </v-btn>
                </div>
              </v-alert>

              <v-alert
                v-if="statusData.names.last_run_stats"
                type="success"
                variant="tonal"
                density="compact"
                class="mb-4"
              >
                <div class="text-caption">
                  <strong>Último lote ({{ formatDate(statusData.names.finished_at) }}):</strong>
                  Procesados: {{ statusData.names.last_run_stats.processed }} |
                  Solicitudes creadas: {{ statusData.names.last_run_stats.requests_created }}
                </div>
              </v-alert>

              <v-row align="center" class="pt-2 border-t">
                <v-col cols="12" sm="4">
                  <v-select
                    v-model="nameBatchLimit"
                    :items="nameBatchOptions"
                    label="Cantidad por lote"
                    density="compact"
                    hide-details
                  />
                </v-col>
                <v-col cols="12" sm="4">
                  <v-select
                    v-model="nameBatchMode"
                    :items="nameModeOptions"
                    label="Modo de normalización"
                    density="compact"
                    hide-details
                  />
                </v-col>
                <v-col cols="12" sm="4" class="d-flex justify-end">
                  <v-btn
                    color="primary"
                    variant="flat"
                    size="small"
                    prepend-icon="tabler-sparkles"
                    :loading="triggeringNames || isNameRunning"
                    :disabled="triggeringNames || isNameRunning || statusData.names.pending_to_analyze === 0"
                    @click="runNameBatch"
                  >
                    Procesar Lote
                  </v-btn>
                </v-col>
              </v-row>
            </div>
          </v-window-item>
        </v-window>
      </v-card-text>

      <v-card-actions class="pa-4 border-t justify-end">
        <v-btn variant="text" @click="dialogOpen = false">
          Cerrar
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>
