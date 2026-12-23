<script setup>
import { ref, reactive, computed } from 'vue'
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
const isAnalyzing = ref(false)
const isImporting = ref(false)
const errorMessage = ref('')

const previewSummary = ref(null)
const previewBooks = ref([])
const previewWarnings = ref([])
const importResult = ref(null)

const options = reactive({
  dry_run: true,
  duplicate_strategy: 'skip',
  sync_sales_books: true,
  close_sales_books: true,
})

const duplicateStrategies = [
  { title: 'Omitir si ya existen (seguro)', value: 'skip' },
  { title: 'Actualizar registros existentes', value: 'update' },
]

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
  && !isAnalyzing.value
  && !isImporting.value
))

const summaryCards = computed(() => {
  const s = previewSummary.value
  if (!s) return []

  return [
    { key: 'books', label: 'Libros', value: formatNumber(s.books_count, 0), color: 'primary' },
    { key: 'z', label: 'Reportes Z', value: formatNumber(s.z_reports_count, 0), color: 'info' },
    { key: 'nc', label: 'Notas Crédito', value: formatNumber(s.credit_notes_count, 0), color: 'warning' },
    { key: 'ret', label: 'Retenciones IVA', value: formatNumber(s.withholdings_count, 0), color: 'success' },
  ]
})

const totalsRows = computed(() => {
  const t = previewSummary.value?.totals
  if (!t) return []

  return [
    { key: 'total_sales', label: 'Total Ventas c/IVA', value: `Bs ${formatNumber(t.total_sales_with_vat)}` },
    { key: 'exempt', label: 'Ventas Exentas', value: `Bs ${formatNumber(t.non_taxable_sales)}` },
    { key: 'base_16', label: 'Base Imponible 16%', value: `Bs ${formatNumber(t.taxpayer_taxable_base)}` },
    { key: 'vat_16', label: 'IVA Débito 16%', value: `Bs ${formatNumber(t.taxpayer_vat)}` },
    { key: 'vat_withheld', label: 'IVA Retenido', value: `Bs ${formatNumber(t.vat_withheld)}` },
    { key: 'igtf', label: 'IGTF', value: `Bs ${formatNumber(t.igtf_amount)}` },
  ]
})

const resultRows = computed(() => {
  const stats = importResult.value?.stats
  if (!stats) return []

  const labels = {
    books_created: 'Libros de ventas creados',
    books_updated: 'Libros de ventas existentes procesados',
    books_closed: 'Libros de ventas cerrados (closed)',
    z_created: 'Reportes Z creados',
    z_updated: 'Reportes Z actualizados',
    z_skipped: 'Reportes Z omitidos',
    entries_created: 'Entradas de libro creadas',
    entries_updated: 'Entradas de libro actualizadas',
    entries_skipped: 'Entradas de libro omitidas',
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

const formatBookPeriod = book => {
  if (book.period_type === 'fortnightly') {
    return `Q${book.fortnight} · ${book.start_date} → ${book.end_date}`
  }
  return `Mensual · ${book.start_date} → ${book.end_date}`
}

const resetState = () => {
  previewSummary.value = null
  previewBooks.value = []
  previewWarnings.value = []
  importResult.value = null
  errorMessage.value = ''
}

const onFileChange = () => {
  resetState()
}

const buildFormData = (includeOptions = false) => {
  const formData = new FormData()
  formData.append('file', selectedFile.value)
  if (includeOptions) {
    formData.append('dry_run', options.dry_run ? '1' : '0')
    formData.append('duplicate_strategy', options.duplicate_strategy)
    formData.append('sync_sales_books', options.sync_sales_books ? '1' : '0')
    formData.append('close_sales_books', options.close_sales_books ? '1' : '0')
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
      '/configuration/data-import/ensalud/z-reports/preview',
      buildFormData(false),
      { headers: { 'Content-Type': 'multipart/form-data' } },
    )
    const payload = data?.data || data
    previewSummary.value = payload?.summary || null
    previewBooks.value = payload?.books || []
    previewWarnings.value = payload?.warnings || []
    toast.success('Archivo JSON de Reportes Z analizado correctamente.')
  } catch (error) {
    previewSummary.value = null
    previewBooks.value = []
    previewWarnings.value = []
    errorMessage.value = error?.response?.data?.message || 'No se pudo analizar el archivo JSON.'
    toast.error(errorMessage.value)
  } finally {
    isAnalyzing.value = false
  }
}

const executeImport = async () => {
  if (!canExecute.value) return

  if (!options.dry_run) {
    const closeMsg = options.close_sales_books
      ? ' Los libros de ventas quedarán en estado CERRADO.'
      : ' Los libros de ventas quedarán en estado ABIERTO.'

    const confirmation = await Swal.fire({
      title: 'Importar Reportes Z (JSON)',
      text: `Se procesarán ${previewSummary.value?.z_reports_count || 0} Reportes Z, ${previewSummary.value?.credit_notes_count || 0} Notas de Crédito y ${previewSummary.value?.withholdings_count || 0} Retenciones IVA en ${previewSummary.value?.books_count || 0} libros.${closeMsg} ¿Deseas continuar?`,
      icon: 'warning',
      showCancelButton: true,
      confirmButtonText: 'Sí, importar ahora',
      cancelButtonText: 'Cancelar',
    })
    if (!confirmation.isConfirmed) return
  }

  isImporting.value = true
  errorMessage.value = ''

  try {
    const { data } = await axios.post(
      '/configuration/data-import/ensalud/z-reports/execute',
      buildFormData(true),
      { headers: { 'Content-Type': 'multipart/form-data' } },
    )
    const payload = data?.data || data
    importResult.value = payload
    toast.success(payload?.message || 'Proceso de Reportes Z finalizado.')

    if (!options.dry_run) {
      emit('imported', payload)
    }
  } catch (error) {
    errorMessage.value = error?.response?.data?.message || 'Error al importar los Reportes Z.'
    toast.error(errorMessage.value)
  } finally {
    isImporting.value = false
  }
}
</script>

<template>
  <VDialog
    v-model="dialogOpen"
    max-width="1020"
    scrollable
  >
    <VCard>
      <VCardItem>
        <template #prepend>
          <VIcon icon="tabler-receipt-tax" color="primary" size="28" />
        </template>
        <VCardTitle class="text-h5">
          Importar Reportes Z y Libro de Ventas (JSON)
        </VCardTitle>
        <VCardSubtitle>
          Sube el archivo JSON generado (ej. <code>ensalud_z_reports_oct_nov_2026.json</code>) para cargar Reportes Z y alimentar los Libros de Ventas.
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
          <VCol cols="12" md="9">
            <VFileInput
              v-model="jsonFile"
              label="Archivo de Reportes Z (.json)"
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

          <VCol cols="12" md="3" class="d-flex align-start">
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
          class="mb-2"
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
              {{ previewSummary.company_name || 'Empresa' }}
              <span v-if="previewSummary.company_rif" class="text-medium-emphasis">({{ previewSummary.company_rif }})</span>
            </div>
            <VChip color="secondary" variant="tonal" size="small">
              Impresora: {{ previewSummary.machine_serial || 'Z1F0000379' }}
            </VChip>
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
                  <VCardTitle class="text-subtitle-1">Totales globales (Bs)</VCardTitle>
                </VCardItem>
                <VDivider />
                <VTable density="compact">
                  <tbody>
                    <tr v-for="row in totalsRows" :key="row.key">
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
                    v-model="options.sync_sales_books"
                    color="primary"
                    label="Alimentar Libros de Ventas (Z + NC + Retenciones)"
                    hide-details
                    class="mb-2"
                  />
                  <VSwitch
                    v-model="options.close_sales_books"
                    color="error"
                    label="Dejar Libros de Ventas en estado CERRADO"
                    :disabled="!options.sync_sales_books"
                    hide-details
                    class="mb-3"
                  />
                  <VSelect
                    v-model="options.duplicate_strategy"
                    :items="duplicateStrategies"
                    item-title="title"
                    item-value="value"
                    label="Estrategia ante duplicados"
                    variant="outlined"
                    density="compact"
                    hide-details
                  />
                </VCardText>
              </VCard>
            </VCol>
          </VRow>

          <VCard v-if="previewBooks.length" variant="outlined" class="mb-4">
            <VCardItem>
              <VCardTitle class="text-subtitle-1">Períodos detectados ({{ previewBooks.length }})</VCardTitle>
            </VCardItem>
            <VDivider />
            <VTable density="compact">
              <thead>
                <tr>
                  <th>Hoja / Período</th>
                  <th class="text-center">Z</th>
                  <th class="text-center">NC</th>
                  <th class="text-center">Ret.</th>
                  <th class="text-right">Total c/IVA</th>
                  <th class="text-right">IGTF</th>
                  <th class="text-center">Estado BD</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(book, idx) in previewBooks" :key="idx">
                  <td>
                    <div class="font-weight-medium">{{ book.sheet_name }}</div>
                    <div class="text-caption text-medium-emphasis">{{ formatBookPeriod(book) }}</div>
                  </td>
                  <td class="text-center">{{ book.z_reports_count }}</td>
                  <td class="text-center">{{ book.credit_notes_count }}</td>
                  <td class="text-center">{{ book.withholdings_count }}</td>
                  <td class="text-right">Bs {{ formatNumber(book.totals.total_sales_with_vat) }}</td>
                  <td class="text-right">Bs {{ formatNumber(book.totals.igtf_amount) }}</td>
                  <td class="text-center">
                    <VChip
                      v-if="book.exists_in_db"
                      size="x-small"
                      color="warning"
                      variant="tonal"
                    >
                      Existe ({{ book.existing_book_status }})
                    </VChip>
                    <VChip
                      v-else
                      size="x-small"
                      color="success"
                      variant="tonal"
                    >
                      Nuevo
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
              Selecciona el archivo <code>ensalud_z_reports_oct_nov_2026.json</code> y pulsa <strong>Analizar</strong> para verificar los períodos antes de importar.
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
          {{ options.dry_run ? 'Ejecutar simulación' : 'Importar Reportes Z ahora' }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
