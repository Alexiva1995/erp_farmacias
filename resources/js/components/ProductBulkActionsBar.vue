<script setup>
import { computed, ref } from "vue";
import { storeToRefs } from "pinia";
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductCatalogStore } from "@/stores/useProductCatalogStore";
import { useProductPermissions } from "@/composables/useProductPermissions";

const { canEdit, canDelete, canViewPrice } = useProductPermissions();
const brandingStore = useBrandingStore();
const catalogStore = useProductCatalogStore();
const { laboratories, groups } = storeToRefs(catalogStore);
const { isPharmacy, isRestaurant, isMiniMarket, isSaasAdmin, labels } = storeToRefs(brandingStore);

const props = defineProps({
  selectedProducts: {
    type: Array,
    required: true,
  },
  products: {
    type: Array,
    default: () => [],
  },
  categories: {
    type: Array,
    default: () => [],
  },
});

const emit = defineEmits([
  "change-category",
  "delete-selected",
  "clear-selection",
]);

const isBulkCategoryMenuOpen = ref(false);
const isBulkLabMenuOpen = ref(false);
const isBulkGroupMenuOpen = ref(false);
const isBulkActiveMenuOpen = ref(false);
const isBulkPharmacyMenuOpen = ref(false);
const isBulkRestaurantTypeMenuOpen = ref(false);
const isBulkColdChainMenuOpen = ref(false);
const isBulkLabelsMenuOpen = ref(false);
const isProcessing = ref(false);

const labSearch = ref("");
const groupSearch = ref("");

const filteredLabs = computed(() => {
  const q = labSearch.value.trim().toLowerCase();
  const list = laboratories.value || [];
  return q ? list.filter((l) => l.name?.toLowerCase().includes(q)).slice(0, 40) : list.slice(0, 40);
});

const filteredGroups = computed(() => {
  const q = groupSearch.value.trim().toLowerCase();
  const list = groups.value || [];
  return q ? list.filter((g) => g.name?.toLowerCase().includes(q)).slice(0, 40) : list.slice(0, 40);
});

const notifyRefresh = () => {
  if (typeof window !== "undefined") {
    window.dispatchEvent(new CustomEvent("products:refresh"));
  }
};

const handleCategoryClick = (categoryId) => {
  emit("change-category", categoryId);
  isBulkCategoryMenuOpen.value = false;
};

const executeBulkAction = async (action, value = null) => {
  if (!props.selectedProducts.length || isProcessing.value) return;
  isProcessing.value = true;
  try {
    const { data } = await axios.post("/products/bulk-actions", {
      ids: props.selectedProducts,
      action,
      value,
    });
    toast.success(data?.message || "Acción masiva aplicada.");
    isBulkLabMenuOpen.value = false;
    isBulkGroupMenuOpen.value = false;
    isBulkActiveMenuOpen.value = false;
    isBulkPharmacyMenuOpen.value = false;
    isBulkRestaurantTypeMenuOpen.value = false;
    isBulkColdChainMenuOpen.value = false;
    emit("clear-selection");
    notifyRefresh();
  } catch (error) {
    toast.error(error?.response?.data?.message || "No se pudo aplicar la acción masiva.");
  } finally {
    isProcessing.value = false;
  }
};

const printShelfLabels = async (format) => {
  if (!props.selectedProducts.length || isProcessing.value) return;

  const selectedItems = props.products.filter((p) => props.selectedProducts.includes(p.id));
  let targetIds = props.selectedProducts;
  if (selectedItems.length > 0) {
    const pvpItems = selectedItems.filter((p) => !p.no_pvp);
    if (pvpItems.length === 0) {
      toast.warning("Los insumos marcados como NO PVP no tienen precio de venta para habladores.");
      isBulkLabelsMenuOpen.value = false;
      return;
    }
    targetIds = pvpItems.map((p) => p.id);
  }

  isProcessing.value = true;
  isBulkLabelsMenuOpen.value = false;
  try {
    const response = await axios.post(
      "/products/shelf-labels",
      {
        product_ids: targetIds,
        format,
      },
      { responseType: "blob" }
    );
    const url = window.URL.createObjectURL(new Blob([response.data], { type: "application/pdf" }));
    window.open(url, "_blank");
    setTimeout(() => window.URL.revokeObjectURL(url), 15000);
  } catch (error) {
    let errorMessage = error?.response?.data?.message;
    if (!errorMessage && error?.response?.data instanceof Blob) {
      try {
        const text = await error.response.data.text();
        errorMessage = JSON.parse(text)?.message;
      } catch (_) {}
    }
    toast.error(errorMessage || "Error al generar habladores PDF.");
  } finally {
    isProcessing.value = false;
  }
};
</script>

<template>
  <Transition name="fade-slide">
    <div v-if="selectedProducts.length > 0 && (canEdit || canDelete || canViewPrice)" class="bulk-actions-wrapper">
      <div class="bulk-actions-bar d-flex align-center">
        <!-- Izquierda: contador compacto -->
        <div class="d-flex align-center gap-2 flex-shrink-0 pe-3">
          <VChip
            color="primary"
            variant="tonal"
            size="small"
            class="font-weight-semibold tabular-count"
          >
            {{ selectedProducts.length }}
          </VChip>
          <span class="dock-counter-label text-high-emphasis text-no-wrap">
            seleccionados
          </span>
        </div>

        <div class="dock-divider flex-shrink-0" />

        <!-- Centro: acciones masivas unificadas -->
        <div class="dock-actions-scroll d-flex align-center gap-1 px-2">
          <!-- Imprimir Habladores (PDF) -->
          <VMenu v-if="canViewPrice" v-model="isBulkLabelsMenuOpen" location="top center" offset="12px">
            <template #activator="{ props: menuProps }">
              <VBtn
                v-bind="menuProps"
                variant="text"
                size="small"
                class="dock-action-btn text-none"
                :loading="isProcessing"
              >
                <VIcon icon="tabler-printer" size="16" class="me-1.5" />
                Habladores
              </VBtn>
            </template>
            <VList density="compact" class="rounded-lg">
              <VListItem prepend-icon="tabler-file-text" title="Hoja Carta (3 col.)" @click="printShelfLabels('letter')" />
              <VListItem prepend-icon="tabler-receipt" title="Térmico 80mm" @click="printShelfLabels('thermal')" />
            </VList>
          </VMenu>

          <!-- Cambiar Categoría -->
          <VMenu v-if="canEdit" v-model="isBulkCategoryMenuOpen" :close-on-content-click="false" location="top center" offset="12px">
            <template #activator="{ props: menuProps }">
              <VBtn
                v-bind="menuProps"
                variant="text"
                size="small"
                class="dock-action-btn text-none"
              >
                <VIcon icon="tabler-category" size="16" class="me-1.5" />
                Categoría
              </VBtn>
            </template>
            <VCard class="rounded-lg border pa-3" min-width="240" max-height="300" style="overflow-y: auto;">
              <div class="text-caption font-weight-semibold text-high-emphasis mb-2">Seleccionar categoría</div>
              <VList density="compact">
                <VListItem
                  v-for="cat in categories"
                  :key="cat.id"
                  :title="cat.name"
                  class="rounded-lg"
                  @click="handleCategoryClick(cat.id)"
                />
              </VList>
            </VCard>
          </VMenu>

          <!-- Cambiar Laboratorio / Marca -->
          <VMenu v-if="canEdit && !isSaasAdmin" v-model="isBulkLabMenuOpen" :close-on-content-click="false" location="top center" offset="12px">
            <template #activator="{ props: menuProps }">
              <VBtn
                v-bind="menuProps"
                variant="text"
                size="small"
                class="dock-action-btn text-none"
              >
                <VIcon icon="tabler-flask" size="16" class="me-1.5" />
                {{ labels.laboratorySingular }}
              </VBtn>
            </template>
            <VCard class="rounded-lg border pa-3" min-width="260">
              <VTextField
                v-model="labSearch"
                placeholder="Buscar..."
                density="compact"
                variant="outlined"
                hide-details
                class="mb-2"
              />
              <VList density="compact" max-height="220" style="overflow-y: auto;">
                <VListItem
                  v-for="lab in filteredLabs"
                  :key="lab.id"
                  :title="lab.name"
                  class="rounded-lg"
                  @click="executeBulkAction('change-laboratory', lab.id)"
                />
              </VList>
            </VCard>
          </VMenu>

          <!-- Asignar Grupo -->
          <VMenu v-if="canEdit && !isSaasAdmin && brandingStore.settings?.enable_groups !== false" v-model="isBulkGroupMenuOpen" :close-on-content-click="false" location="top center" offset="12px">
            <template #activator="{ props: menuProps }">
              <VBtn
                v-bind="menuProps"
                variant="text"
                size="small"
                class="dock-action-btn text-none"
              >
                <VIcon icon="tabler-hierarchy-2" size="16" class="me-1.5" />
                Grupo
              </VBtn>
            </template>
            <VCard class="rounded-lg border pa-3" min-width="260">
              <VTextField
                v-model="groupSearch"
                placeholder="Buscar grupo..."
                density="compact"
                variant="outlined"
                hide-details
                class="mb-2"
              />
              <VList density="compact" max-height="220" style="overflow-y: auto;">
                <VListItem
                  title="Desasignar grupo"
                  prepend-icon="tabler-link-off"
                  class="rounded-lg text-error"
                  @click="executeBulkAction('change-group', null)"
                />
                <VListItem
                  v-for="grp in filteredGroups"
                  :key="grp.id"
                  :title="grp.name"
                  class="rounded-lg"
                  @click="executeBulkAction('change-group', grp.id)"
                />
              </VList>
            </VCard>
          </VMenu>

          <!-- E-commerce Activar / Desactivar -->
          <VMenu v-if="canEdit && brandingStore.settings?.enable_ecommerce_toggle !== false" v-model="isBulkActiveMenuOpen" location="top center" offset="12px">
            <template #activator="{ props: menuProps }">
              <VBtn
                v-bind="menuProps"
                variant="text"
                size="small"
                class="dock-action-btn text-none"
              >
                <VIcon icon="tabler-power" size="16" class="me-1.5" />
                E-commerce
              </VBtn>
            </template>
            <VList density="compact" class="rounded-lg">
              <VListItem prepend-icon="tabler-check" title="Activar en e-commerce" @click="executeBulkAction('set-active', true)" />
              <VListItem prepend-icon="tabler-ban" title="Desactivar en e-commerce" @click="executeBulkAction('set-active', false)" />
            </VList>
          </VMenu>

          <!-- Reglas agrupadas en menú Más (baja frecuencia) -->
          <VMenu v-if="canEdit && (isPharmacy || isRestaurant || isMiniMarket)" v-model="isBulkPharmacyMenuOpen" location="top center" offset="12px">
            <template #activator="{ props: menuProps }">
              <VBtn
                v-bind="menuProps"
                variant="text"
                size="small"
                class="dock-action-btn text-none"
              >
                <VIcon icon="tabler-dots" size="16" class="me-1" />
                Más
              </VBtn>
            </template>
            <VList density="compact" class="rounded-lg">
              <template v-if="isPharmacy">
                <VListItem prepend-icon="tabler-snowflake" title="Activar cadena de frío" @click="executeBulkAction('set-cold-chain', true)" />
                <VListItem prepend-icon="tabler-snowflake-off" title="Quitar cadena de frío" @click="executeBulkAction('set-cold-chain', false)" />
                <VDivider class="my-1" />
                <VListItem prepend-icon="tabler-discount-off" title="Excluir de promos" @click="executeBulkAction('set-exclude-promotions', true)" />
                <VListItem prepend-icon="tabler-discount" title="Permitir en promos" @click="executeBulkAction('set-exclude-promotions', false)" />
              </template>
              <template v-else-if="isRestaurant">
                <VListItem prepend-icon="tabler-chef-hat" title="Marcar como insumo (no PVP)" @click="executeBulkAction('set-no-pvp', true)" />
                <VListItem prepend-icon="tabler-currency-dollar" title="Marcar como PVP" @click="executeBulkAction('set-no-pvp', false)" />
                <VDivider class="my-1" />
                <VListItem prepend-icon="tabler-snowflake" title="Refrigerado: sí" @click="executeBulkAction('set-cold-chain', true)" />
                <VListItem prepend-icon="tabler-snowflake-off" title="Refrigerado: no" @click="executeBulkAction('set-cold-chain', false)" />
              </template>
              <template v-else-if="isMiniMarket">
                <VListItem prepend-icon="tabler-snowflake" title="Refrigerado / nevera: sí" @click="executeBulkAction('set-cold-chain', true)" />
                <VListItem prepend-icon="tabler-snowflake-off" title="Refrigerado / nevera: no" @click="executeBulkAction('set-cold-chain', false)" />
              </template>
            </VList>
          </VMenu>
        </div>

        <div class="dock-divider flex-shrink-0" />

        <!-- Derecha: acción destructiva + limpiar selección -->
        <div class="d-flex align-center gap-1.5 flex-shrink-0 ps-2">
          <VBtn
            v-if="canDelete"
            color="error"
            variant="tonal"
            size="small"
            class="rounded-lg font-weight-semibold text-none"
            @click="emit('delete-selected')"
          >
            <VIcon icon="tabler-trash" size="16" class="me-1" />
            Eliminar
          </VBtn>

          <VBtn
            icon="tabler-x"
            variant="text"
            size="small"
            density="comfortable"
            class="dock-close-btn"
            @click="emit('clear-selection')"
          >
            <VIcon icon="tabler-x" size="18" />
            <VTooltip activator="parent" location="top">
              Limpiar selección
            </VTooltip>
          </VBtn>
        </div>
      </div>
    </div>
  </Transition>
</template>

<style scoped>
.bulk-actions-wrapper {
  position: fixed;
  bottom: 20px;
  left: 50%;
  transform: translateX(-50%);
  z-index: 2000;
  max-width: calc(100vw - 32px);
}

.bulk-actions-bar {
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 14px;
  padding: 8px 12px 8px 14px;
  box-shadow: 0 12px 32px rgba(var(--v-shadow-key-umbra-color), 0.16), 0 2px 6px rgba(var(--v-shadow-key-umbra-color), 0.08);
  max-width: 100%;
}

.dock-actions-scroll {
  overflow-x: auto;
  scrollbar-width: none;
}

.dock-actions-scroll::-webkit-scrollbar {
  display: none;
}

.tabular-count {
  font-variant-numeric: tabular-nums;
}

.dock-counter-label {
  font-size: 13px;
  font-weight: 500;
}

.dock-divider {
  inline-size: 1px;
  block-size: 22px;
  background-color: rgba(var(--v-border-color), var(--v-border-opacity));
}

.dock-action-btn {
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)) !important;
  font-weight: 500;
  border-radius: 8px;
  white-space: nowrap;
}

.dock-action-btn:hover {
  background-color: rgba(var(--v-theme-on-surface), 0.06) !important;
}

.dock-close-btn {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
}

.fade-slide-enter-active,
.fade-slide-leave-active {
  transition: opacity 0.22s ease, transform 0.22s ease;
}

.fade-slide-enter-from,
.fade-slide-leave-to {
  opacity: 0;
  transform: translate(-50%, 24px);
}
</style>
