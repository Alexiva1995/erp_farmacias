<script setup>
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import axios from '@/plugins/axios'
import AppEmptyState from '@/components/AppEmptyState.vue'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    required: true,
  },
  laboratoryId: {
    type: Number,
    default: null,
  },
  laboratoryName: {
    type: String,
    default: '',
  },
})

const emit = defineEmits(['update:modelValue'])

const router = useRouter()
const activeTab = ref('branches')
const loading = ref(false)
const detail = ref(null)
const productsPage = ref(1)
const productsSearch = ref('')
let searchTimeout = null

const dialogVisible = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const summary = computed(() => detail.value?.summary || {
  products_count: 0,
  branches_count: 0,
  branches_total_stock: 0,
  suppliers_count: 0,
  supplier_offers_count: 0,
})

const branches = computed(() => detail.value?.branches || [])
const suppliers = computed(() => detail.value?.suppliers || [])
const directLinks = computed(() => detail.value?.direct_supplier_links || [])
const productsList = computed(() => detail.value?.products?.data || [])
const productsTotal = computed(() => Number(detail.value?.products?.total || 0))
const productsPerPage = computed(() => Number(detail.value?.products?.per_page || 15))
const productsTotalPages = computed(() => Math.max(1, Math.ceil(productsTotal.value / productsPerPage.value)))

const displayName = computed(() => detail.value?.laboratory?.name || props.laboratoryName || 'Laboratorio')
const displayGroup = computed(() => detail.value?.laboratory?.group?.name || null)

const branchHeaders = [
  { title: 'Farmacia / Tenant', key: 'name', sortable: true },
  { title: 'Productos Activos', key: 'products_count', align: 'center', sortable: true },
  { title: 'Stock Total', key: 'stock', align: 'end', sortable: true },
]

const supplierHeaders = [
  { title: 'Proveedor', key: 'supplier_name', sortable: true },
  { title: 'SKUs Ofertados', key: 'skus_count', align: 'center', sortable: true },
  { title: 'Unidades Disp.', key: 'quantity', align: 'end', sortable: true },
  { title: 'Último Catálogo', key: 'catalog_date', align: 'center', sortable: true },
]

const directLinkHeaders = [
  { title: 'Proveedor', key: 'supplier_name', sortable: true },
  { title: 'Teléfono', key: 'phone', sortable: false },
  { title: 'Origen', key: 'source', align: 'center', sortable: false },
]

const productHeaders = [
  { title: 'ID', key: 'id', width: '90px', sortable: false },
  { title: 'Producto', key: 'name', sortable: false },
  { title: 'Código de Barras', key: 'barcode', width: '160px', sortable: false },
  { title: 'Principio Activo', key: 'active_ingredient', sortable: false },
]

const formatNumber = val => {
  const num = Number(val || 0)
  return num % 1 === 0 ? num.toString() : num.toFixed(2).replace('.', ',')
}

const fetchDetail = async () => {
  if (!props.laboratoryId) return
  loading.value = true
  try {
    const { data } = await axios.get(`/master-catalog/laboratories/${props.laboratoryId}`, {
      params: {
        products_page: productsPage.value,
        products_per_page: 15,
        products_search: productsSearch.value || undefined,
      },
    })
    detail.value = data?.data || null
  } catch (error) {
    console.error('Error al cargar detalle del laboratorio maestro:', error)
    toast.error(error.response?.data?.message || 'Error al cargar el detalle del laboratorio.')
  } finally {
    loading.value = false
  }
}

const openInMasterProducts = () => {
  if (!props.laboratoryId) return
  dialogVisible.value = false
  router.push({ path: '/master/products', query: { laboratoryId: props.laboratoryId } })
}

watch(
  () => [props.modelValue, props.laboratoryId],
  ([visible, labId]) => {
    if (visible && labId) {
      activeTab.value = 'branches'
      productsPage.value = 1
      productsSearch.value = ''
      fetchDetail()
    }
  },
)

watch(productsPage, () => {
  if (props.modelValue && props.laboratoryId) {
    fetchDetail()
  }
})

watch(productsSearch, () => {
  if (!props.modelValue || !props.laboratoryId) return
  productsPage.value = 1
  clearTimeout(searchTimeout)
  searchTimeout = setTimeout(() => {
    fetchDetail()
  }, 350)
})
</script>

<template>
  <VDialog
    v-model="dialogVisible"
    max-width="960"
    scrollable
  >
    <VCard class="rounded-lg">
      <VCardTitle class="d-flex align-center justify-space-between pa-4">
        <div class="d-flex align-center ga-3">
          <VAvatar
            color="primary"
            variant="tonal"
            size="40"
          >
            <VIcon
              icon="tabler-flask"
              size="22"
            />
          </VAvatar>
          <div>
            <div class="d-flex align-center ga-2 flex-wrap">
              <span class="text-h6 font-weight-bold text-uppercase">{{ displayName }}</span>
              <VChip
                v-if="props.laboratoryId"
                size="x-small"
                color="primary"
                variant="tonal"
              >
                #{{ props.laboratoryId }}
              </VChip>
              <VChip
                v-if="displayGroup"
                size="x-small"
                color="info"
                variant="tonal"
              >
                {{ displayGroup }}
              </VChip>
            </div>
            <div class="text-caption text-medium-emphasis">
              Información consolidada de farmacias, proveedores y productos en el Catálogo Maestro
            </div>
          </div>
        </div>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          @click="dialogVisible = false"
        />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4">
        <!-- Resumen KPI -->
        <VRow class="mb-3">
          <VCol
            cols="6"
            md="3"
          >
            <VCard
              variant="tonal"
              color="primary"
              class="pa-3"
            >
              <div class="text-caption text-uppercase">
                Productos Master
              </div>
              <div class="text-h5 font-weight-bold">
                {{ summary.products_count }}
              </div>
            </VCard>
          </VCol>
          <VCol
            cols="6"
            md="3"
          >
            <VCard
              variant="tonal"
              color="info"
              class="pa-3"
            >
              <div class="text-caption text-uppercase">
                Farmacias
              </div>
              <div class="text-h5 font-weight-bold">
                {{ summary.branches_count }}
              </div>
            </VCard>
          </VCol>
          <VCol
            cols="6"
            md="3"
          >
            <VCard
              variant="tonal"
              color="success"
              class="pa-3"
            >
              <div class="text-caption text-uppercase">
                Stock Total
              </div>
              <div class="text-h5 font-weight-bold">
                {{ formatNumber(summary.branches_total_stock) }}
              </div>
            </VCard>
          </VCol>
          <VCol
            cols="6"
            md="3"
          >
            <VCard
              variant="tonal"
              color="warning"
              class="pa-3"
            >
              <div class="text-caption text-uppercase">
                Proveedores
              </div>
              <div class="text-h5 font-weight-bold">
                {{ summary.suppliers_count }}
              </div>
            </VCard>
          </VCol>
        </VRow>

        <VTabs
          v-model="activeTab"
          color="primary"
          class="mb-4"
        >
          <VTab value="branches">
            <VIcon
              icon="tabler-building-store"
              size="18"
              class="me-2"
            />
            Farmacias ({{ branches.length }})
          </VTab>
          <VTab value="suppliers">
            <VIcon
              icon="tabler-truck-delivery"
              size="18"
              class="me-2"
            />
            Proveedores ({{ suppliers.length }})
          </VTab>
          <VTab value="products">
            <VIcon
              icon="tabler-pill"
              size="18"
              class="me-2"
            />
            Productos Master ({{ summary.products_count }})
          </VTab>
        </VTabs>

        <div v-if="loading && !detail">
          <VSkeletonLoader
            v-for="i in 4"
            :key="i"
            type="list-item-two-line"
            class="mb-2"
          />
        </div>

        <VWindow
          v-else
          v-model="activeTab"
        >
          <!-- Farmacias -->
          <VWindowItem value="branches">
            <VDataTable
              v-if="branches.length"
              :headers="branchHeaders"
              :items="branches"
              density="compact"
              hover
            >
              <template #item.name="{ item }">
                <span class="font-weight-medium">{{ item.name }}</span>
              </template>
              <template #item.products_count="{ item }">
                <VChip
                  color="info"
                  size="x-small"
                  variant="tonal"
                  label
                >
                  {{ item.products_count }}
                </VChip>
              </template>
              <template #item.stock="{ item }">
                <VChip
                  :color="item.stock > 0 ? 'success' : 'secondary'"
                  size="x-small"
                  variant="tonal"
                  label
                >
                  {{ formatNumber(item.stock) }}
                </VChip>
              </template>
            </VDataTable>
            <AppEmptyState
              v-else
              title="Sin presencia en farmacias"
              message="Ninguna farmacia o tenant tiene productos activos asignados a este laboratorio."
              icon="tabler-building-store"
            />
          </VWindowItem>

          <!-- Proveedores -->
          <VWindowItem value="suppliers">
            <div v-if="suppliers.length">
              <div class="text-subtitle-2 font-weight-bold mb-2">
                Proveedores con ofertas vigentes (últimos 30 días)
              </div>
              <VDataTable
                :headers="supplierHeaders"
                :items="suppliers"
                density="compact"
                hover
                class="mb-4"
              >
                <template #item.supplier_name="{ item }">
                  <span class="font-weight-medium text-uppercase">{{ item.supplier_name }}</span>
                </template>
                <template #item.skus_count="{ item }">
                  <VChip
                    color="primary"
                    size="x-small"
                    variant="tonal"
                    label
                  >
                    {{ item.skus_count }}
                  </VChip>
                </template>
                <template #item.quantity="{ item }">
                  <VChip
                    color="success"
                    size="x-small"
                    variant="tonal"
                    label
                  >
                    {{ formatNumber(item.quantity) }}
                  </VChip>
                </template>
                <template #item.catalog_date="{ item }">
                  <span class="text-caption">{{ item.catalog_date || '—' }}</span>
                </template>
              </VDataTable>
            </div>

            <div v-if="directLinks.length">
              <div class="text-subtitle-2 font-weight-bold mb-2">
                Vínculos directos laboratorio–proveedor
              </div>
              <VDataTable
                :headers="directLinkHeaders"
                :items="directLinks"
                density="compact"
                hover
              >
                <template #item.phone="{ item }">
                  <span>{{ item.phone || '—' }}</span>
                </template>
                <template #item.source="{ item }">
                  <VChip
                    size="x-small"
                    color="info"
                    variant="tonal"
                  >
                    {{ item.source }}
                  </VChip>
                </template>
              </VDataTable>
            </div>

            <AppEmptyState
              v-if="!suppliers.length && !directLinks.length"
              title="Sin proveedores enlazados"
              message="No hay ofertas vigentes ni vínculos directos registrados para este laboratorio."
              icon="tabler-truck-delivery"
            />
          </VWindowItem>

          <!-- Productos Master -->
          <VWindowItem value="products">
            <VRow class="mb-3 align-center">
              <VCol
                cols="12"
                md="8"
              >
                <VTextField
                  v-model="productsSearch"
                  placeholder="Buscar producto por nombre o código de barras..."
                  prepend-inner-icon="tabler-search"
                  variant="outlined"
                  density="compact"
                  clearable
                  hide-details
                />
              </VCol>
              <VCol
                cols="12"
                md="4"
                class="d-flex justify-end"
              >
                <VBtn
                  color="primary"
                  variant="outlined"
                  size="small"
                  prepend-icon="tabler-external-link"
                  @click="openInMasterProducts"
                >
                  Abrir en Productos Master
                </VBtn>
              </VCol>
            </VRow>

            <VDataTable
              v-if="productsList.length"
              :headers="productHeaders"
              :items="productsList"
              :loading="loading"
              density="compact"
              hover
            >
              <template #item.id="{ item }">
                <span class="font-weight-bold text-primary">#{{ item.id }}</span>
              </template>
              <template #item.name="{ item }">
                <span class="font-weight-medium">{{ item.name }}</span>
              </template>
              <template #item.barcode="{ item }">
                <span class="text-caption">{{ item.barcode || '—' }}</span>
              </template>
              <template #item.active_ingredient="{ item }">
                <span class="text-caption">{{ item.active_ingredient || '—' }}</span>
              </template>
              <template #bottom>
                <div
                  v-if="productsTotalPages > 1"
                  class="d-flex justify-center pa-3"
                >
                  <VPagination
                    v-model="productsPage"
                    :length="productsTotalPages"
                    density="compact"
                    total-visible="5"
                  />
                </div>
              </template>
            </VDataTable>

            <AppEmptyState
              v-else
              title="Sin productos en Master"
              message="No se encontraron productos asociados a este laboratorio en el Catálogo Maestro."
              icon="tabler-pill"
            />
          </VWindowItem>
        </VWindow>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 d-flex justify-end ga-2">
        <VBtn
          variant="outlined"
          color="secondary"
          @click="dialogVisible = false"
        >
          Cerrar
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          prepend-icon="tabler-external-link"
          @click="openInMasterProducts"
        >
          Ver en Productos Master
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
