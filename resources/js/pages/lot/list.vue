<script setup>
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { computed, onMounted, onUnmounted, ref, watch } from "vue";
import { useRoute, useRouter } from "vue-router";
import ProductLotsFilters from "@/components/ProductsLotsFilters.vue";
import ProductLotsTable from "@/components/ProductsLotsTable.vue";
import ProductLotsFlatTable from "@/components/ProductLotsFlatTable.vue";
import ProductLotCreateDialog from "@/components/dialogs/ProductLotDialog.vue";
import LotDistributionModal from "@/components/dialogs/LotDistributionModal.vue";
import LotStatusHistoryDialog from "@/components/dialogs/LotStatusHistoryDialog.vue";
import { useAuthStore } from "@/stores/auth";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductFormatting } from "@/composables/useProductFormatting";
import { useProductPermissions } from "@/composables/useProductPermissions";

const route = useRoute();
const router = useRouter();
const query = route.query;

// ── Helpers de lectura de la URL ─────────────────────────────────────────────
const readString = (key, fallback = null) => {
  const value = query[key];
  return typeof value === "string" && value !== "" ? value : fallback;
};
const readNumber = (key, fallback = null) => {
  const value = Number(readString(key));
  return Number.isFinite(value) && value > 0 ? value : fallback;
};
const readFlag = (key) => readString(key) === "1";

const DEFAULT_ITEMS_PER_PAGE = 10;
const DEFAULT_STOCK_FILTER = true;
const defaultSortFor = (mode) =>
  mode === "fefo"
    ? { key: "expiration_date", order: "asc" }
    : { key: "name", order: "asc" };

const readStockFilter = () => {
  const raw = readString("stock");
  if (raw === "1") return true;
  if (raw === "0") return false;
  if (raw === "all") return null;
  return DEFAULT_STOCK_FILTER;
};

// ── Estado (inicializado desde route.query) ─────────────────────────────────
const initialView = readString("view") === "fefo" ? "fefo" : "grouped";
const initialSort = defaultSortFor(initialView);
const hasUrlSort = Boolean(readString("sortBy"));

const viewMode = ref(initialView);
const DENSITY_STORAGE_KEY = "product_lots_table_density";
const readStoredDensity = () => {
  try {
    const saved = localStorage.getItem(DENSITY_STORAGE_KEY);
    return saved === "comfortable" ? "comfortable" : "compact";
  } catch {
    return "compact";
  }
};
const tableDensity = ref(readStoredDensity());
watch(tableDensity, (val) => {
  try {
    localStorage.setItem(DENSITY_STORAGE_KEY, val);
  } catch {}
});
const products = ref([]);
const totalProducts = ref(0);
const flatLots = ref([]);
const totalFlatLots = ref(0);
const loading = ref(false);
const exportLoading = ref(false);
const page = ref(readNumber("page", 1));
const itemsPerPage = ref(readNumber("perPage", DEFAULT_ITEMS_PER_PAGE));
const sortBy = ref(readString("sortBy", initialSort.key));
const orderBy = ref(readString("orderBy") === "desc" ? "desc" : (hasUrlSort ? "asc" : initialSort.order));

const searchQuery = ref(readString("q", ""));
const selectedLaboratory = ref(readNumber("lab"));
const selectedOrigin = ref(readNumber("origin"));
const stockStatusFilter = ref(readStockFilter());
const subRecipesFilter = ref(["only", "all"].includes(readString("sub")) ? readString("sub") : "exclude");
const startDate = ref(readString("start"));
const endDate = ref(readString("end"));
const statusFilter = ref(readString("status"));
const readLocation = () => {
  const raw = readString("location");

  // Los ids numéricos deben coincidir con el item-value del selector
  return raw && /^\d+$/.test(raw) ? Number(raw) : raw;
};
const selectedLocation = ref(readLocation());
const requiresColdChain = ref(readFlag("cold"));
const psychotropic = ref(readFlag("psy"));
const isStrictSearch = ref(readFlag("strict"));

const laboratories = ref([]);
const origins = ref([]);
const locations = ref([]);
const isLoadingFilters = ref(false);

const isDistributionModalVisible = ref(false);
const isCreateDialogVisible = ref(false);
const isCleanZeroDialogVisible = ref(false);
const isHistoryDialogVisible = ref(false);
const cleanZeroLoading = ref(false);
const availableSuppliers = ref([]);
const preselectedProductForLot = ref(null);
const currentProductForDistribution = ref(null);
const selectedLotForHistory = ref(null);
const isLoadingDialogData = ref(false);

const kpis = ref(null);
const kpisLoading = ref(false);

const hasFetchedInitial = ref(false);

const { isAdmin } = useAuthStore();
const brandingStore = useBrandingStore();
const { isPharmacy, isRestaurant, isMiniMarket, showLocations } = useProductFormatting();
const { canCreate, canEdit, canDelete } = useProductPermissions();
const canAddLot = computed(() => canCreate.value || canEdit.value);
const canCleanZeroLots = computed(() => canDelete.value || isAdmin);

const shouldShowLocation = computed(() => showLocations.value && !isMiniMarket.value);
const shouldShowColdChain = computed(() => isPharmacy.value || isRestaurant.value);

const hasActiveFilters = computed(() => Boolean(
  searchQuery.value ||
  selectedLaboratory.value ||
  (isPharmacy.value && selectedOrigin.value) ||
  stockStatusFilter.value !== DEFAULT_STOCK_FILTER ||
  statusFilter.value ||
  (shouldShowLocation.value && selectedLocation.value) ||
  (shouldShowColdChain.value && requiresColdChain.value) ||
  (isPharmacy.value && psychotropic.value) ||
  (isRestaurant.value && Boolean(brandingStore.settings?.enable_sub_recipes) && subRecipesFilter.value !== "exclude") ||
  startDate.value ||
  endDate.value ||
  isStrictSearch.value
));

// ── Catálogos de filtros (condicionados por vertical) ───────────────────────
const fetchSelectOptions = async () => {
  isLoadingFilters.value = true;

  const tasks = [
    axios.get("/laboratories").then(response => {
      laboratories.value = response.data;
    }),
  ];

  if (isPharmacy.value) {
    tasks.push(
      axios.get("/origins").then(response => {
        origins.value = response.data;
      }),
    );
  }

  if (shouldShowLocation.value) {
    tasks.push(
      axios.get("/locations").then(response => {
        locations.value = response.data.data || response.data;
      }),
    );
  }

  const results = await Promise.allSettled(tasks);
  const failed = results.filter(result => result.status === "rejected");

  if (failed.length > 0) {
    failed.forEach(result => console.error("Error al cargar opciones de los selects:", result.reason));
    toast.error("No se pudieron cargar algunos filtros.");
  }

  isLoadingFilters.value = false;
};

// ── Parámetros compartidos entre vistas y exportación ───────────────────────
const buildFilterParams = () => ({
  laboratoryId: selectedLaboratory.value || undefined,
  originId: selectedOrigin.value || undefined,
  ...(stockStatusFilter.value !== null && {
    hasStock: stockStatusFilter.value,
  }),
  startDate: startDate.value || undefined,
  endDate: endDate.value || undefined,
  status: statusFilter.value || undefined,
  location_id: shouldShowLocation.value ? (selectedLocation.value || undefined) : undefined,
  requires_cold_chain: shouldShowColdChain.value && requiresColdChain.value ? 1 : undefined,
  psychotropic: isPharmacy.value && psychotropic.value ? 1 : undefined,
  isStrictSearch: isStrictSearch.value,
  subRecipesFilter: subRecipesFilter.value,
});

let requestSequence = 0;

const fetchProducts = async () => {
  const currentRequest = ++requestSequence;
  loading.value = true;
  const params = {
    q: searchQuery.value || undefined,
    include_lot_search: 1,
    lightweight: 1,
    ...buildFilterParams(),
    page: page.value,
    itemsPerPage: itemsPerPage.value,
    sortBy: sortBy.value,
    orderBy: orderBy.value,
  };

  try {
    const response = await axios.get("/products", { params });
    if (currentRequest !== requestSequence) return;
    if (response.data) {
      products.value = response.data.data || [];
      totalProducts.value = response.data.total || 0;
    }
  } catch (error) {
    if (currentRequest !== requestSequence) return;
    console.error("Error al obtener los productos:", error);
    toast.error("No se pudieron cargar los productos.");
  } finally {
    if (currentRequest === requestSequence) loading.value = false;
  }
};

const fetchFlatLots = async () => {
  const currentRequest = ++requestSequence;
  loading.value = true;
  const params = {
    search: searchQuery.value || undefined,
    lightweight: 1,
    ...buildFilterParams(),
    page: page.value,
    itemsPerPage: itemsPerPage.value,
    sortBy: sortBy.value || "expiration_date",
    orderBy: orderBy.value || "asc",
  };

  try {
    const response = await axios.get("/product-lots", { params });
    if (currentRequest !== requestSequence) return;
    const payload = response.data?.data;
    if (payload) {
      flatLots.value = payload.data || [];
      totalFlatLots.value = payload.total || 0;
    }
  } catch (error) {
    if (currentRequest !== requestSequence) return;
    console.error("Error al obtener los lotes FEFO:", error);
    toast.error("No se pudieron cargar los lotes.");
  } finally {
    if (currentRequest === requestSequence) loading.value = false;
  }
};

const fetchCurrentView = () => {
  if (viewMode.value === "fefo") {
    return fetchFlatLots();
  }
  return fetchProducts();
};

const fetchKpis = async () => {
  kpisLoading.value = true;
  try {
    const response = await axios.get("/product-lots/kpis");
    kpis.value = response.data?.data || null;
  } catch (error) {
    console.error("Error al obtener los KPIs de lotes:", error);
  } finally {
    kpisLoading.value = false;
  }
};

const refreshAll = () => Promise.all([fetchCurrentView(), fetchKpis()]);

// ── Sincronización con la URL ───────────────────────────────────────────────
const syncUrl = () => {
  const defaults = defaultSortFor(viewMode.value);
  const next = {};

  if (viewMode.value !== "grouped") next.view = viewMode.value;
  if (page.value > 1) next.page = String(page.value);
  if (itemsPerPage.value !== DEFAULT_ITEMS_PER_PAGE) next.perPage = String(itemsPerPage.value);
  if (sortBy.value !== defaults.key || orderBy.value !== defaults.order) {
    next.sortBy = sortBy.value;
    next.orderBy = orderBy.value;
  }
  if (searchQuery.value) next.q = searchQuery.value;
  if (selectedLaboratory.value) next.lab = String(selectedLaboratory.value);
  if (selectedOrigin.value) next.origin = String(selectedOrigin.value);
  if (stockStatusFilter.value === null) next.stock = "all";
  else if (stockStatusFilter.value !== DEFAULT_STOCK_FILTER) next.stock = stockStatusFilter.value ? "1" : "0";
  if (statusFilter.value) next.status = statusFilter.value;
  if (selectedLocation.value) next.location = String(selectedLocation.value);
  if (requiresColdChain.value) next.cold = "1";
  if (psychotropic.value) next.psy = "1";
  if (subRecipesFilter.value !== "exclude") next.sub = subRecipesFilter.value;
  if (startDate.value) next.start = startDate.value;
  if (endDate.value) next.end = endDate.value;
  if (isStrictSearch.value) next.strict = "1";

  router.replace({ query: next }).catch(() => {});
};

// ── Flujo único de red: un watcher debounced sobre refs primitivos ───────────
let debounceTimer;

watch(
  [
    viewMode,
    page,
    itemsPerPage,
    sortBy,
    orderBy,
    searchQuery,
    selectedLaboratory,
    selectedOrigin,
    stockStatusFilter,
    subRecipesFilter,
    startDate,
    endDate,
    statusFilter,
    selectedLocation,
    requiresColdChain,
    psychotropic,
    isStrictSearch,
  ],
  () => {
    if (!hasFetchedInitial.value) return;
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => {
      syncUrl();
      fetchCurrentView();
    }, 300);
  },
);

// Al cambiar de vista se reinicia paginación y orden (el watcher anterior dispara la única petición)
watch(viewMode, (newMode) => {
  page.value = 1;
  const defaults = defaultSortFor(newMode);
  sortBy.value = defaults.key;
  orderBy.value = defaults.order;
});

// Al cambiar cualquier filtro se vuelve a la primera página
watch(
  [
    searchQuery,
    selectedLaboratory,
    selectedOrigin,
    stockStatusFilter,
    subRecipesFilter,
    startDate,
    endDate,
    statusFilter,
    selectedLocation,
    requiresColdChain,
    psychotropic,
    isStrictSearch,
  ],
  () => {
    page.value = 1;
  },
);

// Carga inicial única: la dispara el primer evento de la tabla (o el fallback de onMounted)
const triggerInitialFetch = () => {
  if (hasFetchedInitial.value) return;
  hasFetchedInitial.value = true;
  clearTimeout(debounceTimer);
  fetchCurrentView();
  fetchKpis();
};

onMounted(() => {
  fetchSelectOptions();
  // Si la tabla no emitió update:options, disparar la carga inicial una sola vez
  setTimeout(triggerInitialFetch, 0);
});

onUnmounted(() => clearTimeout(debounceTimer));

const updateTableOptions = (options) => {
  page.value = options.page;
  itemsPerPage.value = options.itemsPerPage;
  if (options.sortBy?.length > 0) {
    sortBy.value = options.sortBy[0].key || defaultSortFor(viewMode.value).key;
    orderBy.value = options.sortBy[0].order || "asc";
  }

  triggerInitialFetch();
};

const handleSort = (sortOptions) => {
  const defaults = defaultSortFor(viewMode.value);
  sortBy.value = sortOptions.key || defaults.key;
  orderBy.value = sortOptions.order || defaults.order;
};

// ── KPIs clicables ──────────────────────────────────────────────────────────
const toLocalDateString = (date) => {
  const month = String(date.getMonth() + 1).padStart(2, "0");
  const day = String(date.getDate()).padStart(2, "0");

  return `${date.getFullYear()}-${month}-${day}`;
};

const EXPIRING_DAYS = 90;

const expiringRange = () => {
  const from = new Date();
  const to = new Date();
  to.setDate(to.getDate() + EXPIRING_DAYS);

  return { start: toLocalDateString(from), end: toLocalDateString(to) };
};

const resetFilterState = () => {
  searchQuery.value = "";
  selectedLaboratory.value = null;
  selectedOrigin.value = null;
  stockStatusFilter.value = DEFAULT_STOCK_FILTER;
  subRecipesFilter.value = "exclude";
  startDate.value = null;
  endDate.value = null;
  statusFilter.value = null;
  selectedLocation.value = null;
  requiresColdChain.value = false;
  psychotropic.value = false;
  isStrictSearch.value = false;
};

const kpiCards = computed(() => {
  const data = kpis.value || {};
  const cards = [
    {
      key: "active",
      title: "Lotes Activos",
      subtitle: "Disponibles y vigentes",
      icon: "tabler-packages",
      color: "success",
      value: data.active_lots,
      isActive: statusFilter.value === "active",
      apply: () => {
        statusFilter.value = "active";
        stockStatusFilter.value = true;
      },
    },
    {
      key: "expiring",
      title: "Por Vencer",
      subtitle: `≤ 30 días: ${data.expiring_30 ?? "—"}`,
      icon: "tabler-calendar-time",
      color: "warning",
      value: data.expiring_soon,
      isActive: startDate.value === expiringRange().start && endDate.value === expiringRange().end,
      apply: () => {
        const range = expiringRange();
        viewMode.value = "fefo";
        startDate.value = range.start;
        endDate.value = range.end;
        stockStatusFilter.value = true;
      },
    },
    {
      key: "expired",
      title: "Vencidos con Stock",
      subtitle: "Requieren acción",
      icon: "tabler-calendar-off",
      color: "error",
      value: data.expired_with_stock,
      isActive: statusFilter.value === "expired_date",
      apply: () => {
        viewMode.value = "fefo";
        statusFilter.value = "expired_date";
        stockStatusFilter.value = true;
      },
    },
    {
      key: "blocked",
      title: "Bloqueados",
      subtitle: "Cuarentena / Retirados",
      icon: "tabler-alert-triangle",
      color: "warning",
      value: data.blocked_lots,
      isActive: statusFilter.value === "blocked",
      apply: () => {
        viewMode.value = "fefo";
        statusFilter.value = "blocked";
        stockStatusFilter.value = true;
      },
    },
  ];

  if (shouldShowLocation.value) {
    cards.push({
      key: "without_location",
      title: "Sin Ubicación",
      subtitle: "Lotes con stock",
      icon: "tabler-map-pin-off",
      color: "info",
      value: data.without_location,
      isActive: selectedLocation.value === "without_location",
      apply: () => {
        viewMode.value = "fefo";
        selectedLocation.value = "without_location";
        stockStatusFilter.value = true;
      },
    });
  }

  return cards;
});

const handleKpiClick = (card) => {
  const wasActive = card.isActive;
  resetFilterState();
  if (!wasActive) card.apply();
};

const ensureSuppliersLoaded = async () => {
  if (availableSuppliers.value.length > 0) return;
  const suppliersResponse = await axios.get("/product-lots/available-suppliers");
  availableSuppliers.value = suppliersResponse.data.data || [];
};

const handleAddLot = async () => {
  preselectedProductForLot.value = null;
  isLoadingDialogData.value = true;
  try {
    await ensureSuppliersLoaded();
    isCreateDialogVisible.value = true;
  } catch (error) {
    console.error("Error al cargar datos para nuevo lote:", error);
    toast.error("No se pudieron cargar los datos para crear el lote.");
  } finally {
    isLoadingDialogData.value = false;
  }
};

const handleCreateLot = async (lotData) => {
  isLoadingDialogData.value = true;
  try {
    await axios.post("/product-lots", lotData);
    toast.success("Lote creado con éxito.");
    isCreateDialogVisible.value = false;
    preselectedProductForLot.value = null;
    refreshAll();
  } catch (error) {
    console.error("Error al crear el lote:", error);
    const errorMessage = error.response?.data?.message || "No se pudo crear el lote.";
    toast.error(errorMessage);
  } finally {
    isLoadingDialogData.value = false;
  }
};

const handleClearFilters = () => {
  resetFilterState();
};

const handleAdjustLots = async (product) => {
  // Abrir alta de lote únicamente si el producto no tiene ningún lote con existencia (ni disponible ni bloqueado)
  if (Number(product?.stock_calculado || 0) <= 0 && Number(product?.blocked_stock || 0) <= 0) {
    preselectedProductForLot.value = product;
    isLoadingDialogData.value = true;
    try {
      await ensureSuppliersLoaded();
      isCreateDialogVisible.value = true;
    } catch (error) {
      console.error("Error al cargar proveedores para crear lote:", error);
      toast.error("No se pudieron cargar los datos para crear el lote.");
    } finally {
      isLoadingDialogData.value = false;
    }
    return;
  }

  currentProductForDistribution.value = product;
  isDistributionModalVisible.value = true;
};

const handleSaveLots = async (distributionData) => {
  if (!currentProductForDistribution.value) return;

  try {
    const payload = {
      product_id: currentProductForDistribution.value.id,
      is_physical_adjustment: Boolean(distributionData.is_physical_adjustment),
      adjustment_reason: distributionData.adjustment_reason || null,
      lots: [
        ...distributionData.updatedLots.map(l => ({
          ...l,
          id: l.id,
          product_variant_id: l.product_variant_id ?? null,
          lot_number: l.lot_number,
          expiration_date: l.expiration_date,
          quantity: l.quantity,
          location: l.location,
        })),
        ...distributionData.newLots.map(l => ({
          ...l,
          product_variant_id: l.product_variant_id ?? null,
          lot_number: l.lot_number,
          expiration_date: l.expiration_date,
          quantity: l.quantity,
          location: l.location,
        }))
      ]
    };

    await axios.post("/product-lots/batch-update", payload);
    toast.success("Lotes actualizados con éxito.");
    isDistributionModalVisible.value = false;
    refreshAll();
  } catch (error) {
    console.error("Error al actualizar lotes:", error);
    const errorMessage = error.response?.data?.message || "Error al actualizar los lotes.";
    toast.error(errorMessage);
  }
};

const handleCleanZeroQuantity = () => {
  isCleanZeroDialogVisible.value = true;
};

const confirmCleanZeroQuantity = async () => {
  cleanZeroLoading.value = true;
  try {
    const response = await axios.delete("/product-lots/clean-zero-quantity");
    toast.success(response.data.message || "Lotes eliminados con éxito.");
    isCleanZeroDialogVisible.value = false;
    refreshAll();
  } catch (error) {
    console.error("Error al eliminar lotes:", error);
    const errorMessage =
      error.response?.data?.message || "No se pudieron eliminar los lotes.";
    toast.error(errorMessage);
  } finally {
    cleanZeroLoading.value = false;
  }
};

// Acción rápida: lote disponible con fecha superada → vencido o cuarentena
const QUICK_STATUS_REASONS = {
  expired: "Fecha de vencimiento superada",
  quarantine: "Fecha de vencimiento superada, pendiente de revisión",
};

const handleViewLotHistory = (lot) => {
  if (!lot?.id) return;
  selectedLotForHistory.value = lot;
  isHistoryDialogVisible.value = true;
};

const handleChangeLotStatus = async ({ lot, status }) => {
  if (!lot?.id || !status) return;

  try {
    await axios.put(`/product-lots/${lot.id}`, {
      status,
      status_reason: QUICK_STATUS_REASONS[status] || null,
    });
    toast.success(status === "expired" ? "Lote marcado como vencido." : "Lote enviado a cuarentena.");
    refreshAll();
  } catch (error) {
    console.error("Error al cambiar el estado del lote:", error);
    const errorMessage = error.response?.data?.message || "No se pudo actualizar el estado del lote.";
    toast.error(errorMessage);
  }
};

const handleAdjustLotFromFlat = async (lot) => {
  if (!lot?.product_id) return;
  isLoadingDialogData.value = true;
  try {
    const response = await axios.get(`/lots/product/${lot.product_id}`);
    const payload = response.data?.data;
    const product = payload?.product;
    const productLots = payload?.data || [];
    const availableLotStock = productLots
      .filter(item => (item.status || "available") === "available")
      .reduce((acc, item) => acc + Number(item.quantity || 0), 0);
    const blockedLotStock = productLots
      .filter(item => (item.status || "available") !== "available")
      .reduce((acc, item) => acc + Number(item.quantity || 0), 0);

    await handleAdjustLots({
      ...product,
      laboratory: lot.product?.laboratory || null,
      lots: productLots,
      stock_calculado: availableLotStock,
      blocked_stock: blockedLotStock,
    });
  } catch (error) {
    console.error("Error al cargar lotes del producto:", error);
    toast.error("No se pudieron cargar los lotes del producto.");
  } finally {
    isLoadingDialogData.value = false;
  }
};

const handleExport = async (format = "xlsx") => {
  exportLoading.value = true;
  try {
    const params = {
      format,
      search: searchQuery.value || undefined,
      ...buildFilterParams(),
      sortBy: viewMode.value === "fefo" ? (sortBy.value || "expiration_date") : "expiration_date",
      orderBy: viewMode.value === "fefo" ? (orderBy.value || "asc") : "asc",
    };

    const response = await axios.get("/product-lots/export", {
      params,
      responseType: "blob",
    });

    const url = window.URL.createObjectURL(new Blob([response.data]));
    const link = document.createElement("a");
    link.href = url;
    const dateStr = toLocalDateString(new Date());
    link.setAttribute("download", `reporte-lotes-${dateStr}.${format}`);
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.URL.revokeObjectURL(url);
    toast.success("Reporte exportado correctamente.");
  } catch (error) {
    console.error("Error al exportar lotes:", error);
    toast.error("No se pudo exportar el reporte de lotes.");
  } finally {
    exportLoading.value = false;
  }
};
</script>

<template>
  <div>
    <!-- Cintillo de KPIs clicables -->
    <VRow class="mb-2">
      <VCol
        v-for="card in kpiCards"
        :key="card.key"
        cols="12"
        sm="6"
        md
      >
        <VSkeletonLoader
          v-if="kpisLoading && !kpis"
          type="list-item-two-line"
          class="border rounded-lg"
        />
        <VCard
          v-else
          class="kpi-card rounded-lg cursor-pointer"
          :variant="card.isActive ? 'tonal' : 'outlined'"
          :color="card.isActive ? card.color : undefined"
          @click="handleKpiClick(card)"
        >
          <VCardText class="d-flex align-center gap-3 pa-3">
            <VAvatar
              :color="card.color"
              variant="tonal"
              rounded
              size="40"
            >
              <VIcon
                :icon="card.icon"
                size="22"
              />
            </VAvatar>
            <div class="d-flex flex-column min-width-0">
              <span class="text-h6 font-weight-black">{{ card.value ?? "—" }}</span>
              <span class="text-caption font-weight-bold text-truncate">{{ card.title }}</span>
              <span class="text-super-xs text-disabled text-truncate">{{ card.subtitle }}</span>
            </div>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <ProductLotsFilters
      v-model:searchQuery="searchQuery"
      v-model:itemsPerPage="itemsPerPage"
      v-model:selectedLaboratory="selectedLaboratory"
      v-model:selectedOrigin="selectedOrigin"
      v-model:stockStatusFilter="stockStatusFilter"
      v-model:startDate="startDate"
      v-model:endDate="endDate"
      v-model:isStrictSearch="isStrictSearch"
      v-model:view-mode="viewMode"
      v-model:table-density="tableDensity"
      v-model:sub-recipes-filter="subRecipesFilter"
      v-model:status-filter="statusFilter"
      v-model:selected-location="selectedLocation"
      v-model:requires-cold-chain="requiresColdChain"
      v-model:psychotropic="psychotropic"
      :laboratories="laboratories"
      :origins="origins"
      :locations="locations"
      :sort-by="sortBy"
      :order-by="orderBy"
      :allow-saved-sort="!hasUrlSort"
      :loading="isLoadingFilters"
      :add-lot-loading="isLoadingDialogData"
      :export-loading="exportLoading"
      :is-admin="isAdmin"
      :show-add="canAddLot"
      :show-clean-zero="canCleanZeroLots"
      @clear="handleClearFilters"
      @add-lot="handleAddLot"
      @sort="handleSort"
      @clean-zero-quantity="handleCleanZeroQuantity"
      @export="handleExport"
    />

    <ProductLotsTable
      v-if="viewMode === 'grouped'"
      :products="products"
      :total-products="totalProducts"
      :loading="loading"
      :items-per-page="itemsPerPage"
      :page="page"
      :density="tableDensity"
      :has-active-filters="hasActiveFilters"
      :can-add-lot="canAddLot"
      empty-title="Sin productos encontrados"
      empty-message="No hay productos que coincidan con los filtros seleccionados."
      @update:options="updateTableOptions"
      @adjust-lots="handleAdjustLots"
      @clear-filters="handleClearFilters"
      @add-lot="handleAddLot"
    />

    <ProductLotsFlatTable
      v-else
      :lots="flatLots"
      :total-lots="totalFlatLots"
      :loading="loading"
      :items-per-page="itemsPerPage"
      :page="page"
      :density="tableDensity"
      :has-active-filters="hasActiveFilters"
      :can-add-lot="canAddLot"
      empty-title="Sin lotes encontrados"
      empty-message="No hay lotes que coincidan con los filtros seleccionados."
      @update:options="updateTableOptions"
      @adjust-lot="handleAdjustLotFromFlat"
      @change-status="handleChangeLotStatus"
      @view-history="handleViewLotHistory"
      @clear-filters="handleClearFilters"
      @add-lot="handleAddLot"
    />

    <VDialog
      v-model="isCleanZeroDialogVisible"
      max-width="460"
      persistent
    >
      <VCard class="rounded-lg">
        <VCardTitle class="d-flex align-center gap-2 pt-5 px-5">
          <VAvatar color="error" variant="tonal" size="36" rounded>
            <VIcon icon="tabler-trash-x" size="20" />
          </VAvatar>
          <span class="text-h6 font-weight-bold">Limpiar lotes en cero</span>
        </VCardTitle>
        <VCardText class="px-5 pt-2 pb-4 text-body-2 text-medium-emphasis">
          Se eliminarán únicamente los lotes con cantidad <strong>0</strong> que no tengan historial auditable en Kardex ni ventas asociadas. Esta acción no se puede deshacer.
        </VCardText>
        <VCardActions class="px-5 pb-5 pt-0 justify-end gap-2">
          <VBtn
            variant="outlined"
            color="secondary"
            :disabled="cleanZeroLoading"
            @click="isCleanZeroDialogVisible = false"
          >
            Cancelar
          </VBtn>
          <VBtn
            color="error"
            variant="flat"
            :loading="cleanZeroLoading"
            :disabled="cleanZeroLoading"
            @click="confirmCleanZeroQuantity"
          >
            Eliminar
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <ProductLotCreateDialog
      v-model="isCreateDialogVisible"
      :loading="isLoadingDialogData"
      :preselected-product="preselectedProductForLot"
      :suppliers="availableSuppliers"
      :origins="origins"
      :locations="locations"
      @save="handleCreateLot"
    />

    <LotDistributionModal
      v-model="isDistributionModalVisible"
      :product="currentProductForDistribution"
      :product-name="currentProductForDistribution?.name || ''"
      :product-id="currentProductForDistribution?.id || ''"
      :laboratory="currentProductForDistribution?.laboratory?.name || brandingStore.labels.noLabFallback"
      :variants="currentProductForDistribution?.variants || []"
      :lots="currentProductForDistribution?.lots || []"
      :target-quantity="currentProductForDistribution?.stock_calculado || 0"
      :locations="locations"
      mode="adjustment"
      @save="handleSaveLots"
    />

    <LotStatusHistoryDialog
      v-model="isHistoryDialogVisible"
      :lot="selectedLotForHistory"
    />
  </div>
</template>

<style scoped>
.kpi-card {
  transition: box-shadow 0.15s ease;
}

.kpi-card:hover {
  box-shadow: 0 2px 8px rgba(0, 0, 0, 0.12);
}

.text-super-xs {
  font-size: 0.65rem !important;
  line-height: 1.2;
}

.gap-3 {
  gap: 12px !important;
}
</style>
