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
const stoppingNames = ref(false)
const syncAutoRunning = ref(false)

const imageBatchLimit = ref(50)
const nameBatchLimit = ref(60)
const nameBatchMode = ref('ai')
const nameBatchContinuous = ref(true)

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
const isNameRunning = computed(() => syncAutoRunning.value || ['queued', 'running'].includes(statusData.names?.runtime_status))
const canStopOrUnlockNames = computed(() =>
  isNameRunning.value
  || statusData.names?.runtime_status === 'failed'
  || Boolean(statusData.names?.is_stale)
)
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
    const isSyncQueue = statusData.names?.queue_connection === 'sync'

    if (isSyncQueue && nameBatchContinuous.value) {
      // En entorno con cola sync, encadenar lotes consecutivos desde el cliente mientras el diálogo esté abierto
      syncAutoRunning.value = true
      triggeringNames.value = false
      let loops = 0
      while (syncAutoRunning.value && dialogOpen.value && loops < 100) {
        loops++
        await axios.post('/api/master-catalog/normalization/names/standardize-batch', {
          limit: nameBatchLimit.value,
          batch_size: 20,
          mode: nameBatchMode.value,
          continuous: false,
        })
        await fetchStatus(true)
        if (
          !syncAutoRunning.value
          || !dialogOpen.value
          || (statusData.names?.pending_to_analyze || 0) === 0
          || statusData.names?.runtime_status === 'failed'
        ) {
          break
        }
      }
      syncAutoRunning.value = false
      emit('notify', {
        color: statusData.names?.runtime_status === 'failed' ? 'warning' : 'success',
        text: statusData.names?.runtime_status === 'failed'
          ? (statusData.names?.last_error || 'La corrida continua se detuvo por un error.')
          : 'Corrida de normalización de nombres finalizada.',
      })
      return
    }

    const { data } = await axios.post('/api/master-catalog/normalization/names/standardize-batch', {
      limit: nameBatchLimit.value,
      batch_size: 20,
      mode: nameBatchMode.value,
      continuous: nameBatchContinuous.value,
    })
    emit('notify', { color: 'info', text: data?.message || 'Lote de normalización de nombres encolado.' })
    await fetchStatus(true)
    startPolling()
  } catch (error) {
    syncAutoRunning.value = false
    emit('notify', {
      color: 'error',
      text: error?.response?.data?.message || 'No se pudo iniciar la normalización de nombres.',
    })
  } finally {
    triggeringNames.value = false
  }
}

const stopNameBatch = async () => {
  if (stoppingNames.value) return
  stoppingNames.value = true
  syncAutoRunning.value = false
  try {
    const { data } = await axios.post('/api/master-catalog/normalization/names/stop')
    emit('notify', { color: 'warning', text: data?.message || 'Normalización detenida.' })
    await fetchStatus(true)
  } catch (error) {
    emit('notify', {
      color: 'error',
      text: error?.response?.data?.message || 'No se pudo detener la normalización.',
    })
  } finally {
    stoppingNames.value = false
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
    syncAutoRunning.value = false
    stopPolling()
  }
})

onUnmounted(() => {
  syncAutoRunning.value = false
  stopPolling()
})
</script>

<template>
  <v-dialog v-model="dialogOpen" max-width="920" scrollable>
    <v-card class="rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column">
      <!-- Cabecera estándar del sistema -->
      <v-card-title class="pa-0 flex-shrink-0">
        <div class="header-gradient px-5 py-3 d-flex align-center shadow-sm">
          <v-avatar
            color="white"
            variant="flat"
            size="40"
            class="me-3 elevation-1 rounded-lg"
          >
            <v-icon icon="tabler-adjustments-check" size="22" />
          </v-avatar>
          <div class="d-flex flex-column">
            <h2 class="text-h6 font-weight-black text-white mb-0 text-uppercase">
              Estado de Normalización
            </h2>
            <span class="text-white opacity-75 text-caption font-weight-bold text-uppercase">
              Catálogo Maestro Global (tovaerp_master)
            </span>
          </div>
          <v-spacer />
          <div class="d-flex align-center ga-2">
            <v-btn
              icon="tabler-refresh"
              variant="tonal"
              color="white"
              size="small"
              class="rounded-lg"
              :loading="loading"
              @click="fetchStatus(false)"
            />
            <v-btn
              icon="tabler-x"
              variant="tonal"
              color="white"
              size="small"
              class="rounded-lg"
              @click="dialogOpen = false"
            />
          </div>
        </div>
      </v-card-title>

      <v-tabs
        v-model="activeTab"
        color="primary"
        density="comfortable"
        class="border-b px-5 bg-var-theme-background"
      >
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

      <v-card-text class="pa-5">
        <v-skeleton-loader v-if="loading && !statusData.images" type="article" />

        <v-window v-else v-model="activeTab">
          <!-- TAB 1: IMÁGENES -->
          <v-window-item value="images">
            <div v-if="statusData.images" class="d-flex flex-column ga-5">
              <!-- Estado general -->
              <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                <v-chip
                  :color="imageStatusBadge.color"
                  variant="tonal"
                  size="small"
                  class="font-weight-bold"
                >
                  {{ imageStatusBadge.label }}
                </v-chip>
                <span class="text-body-2 text-medium-emphasis">
                  Ciclos completados: <strong>{{ statusData.images.cycles_completed }}</strong>
                  <template v-if="statusData.images.last_cycle_completed_at">
                    · Último: {{ formatDate(statusData.images.last_cycle_completed_at) }}
                  </template>
                </span>
              </div>

              <!-- Indicadores clave -->
              <v-row dense>
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="primary" rounded="lg" class="pa-4 text-center h-100">
                    <div class="text-h5 font-weight-bold">{{ statusData.images.total_products }}</div>
                    <div class="text-caption font-weight-medium mt-1">Total Productos</div>
                  </v-card>
                </v-col>
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="success" rounded="lg" class="pa-4 text-center h-100">
                    <div class="text-h5 font-weight-bold">
                      {{ statusData.images.with_image }}
                    </div>
                    <div class="text-caption font-weight-medium mt-1">
                      Con Imagen ({{ statusData.images.coverage_percent }}%)
                    </div>
                  </v-card>
                </v-col>
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="warning" rounded="lg" class="pa-4 text-center h-100">
                    <div class="text-h5 font-weight-bold">{{ statusData.images.pending_in_cycle }}</div>
                    <div class="text-caption font-weight-medium mt-1">Pendientes en Ciclo</div>
                  </v-card>
                </v-col>
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="secondary" rounded="lg" class="pa-4 text-center h-100">
                    <div class="text-h5 font-weight-bold">{{ statusData.images.checked_not_found }}</div>
                    <div class="text-caption font-weight-medium mt-1">Revisados Sin Foto</div>
                  </v-card>
                </v-col>
              </v-row>

              <!-- Progreso del ciclo -->
              <v-card variant="outlined" rounded="lg" class="pa-4">
                <div class="d-flex justify-space-between align-center text-body-2 mb-2">
                  <span class="font-weight-medium">Progreso del ciclo actual (sin re-consultar no encontrados)</span>
                  <strong class="text-primary">{{ statusData.images.cycle_progress_percent }}%</strong>
                </div>
                <v-progress-linear
                  :model-value="statusData.images.cycle_progress_percent"
                  :color="statusData.images.cycle_completed ? 'success' : 'primary'"
                  height="8"
                  rounded
                />
                <div class="text-caption text-medium-emphasis mt-2">
                  Productos sin código de barras válido (excluidos del ciclo):
                  <strong>{{ statusData.images.without_barcode }}</strong>
                </div>
              </v-card>

              <!-- Resultado último lote -->
              <v-alert
                v-if="statusData.images.last_run_stats"
                type="info"
                variant="tonal"
                density="comfortable"
                rounded="lg"
              >
                <div class="text-body-2">
                  <strong>Último lote ({{ formatDate(statusData.images.finished_at) }}):</strong>
                  Procesados: <strong>{{ statusData.images.last_run_stats.processed }}</strong> ·
                  Descargadas: <strong>{{ statusData.images.last_run_stats.updated }}</strong> ·
                  No encontradas: <strong>{{ statusData.images.last_run_stats.not_found }}</strong> ·
                  Errores: <strong>{{ statusData.images.last_run_stats.errors }}</strong>
                </div>
              </v-alert>

              <v-divider />

              <!-- Controles manuales -->
              <v-row align="center" dense>
                <v-col cols="12" sm="4">
                  <v-select
                    v-model="imageBatchLimit"
                    :items="imageBatchOptions"
                    label="Tamaño de lote manual"
                    density="compact"
                    variant="outlined"
                    hide-details
                  />
                </v-col>
                <v-col cols="12" sm="8" class="d-flex justify-end flex-wrap ga-2">
                  <v-btn
                    color="secondary"
                    variant="outlined"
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
            <div v-if="statusData.names" class="d-flex flex-column ga-5">
              <!-- Estado general -->
              <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                <v-chip
                  :color="nameStatusBadge.color"
                  variant="tonal"
                  size="small"
                  class="font-weight-bold"
                >
                  {{ nameStatusBadge.label }}
                </v-chip>
                <span class="text-body-2 text-medium-emphasis">
                  Cron automático: cada <strong>30 minutos</strong> (lotes de 60)
                </span>
              </div>

              <!-- Indicadores clave -->
              <v-row dense>
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="primary" rounded="lg" class="pa-4 text-center h-100">
                    <div class="text-h5 font-weight-bold">{{ statusData.names.total_products }}</div>
                    <div class="text-caption font-weight-medium mt-1">Total Maestro</div>
                  </v-card>
                </v-col>
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="success" rounded="lg" class="pa-4 text-center h-100">
                    <div class="text-h5 font-weight-bold">{{ statusData.names.locked_count }}</div>
                    <div class="text-caption font-weight-medium mt-1">Curados / Protegidos</div>
                  </v-card>
                </v-col>
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="info" rounded="lg" class="pa-4 text-center h-100">
                    <div class="text-h5 font-weight-bold">{{ statusData.names.analyzed_count }}</div>
                    <div class="text-caption font-weight-medium mt-1">Analizados</div>
                  </v-card>
                </v-col>
                <v-col cols="6" sm="3">
                  <v-card variant="tonal" color="warning" rounded="lg" class="pa-4 text-center h-100">
                    <div class="text-h5 font-weight-bold">{{ statusData.names.pending_to_analyze }}</div>
                    <div class="text-caption font-weight-medium mt-1">Pendientes por Analizar</div>
                  </v-card>
                </v-col>
              </v-row>

              <!-- Progreso de análisis -->
              <v-card variant="outlined" rounded="lg" class="pa-4">
                <div class="d-flex justify-space-between align-center text-body-2 mb-2">
                  <span class="font-weight-medium">Progreso de análisis de nombres</span>
                  <strong class="text-primary">{{ statusData.names.progress_percent }}%</strong>
                </div>
                <v-progress-linear
                  :model-value="statusData.names.progress_percent"
                  :color="statusData.names.cycle_completed ? 'success' : 'primary'"
                  height="8"
                  rounded
                />
              </v-card>

              <!-- Solicitudes de cambio -->
              <v-alert type="info" variant="tonal" density="comfortable" rounded="lg">
                <div class="d-flex align-center justify-space-between flex-wrap ga-3">
                  <div class="text-body-2">
                    <strong>Solicitudes de Cambio generadas:</strong>
                    Pendientes: <strong>{{ statusData.names.change_requests?.pending ?? 0 }}</strong> ·
                    Aprobadas: <strong>{{ statusData.names.change_requests?.approved ?? 0 }}</strong> ·
                    Rechazadas: <strong>{{ statusData.names.change_requests?.rejected ?? 0 }}</strong>
                  </div>
                  <v-btn
                    color="primary"
                    variant="outlined"
                    size="small"
                    prepend-icon="tabler-external-link"
                    @click="goToChangeRequests"
                  >
                    Revisar y Aprobar
                  </v-btn>
                </div>
              </v-alert>

              <!-- Error del último lote -->
              <v-alert
                v-if="statusData.names.last_error"
                type="error"
                variant="tonal"
                density="comfortable"
                rounded="lg"
              >
                <div class="text-body-2">
                  <strong>Último error detectado:</strong> {{ statusData.names.last_error }}
                </div>
              </v-alert>

              <!-- Último lote -->
              <v-alert
                v-if="statusData.names.last_run_stats"
                type="success"
                variant="tonal"
                density="comfortable"
                rounded="lg"
              >
                <div class="text-body-2">
                  <strong>Último lote ({{ formatDate(statusData.names.finished_at) }}):</strong>
                  Procesados: <strong>{{ statusData.names.last_run_stats.processed }}</strong> ·
                  Aprobados: <strong>{{ statusData.names.last_run_stats.approved ?? 0 }}</strong> ·
                  Con alertas: <strong>{{ statusData.names.last_run_stats.needs_review ?? 0 }}</strong> ·
                  Solicitudes creadas: <strong>{{ statusData.names.last_run_stats.requests_created }}</strong>
                </div>
              </v-alert>

              <v-divider />

              <!-- Controles manuales -->
              <v-row align="center" dense>
                <v-col cols="12" sm="4">
                  <v-select
                    v-model="nameBatchLimit"
                    :items="nameBatchOptions"
                    label="Cantidad por lote"
                    density="compact"
                    variant="outlined"
                    hide-details
                  />
                </v-col>
                <v-col cols="12" sm="4">
                  <v-select
                    v-model="nameBatchMode"
                    :items="nameModeOptions"
                    label="Modo de normalización"
                    density="compact"
                    variant="outlined"
                    hide-details
                  />
                </v-col>
                <v-col cols="12" sm="4" class="d-flex justify-end ga-2">
                  <v-btn
                    v-if="canStopOrUnlockNames"
                    color="error"
                    variant="outlined"
                    prepend-icon="tabler-player-stop"
                    :loading="stoppingNames"
                    :disabled="stoppingNames"
                    @click="stopNameBatch"
                  >
                    {{ isNameRunning ? 'Detener' : 'Destrabar' }}
                  </v-btn>
                  <v-btn
                    color="primary"
                    variant="flat"
                    prepend-icon="tabler-sparkles"
                    :loading="triggeringNames || isNameRunning"
                    :disabled="triggeringNames || isNameRunning || statusData.names.pending_to_analyze === 0"
                    @click="runNameBatch"
                  >
                    Procesar Lote
                  </v-btn>
                </v-col>
                <v-col cols="12">
                  <v-switch
                    v-model="nameBatchContinuous"
                    color="primary"
                    density="compact"
                    hide-details
                    label="Continuar automáticamente lote tras lote hasta completar los pendientes"
                  />
                </v-col>
              </v-row>
            </div>
          </v-window-item>
        </v-window>
      </v-card-text>

      <v-divider />

      <v-card-actions class="pa-4 bg-var-theme-background justify-end">
        <v-btn variant="outlined" color="secondary" @click="dialogOpen = false">
          Cerrar
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>
