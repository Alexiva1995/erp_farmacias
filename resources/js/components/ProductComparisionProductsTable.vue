<script setup>
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { roundIaAnalysis } from "@/utils/iaAnalysisRounding";
import { computed, onMounted, reactive, ref, watch } from "vue";
import VueApexCharts from "vue3-apexcharts";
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

// Comparativa lado a lado (1 producto -> N droguerías) + Equivalentes genéricos
const compareModal = reactive({
  show: false,
  tab: "offers",
  loading: false,
  title: "",
  consolidatedStock: 0,
  offers: [],
  equivalents: [],
  addingId: null,
});

const openCompareModal = async (item) => {
  const active = getActiveOffer(item);
  compareModal.show = true;
  compareModal.tab = "offers";
  compareModal.loading = true;
  compareModal.title = active.name || "Comparativa de Droguerías";
  compareModal.offers = [];
  compareModal.equivalents = [];
  compareModal.consolidatedStock = 0;

  try {
    const [offersRes, eqRes] = await Promise.all([
      axios.get("/suppliers/compare-product", {
        params: {
          product_supplier_id: active.id,
          product_id: item.product_id || undefined,
          barcode: item.barcode_match || undefined,
          enable_discounts: props.enableDiscounts ? 1 : 0,
        },
      }),
      axios.get("/suppliers/generic-equivalents", {
        params: {
          product_id: item.product_id || undefined,
          barcode: item.barcode || item.barcode_match || undefined,
          active_ingredient: item.active_ingredient || undefined,
          group_id: item.group_id || undefined,
        },
      }).catch(() => ({ data: { data: { equivalents: [] } } })),
    ]);
    const res = offersRes.data.data || {};
    compareModal.offers = res.offers || [];
    compareModal.consolidatedStock = res.consolidated_stock || 0;
    compareModal.equivalents = eqRes.data?.data?.equivalents || [];
  } catch {
    toast.error("No se pudo cargar la comparativa de droguerías.");
  } finally {
    compareModal.loading = false;
  }
};

// Resumen vivo de órdenes pendientes y progreso hacia pedidos mínimos
const pendingSummary = reactive({
  loading: false,
  orders_count: 0,
  total_items: 0,
  total_usd: 0,
  orders: [],
});

const fetchPendingOrdersSummary = async () => {
  pendingSummary.loading = true;
  try {
    const { data } = await axios.get("/suppliers/pending-orders-summary");
    const res = data.data || {};
    pendingSummary.orders_count = res.orders_count || 0;
    pendingSummary.total_items = res.total_items || 0;
    pendingSummary.total_usd = res.total_usd || 0;
    pendingSummary.orders = res.orders || [];
  } catch {
    // Silenciar si falla en carga inicial
  } finally {
    pendingSummary.loading = false;
  }
};

// Feedback persistente de unidades pedidas en esta sesión sin recargar tabla
const orderedSessionMap = reactive({});

onMounted(() => {
  fetchPendingOrdersSummary();
});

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

// Tendencia 8 semanas + Configuración ApexCharts dual (Precio USD vs STOCK GLOBAL)
const trendModal = reactive({
  show: false,
  loading: false,
  title: "",
  signals: [],
  snapshots: [],
});

const trendChartSeries = computed(() => [
  {
    name: "Mínimo USD",
    type: "line",
    data: (trendModal.snapshots || []).map(s => Number(s.min_usd || 0)),
  },
  {
    name: "Promedio USD",
    type: "line",
    data: (trendModal.snapshots || []).map(s => Number(s.avg_usd || 0)),
  },
  {
    name: "STOCK GLOBAL",
    type: "column",
    data: (trendModal.snapshots || []).map(s => Number(s.total_supplier_stock || 0)),
  },
]);

const trendChartOptions = computed(() => ({
  chart: { toolbar: { show: false }, zoom: { enabled: false } },
  stroke: { width: [3, 2, 0], curve: "smooth", dashArray: [0, 4, 0] },
  colors: ["#28C76F", "#00CFE8", "rgba(115, 103, 240, 0.25)"],
  xaxis: { categories: (trendModal.snapshots || []).map(s => s.week_key) },
  yaxis: [
    {
      title: { text: "Precio USD" },
      labels: { formatter: (val) => `$${Number(val).toFixed(2)}` },
    },
    {
      opposite: true,
      title: { text: "STOCK GLOBAL" },
      labels: { formatter: (val) => `${Math.round(val)}` },
    },
  ],
  legend: { position: "top" },
  tooltip: { shared: true, intersect: false },
}));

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
    fetchPendingOrdersSummary();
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
  isDemoTenant: { type: Boolean, default: false },
  isSyncingDemo: { type: Boolean, default: false },
  groupByProduct: { type: Boolean, default: true },
  onlySavings: { type: Boolean, default: false },
  onlyWithCredit: { type: Boolean, default: false },
  stockStatusFilter: { type: [Boolean, null], default: null },
});

const emit = defineEmits([
  "update:options",
  "send-product",
  "toggle-status",
  "update:searchQuery",
  "update:isStrictSearch",
  "update:groupByProduct",
  "update:onlySavings",
  "update:onlyWithCredit",
  "update:stockStatusFilter",
  "update:selectedLaboratory",
  "update:selectedGroup",
  "update:selectedOrigin",
  "update:selectedSupplier",
  "update:enableDiscounts",
  "update:enableUsdAmountCol",
  "update:enableDiscountCol",
  "update:sortBy",
  "sync-apis",
  "sync-demo",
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
        name: found.name || item.name,
        laboratory_name: found.laboratory_name || item.laboratory_name,
        active_ingredient: found.active_ingredient || item.active_ingredient,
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
          orderedSessionMap[item.id] = (orderedSessionMap[item.id] || 0) + qty;
          fetchPendingOrdersSummary();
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
    orderedSessionMap[item.id] = (orderedSessionMap[item.id] || 0) + qty;
    fetchPendingOrdersSummary();
  });
};

const getDisplayedActivePrice = (item) => {
  const active = getActiveOffer(item);
  return props.enableDiscounts
    ? (parseFloat(active.final_cost_usd) > 0 ? active.final_cost_usd : active.unit_cost_usd)
    : active.unit_cost_usd;
};

const headers = computed(() => [
  { title: "PRODUCTO", key: "name", sortable: true, width: "34%" },
  { title: "PEDIR", key: "actions", sortable: false, width: "34%" },
  { title: "VS MI COSTO", key: "our_cost", sortable: false, width: "17%", align: 'end' },
  { title: "CONDICIONES", key: "credit_days", sortable: true, width: "15%", align: 'center' },
]);
</script>

<template>
  <div class="comparator-products-container">
    <!-- Header de Sección y Búsqueda (Estandarizado) -->
    <VCard class="mb-4 rounded-lg border shadow-sm overflow-hidden bg-surface">
      <VCardText class="pa-3">
        <div class="d-flex align-center flex-wrap flex-lg-nowrap gap-2">
          <!-- Buscador Principal con botón integrado de Búsqueda Estricta -->
          <div class="flex-grow-1" style="min-width: 220px;">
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
          </div>

          <!-- Acciones en Una Sola Fila -->
          <div class="d-flex align-center flex-nowrap gap-1 flex-shrink-0">
            <VBtnToggle
              :model-value="props.enableDiscounts ? 'discount' : 'base'"
              @update:model-value="(val) => val && emit('update:enableDiscounts', val === 'discount')"
              mandatory
              density="compact"
              color="primary"
              variant="outlined"
              class="rounded-lg me-1"
              style="height: 36px;"
            >
              <VBtn value="base" size="small" class="text-xs font-weight-bold px-3">Full</VBtn>
              <VBtn value="discount" size="small" class="text-xs font-weight-bold px-3">Desc.</VBtn>
            </VBtnToggle>

            <div class="d-flex align-center px-3 rounded-lg border bg-var-theme-background me-1" style="height: 36px;">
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
              icon
              variant="tonal"
              color="success"
              size="38"
              class="rounded-circle shadow-sm"
              @click="bulkQuoteModal.show = true"
            >
              <VIcon icon="tabler-file-spreadsheet" size="20" />
              <VTooltip activator="parent" location="top">Cotizar desde Excel o Portapapeles</VTooltip>
            </VBtn>

            <VBtn
              icon
              variant="tonal"
              color="warning"
              size="38"
              class="rounded-circle shadow-sm"
              @click="openAuditModal"
            >
              <VIcon icon="tabler-trophy" size="20" />
              <VTooltip activator="parent" location="top">Ranking RNK-1 y Auditoría de Desvíos</VTooltip>
            </VBtn>

            <VBtn
              icon
              variant="tonal"
              color="info"
              size="38"
              class="rounded-circle shadow-sm"
              :loading="auditModal.optimizing"
              @click="optimizeMinimums"
            >
              <VIcon icon="tabler-wand" size="20" />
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

            <!-- Sincronizar listas más recientes desde BD (Solo Demo) -->
            <VBtn
              v-if="props.isDemoTenant"
              icon
              variant="tonal"
              color="primary"
              size="38"
              class="rounded-circle shadow-sm"
              :disabled="props.isSyncingDemo"
              :loading="props.isSyncingDemo"
              @click="emit('sync-demo')"
            >
              <VIcon
                icon="tabler-database-import"
                size="20"
              />
              <VTooltip activator="parent" location="top">
                {{ props.isSyncingDemo ? 'Sincronizando desde BD...' : 'Sincronizar catálogo Demo (BD)' }}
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
        </div>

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

              <!-- Filtros Rápidos Integrados -->
              <VCol cols="12" class="mt-3 pt-2 border-t">
                <div class="d-flex flex-wrap align-center gap-2">
                  <span class="text-super-xs font-weight-bold text-medium-emphasis text-uppercase me-1">Filtros rápidos:</span>
                  <VBtn
                    size="small"
                    :color="props.onlySavings ? 'success' : 'default'"
                    :variant="props.onlySavings ? 'flat' : 'outlined'"
                    prepend-icon="tabler-discount-2"
                    class="rounded-lg text-xs font-weight-bold"
                    @click="emit('update:onlySavings', !props.onlySavings)"
                  >
                    Solo ahorros
                  </VBtn>
                  <VBtn
                    size="small"
                    :color="props.stockStatusFilter === false ? 'error' : 'default'"
                    :variant="props.stockStatusFilter === false ? 'flat' : 'outlined'"
                    prepend-icon="tabler-package-off"
                    class="rounded-lg text-xs font-weight-bold"
                    @click="emit('update:stockStatusFilter', props.stockStatusFilter === false ? null : false)"
                  >
                    En quiebre (Inv = 0)
                  </VBtn>
                  <VBtn
                    size="small"
                    :color="props.onlyWithCredit ? 'info' : 'default'"
                    :variant="props.onlyWithCredit ? 'flat' : 'outlined'"
                    prepend-icon="tabler-calendar-dollar"
                    class="rounded-lg text-xs font-weight-bold"
                    @click="emit('update:onlyWithCredit', !props.onlyWithCredit)"
                  >
                    Con crédito
                  </VBtn>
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

    <!-- Barra Compacta de Pedidos Pendientes y Mínimos -->
    <VCard
      v-if="pendingSummary.orders_count > 0"
      class="mb-4 rounded-xl border shadow-sm bg-surface"
    >
      <VCardText class="px-4 py-3">
        <div class="d-flex align-center justify-space-between flex-wrap gap-3">
          <!-- Resumen Izquierdo -->
          <div class="d-flex align-center gap-3">
            <VAvatar color="primary" variant="tonal" size="36" rounded="lg">
              <VIcon icon="tabler-shopping-cart" size="18" />
            </VAvatar>
            <div class="d-flex flex-column leading-tight">
              <span class="text-xs font-weight-black text-uppercase text-high-emphasis">
                Pedidos Pendientes ({{ pendingSummary.orders_count }})
              </span>
              <span class="text-caption text-medium-emphasis">
                {{ pendingSummary.total_items }} ítem(s) · <strong class="text-primary">${{ Number(pendingSummary.total_usd).toFixed(2) }}</strong>
              </span>
            </div>
          </div>

          <!-- Píldoras por Droguería -->
          <div class="d-flex align-center flex-wrap gap-2 flex-grow-1 justify-start justify-md-center">
            <div
              v-for="po in pendingSummary.orders"
              :key="po.order_id"
              class="px-3 py-2 rounded-lg border bg-surface d-flex flex-column"
              style="min-width: 185px;"
            >
              <div class="d-flex align-center justify-space-between gap-2 text-xs">
                <div class="d-flex align-center gap-1 overflow-hidden">
                  <VIcon
                    :icon="po.meets_minimum ? 'tabler-circle-check-filled' : 'tabler-alert-circle-filled'"
                    :color="po.meets_minimum ? 'success' : 'warning'"
                    size="14"
                  />
                  <span class="font-weight-bold text-truncate text-high-emphasis">{{ po.supplier_name }}</span>
                </div>
                <span class="font-weight-black" :class="po.meets_minimum ? 'text-success' : 'text-warning'">
                  ${{ Number(po.total_amount).toFixed(2) }}
                  <span v-if="po.min_order_amount > 0" class="text-super-xs text-medium-emphasis font-weight-medium">
                    / ${{ Number(po.min_order_amount).toFixed(0) }}
                  </span>
                </span>
              </div>
              <VProgressLinear
                v-if="po.min_order_amount > 0"
                :model-value="po.progress_pct"
                :color="po.meets_minimum ? 'success' : 'warning'"
                height="4"
                rounded
                class="mt-1"
              />
            </div>
          </div>

          <!-- Acciones Derecha -->
          <div class="d-flex align-center gap-2">
            <VBtn
              size="small"
              variant="tonal"
              color="info"
              prepend-icon="tabler-wand"
              class="rounded-lg text-xs font-weight-bold"
              :loading="auditModal.optimizing"
              @click="optimizeMinimums"
            >
              Optimizar Mínimos
            </VBtn>
            <VBtn
              size="small"
              variant="flat"
              color="primary"
              to="/suppliers/purchase-orders/list"
              prepend-icon="tabler-arrow-right"
              class="rounded-lg text-xs font-weight-bold"
            >
              Ir a Órdenes
            </VBtn>
          </div>
        </div>
      </VCardText>
    </VCard>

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
                    :title="getActiveOffer(item).name"
                  >
                    {{ (getActiveOffer(item).name || '').toUpperCase() }}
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
                  <span v-if="getActiveOffer(item).active_ingredient" class="text-disabled uppercase">
                    {{ getActiveOffer(item).active_ingredient.toUpperCase() }}
                  </span>
                  <span v-if="getActiveOffer(item).active_ingredient && getActiveOffer(item).laboratory_name" class="text-disabled">|</span>
                  <span v-if="getActiveOffer(item).laboratory_name" class="text-primary uppercase">
                    {{ getActiveOffer(item).laboratory_name.toUpperCase() }}
                  </span>
                </div>

                <!-- Fila de Badges de Mercado (sin duplicar información visible) -->
                <div class="d-flex align-center flex-wrap gap-1 mt-1">
                  <VChip v-if="item.is_psychotropic" size="x-small" color="error" variant="flat">PSICOTRÓPICO</VChip>
                  <VChip v-if="item.has_expiring_lots" size="x-small" color="warning" variant="flat" prepend-icon="tabler-alert-triangle">
                    Lote propio por vencer
                    <VTooltip activator="parent" location="top">Tienes lotes propios que vencen en menos de 120 días</VTooltip>
                  </VChip>
                  <VChip v-if="orderedSessionMap[item.id]" size="x-small" color="success" variant="flat" prepend-icon="tabler-check">
                    Pedido +{{ orderedSessionMap[item.id] }}
                  </VChip>
                  <VChip v-if="(item.consolidated_stock || 0) > 0" size="x-small" color="success" variant="tonal" class="font-weight-bold">
                    STOCK GLOBAL: {{ item.consolidated_stock }}
                    <VTooltip activator="parent" location="top">Stock consolidado sumando todas las droguerías conectadas</VTooltip>
                  </VChip>
                  <VChip
                    v-if="props.enableDiscounts && Number(getActiveOffer(item).discount_percentage || 0) > 0"
                    size="x-small"
                    color="primary"
                    variant="tonal"
                    class="font-weight-black"
                  >
                    DA -{{ Number(getActiveOffer(item).discount_percentage).toFixed(0) }}%
                    <VTooltip activator="parent" location="top">
                      Descuento aplicado sobre precio base (${{ formatUsd(getActiveOffer(item).unit_cost_usd) }})
                    </VTooltip>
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
            <div class="d-flex flex-column align-end ga-1 py-2">
              <strong
                v-if="parseFloat(selectedProduct?.current_unit_cost ?? selectedProduct?.unit_cost ?? item.our_cost_usd ?? 0) > 0"
                class="text-sm font-weight-bold text-high-emphasis"
              >
                ${{ formatUsd(selectedProduct?.current_unit_cost ?? selectedProduct?.unit_cost ?? item.our_cost_usd) }}
              </strong>
              <span v-else class="text-disabled text-xs">—</span>

              <VChip
                v-if="getActiveOffer(item).is_outlier_price"
                color="warning"
                size="x-small"
                variant="tonal"
                density="compact"
                class="font-weight-bold text-super-xs"
              >
                Precio atípico
              </VChip>
              <VChip
                v-else-if="getPriceDiff(getActiveOffer(item))"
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
          </template>

          <template #item.credit_days="{ item }">
            <div class="d-flex flex-column align-center ga-1 py-2">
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

              <span v-if="getActiveOffer(item).expiration" class="text-super-xs text-medium-emphasis font-weight-medium">
                Vence: {{ getActiveOffer(item).expiration }}
              </span>
              <span v-else class="text-super-xs text-disabled">Vence: N/D</span>
            </div>
          </template>

          <template #item.actions="{ item }">
            <div class="py-2" style="min-width: 340px; max-width: 390px;">
              <!-- Acciones cuando está Activo: Bloque PEDIR compacto -->
              <template v-if="item.is_active !== false">
                <!-- Fila 1: Tránsito + Inventario + Ojo + Tendencia (Izquierda) | Cantidad + Carrito (Derecha) -->
                <div class="d-flex align-center gap-1 mb-1">
                  <VChip
                    size="small"
                    :color="((item.in_transit || 0) + (orderedSessionMap[item.id] || 0)) > 0 ? 'warning' : 'secondary'"
                    variant="tonal"
                    class="px-2 font-weight-bold rounded-lg pedir-row-chip"
                  >
                    <VIcon icon="tabler-truck" size="14" class="me-1" />
                    {{ (item.in_transit ?? 0) + (orderedSessionMap[item.id] || 0) }}
                    <VTooltip activator="parent" location="top">Unidades en tránsito (por llegar)</VTooltip>
                  </VChip>
                  <VChip
                    size="small"
                    :color="(item.own_stock ?? 0) === 0 ? 'error' : ((item.own_stock ?? 0) <= 3 ? 'warning' : 'secondary')"
                    variant="tonal"
                    class="px-2 font-weight-bold rounded-lg pedir-row-chip"
                  >
                    <VIcon icon="tabler-box" size="14" class="me-1" />
                    {{ item.own_stock ?? 0 }}
                    <VTooltip activator="parent" location="top">
                      Inventario actual: {{ item.own_stock ?? 0 }} ud.
                      <template v-if="item.coverage_days !== null && item.coverage_days !== undefined">
                        · Cobertura estimada: ~{{ item.coverage_days }} días (Prom. {{ item.sales_average }}/mes)
                      </template>
                    </VTooltip>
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
            <VCardText class="pa-3">
              <div class="d-flex align-start gap-3 mb-2">
                <VAvatar size="56" rounded="lg" color="white" class="border flex-shrink-0">
                  <VImg v-if="item.photo_url" :src="item.photo_url" :alt="item.name" contain />
                  <VIcon v-else icon="tabler-photo-off" size="22" color="grey" />
                </VAvatar>
                <div class="d-flex flex-column flex-grow-1 overflow-hidden">
                  <span
                    class="text-xs font-weight-black text-uppercase leading-tight"
                    :class="item.is_active === false ? 'text-disabled text-decoration-line-through' : 'text-high-emphasis'"
                  >
                    {{ getActiveOffer(item).name }}
                  </span>
                  <span class="text-super-xs text-primary font-weight-bold text-truncate mt-1">
                    {{ getActiveOffer(item).laboratory_name || 'N/A' }}
                  </span>
                  <div class="d-flex flex-wrap gap-1 mt-1">
                    <VChip v-if="(item.consolidated_stock || 0) > 0" size="x-small" color="success" variant="tonal" class="font-weight-bold">
                      STOCK GLOBAL: {{ item.consolidated_stock }}
                    </VChip>
                    <VChip v-if="item.has_expiring_lots" size="x-small" color="warning" variant="flat">Vence pronto</VChip>
                    <VChip v-if="orderedSessionMap[item.id]" size="x-small" color="success" variant="flat">Pedido +{{ orderedSessionMap[item.id] }}</VChip>
                  </div>
                </div>
              </div>

              <!-- Selector inline móvil -->
              <div class="mb-2">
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
                  class="text-xs"
                />
                <div v-else class="text-xs font-weight-bold text-medium-emphasis">
                  {{ getActiveOffer(item).supplier_name }} ({{ getActiveOffer(item).supplier_stock ?? 0 }} ud.)
                </div>
              </div>

              <!-- Resumen Precio / VS Mi Costo / Condiciones -->
              <div class="d-flex align-center justify-space-between px-2 py-1 rounded-lg border bg-var-theme-background mb-2">
                <div class="d-flex flex-column">
                  <span class="text-super-xs text-medium-emphasis font-weight-bold">PRECIO ACTIVO</span>
                  <span class="text-body-1 font-weight-black text-primary">${{ formatUsd(getDisplayedActivePrice(item)) }}</span>
                </div>
                <div class="d-flex flex-column align-center">
                  <span class="text-super-xs text-medium-emphasis font-weight-bold">MI COSTO</span>
                  <span class="text-xs font-weight-bold">
                    {{ parseFloat(item.our_cost_usd || 0) > 0 ? `$${formatUsd(item.our_cost_usd)}` : '—' }}
                  </span>
                </div>
                <div class="d-flex flex-column align-end">
                  <VChip size="x-small" :color="Number(getActiveOffer(item).credit_days) > 0 ? 'info' : 'secondary'" variant="tonal" class="font-weight-bold">
                    {{ Number(getActiveOffer(item).credit_days) > 0 ? `${getActiveOffer(item).credit_days}d` : 'Contado' }}
                  </VChip>
                  <span class="text-super-xs text-medium-emphasis">{{ getActiveOffer(item).expiration || 'N/D' }}</span>
                </div>
              </div>

              <div v-if="getPriceDiff(getActiveOffer(item))" class="mb-2">
                <VChip
                  :color="getPriceDiff(getActiveOffer(item)).color"
                  size="x-small"
                  variant="tonal"
                  class="font-weight-bold w-100 justify-center"
                  :prepend-icon="getPriceDiff(getActiveOffer(item)).icon"
                >
                  {{ getPriceDiff(getActiveOffer(item)).label }}
                </VChip>
              </div>

              <div v-if="item.is_active !== false" class="d-flex align-center gap-1">
                <VChip size="x-small" :color="(item.own_stock ?? 0) === 0 ? 'error' : 'info'" variant="tonal" class="font-weight-bold">
                  Inv: {{ item.own_stock ?? 0 }}
                </VChip>
                <VBtn icon="tabler-eye" color="success" variant="flat" size="x-small" class="rounded-lg" @click.stop="openCompareModal(item)" />
                <VBtn icon="tabler-chart-line" color="secondary" variant="tonal" size="x-small" class="rounded-lg" @click.stop="openTrendModal(item)" />
                <VSpacer />
                <VTextField
                  :model-value="getQty(item.id)"
                  @update:model-value="(val) => (rows[item.id] = Number(val))"
                  type="number"
                  variant="outlined"
                  density="compact"
                  hide-details
                  class="compact-qty-input"
                />
                <VBtn
                  color="success"
                  variant="outlined"
                  width="54"
                  height="32"
                  class="rounded-lg px-0"
                  :loading="isProcessing[item.id]"
                  @click="onActionClick(item)"
                >
                  <VIcon icon="tabler-shopping-cart-plus" size="18" />
                </VBtn>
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

            <v-tabs v-model="compareModal.tab" color="primary" density="compact" class="mb-3">
              <v-tab value="offers" prepend-icon="tabler-scale">
                Mismo SKU ({{ compareModal.offers.length }})
              </v-tab>
              <v-tab value="equivalents" prepend-icon="tabler-replace">
                Equivalentes Genéricos ({{ compareModal.equivalents.length }})
              </v-tab>
            </v-tabs>

            <v-window v-model="compareModal.tab">
              <v-window-item value="offers">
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
              </v-window-item>
              <v-window-item value="equivalents">
                <div v-if="!compareModal.equivalents.length" class="text-center py-6 text-medium-emphasis text-sm">
                  No se encontraron equivalentes genéricos con stock en droguerías para este principio activo.
                </div>
                <v-table v-else density="comfortable" hover class="rounded-lg border">
                  <thead>
                    <tr>
                      <th>Producto Equivalente</th>
                      <th>Laboratorio</th>
                      <th>Droguería</th>
                      <th class="text-center">Stock</th>
                      <th class="text-center">Crédito</th>
                      <th class="text-end">Neto USD</th>
                      <th class="text-end">Acción</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="eq in compareModal.equivalents" :key="eq.id">
                      <td class="text-xs font-weight-bold">{{ eq.name }}</td>
                      <td class="text-xs text-medium-emphasis">{{ eq.laboratory }}</td>
                      <td class="text-xs font-weight-bold text-primary">{{ eq.supplier_name }}</td>
                      <td class="text-center text-xs font-weight-bold">{{ eq.quantity }}</td>
                      <td class="text-center text-xs">{{ eq.credit_days }}d</td>
                      <td class="text-end text-sm font-weight-black text-success">${{ Number(eq.effective_cost_usd).toFixed(2) }}</td>
                      <td class="text-end">
                        <v-btn
                          size="x-small"
                          color="success"
                          variant="tonal"
                          prepend-icon="tabler-shopping-cart-plus"
                          class="rounded-lg font-weight-bold"
                          :loading="compareModal.addingId === eq.id"
                          @click="orderFromCompareOffer(eq)"
                        >
                          Pedir
                        </v-btn>
                      </td>
                    </tr>
                  </tbody>
                </v-table>
              </v-window-item>
            </v-window>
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
            <template v-else>
              <div class="mb-4 pa-2 rounded-lg border bg-surface">
                <VueApexCharts
                  type="line"
                  height="240"
                  :options="trendChartOptions"
                  :series="trendChartSeries"
                />
              </div>
              <v-table density="comfortable" hover class="rounded-lg border">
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
