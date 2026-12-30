<script setup>
import { computed, ref } from "vue";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductPermissions } from "@/composables/useProductPermissions";
import { useProductFormatting } from "@/composables/useProductFormatting";
import { formatDateSimple } from "@/utils/formatters";
import ProductMergeDialog from "@/components/dialogs/ProductMergeDialog.vue";
import AppMobilePagination from "@/components/AppMobilePagination.vue";
import AppEmptyState from "@/components/AppEmptyState.vue";
import ProductMobileCard from "@/components/cards/ProductMobileCard.vue";
import ProductBulkActionsBar from "@/components/ProductBulkActionsBar.vue";
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import Swal from "sweetalert2";

const brandingStore = useBrandingStore();
const { canCreate, canViewPrice, canEdit, canEditPrice, canViewCost, canDelete, canMerge } = useProductPermissions();
const showProductPhotos = computed(() => Boolean(brandingStore.settings?.show_product_photos));

const copiedProductId = ref(null);
let copyTimer = null;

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

const getExpirationColorClass = (item) => {
  const raw = item?.ultima_fecha_vencimiento || item?.next_expiration;
  if (!raw) return "text-medium-emphasis";
  const exp = new Date(raw);
  if (Number.isNaN(exp.getTime())) return "text-medium-emphasis";
  const diffDays = Math.ceil((exp.getTime() - Date.now()) / (1000 * 60 * 60 * 24));
  if (diffDays <= 60) return "text-error font-weight-semibold";
  if (diffDays <= 180) return "text-warning font-weight-medium";
  return "text-medium-emphasis";
};

const isLowReorder = (item) => {
  const rp = Number(item?.reorder_point);
  return Number.isFinite(rp) && rp > 0 && Number(item?.stock_calculado ?? 0) <= rp;
};

const isLossSale = (item) => {
  if (item?.no_pvp) return false;
  if (!canViewCost.value || !canViewPrice.value) return false;
  const cost = Number(item?.unit_cost);
  const price = Number(item?.sale_price);
  return Number.isFinite(cost) && cost > 0 && Number.isFinite(price) && price <= cost;
};

const previewPhoto = ref({
  show: false,
  url: '',
  name: '',
});

const openPhotoPreview = (item) => {
  if (!item?.photo_url) return;
  previewPhoto.value = {
    show: true,
    url: item.photo_url,
    name: item.name || 'Producto',
  };
};
const {
  isPharmacy,
  isRestaurant,
  isMiniMarket,
  isSportsRental,
  isSaasAdmin,
  showStock,
  showExpirations,
  showLots,
  showLocations,
  getStockColor,
  formatPrimaryStock,
  formatSecondaryStock,
  calculateSalePriceWithIva,
  formatPriceWithCurrency,
  getProductLocations,
  nextExpirationDate,
  getMergedLots,
} = useProductFormatting();

const isFieldEnabled = (fieldKey) => {
  const fields = brandingStore.settings?.product_form_fields;
  if (!fields || !Array.isArray(fields) || fields.length === 0) return true;
  return fields.includes(fieldKey);
};

// Selección reactiva para acciones en bloque
const selectedProducts = ref([]);

// Emits
const emit = defineEmits([
  "update:options",
  "edit-product",
  "delete-product",
  "count-product",
  "add-product-to-invoice",
  "product-merged",
  "view-stats",
  "restore-product",
  "toggle-active-product",
  "bulk-action-completed",
  "create-from-search",
  "cancel-selection",
]);

// Manejadores de acciones masivas
const handleBulkDelete = async () => {
  const ids = selectedProducts.value;
  if (!ids.length) return;

  const result = await Swal.fire({
    title: "¿Eliminar seleccionados?",
    text: `Se enviarán a la papelera (eliminado suave) ${ids.length} productos seleccionados.`,
    icon: "warning",
    showCancelButton: true,
    confirmButtonText: "Eliminar",
    cancelButtonText: "Cancelar",
    reverseButtons: true,
  });

  if (result.isConfirmed) {
    try {
      await axios.post("/products/bulk-actions", {
        ids,
        action: "delete",
      });
      toast.success("Productos eliminados correctamente.");
      selectedProducts.value = [];
      emit("cancel-selection");
      emit("product-merged");
    } catch (e) {
      toast.error("Ocurrió un error al eliminar los productos.");
    }
  }
};

const handleBulkChangeCategory = async (categoryId) => {
  const ids = selectedProducts.value;
  if (!ids.length || !categoryId) return;

  try {
    await axios.post("/products/bulk-actions", {
      ids,
      action: "change-category",
      value: categoryId,
    });
    toast.success("Categoría actualizada correctamente.");
    selectedProducts.value = [];
    emit("product-merged");
  } catch (e) {
    toast.error("Error al actualizar la categoría.");
  }
};

// Props
const props = defineProps({
  products: { type: Array, required: true },
  loading: { type: Boolean, default: false },
  totalProduct: { type: Number, required: true },
  itemsPerPage: { type: Number, required: true },
  page: { type: Number, required: true },
  sortBy: { type: String, default: undefined },
  orderBy: { type: String, default: "asc" },
  mode: { type: String, default: "products" },
  title: { type: String, default: "" },
  onlyDeleted: { type: Boolean, default: false },
  categories: { type: Array, default: () => [] },
  density: { type: String, default: "compact" },
  searchQuery: { type: String, default: "" },
  selectionMode: { type: Boolean, default: false },
});

watch(
  () => props.selectionMode,
  (active) => {
    if (!active) {
      selectedProducts.value = [];
    }
  },
);

const trimmedSearch = computed(() => String(props.searchQuery || "").trim());
const isBarcodeSearch = computed(() => /^\d{4,}$/.test(trimmedSearch.value));

const isMasterMode = computed(() => props.mode === "master");

const headers = computed(() => {
  if (isMasterMode.value) {
    return [
      {
        title: "ID",
        key: "id",
        sortable: true,
        visible: true,
        cellClass: "font-weight-black text-primary",
        width: "70px",
      },
      {
        title: "Producto",
        key: "name",
        sortable: true,
        visible: true,
      },
      {
        title: "Sucursales",
        key: "active_branches",
        sortable: false,
        align: "center",
        visible: true,
        width: "130px",
      },
      {
        title: "Proveedores",
        key: "supplier_offers",
        sortable: false,
        align: "center",
        visible: true,
        width: "140px",
      },
      {
        title: "Acciones",
        key: "actions",
        sortable: false,
        align: "center",
        visible: true,
        width: "120px",
      },
    ];
  }

  return [
  {
    title: "ID",
    key: "id",
    sortable: true,
    visible: true,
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
    visible: true,
    cellProps: { class: "col-product-fluid" },
    headerProps: { class: "col-product-fluid" },
  },
  {
    title: brandingStore.labels.laboratorySingular,
    key: "laboratory.name",
    sortable: true,
    visible: false,
    cellClass: "d-none d-md-table-cell",
    headerClass: "d-none d-md-table-cell",
  },
  {
    title: "Exp.",
    key: "next_expiration",
    sortable: true,
    align: "end",
    width: "1%",
    visible: showExpirations.value,
    cellProps: { class: "col-compact-fit" },
    headerProps: { class: "col-compact-fit" },
  },
  {
    title: "Stock",
    key: "stock_calculado",
    sortable: true,
    align: "end",
    width: "1%",
    visible: props.mode !== "inventory" && showStock.value,
    cellProps: { class: "col-compact-fit" },
    headerProps: { class: "col-compact-fit" },
  },
  {
    title: "Costo",
    key: "unit_cost",
    sortable: true,
    align: "end",
    width: "1%",
    visible: props.mode !== "inventory" && canViewCost.value,
    cellClass: "d-none d-lg-table-cell",
    headerClass: "d-none d-lg-table-cell",
    cellProps: { class: "col-compact-fit d-none d-lg-table-cell" },
    headerProps: { class: "col-compact-fit d-none d-lg-table-cell" },
  },
  {
    title: "P.V.P",
    key: "sale_price",
    sortable: true,
    align: "end",
    width: "1%",
    visible: props.mode !== "inventory" && canViewPrice.value,
    cellProps: { class: "col-compact-fit" },
    headerProps: { class: "col-compact-fit" },
  },
  {
    title: "Acciones",
    key: "actions",
    sortable: false,
    align: "end",
    width: "1%",
    visible: true,
    cellProps: { class: "col-compact-fit col-actions-sticky" },
    headerProps: { class: "col-compact-fit col-actions-sticky" },
  },
  ];
});

const visibleHeaders = computed(() => headers.value.filter((header) => header.visible));

// Estado para la fusión
const isMergeDialogVisible = ref(false);
const selectedProductForMerge = ref(null);

const openMergeModal = (product) => {
  selectedProductForMerge.value = product;
  isMergeDialogVisible.value = true;
};

const getTotalBranchStock = (branches) => {
  if (!Array.isArray(branches)) return 0;
  return branches.reduce((acc, b) => acc + Number(b?.stock ?? 0), 0);
};

const formatBranchQty = (qty) => {
  const num = Number(qty ?? 0);
  if (!Number.isFinite(num)) return "0";
  return Number.isInteger(num) ? String(num) : num.toFixed(2).replace(/\.?0+$/, "");
};

const getBranchSummaryColor = (branches) => {
  if (!Array.isArray(branches) || branches.length === 0) return "secondary";
  return getTotalBranchStock(branches) > 0 ? "success" : "warning";
};

const getTotalSupplierStock = (offers) => {
  if (!Array.isArray(offers)) return 0;
  return offers.reduce((acc, o) => acc + Number(o?.quantity ?? 0), 0);
};

const getSupplierSummaryColor = (offers) => {
  if (!Array.isArray(offers) || offers.length === 0) return "secondary";
  return getTotalSupplierStock(offers) > 0 ? "success" : "warning";
};

const toggleFavorite = async (item) => {
  try {
    const { data } = await axios.post(`/public/ecommerce/products/${item.id}/toggle-favorite`);
    if (data.success) {
      item.is_favorite = data.data.is_favorite;
      toast.success(item.is_favorite ? "Producto marcado como favorito." : "Producto quitado de favoritos.");
    }
  } catch (error) {
    console.error("Error al cambiar favorito:", error);
    toast.error("No se pudo cambiar el estado de favorito.");
  }
};

const toggleActiveProduct = async (item) => {
  try {
    const { data } = await axios.post(`/products/${item.id}/toggle-active`);
    item.is_active = data.is_active;
    toast.success(item.is_active ? "Producto habilitado." : "Producto inhabilitado (no se mostrará en e-commerce).");
  } catch (error) {
    console.error("Error al cambiar estado activo:", error);
    toast.error("No se pudo cambiar el estado del producto.");
  }
};

defineExpose({
  selectedProducts,
});
</script>

<template>
  <VCard class="rounded-lg border shadow-sm overflow-hidden">
    <VCardTitle v-if="props.title" class="d-flex align-center pa-4">
      <span class="text-h6 font-weight-bold">{{ props.title }}</span>
      <VSpacer />
    </VCardTitle>

    <VDivider />

    <!-- Vista de Escritorio (Tabla) -->
    <div class="d-none d-md-block">
      <VDataTableServer
        v-model="selectedProducts"
        :items-per-page="props.itemsPerPage"
        :items-per-page-options="[10, 25, 50, 100]"
        :page="props.page"
        :headers="visibleHeaders"
        :items="props.products"
        :items-length="props.totalProduct"
        :loading="props.loading"
        :sort-by="props.sortBy ? [{ key: props.sortBy, order: props.orderBy || 'asc' }] : []"
        class="products-table-desktop"
        :density="props.density === 'comfortable' ? 'comfortable' : 'compact'"
        :show-select="props.selectionMode && ((props.mode === 'products' && (canEdit || canDelete)) || isMasterMode)"
        item-value="id"
        @update:options="(options) => emit('update:options', options)"
      >
        <template #no-data>
          <div class="py-6 d-flex flex-column align-center gap-3">
            <AppEmptyState
              :title="brandingStore.labels.emptyProducts"
              message="No hay registros disponibles con los filtros actuales o la tabla está vacía."
              icon="tabler-box-off"
            />
            <VBtn
              v-if="props.mode === 'products' && !props.loading && trimmedSearch && canCreate"
              color="primary"
              variant="tonal"
              size="small"
              prepend-icon="tabler-plus"
              class="font-weight-bold"
              @click="emit('create-from-search', trimmedSearch)"
            >
              {{ isBarcodeSearch ? `Crear ${(brandingStore.labels?.productSingular || 'producto').toLowerCase()} con código ${trimmedSearch}` : `Crear '${trimmedSearch}'` }}
            </VBtn>
          </div>
        </template>

        <template #item.id="{ item }">
          <span v-if="isMasterMode" class="id-mono text-medium-emphasis">
            {{ item.id }}
          </span>
          <a
            v-else
            :href="'/inventory/traceability?q=' + item.id"
            target="_blank"
            class="text-decoration-none id-mono text-medium-emphasis id-link"
          >
            {{ item.id }}
          </a>
        </template>

        <template #item.barcode="{ item }">
          <span v-if="item.barcode" class="font-weight-mono text-xs text-high-emphasis">
            {{ item.barcode }}
          </span>
          <span v-else class="text-disabled text-xs">—</span>
        </template>

        <template #item.laboratory.name="{ item }">
          <span v-if="item.laboratory?.name" class="text-xs font-weight-black text-uppercase text-primary">
            {{ item.laboratory.name }}
          </span>
          <span v-else class="text-disabled text-xs">—</span>
        </template>

        <template #item.category.name="{ item }">
          <VChip v-if="item.category?.name" size="x-small" variant="tonal" color="secondary" class="font-weight-medium">
            {{ item.category.name }}
          </VChip>
          <span v-else class="text-disabled text-xs">—</span>
        </template>

        <template #item.origin.name="{ item }">
          <span v-if="item.origin?.name" class="text-xs text-medium-emphasis">
            {{ item.origin.name }}
          </span>
          <span v-else class="text-disabled text-xs">—</span>
        </template>

        <template #item.presentation="{ item }">
          <span v-if="item.presentation || item.unit_of_measure" class="text-xs text-medium-emphasis">
            {{ item.presentation || '' }} {{ item.unit_of_measure ? `(${item.unit_of_measure})` : '' }}
          </span>
          <span v-else class="text-disabled text-xs">—</span>
        </template>

        <template #item.active_branches="{ item }">
          <div v-if="item.active_branches && item.active_branches.length > 0" class="d-flex justify-center">
            <VMenu
              open-on-hover
              open-on-click
              location="bottom center"
              offset="8px"
            >
              <template #activator="{ props: branchMenuProps }">
                <VChip
                  v-bind="branchMenuProps"
                  :color="getBranchSummaryColor(item.active_branches)"
                  label
                  size="x-small"
                  variant="tonal"
                  class="font-weight-black cursor-pointer hover-chip px-2"
                >
                  {{ item.active_branches.length }}
                  <VIcon icon="tabler-info-circle" size="12" class="ms-1" />
                </VChip>
              </template>
              <VCard min-width="290" max-width="340" class="rounded-xl border shadow-lg pa-3">
                <div class="text-xs font-weight-black text-primary uppercase letter-spacing-1 mb-2 d-flex align-center justify-space-between gap-2">
                  <span class="d-flex align-center gap-1">
                    <VIcon icon="tabler-building-store" size="14" />
                    Desglose por Sucursal
                  </span>
                  <span class="text-medium-emphasis">{{ item.active_branches.length }} suc.</span>
                </div>
                <VDivider class="mb-2" />
                <div style="max-height: 220px; overflow-y: auto;">
                  <div
                    v-for="branch in item.active_branches"
                    :key="branch.id || branch.name"
                    class="d-flex align-center justify-space-between py-1.5 border-bottom-light gap-3"
                  >
                    <div class="d-flex flex-column text-left">
                      <span class="text-xs font-weight-bold text-high-emphasis">
                        {{ branch.name || branch.id }}
                      </span>
                      <span v-if="branch.is_active === false" class="text-super-xs text-warning font-weight-medium">
                        Inactivo en sucursal
                      </span>
                    </div>
                    <VChip
                      size="x-small"
                      label
                      :color="Number(branch.stock ?? 0) > 0 ? 'success' : 'error'"
                      variant="flat"
                      class="font-weight-black flex-shrink-0"
                    >
                      {{ formatBranchQty(branch.stock) }} u.
                    </VChip>
                  </div>
                </div>
                <VDivider class="my-2" />
                <div class="d-flex align-center justify-space-between text-xs font-weight-black">
                  <span class="text-medium-emphasis">TOTAL</span>
                  <span :class="getTotalBranchStock(item.active_branches) > 0 ? 'text-success' : 'text-warning'">
                    {{ formatBranchQty(getTotalBranchStock(item.active_branches)) }} u.
                  </span>
                </div>
              </VCard>
            </VMenu>
          </div>
          <VChip v-else size="x-small" variant="tonal" color="secondary" class="text-disabled font-weight-medium px-2">
            0
          </VChip>
        </template>

        <template #item.supplier_offers="{ item }">
          <div v-if="item.supplier_offers && item.supplier_offers.length > 0" class="d-flex justify-center">
            <VMenu
              open-on-hover
              open-on-click
              location="bottom center"
              offset="8px"
            >
              <template #activator="{ props: supplierMenuProps }">
                <VChip
                  v-bind="supplierMenuProps"
                  :color="getSupplierSummaryColor(item.supplier_offers)"
                  label
                  size="x-small"
                  variant="tonal"
                  class="font-weight-black cursor-pointer hover-chip px-2"
                >
                  {{ item.supplier_offers.length }}
                  <VIcon icon="tabler-info-circle" size="12" class="ms-1" />
                </VChip>
              </template>
              <VCard min-width="300" max-width="360" class="rounded-xl border shadow-lg pa-3">
                <div class="text-xs font-weight-black text-primary uppercase letter-spacing-1 mb-2 d-flex align-center justify-space-between gap-2">
                  <span class="d-flex align-center gap-1">
                    <VIcon icon="tabler-truck-delivery" size="14" />
                    Desglose por Proveedor
                  </span>
                  <span class="text-medium-emphasis">{{ item.supplier_offers.length }} prov.</span>
                </div>
                <VDivider class="mb-2" />
                <div style="max-height: 220px; overflow-y: auto;">
                  <div
                    v-for="offer in item.supplier_offers"
                    :key="offer.supplier_id || offer.supplier_name"
                    class="d-flex align-center justify-space-between py-1.5 border-bottom-light gap-3"
                  >
                    <div class="d-flex flex-column text-left">
                      <span class="text-xs font-weight-bold text-high-emphasis">
                        {{ offer.supplier_name }}
                      </span>
                    </div>
                    <VChip
                      size="x-small"
                      label
                      :color="Number(offer.quantity ?? 0) > 0 ? 'success' : 'error'"
                      variant="flat"
                      class="font-weight-black flex-shrink-0"
                    >
                      {{ formatBranchQty(offer.quantity) }} u.
                    </VChip>
                  </div>
                </div>
                <VDivider class="my-2" />
                <div class="d-flex align-center justify-space-between text-xs font-weight-black">
                  <span class="text-medium-emphasis">TOTAL</span>
                  <span :class="getTotalSupplierStock(item.supplier_offers) > 0 ? 'text-success' : 'text-warning'">
                    {{ formatBranchQty(getTotalSupplierStock(item.supplier_offers)) }} u.
                  </span>
                </div>
              </VCard>
            </VMenu>
          </div>
          <VChip v-else size="x-small" variant="tonal" color="secondary" class="text-disabled font-weight-medium px-2">
            0
          </VChip>
        </template>

        <template #item.name="{ item }">
          <div
            class="d-flex align-center gap-x-2"
            :class="props.density === 'compact' ? 'py-0' : 'py-2'"
          >
            <v-avatar
              v-if="showProductPhotos"
              :size="props.density === 'compact' ? 28 : 40"
              rounded="sm"
              color="white"
              class="flex-shrink-0 border bg-white"
              :class="{ 'cursor-pointer': Boolean(item.photo_url) }"
              @click.stop="openPhotoPreview(item)"
            >
              <v-img
                v-if="item.photo_url"
                :src="item.photo_url"
                :alt="item.name"
                contain
              >
                <template #error>
                  <div class="d-flex align-center justify-center fill-height">
                    <v-icon
                      icon="tabler-photo-off"
                      size="18"
                      color="grey"
                    />
                  </div>
                </template>
              </v-img>
              <v-icon
                v-else
                icon="tabler-photo-off"
                size="18"
                color="grey"
              />
            </v-avatar>
            <!-- Corazón interactivo de favorito para administración -->
            <VBtn
              v-slot:default
              v-if="!isMasterMode && canEdit && ((!isRestaurant && !isSportsRental && !isSaasAdmin) || isMiniMarket) && brandingStore.settings.enable_favorites"
              icon
              variant="text"
              density="compact"
              class="mr-1 flex-shrink-0"
              :color="item.is_favorite ? 'error' : 'secondary'"
              @click.stop="toggleFavorite(item)"
            >
              <VIcon :icon="item.is_favorite ? 'tabler-heart-filled' : 'tabler-heart'" size="18" />
              <VTooltip activator="parent">
                {{ item.is_favorite ? 'Quitar de favoritos' : 'Marcar como favorito' }}
              </VTooltip>
            </VBtn>
            
            <div class="d-flex flex-column min-width-0 flex-grow-1">
              <!-- Línea 1: Nombre principal con alto contraste (domina la fila) -->
              <div class="d-flex align-center gap-1.5 min-width-0">
                <span
                  class="product-row-title text-high-emphasis text-truncate"
                  :class="{
                    'text-warning': isPharmacy && (item.psychotropic == 1 || item.psychotropic === true),
                  }"
                  :title="item.name"
                >
                  {{ item.name || "—" }}
                  <span v-if="item.iva == 1 || item.iva === true" class="text-caption text-medium-emphasis font-weight-regular"> (G)</span>
                  <span v-if="!isMasterMode && isPharmacy && (item.is_colombian_origin == 1 || item.is_colombian_origin === true)" class="text-caption text-medium-emphasis font-weight-regular"> (COL)</span>
                  <span v-if="isPharmacy && (item.is_unified_group == 1 || item.is_unified_group === true)" class="text-caption text-medium-emphasis font-weight-medium"> (UNIF)</span>
                </span>
                <VIcon
                  v-if="(isPharmacy || isRestaurant || isMiniMarket) && item.requires_cold_chain"
                  icon="tabler-snowflake"
                  size="14"
                  class="text-medium-emphasis flex-shrink-0"
                  :title="isRestaurant ? 'Refrigerado / Congelado' : (isMiniMarket ? 'Refrigerado / Nevera' : 'Cadena de frío')"
                />
                <VChip
                  v-if="isPharmacy && item.allow_fractional_sale"
                  size="x-small"
                  variant="outlined"
                  density="compact"
                  class="font-weight-medium text-medium-emphasis flex-shrink-0 px-1"
                >
                  {{ item.fraction_unit_name || 'Fracc.' }}
                </VChip>
              </div>
              <!-- Línea 2: Metadatos diferenciados por rol (sin sopa gris ni código de barras) -->
              <div class="d-flex align-center flex-wrap gap-1.5 product-meta-line min-width-0 mt-0-5">
                <span
                  v-if="isPharmacy && item.active_ingredient && item.active_ingredient !== 'N/A'"
                  class="text-caption text-medium-emphasis text-truncate"
                  style="max-inline-size: 180px;"
                >
                  {{ item.active_ingredient }}
                </span>
                <span
                  v-if="isRestaurant && item.presentation && isFieldEnabled('presentation')"
                  class="text-caption text-medium-emphasis text-truncate"
                  style="max-inline-size: 180px;"
                >
                  {{ item.presentation }} {{ (item.unit_of_measure && isFieldEnabled('unit_of_measure')) ? `(${item.unit_of_measure})` : '' }}
                </span>
                <span
                  class="lab-badge text-truncate"
                  style="max-inline-size: 160px;"
                >
                  {{ (isMiniMarket || isSaasAdmin) ? (item.category?.name || 'Sin categoría') : (item.laboratory?.name || brandingStore.labels.noLabFallback) }}
                </span>
                <template v-if="showLocations && getProductLocations(item).length > 0">
                  <span
                    class="location-pill d-inline-flex align-center gap-1 flex-shrink-0"
                    :title="`Ubicación: ${getProductLocations(item).join(', ')}`"
                  >
                    <VIcon icon="tabler-map-pin" size="11" class="location-pill__icon" />
                    <span class="barcode-mono">{{ getProductLocations(item).join(', ') }}</span>
                  </span>
                </template>
                <template v-if="item.variants && item.variants.length > 0">
                  <VMenu open-on-hover location="bottom start" offset="6px">
                    <template #activator="{ props: vMenuProps }">
                      <span
                        v-bind="vMenuProps"
                        class="location-pill d-inline-flex align-center gap-1 cursor-pointer flex-shrink-0"
                      >
                        <VIcon icon="tabler-palette" size="11" />
                        {{ item.variants.length }} {{ item.variants.length === 1 ? 'variante' : 'variantes' }}
                      </span>
                    </template>
                    <VCard min-width="220" max-width="300" class="pa-2 rounded-lg border">
                      <div class="text-caption font-weight-semibold text-medium-emphasis px-2 py-1 border-b mb-1">
                        Stock por variante
                      </div>
                      <div v-for="v in item.variants" :key="v.id" class="d-flex align-center justify-space-between px-2 py-1 text-caption">
                        <div class="d-flex align-center gap-2 text-truncate">
                          <img
                            v-if="v.photo_url"
                            :src="v.photo_url"
                            :alt="v.attribute_value"
                            class="rounded border flex-shrink-0"
                            style="width: 22px; height: 22px; object-fit: cover;"
                          />
                          <span
                            v-else-if="v.color_hex"
                            class="rounded-circle border d-inline-block flex-shrink-0"
                            :style="{ width: '10px', height: '10px', backgroundColor: v.color_hex }"
                          />
                          <span class="font-weight-medium text-truncate">{{ v.attribute_value }}</span>
                        </div>
                        <VChip size="x-small" :color="(v.stock || 0) > 0 ? 'success' : 'error'" variant="tonal" class="font-weight-semibold tabular-cell">
                          {{ v.stock ?? 0 }} uds.
                        </VChip>
                      </div>
                    </VCard>
                  </VMenu>
                </template>
              </div>
            </div>
          </div>
        </template>

        <template #item.stock_calculado="{ item }">
          <div class="d-flex flex-column align-end">
            <!-- Menú flotante interactivo para ver desglose de lotes -->
            <VMenu
              open-on-hover
              location="bottom end"
              offset="8px"
              v-if="item.lots && item.lots.length > 0 && showLots"
            >
              <template #activator="{ props: menuProps }">
                <VChip
                  v-bind="menuProps"
                  :color="getStockColor(item)"
                  label
                  size="x-small"
                  variant="tonal"
                  class="font-weight-black cursor-pointer hover-chip"
                >
                  {{ formatPrimaryStock(item) }}
                  <VIcon icon="tabler-info-circle" size="12" class="ms-1" />
                </VChip>
              </template>
              <VCard min-width="300" class="rounded-xl border shadow-lg pa-3">
                <div class="text-xs font-weight-black text-primary uppercase letter-spacing-1 mb-2 d-flex align-center gap-1">
                  <VIcon icon="tabler-clipboard-list" size="14" />
                  Desglose de Lotes
                </div>
                <VDivider class="mb-2" />
                <div style="max-height: 200px; overflow-y: auto;">
                  <div 
                    v-for="lot in getMergedLots(item.lots)" 
                    :key="`${lot.lot_number}_${lot.expiration_date}`"
                    class="d-flex align-center justify-space-between py-1.5 border-bottom-light"
                  >
                    <div class="d-flex flex-column text-left">
                      <span class="text-xs font-weight-bold text-high-emphasis">Lote: {{ lot.lot_number }}</span>
                      <span class="text-super-xs text-disabled">Exp: {{ formatDateSimple(lot.expiration_date) }}</span>
                    </div>
                    <div class="d-flex flex-column align-end">
                      <VChip size="x-small" label :color="getStockColor(item, lot.quantity)" variant="flat" class="font-weight-black">
                        {{ formatPrimaryStock(item, lot.quantity) }}
                      </VChip>
                      <span v-if="formatSecondaryStock(item, lot.quantity)" class="text-super-xs text-disabled mt-0-5 font-weight-medium">
                        {{ formatSecondaryStock(item, lot.quantity) }}
                      </span>
                    </div>
                  </div>
                </div>
              </VCard>
            </VMenu>
            <VChip
              v-else
              :color="getStockColor(item)"
              label
              size="x-small"
              variant="tonal"
              class="font-weight-black"
            >
              {{ formatPrimaryStock(item) }}
            </VChip>

            <!-- Subtexto nivel 2 (desglose de empaques para restaurante) -->
            <span
              v-if="formatSecondaryStock(item)"
              class="text-super-xs text-disabled font-weight-medium mt-0-5"
            >
              {{ formatSecondaryStock(item) }}
            </span>
            <VChip
              v-if="isLowReorder(item)"
              size="x-small"
              color="warning"
              variant="tonal"
              density="compact"
              class="font-weight-bold mt-0-5 px-1"
            >
              Reorden
            </VChip>
          </div>
        </template>

        <template #item.next_expiration="{ item }">
          <span class="text-xs tabular-cell" :class="getExpirationColorClass(item)">{{ nextExpirationDate(item) }}</span>
        </template>

        <template #item.unit_cost="{ item }">
          <div class="d-flex flex-column align-end">
            <span class="text-sm font-weight-medium text-high-emphasis tabular-cell">
              {{ formatPriceWithCurrency(item.unit_cost) }}
            </span>
            <span
              v-if="isRestaurant && item.presentation && Number(item.presentation) > 1"
              class="text-super-xs text-medium-emphasis tabular-cell"
            >
              x paq ({{ item.presentation }} {{ item.unit_of_measure || '' }})
            </span>
            <span
              v-else-if="isRestaurant && item.unit_of_measure"
              class="text-super-xs text-medium-emphasis"
            >
              x {{ item.unit_of_measure }}
            </span>
          </div>
        </template>

        <template #item.sale_price="{ item }">
          <div v-if="item.no_pvp" class="d-flex justify-end">
            <VChip size="x-small" variant="outlined" class="font-weight-medium text-medium-emphasis">
              Insumo
            </VChip>
          </div>
          <div v-else class="d-flex flex-column align-end text-end">
            <div class="d-flex align-center justify-end gap-1">
              <VIcon
                v-if="isLossSale(item)"
                icon="tabler-alert-triangle"
                color="error"
                size="14"
                title="Venta a pérdida: P.V.P ≤ Costo"
              />
              <span class="text-sm font-weight-semibold text-high-emphasis tabular-cell">{{
                formatPriceWithCurrency(calculateSalePriceWithIva(item).price, calculateSalePriceWithIva(item).isAlreadyConverted)
              }}</span>
            </div>
            <span v-if="item.iva == 1" class="text-super-xs text-medium-emphasis tabular-cell">
              IVA inc.
            </span>
          </div>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end align-center gap-1">
            <template v-if="mode === 'products'">
              <VBtn
                icon
                variant="text"
                color="default"
                size="small"
                class="text-medium-emphasis"
                @click="emit('view-stats', item)"
              >
                <VIcon icon="tabler-chart-histogram" size="18" />
                <VTooltip activator="parent" location="top">Ver analítica</VTooltip>
              </VBtn>

              <VMenu location="bottom end" offset="4">
                <template #activator="{ props: menuProps }">
                  <VBtn
                    v-bind="menuProps"
                    icon
                    variant="text"
                    color="default"
                    size="small"
                    class="text-medium-emphasis"
                  >
                    <VIcon icon="tabler-dots-vertical" size="18" />
                    <VTooltip activator="parent" location="top">Más acciones</VTooltip>
                  </VBtn>
                </template>
                <VList density="compact" min-width="200">
                  <VListItem
                    v-if="canEdit || canEditPrice"
                    prepend-icon="tabler-edit"
                    title="Editar producto"
                    @click="emit('edit-product', item)"
                  />
                  <VListItem
                    v-if="canEdit && brandingStore.settings.enable_ecommerce_toggle !== false && !item.no_pvp"
                    prepend-icon="tabler-power"
                    :title="item.is_active !== false && item.is_active !== 0 ? 'Ocultar en e-commerce' : 'Activar en e-commerce'"
                    @click="toggleActiveProduct(item)"
                  />
                  <VListItem
                    v-if="canMerge && brandingStore.settings.enable_merge"
                    prepend-icon="tabler-git-merge"
                    title="Fusionar producto"
                    @click="openMergeModal(item)"
                  />
                  <VListItem
                    v-if="props.onlyDeleted && canDelete"
                    prepend-icon="tabler-rotate-clockwise"
                    title="Restaurar"
                    @click="emit('restore-product', item.id)"
                  />
                  <template v-if="canDelete">
                    <VDivider class="my-1" />
                    <VListItem
                      class="text-error"
                      @click="emit('delete-product', item.id)"
                    >
                      <template #prepend>
                        <VIcon icon="tabler-trash" size="18" color="error" />
                      </template>
                      <VListItemTitle>Eliminar</VListItemTitle>
                    </VListItem>
                  </template>
                </VList>
              </VMenu>
            </template>

            <template v-else-if="mode === 'master'">
              <VBtn
                icon
                variant="text"
                color="default"
                size="small"
                class="text-medium-emphasis"
                @click="emit('view-stats', item)"
              >
                <VIcon icon="tabler-chart-histogram" size="18" />
                <VTooltip activator="parent" location="top">Ver analítica global</VTooltip>
              </VBtn>

              <VMenu location="bottom end" offset="4">
                <template #activator="{ props: menuProps }">
                  <VBtn
                    v-bind="menuProps"
                    icon
                    variant="text"
                    color="default"
                    size="small"
                    class="text-medium-emphasis"
                  >
                    <VIcon icon="tabler-dots-vertical" size="18" />
                  </VBtn>
                </template>
                <VList density="compact" min-width="190">
                  <VListItem
                    v-if="canEdit || canEditPrice"
                    prepend-icon="tabler-edit"
                    title="Editar ficha maestra"
                    @click="emit('edit-product', item)"
                  />
                  <VListItem
                    v-if="canMerge"
                    prepend-icon="tabler-git-merge"
                    title="Fusionar productos"
                    @click="openMergeModal(item)"
                  />
                  <template v-if="canDelete">
                    <VDivider class="my-1" />
                    <VListItem
                      class="text-error"
                      @click="emit('delete-product', item.id)"
                    >
                      <template #prepend>
                        <VIcon icon="tabler-trash" size="18" color="error" />
                      </template>
                      <VListItemTitle>Eliminar del Master</VListItemTitle>
                    </VListItem>
                  </template>
                </VList>
              </VMenu>
            </template>

            <template v-else-if="mode === 'inventory'">
              <VBtn
                icon
                @click="emit('count-product', item)"
                color="primary"
                variant="tonal"
                size="small"
              >
                <VIcon icon="tabler-clipboard-check" size="18" />
                <VTooltip activator="parent" location="top">Contar producto</VTooltip>
              </VBtn>
            </template>

            <template v-else-if="mode === 'add-to-invoice'">
              <VBtn
                icon
                variant="tonal"
                color="success"
                size="small"
                @click="emit('add-product-to-invoice', item)"
              >
                <VIcon icon="tabler-plus" size="18" />
                <VTooltip activator="parent" location="top">Añadir a la factura</VTooltip>
              </VBtn>
            </template>
          </div>
        </template>
      </VDataTableServer>
    </div>

    <!-- Vista de Móvil (Tarjetas Compactas Modularizadas) -->
    <div class="d-block d-md-none pa-2">
      <VProgressLinear v-if="props.loading" indeterminate color="primary" class="mb-2" />
      
      <div v-if="props.products.length === 0 && !props.loading" class="text-center py-8 text-disabled">
        {{ brandingStore.labels.emptyProducts }}.
      </div>

      <div class="d-flex flex-column gap-2">
        <ProductMobileCard
          v-for="item in props.products"
          :key="item.id"
          :item="item"
          :mode="props.mode"
          :only-deleted="props.onlyDeleted"
          @toggle-favorite="toggleFavorite"
          @toggle-active="toggleActiveProduct"
          @view-stats="emit('view-stats', $event)"
          @edit="emit('edit-product', $event)"
          @restore="emit('restore-product', $event)"
          @merge="openMergeModal"
          @delete="emit('delete-product', $event)"
          @count="emit('count-product', $event)"
          @add-to-invoice="emit('add-product-to-invoice', $event)"
        />
      </div>

      <div class="mt-4">
        <AppMobilePagination
          :page="props.page"
          :items-per-page="props.itemsPerPage"
          :total-items="props.totalProduct"
          :loading="props.loading"
          :sort-by="props.sortBy"
          :order-by="props.orderBy"
          @change="(options) => emit('update:options', options)"
        />
      </div>
    </div>

    <!-- Diálogo de Fusión Refactorizado -->
    <ProductMergeDialog
      v-model="isMergeDialogVisible"
      :selected-product="selectedProductForMerge"
      @merged="emit('product-merged')"
    />

    <!-- Barra de Acciones Masivas Flotante Desacoplada -->
    <ProductBulkActionsBar
      v-if="props.mode === 'products' && (canEdit || canDelete)"
      :selected-products="selectedProducts"
      :products="props.products"
      :categories="props.categories"
      @change-category="handleBulkChangeCategory"
      @delete-selected="handleBulkDelete"
      @clear-selection="selectedProducts = []; emit('cancel-selection')"
    />
    <v-dialog
      v-model="previewPhoto.show"
      max-width="500"
    >
      <v-card class="bg-surface rounded-lg overflow-hidden">
        <v-card-title class="d-flex align-center justify-space-between px-4 py-3 border-b text-subtitle-2 font-weight-semibold">
          <span class="text-truncate">{{ previewPhoto.name }}</span>
          <v-btn
            icon="tabler-x"
            variant="text"
            size="small"
            class="text-medium-emphasis"
            @click="previewPhoto.show = false"
          />
        </v-card-title>
        <v-card-text class="bg-background pa-4 d-flex justify-center">
          <v-img
            :src="previewPhoto.url"
            :alt="previewPhoto.name"
            max-height="380"
            contain
          />
        </v-card-text>
      </v-card>
    </v-dialog>
  </VCard>
</template>

<style scoped>
.hover-chip:hover {
  filter: brightness(0.95);
  box-shadow: 0 2px 4px rgba(0,0,0,0.08);
}

.border-bottom-light {
  border-bottom: 1px solid rgba(var(--v-border-color), 0.08);
}
.border-bottom-light:last-child {
  border-bottom: none;
}

.bg-primary-lighten-5 {
  background-color: rgba(var(--v-theme-primary), 0.08) !important;
}

.mt-0-5 {
  margin-top: 2px !important;
}

.text-super-xs {
  font-size: 0.65rem !important;
  line-height: 1;
}

.text-xs {
  font-size: 0.75rem !important;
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

.product-row-title {
  font-size: 0.875rem;
  font-weight: 600;
  line-height: 1.3;
  letter-spacing: -0.01em;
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

.location-pill {
  font-size: 0.7rem;
  font-weight: 600;
  color: rgb(30, 58, 138);
  background-color: rgba(30, 58, 138, 0.08);
  border: 1px solid rgba(30, 58, 138, 0.14);
  padding: 0 5px;
  border-radius: 4px;
  line-height: 1.4;
}

.location-pill__icon {
  color: inherit;
  opacity: 0.85;
}

:global(.v-theme--dark) .lab-badge {
  background-color: rgba(var(--v-theme-primary), 0.16);
}

:global(.v-theme--dark) .location-pill {
  color: rgb(191, 219, 254);
  background-color: rgba(147, 197, 253, 0.14);
  border-color: rgba(147, 197, 253, 0.22);
}

.barcode-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.product-meta-line {
  line-height: 1.35;
}

.id-link:hover {
  color: rgb(var(--v-theme-primary)) !important;
}

.gap-1 { gap: 4px !important; }
.gap-2 { gap: 8px !important; }
.gap-3 { gap: 12px !important; }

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

/* Respetar densidad seleccionada sobre los estilos globales de tablas */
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
    padding-block: 2px !important;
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

:deep(.products-table-desktop.v-table--density-comfortable) {
  --v-table-row-height: 56px;

  th,
  .v-data-table__th,
  .v-data-table-header th {
    height: 48px !important;
    padding-inline: 10px !important;
  }

  td,
  .v-data-table__td {
    padding-block: 14px !important;
    padding-inline: 10px !important;
  }
}
</style>
