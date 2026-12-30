<script setup>
import AiGroupAssignmentDialog from "@/components/dialogs/AiGroupAssignmentDialog.vue";
import ProductFilters from "@/components/ProductFilters.vue";
import ProductsWithoutGroupTable from "@/components/ProductsWithoutGroupTable.vue";
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { computed, onMounted, onUnmounted, ref, watch } from "vue";
import { useRoute } from "vue-router";

const route = useRoute();
const brandingStore = useBrandingStore();

const isMasterContext = computed(
  () => Boolean(brandingStore.isLoaded && brandingStore.isMaster) || route.path.startsWith("/master")
);
const masterRequestConfig = computed(() =>
  isMasterContext.value ? { headers: { "X-Master-Catalog-Context": "1" } } : {}
);

const products = ref([]);
const totalProduct = ref(0);
const loading = ref(false);

const page = ref(1);
const itemsPerPage = ref(10);
const sortBy = ref();
const orderBy = ref();

const productWithError = ref(null);
const searchQuery = ref("");
const selectedLaboratory = ref(null);
const selectedOrigin = ref(null);
const stockStatusFilter = ref(null);
const productTypeFilter = ref(null);
const startDate = ref(null);
const endDate = ref(null);
const isStrictSearch = ref(false);

const laboratories = ref([]);
const origins = ref([]);
const groups = ref([]);

const isLoadingFilters = ref(false);
const aiDialogOpen = ref(false);
const aiLoading = ref(false);
const aiSubmitting = ref(false);
const aiProposals = ref([]);
const aiMeta = ref({
  analyzed: 0,
  matched_existing: 0,
  suggested_new: 0,
  change_requests_created: 0,
  change_requests_existing: 0,
  ai_used: false,
});

const handleUpdateProduct = async ({ id, group_id }) => {
  if (productWithError.value === id) {
    productWithError.value = null;
  }

  try {
    await axios.patch(`/products/without-group/${id}`, { group_id }, masterRequestConfig.value);
    toast.success("Se asignó el grupo al producto");
    await fetchProducts();
  } catch (err) {
    toast.error("Error al actualizar la asignación de grupo");

    if (err.response?.status === 422) {
      productWithError.value = id;
    }
  }
};

const fetchSelectOptions = async () => {
  isLoadingFilters.value = true;
  try {
    const [labResponse, originResponse, groupsResponse] = await Promise.all([
      axios.get("/laboratories", masterRequestConfig.value),
      axios.get("/origins", masterRequestConfig.value),
      axios.get("/groups/consult-all", masterRequestConfig.value),
    ]);
    laboratories.value = labResponse.data;
    origins.value = originResponse.data;
    groups.value = groupsResponse.data?.data || groupsResponse.data || [];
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
    laboratoryId: selectedLaboratory.value || undefined,
    originId: selectedOrigin.value || undefined,
    ...(stockStatusFilter.value !== null && {
      hasStock: stockStatusFilter.value,
    }),
    page: page.value,
    itemsPerPage: itemsPerPage.value,
    sortBy: sortBy.value || undefined,
    orderBy: orderBy.value || undefined,
    startDate: startDate.value || undefined,
    endDate: endDate.value || undefined,
    isStrictSearch: isStrictSearch.value || undefined,
    ...(productTypeFilter.value && { productType: productTypeFilter.value }),
  };

  try {
    const response = await axios.get("/products/without-group", {
      params,
      ...masterRequestConfig.value,
    });
    products.value = response.data.data;
    totalProduct.value = response.data.total;
  } catch (error) {
    console.error("Hubo un error al obtener los productos sin grupo:", error);
    toast.error("Error al obtener los productos sin grupo.");
  } finally {
    loading.value = false;
  }
};

let debounceTimer;

// Watcher unificado para filtros: reinicia la página a 1 y dispara fetch con debounce
watch(
  [
    searchQuery,
    selectedLaboratory,
    selectedOrigin,
    stockStatusFilter,
    productTypeFilter,
    startDate,
    endDate,
    isStrictSearch,
  ],
  () => {
    page.value = 1;
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => fetchProducts(), 300);
  }
);

// Watcher para paginación y ordenamiento directo
watch([page, itemsPerPage, sortBy, orderBy], () => {
  fetchProducts();
});

onMounted(async () => {
  // Asegurar bootstrap-config en carga directa para detectar contexto Master antes de consultar API
  if (!brandingStore.isLoaded) {
    await brandingStore.fetchSettings();
  }
  fetchSelectOptions();
  fetchProducts();
});

onUnmounted(() => clearTimeout(debounceTimer));

const updateTableOptions = (options) => {
  page.value = options.page;
  itemsPerPage.value = options.itemsPerPage;
  sortBy.value = options.sortBy[0]?.key;
  orderBy.value = options.sortBy[0]?.order;
};

const handleClearFilters = () => {
  searchQuery.value = "";
  selectedLaboratory.value = null;
  selectedOrigin.value = null;
  stockStatusFilter.value = null;
  productTypeFilter.value = null;
  startDate.value = null;
  endDate.value = null;
  isStrictSearch.value = false;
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

const handleGroupCreated = (newGroup) => {
  groups.value.push(newGroup);
  groups.value.sort((a, b) => a.name.localeCompare(b.name));
};

const runAiGroupProposal = async (useVisibleProducts = true) => {
  if (aiLoading.value) return;
  aiLoading.value = true;
  aiDialogOpen.value = true;

  try {
    const productIds = useVisibleProducts
      ? products.value.map((p) => p.id).filter(Boolean)
      : [];

    const response = await axios.post(
      "/products/without-group/ai-propose",
      {
        product_ids: productIds,
        limit: 20,
      },
      masterRequestConfig.value
    );

    aiProposals.value = Array.isArray(response.data?.data) ? response.data.data : [];
    aiMeta.value = response.data?.meta || {
      analyzed: aiProposals.value.length,
      matched_existing: 0,
      suggested_new: 0,
      change_requests_created: 0,
      change_requests_existing: 0,
      ai_used: false,
    };

    const createdRequests = aiMeta.value.change_requests_created || 0;
    if (aiProposals.value.length === 0) {
      toast.info("No se encontraron productos pendientes para analizar.");
    } else if (createdRequests > 0) {
      toast.success(`Lote analizado: ${aiProposals.value.length} productos y ${createdRequests} solicitudes de cambio creadas.`);
    } else {
      toast.success(`Lote analizado: ${aiProposals.value.length} productos listos para revisar.`);
    }
  } catch (error) {
    toast.error(
      error?.response?.data?.message || "No se pudo ejecutar la asignación de grupos con IA."
    );
  } finally {
    aiLoading.value = false;
  }
};

const handleApproveAiProposals = async (approvals) => {
  if (!Array.isArray(approvals) || approvals.length === 0 || aiSubmitting.value) return;
  aiSubmitting.value = true;

  try {
    const response = await axios.post(
      "/products/without-group/ai-approve",
      { approvals },
      masterRequestConfig.value
    );

    const result = response.data?.data || {};
    const createdGroups = Array.isArray(result.created_groups) ? result.created_groups : [];
    for (const newGroup of createdGroups) {
      if (!groups.value.some((g) => Number(g.id) === Number(newGroup.id))) {
        groups.value.push(newGroup);
      }
    }
    if (createdGroups.length > 0) {
      groups.value.sort((a, b) => a.name.localeCompare(b.name));
    }

    const approvedIds = new Set(approvals.map((item) => item.product_id));
    if ((result.failed || 0) === 0) {
      aiProposals.value = aiProposals.value.filter((p) => !approvedIds.has(p.product_id));
    }

    const summaryMsg = response.data?.message || "Propuestas aprobadas correctamente.";
    if ((result.failed || 0) > 0) {
      toast.warning(summaryMsg);
    } else {
      toast.success(summaryMsg);
    }

    await fetchProducts();

    if (aiProposals.value.length === 0) {
      aiDialogOpen.value = false;
    }
  } catch (error) {
    toast.error(
      error?.response?.data?.message || "No se pudieron aprobar las propuestas seleccionadas."
    );
  } finally {
    aiSubmitting.value = false;
  }
};
</script>

<template>
  <div>
    <VCard class="mb-4 rounded-lg border bg-surface" elevation="0">
      <VCardText class="d-flex align-center justify-space-between flex-wrap gap-3 py-3 px-4">
        <div>
          <h1 class="page-header-title text-high-emphasis mb-0">
            Productos sin grupo
          </h1>
          <div class="page-header-subtitle text-medium-emphasis tabular-cell">
            {{ totalProduct }} {{ totalProduct === 1 ? "pendiente" : "pendientes" }} de asignación de grupo
          </div>
        </div>
        <VBtn
          color="primary"
          variant="flat"
          prepend-icon="tabler-sparkles"
          class="text-none font-weight-medium"
          :loading="aiLoading"
          :disabled="loading || totalProduct === 0"
          @click="runAiGroupProposal(true)"
        >
          Asignar grupos con IA
        </VBtn>
      </VCardText>
    </VCard>

    <ProductFilters
      v-model:searchQuery="searchQuery"
      v-model:selectedLaboratory="selectedLaboratory"
      v-model:selectedOrigin="selectedOrigin"
      v-model:stockStatusFilter="stockStatusFilter"
      v-model:productTypeFilter="productTypeFilter"
      v-model:startDate="startDate"
      v-model:endDate="endDate"
      v-model:isStrictSearch="isStrictSearch"
      :laboratories="laboratories"
      :origins="origins"
      :loading="isLoadingFilters"
      mode="products"
      :show-add-button="false"
      @clear="handleClearFilters"
      @sort="handleSort"
    />

    <ProductsWithoutGroupTable
      :products="products"
      :loading="loading"
      :total-product="totalProduct"
      :items-per-page="itemsPerPage"
      :page="page"
      :product-with-error="productWithError"
      :groups="groups"
      @update:options="updateTableOptions"
      @update-product="handleUpdateProduct"
      @group-created="handleGroupCreated"
    />

    <AiGroupAssignmentDialog
      v-model="aiDialogOpen"
      :proposals="aiProposals"
      :groups="groups"
      :loading="aiLoading"
      :submitting="aiSubmitting"
      :is-master-context="isMasterContext"
      :meta="aiMeta"
      @approve="handleApproveAiProposals"
      @rerun-batch="runAiGroupProposal(false)"
    />
  </div>
</template>

<style scoped>
.page-header-title {
  font-size: 1.125rem;
  font-weight: 600;
  line-height: 1.3;
  letter-spacing: -0.01em;
}

.page-header-subtitle {
  font-size: 0.8125rem;
  line-height: 1.4;
}

.tabular-cell {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}
</style>
