<script setup>
import { computed, ref, watch } from 'vue'
import axios from '@/plugins/axios'
import AppEmptyState from '@/components/AppEmptyState.vue'
import { toast } from '@/plugins/sweetalert'
import Swal from 'sweetalert2'

const props = defineProps({
  modelValue: {
    type: Boolean,
    required: true,
  },
})

const emit = defineEmits(['update:modelValue', 'changed'])

const minLength = ref(30)
const minWords = ref(1)
const search = ref('')
const loading = ref(false)
const deleting = ref(false)
const deletingId = ref(null)
const selectedIds = ref([])
const isSelectionMode = ref(false)
const analysis = ref(null)
const hasPendingRefresh = ref(false)

const dialogVisible = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const items = computed(() => analysis.value?.items || [])
const totalFound = computed(() => Number(analysis.value?.total_found || 0))
const totalProductsAffected = computed(() => Number(analysis.value?.total_products_affected || 0))
const totalLabs = computed(() => Number(analysis.value?.total_laboratories || 0))

const filteredItems = computed(() => {
  const term = search.value.trim().toLowerCase()
  if (!term) return items.value
  return items.value.filter(item =>
    item.name.toLowerCase().includes(term)
    || (item.sample_products || []).some(p => p.toLowerCase().includes(term)),
  )
})

const selectedProductsCount = computed(() => {
  const selectedSet = new Set(selectedIds.value.map(Number))
  return items.value.reduce((acc, item) => {
    return selectedSet.has(Number(item.id)) ? acc + Number(item.products_count || 0) : acc
  }, 0)
})

const headers = [
  { title: 'Laboratorio', key: 'name', sortable: true },
  { title: 'Motivos sospechosos', key: 'reasons', sortable: false, width: '250px' },
  { title: 'Productos Master', key: 'products_count', sortable: true, align: 'center', width: '130px' },
  { title: 'Productos de ejemplo', key: 'sample_products', sortable: false, width: '280px' },
  { title: 'Acción', key: 'actions', sortable: false, align: 'center', width: '80px' },
]

const runAnalysis = async () => {
  loading.value = true
  selectedIds.value = []
  isSelectionMode.value = false
  try {
    const { data } = await axios.post('/master-catalog/laboratories/long/analyze', {
      min_length: Number(minLength.value) || 30,
      min_words: Number(minWords.value) || 1,
    })
    analysis.value = data?.data || null
  } catch (error) {
    console.error('Error analizando laboratorios con nombres largos:', error)
    toast.error(error.response?.data?.message || 'Error al analizar laboratorios con nombres largos.')
  } finally {
    loading.value = false
  }
}

const removeDeletedLocally = deletedIds => {
  if (!analysis.value) return
  const removedSet = new Set(deletedIds.map(Number))
  const nextItems = (analysis.value.items || []).filter(item => !removedSet.has(Number(item.id)))
  const nextProductsTotal = nextItems.reduce((acc, item) => acc + Number(item.products_count || 0), 0)

  analysis.value = {
    ...analysis.value,
    total_found: nextItems.length,
    total_products_affected: nextProductsTotal,
    total_laboratories: Math.max(0, Number(analysis.value.total_laboratories || 0) - removedSet.size),
    items: nextItems,
  }
  selectedIds.value = selectedIds.value.filter(id => !removedSet.has(Number(id)))
  hasPendingRefresh.value = true
}

const deleteSingle = async item => {
  const result = await Swal.fire({
    title: '¿Eliminar laboratorio y desvincular productos?',
    text: `Se eliminará "${item.name}" y sus ${item.products_count} producto(s) pasarán a quedar sin laboratorio en Master y sucursales.`,
    icon: 'warning',
    showCancelButton: true,
    confirmButtonText: 'Sí, eliminar y desvincular',
    cancelButtonText: 'Cancelar',
    reverseButtons: true,
  })
  if (!result.isConfirmed) return

  deletingId.value = item.id
  try {
    const { data } = await axios.post('/master-catalog/laboratories/bulk-delete', {
      laboratory_ids: [Number(item.id)],
      protect_generales: true,
    })
    toast.success(data?.message || 'Laboratorio eliminado y productos desvinculados.')
    removeDeletedLocally(data?.data?.deleted_ids || [Number(item.id)])
  } catch (error) {
    console.error('Error al eliminar laboratorio:', error)
    toast.error(error.response?.data?.message || 'Error al eliminar el laboratorio.')
  } finally {
    deletingId.value = null
  }
}

const cancelSelectionMode = () => {
  isSelectionMode.value = false
  selectedIds.value = []
}

const handleBulkDeleteClick = () => {
  if (!isSelectionMode.value) {
    isSelectionMode.value = true
    return
  }

  deleteSelected()
}

const deleteSelected = async () => {
  if (!selectedIds.value.length) return

  const count = selectedIds.value.length
  const prods = selectedProductsCount.value
  const result = await Swal.fire({
    title: `¿Eliminar ${count} laboratorio(s) seleccionados?`,
    text: `Se eliminarán ${count} laboratorio(s) en Master y sucursales, y ${prods} producto(s) en Master pasarán a quedar sin laboratorio asignado.`,
    icon: 'warning',
    showCancelButton: true,
    confirmButtonText: 'Sí, eliminar y desvincular',
    cancelButtonText: 'Cancelar',
    reverseButtons: true,
  })
  if (!result.isConfirmed) return

  deleting.value = true
  try {
    const { data } = await axios.post('/master-catalog/laboratories/bulk-delete', {
      laboratory_ids: selectedIds.value.map(Number),
      protect_generales: true,
    })
    toast.success(data?.message || 'Laboratorios eliminados y productos desvinculados.')
    removeDeletedLocally(data?.data?.deleted_ids || selectedIds.value)
    if (selectedIds.value.length === 0) {
      isSelectionMode.value = false
    }
  } catch (error) {
    console.error('Error al eliminar laboratorios seleccionados:', error)
    toast.error(error.response?.data?.message || 'Error al eliminar los laboratorios seleccionados.')
  } finally {
    deleting.value = false
  }
}

const getScoreColor = score => {
  if (score >= 6) return 'error'
  if (score >= 3) return 'warning'
  return 'info'
}

watch(dialogVisible, isOpen => {
  if (isOpen) {
    hasPendingRefresh.value = false
    runAnalysis()
  } else if (hasPendingRefresh.value) {
    emit('changed')
    hasPendingRefresh.value = false
  }
})
</script>

<template>
  <VDialog
    v-model="dialogVisible"
    max-width="1180"
    scrollable
  >
    <VCard>
      <VCardTitle class="d-flex align-center justify-space-between py-4 px-6">
        <div class="d-flex align-center ga-2">
          <VIcon
            icon="tabler-alert-triangle"
            color="warning"
            size="24"
          />
          <div>
            <div class="text-h6">
              Analizar laboratorios con nombres largos
            </div>
            <div class="text-caption text-medium-emphasis">
              Detecta registros que probablemente son nombres de productos. Al eliminarlos, sus productos pasan a quedar sin laboratorio.
            </div>
          </div>
        </div>
        <IconBtn
          icon="tabler-x"
          size="small"
          @click="dialogVisible = false"
        />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-6">
        <!-- Filtros de análisis -->
        <VRow class="mb-4" align="center">
          <VCol
            cols="12"
            sm="4"
            md="3"
          >
            <VTextField
              v-model.number="minLength"
              label="Longitud mínima (caracteres)"
              type="number"
              min="10"
              max="200"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol
            cols="12"
            sm="4"
            md="2"
          >
            <VTextField
              v-model.number="minWords"
              label="Mínimo de palabras"
              type="number"
              min="1"
              max="15"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol
            cols="12"
            sm="4"
            md="2"
          >
            <VBtn
              color="primary"
              block
              prepend-icon="tabler-search"
              :loading="loading"
              :disabled="loading || deleting"
              @click="runAnalysis"
            >
              Analizar
            </VBtn>
          </VCol>
          <VCol
            cols="12"
            md="5"
          >
            <VTextField
              v-model="search"
              label="Filtrar resultados por nombre o producto..."
              prepend-inner-icon="tabler-filter"
              density="compact"
              clearable
              hide-details
            />
          </VCol>
        </VRow>

        <!-- Resumen -->
        <div
          v-if="analysis"
          class="d-flex align-center flex-wrap ga-2 mb-4"
        >
          <VChip
            size="small"
            variant="tonal"
            color="secondary"
          >
            Total en Master: {{ totalLabs }}
          </VChip>
          <VChip
            size="small"
            variant="tonal"
            color="warning"
          >
            Encontrados: {{ totalFound }}
          </VChip>
          <VChip
            size="small"
            variant="tonal"
            color="info"
          >
            Productos afectados: {{ totalProductsAffected }}
          </VChip>
          <VChip
            v-if="selectedIds.length > 0"
            size="small"
            variant="flat"
            color="error"
          >
            Seleccionados: {{ selectedIds.length }} ({{ selectedProductsCount }} prod.)
          </VChip>
        </div>

        <VDataTable
          v-model="selectedIds"
          :headers="headers"
          :items="filteredItems"
          :loading="loading"
          item-value="id"
          :show-select="isSelectionMode"
          density="compact"
          :items-per-page="15"
          class="elevation-0 border rounded"
        >
          <template #item.name="{ item }">
            <div class="py-1">
              <div class="font-weight-medium">
                {{ item.name }}
              </div>
              <div class="d-flex align-center ga-2 mt-1">
                <VChip
                  size="x-small"
                  variant="outlined"
                  color="secondary"
                >
                  ID #{{ item.id }}
                </VChip>
                <VChip
                  size="x-small"
                  variant="tonal"
                  :color="getScoreColor(item.suspect_score)"
                >
                  {{ item.name_length }} caracteres · {{ item.word_count }} palabra(s)
                </VChip>
              </div>
            </div>
          </template>

          <template #item.reasons="{ item }">
            <div class="d-flex flex-wrap ga-1 py-1">
              <VChip
                v-for="reason in item.reasons"
                :key="reason"
                size="x-small"
                variant="tonal"
                :color="getScoreColor(item.suspect_score)"
              >
                {{ reason }}
              </VChip>
            </div>
          </template>

          <template #item.products_count="{ item }">
            <VChip
              :color="item.products_count > 0 ? 'primary' : 'secondary'"
              size="small"
              variant="tonal"
              label
            >
              {{ item.products_count }}
            </VChip>
          </template>

          <template #item.sample_products="{ item }">
            <div
              v-if="item.sample_products?.length"
              class="text-caption py-1"
            >
              <div
                v-for="(prod, idx) in item.sample_products"
                :key="idx"
                class="text-truncate"
              >
                • {{ prod }}
              </div>
            </div>
            <span
              v-else
              class="text-caption text-medium-emphasis"
            >
              Sin productos en Master
            </span>
          </template>

          <template #item.actions="{ item }">
            <IconBtn
              color="error"
              size="small"
              :loading="deletingId === item.id"
              :disabled="deleting || (deletingId !== null && deletingId !== item.id)"
              @click="deleteSingle(item)"
            >
              <VIcon
                icon="tabler-trash"
                size="18"
              />
              <VTooltip
                activator="parent"
                location="top"
              >
                Eliminar y desvincular productos
              </VTooltip>
            </IconBtn>
          </template>

          <template #no-data>
            <AppEmptyState
              title="No se encontraron laboratorios sospechosos"
              message="Prueba reduciendo la longitud mínima o el mínimo de palabras y vuelve a analizar."
              icon="tabler-check"
            />
          </template>
        </VDataTable>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 justify-space-between flex-wrap ga-2">
        <VBtn
          variant="outlined"
          color="secondary"
          :disabled="deleting"
          @click="dialogVisible = false"
        >
          Cerrar
        </VBtn>
        <div class="d-flex align-center flex-wrap ga-2">
          <VBtn
            v-if="isSelectionMode"
            variant="text"
            color="secondary"
            :disabled="deleting"
            @click="cancelSelectionMode"
          >
            Cancelar selección
          </VBtn>
          <VBtn
            color="error"
            :variant="isSelectionMode ? 'flat' : 'outlined'"
            prepend-icon="tabler-trash"
            :loading="deleting"
            :disabled="deleting || loading || filteredItems.length === 0 || (isSelectionMode && selectedIds.length === 0)"
            @click="handleBulkDeleteClick"
          >
            {{
              isSelectionMode
                ? `Eliminar seleccionados (${selectedIds.length}) y desvincular productos`
                : 'Eliminar seleccionados'
            }}
          </VBtn>
        </div>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
