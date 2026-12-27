<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import axios from '@/plugins/axios'
import AppFilterBase from '@/components/AppFilterBase.vue'
import AppEmptyState from '@/components/AppEmptyState.vue'
import LaboratoryEditDialog from '@/components/dialogs/LaboratoryEditDialog.vue'
import LaboratoryGroupDialog from '@/components/dialogs/LaboratoryGroupDialog.vue'
import LaboratoryMergeDialog from '@/components/dialogs/LaboratoryMergeDialog.vue'
import MasterLaboratoryDetailDialog from '@/components/dialogs/MasterLaboratoryDetailDialog.vue'
import MasterLaboratoryDuplicatesDialog from '@/components/dialogs/MasterLaboratoryDuplicatesDialog.vue'
import MasterLaboratoryLongNamesDialog from '@/components/dialogs/MasterLaboratoryLongNamesDialog.vue'
import { toast } from '@/plugins/sweetalert'
import Swal from 'sweetalert2'
import { useAbility } from '@casl/vue'

const { can } = useAbility()
const router = useRouter()

// --- Estado global ---
const activeTab = ref('laboratories')
const laboratories = ref([])
const allLaboratoriesForSelect = ref([])
const groups = ref([])
const loading = ref(false)
const totalLabs = ref(0)

// --- Filtros y paginación ---
const searchQuery = ref('')
const selectedGroupId = ref(null)
const onlyEmpty = ref(false)
const hasSuppliers = ref(false)
const page = ref(1)
const itemsPerPage = ref(15)
const sortBy = ref('products_count')
const orderBy = ref('desc')
const groupSearch = ref('')

// --- Diálogos ---
const isLabDialogOpen = ref(false)
const isGroupDialogOpen = ref(false)
const isMergeDialogOpen = ref(false)
const isDetailDialogOpen = ref(false)
const isDuplicatesDialogOpen = ref(false)
const isLongNamesDialogOpen = ref(false)

const currentLab = ref({ id: null, name: '', group_id: null })
const currentGroup = ref({ id: null, name: '', laboratory_ids: [] })
const mergeInitialLab = ref(null)
const selectedDetailLab = ref({ id: null, name: '' })

const isSavingLab = ref(false)
const isSavingGroup = ref(false)
const isPurgingEmpty = ref(false)

let searchDebounce = null

const headers = [
  { title: 'ID', key: 'id', sortable: true, width: '80px' },
  { title: 'Laboratorio', key: 'name', sortable: true },
  { title: 'Grupo Corporativo', key: 'group', sortable: false },
  { title: 'Productos Master', key: 'products_count', sortable: true, align: 'center', width: '140px' },
  { title: 'Farmacias', key: 'branches_count', sortable: false, align: 'center', width: '140px' },
  { title: 'Proveedores', key: 'suppliers_count', sortable: false, align: 'center', width: '140px' },
  { title: 'Acciones', key: 'actions', sortable: false, align: 'center', width: '190px' },
]

const groupHeaders = [
  { title: 'ID', key: 'id', sortable: true, width: '80px' },
  { title: 'Grupo Corporativo', key: 'name', sortable: true },
  { title: 'Laboratorios', key: 'labs_count', sortable: true, align: 'center', width: '140px' },
  { title: 'Productos Master', key: 'products_count', sortable: true, align: 'center', width: '150px' },
  { title: 'Acciones', key: 'actions', sortable: false, align: 'center', width: '120px' },
]

const filteredGroups = computed(() => {
  if (!groupSearch.value) return groups.value
  const lower = groupSearch.value.toLowerCase()
  return groups.value.filter(g => g.name.toLowerCase().includes(lower))
})

const formatNumber = val => {
  const num = Number(val || 0)
  return num % 1 === 0 ? num.toString() : num.toFixed(2).replace('.', ',')
}

const fetchLabs = async () => {
  loading.value = true
  try {
    const params = {
      search: searchQuery.value || undefined,
      group_id: selectedGroupId.value || undefined,
      only_empty: onlyEmpty.value ? 1 : undefined,
      has_suppliers: hasSuppliers.value ? 1 : undefined,
      page: page.value,
      itemsPerPage: itemsPerPage.value,
      sortBy: sortBy.value,
      orderBy: orderBy.value,
    }
    const { data } = await axios.get('/master-catalog/laboratories', { params })
    laboratories.value = Array.isArray(data?.data) ? data.data : []
    totalLabs.value = Number(data?.total || 0)
  } catch (error) {
    console.error('Error al cargar laboratorios maestros:', error)
    toast.error(error.response?.data?.message || 'Error al obtener el listado de laboratorios maestros.')
  } finally {
    loading.value = false
  }
}

const fetchAllLabsForSelect = async () => {
  try {
    const { data } = await axios.get('/master-catalog/laboratories/all')
    allLaboratoriesForSelect.value = Array.isArray(data?.data) ? data.data : []
  } catch (error) {
    console.error('Error al cargar laboratorios maestros para select:', error)
  }
}

const fetchGroups = async () => {
  try {
    const { data } = await axios.get('/master-catalog/laboratories/groups')
    groups.value = Array.isArray(data) ? data : []
  } catch (error) {
    console.error('Error al cargar grupos corporativos maestros:', error)
  }
}

const refreshAll = async () => {
  await Promise.all([fetchLabs(), fetchGroups(), fetchAllLabsForSelect()])
}

const openDetailDialog = lab => {
  selectedDetailLab.value = { id: lab.id, name: lab.name }
  isDetailDialogOpen.value = true
}

const openLabEdit = (lab = null) => {
  currentLab.value = lab
    ? { id: lab.id, name: lab.name, group_id: lab.group_id }
    : { id: null, name: '', group_id: null }
  isLabDialogOpen.value = true
}

const openGroupEdit = (group = null) => {
  currentGroup.value = group
    ? { id: group.id, name: group.name, laboratory_ids: group.laboratories?.map(l => l.id) || [] }
    : { id: null, name: '', laboratory_ids: [] }
  isGroupDialogOpen.value = true
}

const openMergeDialog = (lab = null) => {
  mergeInitialLab.value = lab
  isMergeDialogOpen.value = true
}

const goToMasterProducts = lab => {
  router.push({ path: '/master/products', query: { laboratoryId: lab.id } })
}

const clearFilters = () => {
  searchQuery.value = ''
  selectedGroupId.value = null
  onlyEmpty.value = false
  hasSuppliers.value = false
  page.value = 1
  fetchLabs()
}

const saveLab = async labData => {
  if (!labData.name || !labData.name.trim()) {
    toast.error('El nombre es obligatorio.')
    return
  }
  isSavingLab.value = true
  try {
    await axios.post('/master-catalog/laboratories', labData)
    toast.success('Laboratorio guardado y sincronizado.')
    isLabDialogOpen.value = false
    await refreshAll()
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al guardar el laboratorio.')
  } finally {
    isSavingLab.value = false
  }
}

const saveGroup = async groupData => {
  if (!groupData.name || !groupData.name.trim()) {
    toast.error('El nombre del grupo es obligatorio.')
    return
  }
  isSavingGroup.value = true
  try {
    await axios.post('/master-catalog/laboratories/groups', groupData)
    toast.success('Grupo corporativo guardado y sincronizado.')
    isGroupDialogOpen.value = false
    await refreshAll()
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al guardar el grupo.')
  } finally {
    isSavingGroup.value = false
  }
}

const deleteLab = async id => {
  const result = await Swal.fire({
    title: '¿Borrar laboratorio del Master?',
    text: 'Los productos asociados en el Catálogo Maestro quedarán sin laboratorio asignado.',
    icon: 'warning',
    showCancelButton: true,
    confirmButtonText: 'Sí, borrar',
    cancelButtonText: 'Cancelar',
    reverseButtons: true,
  })
  if (!result.isConfirmed) return

  try {
    await axios.delete(`/master-catalog/laboratories/${id}`)
    toast.success('Laboratorio eliminado y productos desvinculados.')
    await refreshAll()
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al eliminar el laboratorio.')
  }
}

const purgeEmptyLabs = async () => {
  const result = await Swal.fire({
    title: '¿Eliminar laboratorios sin productos?',
    text: 'Se eliminarán todos los laboratorios que tengan 0 productos asociados en el Catálogo Maestro. GENERALES/GENERAL permanecen protegidos.',
    icon: 'warning',
    showCancelButton: true,
    confirmButtonText: 'Sí, eliminar vacíos',
    cancelButtonText: 'Cancelar',
    reverseButtons: true,
  })
  if (!result.isConfirmed) return

  isPurgingEmpty.value = true
  try {
    const { data } = await axios.post('/master-catalog/laboratories/purge-empty', {
      protect_generales: true,
    })
    toast.success(data?.message || 'Laboratorios sin productos eliminados correctamente.')
    await refreshAll()
  } catch (error) {
    console.error('Error al eliminar laboratorios vacíos:', error)
    toast.error(error.response?.data?.message || 'Error al eliminar laboratorios sin productos.')
  } finally {
    isPurgingEmpty.value = false
  }
}

const deleteGroup = async id => {
  const result = await Swal.fire({
    title: '¿Eliminar grupo corporativo?',
    text: 'Los laboratorios asociados quedarán sin grupo asignado.',
    icon: 'warning',
    showCancelButton: true,
    confirmButtonText: 'Sí, eliminar',
    cancelButtonText: 'Cancelar',
    reverseButtons: true,
  })
  if (!result.isConfirmed) return

  try {
    await axios.delete(`/master-catalog/laboratories/groups/${id}`)
    toast.success('Grupo eliminado correctamente.')
    await refreshAll()
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al eliminar el grupo.')
  }
}

const updateTableOptions = o => {
  page.value = o.page
  itemsPerPage.value = o.itemsPerPage
  if (o.sortBy?.length) {
    sortBy.value = o.sortBy[0].key
    orderBy.value = o.sortBy[0].order
  }
}

const getBranchesTooltip = lab => {
  if (!lab.branches?.length) return 'Sin presencia en farmacias'
  return lab.branches
    .slice(0, 8)
    .map(b => `${b.name}: ${b.products_count} prod. (${formatNumber(b.stock)} und.)`)
    .join(' | ')
}

const getSuppliersTooltip = lab => {
  if (!lab.suppliers?.length) return 'Sin proveedores con ofertas vigentes'
  return lab.suppliers
    .slice(0, 8)
    .map(s => `${s.supplier_name}: ${s.skus_count} SKUs`)
    .join(' | ')
}

watch(searchQuery, () => {
  page.value = 1
  clearTimeout(searchDebounce)
  searchDebounce = setTimeout(() => {
    fetchLabs()
  }, 300)
})

watch([selectedGroupId, onlyEmpty, hasSuppliers], () => {
  page.value = 1
  fetchLabs()
})

watch([page, itemsPerPage, sortBy, orderBy], () => {
  fetchLabs()
})

onMounted(() => {
  refreshAll()
})

onUnmounted(() => {
  clearTimeout(searchDebounce)
})
</script>

<template>
  <VContainer
    fluid
    class="pa-0"
  >
    <VAlert
      type="info"
      variant="tonal"
      color="primary"
      density="compact"
      class="mb-4"
      border="start"
    >
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <div>
          <strong>CATÁLOGO MAESTRO GLOBAL (tovaerp_master) — Laboratorios y Grupos Corporativos</strong>
          <span class="text-body-2 ms-2">
            Visualiza productos en farmacias, proveedores enlazados, auditoría de duplicados y sincronización global.
          </span>
        </div>
        <VChip
          color="primary"
          size="small"
          variant="flat"
        >
          MASTER
        </VChip>
      </div>
    </VAlert>

    <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-4">
      <VTabs
        v-model="activeTab"
        color="primary"
      >
        <VTab value="laboratories">
          <VIcon
            icon="tabler-flask"
            class="me-2"
            size="18"
          />
          Laboratorios
        </VTab>
        <VTab value="groups">
          <VIcon
            icon="tabler-layers-intersect"
            class="me-2"
            size="18"
          />
          Grupos Corporativos
          <VChip
            class="ms-2"
            size="x-small"
            color="primary"
            variant="tonal"
          >
            {{ groups.length }}
          </VChip>
        </VTab>
      </VTabs>

      <div class="d-flex align-center ga-2 flex-wrap">
        <VBtn
          v-if="can('manage', 'admin')"
          color="error"
          variant="tonal"
          prepend-icon="tabler-trash"
          :loading="isPurgingEmpty"
          @click="purgeEmptyLabs"
        >
          Limpiar sin productos
        </VBtn>
        <VBtn
          v-if="can('manage', 'admin')"
          color="error"
          variant="outlined"
          prepend-icon="tabler-alert-triangle"
          @click="isLongNamesDialogOpen = true"
        >
          Analizar nombres largos
        </VBtn>
        <VBtn
          color="warning"
          variant="tonal"
          prepend-icon="tabler-git-merge"
          @click="isDuplicatesDialogOpen = true"
        >
          Verificar Duplicados
        </VBtn>
        <VBtn
          color="primary"
          variant="outlined"
          prepend-icon="tabler-arrows-join-2"
          @click="openMergeDialog()"
        >
          Fusionar
        </VBtn>
      </div>
    </div>

    <VWindow v-model="activeTab">
      <!-- TAB LABORATORIOS -->
      <VWindowItem value="laboratories">
        <AppFilterBase
          v-model:search="searchQuery"
          :show-advanced="false"
          :show-add="true"
          add-button-text="Añadir Laboratorio"
          @clear="clearFilters"
          @add="openLabEdit()"
        />

        <VRow class="mt-2 mb-1 align-center">
          <VCol
            cols="12"
            sm="6"
            md="4"
          >
            <VAutocomplete
              v-model="selectedGroupId"
              :items="groups"
              item-title="name"
              item-value="id"
              placeholder="Filtrar por grupo corporativo..."
              variant="outlined"
              density="compact"
              clearable
              hide-details
            />
          </VCol>
          <VCol
            cols="auto"
          >
            <VCheckbox
              v-model="hasSuppliers"
              label="Con proveedores activos"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol
            cols="auto"
          >
            <VCheckbox
              v-model="onlyEmpty"
              label="Solo sin productos (0)"
              density="compact"
              hide-details
            />
          </VCol>
        </VRow>

        <VCard class="rounded-lg border mt-3 overflow-hidden">
          <VCardTitle class="d-flex align-center pa-4">
            <span class="text-h6 font-weight-bold">Laboratorios en Catálogo Maestro</span>
            <VSpacer />
            <VChip
              size="small"
              color="primary"
              variant="tonal"
              class="font-weight-bold"
            >
              {{ totalLabs }} LABORATORIOS
            </VChip>
          </VCardTitle>

          <VDivider />

          <VDataTableServer
            :headers="headers"
            :items="laboratories"
            :items-length="totalLabs"
            :loading="loading"
            :sort-by="[{ key: sortBy, order: orderBy }]"
            density="compact"
            hover
            @update:options="updateTableOptions"
          >
            <template #item.id="{ item }">
              <span class="font-weight-bold text-primary">#{{ item.id }}</span>
            </template>

            <template #item.name="{ item }">
              <VBtn
                variant="text"
                color="primary"
                class="text-none font-weight-bold pa-0"
                @click="openDetailDialog(item)"
              >
                <span class="text-uppercase">{{ item.name }}</span>
              </VBtn>
            </template>

            <template #item.group="{ item }">
              <VChip
                v-if="item.group"
                color="primary"
                size="x-small"
                variant="tonal"
                class="text-uppercase"
              >
                {{ item.group.name }}
              </VChip>
              <span
                v-else
                class="text-caption text-medium-emphasis"
              >
                Sin grupo
              </span>
            </template>

            <template #item.products_count="{ item }">
              <VChip
                :color="item.products_count > 0 ? 'primary' : 'secondary'"
                size="x-small"
                variant="tonal"
                label
              >
                {{ item.products_count }}
              </VChip>
            </template>

            <template #item.branches_count="{ item }">
              <VTooltip
                :text="getBranchesTooltip(item)"
                location="top"
              >
                <template #activator="{ props: tooltipProps }">
                  <VChip
                    v-bind="tooltipProps"
                    :color="item.branches_count > 0 ? 'info' : 'secondary'"
                    size="x-small"
                    variant="tonal"
                    label
                    class="cursor-pointer"
                    @click="openDetailDialog(item)"
                  >
                    {{ item.branches_count }} farm.
                  </VChip>
                </template>
              </VTooltip>
            </template>

            <template #item.suppliers_count="{ item }">
              <VTooltip
                :text="getSuppliersTooltip(item)"
                location="top"
              >
                <template #activator="{ props: tooltipProps }">
                  <VChip
                    v-bind="tooltipProps"
                    :color="item.suppliers_count > 0 ? 'success' : 'secondary'"
                    size="x-small"
                    variant="tonal"
                    label
                    class="cursor-pointer"
                    @click="openDetailDialog(item)"
                  >
                    {{ item.suppliers_count }} prov.
                  </VChip>
                </template>
              </VTooltip>
            </template>

            <template #item.actions="{ item }">
              <div class="d-flex align-center justify-center ga-1">
                <VTooltip
                  text="Ver farmacias, proveedores y productos"
                  location="top"
                >
                  <template #activator="{ props: tooltipProps }">
                    <IconBtn
                      v-bind="tooltipProps"
                      color="info"
                      size="small"
                      @click="openDetailDialog(item)"
                    >
                      <VIcon
                        icon="tabler-building-store"
                        size="18"
                      />
                    </IconBtn>
                  </template>
                </VTooltip>

                <VTooltip
                  text="Ver en Productos Master"
                  location="top"
                >
                  <template #activator="{ props: tooltipProps }">
                    <IconBtn
                      v-bind="tooltipProps"
                      color="secondary"
                      size="small"
                      @click="goToMasterProducts(item)"
                    >
                      <VIcon
                        icon="tabler-eye"
                        size="18"
                      />
                    </IconBtn>
                  </template>
                </VTooltip>

                <VTooltip
                  text="Fusionar laboratorios"
                  location="top"
                >
                  <template #activator="{ props: tooltipProps }">
                    <IconBtn
                      v-bind="tooltipProps"
                      color="primary"
                      size="small"
                      @click="openMergeDialog(item)"
                    >
                      <VIcon
                        icon="tabler-arrows-join-2"
                        size="18"
                      />
                    </IconBtn>
                  </template>
                </VTooltip>

                <VTooltip
                  text="Editar"
                  location="top"
                >
                  <template #activator="{ props: tooltipProps }">
                    <IconBtn
                      v-bind="tooltipProps"
                      color="warning"
                      size="small"
                      @click="openLabEdit(item)"
                    >
                      <VIcon
                        icon="tabler-edit"
                        size="18"
                      />
                    </IconBtn>
                  </template>
                </VTooltip>

                <VTooltip
                  v-if="can('manage', 'admin')"
                  text="Eliminar"
                  location="top"
                >
                  <template #activator="{ props: tooltipProps }">
                    <IconBtn
                      v-bind="tooltipProps"
                      color="error"
                      size="small"
                      @click="deleteLab(item.id)"
                    >
                      <VIcon
                        icon="tabler-trash"
                        size="18"
                      />
                    </IconBtn>
                  </template>
                </VTooltip>
              </div>
            </template>

            <template #no-data>
              <AppEmptyState
                title="No se encontraron laboratorios en el Master"
                message="Ajusta los filtros o crea un nuevo laboratorio para el catálogo maestro."
                icon="tabler-flask"
              >
                <template #actions>
                  <VBtn
                    color="primary"
                    variant="flat"
                    prepend-icon="tabler-plus"
                    @click="openLabEdit()"
                  >
                    Crear Laboratorio
                  </VBtn>
                </template>
              </AppEmptyState>
            </template>
          </VDataTableServer>
        </VCard>
      </VWindowItem>

      <!-- TAB GRUPOS CORPORATIVOS -->
      <VWindowItem value="groups">
        <AppFilterBase
          v-model:search="groupSearch"
          :show-advanced="false"
          :show-add="true"
          add-button-text="Añadir Grupo"
          @clear="groupSearch = ''"
          @add="openGroupEdit()"
        />

        <VCard class="rounded-lg border overflow-hidden mt-4">
          <VCardTitle class="d-flex align-center pa-4">
            <span class="text-h6 font-weight-bold">Grupos Corporativos (Master)</span>
            <VSpacer />
            <VChip
              size="small"
              color="primary"
              variant="tonal"
              class="font-weight-bold"
            >
              {{ filteredGroups.length }} GRUPOS
            </VChip>
          </VCardTitle>

          <VDivider />

          <VDataTable
            :headers="groupHeaders"
            :items="filteredGroups"
            density="compact"
            hover
          >
            <template #item.id="{ item }">
              <span class="font-weight-bold text-primary">#{{ item.id }}</span>
            </template>

            <template #item.name="{ item }">
              <span class="font-weight-bold text-uppercase">{{ item.name }}</span>
            </template>

            <template #item.labs_count="{ item }">
              <VChip
                :color="item.labs_count > 0 ? 'info' : 'secondary'"
                size="x-small"
                variant="tonal"
                label
              >
                {{ item.labs_count }}
              </VChip>
            </template>

            <template #item.products_count="{ item }">
              <VChip
                :color="item.products_count > 0 ? 'primary' : 'secondary'"
                size="x-small"
                variant="tonal"
                label
              >
                {{ item.products_count }}
              </VChip>
            </template>

            <template #item.actions="{ item }">
              <div class="d-flex align-center justify-center ga-1">
                <IconBtn
                  color="warning"
                  size="small"
                  @click="openGroupEdit(item)"
                >
                  <VIcon
                    icon="tabler-edit"
                    size="18"
                  />
                </IconBtn>
                <IconBtn
                  v-if="can('manage', 'admin')"
                  color="error"
                  size="small"
                  @click="deleteGroup(item.id)"
                >
                  <VIcon
                    icon="tabler-trash"
                    size="18"
                  />
                </IconBtn>
              </div>
            </template>

            <template #no-data>
              <AppEmptyState
                title="No se encontraron grupos corporativos"
                message="Registra grupos para organizar los laboratorios del catálogo maestro."
                icon="tabler-layers-intersect"
              />
            </template>
          </VDataTable>
        </VCard>
      </VWindowItem>
    </VWindow>

    <!-- DIÁLOGOS -->
    <LaboratoryEditDialog
      v-model="isLabDialogOpen"
      :lab="currentLab"
      :groups="groups"
      :enable-brand-groups="true"
      :is-restaurant="false"
      :loading="isSavingLab"
      @save="saveLab"
    />

    <LaboratoryGroupDialog
      v-model="isGroupDialogOpen"
      :group="currentGroup"
      :laboratories="allLaboratoriesForSelect"
      :loading="isSavingGroup"
      @save="saveGroup"
    />

    <LaboratoryMergeDialog
      v-model:is-dialog-visible="isMergeDialogOpen"
      :laboratories="allLaboratoriesForSelect"
      :initial-laboratory="mergeInitialLab"
      :is-restaurant="false"
      merge-endpoint="/master-catalog/laboratories/merge"
      @merged="refreshAll"
    />

    <MasterLaboratoryDetailDialog
      v-model="isDetailDialogOpen"
      :laboratory-id="selectedDetailLab.id"
      :laboratory-name="selectedDetailLab.name"
    />

    <MasterLaboratoryDuplicatesDialog
      v-model="isDuplicatesDialogOpen"
      @changed="refreshAll"
    />

    <MasterLaboratoryLongNamesDialog
      v-model="isLongNamesDialogOpen"
      @changed="refreshAll"
    />
  </VContainer>
</template>
