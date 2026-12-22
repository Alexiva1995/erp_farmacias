<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'

const props = defineProps({
  tenants: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['updated', 'sellers-loaded'])

const activeSubTab = ref('directory')

// Directorio de vendedores
const sellers = ref([])
const isLoadingSellers = ref(false)
const sellerSearch = ref('')
const sellerActiveFilter = ref('all')

// Modal CRUD de vendedor
const isSellerDialogOpen = ref(false)
const isSavingSeller = ref(false)
const editingSellerId = ref(null)
const sellerErrors = ref({})
const sellerForm = reactive({
  code: '',
  name: '',
  email: '',
  phone: '',
  commission_type: 'percentage',
  commission_value: 10,
  monthly_goal_usd: 0,
  is_active: true,
  notes: '',
})

// Cartera asignada por vendedor
const isPortfolioDialogOpen = ref(false)
const isLoadingPortfolio = ref(false)
const selectedSeller = ref(null)
const portfolioTenants = ref([])

// Modal de reasignación de tenant
const isAssignDialogOpen = ref(false)
const isSavingAssign = ref(false)
const assignErrors = ref({})
const assignForm = reactive({
  tenant_id: '',
  seller_id: null,
  reason: '',
})

// Historial de reasignaciones
const assignments = ref([])
const isLoadingAssignments = ref(false)
const historyTenantFilter = ref(null)
const historySellerFilter = ref(null)

const commissionTypeOptions = [
  { title: 'Porcentaje sobre cobros (%)', value: 'percentage' },
  { title: 'Monto fijo por periodo (USD)', value: 'fixed' },
]

const sellerHeaders = [
  { title: 'Código', key: 'code', sortable: true },
  { title: 'Vendedor', key: 'name', sortable: true },
  { title: 'Comisión', key: 'commission_value', sortable: false },
  { title: 'Meta Mensual', key: 'monthly_goal_usd', align: 'end', sortable: true },
  { title: 'Cartera', key: 'tenants_count', align: 'center', sortable: true },
  { title: 'Estado', key: 'is_active', align: 'center', sortable: false },
  { title: 'Acciones', key: 'actions', align: 'end', sortable: false },
]

const portfolioHeaders = [
  { title: 'Empresa', key: 'company_name', sortable: true },
  { title: 'Vertical', key: 'vertical', sortable: false },
  { title: 'Plan', key: 'plan', sortable: false },
  { title: 'Estado', key: 'subscription_status', sortable: false },
  { title: 'Vencimiento', key: 'billing_date', sortable: false },
  { title: 'Acciones', key: 'actions', align: 'end', sortable: false },
]

const assignmentHeaders = [
  { title: 'Fecha', key: 'assigned_at', sortable: true },
  { title: 'Cliente (Tenant)', key: 'tenant', sortable: false },
  { title: 'Vendedor Anterior', key: 'previous_seller', sortable: false },
  { title: 'Nuevo Vendedor', key: 'new_seller', sortable: false },
  { title: 'Motivo', key: 'reason', sortable: false },
  { title: 'Responsable', key: 'assigned_by_name', sortable: false },
]

const selectableTenants = computed(() =>
  props.tenants
    .filter(t => !(t.is_orphan ?? t.raw?.is_orphan) && !(t.is_master ?? t.raw?.is_master))
    .map(t => ({
      title: `${t.company_name || t.id} (${t.id})`,
      value: t.id,
      seller_id: t.seller_id ?? null,
    })),
)

const sellerSelectItems = computed(() =>
  sellers.value.map(s => ({
    title: `${s.name} (${s.code})${s.is_active ? '' : ' [Inactivo]'}`,
    value: s.id,
  })),
)

const formatUsd = (val) =>
  `$${Number(val || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`

const formatDateTime = (iso) => {
  if (!iso) return '—'
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  return date.toLocaleString('es-ES', { dateStyle: 'short', timeStyle: 'short' })
}

const fetchSellers = async () => {
  isLoadingSellers.value = true
  try {
    const params = { per_page: 100 }
    if (sellerSearch.value) params.search = sellerSearch.value
    if (sellerActiveFilter.value !== 'all') {
      params.is_active = sellerActiveFilter.value === 'active' ? 1 : 0
    }
    const { data } = await axios.get('/central/saas/sellers', { params })
    sellers.value = data?.data || []
    emit('sellers-loaded', sellers.value)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar los vendedores SaaS.')
  } finally {
    isLoadingSellers.value = false
  }
}

const fetchAssignments = async () => {
  isLoadingAssignments.value = true
  try {
    const params = { per_page: 50 }
    if (historyTenantFilter.value) params.tenant_id = historyTenantFilter.value
    if (historySellerFilter.value) params.seller_id = historySellerFilter.value
    const { data } = await axios.get('/central/saas/sellers/assignments', { params })
    assignments.value = data?.data || []
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar el historial de reasignaciones.')
  } finally {
    isLoadingAssignments.value = false
  }
}

const openCreateSeller = () => {
  editingSellerId.value = null
  sellerErrors.value = {}
  Object.assign(sellerForm, {
    code: '',
    name: '',
    email: '',
    phone: '',
    commission_type: 'percentage',
    commission_value: 10,
    monthly_goal_usd: 0,
    is_active: true,
    notes: '',
  })
  isSellerDialogOpen.value = true
}

const openEditSeller = (seller) => {
  editingSellerId.value = seller.id
  sellerErrors.value = {}
  Object.assign(sellerForm, {
    code: seller.code || '',
    name: seller.name || '',
    email: seller.email || '',
    phone: seller.phone || '',
    commission_type: seller.commission_type || 'percentage',
    commission_value: Number(seller.commission_value || 0),
    monthly_goal_usd: Number(seller.monthly_goal_usd || 0),
    is_active: Boolean(seller.is_active),
    notes: seller.notes || '',
  })
  isSellerDialogOpen.value = true
}

const saveSeller = async () => {
  isSavingSeller.value = true
  sellerErrors.value = {}
  try {
    const payload = {
      ...sellerForm,
      email: sellerForm.email || null,
      phone: sellerForm.phone || null,
      notes: sellerForm.notes || null,
    }
    if (editingSellerId.value) {
      await axios.put(`/central/saas/sellers/${editingSellerId.value}`, payload)
      toast.success('Vendedor actualizado exitosamente.')
    } else {
      await axios.post('/central/saas/sellers', payload)
      toast.success('Vendedor creado exitosamente.')
    }
    isSellerDialogOpen.value = false
    await fetchSellers()
    emit('updated')
  } catch (error) {
    if (error?.response?.status === 422 && error?.response?.data?.errors) {
      sellerErrors.value = error.response.data.errors
    }
    toast.error(error?.response?.data?.message || 'No se pudo guardar el vendedor.')
  } finally {
    isSavingSeller.value = false
  }
}

const confirmDeleteSeller = async (seller) => {
  const confirmed = await confirmDialog({
    title: 'Eliminar vendedor',
    text: `¿Deseas eliminar lógicamente al vendedor "${seller.name}" (${seller.code})?`,
    confirmButtonText: 'Sí, eliminar',
  })
  if (!confirmed) return

  try {
    await axios.delete(`/central/saas/sellers/${seller.id}`)
    toast.success('Vendedor eliminado exitosamente.')
    await fetchSellers()
    emit('updated')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo eliminar el vendedor.')
  }
}

const openPortfolioDialog = async (seller) => {
  selectedSeller.value = seller
  portfolioTenants.value = []
  isPortfolioDialogOpen.value = true
  isLoadingPortfolio.value = true
  try {
    const { data } = await axios.get(`/central/saas/sellers/${seller.id}/portfolio`, {
      params: { per_page: 100 },
    })
    portfolioTenants.value = data?.data || []
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar la cartera del vendedor.')
  } finally {
    isLoadingPortfolio.value = false
  }
}

const openAssignDialog = (tenantId = '', currentSellerId = null) => {
  assignErrors.value = {}
  assignForm.tenant_id = tenantId || ''
  assignForm.seller_id = currentSellerId ?? null
  assignForm.reason = ''
  isAssignDialogOpen.value = true
}

const submitAssignment = async () => {
  if (!assignForm.tenant_id) {
    toast.error('Selecciona el cliente (tenant) a asignar.')
    return
  }
  isSavingAssign.value = true
  assignErrors.value = {}
  try {
    await axios.post('/central/saas/sellers/assign-tenant', {
      tenant_id: assignForm.tenant_id,
      seller_id: assignForm.seller_id || null,
      reason: assignForm.reason || null,
    })
    toast.success('Cartera del cliente actualizada exitosamente.')
    isAssignDialogOpen.value = false
    await Promise.all([fetchSellers(), fetchAssignments()])
    if (isPortfolioDialogOpen.value && selectedSeller.value) {
      await openPortfolioDialog(selectedSeller.value)
    }
    emit('updated')
  } catch (error) {
    if (error?.response?.status === 422 && error?.response?.data?.errors) {
      assignErrors.value = error.response.data.errors
    }
    toast.error(error?.response?.data?.message || 'No se pudo actualizar la asignación.')
  } finally {
    isSavingAssign.value = false
  }
}

onMounted(async () => {
  await Promise.all([fetchSellers(), fetchAssignments()])
})

defineExpose({
  reload: () => Promise.all([fetchSellers(), fetchAssignments()]),
})
</script>

<template>
  <VCardText class="pa-5">
    <div class="d-flex flex-wrap align-center justify-space-between ga-3 mb-4">
      <div>
        <h3 class="text-h6 font-weight-bold mb-0">
          Vendedores y Asignación de Cartera
        </h3>
        <p class="text-caption text-medium-emphasis mb-0">
          Gestiona vendedores SaaS, consulta sus clientes asignados y audita cada reasignación de cartera.
        </p>
      </div>

      <div class="d-flex flex-wrap ga-2">
        <VBtn
          color="primary"
          variant="outlined"
          prepend-icon="tabler-transfer"
          @click="openAssignDialog()"
        >
          Reasignar Cliente
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-user-plus"
          @click="openCreateSeller"
        >
          Nuevo Vendedor
        </VBtn>
      </div>
    </div>

    <VTabs v-model="activeSubTab" color="primary" density="compact" class="mb-4 border-b">
      <VTab value="directory" prepend-icon="tabler-users">
        Directorio ({{ sellers.length }})
      </VTab>
      <VTab value="history" prepend-icon="tabler-history">
        Historial de Reasignaciones ({{ assignments.length }})
      </VTab>
    </VTabs>

    <VWindow v-model="activeSubTab">
      <!-- Subpestaña: Directorio -->
      <VWindowItem value="directory">
        <VRow align="center" class="mb-3">
          <VCol cols="12" sm="5">
            <VTextField
              v-model="sellerSearch"
              density="compact"
              variant="outlined"
              placeholder="Buscar por nombre, código o correo..."
              prepend-inner-icon="tabler-search"
              hide-details
              clearable
              @keyup.enter="fetchSellers"
              @click:clear="fetchSellers"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VSelect
              v-model="sellerActiveFilter"
              :items="[
                { title: 'Todos', value: 'all' },
                { title: 'Solo activos', value: 'active' },
                { title: 'Solo inactivos', value: 'inactive' },
              ]"
              density="compact"
              variant="outlined"
              hide-details
              @update:model-value="fetchSellers"
            />
          </VCol>
          <VCol cols="12" sm="3" class="d-flex justify-end">
            <VBtn
              variant="tonal"
              color="primary"
              prepend-icon="tabler-refresh"
              :loading="isLoadingSellers"
              @click="fetchSellers"
            >
              Actualizar
            </VBtn>
          </VCol>
        </VRow>

        <VDataTable
          :headers="sellerHeaders"
          :items="sellers"
          :loading="isLoadingSellers"
          density="comfortable"
          hover
          no-data-text="No hay vendedores SaaS registrados todavía."
        >
          <template #item.code="{ item }">
            <VChip size="x-small" variant="tonal" color="primary" class="font-weight-bold">
              {{ item.code }}
            </VChip>
          </template>

          <template #item.name="{ item }">
            <div class="d-flex flex-column py-1">
              <span class="font-weight-bold">{{ item.name }}</span>
              <span class="text-caption text-medium-emphasis">
                {{ item.email || 'Sin correo' }}{{ item.phone ? ` · ${item.phone}` : '' }}
              </span>
            </div>
          </template>

          <template #item.commission_value="{ item }">
            <VChip
              size="small"
              variant="tonal"
              :color="item.commission_type === 'fixed' ? 'info' : 'primary'"
            >
              {{ item.commission_type === 'fixed'
                ? `Fija: ${formatUsd(item.commission_value)}`
                : `${Number(item.commission_value || 0).toFixed(2)}% sobre cobros`
              }}
            </VChip>
          </template>

          <template #item.monthly_goal_usd="{ item }">
            {{ formatUsd(item.monthly_goal_usd) }}
          </template>

          <template #item.tenants_count="{ item }">
            <VBtn
              size="small"
              variant="tonal"
              color="info"
              prepend-icon="tabler-building-store"
              @click="openPortfolioDialog(item)"
            >
              {{ item.tenants_count ?? 0 }}
            </VBtn>
          </template>

          <template #item.is_active="{ item }">
            <VChip
              size="x-small"
              :color="item.is_active ? 'success' : 'secondary'"
              variant="tonal"
            >
              {{ item.is_active ? 'Activo' : 'Inactivo' }}
            </VChip>
          </template>

          <template #item.actions="{ item }">
            <div class="d-flex justify-end ga-1">
              <VBtn
                icon="tabler-briefcase"
                variant="text"
                size="small"
                color="info"
                title="Ver cartera asignada"
                @click="openPortfolioDialog(item)"
              />
              <VBtn
                icon="tabler-edit"
                variant="text"
                size="small"
                color="primary"
                title="Editar vendedor"
                @click="openEditSeller(item)"
              />
              <VBtn
                icon="tabler-trash"
                variant="text"
                size="small"
                color="error"
                title="Eliminar vendedor"
                @click="confirmDeleteSeller(item)"
              />
            </div>
          </template>
        </VDataTable>
      </VWindowItem>

      <!-- Subpestaña: Historial de reasignaciones -->
      <VWindowItem value="history">
        <VRow align="center" class="mb-3">
          <VCol cols="12" sm="5">
            <VSelect
              v-model="historyTenantFilter"
              :items="selectableTenants"
              label="Filtrar por cliente"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="fetchAssignments"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VSelect
              v-model="historySellerFilter"
              :items="sellerSelectItems"
              label="Filtrar por vendedor"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="fetchAssignments"
            />
          </VCol>
          <VCol cols="12" sm="3" class="d-flex justify-end">
            <VBtn
              variant="tonal"
              color="primary"
              prepend-icon="tabler-refresh"
              :loading="isLoadingAssignments"
              @click="fetchAssignments"
            >
              Actualizar
            </VBtn>
          </VCol>
        </VRow>

        <VDataTable
          :headers="assignmentHeaders"
          :items="assignments"
          :loading="isLoadingAssignments"
          density="comfortable"
          hover
          no-data-text="Sin movimientos de asignación de cartera registrados."
        >
          <template #item.assigned_at="{ item }">
            <span class="text-caption">{{ formatDateTime(item.assigned_at) }}</span>
          </template>

          <template #item.tenant="{ item }">
            <div class="d-flex flex-column">
              <span class="font-weight-medium">{{ item.tenant?.company_name || item.tenant_id }}</span>
              <span class="text-caption text-medium-emphasis">{{ item.tenant_id }}</span>
            </div>
          </template>

          <template #item.previous_seller="{ item }">
            <span v-if="item.previous_seller">{{ item.previous_seller.name }} ({{ item.previous_seller.code }})</span>
            <span v-else class="text-medium-emphasis">Sin asignar</span>
          </template>

          <template #item.new_seller="{ item }">
            <VChip v-if="item.new_seller" size="x-small" color="success" variant="tonal">
              {{ item.new_seller.name }} ({{ item.new_seller.code }})
            </VChip>
            <VChip v-else size="x-small" color="secondary" variant="tonal">
              Sin vendedor
            </VChip>
          </template>

          <template #item.reason="{ item }">
            <span class="text-body-2">{{ item.reason || '—' }}</span>
          </template>

          <template #item.assigned_by_name="{ item }">
            <span class="text-caption text-medium-emphasis">{{ item.assigned_by_name || 'Sistema' }}</span>
          </template>
        </VDataTable>
      </VWindowItem>
    </VWindow>

    <!-- MODAL: Crear / Editar Vendedor -->
    <VDialog v-model="isSellerDialogOpen" max-width="600" persistent>
      <VCard class="rounded-lg">
        <VCardTitle class="pa-5 d-flex align-center justify-space-between">
          <span class="text-h6 font-weight-bold">
            {{ editingSellerId ? 'Editar Vendedor SaaS' : 'Nuevo Vendedor SaaS' }}
          </span>
          <VBtn icon="tabler-x" variant="text" size="small" @click="isSellerDialogOpen = false" />
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-5">
          <VRow>
            <VCol cols="12" sm="4">
              <VTextField
                v-model="sellerForm.code"
                label="Código *"
                placeholder="VEND-01"
                variant="outlined"
                density="comfortable"
                :error-messages="sellerErrors.code"
              />
            </VCol>
            <VCol cols="12" sm="8">
              <VTextField
                v-model="sellerForm.name"
                label="Nombre completo *"
                variant="outlined"
                density="comfortable"
                :error-messages="sellerErrors.name"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model="sellerForm.email"
                label="Correo electrónico"
                type="email"
                variant="outlined"
                density="comfortable"
                :error-messages="sellerErrors.email"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model="sellerForm.phone"
                label="Teléfono"
                variant="outlined"
                density="comfortable"
                :error-messages="sellerErrors.phone"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VSelect
                v-model="sellerForm.commission_type"
                :items="commissionTypeOptions"
                label="Tipo de comisión *"
                variant="outlined"
                density="comfortable"
                :error-messages="sellerErrors.commission_type"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model.number="sellerForm.commission_value"
                :label="sellerForm.commission_type === 'fixed' ? 'Monto fijo USD *' : 'Porcentaje (%) *'"
                type="number"
                min="0"
                step="0.01"
                variant="outlined"
                density="comfortable"
                :error-messages="sellerErrors.commission_value"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model.number="sellerForm.monthly_goal_usd"
                label="Meta mensual (USD)"
                type="number"
                min="0"
                step="0.01"
                variant="outlined"
                density="comfortable"
                :error-messages="sellerErrors.monthly_goal_usd"
              />
            </VCol>
            <VCol cols="12" sm="6" class="d-flex align-center">
              <VSwitch
                v-model="sellerForm.is_active"
                color="success"
                label="Vendedor activo"
                hide-details
              />
            </VCol>
            <VCol cols="12">
              <VTextarea
                v-model="sellerForm.notes"
                label="Notas"
                rows="2"
                variant="outlined"
                density="comfortable"
                :error-messages="sellerErrors.notes"
              />
            </VCol>
          </VRow>
        </VCardText>
        <VDivider />
        <VCardActions class="pa-4 justify-end ga-2">
          <VBtn variant="outlined" @click="isSellerDialogOpen = false">
            Cancelar
          </VBtn>
          <VBtn
            color="primary"
            :loading="isSavingSeller"
            :disabled="isSavingSeller"
            @click="saveSeller"
          >
            {{ editingSellerId ? 'Guardar Cambios' : 'Crear Vendedor' }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Cartera asignada de vendedor -->
    <VDialog v-model="isPortfolioDialogOpen" max-width="820">
      <VCard class="rounded-lg">
        <VCardTitle class="pa-5 d-flex align-center justify-space-between">
          <div>
            <div class="text-h6 font-weight-bold">
              Cartera de {{ selectedSeller?.name }}
            </div>
            <div class="text-caption text-medium-emphasis">
              Código: {{ selectedSeller?.code }} · Clientes asignados: {{ portfolioTenants.length }}
            </div>
          </div>
          <VBtn icon="tabler-x" variant="text" size="small" @click="isPortfolioDialogOpen = false" />
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-4">
          <VDataTable
            :headers="portfolioHeaders"
            :items="portfolioTenants"
            :loading="isLoadingPortfolio"
            density="comfortable"
            no-data-text="Este vendedor aún no tiene clientes asignados."
          >
            <template #item.company_name="{ item }">
              <div class="d-flex flex-column">
                <span class="font-weight-bold">{{ item.company_name || item.id }}</span>
                <span class="text-caption text-medium-emphasis">{{ item.id }}</span>
              </div>
            </template>

            <template #item.subscription_status="{ item }">
              <VChip
                size="x-small"
                variant="tonal"
                :color="item.subscription_status_color || 'success'"
              >
                {{ item.subscription_status_label || item.subscription_status }}
              </VChip>
            </template>

            <template #item.actions="{ item }">
              <VBtn
                size="small"
                variant="text"
                color="primary"
                prepend-icon="tabler-transfer"
                @click="openAssignDialog(item.id, selectedSeller?.id)"
              >
                Reasignar
              </VBtn>
            </template>
          </VDataTable>
        </VCardText>
        <VDivider />
        <VCardActions class="pa-4 justify-end">
          <VBtn variant="outlined" @click="isPortfolioDialogOpen = false">
            Cerrar
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- MODAL: Reasignar cliente a vendedor -->
    <VDialog v-model="isAssignDialogOpen" max-width="520" persistent>
      <VCard class="rounded-lg">
        <VCardTitle class="pa-5 d-flex align-center justify-space-between">
          <span class="text-h6 font-weight-bold">Asignar / Reasignar Cliente</span>
          <VBtn icon="tabler-x" variant="text" size="small" @click="isAssignDialogOpen = false" />
        </VCardTitle>
        <VDivider />
        <VCardText class="pa-5">
          <VRow>
            <VCol cols="12">
              <VSelect
                v-model="assignForm.tenant_id"
                :items="selectableTenants"
                label="Cliente (Tenant) *"
                variant="outlined"
                density="comfortable"
                :error-messages="assignErrors.tenant_id"
              />
            </VCol>
            <VCol cols="12">
              <VSelect
                v-model="assignForm.seller_id"
                :items="sellerSelectItems"
                label="Nuevo Vendedor (vacío para desasignar)"
                variant="outlined"
                density="comfortable"
                clearable
                :error-messages="assignErrors.seller_id"
              />
            </VCol>
            <VCol cols="12">
              <VTextarea
                v-model="assignForm.reason"
                label="Motivo de la reasignación"
                placeholder="Ej. Cambio de zona comercial, rotación de equipo..."
                rows="3"
                variant="outlined"
                density="comfortable"
                :error-messages="assignErrors.reason"
              />
            </VCol>
          </VRow>
        </VCardText>
        <VDivider />
        <VCardActions class="pa-4 justify-end ga-2">
          <VBtn variant="outlined" @click="isAssignDialogOpen = false">
            Cancelar
          </VBtn>
          <VBtn
            color="primary"
            :loading="isSavingAssign"
            :disabled="isSavingAssign"
            @click="submitAssignment"
          >
            Guardar Asignación
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </VCardText>
</template>
