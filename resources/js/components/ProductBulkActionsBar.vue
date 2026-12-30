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
      <VCard class="bulk-actions-bar px-4 py-2.5 d-flex flex-wrap align-center justify-space-between gap-2 rounded-xl elevation-10">
        <div class="d-flex align-center gap-2">
          <VChip color="primary" size="small" class="font-weight-black">{{ selectedProducts.length }}</VChip>
          <span class="text-caption font-weight-black text-high-emphasis uppercase">Seleccionados</span>
        </div>

        <div class="d-flex flex-wrap align-center gap-1.5">
          <!-- Imprimir Habladores (PDF) -->
          <VMenu v-if="canViewPrice" v-model="isBulkLabelsMenuOpen" location="top center" offset="12px">
            <template #activator="{ props: menuProps }">
              <VBtn
                v-bind="menuProps"
                color="default"
                variant="outlined"
                class="rounded-lg font-weight-medium quiet-bulk-btn"
                size="small"
                prepend-icon="tabler-printer"
                :loading="isProcessing"
              >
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
                color="secondary"
                variant="outlined"
                class="rounded-lg font-weight-bold"
                size="small"
                prepend-icon="tabler-category"
              >
                Categoría
              </VBtn>
            </template>
            <VCard class="rounded-xl border shadow-lg pa-3" min-width="240" max-height="300" style="overflow-y: auto;">
              <div class="text-xs font-weight-bold text-high-emphasis mb-2">Seleccionar Categoría:</div>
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
                color="secondary"
                variant="outlined"
                class="rounded-lg font-weight-bold"
                size="small"
                prepend-icon="tabler-flask"
              >
                {{ labels.laboratorySingular }}
              </VBtn>
            </template>
            <VCard class="rounded-xl border shadow-lg pa-3" min-width="260">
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
                color="secondary"
                variant="outlined"
                class="rounded-lg font-weight-bold"
                size="small"
                prepend-icon="tabler-hierarchy-2"
              >
                Grupo
              </VBtn>
            </template>
            <VCard class="rounded-xl border shadow-lg pa-3" min-width="260">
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
                color="warning"
                variant="tonal"
                class="rounded-lg font-weight-bold"
                size="small"
                prepend-icon="tabler-power"
              >
                E-commerce
              </VBtn>
            </template>
            <VList density="compact" class="rounded-lg">
              <VListItem prepend-icon="tabler-check" title="Activar en e-commerce" @click="executeBulkAction('set-active', true)" />
              <VListItem prepend-icon="tabler-ban" title="Desactivar en e-commerce" @click="executeBulkAction('set-active', false)" />
            </VList>
          </VMenu>

          <!-- Reglas Farmacia -->
          <VMenu v-if="canEdit && isPharmacy" v-model="isBulkPharmacyMenuOpen" location="top center" offset="12px">
            <template #activator="{ props: menuProps }">
              <VBtn
                v-bind="menuProps"
                color="default"
                variant="outlined"
                class="rounded-lg font-weight-medium quiet-bulk-btn"
                size="small"
                prepend-icon="tabler-snowflake"
              >
                Reglas
              </VBtn>
            </template>
            <VList density="compact" class="rounded-lg">
              <VListItem prepend-icon="tabler-snowflake" title="Activar cadena de frío" @click="executeBulkAction('set-cold-chain', true)" />
              <VListItem prepend-icon="tabler-snowflake-off" title="Quitar cadena de frío" @click="executeBulkAction('set-cold-chain', false)" />
              <VDivider class="my-1" />
              <VListItem prepend-icon="tabler-discount-off" title="Excluir de promos" @click="executeBulkAction('set-exclude-promotions', true)" />
              <VListItem prepend-icon="tabler-discount" title="Permitir en promos" @click="executeBulkAction('set-exclude-promotions', false)" />
            </VList>
          </VMenu>

          <!-- Reglas Restaurante -->
          <template v-if="canEdit && isRestaurant">
            <VMenu v-model="isBulkRestaurantTypeMenuOpen" location="top center" offset="12px">
              <template #activator="{ props: menuProps }">
                <VBtn
                  v-bind="menuProps"
                  color="default"
                  variant="outlined"
                  class="rounded-lg font-weight-medium quiet-bulk-btn"
                  size="small"
                  prepend-icon="tabler-tags"
                >
                  Tipo de ítem
                </VBtn>
              </template>
              <VList density="compact" class="rounded-lg">
                <VListItem prepend-icon="tabler-chef-hat" title="Marcar como insumo (no PVP)" @click="executeBulkAction('set-no-pvp', true)" />
                <VListItem prepend-icon="tabler-currency-dollar" title="Marcar como PVP" @click="executeBulkAction('set-no-pvp', false)" />
              </VList>
            </VMenu>

            <VMenu v-model="isBulkColdChainMenuOpen" location="top center" offset="12px">
              <template #activator="{ props: menuProps }">
                <VBtn
                  v-bind="menuProps"
                  color="default"
                  variant="outlined"
                  class="rounded-lg font-weight-medium quiet-bulk-btn"
                  size="small"
                  prepend-icon="tabler-snowflake"
                >
                  Refrigerado
                </VBtn>
              </template>
              <VList density="compact" class="rounded-lg">
                <VListItem prepend-icon="tabler-snowflake" title="Refrigerado: sí" @click="executeBulkAction('set-cold-chain', true)" />
                <VListItem prepend-icon="tabler-snowflake-off" title="Refrigerado: no" @click="executeBulkAction('set-cold-chain', false)" />
              </VList>
            </VMenu>
          </template>

          <!-- Reglas Minimarket -->
          <VMenu v-if="canEdit && isMiniMarket" v-model="isBulkColdChainMenuOpen" location="top center" offset="12px">
            <template #activator="{ props: menuProps }">
              <VBtn
                v-bind="menuProps"
                color="default"
                variant="outlined"
                class="rounded-lg font-weight-medium quiet-bulk-btn"
                size="small"
                prepend-icon="tabler-snowflake"
              >
                Refrigerado / nevera
              </VBtn>
            </template>
            <VList density="compact" class="rounded-lg">
              <VListItem prepend-icon="tabler-snowflake" title="Refrigerado / nevera: sí" @click="executeBulkAction('set-cold-chain', true)" />
              <VListItem prepend-icon="tabler-snowflake-off" title="Refrigerado / nevera: no" @click="executeBulkAction('set-cold-chain', false)" />
            </VList>
          </VMenu>

          <VDivider v-if="canDelete" vertical class="mx-1 border-opacity-20" />

          <!-- Eliminar Masivo -->
          <VBtn
            v-if="canDelete"
            color="error"
            variant="tonal"
            class="rounded-lg font-weight-semibold"
            size="small"
            prepend-icon="tabler-trash"
            @click="emit('delete-selected')"
          >
            Eliminar
          </VBtn>

          <VDivider vertical class="mx-1 border-opacity-20" />

          <!-- Deseleccionar Todo -->
          <VBtn
            icon="tabler-x"
            variant="text"
            density="compact"
            color="secondary"
            @click="emit('clear-selection')"
          />
        </div>
      </VCard>
    </div>
  </Transition>
</template>

<style scoped>
.bulk-actions-wrapper {
  position: fixed;
  bottom: 20px;
  right: 24px;
  left: auto;
  z-index: 1000;
  width: auto;
  max-width: calc(100vw - 296px);
  padding: 0;
}

@media (max-width: 1279px) {
  .bulk-actions-wrapper {
    left: 50%;
    right: auto;
    transform: translateX(-50%);
    width: 100%;
    max-width: 96vw;
    padding: 0 12px;
  }
}

.bulk-actions-bar {
  background: rgba(var(--v-theme-surface), 0.96) !important;
  backdrop-filter: blur(12px) saturate(190%);
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.quiet-bulk-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)) !important;
}

.fade-slide-enter-active,
.fade-slide-leave-active {
  transition: all 0.3s ease;
}

.fade-slide-enter-from,
.fade-slide-leave-to {
  opacity: 0;
  transform: translate(-50%, 30px);
}
</style>
