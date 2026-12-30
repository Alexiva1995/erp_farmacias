<script setup>
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { ref, onMounted, watch, computed } from "vue";
import { useBrandingStore } from "@/stores/useBrandingStore";
import ProductFilters from "../ProductFilters.vue";
import AppMobilePagination from "@/components/AppMobilePagination.vue";

const props = defineProps({
  modelValue: { type: Boolean, required: true },
  selectedGroup: { type: Object, required: true },
});

const brandingStore = useBrandingStore();
const isRestaurant = computed(() => false);

const emit = defineEmits(["update:modelValue", "saved"]);

const products = ref([]);
const totalProduct = ref(0);
const loading = ref(false);

const selectedProducts = ref(new Set());

const initializeSelectedProducts = () => {
  selectedProducts.value.clear();
  if (props.selectedGroup?.products && Array.isArray(props.selectedGroup.products)) {
    props.selectedGroup.products.forEach((p) => {
      if (p && p.id) {
        selectedProducts.value.add(p.id);
      }
    });
  }
};

const page = ref(1);
const itemsPerPage = ref(5);
const sortBy = ref();
const orderBy = ref();

const filterSearchQuery = ref("");
const selectedLaboratory = ref(null);
const selectedOrigin = ref(null);
const stockStatusFilter = ref(null);
const startDate = ref(null);
const endDate = ref(null);
const isStrictSearch = ref(false);
const isLoadingFilters = ref(false);

const laboratories = ref([]);
const origins = ref([]);

const fetchSelectOptions = async () => {
  isLoadingFilters.value = true;
  try {
    const [labResponse, originResponse] = await Promise.all([
      axios.get("/laboratories"),
      axios.get("/origins"),
    ]);
    laboratories.value = labResponse.data;
    origins.value = originResponse.data;
  } catch (error) {
    console.error("Error al cargar opciones de los selects:", error);
    toast.error("No se pudieron cargar los filtros.");
  } finally {
    isLoadingFilters.value = false;
  }
};

const fetchProducts = async () => {
  if (!props.selectedGroup?.id) return;
  loading.value = true;
  const params = {
    q: filterSearchQuery.value,
    laboratoryId: selectedLaboratory.value,
    originId: selectedOrigin.value,
    ...(stockStatusFilter.value !== null && {
      hasStock: stockStatusFilter.value,
    }),
    isStrictSearch: isStrictSearch.value,
    page: page.value,
    itemsPerPage: itemsPerPage.value,
    sortBy: sortBy.value,
    orderBy: orderBy.value,
    startDate: startDate.value,
    endDate: endDate.value,
    // Filtrar productos sin grupo o del grupo actual
    withoutGroupOrCurrentGroup: props.selectedGroup.id,
  };
  Object.keys(params).forEach(
    (key) => (params[key] === null || params[key] === "") && delete params[key]
  );
  try {
    const response = await axios.get("/products", { params });
    products.value = response.data.data;
    totalProduct.value = response.data.total;

    products.value.forEach((product) => {
      if (product.group_id === props.selectedGroup.id) {
        selectedProducts.value.add(product.id);
      }
    });
  } catch (error) {
    console.error("Hubo un error al obtener los productos:", error);
    toast.error("Error al obtener los productos.");
  } finally {
    loading.value = false;
  }
};

const updateTableOptions = (options) => {
  page.value = options.page;
  itemsPerPage.value = options.itemsPerPage;
  sortBy.value = options.sortBy[0]?.key;
  orderBy.value = options.sortBy[0]?.order;
};

let debounceTimer;
watch(
  [
    page,
    itemsPerPage,
    sortBy,
    orderBy,
    filterSearchQuery,
    selectedLaboratory,
    selectedOrigin,
    stockStatusFilter,
    startDate,
    endDate,
    isStrictSearch,
  ],
  () => {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => fetchProducts(), 300);
  },
  { deep: true }
);

watch(
  [filterSearchQuery, selectedLaboratory, selectedOrigin, stockStatusFilter, startDate, endDate],
  () => {
    page.value = 1;
  }
);

const headers = [
  {
    title: "ID",
    key: "id",
    sortable: true,
    width: "1%",
    cellProps: { class: "col-compact-fit tabular-cell d-none d-sm-table-cell" },
    headerProps: { class: "col-compact-fit d-none d-sm-table-cell" },
  },
  { title: "Producto", key: "name", sortable: true },
  {
    title: "Acciones",
    key: "actions",
    sortable: false,
    align: "end",
    width: "1%",
    cellProps: { class: "col-compact-fit" },
    headerProps: { class: "col-compact-fit" },
  },
];

const handleClearForm = () => {
  selectedProducts.value.clear();
  page.value = 1;
  itemsPerPage.value = 5;

  handleClearFilters();
};

const handleAddProduct = async (product) => {
  selectedProducts.value.add(product.id);
};

const handleRemoveProduct = async (product) => {
  selectedProducts.value.delete(product.id);
};

const submitForm = async () => {
  if (!props.selectedGroup?.id) return;
  try {
    await axios.post(`/groups/${props.selectedGroup.id}/associate-products`, {
      productIds: [...selectedProducts.value],
    });

    toast.success(
      `Se actualizó el grupo "${props.selectedGroup.name}" con ${selectedProducts.value.size} productos asociados`
    );

    emit("saved");
    closeDialog();
  } catch (error) {
    console.log("Hubo un error al añadir los productos al grupo: ", error);
    toast.error("Hubo un error al añadir los productos al grupo");
  }
};

const closeDialog = () => {
  emit("update:modelValue", false);
  handleClearForm();
};

const handleClearFilters = () => {
  filterSearchQuery.value = "";
  selectedLaboratory.value = null;
  selectedOrigin.value = null;
  stockStatusFilter.value = null;
  startDate.value = null;
  endDate.value = null;
  sortBy.value = undefined;
  orderBy.value = undefined;
};

const handleSort = (sortOptions) => {
  if (sortOptions.key === undefined && sortOptions.order === undefined) {
    sortBy.value = undefined;
    orderBy.value = undefined;
  } else {
    sortBy.value = sortOptions.key;
    orderBy.value = sortOptions.order;
  }
};

watch(
  () => props.modelValue,
  (isVisible) => {
    if (isVisible) {
      initializeSelectedProducts();
      fetchProducts();
    }
  }
);

watch(
  () => props.selectedGroup,
  () => {
    if (props.modelValue) {
      initializeSelectedProducts();
      fetchProducts();
    }
  },
  { deep: true }
);

onMounted(() => {
  fetchSelectOptions();
  if (props.modelValue) {
    initializeSelectedProducts();
    fetchProducts();
  }
});
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="1000px"
    persistent
    :fullscreen="$vuetify.display.xs"
    :scrollable="true"
    @update:model-value="closeDialog"
  >
    <VCard class="d-flex flex-column overflow-hidden rounded-lg bg-surface">
      <!-- Cabecera neutra fija -->
      <div class="d-flex align-center justify-space-between gap-3 px-4 px-sm-5 py-3 bg-surface border-b flex-shrink-0">
        <div class="d-flex align-center gap-3 min-width-0">
          <VAvatar color="primary" variant="tonal" size="36" rounded="lg" class="flex-shrink-0">
            <VIcon icon="tabler-folders" size="20" />
          </VAvatar>
          <div class="min-width-0">
            <h2 class="dialog-title text-high-emphasis mb-0">
              Asociar productos
            </h2>
            <div class="dialog-subtitle text-medium-emphasis text-truncate">
              {{ props.selectedGroup.name }}
            </div>
          </div>
        </div>
        <VBtn
          icon
          variant="text"
          color="default"
          size="small"
          class="text-medium-emphasis flex-shrink-0"
          aria-label="Cerrar"
          @click="closeDialog"
        >
          <VIcon icon="tabler-x" size="20" />
          <VTooltip activator="parent" location="bottom">Cerrar</VTooltip>
        </VBtn>
      </div>

      <VCardText class="flex-grow-1 pa-3 pa-sm-4 bg-background" style="overflow-y: auto;">
        <ProductFilters
          v-model:searchQuery="filterSearchQuery"
          v-model:selectedLaboratory="selectedLaboratory"
          v-model:selectedOrigin="selectedOrigin"
          v-model:stockStatusFilter="stockStatusFilter"
          v-model:startDate="startDate"
          v-model:endDate="endDate"
          v-model:isStrictSearch="isStrictSearch"
          :laboratories="laboratories"
          :origins="origins"
          :loading="isLoadingFilters"
          mode="minimal"
          :show-add-button="false"
          :flat="true"
          class="mb-4 rounded-lg bg-surface border pa-3"
          @clear="handleClearFilters"
          @sort="handleSort"
        />

        <!-- Vista de escritorio -->
        <VCard variant="flat" class="d-none d-sm-block rounded-lg border overflow-hidden bg-surface">
          <VDataTableServer
            :items-per-page="itemsPerPage"
            :items-per-page-options="[5, 10, 25]"
            :page="page"
            :headers="headers"
            :items="products"
            :items-length="totalProduct"
            :loading="loading"
            density="compact"
            class="associate-products-table"
            @update:options="(options) => updateTableOptions(options)"
          >
            <template #item.id="{ item }">
              <a
                :href="'/inventory/traceability?q=' + item.id"
                target="_blank"
                class="id-mono id-link text-decoration-none text-medium-emphasis"
              >
                {{ item.id }}
              </a>
            </template>

            <template #item.name="{ item }">
              <div class="d-flex flex-column min-width-0 py-1">
                <span
                  class="product-row-title text-high-emphasis text-truncate"
                  :class="{ 'text-warning': item.psychotropic == 1 || item.psychotropic === true }"
                  style="max-inline-size: 520px;"
                  :title="item.name"
                >
                  {{ item.name || "—" }}
                  <span v-if="item.iva == 1 || item.iva === true" class="text-caption text-medium-emphasis font-weight-regular"> (G)</span>
                  <span v-if="item.is_colombian_origin == 1 || item.is_colombian_origin === true" class="text-caption text-medium-emphasis font-weight-regular"> (COL)</span>
                </span>
                <div class="d-flex align-center flex-wrap gap-1.5 mt-0-5">
                  <span v-if="!isRestaurant" class="text-caption text-medium-emphasis text-truncate" style="max-inline-size: 260px;">
                    {{ item.active_ingredient || item.presentation || "Sin especificación" }}
                  </span>
                  <span v-else class="text-caption text-medium-emphasis text-truncate" style="max-inline-size: 260px;">
                    {{ item.presentation || "S/P" }}{{ item.unit_of_measure ? ` (${item.unit_of_measure})` : "" }}
                  </span>
                  <span class="lab-badge text-truncate" style="max-inline-size: 200px;">
                    {{ item.laboratory?.name || "S/L" }}
                  </span>
                </div>
              </div>
            </template>

            <template #item.actions="{ item }">
              <div class="d-flex gap-1 justify-end">
                <VBtn
                  v-if="!selectedProducts.has(item.id)"
                  icon
                  variant="tonal"
                  color="success"
                  size="small"
                  @click="handleAddProduct(item)"
                >
                  <VIcon icon="tabler-plus" size="18" />
                  <VTooltip activator="parent">Añadir al grupo</VTooltip>
                </VBtn>
                <VBtn
                  v-else
                  icon
                  variant="tonal"
                  color="error"
                  size="small"
                  @click="handleRemoveProduct(item)"
                >
                  <VIcon icon="tabler-minus" size="18" />
                  <VTooltip activator="parent">Quitar del grupo</VTooltip>
                </VBtn>
              </div>
            </template>
          </VDataTableServer>
        </VCard>

        <!-- Vista móvil -->
        <div class="d-block d-sm-none">
          <div v-if="loading && products.length === 0" class="text-center py-10">
            <VProgressCircular indeterminate color="primary" />
          </div>
          <div v-else class="d-flex flex-column gap-2">
            <VCard
              v-for="item in products"
              :key="item.id"
              variant="flat"
              class="rounded-lg border bg-surface overflow-hidden"
            >
              <div class="pa-3">
                <div class="d-flex justify-space-between align-center mb-1 gap-2">
                  <div class="d-flex align-center gap-1.5 min-width-0">
                    <span class="id-mono text-medium-emphasis">#{{ item.id }}</span>
                    <span class="lab-badge text-truncate" style="max-inline-size: 150px;">
                      {{ item.laboratory?.name || "S/L" }}
                    </span>
                  </div>
                  <VChip
                    v-if="selectedProducts.has(item.id)"
                    color="success"
                    size="x-small"
                    variant="tonal"
                    class="font-weight-semibold flex-shrink-0"
                  >
                    Seleccionado
                  </VChip>
                </div>
                <div class="product-row-title text-high-emphasis text-truncate mt-1">
                  {{ item.name || "—" }}
                  <span v-if="item.iva == 1 || item.iva === true" class="text-caption text-medium-emphasis font-weight-regular"> (G)</span>
                  <span v-if="item.is_colombian_origin == 1 || item.is_colombian_origin === true" class="text-caption text-medium-emphasis font-weight-regular"> (COL)</span>
                </div>
                <div class="text-caption text-medium-emphasis text-truncate mt-0-5">
                  <span v-if="!isRestaurant">{{ item.active_ingredient || "Sin especificación" }}</span>
                  <span v-else>{{ item.presentation || "S/P" }}{{ item.unit_of_measure ? ` (${item.unit_of_measure})` : "" }}</span>
                </div>
              </div>

              <div class="d-flex justify-end px-3 py-2 border-t">
                <VBtn
                  v-if="!selectedProducts.has(item.id)"
                  color="success"
                  variant="tonal"
                  size="small"
                  prepend-icon="tabler-plus"
                  class="text-none font-weight-medium"
                  @click="handleAddProduct(item)"
                >
                  Añadir
                </VBtn>
                <VBtn
                  v-else
                  color="error"
                  variant="tonal"
                  size="small"
                  prepend-icon="tabler-minus"
                  class="text-none font-weight-medium"
                  @click="handleRemoveProduct(item)"
                >
                  Quitar
                </VBtn>
              </div>
            </VCard>

            <div class="mt-3">
              <AppMobilePagination
                :page="page"
                :items-per-page="itemsPerPage"
                :total-items="totalProduct"
                :loading="loading"
                @change="(options) => updateTableOptions(options)"
              />
            </div>
          </div>
        </div>
      </VCardText>

      <!-- Footer fijo alineado a la derecha -->
      <div class="d-flex align-center justify-end gap-2 px-4 px-sm-5 py-3 bg-surface border-t flex-shrink-0">
        <VBtn
          color="default"
          variant="outlined"
          height="38"
          class="text-none font-weight-medium footer-secondary-btn"
          @click="closeDialog"
        >
          Cancelar
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          height="38"
          prepend-icon="tabler-device-floppy"
          class="text-none font-weight-medium"
          @click="submitForm"
        >
          Guardar cambios
        </VBtn>
      </div>
    </VCard>
  </VDialog>
</template>

<style scoped>
.dialog-title {
  font-size: 1.0625rem;
  font-weight: 600;
  line-height: 1.3;
  letter-spacing: -0.01em;
}

.dialog-subtitle {
  font-size: 0.78rem;
  line-height: 1.35;
}

.mt-0-5 {
  margin-top: 2px;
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

.id-link:hover {
  color: rgb(var(--v-theme-primary)) !important;
}

.product-row-title {
  font-size: 0.875rem;
  font-weight: 600;
  line-height: 1.3;
}

.lab-badge {
  font-size: 0.72rem;
  font-weight: 600;
  color: rgb(var(--v-theme-primary));
  background-color: rgba(var(--v-theme-primary), 0.08);
  padding: 1px 6px;
  border-radius: 4px;
  line-height: 1.35;
}

:global(.v-theme--dark) .lab-badge {
  background-color: rgba(var(--v-theme-primary), 0.16);
}

.footer-secondary-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
}

.gap-1 { gap: 4px; }
.gap-1\.5 { gap: 6px; }
.gap-2 { gap: 8px; }
.gap-3 { gap: 12px; }

:deep(.associate-products-table .col-compact-fit) {
  inline-size: 1%;
  white-space: nowrap !important;
}

:deep(.associate-products-table th) {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
  font-size: 0.75rem !important;
  font-weight: 600 !important;
  text-transform: none !important;
  letter-spacing: normal !important;
  white-space: nowrap;
}

:deep(.associate-products-table td) {
  padding-block: 6px !important;
}
</style>
