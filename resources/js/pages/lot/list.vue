<script setup>
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import Swal from "sweetalert2";
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from "vue";
import ProductLotsFilters from "@/components/ProductsLotsFilters.vue";
import ProductLotsTable from "@/components/ProductsLotsTable.vue";
import ProductLotsFlatTable from "@/components/ProductLotsFlatTable.vue";
import ProductLotCreateDialog from "@/components/dialogs/ProductLotDialog.vue";
import LotDistributionModal from "@/components/dialogs/LotDistributionModal.vue";
import { useAuthStore } from "@/stores/auth";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductPermissions } from "@/composables/useProductPermissions";

const viewMode = ref("grouped");
const products = ref([]);
const totalProducts = ref(0);
const flatLots = ref([]);
const totalFlatLots = ref(0);
const loading = ref(false);
const exportLoading = ref(false);
const page = ref(1);
const itemsPerPage = ref(10);
const sortBy = ref("name");
const orderBy = ref("asc");

const searchQuery = ref("");
const selectedLaboratory = ref(null);
const selectedOrigin = ref(null);
const stockStatusFilter = ref(null);
const startDate = ref(null);
const endDate = ref(null);

const laboratories = ref([]);
const origins = ref([]);
const locations = ref([]);
const isLoadingFilters = ref(false);

const isDistributionModalVisible = ref(false);
const isCreateDialogVisible = ref(false);
const availableSuppliers = ref([]);
const preselectedProductForLot = ref(null);
const currentProductForDistribution = ref(null);
const isLoadingDialogData = ref(false);

const isStrictSearch = ref(false);
const hasFetchedInitial = ref(false);

const { isAdmin } = useAuthStore();
const brandingStore = useBrandingStore();
const { canCreate, canEdit, canDelete } = useProductPermissions();
const canAddLot = computed(() => canCreate.value || canEdit.value);
const canCleanZeroLots = computed(() => canDelete.value || isAdmin);

const fetchSelectOptions = async () => {
  isLoadingFilters.value = true;
  try {
    const [labResponse, originResponse, locationResponse] = await Promise.all([
      axios.get("/laboratories"),
      axios.get("/origins"),
      axios.get("/locations"),
    ]);
    laboratories.value = labResponse.data;
    origins.value = originResponse.data;
    locations.value = locationResponse.data.data || locationResponse.data;
  } catch (error) {
    console.error("Error al cargar opciones de los selects:", error);
    toast.error("No se pudieron cargar los filtros.");
  } finally {
    isLoadingFilters.value = false;
  }
};

const fetchProducts = async () => {
  loading.value = true;
  const params = {
    q: searchQuery.value || undefined,
    include_lot_search: 1,
    lightweight: 1,
    laboratoryId: selectedLaboratory.value || undefined,
    originId: selectedOrigin.value || undefined,
    ...(stockStatusFilter.value !== null && {
      hasStock: stockStatusFilter.value,
    }),
    startDate: startDate.value || undefined,
    endDate: endDate.value || undefined,
    page: page.value,
    itemsPerPage: itemsPerPage.value,
    sortBy: sortBy.value,
    orderBy: orderBy.value,
    isStrictSearch: isStrictSearch.value,
  };

  try {
    const response = await axios.get("/products", { params });
    if (response.data) {
      products.value = response.data.data || [];
      totalProducts.value = response.data.total || 0;
    }
  } catch (error) {
    console.error("Error al obtener los productos:", error);
    toast.error("No se pudieron cargar los productos.");
  } finally {
    loading.value = false;
  }
};

const fetchFlatLots = async () => {
  loading.value = true;
  const params = {
    search: searchQuery.value || undefined,
    lightweight: 1,
    laboratoryId: selectedLaboratory.value || undefined,
    originId: selectedOrigin.value || undefined,
    ...(stockStatusFilter.value !== null && {
      hasStock: stockStatusFilter.value,
    }),
    startDate: startDate.value || undefined,
    endDate: endDate.value || undefined,
    page: page.value,
    itemsPerPage: itemsPerPage.value,
    sortBy: sortBy.value || "expiration_date",
    orderBy: orderBy.value || "asc",
    isStrictSearch: isStrictSearch.value,
  };

  try {
    const response = await axios.get("/product-lots", { params });
    const payload = response.data?.data;
    if (payload) {
      flatLots.value = payload.data || [];
      totalFlatLots.value = payload.total || 0;
    }
  } catch (error) {
    console.error("Error al obtener los lotes FEFO:", error);
    toast.error("No se pudieron cargar los lotes.");
  } finally {
    loading.value = false;
  }
};

const fetchCurrentView = () => {
  if (viewMode.value === "fefo") {
    return fetchFlatLots();
  }
  return fetchProducts();
};

let debounceTimer;
watch(
  [
    page,
    itemsPerPage,
    sortBy,
    orderBy,
    searchQuery,
    selectedLaboratory,
    selectedOrigin,
    stockStatusFilter,
    startDate,
    endDate,
    isStrictSearch,
  ],
  () => {
    if (!hasFetchedInitial.value) return;
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => fetchCurrentView(), 300);
  },
  { deep: true }
);

watch(viewMode, (newMode) => {
  page.value = 1;
  if (newMode === "fefo") {
    sortBy.value = "expiration_date";
    orderBy.value = "asc";
  } else {
    sortBy.value = "name";
    orderBy.value = "asc";
  }
  if (hasFetchedInitial.value) {
    clearTimeout(debounceTimer);
    fetchCurrentView();
  }
});

watch(
  [searchQuery, selectedLaboratory, selectedOrigin, stockStatusFilter, startDate, endDate],
  () => {
    page.value = 1;
  }
);

onMounted(() => {
  fetchSelectOptions();
  // Esperar un tick para que VDataTableServer emita update:options; si no lo hiciera, disparar carga inicial
  nextTick(() => {
    if (!hasFetchedInitial.value) {
      hasFetchedInitial.value = true;
      clearTimeout(debounceTimer);
      fetchCurrentView();
    }
  });
});

onUnmounted(() => clearTimeout(debounceTimer));

const updateTableOptions = (options) => {
  page.value = options.page;
  itemsPerPage.value = options.itemsPerPage;
  if (options.sortBy?.length > 0) {
    sortBy.value = options.sortBy[0].key || (viewMode.value === "fefo" ? "expiration_date" : "name");
    orderBy.value = options.sortBy[0].order || "asc";
  }

  if (!hasFetchedInitial.value) {
    hasFetchedInitial.value = true;
    clearTimeout(debounceTimer);
    fetchCurrentView();
  }
};

const handleSort = (sortOptions) => {
  sortBy.value = sortOptions.key;
  orderBy.value = sortOptions.order;
};
const ensureSuppliersLoaded = async () => {
  if (availableSuppliers.value.length > 0) return;
  const suppliersResponse = await axios.get("/available-suppliers");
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
    fetchCurrentView();
  } catch (error) {
    console.error("Error al crear el lote:", error);
    const errorMessage = error.response?.data?.message || "No se pudo crear el lote.";
    toast.error(errorMessage);
  } finally {
    isLoadingDialogData.value = false;
  }
};

const handleClearFilters = () => {
  searchQuery.value = "";
  selectedLaboratory.value = null;
  selectedOrigin.value = null;
  stockStatusFilter.value = null;
  startDate.value = null;
  endDate.value = null;
  isStrictSearch.value = false;
};

const handleAdjustLots = async (product) => {
  // Si el producto tiene stock calculado en 0, abrir alta de lote preseleccionado para evitar bloqueo por diferencia 0
  if (Number(product?.stock_calculado || 0) === 0) {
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
    fetchCurrentView();
  } catch (error) {
    console.error("Error al actualizar lotes:", error);
    const errorMessage = error.response?.data?.message || "Error al actualizar los lotes.";
    toast.error(errorMessage);
  }
};

const handleCleanZeroQuantity = async () => {
  const result = await Swal.fire({
    title: "¿Estás seguro?",
    text: "Se eliminarán todos los lotes que tienen cantidad 0. Esta acción no se puede deshacer.",
    icon: "warning",
    showCancelButton: true,
    cancelButtonText: "Cancelar",
    confirmButtonText: "Eliminar",
    reverseButtons: true,
    confirmButtonColor: "#d33",
    didOpen: () => {
      const actions = Swal.getActions();
      const confirmButton = Swal.getConfirmButton();
      const cancelButton = Swal.getCancelButton();

      actions.style.display = "flex";
      actions.style.gap = "10px";
      actions.style.width = "100%";
      actions.style.padding = "0 20px";

      confirmButton.style.flex = "1";
      confirmButton.style.width = "50%";

      cancelButton.style.flex = "1";
      cancelButton.style.width = "50%";
    },
  });

  if (result.isConfirmed) {
    try {
      const response = await axios.delete("/product-lots/clean-zero-quantity");
      toast.success(response.data.message || "Lotes eliminados con éxito.");
      fetchCurrentView();
    } catch (error) {
      console.error("Error al eliminar lotes:", error);
      const errorMessage =
        error.response?.data?.message || "No se pudieron eliminar los lotes.";
      toast.error(errorMessage);
    }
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
    const totalLotStock = productLots.reduce((acc, item) => acc + Number(item.quantity || 0), 0);

    await handleAdjustLots({
      ...product,
      laboratory: lot.product?.laboratory || null,
      lots: productLots,
      stock_calculado: totalLotStock,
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
      laboratoryId: selectedLaboratory.value || undefined,
      originId: selectedOrigin.value || undefined,
      ...(stockStatusFilter.value !== null && {
        hasStock: stockStatusFilter.value,
      }),
      startDate: startDate.value || undefined,
      endDate: endDate.value || undefined,
      isStrictSearch: isStrictSearch.value,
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
    const dateStr = new Date().toISOString().slice(0, 10);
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
      :laboratories="laboratories"
      :origins="origins"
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
      empty-title="Sin productos encontrados"
      empty-message="No hay productos que coincidan con los filtros seleccionados."
      @update:options="updateTableOptions"
      @adjust-lots="handleAdjustLots"
    />

    <ProductLotsFlatTable
      v-else
      :lots="flatLots"
      :total-lots="totalFlatLots"
      :loading="loading"
      :items-per-page="itemsPerPage"
      :page="page"
      empty-title="Sin lotes encontrados"
      empty-message="No hay lotes que coincidan con los filtros seleccionados."
      @update:options="updateTableOptions"
      @adjust-lot="handleAdjustLotFromFlat"
    />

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
      :product-name="currentProductForDistribution?.name || ''"
      :product-id="currentProductForDistribution?.id || ''"
      :laboratory="currentProductForDistribution?.laboratory?.name || brandingStore.labels.noLabFallback"
      :lots="currentProductForDistribution?.lots || []"
      :target-quantity="currentProductForDistribution?.stock_calculado || 0"
      :locations="locations"
      mode="adjustment"
      @save="handleSaveLots"
    />
  </div>
</template>
