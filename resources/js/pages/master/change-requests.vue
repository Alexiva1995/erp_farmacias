<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import axios from '@/plugins/axios'

const loading = ref(false)
const submitting = ref(false)
const bulkSubmitting = ref(false)
const regenerating = ref(false)
const items = ref([])
const selectedIds = ref([])
const laboratories = ref([])
const groups = ref([])
const tenants = ref([])

const filters = reactive({
  status: 'pending',
  origin: 'all',
  quality: 'all',
  productTenantId: null,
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
  creatingLab: false,
  newLaboratoryName: '',
  creatingGroup: false,
  newGroupName: '',
})

const coreFields = ['name', 'active_ingredient', 'laboratory_id', 'group_id']

const fieldLabels = {
  name: 'Nombre oficial',
  barcode: 'Código de barras',
  active_ingredient: 'Principio activo',
  laboratory_id: 'Laboratorio',
  group_id: 'Grupo de equivalencia',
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
      || laboratories.value.find(l => l.id === Number(value))?.name
    return label || `#${value}`
  }
  if (key === 'group_id') {
    const label = item?.group_labels?.[String(value)]
      || groups.value.find(g => g.id === Number(value))?.name
    return label || `#${value}`
  }
  return value
}

const extraEditedKeys = computed(() =>
  Object.keys(reviewDialog.editedChanges || {}).filter(key => !coreFields.includes(key))
)

const selectedProductTenant = computed(() =>
  tenants.value.find(t => t.id === filters.productTenantId) || null
)

const clearProductTenantFilter = () => {
  filters.productTenantId = null
  onSearch()
}

const fetchCatalogLookups = async () => {
  try {
    const [labsRes, groupsRes, tenantsRes] = await Promise.all([
      axios.get('/master-catalog/laboratories/all'),
      axios.get('/master-catalog/change-requests/groups/all'),
      axios.get('/master-catalog/change-requests/tenants/all'),
    ])
    const rawLabs = labsRes?.data?.data ?? labsRes?.data ?? []
    laboratories.value = Array.isArray(rawLabs)
      ? rawLabs.map(l => ({ id: Number(l.id), name: String(l.name) }))
      : []

    const rawGroups = groupsRes?.data?.data ?? groupsRes?.data ?? []
    groups.value = Array.isArray(rawGroups)
      ? rawGroups.map(g => ({ id: Number(g.id), name: String(g.name) }))
      : []

    const rawTenants = tenantsRes?.data?.data ?? tenantsRes?.data ?? []
    tenants.value = Array.isArray(rawTenants)
      ? rawTenants.map(t => ({
        id: String(t.id),
        company_name: String(t.company_name || t.id),
        domain: t.domain ? String(t.domain) : null,
        is_demo: Boolean(t.is_demo),
        label: String(t.label || t.company_name || t.id),
      }))
      : []
  } catch {
    // Los selectores siguen funcionando con los datos ya cargados
  }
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
        product_tenant_id: filters.productTenantId || undefined,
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

const normalizeGroupCompare = value =>
  String(value || '')
    .trim()
    .toUpperCase()
    .replace(/\s+/g, ' ')

const openApproveDialog = item => {
  const current = item.current_product || {}
  const proposed = item.proposed_changes || {}
  const suggestedName = String(item.suggested_group_name || '').trim()

  let resolvedGroupId = proposed.group_id ?? current.group_id ?? null
  let shouldCreateGroup = false

  // Si aún no hay grupo asignado pero existe coincidencia en grupos existentes o un nombre sugerido
  if (!resolvedGroupId && item.suggested_group_id) {
    resolvedGroupId = Number(item.suggested_group_id)
  } else if (!resolvedGroupId && suggestedName) {
    const normalizedSuggested = normalizeGroupCompare(suggestedName)
    const matchedGroup = groups.value.find(
      group => normalizeGroupCompare(group.name) === normalizedSuggested
    )

    if (matchedGroup) {
      resolvedGroupId = matchedGroup.id
    } else {
      shouldCreateGroup = true
    }
  }

  reviewDialog.mode = 'approve'
  reviewDialog.item = item
  reviewDialog.reviewNotes = ''
  reviewDialog.creatingLab = false
  reviewDialog.newLaboratoryName = ''
  reviewDialog.creatingGroup = shouldCreateGroup
  reviewDialog.newGroupName = suggestedName
  reviewDialog.editedChanges = {
    ...proposed,
    name: proposed.name ?? current.name ?? '',
    active_ingredient: proposed.active_ingredient ?? current.active_ingredient ?? '',
    laboratory_id: proposed.laboratory_id ?? current.laboratory_id ?? null,
    group_id: resolvedGroupId,
  }
  reviewDialog.show = true
}

const openRejectDialog = item => {
  reviewDialog.mode = 'reject'
  reviewDialog.item = item
  reviewDialog.reviewNotes = ''
  reviewDialog.editedChanges = {}
  reviewDialog.creatingLab = false
  reviewDialog.newLaboratoryName = ''
  reviewDialog.creatingGroup = false
  reviewDialog.newGroupName = ''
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
      const payloadChanges = { ...reviewDialog.editedChanges }
      if (payloadChanges.active_ingredient === '') {
        payloadChanges.active_ingredient = null
      }

      const body = {
        edited_changes: payloadChanges,
        review_notes: reviewDialog.reviewNotes || null,
      }

      if (reviewDialog.creatingLab && reviewDialog.newLaboratoryName.trim()) {
        body.new_laboratory_name = reviewDialog.newLaboratoryName.trim()
      }
      if (reviewDialog.creatingGroup && reviewDialog.newGroupName.trim()) {
        body.new_group_name = reviewDialog.newGroupName.trim()
      }

      await axios.post(`/master-catalog/change-requests/${reviewDialog.item.id}/approve`, body)
      showToast('Solicitud aprobada y propagación encolada.')
      if (body.new_laboratory_name || body.new_group_name) {
        await fetchCatalogLookups()
      }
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

const runRegenerate = async (ids = []) => {
  if (regenerating.value) return
  regenerating.value = true
  try {
    const { data } = await axios.post('/master-catalog/change-requests/regenerate', {
      ids,
      use_ai: true,
    })
    showToast(data?.message || 'Solicitudes regeneradas con las nuevas reglas.')
    await fetchRequests()
  } catch (error) {
    showToast(error?.response?.data?.message || 'Error al regenerar solicitudes.', 'error')
  } finally {
    regenerating.value = false
  }
}

onMounted(() => {
  fetchCatalogLookups()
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
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-btn
            color="secondary"
            variant="outlined"
            prepend-icon="tabler-sparkles"
            :loading="regenerating"
            :disabled="regenerating || loading"
            @click="runRegenerate(pendingSelectedIds)"
          >
            {{ pendingSelectedIds.length > 0 ? `Regenerar seleccionadas (${pendingSelectedIds.length})` : 'Regenerar pendientes' }}
          </v-btn>
          <v-btn
            color="primary"
            variant="outlined"
            :loading="loading"
            @click="fetchRequests"
          >
            Actualizar
          </v-btn>
        </div>
      </v-card-title>

      <v-card-text>
        <v-row
          class="mb-2"
          dense
        >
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
            md="4"
          >
            <v-autocomplete
              v-model="filters.productTenantId"
              :items="tenants"
              item-title="label"
              item-value="id"
              label="Productos activos en tenant"
              placeholder="Todos los tenants"
              density="compact"
              clearable
              hide-details
              no-data-text="No se encontraron tenants."
              @update:model-value="onSearch"
            />
          </v-col>
          <v-col
            cols="12"
            sm="9"
            md="10"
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
            sm="3"
            md="2"
            class="d-flex align-center justify-end"
          >
            <v-btn
              color="primary"
              block
              :loading="loading"
              @click="onSearch"
            >
              Filtrar
            </v-btn>
          </v-col>
        </v-row>

        <div
          v-if="selectedProductTenant"
          class="d-flex align-center justify-space-between flex-wrap gap-2 mb-3 px-3 py-2 rounded border bg-surface"
        >
          <span class="text-body-2 text-medium-emphasis">
            Mostrando únicamente solicitudes cuyos productos existen, no están borrados y no están en cuarentena en
            <strong class="text-high-emphasis">{{ selectedProductTenant.label }}</strong>.
          </span>
          <v-btn
            variant="text"
            size="small"
            @click="clearProductTenantFilter"
          >
            Quitar filtro
          </v-btn>
        </div>

        <div
          v-if="pendingSelectedIds.length > 0"
          class="d-flex align-center justify-space-between flex-wrap gap-2 mb-3 pa-2 rounded border"
        >
          <span class="text-body-2 font-weight-medium">
            {{ pendingSelectedIds.length }} solicitud(es) pendiente(s) seleccionada(s)
          </span>
          <div class="d-flex gap-2">
            <v-btn
              color="secondary"
              variant="outlined"
              size="small"
              :loading="regenerating"
              :disabled="regenerating || bulkSubmitting"
              @click="runRegenerate(pendingSelectedIds)"
            >
              Regenerar seleccionadas
            </v-btn>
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
      max-width="700"
      persistent
    >
      <v-card>
        <v-card-title>{{ reviewDialogTitle }}</v-card-title>
        <v-card-text>
          <template v-if="reviewDialog.mode === 'approve'">
            <p class="text-body-2 text-medium-emphasis mb-4">
              Puedes editar nombre oficial, principio activo, laboratorio y grupo de equivalencia antes de aprobar.
              Al confirmar, se actualizará el catálogo maestro y se encolará la réplica hacia los tenants vinculados.
            </p>

            <v-text-field
              v-model="reviewDialog.editedChanges.name"
              label="Nombre oficial"
              :hint="`Anterior: ${reviewDialog.item?.previous_values?.name ?? reviewDialog.item?.current_product?.name ?? '—'}`"
              persistent-hint
              density="compact"
              variant="outlined"
              class="mb-3"
            />

            <v-text-field
              v-model="reviewDialog.editedChanges.active_ingredient"
              label="Principio activo (mayúsculas sin tildes)"
              :hint="`Actual: ${reviewDialog.item?.current_product?.active_ingredient || 'Sin definir'}`"
              persistent-hint
              density="compact"
              variant="outlined"
              class="mb-3"
            />

            <div class="mb-3">
              <div class="d-flex align-center justify-space-between mb-1">
                <span class="text-caption text-medium-emphasis">
                  Laboratorio actual: <strong>{{ reviewDialog.item?.current_product?.laboratory_name || 'Sin asignar' }}</strong>
                </span>
                <v-btn
                  variant="text"
                  size="x-small"
                  color="primary"
                  @click="reviewDialog.creatingLab = !reviewDialog.creatingLab"
                >
                  {{ reviewDialog.creatingLab ? 'Elegir existente' : '+ Crear laboratorio nuevo' }}
                </v-btn>
              </div>
              <v-text-field
                v-if="reviewDialog.creatingLab"
                v-model="reviewDialog.newLaboratoryName"
                label="Nombre del nuevo laboratorio"
                placeholder="Ej: PHAMETIQUE"
                density="compact"
                variant="outlined"
                hide-details
              />
              <v-autocomplete
                v-else
                v-model="reviewDialog.editedChanges.laboratory_id"
                :items="laboratories"
                item-title="name"
                item-value="id"
                label="Laboratorio"
                clearable
                density="compact"
                variant="outlined"
                hide-details
              />
            </div>

            <div class="mb-3">
              <div class="d-flex align-center justify-space-between mb-1">
                <span class="text-caption text-medium-emphasis">
                  Grupo actual: <strong>{{ reviewDialog.item?.current_product?.group_name || 'Sin grupo' }}</strong>
                  <template v-if="reviewDialog.item?.suggested_group_name && !reviewDialog.editedChanges.group_id">
                    · Sugerido: <strong class="text-primary">{{ reviewDialog.item.suggested_group_name }}</strong>
                  </template>
                </span>
                <v-btn
                  variant="text"
                  size="x-small"
                  color="primary"
                  @click="reviewDialog.creatingGroup = !reviewDialog.creatingGroup"
                >
                  {{ reviewDialog.creatingGroup ? 'Elegir existente' : '+ Crear grupo nuevo' }}
                </v-btn>
              </div>
              <v-text-field
                v-if="reviewDialog.creatingGroup"
                v-model="reviewDialog.newGroupName"
                label="Nombre del nuevo grupo de equivalencia"
                placeholder="Ej: TERBINAFINA 1% CREM"
                density="compact"
                variant="outlined"
                hide-details
              />
              <v-autocomplete
                v-else
                v-model="reviewDialog.editedChanges.group_id"
                :items="groups"
                item-title="name"
                item-value="id"
                label="Grupo de equivalencia"
                clearable
                density="compact"
                variant="outlined"
                hide-details
              />
            </div>

            <div
              v-for="key in extraEditedKeys"
              :key="key"
              class="mb-3"
            >
              <v-text-field
                v-model="reviewDialog.editedChanges[key]"
                :label="fieldLabels[key] || key"
                :hint="`Anterior: ${formatFieldValue(reviewDialog.item, key, reviewDialog.item?.previous_values?.[key])}`"
                persistent-hint
                density="compact"
                variant="outlined"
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
