<script setup>
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { roundIaAnalysis } from "@/utils/iaAnalysisRounding";
import { computed, reactive, ref, watch } from "vue";
import { useDisplay } from "vuetify";

const brandingStore = useBrandingStore();
const showProductPhotos = computed(() => Boolean(brandingStore.settings?.show_product_photos));

const previewPhoto = ref({
  show: false,
  url: "",
  name: "",
});

const openPhotoPreview = (item) => {
  if (!item?.photo_url) return;
  previewPhoto.value = {
    show: true,
    url: item.photo_url,
    name: item.name || "Producto",
  };
};

// Comparativa lado a lado (1 producto -> N droguerías)
const compareModal = reactive({
  show: false,
  loading: false,
  title: "",
  consolidatedStock: 0,
  offers: [],
  addingId: null,
});

const openCompareModal = async (item) => {
  compareModal.show = true;
  compareModal.loading = true;
  compareModal.title = item.name || "Comparativa de Droguerías";
  compareModal.offers = [];
  compareModal.consolidatedStock = 0;

  try {
    const { data } = await axios.get("/suppliers/compare-product", {
      params: {
        product_supplier_id: item.id,
        product_id: item.product_id || undefined,
        barcode: item.barcode_match || undefined,
      },
    });
    const res = data.data || {};
    compareModal.offers = res.offers || [];
    compareModal.consolidatedStock = res.consolidated_stock || 0;
  } catch {
    toast.error("No se pudo cargar la comparativa de droguerías.");
  } finally {
    compareModal.loading = false;
  }
};

const orderFromCompareOffer = (offer) => {
  compareModal.addingId = offer.id;
  emit(
    "send-product",
    {
      id: offer.id,
      quantity: 1,
      item: { ...offer, id: offer.id },
    },
    () => {
      compareModal.addingId = null;
    }
  );
};

// Cotizador masivo por Excel (BARRA + CANTIDAD) o Portapapeles
const bulkQuoteModal = reactive({
  show: false,
  tab: "excel",
  loading: false,
  addingAll: false,
  file: null,
  rawText: "",
  items: [],
  notFound: [],
  summary: null,
});

const submitBulkTextQuote = async () => {
  if (!bulkQuoteModal.rawText?.trim()) {
    toast.warning("Pega al menos una línea con código/nombre y cantidad.");
    return;
  }
  bulkQuoteModal.loading = true;
  try {
    const { data } = await axios.post("/suppliers/bulk-quote-text", {
      raw_text: bulkQuoteModal.rawText,
    });
    const res = data.data || {};
    bulkQuoteModal.items = res.items || [];
    bulkQuoteModal.notFound = res.notFound || res.not_found || [];
    bulkQuoteModal.summary = res.summary || null;
  } catch (error) {
    toast.error(error.response?.data?.message || "No se pudo procesar el texto.");
  } finally {
    bulkQuoteModal.loading = false;
  }
};

// Tendencia 8 semanas
const trendModal = reactive({
  show: false,
  loading: false,
  title: "",
  signals: [],
  snapshots: [],
});

const openTrendModal = async (item) => {
  const bc = item.barcode || item.barcode_match;
  if (!bc) {
    toast.warning("Este producto no tiene código de barra para consultar histórico.");
    return;
  }
  trendModal.show = true;
  trendModal.loading = true;
  trendModal.title = item.name || bc;
  trendModal.signals = [];
  trendModal.snapshots = [];
  try {
    const { data } = await axios.get("/suppliers/market-history", { params: { barcode: bc } });
    const res = data.data || {};
    trendModal.signals = res.signals || [];
    trendModal.snapshots = res.snapshots || [];
  } catch {
    toast.error("No se pudo cargar la tendencia de 8 semanas.");
  } finally {
    trendModal.loading = false;
  }
};

// Auditoría RNK-1 (Desvíos + Ranking) y Optimizador de Mínimos
const auditModal = reactive({
  show: false,
  tab: "ranking",
  loading: false,
  optimizing: false,
  deviations: { total_overcost_usd: 0, count: 0, items: [] },
  ranking: { total_skus: 0, ranking: [] },
});

const openAuditModal = async () => {
  auditModal.show = true;
  auditModal.loading = true;
  try {
    const [devRes, rnkRes] = await Promise.all([
      axios.get("/suppliers/rnk1-deviations"),
      axios.get("/suppliers/rnk1-ranking"),
    ]);
    auditModal.deviations = devRes.data.data || { total_overcost_usd: 0, count: 0, items: [] };
    auditModal.ranking = rnkRes.data.data || { total_skus: 0, ranking: [] };
  } catch {
    toast.error("No se pudo cargar la auditoría RNK-1.");
  } finally {
    auditModal.loading = false;
  }
};

const optimizeMinimums = async () => {
  auditModal.optimizing = true;
  try {
    const { data } = await axios.post("/suppliers/purchase-orders/optimize-minimums");
    toast.success(data.data?.message || "Órdenes pendientes optimizadas.");
  } catch {
    toast.error("No se pudo optimizar los mínimos de compra.");
  } finally {
    auditModal.optimizing = false;
  }
};

const submitBulkQuote = async () => {
  const rawFile = Array.isArray(bulkQuoteModal.file) ? bulkQuoteModal.file[0] : bulkQuoteModal.file;
  if (!rawFile) {
    toast.warning("Selecciona un archivo Excel o CSV con columnas BARRA y CANTIDAD.");
    return;
  }
  bulkQuoteModal.loading = true;
  try {
    const formData = new FormData();
    formData.append("file", rawFile);
    const { data } = await axios.post("/suppliers/bulk-quote", formData, {
      headers: { "Content-Type": "multipart/form-data" },
    });
    const res = data.data || {};
    bulkQuoteModal.items = res.items || [];
    bulkQuoteModal.notFound = res.notFound || res.not_found || [];
    bulkQuoteModal.summary = res.summary || null;
  } catch (error) {
    toast.error(error.response?.data?.message || "No se pudo procesar el archivo.");
  } finally {
    bulkQuoteModal.loading = false;
  }
};

const addAllBulkQuoted = async () => {
  if (!bulkQuoteModal.items.length) return;
  bulkQuoteModal.addingAll = true;
  let okCount = 0;
  try {
    for (const row of bulkQuoteModal.items) {
      await axios.post("/suppliers/add-product-to-order", {
        productId: row.product_supplier_id,
        quantity: row.requested_qty,
        discount: true,
      });
      okCount++;
    }
    toast.success(`Se agregaron ${okCount} renglones al pedido por droguería.`);
    bulkQuoteModal.show = false;
  } catch (error) {
    toast.error(error.response?.data?.message || `Se agregaron ${okCount} renglones antes de un error.`);
  } finally {
    bulkQuoteModal.addingAll = false;
  }
};

const props = defineProps({
  products: { type: Array, required: true },
  loading: { type: Boolean, default: false },
  totalProducts: { type: Number, required: true },
  itemsPerPage: { type: Number, required: true },
  page: { type: Number, required: true },
  quantityErrors: { type: Object, default: () => ({}) },
  enableUsdAmountCol: { type: Boolean, default: false },
  enableDiscountCol: { type: Boolean, default: false },
  // Props de búsqueda
  searchQuery: { type: String, default: "" },
  isStrictSearch: { type: Boolean, default: false },
  // Producto seleccionado desde la tabla inferior (para calcular diferencia de precio)
  selectedProduct: { type: Object, default: null },
  sortBy: { type: Array, default: () => [] },
  // Filtros avanzados
  laboratories: { type: Array, default: () => [] },
  selectedLaboratory: { type: Array, default: () => [] },
  groups: { type: Array, default: () => [] },
  selectedGroup: { type: Array, default: () => [] },
  origins: { type: Array, default: () => [] },
  selectedOrigin: [Number, String, null],
  suppliers: { type: Array, default: () => [] },
  selectedSupplier: [Number, String, null],
  enableDiscounts: Boolean,
  isNeedsVisible: { type: Boolean, default: false },
  isUpdatingAll: { type: Boolean, default: false },
  groupByProduct: { type: Boolean, default: true },
});

const emit = defineEmits([
  "update:options",
  "send-product",
  "toggle-status",
  "update:searchQuery",
  "update:isStrictSearch",
  "update:groupByProduct",
  "update:selectedLaboratory",
  "update:selectedGroup",
  "update:selectedOrigin",
  "update:selectedSupplier",
  "update:enableDiscounts",
  "update:enableUsdAmountCol",
  "update:enableDiscountCol",
  "update:sortBy",
  "sync-apis",
  "toggle-needs",
]);

const { mdAndUp } = useDisplay();
const localSearch = ref(props.searchQuery);
const isAdvancedFiltersVisible = ref(false);
const isTogglingStatus = reactive({});

const onToggleStatusClick = (item) => {
  isTogglingStatus[item.id] = true;
  emit('toggle-status', item);
  setTimeout(() => {
    delete isTogglingStatus[item.id];
  }, 1200);
};

const toggleAdvancedFilters = () => {
  isAdvancedFiltersVisible.value = !isAdvancedFiltersVisible.value;
};

const hasActiveAdvancedFilters = computed(() => {
  return props.selectedLaboratory?.length > 0;
});

// Emitir cambios hacia el padre inmediatamente
watch(localSearch, (newVal) => {
  emit('update:searchQuery', newVal ?? '');
});

// Sincronizar localSearch si cambia desde fuera
watch(
  () => props.searchQuery,
  (newVal) => {
    if (newVal !== localSearch.value) {
      localSearch.value = newVal ?? '';
    }
  },
);

const rows = reactive({});
const getQty = (id) => {
  if (id in rows) return rows[id];
  // Si no se ha modificado manualmente, traer la sugerencia de la IA si existe un producto seleccionado
  if (props.selectedProduct && props.selectedProduct.solicitar) {
    const suggested = roundIaAnalysis(props.selectedProduct.solicitar);
    return suggested > 0 ? suggested : 1;
  }
  return 1;
};

const formatBs = (amount) => {
  return (
    new Intl.NumberFormat("es-VE", {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    }).format(amount) + " Bs."
  );
};
const formatUsd = (amount) => {
  const num = parseFloat(amount);
  if (isNaN(num)) return "0.00";
  return new Intl.NumberFormat("es-VE", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(num);
};

const getEffectiveCost = (item) => {
  const c1 = parseFloat(item.unit_cost_usd || 0);
  const c2 = parseFloat(item.final_cost_usd || 0);
  if (props.enableDiscounts) {
    return c2 > 0 ? c2 : c1;
  }
  return c1 > 0 ? c1 : c2;
};

const getPriceDiff = (item) => {
  const currentCost = parseFloat(
    props.selectedProduct?.current_unit_cost ?? 
    props.selectedProduct?.unit_cost ?? 
    item.our_cost_usd ?? 
    0
  );
  if (!currentCost || currentCost === 0) return null;

  const supplierCost = getEffectiveCost(item);
  if (!supplierCost || isNaN(supplierCost) || supplierCost <= 0) return null;

  const diff = ((currentCost - supplierCost) / currentCost) * 100;
  const absDiff = Math.abs(diff).toFixed(1);

  if (diff > 0.5) {
    return { diff, shortLabel: `${absDiff}%`, label: `${absDiff}% más barato`, color: "success", icon: 'tabler-trending-down' };
  } else if (diff < -0.5) {
    return { diff, shortLabel: `${absDiff}%`, label: `${absDiff}% más caro`, color: "error", icon: 'tabler-trending-up' };
  }
  return { diff: 0, shortLabel: "0%", label: "Precio igual", color: "warning", icon: 'tabler-minus' };
};

const hasUsdDiscount = (item) => {
  const full = parseFloat(item.unit_cost_usd || 0);
  const disc = parseFloat(item.final_cost_usd || 0);
  return disc > 0 && disc < full;
};

const hasBsDiscount = (item) => {
  const full = parseFloat(item.unit_cost || 0);
  const disc = parseFloat(item.final_cost_bs || 0);
  return disc > 0 && disc < full;
};

const usdDiscountPercent = (item) => {
  const full = parseFloat(item.unit_cost_usd || 0);
  const disc = parseFloat(item.final_cost_usd || 0);
  if (full <= 0) return 0;
  return Math.round((1 - (disc / full)) * 100);
};

const bsDiscountPercent = (item) => {
  const full = parseFloat(item.unit_cost || 0);
  const disc = parseFloat(item.final_cost_bs || 0);
  if (full <= 0) return 0;
  return Math.round((1 - (disc / full)) * 100);
};

const isProcessing = ref({});

const focusAdjacentQtyInput = (currentEl, direction) => {
  const inputs = Array.from(document.querySelectorAll('.compact-qty-input input'));
  const idx = inputs.indexOf(currentEl);
  if (idx === -1) return;
  const next = inputs[idx + direction];
  if (next) {
    next.focus();
    next.select();
  }
};

const onQtyKeydown = (e, item) => {
  if (e.key === 'Enter') {
    onActionClick(item);
    focusAdjacentQtyInput(e.target, 1);
  } else if (e.key === 'ArrowDown') {
    focusAdjacentQtyInput(e.target, 1);
  } else if (e.key === 'ArrowUp') {
    focusAdjacentQtyInput(e.target, -1);
  }
};

// Selección inline de droguería por fila (Vista Maestra)
const selectedOfferMap = reactive({});

const getActiveOffer = (item) => {
  const chosenId = selectedOfferMap[item.id];
  if (chosenId && Array.isArray(item.alternative_offers)) {
    const found = item.alternative_offers.find(a => a.id === chosenId);
    if (found) {
      return {
        ...item,
        id: found.id,
        supplier_id: found.supplier_id,
        supplier_name: found.supplier_name,
        supplier_logo: found.supplier_logo,
        unit_cost_usd: found.unit_cost_usd,
        final_cost_usd: found.effective_usd,
        discount_percentage: found.discount_percentage,
        supplier_stock: found.stock,
        credit_days: found.credit_days,
        expiration: found.expiration,
        is_outlier_price: found.is_outlier_price,
      };
    }
  }
  return item;
};

const formatOfferSelectTitle = (offer) => {
  const flag = offer.is_outlier_price ? " [ATÍPICO]" : "";
  const shownPrice = props.enableDiscounts
    ? Number(offer.effective_usd ?? offer.unit_cost_usd ?? 0)
    : Number(offer.unit_cost_usd ?? offer.effective_usd ?? 0);
  return `${offer.supplier_name} — $${shownPrice.toFixed(2)} (${offer.stock} ud.)${flag}`;
};

const onActionClick = (item) => {
  const active = getActiveOffer(item);
  const qty = getQty(item.id);
  const avail = Number(active.supplier_stock || 0);
  const alts = item.alternative_offers || [];

  // Split automático si se pide más que el stock del #1 y hay un #2 disponible
  if (avail > 0 && qty > avail && alts.length > 1) {
    const second = alts.find(a => a.id !== active.id && a.stock > 0 && !a.is_outlier_price);
    if (second) {
      const rem = qty - avail;
      isProcessing.value[item.id] = true;
      emit("send-product", { id: active.id, quantity: avail, item: active }, () => {
        emit("send-product", { id: second.id, quantity: rem, item: { ...item, id: second.id } }, () => {
          isProcessing.value[item.id] = false;
        });
      });
      toast.info(`Split automático: ${avail} ud. en ${active.supplier_name} y ${rem} ud. en ${second.supplier_name}.`);
      return;
    }
  }

  isProcessing.value[item.id] = true;
  emit('send-product', { 
    id: active.id, 
    quantity: qty, 
    item: active 
  }, () => {
    isProcessing.value[item.id] = false;
  });
};

const getDisplayedActivePrice = (item) => {
  const active = getActiveOffer(item);
  return props.enableDiscounts
    ? (parseFloat(active.final_cost_usd) > 0 ? active.final_cost_usd : active.unit_cost_usd)
    : active.unit_cost_usd;
};

const headers = computed(() => [
  { title: "PRODUCTO", key: "name", sortable: true, width: "260px" },
  { title: "PEDIR", key: "actions", sortable: false, width: "310px" },
  { title: "MI COSTO", key: "our_cost", sortable: false, width: "90px", align: 'end' },
  { title: "COSTO 1", key: "unit_cost_usd", sortable: true, width: "105px", align: 'end' },
  { title: "COSTO 2", key: "final_cost_usd", sortable: true, width: "105px", align: 'end' },
  { title: "CRÉDITO", key: "credit_days", sortable: true, width: "85px", align: 'center' },
  { title: "EXP", key: "expiration", sortable: true, width: "90px", align: 'center' },
]);
</script>

<template>
  <div class="comparator-products-container">
    <!-- Header de Sección y Búsqueda (Estandarizado) -->
    <VCard class="mb-4 rounded-lg border shadow-sm overflow-hidden bg-surface">
      <VCardText class="pa-4">
        <VRow align="center" no-gutters class="gap-2">
          <!-- Buscador Principal con botón integrado de Búsqueda Estricta -->
          <VCol cols="12" sm="7" md="8" lg="7" class="flex-grow-1">
            <VTextField
              :model-value="props.searchQuery"
              @update:model-value="(val) => emit('update:searchQuery', val ?? '')"
              placeholder="Buscar producto o proveedor..."
              clearable
              density="compact"
              hide-details
              prepend-inner-icon="tabler-search"
            >
              <template #append-inner>
                <VBtn
                  size="x-small"
                  :variant="props.isStrictSearch ? 'flat' : 'tonal'"
                  :color="props.isStrictSearch ? 'warning' : 'secondary'"
                  class="text-super-xs font-weight-bold px-2"
                  @click.stop="emit('update:isStrictSearch', !props.isStrictSearch)"
                >
                  <VIcon
                    :icon="props.isStrictSearch ? 'tabler-check' : 'tabler-switch-horizontal'"
                    size="12"
                    class="me-1"
                  />
                  {{ props.isStrictSearch ? 'Estricta' : 'Flexible' }}
                  <VTooltip activator="parent" location="top">
                    {{ props.isStrictSearch ? 'Modo Estricto (código/id exacto). Clic para cambiar a flexible.' : 'Modo Flexible (por palabras). Clic para cambiar a estricto.' }}
                  </VTooltip>
                </VBtn>
              </template>
            </VTextField>
          </VCol>

          <VSpacer />

          <!-- Acciones Estructuradas -->
          <div class="d-flex align-center flex-wrap gap-2">
            <div class="d-flex align-center px-3 rounded-lg border bg-var-theme-background" style="height: 36px;">
              <VSwitch
                :model-value="props.groupByProduct"
                @update:model-value="emit('update:groupByProduct', $event)"
                label="Vista Maestra"
                density="compact"
                color="primary"
                hide-details
              />
            </div>

            <VBtn
              variant="tonal"
              color="success"
              height="36"
              prepend-icon="tabler-file-spreadsheet"
              class="rounded-lg font-weight-bold text-xs"
              @click="bulkQuoteModal.show = true"
            >
              Cotizar
              <VTooltip activator="parent" location="top">Cotizar desde Excel o Portapapeles</VTooltip>
            </VBtn>

            <VBtn
              variant="tonal"
              color="warning"
              height="36"
              prepend-icon="tabler-trophy"
              class="rounded-lg font-weight-bold text-xs"
              @click="openAuditModal"
            >
              RNK-1
              <VTooltip activator="parent" location="top">Ranking RNK-1 y Auditoría de Desvíos</VTooltip>
            </VBtn>

            <VBtn
              variant="tonal"
              color="secondary"
              height="36"
              prepend-icon="tabler-wand"
              class="rounded-lg font-weight-bold text-xs"
              :loading="auditModal.optimizing"
              @click="optimizeMinimums"
            >
              Mínimos
              <VTooltip activator="parent" location="top">Optimizar Mínimos en Órdenes Pendientes</VTooltip>
            </VBtn>

            <VDivider vertical class="mx-1 my-1" />

            <!-- Toggle Filtros -->
            <VBtn
              icon
              variant="tonal"
              :color="isAdvancedFiltersVisible ? 'primary' : 'secondary'"
              size="38"
              class="rounded-circle shadow-sm"
              @click="toggleAdvancedFilters"
            >
              <VIcon :icon="isAdvancedFiltersVisible ? 'tabler-filter-off' : 'tabler-filter'" size="20" />
              <VTooltip activator="parent" location="top">Filtros Avanzados</VTooltip>
              <VBadge
                v-if="hasActiveAdvancedFilters && !isAdvancedFiltersVisible"
                color="error"
                dot
                offset-x="2"
                offset-y="-2"
              />
            </VBtn>

            <!-- Sincronizar APIs (Movido desde el panel avanzado) -->
            <VBtn
              icon
              variant="tonal"
              color="info"
              size="38"
              class="rounded-circle shadow-sm"
              :disabled="props.isUpdatingAll"
              @click="emit('sync-apis')"
            >
              <VIcon
                :icon="props.isUpdatingAll ? 'tabler-loader-2' : 'tabler-cloud-download'"
                :class="{ 'spin-icon': props.isUpdatingAll }"
                size="20"
              />
              <VTooltip activator="parent" location="top">
                {{ props.isUpdatingAll ? 'Sincronizando APIs...' : 'Actualizar APIs' }}
              </VTooltip>
            </VBtn>

            <VDivider vertical class="mx-1 my-2 border-opacity-10" />

            <!-- Limpiar Filtros -->
            <VBtn
              icon
              variant="text"
              color="secondary"
              size="38"
              class="rounded-circle shadow-sm"
              @click="$emit('update:searchQuery', '')"
            >
              <VIcon icon="tabler-eraser" size="20" />
              <VTooltip activator="parent" location="top">Limpiar Filtros</VTooltip>
            </VBtn>

            <VDivider vertical class="mx-1 my-2 border-opacity-10" />

            <!-- Botón para Mostrar / Ocultar Necesidades IA -->
            <VBtn
              icon
              :variant="props.isNeedsVisible ? 'tonal' : 'elevated'"
              :color="props.isNeedsVisible ? 'primary' : 'primary'"
              size="38"
              class="rounded-circle shadow-sm"
              @click="emit('toggle-needs')"
            >
              <VIcon
                :icon="props.isNeedsVisible ? 'tabler-layout-sidebar-right-collapse' : 'tabler-layout-sidebar-right-expand'"
                size="20"
              />
              <VTooltip activator="parent" location="top">
                {{ props.isNeedsVisible ? 'Ocultar Necesidades IA' : 'Ver Necesidades IA' }}
              </VTooltip>
            </VBtn>
          </div>
        </VRow>

        <!-- Panel de Filtros Avanzados -->
        <VExpandTransition>
          <div v-show="isAdvancedFiltersVisible" class="pt-4 mt-4 border-t">
            <VRow dense align="center">
              <!-- Selecciones Principales en 1 Sola Línea -->
              <VCol cols="12" sm="6" md="3">
                <VAutocomplete
                  :model-value="props.selectedLaboratory"
                  :items="props.laboratories"
                  placeholder="Laboratorios"
                  item-title="name"
                  item-value="id"
                  multiple
                  chips
                  closable-chips
                  clearable
                  hide-details
                  density="compact"
                  prepend-inner-icon="tabler-flask"
                  @update:model-value="emit('update:selectedLaboratory', $event)"
                />
              </VCol>
              
              <VCol cols="12" sm="6" md="3">
                <VAutocomplete
                  :model-value="props.selectedGroup"
                  :items="props.groups"
                  placeholder="Grupos"
                  item-title="name"
                  item-value="id"
                  multiple
                  chips
                  closable-chips
                  clearable
                  hide-details
                  density="compact"
                  prepend-inner-icon="tabler-tags"
                  @update:model-value="emit('update:selectedGroup', $event)"
                />
              </VCol>

              <VCol cols="12" sm="6" md="3">
                <VSelect
                  :model-value="props.selectedOrigin"
                  :items="props.origins"
                  placeholder="Origen"
                  item-title="name"
                  item-value="id"
                  clearable
                  hide-details
                  density="compact"
                  prepend-inner-icon="tabler-map-pin"
                  @update:model-value="emit('update:selectedOrigin', $event)"
                />
              </VCol>

              <VCol cols="12" sm="6" md="3">
                <VAutocomplete
                  :model-value="props.selectedSupplier"
                  :items="props.suppliers"
                  placeholder="Proveedor Específico"
                  item-title="name"
                  item-value="id"
                  clearable
                  hide-details
                  density="compact"
                  prepend-inner-icon="tabler-building-warehouse"
                  @update:model-value="emit('update:selectedSupplier', $event)"
                />
              </VCol>

              <!-- Switches Principales -->
              <VCol cols="12" class="mt-2">
                <div class="d-flex flex-wrap ga-6 align-center">
                  <VSwitch
                    :model-value="props.enableDiscounts"
                    label="Usar Costo 2"
                    color="primary"
                    density="compact"
                    hide-details
                    @update:model-value="emit('update:enableDiscounts', $event)"
                  />
                  <span class="text-caption text-disabled">
                    {{ props.enableDiscounts ? 'Comparando y pidiendo con Costo 2' : 'Comparando y pidiendo con Costo 1' }}
                  </span>
                  <VSpacer />
                </div>
              </VCol>
            </VRow>
          </div>
        </VExpandTransition>
      </VCardText>
    </VCard>

    <!-- Alerta de Comparación -->
    <VAlert
      v-if="selectedProduct"
      type="info"
      variant="tonal"
      density="compact"
      class="mb-4 border-0"
      rounded="lg"
      icon="tabler-arrows-exchange"
    >
      <div class="text-xs">
        Comparando: <strong>{{ selectedProduct.name }}</strong>
        <span v-if="selectedProduct.current_unit_cost" class="opacity-70 ml-1">
          (${{ parseFloat(selectedProduct.current_unit_cost).toFixed(2) }})
        </span>
      </div>
    </VAlert>

    <!-- Tabla Principal (Unified VCard) -->
    <VCard class="rounded-lg border shadow-sm overflow-hidden bg-surface">
      <!-- Vista Desktop -->
      <div v-if="mdAndUp" class="d-none d-md-block">
        <VDataTableServer
          :items-per-page="props.itemsPerPage"
          :page="props.page"
          :headers="headers"
          :items="props.products"
          :items-length="props.totalProducts"
          :loading="props.loading"
          :sort-by="props.sortBy"
          @update:sort-by="emit('update:sortBy', $event)"
          hover
          density="compact"
          class="text-no-wrap premium-table"
          @update:options="(options) => emit('update:options', options)"
        >
          <template #item.name="{ item }">
            <div
              class="d-flex align-center gap-x-3 py-2"
              :class="{ 'opacity-60': item.is_active === false }"
              style="min-inline-size: 175px; white-space: normal !important;"
            >
              <v-avatar
                size="72"
                rounded="lg"
                color="white"
                class="flex-shrink-0 border bg-white shadow-sm"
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
                  size="28"
                  color="grey"
                />
              </v-avatar>
              <div class="d-flex flex-column w-100">
                <div class="d-flex align-center flex-wrap gap-1 mb-1">
                  <span
                    class="text-xs font-weight-black text-uppercase leading-tight"
                    :class="item.is_active === false ? 'text-disabled text-decoration-line-through' : 'text-high-emphasis'"
                    :title="item.name"
                  >
                    {{ item.name.toUpperCase() }}
                  </span>
                  <VChip
                    v-if="item.is_active === false"
                    color="error"
                    size="x-small"
                    variant="tonal"
                    density="compact"
                    class="font-weight-bold ms-1"
                  >
                    Desactivado
                  </VChip>
                </div>

                <div class="d-flex align-center flex-wrap gap-x-2 text-super-xs font-weight-bold mb-1">
                  <span v-if="item.barcode || item.barcode_match" class="text-medium-emphasis">
                    <VIcon icon="tabler-barcode" size="11" class="me-1" />{{ item.barcode || item.barcode_match }}
                  </span>
                  <span v-if="item.active_ingredient" class="text-disabled uppercase">
                    | {{ item.active_ingredient.toUpperCase() }}
                  </span>
                  <span v-if="item.laboratory_name" class="text-primary uppercase">
                    | {{ item.laboratory_name.toUpperCase() }}
                  </span>
                </div>

                <!-- Fila de Badges de Mercado -->
                <div class="d-flex align-center flex-wrap gap-1 mt-1">
                  <VChip v-if="item.is_psychotropic" size="x-small" color="error" variant="flat">PSICOTRÓPICO</VChip>
                  <VChip v-if="(item.consolidated_stock || 0) > 0" size="x-small" color="success" variant="tonal" class="font-weight-bold">
                    STOCK GLOBAL: {{ item.consolidated_stock }}
                    <VTooltip activator="parent" location="top">Stock consolidado sumando todas las droguerías conectadas</VTooltip>
                  </VChip>
                  <VChip
                    v-for="sig in (item.market_signals || [])"
                    :key="sig"
                    size="x-small"
                    :color="sig === 'P. Alza' || sig === 'Escasez' ? 'warning' : 'success'"
                    variant="outlined"
                  >
                    {{ sig }}
                  </VChip>
                </div>
              </div>
            </div>
          </template>

          <template #item.our_cost="{ item }">
            <span v-if="parseFloat(selectedProduct?.current_unit_cost ?? selectedProduct?.unit_cost ?? item.our_cost_usd ?? 0) > 0" class="text-sm font-weight-medium text-disabled">
              ${{ formatUsd(selectedProduct?.current_unit_cost ?? selectedProduct?.unit_cost ?? item.our_cost_usd) }}
            </span>
            <span v-else class="text-disabled text-xs">—</span>
          </template>

          <template #item.unit_cost_usd="{ item }">
            <div class="d-flex flex-column align-end ga-1">
              <span
                :class="!props.enableDiscounts ? 'text-body-1 font-weight-black text-primary' : 'text-xs text-medium-emphasis'"
              >
                ${{ formatUsd(getActiveOffer(item).unit_cost_usd) }}
              </span>

              <VChip
                v-if="!props.enableDiscounts && getActiveOffer(item).is_outlier_price"
                color="warning"
                size="x-small"
                variant="tonal"
                density="compact"
                class="font-weight-bold text-super-xs"
              >
                Precio atípico
              </VChip>

              <!-- Ahorro / Diferencia cuando se usa Costo 1 -->
              <div v-else-if="!props.enableDiscounts && getPriceDiff(getActiveOffer(item))">
                <VChip
                  :color="getPriceDiff(getActiveOffer(item)).color"
                  size="x-small"
                  variant="tonal"
                  density="compact"
                  :prepend-icon="getPriceDiff(getActiveOffer(item)).icon"
                  class="font-weight-bold text-super-xs"
                >
                  {{ props.isNeedsVisible ? getPriceDiff(getActiveOffer(item)).shortLabel : getPriceDiff(getActiveOffer(item)).label }}
                  <VTooltip activator="parent" location="top">
                    {{ getPriceDiff(getActiveOffer(item)).label }}
                  </VTooltip>
                </VChip>
              </div>
            </div>
          </template>

          <template #item.final_cost_usd="{ item }">
            <div class="d-flex flex-column align-end ga-1">
              <span
                :class="props.enableDiscounts ? 'text-body-1 font-weight-black text-primary' : 'text-xs text-medium-emphasis'"
              >
                ${{ formatUsd(parseFloat(getActiveOffer(item).final_cost_usd) > 0 ? getActiveOffer(item).final_cost_usd : getActiveOffer(item).unit_cost_usd) }}
              </span>

              <VChip
                v-if="props.enableDiscounts && getActiveOffer(item).is_outlier_price"
                color="warning"
                size="x-small"
                variant="tonal"
                density="compact"
                class="font-weight-bold text-super-xs"
              >
                Precio atípico
              </VChip>

              <!-- Ahorro / Diferencia cuando se usa Costo 2 -->
              <div v-else-if="props.enableDiscounts && getPriceDiff(getActiveOffer(item))">
                <VChip
                  :color="getPriceDiff(getActiveOffer(item)).color"
                  size="x-small"
                  variant="tonal"
                  density="compact"
                  :prepend-icon="getPriceDiff(getActiveOffer(item)).icon"
                  class="font-weight-bold text-super-xs"
                >
                  {{ props.isNeedsVisible ? getPriceDiff(getActiveOffer(item)).shortLabel : getPriceDiff(getActiveOffer(item)).label }}
                  <VTooltip activator="parent" location="top">
                    {{ getPriceDiff(getActiveOffer(item)).label }}
                  </VTooltip>
                </VChip>
              </div>
            </div>
          </template>

          <template #item.credit_days="{ item }">
            <VChip
              v-if="getActiveOffer(item).credit_days !== null && getActiveOffer(item).credit_days !== undefined"
              :color="Number(getActiveOffer(item).credit_days) > 0 ? 'info' : 'secondary'"
              size="x-small"
              variant="tonal"
              density="compact"
              class="font-weight-bold"
            >
              {{ Number(getActiveOffer(item).credit_days) > 0 ? `${getActiveOffer(item).credit_days} días` : 'Contado' }}
            </VChip>
            <span v-else class="text-disabled text-xs">—</span>
          </template>

          <template #item.expiration="{ item }">
            <span v-if="getActiveOffer(item).expiration" class="text-xs font-weight-medium">
              {{ getActiveOffer(item).expiration }}
            </span>
            <span v-else class="text-disabled text-xs">—</span>
          </template>

          <template #item.actions="{ item }">
            <div class="py-2" style="min-width: 340px; max-width: 390px;">
              <!-- Acciones cuando está Activo: Bloque PEDIR compacto -->
              <template v-if="item.is_active !== false">
                <!-- Fila 1: Tránsito + Inventario + Ojo + Tendencia (Izquierda) | Cantidad + Carrito (Derecha) -->
                <div class="d-flex align-center gap-1 mb-1">
                  <VChip
                    size="small"
                    :color="(item.in_transit || 0) > 0 ? 'warning' : 'secondary'"
                    variant="tonal"
                    class="px-2 font-weight-bold rounded-lg pedir-row-chip"
                  >
                    <VIcon icon="tabler-truck" size="14" class="me-1" />
                    {{ item.in_transit ?? 0 }}
                    <VTooltip activator="parent" location="top">Unidades en tránsito</VTooltip>
                  </VChip>
                  <VChip
                    size="small"
                    :color="(item.own_stock ?? 0) === 0 ? 'error' : ((item.own_stock ?? 0) <= 3 ? 'warning' : 'secondary')"
                    variant="tonal"
                    class="px-2 font-weight-bold rounded-lg pedir-row-chip"
                  >
                    <VIcon icon="tabler-box" size="14" class="me-1" />
                    {{ item.own_stock ?? 0 }}
                    <VTooltip activator="parent" location="top">Tu inventario actual</VTooltip>
                  </VChip>
                  <VBtn
                    icon
                    variant="flat"
                    color="success"
                    size="32"
                    class="rounded-lg flex-shrink-0"
                    @click.stop="openCompareModal(item)"
                  >
                    <VIcon icon="tabler-eye" size="17" color="white" />
                    <VTooltip activator="parent" location="top">Comparar {{ item.alternative_offers?.length || 1 }} droguería(s)</VTooltip>
                  </VBtn>
                  <VBtn
                    icon
                    variant="tonal"
                    color="secondary"
                    size="32"
                    class="rounded-lg flex-shrink-0"
                    @click.stop="openTrendModal(item)"
                  >
                    <VIcon icon="tabler-chart-line" size="16" />
                    <VTooltip activator="parent" location="top">Tendencia 8 semanas</VTooltip>
                  </VBtn>
                  <VSpacer />
                  <VTextField
                    :model-value="getQty(item.id)"
                    @update:model-value="(val) => (rows[item.id] = Number(val))"
                    type="number"
                    variant="outlined"
                    density="compact"
                    hide-details
                    class="compact-qty-input bg-surface"
                    :error="!!quantityErrors[item.id]"
                    @keydown="onQtyKeydown($event, item)"
                  />
                  <VBtn
                    variant="outlined"
                    color="success"
                    width="64"
                    min-width="64"
                    height="32"
                    class="rounded-lg flex-shrink-0 px-0"
                    :loading="isProcessing[item.id]"
                    @click="onActionClick(item)"
                  >
                    <VIcon icon="tabler-shopping-cart-plus" size="20" />
                    <VTooltip activator="parent" location="top">Añadir al pedido</VTooltip>
                  </VBtn>
                </div>

                <!-- Fila 2: Selector Inline de Droguería -->
                <div class="mb-1">
                  <VSelect
                    v-if="item.alternative_offers && item.alternative_offers.length > 1"
                    :model-value="selectedOfferMap[item.id] ?? item.id"
                    @update:model-value="(val) => (selectedOfferMap[item.id] = val)"
                    :items="item.alternative_offers"
                    :item-title="formatOfferSelectTitle"
                    item-value="id"
                    density="compact"
                    variant="outlined"
                    hide-details
                    class="text-xs bg-surface"
                  />
                  <div
                    v-else
                    class="d-flex align-center px-2 py-1 rounded border text-xs font-weight-bold bg-surface"
                  >
                    <VIcon icon="tabler-building-warehouse" size="13" class="me-1 text-disabled" />
                    <span class="text-truncate">{{ getActiveOffer(item).supplier_name }}</span>
                  </div>
                </div>

                <!-- Fila 3: Tarjeta Resumen Logo + PRECIO + Stock Proveedor -->
                <div class="d-flex align-center justify-space-between px-2 py-1 rounded-lg border bg-surface">
                  <div class="d-flex align-center gap-2">
                    <VAvatar size="28" color="white" class="border bg-white">
                      <VImg v-if="getActiveOffer(item).supplier_logo" :src="getActiveOffer(item).supplier_logo" contain />
                      <span v-else class="text-super-xs font-weight-black text-high-emphasis">
                        {{ (getActiveOffer(item).supplier_name || 'DR').slice(0, 2).toUpperCase() }}
                      </span>
                    </VAvatar>
                    <div class="d-flex flex-column leading-tight">
                      <span class="text-super-xs text-medium-emphasis font-weight-bold">PRECIO</span>
                      <span class="text-sm font-weight-black text-high-emphasis">
                        ${{ formatUsd(getDisplayedActivePrice(item)) }}
                      </span>
                    </div>
                  </div>
                  <VChip
                    size="x-small"
                    color="secondary"
                    variant="tonal"
                    prepend-icon="tabler-packages"
                    class="font-weight-black"
                  >
                    {{ getActiveOffer(item).supplier_stock ?? 0 }}
                    <VTooltip activator="parent" location="top">Stock disponible en esta droguería</VTooltip>
                  </VChip>
                </div>
              </template>

              <!-- Acciones cuando está Desactivado -->
              <template v-else>
                <VBtn
                  variant="tonal"
                  color="success"
                  size="small"
                  class="rounded-pill px-2 font-weight-bold"
                  :loading="isTogglingStatus[item.id]"
                  @click="onToggleStatusClick(item)"
                >
                  <VIcon icon="tabler-eye" size="16" class="me-1" />
                  Habilitar
                  <VTooltip activator="parent" location="top">Habilitar oferta</VTooltip>
                </VBtn>
              </template>
            </div>
          </template>

          <template #no-data>
            <div class="text-center py-8 text-disabled text-sm">Use el buscador para filtrar productos</div>
          </template>
        </VDataTableServer>
      </div>

      <!-- Vista Móvil (Cards) -->
      <div v-else class="d-md-none pa-4 bg-var-theme-background">
        <div v-if="loading" class="d-flex justify-center py-8">
          <VProgressCircular indeterminate color="primary" />
        </div>
        <div v-else-if="props.products.length === 0" class="text-center py-8 text-disabled text-sm">
          No hay productos disponibles
        </div>
        <div v-else class="d-flex flex-column gap-3">
          <VCard
            v-for="item in props.products"
            :key="item.id"
            class="mobile-card border shadow-none"
            :class="{ 'opacity-60': item.is_active === false }"
          >
            <VCardText class="pa-4">
              <div class="mb-3">
                <div class="d-flex align-center justify-space-between gap-1 mb-1">
                  <span
                    class="text-sm font-weight-black text-uppercase leading-tight"
                    :class="item.is_active === false ? 'text-disabled text-decoration-line-through' : 'text-high-emphasis'"
                  >
                    {{ item.name }}
                  </span>
                  <VChip
                    v-if="item.is_active === false"
                    color="error"
                    size="x-small"
                    variant="tonal"
                    density="compact"
                    class="font-weight-bold"
                  >
                    Desactivado
                  </VChip>
                </div>
                <div class="d-flex align-center flex-wrap gap-x-2 text-super-xs font-weight-bold">
                  <span v-if="item.active_ingredient" class="text-disabled uppercase">
                    {{ item.active_ingredient.toUpperCase() }}
                  </span>
                  <span v-if="item.active_ingredient && item.laboratory_name" class="text-disabled">|</span>
                  <span v-if="item.laboratory_name" class="text-primary uppercase">
                    {{ item.laboratory_name.toUpperCase() }}
                  </span>
                  <span v-if="(item.laboratory_name || item.active_ingredient) && item.supplier_name" class="text-disabled">|</span>
                  <div class="d-flex align-center gap-1">
                    <VIcon icon="tabler-building-warehouse" size="10" class="text-disabled" />
                    <span class="text-disabled uppercase">{{ item.supplier_name }}</span>
                  </div>
                </div>
              </div>

              <div class="d-flex justify-space-between align-center mb-3">
                <div class="d-flex flex-column">
                  <span class="text-xs text-disabled uppercase font-weight-bold">COSTO 1</span>
                  <span
                    class="text-sm font-weight-bold"
                    :class="!props.enableDiscounts ? 'text-primary font-weight-black' : 'text-high-emphasis'"
                  >
                    ${{ formatUsd(item.unit_cost_usd) }}
                  </span>
                </div>

                <div class="d-flex flex-column align-center">
                  <span class="text-xs text-disabled uppercase font-weight-bold">COSTO 2</span>
                  <span
                    class="text-sm font-weight-bold"
                    :class="props.enableDiscounts ? 'text-primary font-weight-black' : 'text-high-emphasis'"
                  >
                    ${{ formatUsd(parseFloat(item.final_cost_usd) > 0 ? item.final_cost_usd : item.unit_cost_usd) }}
                  </span>
                </div>

                <div class="d-flex flex-column align-end">
                  <span class="text-xs text-disabled uppercase font-weight-bold">DÍAS CRÉDITO</span>
                  <VChip
                    v-if="item.credit_days !== null && item.credit_days !== undefined"
                    :color="Number(item.credit_days) > 0 ? 'info' : 'secondary'"
                    size="x-small"
                    variant="tonal"
                    density="compact"
                    class="font-weight-bold mt-1"
                  >
                    {{ Number(item.credit_days) > 0 ? `${item.credit_days} días` : 'Contado' }}
                  </VChip>
                  <span v-else class="text-disabled text-xs">—</span>
                </div>
              </div>

              <div v-if="getPriceDiff(item)" class="mb-3">
                <VChip
                  :color="getPriceDiff(item).color"
                  size="x-small"
                  variant="tonal"
                  class="font-weight-bold w-full justify-center"
                  :prepend-icon="getPriceDiff(item).icon"
                >
                  {{ getPriceDiff(item).label }}
                </VChip>
              </div>

              <VDivider class="mb-3" />

              <div v-if="item.is_active !== false" class="d-flex align-center ga-2">
                <VTextField
                  :model-value="getQty(item.id)"
                  @update:model-value="(val) => (rows[item.id] = Number(val))"
                  type="number"
                  variant="outlined"
                  density="compact"
                  hide-details
                  label="Cant."
                  class="flex-grow-1"
                />
                <VBtn
                  color="primary"
                  icon="tabler-shopping-cart-plus"
                  size="small"
                  :loading="isProcessing[item.id]"
                  @click="onActionClick(item)"
                />
              </div>

              <div v-else class="d-flex justify-end">
                <VBtn
                  color="success"
                  variant="tonal"
                  block
                  size="small"
                  prepend-icon="tabler-eye"
                  :loading="isTogglingStatus[item.id]"
                  @click="onToggleStatusClick(item)"
                >
                  Habilitar Oferta
                </VBtn>
              </div>
            </VCardText>
          </VCard>

          <VPagination
            v-model="props.page"
            :length="Math.ceil(totalProducts / itemsPerPage)"
            :total-visible="3"
            density="compact"
            @update:model-value="(val) => emit('update:options', { page: val, itemsPerPage: itemsPerPage })"
          />
        </div>
      </div>
    </VCard>

    <!-- Diálogo de previsualización de foto -->
    <v-dialog
      v-model="previewPhoto.show"
      max-width="460"
    >
      <v-card class="rounded-xl overflow-hidden">
        <v-card-title class="d-flex align-center justify-space-between text-subtitle-1 font-weight-bold px-4 py-3 border-b">
          <span class="text-truncate">{{ previewPhoto.name }}</span>
          <v-btn
            icon="tabler-x"
            variant="text"
            size="small"
            @click="previewPhoto.show = false"
          />
        </v-card-title>
        <v-card-text class="pa-4 d-flex justify-center align-center bg-white">
          <v-img
            :src="previewPhoto.url"
            :alt="previewPhoto.name"
            max-height="360"
            contain
          />
        </v-card-text>
      </v-card>
    </v-dialog>

    <!-- Modal Comparativa Lado a Lado (1 Producto -> N Droguerías) -->
    <v-dialog v-model="compareModal.show" max-width="980">
      <v-card class="rounded-xl overflow-hidden border shadow-lg">
        <div class="d-flex align-center justify-space-between px-5 py-4 border-b bg-surface">
          <div class="d-flex align-center gap-3 overflow-hidden">
            <VAvatar color="primary" variant="tonal" size="42" rounded="lg" class="flex-shrink-0">
              <VIcon icon="tabler-scale" size="22" />
            </VAvatar>
            <div class="d-flex flex-column overflow-hidden">
              <span class="text-subtitle-1 font-weight-black text-truncate text-high-emphasis">{{ compareModal.title }}</span>
              <span class="text-caption text-medium-emphasis">Condiciones comerciales ordenadas por mejor precio vigente</span>
            </div>
          </div>
          <v-btn icon="tabler-x" variant="tonal" color="secondary" size="small" class="rounded-lg" @click="compareModal.show = false" />
        </div>
        <v-card-text class="pa-5">
          <div v-if="compareModal.loading" class="d-flex justify-center py-8">
            <v-progress-circular indeterminate color="primary" />
          </div>
          <div v-else-if="compareModal.offers.length === 0" class="text-center py-8 text-medium-emphasis">
            No se encontraron otras ofertas vigentes para este producto.
          </div>
          <template v-else>
            <VRow dense class="mb-4">
              <VCol cols="12" sm="4">
                <VCard variant="tonal" color="success" class="rounded-lg pa-3">
                  <div class="text-super-xs font-weight-bold text-uppercase">Mejor Precio RNK-1</div>
                  <div class="text-h6 font-weight-black">
                    ${{ Number(compareModal.offers[0]?.effective_cost_usd || 0).toFixed(2) }}
                  </div>
                  <div class="text-caption text-truncate">{{ compareModal.offers[0]?.supplier_name }}</div>
                </VCard>
              </VCol>
              <VCol cols="6" sm="4">
                <VCard variant="tonal" color="primary" class="rounded-lg pa-3">
                  <div class="text-super-xs font-weight-bold text-uppercase">Droguerías Activas</div>
                  <div class="text-h6 font-weight-black">{{ compareModal.offers.length }}</div>
                  <div class="text-caption">Ofertas comparadas</div>
                </VCard>
              </VCol>
              <VCol cols="6" sm="4">
                <VCard variant="tonal" color="info" class="rounded-lg pa-3">
                  <div class="text-super-xs font-weight-bold text-uppercase">STOCK GLOBAL</div>
                  <div class="text-h6 font-weight-black">{{ compareModal.consolidatedStock }}</div>
                  <div class="text-caption">Unidades en red</div>
                </VCard>
              </VCol>
            </VRow>

            <v-table density="comfortable" hover class="rounded-lg border">
              <thead>
                <tr>
                  <th>Rnk</th>
                  <th>Droguería</th>
                  <th>Código</th>
                  <th>Lote / Vence</th>
                  <th class="text-center">Stock</th>
                  <th class="text-center">Crédito</th>
                  <th class="text-end">Base USD</th>
                  <th class="text-end">Neto USD</th>
                  <th class="text-end">Dif. vs #1</th>
                  <th class="text-end">Acción</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="offer in compareModal.offers"
                  :key="offer.id"
                  :class="offer.rank_index === 1 ? 'bg-light-success' : ''"
                >
                  <td>
                    <v-chip size="x-small" :color="offer.rank_index === 1 ? 'success' : (offer.is_outlier_price ? 'warning' : 'secondary')" variant="flat" class="font-weight-bold">
                      {{ offer.ranking }}
                    </v-chip>
                  </td>
                  <td class="font-weight-bold text-xs">{{ offer.supplier_name }}</td>
                  <td class="text-xs text-medium-emphasis">{{ offer.cod_supplier || '—' }}</td>
                  <td class="text-xs">
                    {{ offer.lot_number ? `${offer.lot_number} | ` : '' }}{{ offer.expiration || 'N/D' }}
                  </td>
                  <td class="text-center text-xs font-weight-bold">{{ offer.quantity }}</td>
                  <td class="text-center text-xs">{{ offer.credit_days }}d</td>
                  <td class="text-end text-xs text-medium-emphasis">${{ Number(offer.unit_cost_usd).toFixed(2) }}</td>
                  <td class="text-end text-sm font-weight-black text-primary">
                    ${{ Number(offer.effective_cost_usd).toFixed(2) }}
                  </td>
                  <td class="text-end text-xs">
                    <v-chip v-if="offer.rank_index === 1" size="x-small" color="success" variant="tonal" class="font-weight-bold">
                      RNK-1
                    </v-chip>
                    <v-chip v-else-if="offer.is_outlier_price" size="x-small" color="warning" variant="tonal">
                      Atípico
                    </v-chip>
                    <span v-else class="text-error font-weight-bold">
                      +{{ offer.delta_pct }}%
                    </span>
                  </td>
                  <td class="text-end">
                    <v-btn
                      size="x-small"
                      color="primary"
                      variant="flat"
                      prepend-icon="tabler-shopping-cart-plus"
                      class="rounded-lg font-weight-bold"
                      :loading="compareModal.addingId === offer.id"
                      @click="orderFromCompareOffer(offer)"
                    >
                      Pedir
                    </v-btn>
                  </td>
                </tr>
              </tbody>
            </v-table>
          </template>
        </v-card-text>
      </v-card>
    </v-dialog>

    <!-- Modal Cotizador Masivo Excel / Portapapeles -->
    <v-dialog v-model="bulkQuoteModal.show" max-width="940">
      <v-card class="rounded-xl overflow-hidden border shadow-lg">
        <div class="d-flex align-center justify-space-between px-5 py-4 border-b bg-surface">
          <div class="d-flex align-center gap-3">
            <VAvatar color="success" variant="tonal" size="42" rounded="lg">
              <VIcon icon="tabler-file-spreadsheet" size="22" />
            </VAvatar>
            <div class="d-flex flex-column">
              <span class="text-subtitle-1 font-weight-black text-high-emphasis">Cotizador Masivo Inteligente</span>
              <span class="text-caption text-medium-emphasis">Asigna automáticamente el mejor precio con split por stock</span>
            </div>
          </div>
          <v-btn icon="tabler-x" variant="tonal" color="secondary" size="small" class="rounded-lg" @click="bulkQuoteModal.show = false" />
        </div>
        <v-card-text class="pa-5">
          <v-tabs v-model="bulkQuoteModal.tab" color="success" density="compact" class="mb-4">
            <v-tab value="excel" prepend-icon="tabler-upload">Subir Excel / CSV</v-tab>
            <v-tab value="text" prepend-icon="tabler-clipboard-text">Pegar Portapapeles</v-tab>
          </v-tabs>
          <v-window v-model="bulkQuoteModal.tab">
            <v-window-item value="excel">
              <v-alert type="info" variant="tonal" density="compact" class="mb-4 text-xs rounded-lg">
                Sube un archivo <strong>.xlsx, .xls o .csv</strong> con columnas <strong>BARRA</strong> y <strong>CANTIDAD</strong> en la primera fila.
              </v-alert>
              <div class="d-flex align-center gap-3 mb-4">
                <v-file-input
                  v-model="bulkQuoteModal.file"
                  label="Seleccionar archivo Excel / CSV"
                  accept=".xlsx,.xls,.csv,.txt"
                  density="compact"
                  variant="outlined"
                  hide-details
                  prepend-icon="tabler-upload"
                />
                <v-btn
                  color="success"
                  variant="flat"
                  height="40"
                  class="rounded-lg font-weight-bold px-5"
                  :loading="bulkQuoteModal.loading"
                  @click="submitBulkQuote"
                >
                  Cotizar
                </v-btn>
              </div>
            </v-window-item>
            <v-window-item value="text">
              <v-alert type="info" variant="tonal" density="compact" class="mb-3 text-xs rounded-lg">
                Pega líneas desde WhatsApp o Excel con formato: <strong>CÓDIGO o NOMBRE [espacio/tab] CANTIDAD</strong> (ej: <code>759123456 5</code>).
              </v-alert>
              <v-textarea
                v-model="bulkQuoteModal.rawText"
                rows="4"
                variant="outlined"
                density="compact"
                placeholder="759123456 10&#10;ACETAMINOFEN 500MG 5"
                class="mb-2"
              />
              <v-btn
                color="success"
                variant="flat"
                size="small"
                class="rounded-lg font-weight-bold mb-4"
                :loading="bulkQuoteModal.loading"
                @click="submitBulkTextQuote"
              >
                Cotizar texto pegado
              </v-btn>
            </v-window-item>
          </v-window>

          <div v-if="bulkQuoteModal.summary" class="mb-3 d-flex flex-wrap gap-2">
            <v-chip color="primary" size="small" variant="tonal" class="font-weight-bold">
              Cotizados: {{ bulkQuoteModal.summary.quoted_lines }}
            </v-chip>
            <v-chip color="success" size="small" variant="tonal" class="font-weight-bold">
              Total estimado: ${{ Number(bulkQuoteModal.summary.total_usd).toFixed(2) }}
            </v-chip>
            <v-chip v-if="bulkQuoteModal.notFound.length" color="warning" size="small" variant="tonal" class="font-weight-bold">
              Sin stock / No hallados: {{ bulkQuoteModal.notFound.length }}
            </v-chip>
          </div>

          <v-table v-if="bulkQuoteModal.items.length" density="compact" hover class="rounded-lg border">
            <thead>
              <tr>
                <th>Barra</th>
                <th>Producto</th>
                <th>Droguería Óptima</th>
                <th class="text-center">Pedir</th>
                <th class="text-center">Stock</th>
                <th class="text-end">Costo USD</th>
                <th class="text-end">Subtotal USD</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(q, idx) in bulkQuoteModal.items" :key="idx">
                <td class="text-xs">{{ q.barcode }}</td>
                <td class="text-xs font-weight-bold">{{ q.name }}</td>
                <td class="text-xs text-primary font-weight-bold">{{ q.supplier_name }}</td>
                <td class="text-center text-xs">{{ q.requested_qty }}</td>
                <td class="text-center text-xs">{{ q.available_stock }}</td>
                <td class="text-end text-xs">${{ Number(q.unit_cost_usd).toFixed(2) }}</td>
                <td class="text-end text-xs font-weight-bold">${{ Number(q.subtotal_usd).toFixed(2) }}</td>
              </tr>
            </tbody>
          </v-table>
        </v-card-text>
        <v-card-actions class="pa-4 pt-0 justify-end gap-2">
          <v-btn variant="outlined" color="secondary" class="rounded-lg" @click="bulkQuoteModal.show = false">Cerrar</v-btn>
          <v-btn
            v-if="bulkQuoteModal.items.length"
            color="primary"
            variant="flat"
            class="rounded-lg font-weight-bold"
            :loading="bulkQuoteModal.addingAll"
            @click="addAllBulkQuoted"
          >
            Agregar todo al pedido ({{ bulkQuoteModal.items.length }})
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Modal Tendencia 8 Semanas -->
    <v-dialog v-model="trendModal.show" max-width="780">
      <v-card class="rounded-xl overflow-hidden border shadow-lg">
        <div class="d-flex align-center justify-space-between px-5 py-4 border-b bg-surface">
          <div class="d-flex align-center gap-3 overflow-hidden">
            <VAvatar color="info" variant="tonal" size="42" rounded="lg" class="flex-shrink-0">
              <VIcon icon="tabler-chart-line" size="22" />
            </VAvatar>
            <div class="d-flex flex-column overflow-hidden">
              <span class="text-subtitle-1 font-weight-black text-truncate text-high-emphasis">{{ trendModal.title }}</span>
              <span class="text-caption text-medium-emphasis">Evolución semanal de precio USD y stock en red (8 semanas)</span>
            </div>
          </div>
          <v-btn icon="tabler-x" variant="tonal" color="secondary" size="small" class="rounded-lg" @click="trendModal.show = false" />
        </div>
        <v-card-text class="pa-5">
          <div v-if="trendModal.loading" class="d-flex justify-center py-6">
            <v-progress-circular indeterminate color="primary" />
          </div>
          <template v-else>
            <div v-if="trendModal.signals.length" class="d-flex flex-wrap gap-2 mb-4">
              <v-chip
                v-for="sig in trendModal.signals"
                :key="sig"
                size="small"
                :color="sig === 'P. Alza' || sig === 'Escasez' ? 'warning' : 'success'"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ sig }}
              </v-chip>
            </div>
            <div v-if="!trendModal.snapshots.length" class="text-center py-8 text-medium-emphasis text-sm">
              Aún no hay snapshots semanales registrados para este código. Se generan automáticamente al sincronizar proveedores.
            </div>
            <v-table v-else density="comfortable" hover class="rounded-lg border">
              <thead>
                <tr>
                  <th>Semana</th>
                  <th class="text-end">Mín. USD</th>
                  <th class="text-end">Prom. USD</th>
                  <th class="text-center">STOCK GLOBAL</th>
                  <th class="text-center">Droguerías</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="s in trendModal.snapshots" :key="s.week_key">
                  <td class="text-xs font-weight-bold">{{ s.week_key }}</td>
                  <td class="text-end text-xs text-success font-weight-black">${{ Number(s.min_usd).toFixed(2) }}</td>
                  <td class="text-end text-xs">${{ Number(s.avg_usd).toFixed(2) }}</td>
                  <td class="text-center text-xs font-weight-bold">{{ s.total_supplier_stock }}</td>
                  <td class="text-center text-xs">{{ s.suppliers_count }}</td>
                </tr>
              </tbody>
            </v-table>
          </template>
        </v-card-text>
      </v-card>
    </v-dialog>

    <!-- Modal Auditoría RNK-1 y Ranking de Proveedores -->
    <v-dialog v-model="auditModal.show" max-width="960">
      <v-card class="rounded-xl overflow-hidden border shadow-lg">
        <div class="d-flex align-center justify-space-between px-5 py-4 border-b bg-surface">
          <div class="d-flex align-center gap-3">
            <VAvatar color="warning" variant="tonal" size="42" rounded="lg">
              <VIcon icon="tabler-trophy" size="22" />
            </VAvatar>
            <div class="d-flex flex-column">
              <span class="text-subtitle-1 font-weight-black text-high-emphasis">Gobernanza RNK-1 y Auditoría de Compras</span>
              <span class="text-caption text-medium-emphasis">Competitividad real por droguería y control de desvíos</span>
            </div>
          </div>
          <v-btn icon="tabler-x" variant="tonal" color="secondary" size="small" class="rounded-lg" @click="auditModal.show = false" />
        </div>
        <v-card-text class="pa-5">
          <div v-if="auditModal.loading" class="d-flex justify-center py-8">
            <v-progress-circular indeterminate color="warning" />
          </div>
          <template v-else>
            <VRow dense class="mb-4">
              <VCol cols="12" sm="6">
                <VCard variant="tonal" color="primary" class="rounded-lg pa-3">
                  <div class="text-super-xs font-weight-bold text-uppercase">SKUs Evaluados en Red</div>
                  <div class="text-h5 font-weight-black">{{ auditModal.ranking.total_skus }}</div>
                </VCard>
              </VCol>
              <VCol cols="12" sm="6">
                <VCard variant="tonal" :color="auditModal.deviations.total_overcost_usd > 0 ? 'error' : 'success'" class="rounded-lg pa-3">
                  <div class="text-super-xs font-weight-bold text-uppercase">Sobrecosto por Desvíos (30d)</div>
                  <div class="text-h5 font-weight-black">${{ Number(auditModal.deviations.total_overcost_usd).toFixed(2) }}</div>
                </VCard>
              </VCol>
            </VRow>

            <v-tabs v-model="auditModal.tab" color="warning" density="compact" class="mb-4">
              <v-tab value="ranking" prepend-icon="tabler-podium">Ranking RNK-1</v-tab>
              <v-tab value="deviations" prepend-icon="tabler-alert-triangle">Desvíos 30d ({{ auditModal.deviations.count }})</v-tab>
            </v-tabs>
            <v-window v-model="auditModal.tab">
              <v-window-item value="ranking">
                <v-table density="comfortable" hover class="rounded-lg border">
                  <thead>
                    <tr>
                      <th style="width: 50px;">#</th>
                      <th>Droguería</th>
                      <th class="text-center">Veces RNK-1</th>
                      <th style="width: 240px;">% Participación</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(r, idx) in auditModal.ranking.ranking" :key="r.supplier_id">
                      <td class="text-xs font-weight-black">{{ idx + 1 }}</td>
                      <td class="text-xs font-weight-bold">{{ r.supplier_name }}</td>
                      <td class="text-center text-xs font-weight-bold">{{ r.rnk1_count }}</td>
                      <td>
                        <div class="d-flex align-center gap-2">
                          <VProgressLinear
                            :model-value="Number(r.share_pct)"
                            color="primary"
                            height="8"
                            rounded
                            class="flex-grow-1"
                          />
                          <span class="text-xs font-weight-black" style="min-width: 42px;">{{ r.share_pct }}%</span>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                </v-table>
              </v-window-item>
              <v-window-item value="deviations">
                <div v-if="!auditModal.deviations.items.length" class="text-center py-8 text-medium-emphasis text-sm">
                  Sin desvíos registrados en los últimos 30 días.
                </div>
                <v-table v-else density="comfortable" hover class="rounded-lg border">
                  <thead>
                    <tr>
                      <th>Fecha</th>
                      <th>Producto</th>
                      <th class="text-center">Cant.</th>
                      <th>Elegida</th>
                      <th>Óptima RNK-1</th>
                      <th class="text-end">Sobrecosto</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="d in auditModal.deviations.items" :key="d.detail_id">
                      <td class="text-xs">{{ d.order_date }}</td>
                      <td class="text-xs font-weight-bold">{{ d.product_name }}</td>
                      <td class="text-center text-xs">{{ d.quantity }}</td>
                      <td class="text-xs text-error">{{ d.chosen_supplier }} (${{ d.chosen_cost_usd }})</td>
                      <td class="text-xs text-success">{{ d.best_supplier }} (${{ d.best_cost_usd }})</td>
                      <td class="text-end text-xs font-weight-black text-error">+${{ d.overcost_usd }} ({{ d.overcost_pct }}%)</td>
                    </tr>
                  </tbody>
                </v-table>
              </v-window-item>
            </v-window>
          </template>
        </v-card-text>
      </v-card>
    </v-dialog>
  </div>
</template>

<style scoped>
.premium-table :deep(th) {
  background-color: #fff !important;
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
  font-size: 0.75rem !important;
  font-weight: 700 !important;
  text-transform: uppercase !important;
  letter-spacing: 0.5px !important;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.08) !important;
}

.text-super-xs {
  font-size: 0.65rem !important;
  line-height: 1;
}

.text-xs { font-size: 0.75rem !important; }

.compact-qty-input {
  width: 84px;
  min-width: 80px;
  max-width: 88px;
}

.compact-qty-input :deep(.v-field) {
  height: 32px;
  min-height: 32px;
}

.compact-qty-input :deep(.v-field__input) {
  min-height: 32px;
  padding-block: 0;
  padding-inline: 6px;
  text-align: center;
  font-size: 0.85rem;
}

.pedir-row-chip {
  height: 32px !important;
  min-height: 32px !important;
}

/* Ocultar flechas de incremento / decremento (spinners) */
.compact-qty-input :deep(input[type="number"]::-webkit-outer-spin-button),
.compact-qty-input :deep(input[type="number"]::-webkit-inner-spin-button) {
  -webkit-appearance: none;
  margin: 0;
}

.compact-qty-input :deep(input[type="number"]) {
  -moz-appearance: textfield;
  appearance: textfield;
}

.bg-var-theme-background {
  background-color: rgba(var(--v-border-color), 0.05);
}

.mobile-card {
  transition: all 0.2s ease;
}

.ga-2 { gap: 8px !important; }
</style>
