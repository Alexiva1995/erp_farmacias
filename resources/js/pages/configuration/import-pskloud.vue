<script setup>
import { ref, reactive, computed } from 'vue'
import axios from '@axios'
import Swal from 'sweetalert2'
import { toast } from '@/plugins/sweetalert'

const packageFile = ref(null)
const isAnalyzing = ref(false)
const isImporting = ref(false)
const errorMessage = ref('')
const manifest = ref(null)
const importResult = ref(null)

const options = reactive({
  dry_run: true,
  sync_master: true,
  skip_orders: false,
  skip_order_details: false,
  chunk: 500,
})

const selectedFile = computed(() => {
  if (!packageFile.value) return null
  return Array.isArray(packageFile.value) ? (packageFile.value[0] || null) : packageFile.value
})

const fileSizeLabel = computed(() => {
  if (!selectedFile.value) return ''
  const mb = selectedFile.value.size / (1024 * 1024)
  return `${mb.toFixed(2)} MB`
})

const manifestRows = computed(() => {
  const counts = manifest.value?.counts || {}
  const labels = {
    categories: 'Categorías (grupos)',
    suppliers: 'Proveedores',
    clients: 'Clientes',
    exchange_rates: 'Tasas históricas Bs/USD',
    products: 'Productos (catálogo + stock)',
    invoices: 'Facturas de compra 2026+',
    cash_closings: 'Cierres de caja diarios',
    orders: 'Ventas (encabezados)',
    order_details: 'Ventas (renglones)',
  }

  return Object.entries(counts).map(([key, value]) => ({
    key,
    label: labels[key] || key,
    value: Number(value || 0).toLocaleString('es-VE'),
  }))
})

const resultRows = computed(() => {
  const stats = importResult.value?.stats || {}
  const labels = {
    categories: 'Categorías procesadas',
    suppliers: 'Proveedores procesados',
    suppliers_matched_master: 'Proveedores homologados en Master',
    suppliers_registered_master: 'Proveedores registrados nuevos en Master',
    clients: 'Clientes procesados',
    exchange_rates: 'Tasas leídas',
    products_created: 'Productos creados',
    products_updated: 'Productos actualizados',
    products_matched_master: 'Productos homologados en Master',
    products_registered_master: 'Productos registrados nuevos en Master',
    lots_created: 'Lotes iniciales creados',
    invoices_created: 'Facturas de compra creadas',
    cash_closings_created: 'Cierres de caja creados',
    orders_created: 'Órdenes de venta creadas',
    order_details_created: 'Renglones de venta creados',
    order_details_skipped: 'Renglones omitidos',
  }

  return Object.entries(stats).map(([key, value]) => ({
    key,
    label: labels[key] || key,
    value: Number(value || 0).toLocaleString('es-VE'),
  }))
})

const canAnalyze = computed(() => Boolean(selectedFile.value) && !isAnalyzing.value && !isImporting.value)
const canExecute = computed(() => Boolean(selectedFile.value) && Boolean(manifest.value) && !isAnalyzing.value && !isImporting.value)

const onFileChange = () => {
  manifest.value = null
  importResult.value = null
  errorMessage.value = ''
}

const buildFormData = (includeOptions = false) => {
  const formData = new FormData()
  formData.append('package', selectedFile.value)
  if (includeOptions) {
    formData.append('dry_run', options.dry_run ? '1' : '0')
    formData.append('sync_master', options.sync_master ? '1' : '0')
    formData.append('skip_orders', options.skip_orders ? '1' : '0')
    formData.append('skip_order_details', options.skip_order_details ? '1' : '0')
    formData.append('chunk', String(options.chunk || 500))
  }
  return formData
}

const analyzePackage = async () => {
  if (!selectedFile.value) return

  isAnalyzing.value = true
  errorMessage.value = ''
  importResult.value = null

  try {
    const { data } = await axios.post('/configuration/data-import/pskloud/preview', buildFormData(false), {
      headers: { 'Content-Type': 'multipart/form-data' },
    })
    manifest.value = data?.data?.manifest || data?.manifest || null
    toast.success('Paquete PSKloud analizado correctamente.')
  } catch (error) {
    manifest.value = null
    errorMessage.value = error?.response?.data?.message || 'No se pudo analizar el archivo ZIP.'
    toast.error(errorMessage.value)
  } finally {
    isAnalyzing.value = false
  }
}

const executeImport = async () => {
  if (!selectedFile.value || !manifest.value) return

  if (!options.dry_run) {
    const confirmation = await Swal.fire({
      title: 'Ejecutar importación real',
      text: 'Se escribirán los datos del paquete PSKloud en la base de datos de este tenant.',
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
    const { data } = await axios.post('/configuration/data-import/pskloud/execute', buildFormData(true), {
      headers: { 'Content-Type': 'multipart/form-data' },
      timeout: 0,
    })
    const payload = data?.data || data
    importResult.value = payload
    toast.success(payload?.message || 'Proceso completado.')
  } catch (error) {
    errorMessage.value = error?.response?.data?.message || 'Ocurrió un error durante la importación.'
    toast.error(errorMessage.value)
  } finally {
    isImporting.value = false
  }
}
</script>

<template>
  <VRow>
    <VCol cols="12">
      <VCard>
        <VCardItem>
          <VCardTitle class="text-h5">
            Importación PSKloud (Paquete Optimizado 2026+)
          </VCardTitle>
          <VCardSubtitle>
            Sube el archivo .zip optimizado para migrar catálogo, stock, clientes, proveedores, compras, cierres de caja y ventas directamente desde el navegador.
          </VCardSubtitle>
        </VCardItem>

        <VDivider />

        <VCardText>
          <VRow>
            <VCol cols="12" md="8">
              <VFileInput
                v-model="packageFile"
                label="Paquete PSKloud (.zip)"
                accept=".zip,application/zip"
                prepend-icon="tabler-file-zip"
                variant="outlined"
                show-size
                clearable
                :disabled="isAnalyzing || isImporting"
                @update:model-value="onFileChange"
              />
            </VCol>

            <VCol cols="12" md="4" class="d-flex align-center gap-2">
              <VBtn
                color="primary"
                variant="outlined"
                block
                :loading="isAnalyzing"
                :disabled="!canAnalyze"
                @click="analyzePackage"
              >
                Analizar paquete
              </VBtn>
            </VCol>
          </VRow>

          <VAlert
            v-if="errorMessage"
            type="error"
            variant="tonal"
            class="mt-4"
            closable
            @click:close="errorMessage = ''"
          >
            {{ errorMessage }}
          </VAlert>

          <VAlert
            v-if="selectedFile && !manifest && !isAnalyzing"
            type="info"
            variant="tonal"
            class="mt-4"
          >
            Archivo seleccionado: {{ selectedFile.name }} ({{ fileSizeLabel }}). Pulsa "Analizar paquete" para validar su contenido antes de importar.
          </VAlert>
        </VCardText>
      </VCard>
    </VCol>

    <VCol v-if="isAnalyzing" cols="12">
      <VCard>
        <VCardText>
          <VSkeletonLoader type="article, table-row@4" />
        </VCardText>
      </VCard>
    </VCol>

    <VCol v-else-if="manifest" cols="12" md="7">
      <VCard>
        <VCardItem>
          <VCardTitle>Contenido detectado</VCardTitle>
          <VCardSubtitle>
            Origen: {{ manifest.source || 'PSKloud' }} | Desde: {{ manifest.min_date || '2026-01-01' }}
          </VCardSubtitle>
        </VCardItem>

        <VDivider />

        <VTable density="comfortable">
          <thead>
            <tr>
              <th>Entidad</th>
              <th class="text-right">Registros</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in manifestRows" :key="row.key">
              <td>{{ row.label }}</td>
              <td class="text-right font-weight-medium">{{ row.value }}</td>
            </tr>
          </tbody>
        </VTable>
      </VCard>
    </VCol>

    <VCol v-if="manifest" cols="12" md="5">
      <VCard>
        <VCardItem>
          <VCardTitle>Opciones de ejecución</VCardTitle>
          <VCardSubtitle>Se recomienda correr una simulación antes de la carga definitiva.</VCardSubtitle>
        </VCardItem>

        <VDivider />

        <VCardText>
          <VSwitch
            v-model="options.dry_run"
            color="warning"
            label="Modo simulación (Dry-run, no escribe en BD)"
            hide-details
            class="mb-3"
          />

          <VSwitch
            v-model="options.sync_master"
            color="success"
            label="Enlazar y crear faltantes en Catálogo Maestro"
            hide-details
            class="mb-3"
          />

          <VSwitch
            v-model="options.skip_orders"
            color="primary"
            label="Omitir ventas históricas (orders)"
            hide-details
            class="mb-3"
          />

          <VSwitch
            v-model="options.skip_order_details"
            color="primary"
            label="Omitir renglones de venta (order_details)"
            :disabled="options.skip_orders"
            hide-details
            class="mb-4"
          />

          <VTextField
            v-model.number="options.chunk"
            type="number"
            label="Tamaño de lote"
            variant="outlined"
            density="compact"
            :min="100"
            :max="2000"
            class="mb-4"
          />

          <VBtn
            color="primary"
            block
            size="large"
            :loading="isImporting"
            :disabled="!canExecute"
            @click="executeImport"
          >
            {{ options.dry_run ? 'Ejecutar simulación' : 'Importar todo ahora' }}
          </VBtn>
        </VCardText>
      </VCard>
    </VCol>

    <VCol v-if="!manifest && !isAnalyzing && !selectedFile" cols="12">
      <VCard>
        <VCardText class="text-center py-10 text-medium-emphasis">
          <VIcon icon="tabler-database-import" size="48" class="mb-3" />
          <div class="text-h6 mb-1">Sin paquete cargado</div>
          <div>Selecciona el archivo <code>pskloud_2026_migracion.zip</code> para visualizar el conteo de registros y ejecutar la migración.</div>
        </VCardText>
      </VCard>
    </VCol>

    <VCol v-if="importResult" cols="12">
      <VCard>
        <VCardItem>
          <VCardTitle>
            {{ importResult.dry_run ? 'Resultado de simulación' : 'Resultado de importación' }}
          </VCardTitle>
          <VCardSubtitle>{{ importResult.message }}</VCardSubtitle>
        </VCardItem>

        <VDivider />

        <VTable density="comfortable">
          <thead>
            <tr>
              <th>Métrica</th>
              <th class="text-right">Total</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in resultRows" :key="row.key">
              <td>{{ row.label }}</td>
              <td class="text-right font-weight-medium">{{ row.value }}</td>
            </tr>
          </tbody>
        </VTable>
      </VCard>
    </VCol>
  </VRow>
</template>
