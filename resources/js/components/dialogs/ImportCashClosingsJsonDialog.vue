<script setup>
import { ref, reactive, computed, watch } from 'vue'
import axios from '@axios'
import Swal from 'sweetalert2'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'imported'])

const jsonFile = ref(null)
const isLoadingSellers = ref(false)
const isAnalyzing = ref(false)
const isImporting = ref(false)
const errorMessage = ref('')

const sellers = ref([])
const previewSummary = ref(null)
const previewWarnings = ref([])
const sampleRows = ref([])
const importResult = ref(null)

const options = reactive({
  seller_id: null,
  dry_run: true,
  skip_duplicates: true,
  consolidate_daily: true,
})

const dialogOpen = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const selectedFile = computed(() => {
  if (!jsonFile.value) return null
  return Array.isArray(jsonFile.value) ? (jsonFile.value[0] || null) : jsonFile.value
})

const canAnalyze = computed(() => Boolean(selectedFile.value) && !isAnalyzing.value && !isImporting.value)
const canExecute = computed(() => (
  Boolean(selectedFile.value)
  && Boolean(previewSummary.value)
  && Boolean(options.seller_id)
  && !isAnalyzing.value
  && !isImporting.value
))

const summaryCards = computed(() => {
  const s = previewSummary.value
  if (!s) return []

  return [
    { key: 'total', label: 'Cierres detectados', value: formatNumber(s.total_closings, 0), color: 'primary' },
    { key: 'balanced', label: 'Cuadrados', value: formatNumber(s.balanced, 0), color: 'success' },
    { key: 'mismatches', label: 'Con descuadre', value: formatNumber(s.with_mismatches, 0), color: 'warning' },
    { key: 'duplicates', label: 'Ya existen en BD', value: formatNumber(s.duplicates_in_db, 0), color: s.duplicates_in_db > 0 ? 'error' : 'secondary' },
  ]
})

const currencyTotalsRows = computed(() => {
  const t = previewSummary.value?.totals
  if (!t) return []

  return [
    { key: 'total_usd', label: 'Total ventas USD', value: `$${formatNumber(t.total_usd)}` },
    { key: 'usd_delivered', label: 'Efectivo USD entregado', value: `$${formatNumber(t.usd_delivered)}` },
    { key: 'total_cop', label: 'Total COP', value: `${formatNumber(t.total_cop)} COP` },
    { key: 'cop_delivered', label: 'Efectivo COP entregado', value: `${formatNumber(t.cop_delivered)} COP` },
    { key: 'total_bs', label: 'Total Bolívares', value: `Bs ${formatNumber(t.total_bs)}` },
  ]
})

const resultRows = computed(() => {
  const stats = importResult.value?.stats
  if (!stats) return []

  const labels = {
    total_in_file: 'Registros en el archivo',
    created: 'Cierres de caja creados',
    updated: 'Cierres de caja actualizados',
    skipped_duplicates: 'Omitidos por duplicado',
    daily_closures_created: 'Cierres diarios creados',
    daily_closures_updated: 'Cierres diarios actualizados',
    errors: 'Errores',
  }

  return Object.entries(stats).map(([key, value]) => ({
    key,
    label: labels[key] || key,
    value: formatNumber(value, 0),
  }))
})

const formatNumber = (val, decimals = 2) => {
  const num = Number(val || 0)
  return num.toLocaleString('es-VE', {
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals,
  })
}

const resetState = () => {
  previewSummary.value = null
  previewWarnings.value = []
  sampleRows.value = []
  importResult.value = null
  errorMessage.value = ''
}

const onFileChange = () => {
  resetState()
}

const loadSellers = async () => {
  if (sellers.value.length > 0) return

  isLoadingSellers.value = true
  try {
    const { data } = await axios.get('/configuration/data-import/ensalud/cash-closings/sellers')
    const payload = data?.data || data
    sellers.value = payload?.sellers || []
    if (!options.seller_id && payload?.default_seller_id) {
      options.seller_id = payload.default_seller_id
    }
  } catch (error) {
    errorMessage.value = error?.response?.data?.message || 'No se pudieron cargar los vendedores.'
    toast.error(errorMessage.value)
  } finally {
    isLoadingSellers.value = false
  }
}

const buildFormData = (includeOptions = false) => {
  const formData = new FormData()
  formData.append('file', selectedFile.value)
  if (options.seller_id) {
    formData.append('seller_id', String(options.seller_id))
  }
  if (includeOptions) {
    formData.append('dry_run', options.dry_run ? '1' : '0')
    formData.append('skip_duplicates', options.skip_duplicates ? '1' : '0')
    formData.append('consolidate_daily', options.consolidate_daily ? '1' : '0')
  }
  return formData
}

const analyzeJson = async () => {
  if (!selectedFile.value) return

  isAnalyzing.value = true
  errorMessage.value = ''
  importResult.value = null

  try {
    const { data } = await axios.post(
      '/configuration/data-import/ensalud/cash-closings/preview',
      buildFormData(false),
      { headers: { 'Content-Type': 'multipart/form-data' } },
    )
    const payload = data?.data || data
    previewSummary.value = payload?.summary || null
    previewWarnings.value = payload?.warnings || []
    sampleRows.value = payload?.sample_rows || []

    if (payload?.sellers?.length) {
      sellers.value = payload.sellers
    }
    if (!options.seller_id && payload?.default_seller_id) {
      options.seller_id = payload.default_seller_id
    }

    toast.success('Archivo JSON de cierres analizado correctamente.')
  } catch (error) {
    previewSummary.value = null
    previewWarnings.value = []
    sampleRows.value = []
    errorMessage.value = error?.response?.data?.message || 'No se pudo analizar el archivo JSON.'
    toast.error(errorMessage.value)
  } finally {
    isAnalyzing.value = false
  }
}

const executeImport = async () => {
  if (!canExecute.value) return

  if (!options.dry_run) {
    const confirmation = await Swal.fire({
      title: 'Importar cierres de caja (JSON)',
      text: `Se procesarán ${previewSummary.value?.total_closings || 0} cierres de caja para el vendedor seleccionado. Las fechas ya existentes se ${options.skip_duplicates ? 'omitirán' : 'actualizarán y recalcularán'}. ¿Deseas continuar?`,
      icon: 'warning',
      showCancelButton: true,
      confirmButtonText: 'Sí, continuar',
      cancelButtonText: 'Cancelar',
    })
    if (!confirmation.isConfirmed) return
  }

  isImporting.value = true
  errorMessage.value = ''

  try {
    const { data } = await axios.post(
      '/configuration/data-import/ensalud/cash-closings/execute',
      buildFormData(true),
      { headers: { 'Content-Type': 'multipart/form-data' } },
    )
    const payload = data?.data || data
    importResult.value = payload
    toast.success(payload?.message || 'Proceso de cierres de caja finalizado.')

    if (!options.dry_run) {
      emit('imported', payload)
    }
  } catch (error) {
    errorMessage.value = error?.response?.data?.message || 'Error al importar los cierres de caja.'
    toast.error(errorMessage.value)
  } finally {
    isImporting.value = false
  }
}

watch(dialogOpen, open => {
  if (open) {
    loadSellers()
  }
})
</script>

<template>
  <VDialog
    v-model="dialogOpen"
    max-width="960"
    scrollable
  >
    <VCard>
      <VCardItem>
        <template #prepend>
          <VIcon icon="tabler-cash-register" color="primary" size="28" />
        </template>
        <VCardTitle class="text-h5">
          Importar cierres de caja (JSON)
        </VCardTitle>
        <VCardSubtitle>
          Sube el archivo JSON generado (ej. <code>richard_cash_closings.json</code>) para previsualizar, simular e importar cierres históricos sin duplicarlos.
        </VCardSubtitle>
        <template #append>
          <VBtn
            icon="tabler-x"
            variant="text"
            size="small"
            :disabled="isImporting"
            @click="dialogOpen = false"
          />
        </template>
      </VCardItem>

      <VDivider />

      <VCardText>
        <VRow class="mb-2">
          <VCol cols="12" md="5">
            <VSelect
              v-model="options.seller_id"
              :items="sellers"
              item-title="label"
              item-value="id"
              label="Vendedor / Cajero destino"
              variant="outlined"
              density="comfortable"
              :loading="isLoadingSellers"
              :disabled="isAnalyzing || isImporting"
              placeholder="Selecciona el cajero"
            />
          </VCol>

          <VCol cols="12" md="5">
            <VFileInput
              v-model="jsonFile"
              label="Archivo de cierres (.json)"
              accept=".json,application/json"
              prepend-icon="tabler-file-code"
              variant="outlined"
              density="comfortable"
              show-size
              clearable
              :disabled="isAnalyzing || isImporting"
              @update:model-value="onFileChange"
            />
          </VCol>

          <VCol cols="12" md="2" class="d-flex align-start">
            <VBtn
              color="primary"
              variant="outlined"
              block
              height="48"
              :loading="isAnalyzing"
              :disabled="!canAnalyze"
              @click="analyzeJson"
            >
              Analizar
            </VBtn>
          </VCol>
        </VRow>

        <VAlert
          v-if="errorMessage"
          type="error"
          variant="tonal"
          class="mb-4"
          closable
          @click:close="errorMessage = ''"
        >
          {{ errorMessage }}
        </VAlert>

        <VAlert
          v-for="(warning, idx) in previewWarnings"
          :key="idx"
          type="warning"
          variant="tonal"
          class="mb-3"
        >
          {{ warning }}
        </VAlert>

        <VSkeletonLoader
          v-if="isAnalyzing"
          type="article, table-row@4"
          class="my-4"
        />

        <template v-else-if="previewSummary">
          <div class="d-flex flex-wrap align-center justify-space-between gap-2 mb-3">
            <div class="text-subtitle-1 font-weight-medium">
              Cajero origen: {{ previewSummary.seller_name || 'No especificado' }}
            </div>
            <div class="d-flex flex-wrap gap-2">
              <VChip color="info" variant="tonal" size="small">
                Rango: {{ previewSummary.date_from || '—' }} → {{ previewSummary.date_to || '—' }}
              </VChip>
              <VChip
                v-if="previewSummary.exchange_rates"
                color="secondary"
                variant="tonal"
                size="small"
              >
                Tasas: Bs {{ formatNumber(previewSummary.exchange_rates.bs) }} | COP {{ formatNumber(previewSummary.exchange_rates.cop, 0) }}
              </VChip>
            </div>
          </div>

          <VRow class="mb-4">
            <VCol
              v-for="card in summaryCards"
              :key="card.key"
              cols="6"
              sm="3"
            >
              <VCard variant="tonal" :color="card.color">
                <VCardText class="py-3 text-center">
                  <div class="text-h5 font-weight-bold">{{ card.value }}</div>
                  <div class="text-caption">{{ card.label }}</div>
                </VCardText>
              </VCard>
            </VCol>
          </VRow>

          <VRow class="mb-4">
            <VCol cols="12" md="6">
              <VCard variant="outlined">
                <VCardItem>
                  <VCardTitle class="text-subtitle-1">Totales detectados</VCardTitle>
                </VCardItem>
                <VDivider />
                <VTable density="compact">
                  <tbody>
                    <tr v-for="row in currencyTotalsRows" :key="row.key">
                      <td>{{ row.label }}</td>
                      <td class="text-right font-weight-medium">{{ row.value }}</td>
                    </tr>
                  </tbody>
                </VTable>
              </VCard>
            </VCol>

            <VCol cols="12" md="6">
              <VCard variant="outlined">
                <VCardItem>
                  <VCardTitle class="text-subtitle-1">Opciones de importación</VCardTitle>
                </VCardItem>
                <VDivider />
                <VCardText>
                  <VSwitch
                    v-model="options.dry_run"
                    color="warning"
                    label="Modo simulación (Dry-run, no escribe en BD)"
                    hide-details
                    class="mb-2"
                  />
                  <VSwitch
                    v-model="options.skip_duplicates"
                    color="success"
                    label="Omitir fechas existentes (desactivar para actualizar y recalcular)"
                    hide-details
                    class="mb-2"
                  />
                  <VSwitch
                    v-model="options.consolidate_daily"
                    color="primary"
                    label="Crear/actualizar cierre diario consolidado (daily_closures)"
                    hide-details
                  />
                </VCardText>
              </VCard>
            </VCol>
          </VRow>

          <VCard v-if="sampleRows.length" variant="outlined" class="mb-4">
            <VCardItem>
              <VCardTitle class="text-subtitle-1">Muestra de cierres (primeros {{ sampleRows.length }})</VCardTitle>
            </VCardItem>
            <VDivider />
            <VTable density="compact">
              <thead>
                <tr>
                  <th>Fecha</th>
                  <th class="text-right">USD</th>
                  <th class="text-right">COP Entregado</th>
                  <th class="text-right">Bs</th>
                  <th class="text-center">Estado</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(row, idx) in sampleRows" :key="idx">
                  <td>{{ row.closing_date }}</td>
                  <td class="text-right">${{ formatNumber(row.total_usd) }}</td>
                  <td class="text-right">{{ formatNumber(row.cop_delivered) }}</td>
                  <td class="text-right">{{ formatNumber(row.total_bs) }}</td>
                  <td class="text-center">
                    <VChip
                      v-if="row.is_duplicate"
                      size="x-small"
                      color="error"
                      variant="tonal"
                    >
                      Duplicado
                    </VChip>
                    <VChip
                      v-else
                      size="x-small"
                      :color="row.has_mismatch ? 'warning' : 'success'"
                      variant="tonal"
                    >
                      {{ row.has_mismatch ? 'Descuadre' : 'Cuadrado' }}
                    </VChip>
                  </td>
                </tr>
              </tbody>
            </VTable>
          </VCard>
        </template>

        <VCard
          v-else-if="!selectedFile"
          variant="outlined"
          class="my-2"
        >
          <VCardText class="text-center py-8 text-medium-emphasis">
            <VIcon icon="tabler-file-upload" size="42" class="mb-2" />
            <div class="text-subtitle-1 font-weight-medium mb-1">Sin archivo JSON cargado</div>
            <div class="text-body-2">
              Selecciona el archivo <code>richard_cash_closings.json</code> y pulsa <strong>Analizar</strong> para revisar los cierres antes de importarlos.
            </div>
          </VCardText>
        </VCard>

        <VCard v-if="importResult" variant="outlined" class="mt-4">
          <VCardItem>
            <VCardTitle class="text-subtitle-1">
              {{ importResult.dry_run ? 'Resultado de simulación' : 'Resultado de importación' }}
            </VCardTitle>
            <VCardSubtitle>{{ importResult.message }}</VCardSubtitle>
          </VCardItem>
          <VDivider />
          <VTable density="compact">
            <tbody>
              <tr v-for="row in resultRows" :key="row.key">
                <td>{{ row.label }}</td>
                <td class="text-right font-weight-medium">{{ row.value }}</td>
              </tr>
            </tbody>
          </VTable>
        </VCard>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4">
        <VSpacer />
        <VBtn
          variant="text"
          :disabled="isImporting"
          @click="dialogOpen = false"
        >
          Cerrar
        </VBtn>
        <VBtn
          color="primary"
          :loading="isImporting"
          :disabled="!canExecute"
          @click="executeImport"
        >
          {{ options.dry_run ? 'Ejecutar simulación' : 'Importar cierres ahora' }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
