<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import axios from '@/plugins/axios'

const loading = ref(false)
const submitting = ref(false)
const bulkSubmitting = ref(false)
const items = ref([])
const selectedIds = ref([])

const filters = reactive({
  status: 'pending',
  origin: 'all',
  quality: 'all',
  q: '',
  page: 1,
  perPage: 20,
})

const meta = reactive({
  current_page: 1,
  last_page: 1,
  per_page: 20,
  total: 0,
})

const snackbar = reactive({
  show: false,
  text: '',
  color: 'success',
})

const reviewDialog = reactive({
  show: false,
  mode: 'approve',
  item: null,
  reviewNotes: '',
  editedChanges: {},
})

const fieldLabels = {
  name: 'Nombre oficial',
  barcode: 'Código de barras',
  active_ingredient: 'Principio activo',
  laboratory_id: 'Laboratorio (ID)',
  category_id: 'Categoría (ID)',
  origin_id: 'Origen (ID)',
  presentation: 'Presentación',
  unit_of_measure: 'Unidad de medida',
  photo_url: 'URL de imagen',
}

const statusOptions = [
  { title: 'Pendientes', value: 'pending' },
  { title: 'Aprobadas', value: 'approved' },
  { title: 'Rechazadas', value: 'rejected' },
  { title: 'Todas', value: 'all' },
]

const originOptions = [
  { title: 'Todos los orígenes', value: 'all' },
  { title: 'Normalizador Automático', value: 'normalizer' },
  { title: 'Tenants', value: 'tenants' },
]

const qualityOptions = [
  { title: 'Todas las calidades', value: 'all' },
  { title: 'Listas (alta confianza, sin alertas)', value: 'clean' },
  { title: 'Con alertas / revisión manual', value: 'alerts' },
]

const bulkRejectDialog = reactive({
  show: false,
  notes: '',
})

const headers = [
  { title: 'ID', key: 'id', sortable: false },
  { title: 'Tenant', key: 'tenant_id', sortable: false },
  { title: 'Barcode / Ref', key: 'barcode', sortable: false },
  { title: 'Cambios propuestos', key: 'proposed_changes', sortable: false },
  { title: 'Estado', key: 'status', sortable: false },
  { title: 'Solicitante', key: 'requested_by_name', sortable: false },
  { title: 'Acciones', key: 'actions', sortable: false, align: 'end' },
]

const reviewDialogTitle = computed(() =>
  reviewDialog.mode === 'approve'
    ? 'Aprobar / Editar solicitud de cambio'
    : 'Rechazar solicitud de cambio'
)

const showToast = (text, color = 'success') => {
  snackbar.text = text
  snackbar.color = color
  snackbar.show = true
}

const formatDate = value => {
  if (!value) return '—'
  return new Date(value).toLocaleString('es-VE')
}

const formatFieldValue = (item, key, value) => {
  if (value === null || value === undefined || value === '') return '—'
  if (key === 'laboratory_id') {
    const label = item?.laboratory_labels?.[String(value)]
    return label ? `${label} (#${value})` : `#${value}`
  }
  if (key === 'group_id') {
    const label = item?.group_labels?.[String(value)]
    return label ? `${label} (#${value})` : `#${value}`
  }
  return value
}

const fetchRequests = async () => {
  loading.value = true
  selectedIds.value = []
  try {
    const { data } = await axios.get('/master-catalog/change-requests', {
      params: {
        status: filters.status,
        origin: filters.origin !== 'all' ? filters.origin : undefined,
        quality: filters.quality !== 'all' ? filters.quality : undefined,
        q: filters.q || undefined,
        page: filters.page,
        per_page: filters.perPage,
      },
    })
    items.value = Array.isArray(data?.data) ? data.data : []
    Object.assign(meta, data?.meta || {
      current_page: 1,
      last_page: 1,
      per_page: 20,
      total: 0,
    })
  } catch (error) {
    items.value = []
    showToast(error?.response?.data?.message || 'Error al cargar solicitudes de cambio.', 'error')
  } finally {
    loading.value = false
  }
}

const openApproveDialog = item => {
  reviewDialog.mode = 'approve'
  reviewDialog.item = item
  reviewDialog.reviewNotes = ''
  reviewDialog.editedChanges = { ...(item.proposed_changes || {}) }
  reviewDialog.show = true
}

const openRejectDialog = item => {
  reviewDialog.mode = 'reject'
  reviewDialog.item = item
  reviewDialog.reviewNotes = ''
  reviewDialog.editedChanges = {}
  reviewDialog.show = true
}

const submitReview = async () => {
  if (!reviewDialog.item || submitting.value) return
  if (reviewDialog.mode === 'reject' && !reviewDialog.reviewNotes.trim()) {
    showToast('Debes indicar el motivo del rechazo.', 'warning')
    return
  }

  submitting.value = true
  try {
    if (reviewDialog.mode === 'approve') {
      await axios.post(`/master-catalog/change-requests/${reviewDialog.item.id}/approve`, {
        edited_changes: reviewDialog.editedChanges,
        review_notes: reviewDialog.reviewNotes || null,
      })
      showToast('Solicitud aprobada y propagación encolada.')
    } else {
      await axios.post(`/master-catalog/change-requests/${reviewDialog.item.id}/reject`, {
        review_notes: reviewDialog.reviewNotes,
      })
      showToast('Solicitud rechazada.')
    }
    reviewDialog.show = false
    await fetchRequests()
  } catch (error) {
    showToast(error?.response?.data?.message || 'No se pudo procesar la solicitud.', 'error')
  } finally {
    submitting.value = false
  }
}

const onSearch = () => {
  filters.page = 1
  fetchRequests()
}

const onPageChange = page => {
  filters.page = page
  fetchRequests()
}

const pendingSelectedIds = computed(() =>
  items.value
    .filter(item => selectedIds.value.includes(item.id) && item.status === 'pending')
    .map(item => item.id)
)

const runBulkApprove = async () => {
  if (pendingSelectedIds.value.length === 0 || bulkSubmitting.value) return
  bulkSubmitting.value = true
  try {
    const { data } = await axios.post('/master-catalog/change-requests/bulk-approve', {
      ids: pendingSelectedIds.value,
    })
    showToast(data?.message || 'Solicitudes aprobadas en lote.')
    await fetchRequests()
  } catch (error) {
    showToast(error?.response?.data?.message || 'Error en aprobación masiva.', 'error')
  } finally {
    bulkSubmitting.value = false
  }
}

const runBulkReject = async () => {
  if (pendingSelectedIds.value.length === 0 || bulkSubmitting.value) return
  if (!bulkRejectDialog.notes.trim()) {
    showToast('Debes indicar el motivo del rechazo masivo.', 'warning')
    return
  }
  bulkSubmitting.value = true
  try {
    const { data } = await axios.post('/master-catalog/change-requests/bulk-reject', {
      ids: pendingSelectedIds.value,
      review_notes: bulkRejectDialog.notes,
    })
    bulkRejectDialog.show = false
    bulkRejectDialog.notes = ''
    showToast(data?.message || 'Solicitudes rechazadas en lote.')
    await fetchRequests()
  } catch (error) {
    showToast(error?.response?.data?.message || 'Error en rechazo masivo.', 'error')
  } finally {
    bulkSubmitting.value = false
  }
}

onMounted(() => {
  fetchRequests()
})
</script>

<template>
  <div>
    <v-card>
      <v-card-title class="d-flex align-center justify-space-between flex-wrap gap-3">
        <div>
          <h1 class="text-h5 font-weight-bold">
            Solicitudes de cambio al Catálogo Maestro
          </h1>
          <div class="text-body-2 text-medium-emphasis">
            Revisión y aprobación de cambios propuestos por los tenants sobre nombres y ficha maestra.
          </div>
        </div>
        <v-btn
          color="primary"
          variant="outlined"
          :loading="loading"
          @click="fetchRequests"
        >
          Actualizar
        </v-btn>
      </v-card-title>

      <v-card-text>
        <v-row class="mb-2">
          <v-col
            cols="12"
            sm="6"
            md="2"
          >
            <v-select
              v-model="filters.status"
              :items="statusOptions"
              label="Estado"
              density="compact"
              hide-details
              @update:model-value="onSearch"
            />
          </v-col>
          <v-col
            cols="12"
            sm="6"
            md="3"
          >
            <v-select
              v-model="filters.origin"
              :items="originOptions"
              label="Origen"
              density="compact"
              hide-details
              @update:model-value="onSearch"
            />
          </v-col>
          <v-col
            cols="12"
            sm="6"
            md="3"
          >
            <v-select
              v-model="filters.quality"
              :items="qualityOptions"
              label="Calidad"
              density="compact"
              hide-details
              @update:model-value="onSearch"
            />
          </v-col>
          <v-col
            cols="12"
            sm="6"
            md="3"
          >
            <v-text-field
              v-model="filters.q"
              label="Buscar por barcode, tenant o motivo"
              density="compact"
              clearable
              hide-details
              @keyup.enter="onSearch"
              @click:clear="onSearch"
            />
          </v-col>
          <v-col
            cols="12"
            md="1"
            class="d-flex align-center justify-end"
          >
            <v-btn
              color="primary"
              :loading="loading"
              @click="onSearch"
            >
              Filtrar
            </v-btn>
          </v-col>
        </v-row>

        <div
          v-if="pendingSelectedIds.length > 0"
          class="d-flex align-center justify-space-between flex-wrap gap-2 mb-3 pa-2 rounded border"
        >
          <span class="text-body-2 font-weight-medium">
            {{ pendingSelectedIds.length }} solicitud(es) pendiente(s) seleccionada(s)
          </span>
          <div class="d-flex gap-2">
            <v-btn
              color="primary"
              size="small"
              :loading="bulkSubmitting"
              :disabled="bulkSubmitting"
              @click="runBulkApprove"
            >
              Aprobar seleccionadas
            </v-btn>
            <v-btn
              color="error"
              variant="outlined"
              size="small"
              :disabled="bulkSubmitting"
              @click="bulkRejectDialog.show = true"
            >
              Rechazar seleccionadas
            </v-btn>
          </div>
        </div>

        <v-skeleton-loader
          v-if="loading && items.length === 0"
          type="table"
        />

        <v-data-table
          v-else
          v-model="selectedIds"
          show-select
          item-value="id"
          :headers="headers"
          :items="items"
          :loading="loading"
          :items-per-page="-1"
          hide-default-footer
          no-data-text="No hay solicitudes de cambio con los filtros seleccionados."
        >
          <template #item.tenant_id="{ item }">
            <span>{{ item.tenant_id || 'Central' }}</span>
          </template>

          <template #item.barcode="{ item }">
            <div class="font-weight-medium">
              {{ item.barcode || 'Sin barcode' }}
            </div>
            <div class="text-caption text-medium-emphasis">
              Master ID: {{ item.master_product_id || 'Pendiente' }}
            </div>
          </template>

          <template #item.proposed_changes="{ item }">
            <div
              v-for="(value, key) in item.proposed_changes"
              :key="key"
              class="text-caption mb-1"
            >
              <strong>{{ fieldLabels[key] || key }}:</strong>
              <span class="text-medium-emphasis text-decoration-line-through ms-1">
                {{ formatFieldValue(item, key, item.previous_values?.[key]) }}
              </span>
              <span class="ms-1">→</span>
              <span class="text-primary font-weight-medium ms-1">{{ formatFieldValue(item, key, value) }}</span>
            </div>
            <div
              v-if="item.reason"
              class="text-caption text-medium-emphasis"
            >
              Motivo: {{ item.reason }}
            </div>
          </template>

          <template #item.status="{ item }">
            <v-chip
              :color="item.status_color"
              size="small"
              variant="tonal"
            >
              {{ item.status_label }}
            </v-chip>
          </template>

          <template #item.requested_by_name="{ item }">
            <div>{{ item.requested_by_name || 'Sistema' }}</div>
            <div class="text-caption text-medium-emphasis">
              {{ formatDate(item.created_at) }}
            </div>
          </template>

          <template #item.actions="{ item }">
            <div
              v-if="item.status === 'pending'"
              class="d-flex justify-end gap-2"
            >
              <v-btn
                color="primary"
                size="small"
                @click="openApproveDialog(item)"
              >
                Aprobar / Editar
              </v-btn>
              <v-btn
                color="error"
                variant="outlined"
                size="small"
                @click="openRejectDialog(item)"
              >
                Rechazar
              </v-btn>
            </div>
            <div
              v-else
              class="text-caption text-medium-emphasis text-end"
            >
              {{ item.reviewed_by_name || 'Admin' }}
              <br>
              {{ formatDate(item.reviewed_at) }}
            </div>
          </template>
        </v-data-table>

        <div
          v-if="meta.last_page > 1"
          class="d-flex justify-center mt-4"
        >
          <v-pagination
            v-model="filters.page"
            :length="meta.last_page"
            :total-visible="7"
            @update:model-value="onPageChange"
          />
        </div>
      </v-card-text>
    </v-card>

    <v-dialog
      v-model="reviewDialog.show"
      max-width="640"
      persistent
    >
      <v-card>
        <v-card-title>{{ reviewDialogTitle }}</v-card-title>
        <v-card-text>
          <template v-if="reviewDialog.mode === 'approve'">
            <p class="text-body-2 text-medium-emphasis mb-4">
              Puedes ajustar los valores antes de aprobar. Al aprobar, se actualizará el diccionario global oficial,
              se protegerá el nombre ante estandarización automática y se encolará la réplica hacia los tenants vinculados.
            </p>
            <div
              v-for="(_, key) in reviewDialog.editedChanges"
              :key="key"
              class="mb-3"
            >
              <v-text-field
                v-model="reviewDialog.editedChanges[key]"
                :label="fieldLabels[key] || key"
                :hint="`Anterior: ${reviewDialog.item?.previous_values?.[key] ?? '—'}`"
                persistent-hint
                density="compact"
              />
            </div>
          </template>

          <v-textarea
            v-model="reviewDialog.reviewNotes"
            :label="reviewDialog.mode === 'reject' ? 'Motivo del rechazo (obligatorio)' : 'Notas de revisión (opcional)'"
            rows="3"
            density="compact"
            class="mt-2"
          />
        </v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn
            variant="text"
            :disabled="submitting"
            @click="reviewDialog.show = false"
          >
            Cancelar
          </v-btn>
          <v-btn
            :color="reviewDialog.mode === 'approve' ? 'primary' : 'error'"
            :loading="submitting"
            :disabled="submitting"
            @click="submitReview"
          >
            {{ reviewDialog.mode === 'approve' ? 'Confirmar aprobación' : 'Confirmar rechazo' }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <v-dialog
      v-model="bulkRejectDialog.show"
      max-width="500"
      persistent
    >
      <v-card>
        <v-card-title>Rechazar {{ pendingSelectedIds.length }} solicitudes</v-card-title>
        <v-card-text>
          <v-textarea
            v-model="bulkRejectDialog.notes"
            label="Motivo del rechazo (obligatorio)"
            rows="3"
            density="compact"
          />
        </v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn
            variant="text"
            :disabled="bulkSubmitting"
            @click="bulkRejectDialog.show = false"
          >
            Cancelar
          </v-btn>
          <v-btn
            color="error"
            :loading="bulkSubmitting"
            :disabled="bulkSubmitting"
            @click="runBulkReject"
          >
            Confirmar rechazo
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <v-snackbar
      v-model="snackbar.show"
      :color="snackbar.color"
      timeout="4000"
    >
      {{ snackbar.text }}
    </v-snackbar>
  </div>
</template>
