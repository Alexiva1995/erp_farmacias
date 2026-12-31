<script setup>
import { ref, reactive, computed, onMounted, onUnmounted } from 'vue'
import axios from '@/plugins/axios'
import AppFilterBase from '@/components/AppFilterBase.vue'

const loading = ref(false)
const submitting = ref(false)
const bulkSubmitting = ref(false)
const regenerating = ref(false)
const reanalyzingSingle = ref(false)
const items = ref([])
const selectedIds = ref([])
const laboratories = ref([])
const groups = ref([])
const origins = ref([])
const tenants = ref([])
const copiedId = ref(null)
let copyTimer = null
let searchDebounceTimer = null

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

// Side-Drawer derecho para aprobación/edición (cerrado por defecto)
const approveDrawer = reactive({
  show: false,
  item: null,
  reviewNotes: '',
  editedChanges: {},
  creatingLab: false,
  newLaboratoryName: '',
  creatingGroup: false,
  newGroupName: '',
})

// Modal centrado exclusivo para rechazo individual
const rejectDialog = reactive({
  show: false,
  item: null,
  reviewNotes: '',
})

const bulkRejectDialog = reactive({
  show: false,
  notes: '',
})

const coreFields = ['name', 'active_ingredient', 'laboratory_id', 'group_id']

const fieldLabels = {
  name: 'Nombre oficial',
  barcode: 'Código de barras',
  active_ingredient: 'Principio activo',
  laboratory_id: 'Laboratorio',
  group_id: 'Grupo de equivalencia',
  category_id: 'Categoría (ID)',
  origin_id: 'Origen',
  presentation: 'Presentación',
  unit_of_measure: 'Unidad de medida',
  photo_url: 'URL de imagen',
}

const originOptions = [
  { title: 'Todos los orígenes', value: 'all' },
  { title: 'Normalizador automático', value: 'normalizer' },
  { title: 'Tenants', value: 'tenants' },
]

const qualityOptions = [
  { title: 'Todas las calidades', value: 'all' },
  { title: 'Alta confianza (sin alertas)', value: 'clean' },
  { title: 'Con alertas / revisión manual', value: 'alerts' },
]

const headers = [
  {
    title: 'ID',
    key: 'id',
    sortable: false,
    width: '1%',
    cellProps: { class: 'col-compact-fit' },
    headerProps: { class: 'col-compact-fit' },
  },
  {
    title: 'Tenant',
    key: 'tenant_id',
    sortable: false,
    width: '1%',
    cellProps: { class: 'col-compact-fit' },
    headerProps: { class: 'col-compact-fit' },
  },
  {
    title: 'Cambios propuestos',
    key: 'proposed_changes',
    sortable: false,
    cellProps: { class: 'col-changes-fluid' },
    headerProps: { class: 'col-changes-fluid' },
  },
  {
    title: 'Estado',
    key: 'status',
    sortable: false,
    align: 'center',
    width: '1%',
    cellProps: { class: 'col-compact-fit' },
    headerProps: { class: 'col-compact-fit' },
  },
  {
    title: 'Solicitante',
    key: 'requested_by_name',
    sortable: false,
    width: '1%',
    cellProps: { class: 'col-compact-fit' },
    headerProps: { class: 'col-compact-fit' },
  },
  {
    title: 'Acciones',
    key: 'actions',
    sortable: false,
    align: 'end',
    width: '1%',
    cellProps: { class: 'col-compact-fit col-actions-sticky' },
    headerProps: { class: 'col-compact-fit col-actions-sticky' },
  },
]

const showToast = (text, color = 'success') => {
  snackbar.text = text
  snackbar.color = color
  snackbar.show = true
}

const formatDate = value => {
  if (!value) return '—'
  return new Date(value).toLocaleString('es-VE', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

const getStatusColor = status => {
  if (status === 'approved') return 'success'
  if (status === 'rejected') return 'error'
  return 'warning'
}

const copyBarcode = async item => {
  if (!item?.barcode) return
  try {
    if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(String(item.barcode))
    }
    copiedId.value = item.id
    clearTimeout(copyTimer)
    copyTimer = setTimeout(() => {
      copiedId.value = null
    }, 1500)
  } catch {
    showToast('No se pudo copiar el código de barras.', 'error')
  }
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
  if (key === 'origin_id') {
    const label = item?.origin_labels?.[String(value)]
      || origins.value.find(o => o.id === Number(value))?.name
    return label || `#${value}`
  }
  return value
}

const extraEditedKeys = computed(() =>
  Object.keys(approveDrawer.editedChanges || {}).filter(key => !coreFields.includes(key) && key !== 'origin_id')
)

const hasOriginFieldInDrawer = computed(() =>
  Object.prototype.hasOwnProperty.call(approveDrawer.editedChanges || {}, 'origin_id')
)

const selectedProductTenant = computed(() =>
  tenants.value.find(t => t.id === filters.productTenantId) || null
)

const hasAdvancedFilters = computed(() =>
  Boolean(
    filters.origin !== 'all'
    || filters.quality !== 'all'
    || filters.productTenantId
  )
)

const handleSearchInput = value => {
  filters.q = value ?? ''
  clearTimeout(searchDebounceTimer)
  searchDebounceTimer = setTimeout(() => {
    filters.page = 1
    fetchRequests()
  }, 350)
}

const setStatusChip = value => {
  filters.status = value
  onSearch()
}

const toggleOriginNormalizer = () => {
  filters.origin = filters.origin === 'normalizer' ? 'all' : 'normalizer'
  onSearch()
}

const toggleQualityAlerts = () => {
  filters.quality = filters.quality === 'alerts' ? 'all' : 'alerts'
  onSearch()
}

const clearAllFilters = () => {
  clearTimeout(searchDebounceTimer)
  filters.status = 'pending'
  filters.origin = 'all'
  filters.quality = 'all'
  filters.productTenantId = null
  filters.q = ''
  filters.page = 1
  fetchRequests()
}

const pendingSelectedIds = computed(() =>
  items.value
    .filter(item => selectedIds.value.includes(item.id) && item.status === 'pending')
    .map(item => item.id)
)

const drawerSubtitle = computed(() => {
  const item = approveDrawer.item
  if (!item) return ''
  const parts = [`#${item.id}`, item.tenant_id || 'Central']
  if (item.barcode) parts.push(item.barcode)
  return parts.join(' · ')
})

const rejectSubtitle = computed(() => {
  const item = rejectDialog.item
  if (!item) return ''
  const parts = [`#${item.id}`, item.tenant_id || 'Central']
  if (item.barcode) parts.push(item.barcode)
  return parts.join(' · ')
})

const clearProductTenantFilter = () => {
  filters.productTenantId = null
  onSearch()
}

const clearSelection = () => {
  selectedIds.value = []
}

const fetchCatalogLookups = async () => {
  try {
    const [labsRes, groupsRes, originsRes, tenantsRes] = await Promise.all([
      axios.get('/master-catalog/laboratories/all'),
      axios.get('/master-catalog/change-requests/groups/all'),
      axios.get('/master-catalog/change-requests/origins/all'),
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

    const rawOrigins = originsRes?.data?.data ?? originsRes?.data ?? []
    origins.value = Array.isArray(rawOrigins)
      ? rawOrigins.map(o => ({ id: Number(o.id), name: String(o.name) }))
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

const openApproveDrawer = item => {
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

  approveDrawer.item = item
  approveDrawer.reviewNotes = ''
  approveDrawer.creatingLab = false
  approveDrawer.newLaboratoryName = ''
  approveDrawer.creatingGroup = shouldCreateGroup
  approveDrawer.newGroupName = suggestedName
  approveDrawer.editedChanges = {
    ...proposed,
    name: proposed.name ?? current.name ?? '',
    active_ingredient: proposed.active_ingredient ?? current.active_ingredient ?? '',
    laboratory_id: proposed.laboratory_id ?? current.laboratory_id ?? null,
    group_id: resolvedGroupId,
    ...(Object.prototype.hasOwnProperty.call(proposed, 'origin_id')
      ? { origin_id: proposed.origin_id !== null && proposed.origin_id !== '' ? Number(proposed.origin_id) : null }
      : {}),
  }
  approveDrawer.show = true
}

const closeApproveDrawer = () => {
  if (submitting.value) return
  approveDrawer.show = false
}

const openRejectDialog = item => {
  rejectDialog.item = item
  rejectDialog.reviewNotes = ''
  rejectDialog.show = true
}

const submitApprove = async () => {
  if (!approveDrawer.item || submitting.value) return

  submitting.value = true
  try {
    const payloadChanges = { ...approveDrawer.editedChanges }
    if (payloadChanges.active_ingredient === '') {
      payloadChanges.active_ingredient = null
    }

    const body = {
      edited_changes: payloadChanges,
      review_notes: approveDrawer.reviewNotes || null,
    }

    if (approveDrawer.creatingLab && approveDrawer.newLaboratoryName.trim()) {
      body.new_laboratory_name = approveDrawer.newLaboratoryName.trim()
    }
    if (approveDrawer.creatingGroup && approveDrawer.newGroupName.trim()) {
      body.new_group_name = approveDrawer.newGroupName.trim()
    }

    const { data } = await axios.post(`/master-catalog/change-requests/${approveDrawer.item.id}/approve`, body)
    showToast(data?.message || 'Solicitud aprobada y propagación encolada.')
    if (body.new_laboratory_name || body.new_group_name) {
      await fetchCatalogLookups()
    }
    approveDrawer.show = false
    await fetchRequests()
  } catch (error) {
    showToast(error?.response?.data?.message || 'No se pudo aprobar la solicitud.', 'error')
  } finally {
    submitting.value = false
  }
}

const submitReject = async () => {
  if (!rejectDialog.item || submitting.value) return
  if (!rejectDialog.reviewNotes.trim()) {
    showToast('Debes indicar el motivo del rechazo.', 'warning')
    return
  }

  submitting.value = true
  try {
    await axios.post(`/master-catalog/change-requests/${rejectDialog.item.id}/reject`, {
      review_notes: rejectDialog.reviewNotes,
    })
    showToast('Solicitud rechazada.')
    rejectDialog.show = false
    await fetchRequests()
  } catch (error) {
    showToast(error?.response?.data?.message || 'No se pudo rechazar la solicitud.', 'error')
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

const reanalyzeCurrentRequest = async () => {
  const targetId = approveDrawer.item?.id
  if (!targetId || reanalyzingSingle.value || submitting.value) return

  reanalyzingSingle.value = true
  try {
    const { data } = await axios.post('/master-catalog/change-requests/regenerate', {
      ids: [targetId],
      use_ai: true,
    })
    await fetchRequests()
    const refreshed = items.value.find(row => row.id === targetId)
    if (refreshed) {
      openApproveDrawer(refreshed)
      showToast('Propuesta actualizada con IA.')
    } else {
      showToast(data?.message || 'Solicitud reanalizada.')
    }
  } catch (error) {
    showToast(error?.response?.data?.message || 'Error al reanalizar la solicitud con IA.', 'error')
  } finally {
    reanalyzingSingle.value = false
  }
}

onMounted(() => {
  fetchCatalogLookups()
  fetchRequests()
})

onUnmounted(() => {
  clearTimeout(copyTimer)
  clearTimeout(searchDebounceTimer)
})
</script>

<template>
  <div>
    <!-- Barra de herramientas independiente (paridad exacta con AppFilterBase / ProductFilters.vue) -->
    <AppFilterBase
      :search="filters.q"
      :has-advanced-filters="hasAdvancedFilters"
      :show-sort="false"
      :show-export="false"
      :show-add="false"
      :show-advanced="true"
      :quiet-toolbar="true"
      :search-lg-cols="4"
      :search-md-cols="5"
      search-placeholder="Buscar por barcode, tenant o motivo..."
      @update:search="handleSearchInput"
      @clear="clearAllFilters"
    >
      <template #prepend-actions>
        <v-btn
          variant="outlined"
          color="default"
          size="small"
          height="36"
          rounded="pill"
          class="quiet-action-btn text-none"
          prepend-icon="tabler-refresh"
          :loading="loading"
          @click="fetchRequests"
        >
          Actualizar
        </v-btn>
      </template>

      <template #actions-extra>
        <v-divider
          vertical
          class="mx-1 my-1 d-none d-sm-block"
        />
        <v-btn
          color="primary"
          variant="flat"
          size="small"
          height="36"
          rounded="pill"
          class="font-weight-semibold px-4 text-none"
          prepend-icon="tabler-sparkles"
          :loading="regenerating"
          :disabled="regenerating || loading"
          @click="runRegenerate(pendingSelectedIds)"
        >
          {{ pendingSelectedIds.length > 0 ? `Regenerar (${pendingSelectedIds.length})` : 'Regenerar pendientes' }}
        </v-btn>
      </template>

      <template #advanced-filters>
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
            variant="outlined"
            hide-details
            @update:model-value="onSearch"
          />
        </v-col>
        <v-col
          cols="12"
          sm="6"
          md="4"
        >
          <v-select
            v-model="filters.quality"
            :items="qualityOptions"
            label="Calidad"
            density="compact"
            variant="outlined"
            hide-details
            @update:model-value="onSearch"
          />
        </v-col>
        <v-col
          cols="12"
          md="5"
        >
          <v-autocomplete
            v-model="filters.productTenantId"
            :items="tenants"
            item-title="label"
            item-value="id"
            label="Productos activos en tenant"
            placeholder="Todos los tenants"
            density="compact"
            variant="outlined"
            clearable
            hide-details
            no-data-text="No se encontraron tenants."
            @update:model-value="onSearch"
          />
        </v-col>
      </template>
    </AppFilterBase>

    <!-- Fila de chips de filtro rápido (paridad exacta con ProductFilters.vue) -->
    <div class="d-flex flex-wrap align-center gap-2 mb-3">
      <v-chip
        size="small"
        :variant="filters.status === 'pending' ? 'tonal' : 'outlined'"
        :color="filters.status === 'pending' ? 'warning' : undefined"
        class="font-weight-medium cursor-pointer"
        :class="{ 'text-medium-emphasis': filters.status !== 'pending' }"
        @click="setStatusChip('pending')"
      >
        <v-icon
          icon="tabler-clock"
          size="15"
          class="me-1"
        />
        Pendientes
      </v-chip>

      <v-chip
        size="small"
        :variant="filters.status === 'approved' ? 'tonal' : 'outlined'"
        :color="filters.status === 'approved' ? 'success' : undefined"
        class="font-weight-medium cursor-pointer"
        :class="{ 'text-medium-emphasis': filters.status !== 'approved' }"
        @click="setStatusChip('approved')"
      >
        <v-icon
          icon="tabler-circle-check"
          size="15"
          class="me-1"
        />
        Aprobadas
      </v-chip>

      <v-chip
        size="small"
        :variant="filters.status === 'rejected' ? 'tonal' : 'outlined'"
        :color="filters.status === 'rejected' ? 'error' : undefined"
        class="font-weight-medium cursor-pointer"
        :class="{ 'text-medium-emphasis': filters.status !== 'rejected' }"
        @click="setStatusChip('rejected')"
      >
        <v-icon
          icon="tabler-circle-x"
          size="15"
          class="me-1"
        />
        Rechazadas
      </v-chip>

      <v-chip
        size="small"
        :variant="filters.status === 'all' ? 'tonal' : 'outlined'"
        :color="filters.status === 'all' ? 'primary' : undefined"
        class="font-weight-medium cursor-pointer"
        :class="{ 'text-medium-emphasis': filters.status !== 'all' }"
        @click="setStatusChip('all')"
      >
        <v-icon
          icon="tabler-list"
          size="15"
          class="me-1"
        />
        Todas
      </v-chip>

      <v-divider
        vertical
        class="mx-1"
        style="height: 18px;"
      />

      <v-chip
        size="small"
        :variant="filters.origin === 'normalizer' ? 'tonal' : 'outlined'"
        :color="filters.origin === 'normalizer' ? 'primary' : undefined"
        class="font-weight-medium cursor-pointer"
        :class="{ 'text-medium-emphasis': filters.origin !== 'normalizer' }"
        @click="toggleOriginNormalizer"
      >
        <v-icon
          icon="tabler-sparkles"
          size="15"
          class="me-1"
        />
        Normalizador
      </v-chip>

      <v-chip
        size="small"
        :variant="filters.quality === 'alerts' ? 'tonal' : 'outlined'"
        :color="filters.quality === 'alerts' ? 'warning' : undefined"
        class="font-weight-medium cursor-pointer"
        :class="{ 'text-medium-emphasis': filters.quality !== 'alerts' }"
        @click="toggleQualityAlerts"
      >
        <v-icon
          icon="tabler-alert-triangle"
          size="15"
          class="me-1"
        />
        Con alertas
      </v-chip>

      <v-chip
        v-if="selectedProductTenant"
        size="small"
        variant="tonal"
        color="primary"
        closable
        class="font-weight-medium"
        @click:close="clearProductTenantFilter"
      >
        <v-icon
          icon="tabler-building-store"
          size="15"
          class="me-1"
        />
        Activos en: {{ selectedProductTenant.company_name }}
      </v-chip>
    </div>

    <!-- Tarjeta independiente de tabla (paridad exacta con ProductTable.vue) -->
    <v-card
      elevation="0"
      class="border rounded-lg bg-surface overflow-hidden"
    >
      <!-- Tabla fluida con paridad visual respecto a ProductTable.vue -->
      <v-skeleton-loader
        v-if="loading && items.length === 0"
        type="table"
      />

      <v-data-table
        v-else
        v-model="selectedIds"
        show-select
        item-value="id"
        density="comfortable"
        :headers="headers"
        :items="items"
        :loading="loading"
        :items-per-page="-1"
        hide-default-footer
        class="change-requests-table-desktop"
        no-data-text="No hay solicitudes de cambio con los filtros seleccionados."
      >
        <template #item.id="{ item }">
          <span class="id-mono text-medium-emphasis">
            {{ item.id }}
          </span>
        </template>

        <template #item.tenant_id="{ item }">
          <span class="tenant-pill text-no-wrap">
            {{ item.tenant_id || 'Central' }}
          </span>
        </template>

        <template #item.proposed_changes="{ item }">
          <div class="changes-cell py-1">
            <div
              v-for="(value, key) in item.proposed_changes"
              :key="key"
              class="diff-line d-flex align-baseline flex-wrap gap-1 mb-1"
            >
              <span class="diff-label text-medium-emphasis">
                {{ fieldLabels[key] || key }}:
              </span>
              <span class="diff-prev text-medium-emphasis text-decoration-line-through">
                {{ formatFieldValue(item, key, item.previous_values?.[key]) }}
              </span>
              <span class="diff-arrow text-medium-emphasis">→</span>
              <span class="diff-next">
                {{ formatFieldValue(item, key, value) }}
              </span>
            </div>
            <div class="d-flex align-center flex-wrap gap-2">
              <div
                v-if="item.barcode"
                class="d-inline-flex align-center gap-1"
              >
                <span class="ref-subline barcode-mono text-medium-emphasis">
                  {{ item.barcode }}
                </span>
                <v-btn
                  icon
                  variant="text"
                  size="x-small"
                  density="compact"
                  class="copy-btn text-medium-emphasis"
                  @click="copyBarcode(item)"
                >
                  <v-icon
                    :icon="copiedId === item.id ? 'tabler-check' : 'tabler-copy'"
                    size="12"
                  />
                  <v-tooltip
                    activator="parent"
                    location="top"
                  >
                    {{ copiedId === item.id ? 'Copiado' : 'Copiar código' }}
                  </v-tooltip>
                </v-btn>
              </div>
              <div
                v-if="item.reason"
                class="reason-line text-medium-emphasis text-truncate"
              >
                {{ item.reason }}
                <v-tooltip
                  activator="parent"
                  location="bottom"
                  max-width="460"
                >
                  {{ item.reason }}
                </v-tooltip>
              </div>
            </div>
          </div>
        </template>

        <template #item.status="{ item }">
          <v-chip
            :color="getStatusColor(item.status)"
            size="small"
            variant="tonal"
            class="font-weight-medium text-no-wrap"
          >
            {{ item.status_label }}
          </v-chip>
        </template>

        <template #item.requested_by_name="{ item }">
          <div class="d-flex flex-column py-1">
            <span class="text-body-2 text-high-emphasis text-no-wrap">
              {{ item.requested_by_name || 'Sistema' }}
            </span>
            <span class="ref-subline text-medium-emphasis tabular-cell">
              {{ formatDate(item.created_at) }}
            </span>
          </div>
        </template>

        <template #item.actions="{ item }">
          <div
            v-if="item.status === 'pending'"
            class="d-flex align-center justify-end gap-1"
          >
            <v-btn
              icon
              variant="text"
              color="default"
              size="small"
              class="text-medium-emphasis"
              @click="openApproveDrawer(item)"
            >
              <v-icon
                icon="tabler-edit"
                size="18"
              />
              <v-tooltip
                activator="parent"
                location="top"
              >
                Revisar / aprobar
              </v-tooltip>
            </v-btn>

            <v-menu
              location="bottom end"
              offset="4"
            >
              <template #activator="{ props: menuProps }">
                <v-btn
                  v-bind="menuProps"
                  icon
                  variant="text"
                  color="default"
                  size="small"
                  class="text-medium-emphasis"
                >
                  <v-icon
                    icon="tabler-dots-vertical"
                    size="18"
                  />
                  <v-tooltip
                    activator="parent"
                    location="top"
                  >
                    Más acciones
                  </v-tooltip>
                </v-btn>
              </template>
              <v-list
                density="compact"
                min-width="190"
              >
                <v-list-item
                  prepend-icon="tabler-git-pull-request"
                  title="Revisar y aprobar"
                  @click="openApproveDrawer(item)"
                />
                <v-list-item
                  prepend-icon="tabler-x"
                  title="Rechazar solicitud"
                  class="text-error"
                  @click="openRejectDialog(item)"
                />
              </v-list>
            </v-menu>
          </div>
          <div
            v-else
            class="d-flex flex-column align-end py-1"
          >
            <span class="text-caption text-high-emphasis text-no-wrap">
              {{ item.reviewed_by_name || 'Admin' }}
            </span>
            <span class="ref-subline text-medium-emphasis tabular-cell">
              {{ formatDate(item.reviewed_at) }}
            </span>
          </div>
        </template>
      </v-data-table>

      <!-- Pie de tabla y paginación -->
      <div class="d-flex align-center justify-space-between flex-wrap gap-3 px-5 py-3 border-t bg-surface">
        <span class="text-caption text-medium-emphasis tabular-cell">
          {{ meta.total }} {{ meta.total === 1 ? 'solicitud' : 'solicitudes' }}
        </span>
        <v-pagination
          v-if="meta.last_page > 1"
          v-model="filters.page"
          :length="meta.last_page"
          :total-visible="7"
          density="compact"
          @update:model-value="onPageChange"
        />
      </div>
    </v-card>

    <!-- Barra flotante de acciones masivas (centrada y sin solapar con ?) -->
    <Transition name="fade-slide">
      <div
        v-if="pendingSelectedIds.length > 0"
        class="bulk-actions-wrapper"
      >
        <div class="bulk-actions-bar d-flex align-center">
          <div class="d-flex align-center gap-2 flex-shrink-0 pe-3">
            <v-chip
              color="primary"
              variant="tonal"
              size="small"
              class="font-weight-semibold tabular-cell"
            >
              {{ pendingSelectedIds.length }}
            </v-chip>
            <span class="dock-counter-label text-high-emphasis text-no-wrap">
              {{ pendingSelectedIds.length === 1 ? 'pendiente' : 'pendientes' }}
            </span>
          </div>

          <div class="dock-divider flex-shrink-0" />

          <div class="d-flex align-center gap-1 px-2">
            <v-btn
              variant="text"
              size="small"
              class="dock-action-btn text-none"
              :loading="regenerating"
              :disabled="regenerating || bulkSubmitting"
              @click="runRegenerate(pendingSelectedIds)"
            >
              <v-icon
                icon="tabler-sparkles"
                size="16"
                class="me-1.5 text-primary"
              />
              Regenerar
            </v-btn>
            <v-btn
              variant="text"
              size="small"
              class="dock-action-btn text-none"
              :loading="bulkSubmitting"
              :disabled="bulkSubmitting"
              @click="runBulkApprove"
            >
              <v-icon
                icon="tabler-check"
                size="16"
                class="me-1.5 text-success"
              />
              Aprobar
            </v-btn>
          </div>

          <div class="dock-divider flex-shrink-0" />

          <div class="d-flex align-center gap-1 ps-2">
            <v-btn
              color="error"
              variant="tonal"
              size="small"
              class="rounded-lg font-weight-semibold text-none"
              :disabled="bulkSubmitting"
              @click="bulkRejectDialog.show = true"
            >
              <v-icon
                icon="tabler-x"
                size="16"
                class="me-1"
              />
              Rechazar
            </v-btn>
            <v-btn
              icon
              variant="text"
              size="small"
              density="comfortable"
              class="text-medium-emphasis"
              @click="clearSelection"
            >
              <v-icon
                icon="tabler-x"
                size="18"
              />
              <v-tooltip
                activator="parent"
                location="top"
              >
                Limpiar selección
              </v-tooltip>
            </v-btn>
          </div>
        </div>
      </div>
    </Transition>

    <!-- Side-Drawer derecho: Aprobar / editar solicitud de cambio -->
    <v-navigation-drawer
      v-model="approveDrawer.show"
      location="right"
      temporary
      :width="740"
      class="approve-drawer bg-surface"
    >
      <div class="d-flex flex-column h-100">
        <!-- Cabecera fija neutra -->
        <div class="drawer-header d-flex align-center justify-space-between px-5 py-4 border-b bg-surface flex-shrink-0">
          <div class="d-flex align-center gap-3 min-w-0">
            <div class="drawer-icon-box d-flex align-center justify-center rounded-lg flex-shrink-0">
              <v-icon
                icon="tabler-git-pull-request"
                size="20"
                class="text-medium-emphasis"
              />
            </div>
            <div class="min-w-0">
              <div class="drawer-title text-high-emphasis text-truncate">
                Aprobar / editar solicitud de cambio
              </div>
              <div class="text-caption text-medium-emphasis barcode-mono text-truncate">
                {{ drawerSubtitle }}
              </div>
            </div>
          </div>
          <v-btn
            icon
            variant="text"
            size="small"
            class="text-medium-emphasis flex-shrink-0"
            :disabled="submitting"
            @click="closeApproveDrawer"
          >
            <v-icon
              icon="tabler-x"
              size="20"
            />
          </v-btn>
        </div>

        <!-- Cuerpo scrollable -->
        <div class="flex-grow-1 overflow-y-auto px-5 py-5">
          <div class="d-flex align-start gap-2 pa-3 mb-5 rounded-lg border bg-background">
            <v-icon
              icon="tabler-info-circle"
              size="17"
              class="text-medium-emphasis mt-0-5 flex-shrink-0"
            />
            <span class="text-caption text-medium-emphasis">
              Puedes ajustar nombre oficial, principio activo, laboratorio y grupo de equivalencia antes de aprobar.
              Al confirmar, se actualizará el catálogo maestro y se encolará la réplica hacia los tenants vinculados.
            </span>
          </div>

          <v-row>
            <v-col cols="12">
              <v-text-field
                v-model="approveDrawer.editedChanges.name"
                label="Nombre oficial"
                :hint="`Anterior: ${approveDrawer.item?.previous_values?.name ?? approveDrawer.item?.current_product?.name ?? '—'}`"
                persistent-hint
                density="compact"
                variant="outlined"
              />
            </v-col>

            <v-col cols="12">
              <v-text-field
                v-model="approveDrawer.editedChanges.active_ingredient"
                label="Principio activo (mayúsculas sin tildes)"
                :hint="`Actual: ${approveDrawer.item?.current_product?.active_ingredient || 'Sin definir'}`"
                persistent-hint
                density="compact"
                variant="outlined"
              />
            </v-col>

            <v-col
              cols="12"
              md="6"
            >
              <div class="d-flex align-center justify-space-between mb-1">
                <span class="text-caption text-medium-emphasis text-truncate">
                  Actual: <strong class="text-high-emphasis">{{ approveDrawer.item?.current_product?.laboratory_name || 'Sin asignar' }}</strong>
                </span>
                <v-btn
                  variant="text"
                  size="x-small"
                  class="text-none flex-shrink-0"
                  @click="approveDrawer.creatingLab = !approveDrawer.creatingLab"
                >
                  {{ approveDrawer.creatingLab ? 'Elegir existente' : '+ Crear laboratorio' }}
                </v-btn>
              </div>
              <v-text-field
                v-if="approveDrawer.creatingLab"
                v-model="approveDrawer.newLaboratoryName"
                label="Nuevo laboratorio"
                placeholder="Ej: PHARMETIQUE"
                density="compact"
                variant="outlined"
                hide-details
              />
              <v-autocomplete
                v-else
                v-model="approveDrawer.editedChanges.laboratory_id"
                :items="laboratories"
                item-title="name"
                item-value="id"
                label="Laboratorio"
                autocomplete="off"
                :menu-props="{ zIndex: 2600, maxHeight: 300 }"
                no-data-text="No se encontraron laboratorios."
                clearable
                density="compact"
                variant="outlined"
                hide-details
              />
            </v-col>

            <v-col
              cols="12"
              md="6"
            >
              <div class="d-flex align-center justify-space-between mb-1">
                <span class="text-caption text-medium-emphasis text-truncate">
                  Actual: <strong class="text-high-emphasis">{{ approveDrawer.item?.current_product?.group_name || 'Sin grupo' }}</strong>
                  <template v-if="approveDrawer.item?.suggested_group_name && !approveDrawer.editedChanges.group_id">
                    · Sug.: <strong class="text-primary">{{ approveDrawer.item.suggested_group_name }}</strong>
                  </template>
                </span>
                <v-btn
                  variant="text"
                  size="x-small"
                  class="text-none flex-shrink-0"
                  @click="approveDrawer.creatingGroup = !approveDrawer.creatingGroup"
                >
                  {{ approveDrawer.creatingGroup ? 'Elegir existente' : '+ Crear grupo' }}
                </v-btn>
              </div>
              <v-text-field
                v-if="approveDrawer.creatingGroup"
                v-model="approveDrawer.newGroupName"
                label="Nuevo grupo de equivalencia"
                placeholder="Ej: TERBINAFINA 1% CREM"
                density="compact"
                variant="outlined"
                hide-details
              />
              <v-autocomplete
                v-else
                v-model="approveDrawer.editedChanges.group_id"
                :items="groups"
                item-title="name"
                item-value="id"
                label="Grupo de equivalencia"
                autocomplete="off"
                :menu-props="{ zIndex: 2600, maxHeight: 300 }"
                no-data-text="No se encontraron grupos."
                clearable
                density="compact"
                variant="outlined"
                hide-details
              />
            </v-col>

            <v-col
              v-if="hasOriginFieldInDrawer"
              cols="12"
              md="6"
            >
              <div class="d-flex align-center justify-space-between mb-1">
                <span class="text-caption text-medium-emphasis text-truncate">
                  Actual: <strong class="text-high-emphasis">{{ approveDrawer.item?.current_product?.origin_name || 'Sin origen' }}</strong>
                </span>
              </div>
              <v-autocomplete
                v-model="approveDrawer.editedChanges.origin_id"
                :items="origins"
                item-title="name"
                item-value="id"
                label="Origen"
                autocomplete="off"
                :menu-props="{ zIndex: 2600, maxHeight: 300 }"
                no-data-text="No se encontraron orígenes."
                clearable
                density="compact"
                variant="outlined"
                hide-details
              />
            </v-col>

            <v-col
              v-for="key in extraEditedKeys"
              :key="key"
              cols="12"
              md="6"
            >
              <v-text-field
                v-model="approveDrawer.editedChanges[key]"
                :label="fieldLabels[key] || key"
                :hint="`Anterior: ${formatFieldValue(approveDrawer.item, key, approveDrawer.item?.previous_values?.[key])}`"
                persistent-hint
                density="compact"
                variant="outlined"
              />
            </v-col>

            <v-col cols="12">
              <v-textarea
                v-model="approveDrawer.reviewNotes"
                label="Notas de revisión (opcional)"
                rows="3"
                density="compact"
                variant="outlined"
                hide-details
              />
            </v-col>
          </v-row>
        </div>

        <!-- Footer fijo -->
        <div class="drawer-footer d-flex align-center justify-space-between flex-wrap gap-2 px-5 py-3 border-t bg-surface flex-shrink-0">
          <v-btn
            variant="outlined"
            class="text-none footer-action-btn header-neutral-btn"
            :loading="reanalyzingSingle"
            :disabled="submitting || reanalyzingSingle || approveDrawer.item?.status !== 'pending'"
            @click="reanalyzeCurrentRequest"
          >
            <v-icon
              icon="tabler-sparkles"
              size="16"
              class="me-1.5 text-primary"
            />
            Reanalizar con IA
          </v-btn>
          <div class="d-flex align-center gap-2">
            <v-btn
              variant="outlined"
              class="text-none footer-action-btn header-neutral-btn"
              :disabled="submitting || reanalyzingSingle"
              @click="closeApproveDrawer"
            >
              Cancelar
            </v-btn>
            <v-btn
              color="primary"
              class="text-none footer-action-btn"
              :loading="submitting"
              :disabled="submitting || reanalyzingSingle"
              @click="submitApprove"
            >
              Confirmar aprobación
            </v-btn>
          </div>
        </div>
      </div>
    </v-navigation-drawer>

    <!-- Modal centrado: Rechazar solicitud individual -->
    <v-dialog
      v-model="rejectDialog.show"
      max-width="540"
      persistent
    >
      <v-card class="bg-surface rounded-lg overflow-hidden border">
        <div class="d-flex align-center justify-space-between px-5 py-4 border-b bg-surface">
          <div class="min-w-0">
            <div class="drawer-title text-high-emphasis">
              Rechazar solicitud de cambio
            </div>
            <div class="text-caption text-medium-emphasis barcode-mono">
              {{ rejectSubtitle }}
            </div>
          </div>
          <v-btn
            icon
            variant="text"
            size="small"
            class="text-medium-emphasis"
            :disabled="submitting"
            @click="rejectDialog.show = false"
          >
            <v-icon
              icon="tabler-x"
              size="20"
            />
          </v-btn>
        </div>
        <v-card-text class="px-5 py-4">
          <v-textarea
            v-model="rejectDialog.reviewNotes"
            label="Motivo del rechazo (obligatorio)"
            rows="3"
            density="compact"
            variant="outlined"
            hide-details
          />
        </v-card-text>
        <div class="d-flex align-center justify-end gap-2 px-5 py-3 border-t bg-surface">
          <v-btn
            variant="outlined"
            class="text-none footer-action-btn header-neutral-btn"
            :disabled="submitting"
            @click="rejectDialog.show = false"
          >
            Cancelar
          </v-btn>
          <v-btn
            color="error"
            class="text-none footer-action-btn"
            :loading="submitting"
            :disabled="submitting"
            @click="submitReject"
          >
            Confirmar rechazo
          </v-btn>
        </div>
      </v-card>
    </v-dialog>

    <!-- Modal centrado: Rechazo masivo -->
    <v-dialog
      v-model="bulkRejectDialog.show"
      max-width="520"
      persistent
    >
      <v-card class="bg-surface rounded-lg overflow-hidden border">
        <div class="d-flex align-center justify-space-between px-5 py-4 border-b bg-surface">
          <div class="drawer-title text-high-emphasis">
            Rechazar {{ pendingSelectedIds.length }} {{ pendingSelectedIds.length === 1 ? 'solicitud' : 'solicitudes' }}
          </div>
          <v-btn
            icon
            variant="text"
            size="small"
            class="text-medium-emphasis"
            :disabled="bulkSubmitting"
            @click="bulkRejectDialog.show = false"
          >
            <v-icon
              icon="tabler-x"
              size="20"
            />
          </v-btn>
        </div>
        <v-card-text class="px-5 py-4">
          <v-textarea
            v-model="bulkRejectDialog.notes"
            label="Motivo del rechazo (obligatorio)"
            rows="3"
            density="compact"
            variant="outlined"
            hide-details
          />
        </v-card-text>
        <div class="d-flex align-center justify-end gap-2 px-5 py-3 border-t bg-surface">
          <v-btn
            variant="outlined"
            class="text-none footer-action-btn header-neutral-btn"
            :disabled="bulkSubmitting"
            @click="bulkRejectDialog.show = false"
          >
            Cancelar
          </v-btn>
          <v-btn
            color="error"
            class="text-none footer-action-btn"
            :loading="bulkSubmitting"
            :disabled="bulkSubmitting"
            @click="runBulkReject"
          >
            Confirmar rechazo
          </v-btn>
        </div>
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

<style scoped>
.gap-1 { gap: 4px !important; }
.gap-2 { gap: 8px !important; }
.gap-3 { gap: 12px !important; }
.mt-0-5 { margin-top: 2px !important; }
.min-w-0 { min-width: 0; }

.quiet-action-btn,
.header-neutral-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)) !important;
  font-weight: 500;
}

.tabular-cell {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.id-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-size: 0.75rem;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.barcode-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-size: 0.8125rem;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.ref-subline {
  font-size: 0.71875rem;
  line-height: 1.3;
}

.copy-btn {
  width: 22px !important;
  height: 22px !important;
  min-width: 22px !important;
  min-height: 22px !important;
}

/* Tinte corporativo azul noche/pizarra suave (paridad con location-pill de ProductTable) */
.tenant-pill {
  display: inline-flex;
  align-items: center;
  font-size: 0.72rem;
  font-weight: 600;
  color: rgb(30, 58, 138);
  background-color: rgba(30, 58, 138, 0.08);
  border: 1px solid rgba(30, 58, 138, 0.14);
  padding: 2px 8px;
  border-radius: 6px;
  line-height: 1.35;
}

:global(.v-theme--dark) .tenant-pill {
  color: rgb(191, 219, 254);
  background-color: rgba(147, 197, 253, 0.14);
  border-color: rgba(147, 197, 253, 0.22);
}

/* Escaneabilidad del diff */
.changes-cell {
  min-width: 240px;
}

.diff-line {
  font-size: 0.75rem;
  line-height: 1.4;
}

.diff-label {
  font-weight: 500;
}

.diff-prev {
  font-weight: 400;
}

.diff-next {
  font-weight: 600;
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
  background-color: rgba(var(--v-theme-primary), 0.08);
  padding: 1px 6px;
  border-radius: 4px;
}

:global(.v-theme--dark) .diff-next {
  background-color: rgba(var(--v-theme-primary), 0.16);
}

.reason-line {
  font-size: 0.71875rem;
  max-width: 520px;
}

/* Paridad fluida con ProductTable.vue */
:deep(.change-requests-table-desktop) {
  inline-size: 100%;
}

:deep(.change-requests-table-desktop .v-table__wrapper) {
  inline-size: 100%;
  overflow-x: auto;
}

:deep(.change-requests-table-desktop table) {
  inline-size: 100% !important;
  min-inline-size: 0 !important;
}

:deep(.change-requests-table-desktop .col-compact-fit) {
  inline-size: 1%;
  white-space: nowrap !important;
}

:deep(.change-requests-table-desktop .col-changes-fluid) {
  inline-size: auto;
  min-inline-size: 260px;
  max-inline-size: 0;
}

:deep(.change-requests-table-desktop .col-actions-sticky) {
  position: sticky;
  inset-inline-end: 0;
  background-color: rgb(var(--v-theme-surface)) !important;
  z-index: 1;
}

:deep(.change-requests-table-desktop thead .col-actions-sticky) {
  z-index: 2;
}

:deep(.change-requests-table-desktop th) {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
  font-size: 0.72rem !important;
  font-weight: 700 !important;
  text-transform: uppercase;
  padding-inline: 10px !important;
  height: 44px !important;
}

:deep(.change-requests-table-desktop td) {
  padding-block: 14px !important;
  padding-inline: 10px !important;
  vertical-align: middle;
}

/* Side-Drawer derecho Quiet UI */
.approve-drawer {
  max-width: 100vw !important;
  z-index: 2400 !important;
}

.drawer-icon-box {
  inline-size: 36px;
  block-size: 36px;
  background-color: rgba(var(--v-theme-on-surface), 0.06);
}

.drawer-title {
  font-size: 1.05rem;
  font-weight: 600;
  line-height: 1.3;
}

.footer-action-btn {
  min-height: 38px;
  padding-inline: 18px;
  font-weight: 500;
}

/* Barra flotante de acciones masivas (paridad con ProductBulkActionsBar.vue) */
.bulk-actions-wrapper {
  position: fixed;
  bottom: 20px;
  left: 50%;
  transform: translateX(-50%);
  z-index: 2000;
  max-width: calc(100vw - 120px);
}

.bulk-actions-bar {
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 14px;
  padding: 8px 12px 8px 14px;
  box-shadow: 0 12px 32px rgba(var(--v-shadow-key-umbra-color), 0.16), 0 2px 6px rgba(var(--v-shadow-key-umbra-color), 0.08);
  max-width: 100%;
}

.dock-counter-label {
  font-size: 13px;
  font-weight: 500;
}

.dock-divider {
  inline-size: 1px;
  block-size: 22px;
  background-color: rgba(var(--v-border-color), var(--v-border-opacity));
}

.dock-action-btn {
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)) !important;
  font-weight: 500;
  border-radius: 8px;
  white-space: nowrap;
}

.dock-action-btn:hover {
  background-color: rgba(var(--v-theme-on-surface), 0.06) !important;
}

.fade-slide-enter-active,
.fade-slide-leave-active {
  transition: opacity 0.22s ease, transform 0.22s ease;
}

.fade-slide-enter-from,
.fade-slide-leave-to {
  opacity: 0;
  transform: translate(-50%, 24px);
}
</style>
