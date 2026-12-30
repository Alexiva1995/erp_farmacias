<script setup>
import AppEmptyState from "@/components/AppEmptyState.vue";
import IncompleteProductsMobileCards from "@/components/IncompleteProductsMobileCards.vue";
import BarcodeScannerDialog from "@/components/dialogs/BarcodeScannerDialog.vue";
import { useProductPermissions } from "@/composables/useProductPermissions";
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { computed, onUnmounted, ref } from "vue";

const brandingStore = useBrandingStore();
const { canEdit } = useProductPermissions();
const isRestaurant = computed(() => brandingStore.settings.business_type === "restaurant");

const props = defineProps({
  products: { type: Array, required: true },
  loading: { type: Boolean, default: false },
  totalProduct: { type: Number, required: true },
  itemsPerPage: { type: Number, required: true },
  page: { type: Number, required: true },
  sortBy: { type: String, default: undefined },
  orderBy: { type: String, default: "asc" },
  productWithError: { type: [Number, null], default: null },
  errorMessage: { type: String, default: "" },
  laboratories: { type: Array, default: () => [] },
  origins: { type: Array, default: () => [] },
});

const sortByModel = computed(() => {
  if (!props.sortBy) return [];
  return [{ key: props.sortBy, order: props.orderBy || "asc" }];
});

const emit = defineEmits([
  "update:options",
  "update-product",
  "laboratory-created",
  "origin-created",
]);

const editingProductId = ref(null);
const editingBarcode = ref("");
const editingLaboratoryId = ref(null);
const editingOriginId = ref(null);
const searchInput = ref("");
const currentEditingProduct = ref(null);
const isScannerVisible = ref(false);
const isSaving = ref(false);
const copiedProductId = ref(null);
let copyTimer = null;

// Headers con la misma distribución fluida y compacta que ProductTable.vue
const headers = computed(() => {
  const list = [
    {
      title: "ID",
      key: "id",
      sortable: true,
      width: "1%",
      cellClass: "tabular-cell text-medium-emphasis d-none d-sm-table-cell text-no-wrap",
      headerClass: "d-none d-sm-table-cell text-no-wrap",
      cellProps: { class: "col-compact-fit tabular-cell d-none d-sm-table-cell" },
      headerProps: { class: "col-compact-fit d-none d-sm-table-cell" },
    },
    {
      title: brandingStore.labels?.productSingular || "Producto",
      key: "name",
      sortable: true,
      cellProps: { class: "col-product-fluid" },
      headerProps: { class: "col-product-fluid" },
    },
    {
      title: "Código de barras",
      key: "barcode",
      sortable: true,
      width: "1%",
      cellProps: { class: "col-compact-fit" },
      headerProps: { class: "col-compact-fit" },
    },
    {
      title: isRestaurant.value ? "Marca" : "Laboratorio",
      key: "laboratory",
      sortable: true,
      width: "1%",
      cellProps: { class: "col-compact-fit" },
      headerProps: { class: "col-compact-fit" },
    },
  ];

  if (!isRestaurant.value) {
    list.push({
      title: "Origen",
      key: "origin",
      sortable: true,
      width: "1%",
      cellProps: { class: "col-compact-fit" },
      headerProps: { class: "col-compact-fit" },
    });
  }

  list.push({
    title: "Acciones",
    key: "actions",
    sortable: false,
    align: "end",
    width: "1%",
    cellProps: { class: "col-compact-fit col-actions-sticky" },
    headerProps: { class: "col-compact-fit col-actions-sticky" },
  });

  return list;
});

const isGenericLabName = (name) => {
  const normalized = String(name || "").trim().toUpperCase();
  return normalized === "" || normalized === "S/L" || normalized === "SIN LABORATORIO";
};

const isMissing = (product, field) => {
  if (!product) return false;
  if (field === "barcode") return !String(product.barcode || "").trim();
  if (field === "laboratory") return !product.laboratory_id || isGenericLabName(product.laboratory?.name);
  if (field === "origin") return !isRestaurant.value && !product.origin_id;
  return false;
};

const copyBarcode = async (item) => {
  if (!item?.barcode) return;
  try {
    if (typeof navigator !== "undefined" && navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(String(item.barcode));
    }
    copiedProductId.value = item.id;
    clearTimeout(copyTimer);
    copyTimer = setTimeout(() => {
      copiedProductId.value = null;
    }, 1500);
  } catch (e) {
    toast.error("No se pudo copiar el código de barras.");
  }
};

const createLaboratory = async (name) => {
  try {
    const response = await axios.post("/laboratories", { name });
    toast.success("Laboratorio creado con éxito");
    emit("laboratory-created", response.data.laboratory);
    return response.data.laboratory;
  } catch (err) {
    const errorMsg =
      err.response?.data?.errors?.name?.[0] ||
      err.response?.data?.message ||
      "Error al crear el laboratorio";
    toast.error(errorMsg);
    throw err;
  }
};

const createOrigin = async (name) => {
  try {
    const response = await axios.post("/origins", { name });
    toast.success("Origen creado con éxito");
    emit("origin-created", response.data.origin);
    return response.data.origin;
  } catch (err) {
    const errorMsg =
      err.response?.data?.errors?.name?.[0] ||
      err.response?.data?.message ||
      "Error al crear el origen";
    toast.error(errorMsg);
    throw err;
  }
};

const saveInlineEdit = async (product) => {
  if (!product) return;

  const payload = {
    id: product.id,
  };

  if (canEdit.value) {
    if (editingBarcode.value !== undefined && String(editingBarcode.value).trim() !== "") {
      payload.barcode = String(editingBarcode.value).trim();
    }
    if (editingLaboratoryId.value !== undefined && editingLaboratoryId.value !== null) {
      payload.laboratory_id = editingLaboratoryId.value;
    }
    if (!isRestaurant.value && editingOriginId.value !== undefined && editingOriginId.value !== null) {
      payload.origin_id = editingOriginId.value;
    }
  }

  isSaving.value = true;
  try {
    await emit("update-product", payload);
    cancelEdit();
  } catch (error) {
    console.error("Error saving product:", error);
  } finally {
    isSaving.value = false;
  }
};

const startEdit = (product) => {
  if (!canEdit.value) return;
  editingProductId.value = product.id;
  editingBarcode.value = product.barcode || "";
  editingLaboratoryId.value = isMissing(product, "laboratory") ? null : (product.laboratory_id || null);
  editingOriginId.value = product.origin_id || null;
  currentEditingProduct.value = product;
  searchInput.value = "";
};

const cancelEdit = () => {
  editingProductId.value = null;
  editingBarcode.value = "";
  editingLaboratoryId.value = null;
  editingOriginId.value = null;
  currentEditingProduct.value = null;
  searchInput.value = "";
  isSaving.value = false;
};

const handleLaboratorySearch = (search) => {
  searchInput.value = search;
};

const handleOriginSearch = (search) => {
  searchInput.value = search;
};

const handleCreateLaboratoryOnEnter = async () => {
  if (!searchInput.value?.trim()) return;
  const labName = searchInput.value.trim();
  if (props.laboratories.some((lab) => lab.name.toLowerCase() === labName.toLowerCase())) {
    toast.error("Ya existe un laboratorio con ese nombre");
    return;
  }
  try {
    const newLab = await createLaboratory(labName);
    editingLaboratoryId.value = newLab.id;
    if (currentEditingProduct.value) await saveInlineEdit(currentEditingProduct.value);
  } catch (err) {
    console.error(err);
  }
};

const handleCreateOriginOnEnter = async () => {
  if (!searchInput.value?.trim()) return;
  const originName = searchInput.value.trim();
  if (props.origins.some((origin) => origin.name.toLowerCase() === originName.toLowerCase())) {
    toast.error("Ya existe un origen con ese nombre");
    return;
  }
  try {
    const newOrigin = await createOrigin(originName);
    editingOriginId.value = newOrigin.id;
    if (currentEditingProduct.value) await saveInlineEdit(currentEditingProduct.value);
  } catch (err) {
    console.error(err);
  }
};

const openScanner = (product) => {
  currentEditingProduct.value = product;
  isScannerVisible.value = true;
};

const handleScan = (code) => {
  editingBarcode.value = code;
  isScannerVisible.value = false;
  if (currentEditingProduct.value) {
    saveInlineEdit(currentEditingProduct.value);
  }
};

onUnmounted(() => {
  clearTimeout(copyTimer);
});
</script>

<template>
  <VCard class="rounded-lg border shadow-sm overflow-hidden bg-surface">
    <!-- Vista de escritorio (paridad visual con ProductTable.vue) -->
    <div class="d-none d-sm-block">
      <VDataTableServer
        :headers="headers"
        :items="props.products"
        :items-length="props.totalProduct"
        :items-per-page="props.itemsPerPage"
        :items-per-page-options="[10, 25, 50, 100]"
        :page="props.page"
        :loading="props.loading"
        :sort-by="sortByModel"
        class="products-table-desktop"
        density="compact"
        item-value="id"
        @update:options="(opts) => emit('update:options', opts)"
      >
        <template #no-data>
          <AppEmptyState
            title="Todo completo"
            message="No se encontraron productos pendientes de código de barras, laboratorio u origen."
            icon="tabler-circle-check"
          />
        </template>

        <!-- ID neutro monospace con enlace directo a trazabilidad -->
        <template #item.id="{ item }">
          <a
            :href="'/inventory/traceability?q=' + item.id"
            target="_blank"
            class="text-decoration-none id-mono text-medium-emphasis id-link"
          >
            {{ item.id }}
          </a>
        </template>

        <!-- Producto: escala tipográfica idéntica a ProductTable.vue, sin duplicar laboratorio ni badge Sin precio -->
        <template #item.name="{ item }">
          <div class="d-flex align-center gap-x-2 py-1">
            <div class="d-flex flex-column min-width-0 flex-grow-1">
              <div class="d-flex align-center gap-1 min-width-0">
                <span
                  class="product-row-title text-high-emphasis text-truncate"
                  :class="{
                    'text-warning': item.psychotropic == 1 || item.psychotropic === true,
                  }"
                  :title="item.name"
                >
                  {{ item.name || "—" }}
                  <span v-if="item.iva == 1 || item.iva === true" class="text-caption text-medium-emphasis font-weight-regular"> (G)</span>
                  <span v-if="item.is_colombian_origin == 1 || item.is_colombian_origin === true" class="text-caption text-medium-emphasis font-weight-regular"> (COL)</span>
                </span>
              </div>
              <div class="d-flex align-center gap-1 product-meta-line min-width-0 mt-0-5">
                <span class="text-caption text-medium-emphasis text-truncate">
                  {{ item.active_ingredient || item.presentation || "Sin especificación" }}
                </span>
              </div>
            </div>
          </div>
        </template>

        <!-- Código de barras -->
        <template #item.barcode="{ item }">
          <template v-if="editingProductId === item.id && canEdit && isMissing(item, 'barcode')">
            <VTextField
              v-model="editingBarcode"
              density="compact"
              variant="outlined"
              class="field-barcode-input"
              autofocus
              placeholder="Código..."
              append-inner-icon="tabler-camera"
              hide-details
              :error="props.productWithError === item.id"
              @keyup.enter="saveInlineEdit(item)"
              @click:append-inner="openScanner(item)"
            />
          </template>
          <template v-else>
            <div v-if="!isMissing(item, 'barcode')" class="d-inline-flex align-center gap-1">
              <span class="barcode-mono text-xs text-high-emphasis">{{ item.barcode }}</span>
              <VBtn
                icon
                variant="text"
                size="x-small"
                color="default"
                class="copy-btn text-medium-emphasis"
                @click.stop="copyBarcode(item)"
              >
                <VIcon
                  :icon="copiedProductId === item.id ? 'tabler-check' : 'tabler-copy'"
                  size="13"
                  :class="copiedProductId === item.id ? 'text-success' : ''"
                />
                <VTooltip activator="parent" location="top">
                  {{ copiedProductId === item.id ? "Copiado" : "Copiar código" }}
                </VTooltip>
              </VBtn>
            </div>
            <VChip
              v-else
              size="x-small"
              color="warning"
              variant="tonal"
              class="font-weight-medium missing-chip"
              :class="{ 'cursor-pointer': canEdit }"
              @click="startEdit(item)"
            >
              Falta código
            </VChip>
          </template>
        </template>

        <!-- Laboratorio / Marca -->
        <template #item.laboratory="{ item }">
          <template v-if="editingProductId === item.id && canEdit && isMissing(item, 'laboratory')">
            <VAutocomplete
              v-model="editingLaboratoryId"
              :items="props.laboratories"
              item-title="name"
              item-value="id"
              density="compact"
              variant="outlined"
              class="field-autocomplete-input"
              :placeholder="isRestaurant ? 'Buscar marca...' : 'Buscar lab...'"
              clearable
              hide-details
              autofocus
              :no-data-text="
                searchInput && searchInput.trim()
                  ? 'Presiona Enter para crear ' + searchInput
                  : 'No hay opciones disponibles.'
              "
              @keydown.enter.prevent="
                searchInput && searchInput.trim() && !editingLaboratoryId
                  ? handleCreateLaboratoryOnEnter()
                  : saveInlineEdit(item)
              "
              @update:search="handleLaboratorySearch"
            />
          </template>
          <template v-else>
            <span
              v-if="!isMissing(item, 'laboratory')"
              class="lab-badge text-truncate d-inline-block"
              :title="item.laboratory?.name"
            >
              {{ item.laboratory?.name }}
            </span>
            <VChip
              v-else
              size="x-small"
              color="warning"
              variant="tonal"
              class="font-weight-medium missing-chip"
              :class="{ 'cursor-pointer': canEdit }"
              @click="startEdit(item)"
            >
              {{ isRestaurant ? "Falta marca" : "Falta laboratorio" }}
            </VChip>
          </template>
        </template>

        <!-- Origen -->
        <template v-if="!isRestaurant" #item.origin="{ item }">
          <template v-if="editingProductId === item.id && canEdit && isMissing(item, 'origin')">
            <VAutocomplete
              v-model="editingOriginId"
              :items="props.origins"
              item-title="name"
              item-value="id"
              density="compact"
              variant="outlined"
              class="field-autocomplete-input"
              placeholder="Buscar origen..."
              clearable
              hide-details
              autofocus
              :no-data-text="
                searchInput && searchInput.trim()
                  ? 'Presiona Enter para crear ' + searchInput
                  : 'No hay opciones disponibles.'
              "
              @keydown.enter.prevent="
                searchInput && searchInput.trim() && !editingOriginId
                  ? handleCreateOriginOnEnter()
                  : saveInlineEdit(item)
              "
              @update:search="handleOriginSearch"
            />
          </template>
          <template v-else>
            <span v-if="!isMissing(item, 'origin')" class="text-xs text-high-emphasis">
              {{ item.origin?.name }}
            </span>
            <VChip
              v-else
              size="x-small"
              color="warning"
              variant="tonal"
              class="font-weight-medium missing-chip"
              :class="{ 'cursor-pointer': canEdit }"
              @click="startEdit(item)"
            >
              Falta origen
            </VChip>
          </template>
        </template>

        <!-- Acciones (ícono neutro de trazo fino) -->
        <template #item.actions="{ item }">
          <div class="d-flex align-center justify-end gap-1">
            <template v-if="editingProductId === item.id">
              <VBtn
                icon
                variant="text"
                color="success"
                size="small"
                :loading="isSaving"
                @click="saveInlineEdit(item)"
              >
                <VIcon icon="tabler-check" size="18" />
                <VTooltip activator="parent" location="top">Guardar</VTooltip>
              </VBtn>
              <VBtn
                icon
                variant="text"
                color="default"
                size="small"
                class="text-medium-emphasis"
                :disabled="isSaving"
                @click="cancelEdit"
              >
                <VIcon icon="tabler-x" size="18" />
                <VTooltip activator="parent" location="top">Cancelar</VTooltip>
              </VBtn>
            </template>
            <template v-else>
              <VBtn
                v-if="canEdit"
                icon
                variant="text"
                color="default"
                size="small"
                class="text-medium-emphasis"
                @click="startEdit(item)"
              >
                <VIcon icon="tabler-edit" size="18" />
                <VTooltip activator="parent" location="top">Completar datos</VTooltip>
              </VBtn>
            </template>
          </div>
        </template>
      </VDataTableServer>
    </div>

    <!-- Vista de tarjetas para móvil -->
    <IncompleteProductsMobileCards
      :products="props.products"
      :loading="props.loading"
      :total-product="props.totalProduct"
      :items-per-page="props.itemsPerPage"
      :page="props.page"
      :sort-by="props.sortBy"
      :order-by="props.orderBy"
      :product-with-error="props.productWithError"
      :laboratories="props.laboratories"
      :origins="props.origins"
      :is-restaurant="isRestaurant"
      :editing-product-id="editingProductId"
      v-model:editing-barcode="editingBarcode"
      v-model:editing-laboratory-id="editingLaboratoryId"
      v-model:editing-origin-id="editingOriginId"
      :is-saving="isSaving"
      :search-input="searchInput"
      :can-edit="canEdit"
      @update:options="(opts) => emit('update:options', opts)"
      @start-edit="startEdit"
      @cancel-edit="cancelEdit"
      @save-inline-edit="saveInlineEdit"
      @open-scanner="openScanner"
      @search-laboratory="handleLaboratorySearch"
      @search-origin="handleOriginSearch"
      @create-laboratory="handleCreateLaboratoryOnEnter"
      @create-origin="handleCreateOriginOnEnter"
    />

    <!-- Diálogo escáner de código de barras (cerrado por defecto) -->
    <BarcodeScannerDialog
      v-model="isScannerVisible"
      @scan="handleScan"
    />
  </VCard>
</template>

<style scoped>
.mt-0-5 {
  margin-top: 2px !important;
}

.text-xs {
  font-size: 0.75rem !important;
}

.gap-1 { gap: 4px !important; }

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

.barcode-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.product-row-title {
  font-size: 0.875rem;
  font-weight: 600;
  line-height: 1.3;
  letter-spacing: -0.01em;
}

.product-meta-line {
  line-height: 1.35;
}

.lab-badge {
  font-size: 0.72rem;
  font-weight: 600;
  color: rgb(var(--v-theme-primary));
  background-color: rgba(var(--v-theme-primary), 0.08);
  padding: 1px 6px;
  border-radius: 4px;
  line-height: 1.35;
  max-inline-size: 180px;
}

:global(.v-theme--dark) .lab-badge {
  background-color: rgba(var(--v-theme-primary), 0.16);
}

.missing-chip {
  white-space: nowrap;
}

.copy-btn {
  width: 22px !important;
  height: 22px !important;
  min-width: 22px !important;
  min-height: 22px !important;
}

.field-barcode-input {
  max-inline-size: 180px;
  min-inline-size: 140px;
}

.field-autocomplete-input {
  max-inline-size: 210px;
  min-inline-size: 150px;
}

:deep(.products-table-desktop) {
  inline-size: 100%;
}

:deep(.products-table-desktop .v-table__wrapper) {
  inline-size: 100%;
  overflow-x: auto;
}

:deep(.products-table-desktop table) {
  inline-size: 100% !important;
  min-inline-size: 0 !important;
}

:deep(.products-table-desktop .col-compact-fit) {
  inline-size: 1%;
  white-space: nowrap !important;
}

:deep(.products-table-desktop .col-product-fluid) {
  inline-size: auto;
  min-inline-size: 220px;
  max-inline-size: 0;
  overflow: hidden;
}

:deep(.products-table-desktop .col-actions-sticky) {
  position: sticky;
  inset-inline-end: 0;
  background-color: rgb(var(--v-theme-surface)) !important;
  z-index: 1;
}

:deep(.products-table-desktop thead .col-actions-sticky) {
  z-index: 2;
}

:deep(.v-data-table th) {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
  font-size: 0.75rem !important;
  font-weight: 700 !important;
  text-transform: uppercase;
  padding-inline: 10px !important;
}

:deep(.products-table-desktop.v-table--density-compact) {
  --v-table-row-height: 36px;

  th,
  .v-data-table__th,
  .v-data-table-header th {
    height: 34px !important;
    padding-inline: 10px !important;
  }

  td,
  .v-data-table__td {
    padding-block: 4px !important;
    padding-inline: 10px !important;
    font-size: 0.78rem !important;
  }

  td:last-child:has(.v-btn--icon) .v-btn--icon,
  td.text-center:has(.v-btn--icon) .v-btn--icon {
    width: 28px !important;
    height: 28px !important;
    min-width: 28px !important;
    min-height: 28px !important;
  }
}
</style>
