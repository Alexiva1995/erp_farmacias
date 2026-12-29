<script setup>
import { ref, reactive, computed, onMounted, onUnmounted, watch } from 'vue'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'
import { useBrandingStore } from '@/stores/useBrandingStore'
import { useAuthStore } from '@/stores/auth'
import SaasLeadFormDialog from '@/components/saas/SaasLeadFormDialog.vue'
import SaasLeadImportDialog from '@/components/saas/SaasLeadImportDialog.vue'
import SaasSalesScriptsDialog from '@/components/saas/SaasSalesScriptsDialog.vue'
import SaasWhatsAppScriptMenu from '@/components/saas/SaasWhatsAppScriptMenu.vue'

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
  { title: 'Contactado', value: 'contacted' },
  { title: 'Demo', value: 'demo' },
  { title: 'Instalado', value: 'installed' },
  { title: 'Pagando', value: 'paying' },
]

const channelFilterItems = computed(() => [{ title: 'Todos los canales', value: 'all' }, ...channelOptions])
const statusFilterItems = computed(() => [{ title: 'Todos los estados', value: 'all' }, ...statusOptions])

const followUpFilterItems = [
  { title: 'Todos', value: 'all' },
  { title: 'Pendientes / vencidos', value: 'due' },
  { title: 'Programados', value: 'scheduled' },
  { title: 'Sin fecha', value: 'missing' },
]

const headers = [
  { title: 'Farmacia', key: 'pharmacy_name', sortable: true },
  { title: 'Dueño', key: 'owner_name', sortable: true },
  { title: 'Teléfono', key: 'phone', sortable: true },
  { title: 'Canal', key: 'channel', sortable: true },
  { title: 'Estado', key: 'status', sortable: true },
  { title: 'Próximo seguimiento', key: 'next_follow_up_at', sortable: true },
  { title: 'Acciones', key: 'actions', sortable: false, align: 'end' },
]

const isLoading = ref(false)
const isExporting = ref(false)
const hasLoadedOnce = ref(false)
const leads = ref([])
const totalItems = ref(0)
const page = ref(1)
const perPage = ref(25)
const sortBy = ref([{ key: 'created_at', order: 'desc' }])
const itemsPerPageOptions = [10, 25, 50, 100]

const metrics = reactive({
  total: 0,
  contacted: 0,
  demo: 0,
  installed: 0,
  paying: 0,
  follow_up_due: 0,
})

const searchInput = ref('')
const debouncedSearch = ref('')
const channelFilter = ref('all')
const statusFilter = ref('all')
const followUpFilter = ref('all')

const isFormDialogOpen = ref(false)
const isImportDialogOpen = ref(false)
const isScriptsDialogOpen = ref(false)
const salesScripts = ref([])
const editingLead = ref(null)
const updatingRowId = ref(null)

let searchDebounceTimer = null

const kpiCards = computed(() => [
  { label: 'Total prospectos', value: metrics.total, icon: 'tabler-users', color: 'primary' },
  { label: 'Contactados', value: metrics.contacted, icon: 'tabler-message-circle', color: 'secondary' },
  { label: 'En demo', value: metrics.demo, icon: 'tabler-presentation', color: 'info' },
  { label: 'Instalados', value: metrics.installed, icon: 'tabler-building-store', color: 'warning' },
  { label: 'Pagando', value: metrics.paying, icon: 'tabler-circle-check', color: 'success' },
  { label: 'Seguimiento hoy / venc.', value: metrics.follow_up_due, icon: 'tabler-calendar-exclamation', color: 'error' },
])

const getWhatsAppUrl = phone => {
  const digits = String(phone || '').replace(/\D+/g, '')
  if (!digits) return null

  return `https://wa.me/${digits}`
}

const fetchLeads = async () => {
  isLoading.value = true
  const currentSort = sortBy.value?.[0] || { key: 'created_at', order: 'desc' }

  try {
    const response = await axios.get('/central/saas/leads', {
      params: {
        page: page.value,
        per_page: perPage.value,
        sort_by: currentSort.key,
        sort_dir: currentSort.order,
        search: debouncedSearch.value,
        channel: channelFilter.value,
        status: statusFilter.value,
        follow_up: followUpFilter.value,
      },
    })

    leads.value = response.data?.data || []
    totalItems.value = response.data?.meta?.total || 0

    const m = response.data?.metrics || {}
    metrics.total = Number(m.total || 0)
    metrics.contacted = Number(m.contacted || 0)
    metrics.demo = Number(m.demo || 0)
    metrics.installed = Number(m.installed || 0)
    metrics.paying = Number(m.paying || 0)
    metrics.follow_up_due = Number(m.follow_up_due || 0)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar potenciales clientes.')
  } finally {
    isLoading.value = false
    hasLoadedOnce.value = true
  }
}

watch(searchInput, value => {
  if (searchDebounceTimer) clearTimeout(searchDebounceTimer)
  searchDebounceTimer = setTimeout(() => {
    debouncedSearch.value = value
    page.value = 1
    fetchLeads()
  }, 350)
})

watch([channelFilter, statusFilter, followUpFilter], () => {
  page.value = 1
  fetchLeads()
})

const handleTableOptions = options => {
  page.value = options.page
  perPage.value = options.itemsPerPage
  sortBy.value = options.sortBy?.length ? options.sortBy : [{ key: 'created_at', order: 'desc' }]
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

const handleQuickUpdate = async (item, field, value) => {
  updatingRowId.value = item.id
  try {
    const response = await axios.patch(`/central/saas/leads/${item.id}/quick-update`, {
      [field]: value || null,
    })

    const updated = response.data?.data
    if (updated) {
      const idx = leads.value.findIndex(row => row.id === item.id)
      if (idx !== -1) {
        leads.value[idx] = updated
      }
    }
    toast.success('Actualizado.')
    fetchLeads()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo actualizar el registro.')
  } finally {
    updatingRowId.value = null
  }
}

const handleDelete = async item => {
  const label = item.pharmacy_name || item.owner_name || item.phone || `#${item.id}`
  const confirmed = await confirmDialog({
    title: 'Eliminar potencial cliente',
    text: `¿Seguro que deseas eliminar "${label}"?`,
    confirmButtonText: 'Eliminar',
  })

  if (!confirmed) return

  try {
    await axios.delete(`/central/saas/leads/${item.id}`)
    toast.success('Potencial cliente eliminado.')
    fetchLeads()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo eliminar el registro.')
  }
}

const handleExport = async format => {
  isExporting.value = true
  try {
    const response = await axios.get('/central/saas/leads/export', {
      params: {
        format,
        search: debouncedSearch.value,
        channel: channelFilter.value,
        status: statusFilter.value,
        follow_up: followUpFilter.value,
      },
      responseType: 'blob',
    })

    const url = window.URL.createObjectURL(new Blob([response.data]))
    const link = document.createElement('a')
    link.href = url
    link.setAttribute('download', `potenciales_clientes.${format}`)
    document.body.appendChild(link)
    link.click()
    link.remove()
    window.URL.revokeObjectURL(url)
    toast.success(`Archivo ${format.toUpperCase()} descargado.`)
  } catch {
    toast.error('No se pudo exportar la hoja.')
  } finally {
    isExporting.value = false
  }
}

const handleImported = () => {
  page.value = 1
  fetchLeads()
}

const fetchSalesScripts = async () => {
  try {
    const response = await axios.get('/central/saas/sales-scripts', {
      params: { only_active: 1 },
    })
    salesScripts.value = response.data?.data || []
  } catch {
    salesScripts.value = []
  }
}

onMounted(() => {
  fetchLeads()
  fetchSalesScripts()
})

onUnmounted(() => {
  if (searchDebounceTimer) clearTimeout(searchDebounceTimer)
})
</script>

<template>
  <div>
    <VRow class="mb-4 align-center">
      <VCol
        cols="12"
        md="6"
      >
        <h1 class="text-h4 font-weight-medium">
          Potenciales Clientes
        </h1>
        <p class="text-body-2 text-medium-emphasis mb-0">
          Control comercial de farmacias prospecto, canales de captación y próximo seguimiento.
        </p>
      </VCol>

      <VCol
        cols="12"
        md="6"
        class="d-flex justify-md-end flex-wrap ga-2"
      >
        <VMenu v-if="isAdmin">
          <template #activator="{ props: menuProps }">
            <VBtn
              v-bind="menuProps"
              variant="outlined"
              prepend-icon="tabler-file-export"
              :loading="isExporting"
              :disabled="isExporting"
            >
              Exportar
            </VBtn>
          </template>
          <VList density="compact">
            <VListItem
              prepend-icon="tabler-file-spreadsheet"
              title="Excel (.xlsx)"
              @click="handleExport('xlsx')"
            />
            <VListItem
              prepend-icon="tabler-file-type-csv"
              title="CSV (Google Sheets)"
              @click="handleExport('csv')"
            />
          </VList>
        </VMenu>

        <VBtn
          v-if="isAdmin"
          variant="outlined"
          prepend-icon="tabler-brand-whatsapp"
          @click="isScriptsDialogOpen = true"
        >
          Guiones
        </VBtn>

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
      </VCol>
    </VRow>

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
        sm="4"
        lg="2"
      >
        <VCard variant="outlined">
          <VCardText class="d-flex align-center justify-space-between pa-3">
            <div>
              <div class="text-caption text-medium-emphasis">
                {{ card.label }}
              </div>
              <div class="text-h5 font-weight-semibold">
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

    <VCard>
      <VCardText class="pa-4">
        <VRow>
          <VCol
            cols="12"
            md="4"
          >
            <VTextField
              v-model="searchInput"
              label="Buscar farmacia, dueño o teléfono"
              prepend-inner-icon="tabler-search"
              variant="outlined"
              density="compact"
              clearable
              hide-details
            />
          </VCol>

          <VCol
            cols="12"
            sm="4"
            md="3"
          >
            <VSelect
              v-model="channelFilter"
              :items="channelFilterItems"
              item-title="title"
              item-value="value"
              label="Canal"
              variant="outlined"
              density="compact"
              hide-details
            />
          </VCol>

          <VCol
            cols="12"
            sm="4"
            md="3"
          >
            <VSelect
              v-model="statusFilter"
              :items="statusFilterItems"
              item-title="title"
              item-value="value"
              label="Estado"
              variant="outlined"
              density="compact"
              hide-details
            />
          </VCol>

          <VCol
            cols="12"
            sm="4"
            md="2"
          >
            <VSelect
              v-model="followUpFilter"
              :items="followUpFilterItems"
              item-title="title"
              item-value="value"
              label="Seguimiento"
              variant="outlined"
              density="compact"
              hide-details
            />
          </VCol>
        </VRow>
      </VCardText>

      <VDivider />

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
        @update:options="handleTableOptions"
      >
        <template #item.pharmacy_name="{ item }">
          <span
            v-if="item.pharmacy_name"
            class="font-weight-medium"
          >
            {{ item.pharmacy_name }}
          </span>
          <span
            v-else
            class="text-caption text-medium-emphasis"
          >
            Sin asignar
          </span>
        </template>

        <template #item.owner_name="{ item }">
          {{ item.owner_name || '—' }}
        </template>

        <template #item.phone="{ item }">
          <div class="d-flex align-center ga-1">
            <span>{{ item.phone || '—' }}</span>
            <SaasWhatsAppScriptMenu
              :lead="item"
              :scripts="salesScripts"
            />
          </div>
        </template>

        <template #item.channel="{ item }">
          <VChip
            :color="item.channel_color"
            size="small"
            variant="tonal"
          >
            {{ item.channel_label }}
          </VChip>
        </template>

        <template #item.status="{ item }">
          <VSelect
            :model-value="item.status"
            :items="statusOptions"
            item-title="title"
            item-value="value"
            variant="outlined"
            density="compact"
            hide-details
            :loading="updatingRowId === item.id"
            :disabled="updatingRowId === item.id"
            @update:model-value="val => handleQuickUpdate(item, 'status', val)"
          />
        </template>

        <template #item.next_follow_up_at="{ item }">
          <VTextField
            :model-value="item.next_follow_up_at || ''"
            type="date"
            variant="outlined"
            density="compact"
            hide-details
            :color="item.is_follow_up_due ? 'error' : undefined"
            :disabled="updatingRowId === item.id"
            @update:model-value="val => handleQuickUpdate(item, 'next_follow_up_at', val)"
          />
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end ga-1">
            <VBtn
              icon="tabler-edit"
              variant="text"
              size="small"
              title="Editar"
              @click="openEditDialog(item)"
            />
            <VBtn
              v-if="isAdmin"
              icon="tabler-trash"
              variant="text"
              size="small"
              color="error"
              title="Eliminar"
              @click="handleDelete(item)"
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
              Aún no hay potenciales clientes registrados
            </p>
            <p class="text-body-2 text-medium-emphasis mb-4">
              Crea el primero manualmente o importa tu lista JSON desde WhatsApp.
            </p>
            <div class="d-flex justify-center ga-2">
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
            </div>
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <SaasLeadFormDialog
      v-model="isFormDialogOpen"
      :lead="editingLead"
      :channel-options="channelOptions"
      :status-options="statusOptions"
      @saved="fetchLeads"
    />

    <SaasLeadImportDialog
      v-model="isImportDialogOpen"
      :channel-options="channelOptions"
      :status-options="statusOptions"
      @imported="handleImported"
    />

    <SaasSalesScriptsDialog
      v-model="isScriptsDialogOpen"
      @updated="fetchSalesScripts"
    />
  </div>
</template>
