<script setup>
import { computed, ref } from "vue";
import { useAuthStore } from "@/stores/auth";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductPermissions } from "@/composables/useProductPermissions";
import { formatDateSimple } from "@/utils/formatters";
import { formatCurrency } from "@/utils/currencyFormatter";
import ProductMergeDialog from "@/components/dialogs/ProductMergeDialog.vue";
import AppMobilePagination from "@/components/AppMobilePagination.vue";
import AppEmptyState from "@/components/AppEmptyState.vue";
import ProductMobileCard from "@/components/cards/ProductMobileCard.vue";
import ProductBulkActionsBar from "@/components/ProductBulkActionsBar.vue";
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import Swal from "sweetalert2";

const authStore = useAuthStore();
const brandingStore = useBrandingStore();
const { canViewPrice, canEdit, canEditPrice, canViewCost, canDelete, canMerge } = useProductPermissions();
const showProductPhotos = computed(() => Boolean(brandingStore.settings?.show_product_photos));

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
const isRestaurant = computed(() => brandingStore.settings.business_type === "restaurant");
const isMiniMarket = computed(() => brandingStore.settings.business_type === "minimarket");
const isSportsRental = computed(() => brandingStore.settings.business_type === "sports_rental");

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
});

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
        width: "200px",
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
    cellClass: "font-weight-black text-primary d-none d-sm-table-cell",
    headerClass: "d-none d-sm-table-cell",
  },
  {
    title: "Producto",
    key: "name",
    sortable: true,
    visible: true,
  },
  {
    title: "Laboratorio",
    key: "laboratory.name",
    sortable: true,
    visible: false,
    cellClass: "d-none d-md-table-cell",
    headerClass: "d-none d-md-table-cell",
  },
  { title: "Exp.", key: "next_expiration", sortable: true, visible: brandingStore.settings.enable_lots !== false },
  {
    title: "STOCK",
    key: "stock_calculado",
    sortable: true,
    align: "end",
    visible: props.mode !== "inventory",
  },
  {
    title: "Costo",
    key: "unit_cost",
    sortable: true,
    visible: props.mode !== "inventory" && canViewCost.value,
    cellClass: "d-none d-lg-table-cell",
    headerClass: "d-none d-lg-table-cell",
  },
  {
    title: "P.V.P",
    key: "sale_price",
    sortable: true,
    visible: props.mode !== "inventory" && canViewPrice.value && !isRestaurant.value,
  },
  {
    title: "Acciones",
    key: "actions",
    sortable: false,
    align: "center",
    visible: true,
  },
  ];
});

const visibleHeaders = computed(() => headers.value.filter((header) => header.visible));

const nextExpirationDate = (product) => {
  if (!product.lots || !Array.isArray(product.lots) || product.lots.length === 0) return "N/A";
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  const validLots = product.lots.filter((lot) => {
    if (!lot.expiration_date) return false;
    const expirationDate = new Date(lot.expiration_date);
    return !isNaN(expirationDate.getTime()) && expirationDate >= today;
  });
  if (validLots.length === 0) return product.ultima_fecha_vencimiento || "EXPIRADO";
  validLots.sort((a, b) => new Date(a.expiration_date) - new Date(b.expiration_date));
  const closestDate = new Date(validLots[0].expiration_date);
  return formatDateSimple(closestDate);
};

const calculateSalePriceWithIva = (product) => {
  const isCopPrice = isRestaurant.value && Boolean(product.sale_price_cop);
  const basePrice = isRestaurant.value
    ? Number(product.sale_price_cop || 0)
    : Number(product.sale_price || 0);
  const finalPrice = product.iva == 1 ? basePrice * 1.16 : basePrice;
  return { price: finalPrice, isAlreadyConverted: isCopPrice };
};

// Estado para la fusión
const isMergeDialogVisible = ref(false);
const selectedProductForMerge = ref(null);

const openMergeModal = (product) => {
  selectedProductForMerge.value = product;
  isMergeDialogVisible.value = true;
};

const getStockColor = (item, customStock = null) => {
  const stock = Number(customStock !== null ? customStock : (item.stock_calculado ?? 0));
  if (stock <= 0) return "error";

  if (isRestaurant.value) {
    const presentation = Number(item.presentation) || 0;
    const isGramOrMl = item.unit_of_measure === "g" || item.unit_of_measure === "ml";
    if ((presentation > 1 || isGramOrMl) && stock < 1) {
      return "warning";
    }
  }

  return "success";
};

const formatPrimaryStock = (item, customStock = null) => {
  const stock = Number(customStock !== null ? customStock : (item.stock_calculado ?? 0));
  if (isSportsRental.value || isMiniMarket.value) {
    return Math.round(stock).toString();
  }
  if (!isRestaurant.value) {
    return stock % 1 === 0 ? stock.toString() : stock.toFixed(2).replace(".", ",");
  }
  const presentation = Number(item.presentation) || 1;
  const unit = item.unit_of_measure || "und";

  if (presentation > 1) {
    const totalUnits = Math.round(stock * presentation);
    return `${totalUnits.toLocaleString("es-CO")} ${unit}`;
  }

  const formatted = stock % 1 === 0 ? stock.toString() : stock.toFixed(2).replace(".", ",");
  return `${formatted} ${unit}`;
};

const formatSecondaryStock = (item, customStock = null) => {
  if (!isRestaurant.value) return null;
  const stock = Number(customStock !== null ? customStock : (item.stock_calculado ?? 0));
  const presentation = Number(item.presentation) || 0;
  if (presentation <= 1) return null;

  const unit = item.unit_of_measure || "und";
  const packName = item.pack_unit_name || "paq";
  const purchaseUnit = item.purchase_unit_name || "Display";
  const innerUnits = Number(item.units_per_inner_pack) || 1;
  const totalUnits = Math.round(stock * presentation);
  if (totalUnits <= 0) return null;

  const fullPackages = Math.floor(totalUnits / presentation);
  const remainder = totalUnits % presentation;

  if (innerUnits > 1) {
    const fullPurchaseUnits = Math.floor(fullPackages / innerUnits);
    const remainderPacks = fullPackages % innerUnits;
    if (fullPurchaseUnits > 0 && remainderPacks > 0) {
      return `${fullPurchaseUnits} ${purchaseUnit} + ${remainderPacks} ${packName}${remainder > 0 ? ` + ${remainder} ${unit}` : ''}`;
    }
    if (fullPurchaseUnits > 0 && remainder === 0) {
      return `${fullPurchaseUnits} ${purchaseUnit} (${fullPackages} ${packName}s)`;
    }
  }

  if (fullPackages > 0 && remainder > 0) {
    return `${fullPackages} ${packName} + ${remainder} ${unit}`;
  }
  if (fullPackages > 0) {
    return `${fullPackages} ${packName} ${fullPackages === 1 ? 'completo' : 'completos'}`;
  }
  return `0 ${packName} (${remainder} ${unit} abierto)`;
};

const formatStock = (item, customStock = null) => formatPrimaryStock(item, customStock);

const formatPriceWithCurrency = (price, isAlreadyConverted = false) => {
  const numPrice = Number(price);
  if (isNaN(numPrice)) return "—";

  const currency = brandingStore.settings?.default_currency || "USD";

  if (isAlreadyConverted || currency === "USD") {
    return formatCurrency(numPrice, currency);
  }

  const rates = Array.isArray(brandingStore.exchangeRates) ? brandingStore.exchangeRates : [];

  if (currency === "COP") {
    const copObj = rates.find((r) => r && r.currency_code === "COP")
      || rates.find((r) => r && r.currency_code === "COPC");
    const copRate = Number(copObj?.rate || 4000);
    const rawCop = numPrice * copRate;
    if (rawCop > 0 && rawCop < 100) {
      return formatCurrency(Math.round(rawCop), "COP");
    }
    const cleanInt = Math.round(rawCop);
    const rounded = cleanInt % 100 === 0 ? cleanInt : Math.ceil(cleanInt / 100) * 100;
    return formatCurrency(rounded, "COP");
  }

  if (currency === "BS" || currency === "Bs") {
    const bsObj = rates.find((r) => r && r.currency_code === "BS");
    const bsRate = Number(bsObj?.rate || 1);
    return formatCurrency(numPrice * bsRate, "BS");
  }

  return formatCurrency(numPrice, currency);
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
const getProductLocations = (item) => {
  if (item.lot_locations && Array.isArray(item.lot_locations) && item.lot_locations.length > 0) {
    return item.lot_locations.filter(Boolean);
  }
  if (item.lots && Array.isArray(item.lots)) {
    const locs = item.lots.map(l => l.location).filter(l => l && String(l).trim() !== '');
    return [...new Set(locs)];
  }
  if (item.location) {
    return [item.location];
  }
  return [];
};

const getMergedLots = (lots) => {
  if (!Array.isArray(lots) || lots.length === 0) return [];

  const map = new Map();
  for (const lot of lots) {
    if (!lot) continue;
    const lotNum = String(lot.lot_number || '').trim();
    const expDate = String(lot.expiration_date || '').split('T')[0].trim();
    const loc = String(lot.location || '').trim();
    const key = `${lotNum}|${expDate}|${loc}`;

    if (map.has(key)) {
      const existing = map.get(key);
      existing.quantity = (Number(existing.quantity) || 0) + (Number(lot.quantity) || 0);
    } else {
      map.set(key, {
        id: lot.id,
        lot_number: lot.lot_number,
        expiration_date: lot.expiration_date,
        location: lot.location,
        quantity: Number(lot.quantity) || 0,
      });
    }
  }

  const result = Array.from(map.values());
  const positiveLots = result.filter((l) => l.quantity > 0);
  return positiveLots.length > 0 ? positiveLots : result;
};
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
        :page="props.page"
        :headers="visibleHeaders"
        :items="props.products"
        :items-length="props.totalProduct"
        :loading="props.loading"
        :sort-by="props.sortBy ? [{ key: props.sortBy, order: props.orderBy || 'asc' }] : []"
        class="text-no-wrap"
        density="compact"
        :show-select="(props.mode === 'products' && (canEdit || canDelete)) || isMasterMode"
        item-value="id"
        @update:options="(options) => emit('update:options', options)"
      >
        <template #no-data>
          <AppEmptyState
            title="No se encontraron productos"
            message="No hay productos disponibles con los filtros actuales o la tabla está vacía."
            icon="tabler-box-off"
          />
        </template>

        <template #item.id="{ item }">
          <span v-if="isMasterMode" class="font-weight-black text-primary">
            {{ item.id }}
          </span>
          <a
            v-else
            :href="'/inventory/traceability?q=' + item.id"
            target="_blank"
            class="text-decoration-none font-weight-black text-primary"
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
          <div v-if="item.active_branches && item.active_branches.length > 0" class="d-flex flex-wrap align-center justify-center gap-1">
            <template v-if="item.active_branches.length <= 2">
              <VChip
                v-for="branch in item.active_branches"
                :key="branch.id || branch.name"
                size="x-small"
                variant="tonal"
                color="success"
                class="font-weight-bold text-uppercase"
              >
                {{ branch.name || branch.id }}
              </VChip>
            </template>
            <template v-else>
              <VChip
                size="x-small"
                variant="tonal"
                color="success"
                class="font-weight-bold"
              >
                {{ item.active_branches.length }} sucursales
                <VTooltip activator="parent" location="top">
                  <div class="text-xs py-1">
                    <div v-for="b in item.active_branches" :key="b.id || b.name" class="font-weight-bold">
                      • {{ b.name || b.id }}
                    </div>
                  </div>
                </VTooltip>
              </VChip>
            </template>
          </div>
          <VChip v-else size="x-small" variant="tonal" color="secondary" class="text-disabled font-weight-medium">
            Sin sucursales
          </VChip>
        </template>

        <template #item.name="{ item }">
          <div class="d-flex align-center gap-x-2 py-2">
            <v-avatar
              v-if="showProductPhotos"
              size="36"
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
              />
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
              v-if="!isMasterMode && canEdit && ((!isRestaurant && !isSportsRental) || isMiniMarket) && brandingStore.settings.enable_favorites"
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
              <span
                class="text-sm font-weight-black text-high-emphasis text-uppercase text-truncate"
                :class="{ 
                  'text-warning': item.psychotropic == 1 || item.psychotropic === true
                }"
                style="max-inline-size: 420px;"
                :title="item.name"
              >
                {{ item.name?.toUpperCase() || "—" }}
                <span v-if="item.iva == 1 || item.iva === true" class="text-xs text-disabled font-weight-regular"> (G)</span>
                <span v-if="!isMasterMode && (item.is_colombian_origin == 1 || item.is_colombian_origin === true)" class="text-xs text-disabled font-weight-regular"> (COL)</span>
                <span v-if="item.is_unified_group == 1 || item.is_unified_group === true" class="text-xs text-info font-weight-bold"> (UNIF)</span>
              </span>
              <div class="d-flex align-center flex-wrap gap-1 text-super-xs mt-0-5">
                <span v-if="!isRestaurant" class="text-disabled font-weight-normal truncate" style="max-inline-size: 240px;">{{ item.active_ingredient || '—' }}</span>
                <span v-if="!isRestaurant" class="text-disabled mx-1">|</span>
                <span v-if="isRestaurant && item.presentation && isFieldEnabled('presentation')" class="text-disabled font-weight-normal truncate" style="max-inline-size: 240px;">
                  {{ item.presentation }} {{ (item.unit_of_measure && isFieldEnabled('unit_of_measure')) ? `(${item.unit_of_measure})` : '' }}
                </span>
                <span v-if="isRestaurant && item.presentation && isFieldEnabled('presentation')" class="text-disabled mx-1">|</span>
                <span class="text-primary font-weight-black text-uppercase truncate" style="max-inline-size: 180px;">
                  {{ isMiniMarket ? (item.category?.name || 'SIN CATEGORÍA') : (item.laboratory?.name || 'S/L') }}
                </span>
                <template v-if="getProductLocations(item).length > 0">
                  <span class="text-disabled mx-1">|</span>
                  <span class="text-success font-weight-black text-uppercase">
                    📍 {{ getProductLocations(item).join(', ') }}
                  </span>
                </template>
                <template v-if="item.variants && item.variants.length > 0">
                  <span class="text-disabled mx-1">|</span>
                  <VMenu open-on-hover location="bottom start" offset="6px">
                    <template #activator="{ props: vMenuProps }">
                      <VChip v-bind="vMenuProps" size="x-small" variant="tonal" color="primary" class="font-weight-black px-1.5 cursor-pointer" density="compact">
                        <VIcon icon="tabler-palette" size="12" class="me-1" />
                        {{ item.variants.length }} {{ item.variants.length === 1 ? 'variante' : 'variantes' }}
                      </VChip>
                    </template>
                    <VCard min-width="220" max-width="300" class="pa-2 rounded-lg border shadow-md">
                      <div class="text-caption font-weight-bold text-disabled text-uppercase px-2 py-1 border-b mb-1">
                        Stock por Variante
                      </div>
                      <div v-for="v in item.variants" :key="v.id" class="d-flex align-center justify-space-between px-2 py-1 text-caption">
                        <div class="d-flex align-center gap-2 text-truncate">
                          <span
                            v-if="v.color_hex"
                            class="rounded-circle border d-inline-block"
                            :style="{ width: '10px', height: '10px', backgroundColor: v.color_hex }"
                          />
                          <span class="font-weight-medium text-truncate">{{ v.attribute_value }}</span>
                        </div>
                        <VChip size="x-small" :color="(v.stock || 0) > 0 ? 'success' : 'error'" variant="tonal" class="font-weight-black">
                          {{ v.stock ?? 0 }} u.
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
              v-if="item.lots && item.lots.length > 0 && brandingStore.settings.enable_lots"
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
          </div>
        </template>

        <template #item.next_expiration="{ item }">
          <span class="text-xs font-weight-medium">{{ nextExpirationDate(item) }}</span>
        </template>

        <template #item.unit_cost="{ item }">
          <div class="d-flex flex-column">
            <span class="text-sm font-weight-medium text-high-emphasis">
              {{ formatPriceWithCurrency(item.unit_cost) }}
            </span>
            <span
              v-if="isRestaurant && item.presentation && Number(item.presentation) > 1"
              class="text-super-xs text-disabled font-weight-medium"
            >
              x paq ({{ item.presentation }} {{ item.unit_of_measure || '' }})
            </span>
            <span
              v-else-if="isRestaurant && item.unit_of_measure"
              class="text-super-xs text-disabled font-weight-medium"
            >
              x {{ item.unit_of_measure }}
            </span>
          </div>
        </template>

        <template #item.sale_price="{ item }">
          <div class="d-flex flex-column text-end">
            <span class="text-sm font-weight-black text-primary">{{
              formatPriceWithCurrency(calculateSalePriceWithIva(item).price, calculateSalePriceWithIva(item).isAlreadyConverted)
            }}</span>
            <span v-if="item.iva == 1" class="text-super-xs text-success"
              >IVA INC.</span
            >
          </div>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-center gap-1">
            <template v-if="mode === 'products'">
              <IconBtn
                v-if="canEdit && brandingStore.settings.enable_ecommerce_toggle !== false"
                @click="toggleActiveProduct(item)"
                :color="item.is_active !== false && item.is_active !== 0 ? 'success' : 'error'"
                size="small"
              >
                <VIcon icon="tabler-power" size="18" />
                <VTooltip activator="parent">
                  {{ item.is_active !== false && item.is_active !== 0 ? 'Habilitado (Visible en e-commerce)' : 'Inhabilitado (Oculto en e-commerce)' }}
                </VTooltip>
              </IconBtn>
              <IconBtn @click="emit('view-stats', item)" color="primary" size="small">
                <VIcon icon="tabler-eye" size="18" />
                <VTooltip activator="parent">Ver Estadísticas</VTooltip>
              </IconBtn>
              <IconBtn v-if="canEdit || canEditPrice" @click="emit('edit-product', item)" color="warning" size="small">
                <VIcon icon="tabler-edit" size="18" />
                <VTooltip activator="parent">Editar</VTooltip>
              </IconBtn>
              <IconBtn
                v-if="props.onlyDeleted && canDelete"
                @click="emit('restore-product', item.id)"
                color="success"
                size="small"
              >
                <VIcon icon="tabler-rotate-clockwise" size="18" />
                <VTooltip activator="parent">Restaurar</VTooltip>
              </IconBtn>
              <IconBtn
                v-if="canMerge && brandingStore.settings.enable_merge"
                color="info"
                size="small"
                @click="openMergeModal(item)"
              >
                <VIcon icon="tabler-package" size="18" />
                <VTooltip activator="parent">Fusionar</VTooltip>
              </IconBtn>
              <IconBtn
                v-if="canDelete"
                @click="emit('delete-product', item.id)"
                color="error"
                size="small"
              >
                <VIcon icon="tabler-trash" size="18" />
                <VTooltip activator="parent">Eliminar</VTooltip>
              </IconBtn>
            </template>

            <template v-else-if="mode === 'master'">
              <IconBtn v-if="canEdit || canEditPrice" @click="emit('edit-product', item)" color="warning" size="small">
                <VIcon icon="tabler-edit" size="18" />
                <VTooltip activator="parent">Editar Ficha Maestra</VTooltip>
              </IconBtn>
              <IconBtn
                v-if="canMerge && brandingStore.settings.enable_merge !== false"
                color="info"
                size="small"
                @click="openMergeModal(item)"
              >
                <VIcon icon="tabler-package" size="18" />
                <VTooltip activator="parent">Fusionar Productos</VTooltip>
              </IconBtn>
              <IconBtn
                v-if="canDelete"
                color="error"
                size="small"
                @click="emit('delete-product', item.id)"
              >
                <VIcon icon="tabler-trash" size="18" />
                <VTooltip activator="parent">Eliminar del Master</VTooltip>
              </IconBtn>
            </template>

            <template v-else-if="mode === 'inventory'">
              <IconBtn 
                @click="emit('count-product', item)" 
                color="primary"
                size="small"
              >
                <VIcon icon="tabler-clipboard-check" size="18" />
                <VTooltip activator="parent" location="top">Contar producto</VTooltip>
              </IconBtn>
            </template>

            <template v-else-if="mode === 'add-to-invoice'">
              <IconBtn
                variant="tonal"
                color="success"
                size="small"
                @click="emit('add-product-to-invoice', item)"
              >
                <VIcon icon="tabler-plus" size="18" />
                <VTooltip activator="parent" location="top">Añadir a la factura</VTooltip>
              </IconBtn>
            </template>
          </div>
        </template>
      </VDataTableServer>
    </div>

    <!-- Vista de Móvil (Tarjetas Compactas Modularizadas) -->
    <div class="d-block d-md-none pa-2">
      <VProgressLinear v-if="props.loading" indeterminate color="primary" class="mb-2" />
      
      <div v-if="props.products.length === 0 && !props.loading" class="text-center py-8 text-disabled">
        No se encontraron productos.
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
      :categories="props.categories"
      @change-category="handleBulkChangeCategory"
      @delete-selected="handleBulkDelete"
      @clear-selection="selectedProducts = []"
    />
    <v-dialog
      v-model="previewPhoto.show"
      max-width="500"
    >
      <v-card>
        <v-card-title class="d-flex align-center justify-space-between text-subtitle-1">
          <span class="text-truncate">{{ previewPhoto.name }}</span>
          <v-btn
            icon="tabler-x"
            variant="text"
            size="small"
            @click="previewPhoto.show = false"
          />
        </v-card-title>
        <v-card-text class="bg-white pa-4 d-flex justify-center">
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

.gap-1 { gap: 4px !important; }
.gap-2 { gap: 8px !important; }
.gap-3 { gap: 12px !important; }

:deep(.v-data-table th) {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
  font-size: 0.75rem !important;
  font-weight: 700 !important;
  text-transform: uppercase;
}
</style>
