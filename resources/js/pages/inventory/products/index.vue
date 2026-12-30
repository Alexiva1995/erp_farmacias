<script setup>
import ProductEditDialog from "@/components/dialogs/ProductEditDialog.vue";
import ProductFilters from "@/components/ProductFilters.vue";
import ProductKpiBar from "@/components/inventory/ProductKpiBar.vue";
import ProductStatsDialog from "@/components/dialogs/ProductStatsDialog.vue";
import ProductTable from "@/components/ProductTable.vue";
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { useAuthStore } from "@/stores/auth";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductCatalogStore } from "@/stores/useProductCatalogStore";
import { useProductPermissions } from "@/composables/useProductPermissions";
import { storeToRefs } from "pinia";
import Swal from "sweetalert2";
import { onMounted, onUnmounted, ref, watch, computed } from "vue";
import { useRoute, useRouter } from "vue-router";

const props = defineProps({
  isMaster: {
    type: Boolean,
    default: false,
  },
  isHomologating: {
    type: Boolean,
    default: false,
  },
  homologationTooltip: {
    type: String,
    default: "Actualizar y Homologar Tenants",
  },
});

const emit = defineEmits(["open-normalization", "consolidate-homologate"]);

const authStore = useAuthStore();
const brandingStore = useBrandingStore();
const catalogStore = useProductCatalogStore();
const {
  laboratories,
  origins,
  categories,
  groups,
  suppliers,
  isLoading: isLoadingFilters,
} = storeToRefs(catalogStore);
const { canCreate, canEdit, canDelete, canExport } = useProductPermissions();
const route = useRoute();
const router = useRouter();
const isMasterMode = computed(() => props.isMaster || route.path.startsWith('/master'));
const showKpiBar = computed(() => !isMasterMode.value && !brandingStore.isSaasAdmin);
const isDemoTenant = computed(() =>
  typeof window !== "undefined" && window.location.hostname.toLowerCase().startsWith("demo."),
);
const isSyncingDemo = ref(false);

const handleSyncDemoFromMaster = async () => {
  if (!isDemoTenant.value || isSyncingDemo.value) return;

  const result = await Swal.fire({
    title: "¿Actualizar productos desde Master?",
    text: "Se importarán todos los productos del catálogo Master hacia este entorno Demo.",
    icon: "info",
    showCancelButton: true,
    confirmButtonText: "Sí, actualizar",
    cancelButtonText: "Cancelar",
    reverseButtons: true,
  });

  if (!result.isConfirmed) return;

  isSyncingDemo.value = true;
  try {
    const { data } = await axios.post("/products/demo-sync-from-master");
    toast.success(data?.message || "Productos sincronizados desde Master.");
    await Promise.all([fetchProducts(), fetchSelectOptions()]);
  } catch (error) {
    console.error("Error sincronizando productos desde Master:", error);
    toast.error(error?.response?.data?.message || "No se pudieron sincronizar los productos.");
  } finally {
    isSyncingDemo.value = false;
  }
};

const products = ref([]);
const totalProduct = ref(0);
const loading = ref(false);
const kpis = ref({
  active_skus: 0,
  out_of_stock: 0,
  expiring_soon: 0,
  low_reorder: 0,
  inventory_value: null,
});
const loadingKpis = ref(false);
const locations = ref([]);

const page = ref(1);
const itemsPerPage = ref(25);
const sortBy = ref("name");
const orderBy = ref("asc");

const searchQuery = ref("");
const selectedLaboratory = ref(null);
const selectedOrigin = ref(null);
const selectedGroup = ref(null);
const selectedSupplier = ref(null);
const selectedCategory = ref(null);
const stockStatusFilter = ref(null);
const productTypeFilter = ref(null);
const selectedRestaurantType = ref(null);
const startDate = ref(null);
const endDate = ref(null);
const isStrictSearch = ref(false);
const lowReorder = ref(false);
const requiresColdChain = ref(false);
const isPsychotropic = ref(false);
const isChronic = ref(false);
const isActiveFilter = ref(null);
const selectedLocation = ref(null);
const noSalesDays = ref(null);

const DENSITY_STORAGE_KEY = "products_table_density";
const tableDensity = ref(
  typeof window !== "undefined" && window.localStorage.getItem(DENSITY_STORAGE_KEY) === "comfortable"
    ? "comfortable"
    : "compact"
);

watch(tableDensity, (val) => {
  if (typeof window !== "undefined") {
    window.localStorage.setItem(DENSITY_STORAGE_KEY, val);
  }
});

const prefillBarcode = ref("");
const prefillName = ref("");
const isHydrated = ref(false);

const isEditDialogVisible = ref(false);
const isSavingProduct = ref(false);
const currentProduct = ref({});
const productFormErrors = ref({});
const isStatsDialogVisible = ref(false);
const selectedProductForStats = ref(null);

const fetchSelectOptions = async (force = false) => {
  try {
    await catalogStore.fetchCatalogs(force);
  } catch (error) {
    console.error("Error al cargar opciones de los selects:", error);
    if (error.response?.status !== 401) {
      toast.error("No se pudieron cargar los filtros.");
    }
  }
};

const handleLaboratoryCreated = async (newLab) => {
  if (newLab && newLab.id) {
    catalogStore.addLaboratory(newLab);
    return;
  }

  catalogStore.invalidate("laboratories");
  try {
    await catalogStore.refreshLaboratories();
  } catch (error) {
    console.error("Error al actualizar laboratorios:", error);
  }
};

const buildFilterParams = () => ({
  q: searchQuery.value || undefined,
  laboratoryId: selectedLaboratory.value || undefined,
  originId: selectedOrigin.value || undefined,
  groupId: selectedGroup.value || undefined,
  supplierId: selectedSupplier.value || undefined,
  categoryId: selectedCategory.value || undefined,
  ...(stockStatusFilter.value !== null && {
    hasStock: stockStatusFilter.value,
  }),
  sortBy: sortBy.value || undefined,
  orderBy: orderBy.value || undefined,
  startDate: startDate.value || undefined,
  endDate: endDate.value || undefined,
  isStrictSearch: isStrictSearch.value || undefined,
  low_reorder: lowReorder.value ? 1 : undefined,
  requires_cold_chain: requiresColdChain.value ? 1 : undefined,
  is_psychotropic: isPsychotropic.value ? 1 : undefined,
  is_chronic: isChronic.value ? 1 : undefined,
  ...(isActiveFilter.value !== null && isActiveFilter.value !== "" ? { is_active: isActiveFilter.value } : {}),
  location_id: selectedLocation.value || undefined,
  no_sales_days: noSalesDays.value || undefined,
  ...(productTypeFilter.value && { productType: productTypeFilter.value }),
  ...(selectedRestaurantType.value && { restaurantType: selectedRestaurantType.value }),
  ...(isMasterMode.value ? { is_master: 1 } : {}),
});

const fetchKpis = async () => {
  if (!showKpiBar.value) return;
  loadingKpis.value = true;
  try {
    const { data } = await axios.get("/products/kpis");
    if (data?.data) {
      kpis.value = data.data;
    }
  } catch (error) {
    console.error("Error al obtener KPIs de inventario:", error);
  } finally {
    loadingKpis.value = false;
  }
};

const fetchLocations = async () => {
  if (isMasterMode.value || brandingStore.isSaasAdmin) return;
  try {
    const { data } = await axios.get("/locations");
    locations.value = Array.isArray(data) ? data : (Array.isArray(data?.data) ? data.data : []);
  } catch (error) {
    locations.value = [];
  }
};

const syncQueryParams = () => {
  if (!isHydrated.value) return;
  const query = {};
  if (searchQuery.value) query.q = searchQuery.value;
  if (selectedLaboratory.value) query.lab = String(selectedLaboratory.value);
  if (selectedOrigin.value) query.origin = String(selectedOrigin.value);
  if (selectedGroup.value) query.group = String(selectedGroup.value);
  if (selectedSupplier.value) query.supplier = String(selectedSupplier.value);
  if (selectedCategory.value) query.category = String(selectedCategory.value);
  if (stockStatusFilter.value !== null) query.hasStock = stockStatusFilter.value ? "1" : "0";
  if (productTypeFilter.value) query.type = productTypeFilter.value;
  if (startDate.value) query.startDate = startDate.value;
  if (endDate.value) query.endDate = endDate.value;
  if (isStrictSearch.value) query.strict = "1";
  if (lowReorder.value) query.low_reorder = "1";
  if (requiresColdChain.value) query.cold = "1";
  if (isPsychotropic.value) query.psi = "1";
  if (isChronic.value) query.chronic = "1";
  if (isActiveFilter.value !== null && isActiveFilter.value !== "") query.active = isActiveFilter.value;
  if (selectedLocation.value) query.loc = String(selectedLocation.value);
  if (noSalesDays.value) query.no_sales_days = String(noSalesDays.value);
  if (page.value > 1) query.page = String(page.value);
  if (sortBy.value && sortBy.value !== "name") query.sortBy = sortBy.value;
  if (orderBy.value && orderBy.value !== "asc") query.orderBy = orderBy.value;

  router.replace({ query }).catch(() => {});
};

const hydrateFromQuery = () => {
  const q = route.query;
  if (q.q) searchQuery.value = String(q.q);
  if (q.laboratoryId || q.lab) selectedLaboratory.value = Number(q.laboratoryId || q.lab);
  if (q.origin) selectedOrigin.value = Number(q.origin);
  if (q.group) selectedGroup.value = Number(q.group);
  if (q.supplier) selectedSupplier.value = Number(q.supplier);
  if (q.category) selectedCategory.value = Number(q.category);
  if (q.hasStock === "1" || q.hasStock === "true") stockStatusFilter.value = true;
  if (q.hasStock === "0" || q.hasStock === "false") stockStatusFilter.value = false;
  if (q.type) productTypeFilter.value = String(q.type);
  if (q.startDate) startDate.value = String(q.startDate);
  if (q.endDate) endDate.value = String(q.endDate);
  if (q.strict === "1") isStrictSearch.value = true;
  if (q.low_reorder === "1") lowReorder.value = true;
  if (q.cold === "1") requiresColdChain.value = true;
  if (q.psi === "1") isPsychotropic.value = true;
  if (q.chronic === "1") isChronic.value = true;
  if (q.active === "1" || q.active === "0") isActiveFilter.value = String(q.active);
  if (q.loc) selectedLocation.value = Number(q.loc);
  if (q.no_sales_days) noSalesDays.value = Number(q.no_sales_days);
  if (q.page && Number(q.page) > 0) page.value = Number(q.page);
  if (q.sortBy) sortBy.value = String(q.sortBy);
  if (q.orderBy) orderBy.value = String(q.orderBy);
};

const activeKpiKey = computed(() => {
  if (lowReorder.value) return "low_reorder";
  if (stockStatusFilter.value === false) return "out_of_stock";
  if (sortBy.value === "next_expiration" && orderBy.value === "asc") return "expiring_soon";
  return null;
});

const handleKpiSelect = (key) => {
  if (key === "active_skus") {
    stockStatusFilter.value = null;
    lowReorder.value = false;
    productTypeFilter.value = null;
    sortBy.value = "name";
    orderBy.value = "asc";
  } else if (key === "out_of_stock") {
    lowReorder.value = false;
    if (sortBy.value === "next_expiration") {
      sortBy.value = "name";
      orderBy.value = "asc";
    }
    stockStatusFilter.value = stockStatusFilter.value === false ? null : false;
  } else if (key === "expiring_soon") {
    stockStatusFilter.value = null;
    lowReorder.value = false;
    if (sortBy.value === "next_expiration" && orderBy.value === "asc") {
      sortBy.value = "name";
      orderBy.value = "asc";
    } else {
      sortBy.value = "next_expiration";
      orderBy.value = "asc";
    }
  } else if (key === "low_reorder") {
    stockStatusFilter.value = null;
    if (sortBy.value === "next_expiration") {
      sortBy.value = "name";
      orderBy.value = "asc";
    }
    lowReorder.value = !lowReorder.value;
  }
};

const fetchProducts = async () => {
  loading.value = true;
  const params = {
    ...buildFilterParams(),
    page: page.value,
    itemsPerPage: itemsPerPage.value,
  };

  try {
    const config = isMasterMode.value ? { params, headers: { 'X-Master-Catalog-Context': '1' } } : { params };
    const response = await axios.get("/products", config);
    products.value = response.data.data;
    totalProduct.value = response.data.total;
  } catch (error) {
    console.error("Hubo un error al obtener los productos:", error);
    toast.error("Error al obtener los productos.");
  } finally {
    loading.value = false;
  }
};

let debounceTimer;

// Watcher unificado para filtros: reinicia página a 1 y hace debounce
watch(
  [
    searchQuery,
    selectedLaboratory,
    selectedOrigin,
    selectedGroup,
    selectedSupplier,
    selectedCategory,
    stockStatusFilter,
    productTypeFilter,
    selectedRestaurantType,
    startDate,
    endDate,
    isStrictSearch,
    lowReorder,
    requiresColdChain,
    isPsychotropic,
    isChronic,
    isActiveFilter,
    selectedLocation,
    noSalesDays,
  ],
  () => {
    if (!isHydrated.value) return;
    page.value = 1;
    syncQueryParams();
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => fetchProducts(), 300);
  }
);

// Watcher directo para paginación y ordenamiento
watch([page, itemsPerPage, sortBy, orderBy], () => {
  if (!isHydrated.value) return;
  syncQueryParams();
  fetchProducts();
});

const handleProductsRefresh = () => {
  fetchProducts();
  fetchKpis();
};

onMounted(async () => {
  hydrateFromQuery();
  isHydrated.value = true;
  if (typeof window !== "undefined") {
    window.addEventListener("products:refresh", handleProductsRefresh);
  }
  await brandingStore.fetchSettings();
  await brandingStore.fetchExchangeRates();
  fetchSelectOptions();
  fetchLocations();
  await Promise.all([fetchProducts(), fetchKpis()]);
});

onUnmounted(() => {
  clearTimeout(debounceTimer);
  if (typeof window !== "undefined") {
    window.removeEventListener("products:refresh", handleProductsRefresh);
  }
});

const updateTableOptions = options => {
  page.value = options.page;
  itemsPerPage.value = options.itemsPerPage;

  if (options.sortBy && options.sortBy.length > 0) {
    sortBy.value = options.sortBy[0]?.key;
    orderBy.value = options.sortBy[0]?.order;
  }
};

const handleEditProduct = product => {
  prefillBarcode.value = "";
  prefillName.value = "";
  currentProduct.value = { ...product };
  productFormErrors.value = {};
  isEditDialogVisible.value = true;
};

const handleEditExistingFromGate = async (existingProduct) => {
  if (!existingProduct?.id) return;
  const cached = products.value.find((p) => Number(p.id) === Number(existingProduct.id));
  if (cached) {
    handleEditProduct(cached);
    return;
  }

  try {
    const { data } = await axios.get(`/products/${existingProduct.id}`);
    const fullProduct = data?.data || data || existingProduct;
    handleEditProduct(fullProduct);
  } catch (error) {
    handleEditProduct(existingProduct);
  }
};

const handleCreateFromSearch = (term) => {
  if (!canCreate.value) return;
  const clean = String(term || "").trim();
  const isBarcodeLike = /^\d{4,}$/.test(clean);
  prefillBarcode.value = isBarcodeLike ? clean : "";
  prefillName.value = isBarcodeLike ? "" : clean;
  currentProduct.value = {};
  productFormErrors.value = {};
  isEditDialogVisible.value = true;
};

const handleViewStats = product => {
  selectedProductForStats.value = product;
  isStatsDialogVisible.value = true;
};

const selectedStatsIndex = computed(() => {
  if (!selectedProductForStats.value?.id) return -1;
  return products.value.findIndex((p) => Number(p.id) === Number(selectedProductForStats.value.id));
});

const hasPrevStatsProduct = computed(() => selectedStatsIndex.value > 0);
const hasNextStatsProduct = computed(
  () => selectedStatsIndex.value >= 0 && selectedStatsIndex.value < products.value.length - 1,
);

const handlePrevStatsProduct = () => {
  if (!hasPrevStatsProduct.value) return;
  selectedProductForStats.value = products.value[selectedStatsIndex.value - 1];
};

const handleNextStatsProduct = () => {
  if (!hasNextStatsProduct.value) return;
  selectedProductForStats.value = products.value[selectedStatsIndex.value + 1];
};

const handleEditFromStats = (product) => {
  isStatsDialogVisible.value = false;
  handleEditProduct(product);
};

const handleCreateOrderOffer = ({ product }) => {
  if (!product?.id) return;
  isStatsDialogVisible.value = false;
  router.push({
    name: "suppliers-product-comparator-list",
    query: { q: String(product.id) },
  }).catch(() => {});
};

const handleDeleteProduct = async id => {
  const singularLower = brandingStore.labels.productSingular.toLowerCase();
  const target = products.value.find((p) => p.id === id);
  const currentStock = Number(target?.stock_calculado ?? 0);
  const stockWarning = currentStock > 0
    ? ` ¡Atención! Este ${singularLower} tiene ${currentStock} unidades en stock actual.`
    : "";

  const result = await Swal.fire({
    title: currentStock > 0 ? `¿Eliminar ${singularLower} con stock?` : "¿Estás seguro?",
    text: `Se enviará a la papelera este ${singularLower}.${stockWarning}`,
    icon: "warning",
    showCancelButton: true,
    cancelButtonText: "Cancelar",
    confirmButtonText: "Eliminar",
    reverseButtons: true,
  });

  if (result.isConfirmed) {
    try {
      await axios.delete(`/products/${id}`);
      toast.success(`${brandingStore.labels.productSingular} eliminado con éxito.`);
      fetchProducts();
      fetchKpis();
    } catch (error) {
      console.error(`Error al borrar el ${singularLower} ${id}:`, error);
      toast.error(`No se pudo eliminar el ${singularLower}.`);
    }
  }
};

const handleRestoreProduct = async id => {
  const singularLower = brandingStore.labels.productSingular.toLowerCase();
  const result = await Swal.fire({
    title: `¿Restaurar ${singularLower}?`,
    text: `Este ${singularLower} volverá a estar activo en el catálogo.`,
    icon: "info",
    showCancelButton: true,
    cancelButtonText: "Cancelar",
    confirmButtonText: "Restaurar",
    reverseButtons: true,
  });

  if (result.isConfirmed) {
    try {
      await axios.post(`/products/${id}/restore`);
      toast.success(`${brandingStore.labels.productSingular} restaurado con éxito.`);
      fetchProducts();
      fetchKpis();
    } catch (error) {
      console.error(`Error al restaurar el ${singularLower} ${id}:`, error);
      toast.error(`No se pudo restaurar el ${singularLower}.`);
    }
  }
};

const handleSaveProduct = async productFormData => {
  if (isSavingProduct.value) return;

  const isNewProduct = !currentProduct.value.id;
  const url = isNewProduct ? "/products" : `/products/${currentProduct.value.id}`;

  isSavingProduct.value = true;
  try {
    if (!isNewProduct)
      productFormData.append("_method", "PUT");

    await axios.post(url, productFormData, {
      headers: {
        "Content-Type": "multipart/form-data",
      },
    });

    toast.success(`${brandingStore.labels.productSingular} ${isNewProduct ? "creado" : "actualizado"} con éxito`);
    isEditDialogVisible.value = false;
    await Promise.all([fetchProducts(), fetchKpis()]);
  } catch (error) {
    if (error.response && error.response.status === 422) {
      productFormErrors.value = error.response.data.errors;
      const errorMessages = error.response.data.errors;
      if (errorMessages && Object.keys(errorMessages).length > 0) {
        const firstErrorKey = Object.keys(errorMessages)[0];
        const firstError = Array.isArray(errorMessages[firstErrorKey])
          ? errorMessages[firstErrorKey][0]
          : errorMessages[firstErrorKey];
        toast.error(`Error: ${firstError}`);
      } else {
        toast.error("Por favor, corrige los errores en el formulario.");
      }
    } else {
      console.error("Error al guardar/crear el producto:", error);
      const errorMessage = error.response?.data?.message || `Hubo un error al guardar el ${brandingStore.labels.productSingular.toLowerCase()}.`;
      toast.error(errorMessage);
    }
  } finally {
    isSavingProduct.value = false;
  }
};

const handleClearFilters = () => {
  searchQuery.value = "";
  selectedLaboratory.value = null;
  selectedOrigin.value = null;
  selectedGroup.value = null;
  selectedSupplier.value = null;
  selectedCategory.value = null;
  stockStatusFilter.value = null;
  productTypeFilter.value = null;
  selectedRestaurantType.value = null;
  startDate.value = null;
  endDate.value = null;
  isStrictSearch.value = false;
  lowReorder.value = false;
  requiresColdChain.value = false;
  isPsychotropic.value = false;
  isChronic.value = false;
  isActiveFilter.value = null;
  selectedLocation.value = null;
  noSalesDays.value = null;
  sortBy.value = "name";
  orderBy.value = "asc";
};

const productTableRef = ref(null);
const isSelectionMode = ref(false);

const handleToggleSelectionMode = () => {
  isSelectionMode.value = !isSelectionMode.value;
  if (!isSelectionMode.value && productTableRef.value) {
    productTableRef.value.selectedProducts = [];
  }
};

const handleBulkToggleActive = async () => {
  if (!canEdit.value) return;
  const selectedIds = productTableRef.value?.selectedProducts || [];
  if (!selectedIds.length) {
    toast.error(`Por favor, selecciona al menos un ${brandingStore.labels.productSingular.toLowerCase()} de la lista.`);
    return;
  }

  const result = await Swal.fire({
    title: "¿Inhabilitar/Habilitar seleccionados?",
    text: `Se alternará el estado de activación de ${selectedIds.length} registros seleccionados.`,
    icon: "question",
    showCancelButton: true,
    confirmButtonText: "Sí, cambiar estado",
    cancelButtonText: "Cancelar",
    reverseButtons: true
  });

  if (result.isConfirmed) {
    try {
      const response = await axios.post("/products/bulk-actions", {
        ids: selectedIds,
        action: "toggle-active"
      });
      toast.success(response.data.message || `Estado de ${brandingStore.labels.products.toLowerCase()} actualizado.`);
      if (productTableRef.value) {
        productTableRef.value.selectedProducts = [];
      }
      isSelectionMode.value = false;
      fetchProducts();
      fetchKpis();
    } catch (e) {
      console.error("Error en cambio masivo de estado:", e);
      toast.error(`Ocurrió un error al cambiar el estado de los ${brandingStore.labels.products.toLowerCase()}.`);
    }
  }
};

const handleBulkDelete = async () => {
  if (!canDelete.value) return;
  const selectedIds = productTableRef.value?.selectedProducts || [];
  if (!selectedIds.length) {
    toast.error(`Por favor, selecciona al menos un ${brandingStore.labels.productSingular.toLowerCase()} de la lista.`);
    return;
  }

  const selectedWithStock = products.value.filter(
    (p) => selectedIds.includes(p.id) && Number(p.stock_calculado ?? 0) > 0
  );
  const totalStockUnits = selectedWithStock.reduce(
    (acc, p) => acc + Number(p.stock_calculado ?? 0),
    0
  );
  const stockWarning = selectedWithStock.length > 0
    ? ` ¡Atención! ${selectedWithStock.length} de ellos tienen stock positivo (${totalStockUnits} unidades en total).`
    : "";

  const result = await Swal.fire({
    title: selectedWithStock.length > 0 ? "¿Eliminar seleccionados con stock?" : "¿Eliminar seleccionados?",
    text: `Se enviarán a la papelera (eliminado suave) ${selectedIds.length} registros seleccionados.${stockWarning}`,
    icon: "warning",
    showCancelButton: true,
    confirmButtonText: "Eliminar",
    cancelButtonText: "Cancelar",
    reverseButtons: true
  });

  if (result.isConfirmed) {
    try {
      await axios.post("/products/bulk-actions", {
        ids: selectedIds,
        action: "delete"
      });
      toast.success(`${brandingStore.labels.products} eliminados con éxito.`);
      if (productTableRef.value) {
        productTableRef.value.selectedProducts = [];
      }
      isSelectionMode.value = false;
      fetchProducts();
      fetchKpis();
    } catch (e) {
      console.error("Error en eliminación masiva de productos:", e);
      toast.error(`Ocurrió un error al eliminar los ${brandingStore.labels.products.toLowerCase()}.`);
    }
  }
};

const handleAddProduct = () => {
  if (!canCreate.value) return;
  prefillBarcode.value = "";
  prefillName.value = "";
  currentProduct.value = {};
  productFormErrors.value = {};
  isEditDialogVisible.value = true;
};

const clearFormErrors = () => {
  productFormErrors.value = {};
};

const handleExport = async format => {
  if (!canExport.value) return;
  const params = {
    ...buildFilterParams(),
    format,
  };

  try {
    const config = {
      params,
      responseType: "blob",
      ...(isMasterMode.value ? { headers: { "X-Master-Catalog-Context": "1" } } : {}),
    };
    const response = await axios.get("/products/export", config);

    const url = window.URL.createObjectURL(new Blob([response.data]));
    const link = document.createElement("a");
    link.href = url;

    const contentDisposition = response.headers["content-disposition"];
    let fileName = `productos.${format}`;
    if (contentDisposition) {
      const fileNameMatch = contentDisposition.match(/filename="(.+)"/);
      if (fileNameMatch && fileNameMatch.length === 2)
        fileName = fileNameMatch[1];
    }

    link.setAttribute("download", fileName);
    document.body.appendChild(link);
    link.click();

    link.remove();
    window.URL.revokeObjectURL(url);
  } catch (error) {
    console.error("Error al exportar los datos:", error);
    toast.error("Error al generar el archivo de exportación.");
  }
};

const handleSort = sortOptions => {
  if (sortOptions.key === undefined && sortOptions.order === undefined) {
    sortBy.value = undefined;
    orderBy.value = undefined;
  } else {
    sortBy.value = sortOptions.key;
    orderBy.value = sortOptions.order;
  }
};
</script>

<template>
  <div>
    <ProductKpiBar
      v-if="showKpiBar"
      :kpis="kpis"
      :loading="loadingKpis"
      :active-key="activeKpiKey"
      @select="handleKpiSelect"
    />

    <ProductFilters
      v-model:searchQuery="searchQuery"
      v-model:selectedLaboratory="selectedLaboratory"
      v-model:selectedOrigin="selectedOrigin"
      v-model:selectedGroup="selectedGroup"
      v-model:selectedSupplier="selectedSupplier"
      v-model:selectedCategory="selectedCategory"
      v-model:stockStatusFilter="stockStatusFilter"
      v-model:productTypeFilter="productTypeFilter"
      v-model:selectedRestaurantType="selectedRestaurantType"
      v-model:startDate="startDate"
      v-model:endDate="endDate"
      v-model:isStrictSearch="isStrictSearch"
      v-model:lowReorder="lowReorder"
      v-model:requiresColdChain="requiresColdChain"
      v-model:isPsychotropic="isPsychotropic"
      v-model:isChronic="isChronic"
      v-model:isActiveFilter="isActiveFilter"
      v-model:selectedLocation="selectedLocation"
      v-model:noSalesDays="noSalesDays"
      v-model:tableDensity="tableDensity"
      :locations="locations"
      :dialog-open="isEditDialogVisible || isStatsDialogVisible"
      :laboratories="laboratories"
      :origins="origins"
      :groups="groups"
      :suppliers="suppliers"
      :categories="categories"
      :loading="isLoadingFilters"
      :mode="isMasterMode ? 'master' : 'products'"
      :showAddButton="canCreate"
      :is-demo-tenant="isDemoTenant"
      :is-syncing-demo="isSyncingDemo"
      :is-homologating="props.isHomologating"
      :homologation-tooltip="props.homologationTooltip"
      :selection-mode="isSelectionMode"
      @clear="handleClearFilters"
      @export="handleExport"
      @add-product="handleAddProduct"
      @sort="handleSort"
      @bulk-toggle-active="handleBulkToggleActive"
      @bulk-delete="handleBulkDelete"
      @sync-demo-master="handleSyncDemoFromMaster"
      @open-normalization="emit('open-normalization')"
      @consolidate-homologate="emit('consolidate-homologate')"
      @toggle-selection-mode="handleToggleSelectionMode"
    />

    <ProductTable
      ref="productTableRef"
      :products="products"
      :loading="loading"
      :total-product="totalProduct"
      :items-per-page="itemsPerPage"
      :page="page"
      :sort-by="sortBy"
      :order-by="orderBy"
      :mode="isMasterMode ? 'master' : 'products'"
      :only-deleted="productTypeFilter === 'eliminados'"
      :categories="categories"
      :density="tableDensity"
      :search-query="searchQuery"
      :selection-mode="isSelectionMode"
      @update:options="updateTableOptions"
      @edit-product="handleEditProduct"
      @delete-product="handleDeleteProduct"
      @restore-product="handleRestoreProduct"
      @product-merged="() => { fetchProducts(); fetchKpis(); }"
      @view-stats="handleViewStats"
      @create-from-search="handleCreateFromSearch"
      @cancel-selection="isSelectionMode = false"
    />

    <ProductEditDialog
      v-model="isEditDialogVisible"
      :product="currentProduct"
      :laboratories="laboratories"
      :origins="origins"
      :suppliers="suppliers"
      :categories="categories"
      :all-products="products"
      :errors="productFormErrors"
      :is-saving="isSavingProduct"
      :is-master="isMasterMode"
      :prefill-barcode="prefillBarcode"
      :prefill-name="prefillName"
      @save="handleSaveProduct"
      @clear-errors="clearFormErrors"
      @laboratory-created="handleLaboratoryCreated"
      @edit-existing="handleEditExistingFromGate"
    />

    <ProductStatsDialog
      v-model="isStatsDialogVisible"
      :product="selectedProductForStats"
      :is-master="isMasterMode"
      :has-prev="hasPrevStatsProduct"
      :has-next="hasNextStatsProduct"
      @prev-product="handlePrevStatsProduct"
      @next-product="handleNextStatsProduct"
      @edit-product="handleEditFromStats"
      @create-order-offer="handleCreateOrderOffer"
    />
  </div>
</template>
