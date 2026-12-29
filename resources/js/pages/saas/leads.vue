<script setup>
import { ref, reactive, computed, onMounted, onUnmounted, watch } from 'vue'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'
import { useBrandingStore } from '@/stores/useBrandingStore'
import { useAuthStore } from '@/stores/auth'
import AppFilterBase from '@/components/AppFilterBase.vue'
import { VENEZUELA_STATES } from '@/constants/venezuelaGeo'
import { getLeadPhoneEntries, getLeadPrimaryWhatsAppUrl } from '@/constants/leadWhatsappTemplates'
import SaasLeadFormDialog from '@/components/saas/SaasLeadFormDialog.vue'
import SaasLeadImportDialog from '@/components/saas/SaasLeadImportDialog.vue'
import SaasLeadDetailDrawer from '@/components/saas/SaasLeadDetailDrawer.vue'

definePage({
  meta: {
    requiresAuth: true,
  },
})

const brandingStore = useBrandingStore()
const authStore = useAuthStore()
const isMasterContext = computed(() => Boolean(brandingStore.isMaster))
const isAdmin = computed(() => Boolean(authStore.isAdmin))

const channelOptions = [
  { title: 'Referido', value: 'referred' },
  { title: 'WhatsApp', value: 'whatsapp' },
  { title: 'Ads', value: 'ads' },
  { title: 'Visita', value: 'visit' },
]

const statusOptions = [
  { title: 'Sin contactar', value: 'sin_contactar', color: 'default' },
  { title: 'Contactado', value: 'contactado', color: 'secondary' },
  { title: 'En seguimiento', value: 'en_seguimiento', color: 'warning' },
  { title: 'Demo agendada', value: 'demo_agendada', color: 'info' },
  { title: 'Cliente', value: 'cliente', color: 'success' },
  { title: 'Descartado', value: 'descartado', color: 'error' },
]

const priorityOptions = [
  { title: 'Alta', value: 'alta', color: 'error' },
  { title: 'Media', value: 'media', color: 'warning' },
  { title: 'Baja', value: 'baja', color: 'secondary' },
]

const priorityFilterItems = [{ title: 'Todas las prioridades', value: 'all' }, ...priorityOptions]

const headers = computed(() => {
  const base = [
    { title: 'Negocio', key: 'pharmacy_name', sortable: true },
    { title: 'Grupo', key: 'chain', sortable: true },
    { title: 'Contacto', key: 'owner_name', sortable: true },
    { title: 'Ciudad', key: 'city', sortable: true },
    { title: 'Prioridad', key: 'priority', sortable: true },
    { title: 'Estado', key: 'status', sortable: true },
  ]

  if (isAdmin.value) {
    base.push({ title: 'Vendedor', key: 'seller_id', sortable: false })
  }

  base.push({ title: 'Acciones', key: 'actions', sortable: false, align: 'end' })

  return base
})

const DEFAULT_SORT = [{ key: 'city', order: 'asc' }]

const isLoading = ref(false)
const isSyncingStates = ref(false)
const hasLoadedOnce = ref(false)
const leads = ref([])
const totalItems = ref(0)
const page = ref(1)
const perPage = ref(25)
const sortBy = ref([...DEFAULT_SORT])
const itemsPerPageOptions = [10, 25, 50, 100]

const cities = ref([])
const statesList = ref([])
const chainsList = ref([])
const sellers = ref([])

const metrics = reactive({
  total: 0,
  sin_contactar: 0,
  contactado: 0,
  en_seguimiento: 0,
})

const searchInput = ref('')
const debouncedSearch = ref('')
const stateFilter = ref([])
const cityFilter = ref([])
const chainFilter = ref([])
const statusFilter = ref([])
const priorityFilter = ref('all')

const isFormDialogOpen = ref(false)
const isImportDialogOpen = ref(false)
const isDrawerOpen = ref(false)
const editingLead = ref(null)
const selectedLead = ref(null)
const updatingRowId = ref(null)

let searchDebounceTimer = null

const stateFilterItems = computed(() => {
  if (statesList.value.length > 0) {
    return statesList.value.map(row => ({
      title: `${row.state} (${row.count})`,
      value: row.key,
    }))
  }

  return [
    ...VENEZUELA_STATES.map(name => ({ title: name, value: name })),
    { title: 'Sin estado', value: '__none__' },
  ]
})

const cityItems = computed(() => [
  ...cities.value.map(row => ({ title: `${row.city} (${row.count})`, value: row.key })),
  { title: 'Sin ciudad', value: '__none__' },
])
const cityNames = computed(() => cities.value.map(row => row.city))

const chainItems = computed(() =>
  chainsList.value.map(row => ({
    title: `${row.chain} (${row.count})`,
    value: row.key,
  })),
)

const hasActiveFilters = computed(() =>
  Boolean(debouncedSearch.value)
  || stateFilter.value.length > 0
  || cityFilter.value.length > 0
  || chainFilter.value.length > 0
  || statusFilter.value.length > 0
  || priorityFilter.value !== 'all',
)

const hasAdvancedFilters = computed(() =>
  stateFilter.value.length > 0
  || cityFilter.value.length > 0
  || chainFilter.value.length > 0
  || statusFilter.value.length > 0
  || priorityFilter.value !== 'all',
)

const kpiCards = computed(() => [
  { label: 'Total de leads', value: metrics.total, icon: 'tabler-users', color: 'primary', status: null },
  { label: 'Sin contactar', value: metrics.sin_contactar, icon: 'tabler-phone-off', color: 'default', status: 'sin_contactar' },
  { label: 'Contactados', value: metrics.contactado, icon: 'tabler-message-circle', color: 'secondary', status: 'contactado' },
  { label: 'En seguimiento', value: metrics.en_seguimiento, icon: 'tabler-clock-check', color: 'warning', status: 'en_seguimiento' },
])

const formatLastContact = value => {
  if (!value) return 'Nunca'

  return new Date(value).toLocaleDateString('es-VE', { day: '2-digit', month: 'short', year: 'numeric' })
}

const buildParams = () => ({
  search: debouncedSearch.value,
  states: stateFilter.value,
  cities: cityFilter.value,
  chains: chainFilter.value,
  statuses: statusFilter.value,
  priority: priorityFilter.value,
})

const fetchSellers = async () => {
  if (!isAdmin.value) return
  try {
    const response = await axios.get('/central/saas/sellers', {
      params: { per_page: 200 },
    })

    sellers.value = response.data?.data || []
  } catch {
    sellers.value = []
  }
}

const sellerOptions = computed(() =>
  sellers.value.map(s => ({
    title: s.name || s.code || `Vendedor #${s.id}`,
    value: Number(s.id),
  })),
)

const fetchCities = async () => {
  try {
    const response = await axios.get('/central/saas/leads/cities', {
      params: {
        states: stateFilter.value,
      },
    })

    cities.value = response.data?.data || []
    if (Array.isArray(response.data?.states)) {
      statesList.value = response.data.states
    }
    if (Array.isArray(response.data?.chains)) {
      chainsList.value = response.data.chains
    }
  } catch {
    cities.value = []
  }
}

const fetchLeads = async () => {
  isLoading.value = true
  const currentSort = sortBy.value?.[0] || DEFAULT_SORT[0]

  try {
    const response = await axios.get('/central/saas/leads', {
      params: {
        page: page.value,
        per_page: perPage.value,
        sort_by: currentSort.key,
        sort_dir: currentSort.order,
        ...buildParams(),
      },
    })

    leads.value = response.data?.data || []
    totalItems.value = response.data?.meta?.total || 0

    const m = response.data?.metrics || {}

    metrics.total = Number(m.total || 0)
    metrics.sin_contactar = Number(m.sin_contactar || 0)
    metrics.contactado = Number(m.contactado || 0)
    metrics.en_seguimiento = Number(m.en_seguimiento || 0)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar el Centro de Leads.')
  } finally {
    isLoading.value = false
    hasLoadedOnce.value = true
  }
}

watch(searchInput, value => {
  if (searchDebounceTimer) clearTimeout(searchDebounceTimer)
  searchDebounceTimer = setTimeout(() => {
    debouncedSearch.value = value || ''
    page.value = 1
    fetchLeads()
  }, 350)
})

watch(stateFilter, async () => {
  await fetchCities()

  // Descartar ciudades seleccionadas que no pertenezcan al estado elegido
  if (cityFilter.value.length > 0) {
    const allowed = new Set([...cities.value.map(row => row.key), '__none__'])
    const filtered = cityFilter.value.filter(key => allowed.has(key))
    if (filtered.length !== cityFilter.value.length) {
      cityFilter.value = filtered
    }
  }
})

watch([stateFilter, cityFilter, chainFilter, statusFilter, priorityFilter], () => {
  page.value = 1
  fetchLeads()
})

const clearFilters = () => {
  searchInput.value = ''
  debouncedSearch.value = ''
  stateFilter.value = []
  cityFilter.value = []
  chainFilter.value = []
  statusFilter.value = []
  priorityFilter.value = 'all'
}

// Un clic en un KPI filtra por ese estado (el total limpia el filtro de estado)
const applyKpiFilter = status => {
  statusFilter.value = status ? [status] : []
}

const handleTableOptions = options => {
  page.value = options.page
  perPage.value = options.itemsPerPage
  sortBy.value = options.sortBy?.length ? options.sortBy : [...DEFAULT_SORT]
  if (hasLoadedOnce.value) {
    fetchLeads()
  }
}

const openCreateDialog = () => {
  editingLead.value = null
  isFormDialogOpen.value = true
}

const openEditDialog = item => {
  editingLead.value = item
  isFormDialogOpen.value = true
}

const openDrawer = item => {
  selectedLead.value = item
  isDrawerOpen.value = true
}

const handleRowClick = (_event, { item }) => {
  openDrawer(item)
}

// Reemplaza el lead en la tabla y en el panel lateral, y refresca los contadores
const syncUpdatedLead = updated => {
  if (!updated) return
  const idx = leads.value.findIndex(row => row.id === updated.id)
  if (idx !== -1) leads.value[idx] = updated
  if (selectedLead.value?.id === updated.id) selectedLead.value = updated
  fetchLeads()
}

const handleQuickUpdate = async (item, field, value) => {
  if (item[field] === value) return
  updatingRowId.value = item.id
  try {
    const response = await axios.patch(`/central/saas/leads/${item.id}/quick-update`, {
      [field]: value || null,
    })

    toast.success('Actualizado.')
    syncUpdatedLead(response.data?.data)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo actualizar el registro.')
  } finally {
    updatingRowId.value = null
  }
}

const handleFormSaved = () => {
  fetchLeads()
  fetchCities()
  if (selectedLead.value) {
    // Mantiene el panel lateral sincronizado tras editar
    const idx = leads.value.findIndex(row => row.id === selectedLead.value.id)
    if (idx !== -1) selectedLead.value = leads.value[idx]
  }
}

const handleEditFromDrawer = lead => {
  isDrawerOpen.value = false
  openEditDialog(lead)
}

const handleDelete = async item => {
  const label = item.pharmacy_name || item.owner_name || item.phone || `#${item.id}`
  const confirmed = await confirmDialog({
    title: 'Eliminar lead',
    text: `¿Seguro que deseas eliminar "${label}"?`,
    confirmButtonText: 'Eliminar',
  })

  if (!confirmed) return

  try {
    await axios.delete(`/central/saas/leads/${item.id}`)
    toast.success('Lead eliminado.')
    fetchLeads()
    fetchCities()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo eliminar el registro.')
  }
}

const handleSyncStates = async () => {
  const confirmed = await confirmDialog({
    title: 'Asignar estados por ciudad',
    text: 'Se asignará automáticamente el estado de Venezuela a todos los leads sin estado cuya ciudad esté en el catálogo.',
    confirmButtonText: 'Actualizar',
  })

  if (!confirmed) return

  isSyncingStates.value = true
  try {
    const response = await axios.post('/central/saas/leads/sync-states')

    toast.success(response.data?.message || 'Estados actualizados correctamente.')
    fetchLeads()
    fetchCities()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudieron actualizar los estados.')
  } finally {
    isSyncingStates.value = false
  }
}

const handleImported = () => {
  page.value = 1
  fetchLeads()
  fetchCities()
}

onMounted(() => {
  fetchLeads()
  fetchCities()
  fetchSellers()
})

onUnmounted(() => {
  if (searchDebounceTimer) clearTimeout(searchDebounceTimer)
})
</script>

<template>
  <div>
    <VAlert
      v-if="!isMasterContext"
      type="warning"
      variant="tonal"
      class="mb-4"
    >
      Esta sección está disponible únicamente en el panel Master / Control SaaS.
    </VAlert>

    <VRow class="mb-4">
      <VCol
        v-for="card in kpiCards"
        :key="card.label"
        cols="6"
        md="3"
      >
        <VCard
          variant="outlined"
          class="cursor-pointer"
          @click="applyKpiFilter(card.status)"
        >
          <VCardText class="d-flex align-center justify-space-between pa-3">
            <div>
              <div class="text-caption text-medium-emphasis">
                {{ card.label }}
              </div>
              <VSkeletonLoader
                v-if="isLoading && !hasLoadedOnce"
                type="heading"
                width="60"
              />
              <div
                v-else
                class="text-h5 font-weight-semibold"
              >
                {{ card.value }}
              </div>
            </div>
            <VAvatar
              :color="card.color"
              variant="tonal"
              size="38"
            >
              <VIcon :icon="card.icon" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <AppFilterBase
      :search="searchInput"
      :has-advanced-filters="hasAdvancedFilters"
      :show-add="true"
      add-button-text="Nuevo lead"
      search-placeholder="Negocio, contacto, teléfono, RIF o notas..."
      :loading="isLoading"
      @update:search="searchInput = $event"
      @clear="clearFilters"
      @add="openCreateDialog"
    >
      <template #actions-extra>
        <VBtn
          v-if="isAdmin"
          icon
          variant="tonal"
          color="info"
          size="38"
          rounded="circle"
          :loading="isSyncingStates"
          :disabled="isSyncingStates"
          @click="handleSyncStates"
        >
          <VIcon icon="tabler-map-pin-check" />
          <VTooltip
            activator="parent"
            location="top"
          >
            Asignar estados por ciudad
          </VTooltip>
        </VBtn>

        <VBtn
          v-if="isAdmin"
          icon
          variant="tonal"
          color="success"
          size="38"
          rounded="circle"
          @click="isImportDialogOpen = true"
        >
          <VIcon icon="tabler-file-import" />
          <VTooltip
            activator="parent"
            location="top"
          >
            Importar JSON
          </VTooltip>
        </VBtn>
      </template>

      <template #advanced-filters>
        <VCol
          cols="12"
          sm="6"
          md="3"
        >
          <VAutocomplete
            v-model="stateFilter"
            :items="stateFilterItems"
            item-title="title"
            item-value="value"
            label="Estado / Provincia"
            placeholder="Todos"
            name="lead_state_filter"
            autocomplete="new-password"
            variant="outlined"
            density="compact"
            multiple
            chips
            closable-chips
            clearable
            hide-details
          />
        </VCol>

        <VCol
          cols="12"
          sm="6"
          md="3"
        >
          <VAutocomplete
            v-model="cityFilter"
            :items="cityItems"
            item-title="title"
            item-value="value"
            label="Ciudad"
            placeholder="Todas"
            name="lead_city_filter"
            autocomplete="new-password"
            no-data-text="Sin ciudades registradas"
            variant="outlined"
            density="compact"
            multiple
            chips
            closable-chips
            clearable
            hide-details
          />
        </VCol>

        <VCol
          cols="12"
          sm="6"
          md="2"
        >
          <VAutocomplete
            v-model="chainFilter"
            :items="chainItems"
            item-title="title"
            item-value="value"
            label="Grupo / Cadena"
            placeholder="Todos"
            name="lead_chain_filter"
            autocomplete="new-password"
            no-data-text="Sin grupos registrados"
            variant="outlined"
            density="compact"
            multiple
            chips
            closable-chips
            clearable
            hide-details
          />
        </VCol>

        <VCol
          cols="12"
          sm="6"
          md="2"
        >
          <VSelect
            v-model="statusFilter"
            :items="statusOptions"
            item-title="title"
            item-value="value"
            label="Estado comercial"
            placeholder="Todos"
            variant="outlined"
            density="compact"
            multiple
            chips
            closable-chips
            clearable
            hide-details
          />
        </VCol>

        <VCol
          cols="12"
          sm="6"
          md="2"
        >
          <VSelect
            v-model="priorityFilter"
            :items="priorityFilterItems"
            item-title="title"
            item-value="value"
            label="Prioridad"
            variant="outlined"
            density="compact"
            hide-details
          />
        </VCol>
      </template>
    </AppFilterBase>

    <VCard class="rounded-lg border shadow-sm overflow-hidden">
      <VDataTableServer
        v-model:page="page"
        v-model:items-per-page="perPage"
        v-model:sort-by="sortBy"
        :headers="headers"
        :items="leads"
        :items-length="totalItems"
        :items-per-page-options="itemsPerPageOptions"
        :loading="isLoading"
        density="comfortable"
        hover
        class="text-no-wrap"
        @update:options="handleTableOptions"
        @click:row="handleRowClick"
      >
        <template #item.pharmacy_name="{ item }">
          <div
            class="py-1"
            style="cursor: pointer; max-inline-size: 200px;"
          >
            <div
              v-if="item.pharmacy_name"
              class="font-weight-medium text-truncate"
            >
              {{ item.pharmacy_name }}
              <VTooltip
                activator="parent"
                location="top"
              >
                {{ item.pharmacy_name }}
              </VTooltip>
            </div>
            <div
              v-else
              class="text-caption text-medium-emphasis"
            >
              Sin nombre
            </div>
            <div
              v-if="item.rif"
              class="text-caption text-medium-emphasis"
            >
              {{ item.rif }}
            </div>
          </div>
        </template>

        <template #item.chain="{ item }">
          <div style="max-inline-size: 130px;">
            <VChip
              v-if="item.chain"
              size="x-small"
              variant="tonal"
              color="info"
              class="text-truncate"
              style="max-inline-size: 130px;"
            >
              {{ item.chain }}
              <VTooltip
                activator="parent"
                location="top"
              >
                {{ item.chain }}
              </VTooltip>
            </VChip>
            <span
              v-else
              class="text-medium-emphasis"
            >—</span>
          </div>
        </template>

        <template #item.owner_name="{ item }">
          <div>
            <div>{{ item.owner_name || '—' }}</div>
            <div class="d-flex align-center ga-1 text-caption text-medium-emphasis">
              <span>{{ item.phone || 'Sin teléfono' }}</span>
              <VMenu
                v-if="getLeadPhoneEntries(item).length > 1"
                location="bottom start"
                :close-on-content-click="false"
              >
                <template #activator="{ props: menuProps }">
                  <VChip
                    v-bind="menuProps"
                    size="x-small"
                    color="info"
                    variant="tonal"
                    prepend-icon="tabler-phone-plus"
                    class="cursor-pointer"
                    @click.stop
                  >
                    +{{ getLeadPhoneEntries(item).length - 1 }}
                    <VTooltip
                      activator="parent"
                      location="top"
                    >
                      Ver todos los teléfonos ({{ getLeadPhoneEntries(item).length }})
                    </VTooltip>
                  </VChip>
                </template>
                <VCard
                  min-width="260"
                  elevation="6"
                  @click.stop
                >
                  <VList density="compact">
                    <VListSubheader>
                      Teléfonos de {{ item.pharmacy_name || item.owner_name || 'contacto' }}
                    </VListSubheader>
                    <VListItem
                      v-for="entry in getLeadPhoneEntries(item)"
                      :key="entry.phone"
                      :title="entry.phone"
                      :subtitle="entry.label"
                    >
                      <template #append>
                        <div class="d-flex ga-1">
                          <VBtn
                            icon="tabler-phone"
                            size="x-small"
                            variant="text"
                            color="secondary"
                            :href="entry.telUrl"
                            title="Llamar"
                          />
                          <VBtn
                            v-if="entry.waUrl"
                            icon="tabler-brand-whatsapp"
                            size="x-small"
                            variant="tonal"
                            color="success"
                            :href="entry.waUrl"
                            target="_blank"
                            rel="noopener"
                            title="Enviar Mensaje 1 por WhatsApp"
                          />
                        </div>
                      </template>
                    </VListItem>
                  </VList>
                </VCard>
              </VMenu>
            </div>
          </div>
        </template>

        <template #item.city="{ item }">
          <div>
            <div>{{ item.city || '—' }}</div>
            <div class="text-caption text-medium-emphasis">
              {{ item.state_name || '' }}
            </div>
          </div>
        </template>

        <template #item.priority="{ item }">
          <VMenu>
            <template #activator="{ props: menuProps }">
              <VChip
                v-bind="menuProps"
                :color="item.priority_color"
                size="small"
                variant="tonal"
                :disabled="updatingRowId === item.id"
                @click.stop
              >
                {{ item.priority_label }}
              </VChip>
            </template>
            <VList density="compact">
              <VListItem
                v-for="opt in priorityOptions"
                :key="opt.value"
                :title="opt.title"
                :active="opt.value === item.priority"
                @click.stop="handleQuickUpdate(item, 'priority', opt.value)"
              />
            </VList>
          </VMenu>
        </template>

        <template #item.status="{ item }">
          <VMenu>
            <template #activator="{ props: menuProps }">
              <VChip
                v-bind="menuProps"
                :color="item.status_color"
                size="small"
                variant="tonal"
                append-icon="tabler-chevron-down"
                :disabled="updatingRowId === item.id"
                @click.stop
              >
                {{ item.status_label }}
              </VChip>
            </template>
            <VList density="compact">
              <VListItem
                v-for="opt in statusOptions"
                :key="opt.value"
                :title="opt.title"
                :active="opt.value === item.status"
                @click.stop="handleQuickUpdate(item, 'status', opt.value)"
              />
            </VList>
          </VMenu>
        </template>

        <template #item.last_contact_at="{ item }">
          <span :class="item.last_contact_at ? '' : 'text-medium-emphasis'">
            {{ formatLastContact(item.last_contact_at) }}
          </span>
        </template>

        <template #item.seller_id="{ item }">
          <VMenu>
            <template #activator="{ props: menuProps }">
              <VChip
                v-bind="menuProps"
                :color="item.seller ? 'primary' : 'default'"
                size="x-small"
                variant="tonal"
                append-icon="tabler-chevron-down"
                class="text-truncate"
                style="max-inline-size: 140px;"
                :disabled="updatingRowId === item.id"
                @click.stop
              >
                {{ item.seller?.name || 'Sin asignar' }}
              </VChip>
            </template>
            <VList density="compact">
              <VListItem
                title="Sin asignar"
                :active="!item.seller_id"
                @click.stop="handleQuickUpdate(item, 'seller_id', null)"
              />
              <VListItem
                v-for="opt in sellerOptions"
                :key="opt.value"
                :title="opt.title"
                :active="opt.value === item.seller_id"
                @click.stop="handleQuickUpdate(item, 'seller_id', opt.value)"
              />
            </VList>
          </VMenu>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end ga-1">
            <VBtn
              v-if="item.google_maps_url"
              icon="tabler-map-pin"
              size="small"
              color="primary"
              variant="text"
              :href="item.google_maps_url"
              target="_blank"
              rel="noopener"
              title="Abrir en Google Maps"
              @click.stop
            />
            <VBtn
              v-if="getLeadPrimaryWhatsAppUrl(item)"
              icon="tabler-brand-whatsapp"
              size="small"
              color="success"
              variant="text"
              :href="getLeadPrimaryWhatsAppUrl(item)"
              target="_blank"
              rel="noopener"
              title="Enviar Mensaje 1 por WhatsApp"
              @click.stop
            />
            <VBtn
              icon="tabler-edit"
              variant="text"
              size="small"
              title="Editar"
              @click.stop="openEditDialog(item)"
            />
            <VBtn
              v-if="isAdmin"
              icon="tabler-trash"
              variant="text"
              size="small"
              color="error"
              title="Eliminar"
              @click.stop="handleDelete(item)"
            />
          </div>
        </template>

        <template #no-data>
          <div class="py-10 text-center">
            <VIcon
              icon="tabler-address-book-off"
              size="42"
              class="text-medium-emphasis mb-2"
            />
            <p class="text-body-1 font-weight-medium mb-1">
              {{ hasActiveFilters ? 'Ningún lead coincide con los filtros' : 'Aún no hay leads registrados' }}
            </p>
            <p class="text-body-2 text-medium-emphasis mb-4">
              {{ hasActiveFilters ? 'Prueba ajustando o limpiando los filtros.' : 'Crea el primero manualmente o importa tu lista JSON.' }}
            </p>
            <div class="d-flex justify-center ga-2">
              <VBtn
                v-if="hasActiveFilters"
                variant="outlined"
                @click="clearFilters"
              >
                Limpiar filtros
              </VBtn>
              <template v-else>
                <VBtn
                  v-if="isAdmin"
                  variant="outlined"
                  prepend-icon="tabler-file-import"
                  @click="isImportDialogOpen = true"
                >
                  Importar JSON
                </VBtn>
                <VBtn
                  color="primary"
                  prepend-icon="tabler-plus"
                  @click="openCreateDialog"
                >
                  Nuevo lead
                </VBtn>
              </template>
            </div>
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <SaasLeadDetailDrawer
      v-model="isDrawerOpen"
      :lead="selectedLead"
      :status-options="statusOptions"
      :priority-options="priorityOptions"
      :seller-options="sellerOptions"
      :is-admin="isAdmin"
      @edit="handleEditFromDrawer"
      @updated="syncUpdatedLead"
    />

    <SaasLeadFormDialog
      v-model="isFormDialogOpen"
      :lead="editingLead"
      :channel-options="channelOptions"
      :status-options="statusOptions"
      :priority-options="priorityOptions"
      :city-options="cityNames"
      :seller-options="sellerOptions"
      :is-admin="isAdmin"
      @saved="handleFormSaved"
    />

    <SaasLeadImportDialog
      v-model="isImportDialogOpen"
      :channel-options="channelOptions"
      :status-options="statusOptions"
      @imported="handleImported"
    />
  </div>
</template>
