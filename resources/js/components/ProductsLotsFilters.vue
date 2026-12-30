<script setup>
// Filtros Lotes de Productos (Inventario)
import AppFilterBase from "@/components/AppFilterBase.vue";
import { useAuthStore } from "@/stores/auth";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductFormatting } from "@/composables/useProductFormatting";
import { useProductPermissions } from "@/composables/useProductPermissions";
import { storeToRefs } from "pinia";
import { computed, ref, watch } from "vue";

// defineProps and defineEmits code unchanged...
// ... (rest of props) ...


const props = defineProps({
  searchQuery:        { type: String,  required: true },
  itemsPerPage:       { type: Number,  required: true },
  selectedLaboratory: [Number, String, null],
  selectedOrigin:     [Number, String, null],
  stockStatusFilter:  [Boolean, null],
  startDate:          [String, null],
  endDate:            [String, null],
  laboratories:       { type: Array,   default: () => [] },
  origins:            { type: Array,   default: () => [] },
  loading:            { type: Boolean, default: false },
  addLotLoading:      { type: Boolean, default: false },
  isStrictSearch:     Boolean,
  isAdmin:            { type: Boolean, default: false },
  showAdd:            { type: Boolean, default: true },
  showCleanZero:      { type: Boolean, default: true },
  viewMode:           { type: String,  default: "grouped" },
  tableDensity:       { type: String,  default: "compact" },
  exportLoading:      { type: Boolean, default: false },
  subRecipesFilter:   { type: String,  default: "exclude" },
  statusFilter:       { type: String,  default: null },
  selectedLocation:   { type: [Number, String], default: null },
  requiresColdChain:  { type: Boolean, default: false },
  psychotropic:       { type: Boolean, default: false },
  locations:          { type: Array,   default: () => [] },
  sortBy:             { type: String,  default: null },
  orderBy:            { type: String,  default: null },
  allowSavedSort:     { type: Boolean, default: true },
});

const emit = defineEmits([
  "update:searchQuery",
  "update:itemsPerPage",
  "update:selectedLaboratory",
  "update:selectedOrigin",
  "update:stockStatusFilter",
  "update:startDate",
  "update:endDate",
  "update:isStrictSearch",
  "update:viewMode",
  "update:tableDensity",
  "update:subRecipesFilter",
  "update:statusFilter",
  "update:selectedLocation",
  "update:requiresColdChain",
  "update:psychotropic",
  "clear",
  "add-lot",
  "sort",
  "clean-zero-quantity",
  "export",
]);

const stockOptions = [
  { title: "Con Stock", value: true  },
  { title: "Sin Stock", value: false },
];

const statusOptions = [
  { title: "Disponible", value: "available" },
  { title: "Cuarentena", value: "quarantine" },
  { title: "Retirado", value: "recalled" },
  { title: "Vencido", value: "expired" },
  { title: "Activos vigentes", value: "active" },
  { title: "Bloqueados (Cuarentena/Retirado)", value: "blocked" },
  { title: "Vencidos con stock (fecha superada)", value: "expired_date" },
];

const subRecipeOptions = [
  { title: "Solo Insumos", value: "exclude" },
  { title: "Solo Sub-recetas / Preparaciones", value: "only" },
  { title: "Todos", value: "all" },
];

const sortOptions = [
  { title: "Más Recientes",   icon: "tabler-calendar-plus",           key: "created_at",      order: "desc" },
  { title: "Más Antiguos",    icon: "tabler-calendar-minus",          key: "created_at",      order: "asc"  },
  { title: "Mayor Cantidad",  icon: "tabler-arrow-up",                key: "quantity",        order: "desc" },
  { title: "Menor Cantidad",  icon: "tabler-arrow-down",              key: "quantity",        order: "asc"  },
  { title: "Pronto a Vencer", icon: "tabler-calendar-time",           key: "expiration_date", order: "asc"  },
  { title: "Producto A-Z",    icon: "tabler-sort-ascending-letters",  key: "product.name",    order: "asc"  },
  { title: "Producto Z-A",    icon: "tabler-sort-descending-letters", key: "product.name",    order: "desc" },
];

const authStore = useAuthStore();
const brandingStore = useBrandingStore();
const { isPharmacy, isRestaurant, isMiniMarket, labels } = storeToRefs(brandingStore);
const { showExpirations, showLocations } = useProductFormatting();
const { canCreate, canEdit, canDelete, canExport } = useProductPermissions();
const currentUser = computed(() => authStore.user);
const lastLoadedStorageKey = ref(null);

// Normaliza las llaves de ordenamiento de cada vista a las opciones del menú
const SORT_KEY_ALIASES = {
  name: "product.name",
  stock_calculado: "quantity",
  next_expiration: "expiration_date",
};

// Orden real controlado por el padre para que el menú siempre lo refleje
const activeSort = computed(() => {
  if (!props.sortBy) return null;

  return {
    key: SORT_KEY_ALIASES[props.sortBy] || props.sortBy,
    order: props.orderBy || "asc",
  };
});

const locationOptions = computed(() => [
  { id: "without_location", name: "Sin ubicación" },
  ...props.locations,
]);

const showLocationFilter = computed(() => showLocations.value && !isMiniMarket.value);
const showColdChainFilter = computed(() => isPharmacy.value || isRestaurant.value);

const getStorageKey = () => `product_lots_sort_filter_user_${currentUser.value?.id || "anonymous"}`;

const loadSavedSort = () => {
  // Si la URL ya define un orden, tiene prioridad sobre localStorage
  if (!props.allowSavedSort) return;

  const storageKey = getStorageKey();
  if (lastLoadedStorageKey.value === storageKey) return;
  lastLoadedStorageKey.value = storageKey;

  try {
    const saved = localStorage.getItem(storageKey);
    if (saved) {
      const parsedSort = JSON.parse(saved);
      const isValidSort = sortOptions.find(opt => opt.key === parsedSort.key && opt.order === parsedSort.order);
      if (isValidSort) {
        emit("sort", parsedSort);
      }
    }
  } catch (error) {
    console.error("Error al cargar el filtro guardado:", error);
  }
};

const saveSortFilter = (sortFilter) => {
  try {
    localStorage.setItem(getStorageKey(), JSON.stringify(sortFilter));
  } catch (error) {
    console.error("Error al guardar el filtro:", error);
  }
};

const handleSortClick = (sortFilter) => {
  if(sortFilter.key !== undefined) saveSortFilter(sortFilter);
  else { try { localStorage.removeItem(getStorageKey()); } catch(e){} }
  emit("sort", sortFilter);
};

// Alterna densidad compacta y cómoda de la tabla
const toggleDensity = () => {
  const next = props.tableDensity === "compact" ? "comfortable" : "compact";
  emit("update:tableDensity", next);
};

const setViewMode = (mode) => {
  if (props.viewMode === mode) return;
  emit("update:viewMode", mode);
};

watch(() => currentUser.value?.id, () => { loadSavedSort(); }, { immediate: true });

const hasAdvancedFilters = computed(() => {
  return !!(
    props.selectedLaboratory ||
    (isPharmacy.value && props.selectedOrigin) ||
    props.stockStatusFilter !== null ||
    !!props.statusFilter ||
    (showLocationFilter.value && !!props.selectedLocation) ||
    (showColdChainFilter.value && props.requiresColdChain) ||
    (isPharmacy.value && props.psychotropic) ||
    (isRestaurant.value && Boolean(brandingStore.settings?.enable_sub_recipes) && props.subRecipesFilter !== "exclude") ||
    (showExpirations.value && (props.startDate || props.endDate))
  );
});
</script>

<template>
  <AppFilterBase
    :search="props.searchQuery"
    :has-advanced-filters="hasAdvancedFilters"
    :show-sort="true"
    :show-export="canExport"
    :export-loading="props.exportLoading"
    :show-add="(canCreate || canEdit) && props.showAdd"
    :add-loading="props.addLotLoading"
    add-button-text="Nuevo lote"
    :sort-options="sortOptions"
    :selected-sort="activeSort"
    search-placeholder="Lote, producto, proveedor..."
    :search-md-cols="3"
    :search-lg-cols="3"
    quiet-toolbar
    class="mb-3"
    @update:search="emit('update:searchQuery', $event)"
    @clear="emit('clear')"
    @sort="handleSortClick"
    @export="emit('export', $event)"
    @add="emit('add-lot')"
  >
    <template #search-extra>
      <!-- Búsqueda estricta -->
      <VCheckbox
        :model-value="props.isStrictSearch"
        label="Estricta"
        color="primary"
        density="compact"
        hide-details
        @update:model-value="emit('update:isStrictSearch', $event)"
      />
    </template>

    <template #prepend-actions>
      <!-- Selector segmentado visible para alternar entre las 2 vistas -->
      <div class="view-mode-segmented d-inline-flex align-center rounded-lg pa-0-5" role="group" aria-label="Vista de lotes">
        <button
          type="button"
          class="view-mode-btn d-inline-flex align-center gap-1"
          :class="{ 'view-mode-btn--active': props.viewMode === 'grouped' }"
          @click="setViewMode('grouped')"
        >
          <VIcon icon="tabler-packages" size="15" />
          <span>Por producto</span>
        </button>
        <button
          type="button"
          class="view-mode-btn d-inline-flex align-center gap-1"
          :class="{ 'view-mode-btn--active': props.viewMode === 'fefo' }"
          @click="setViewMode('fefo')"
        >
          <VIcon icon="tabler-calendar-time" size="15" />
          <span>Por lote</span>
        </button>
      </div>

      <!-- Menú contextual para acciones secundarias -->
      <VMenu location="bottom end">
        <template #activator="{ props: menuProps }">
          <VBtn
            v-bind="menuProps"
            icon
            variant="outlined"
            color="default"
            size="small"
            height="36"
            width="36"
            class="quiet-icon-btn"
          >
            <VIcon icon="tabler-dots-vertical" size="18" />
            <VTooltip activator="parent" location="top">Más acciones</VTooltip>
          </VBtn>
        </template>
        <VList density="compact" min-width="210">
          <VListItem
            :prepend-icon="props.tableDensity === 'compact' ? 'tabler-spacing-vertical' : 'tabler-layout-rows'"
            :title="props.tableDensity === 'compact' ? 'Cambiar a vista cómoda' : 'Cambiar a vista compacta'"
            class="d-none d-md-flex"
            @click="toggleDensity"
          />
          <template v-if="(canDelete || props.isAdmin) && props.showCleanZero">
            <VDivider class="my-1 d-none d-md-block" />
            <VListItem
              prepend-icon="tabler-trash-x"
              title="Limpiar lotes en cero"
              base-color="error"
              @click="emit('clean-zero-quantity')"
            />
          </template>
        </VList>
      </VMenu>
    </template>

    <template #advanced-filters>
      <VCol cols="12" class="pb-1">
        <span class="text-body-2 font-weight-semibold text-high-emphasis">Clasificación</span>
      </VCol>

      <!-- Laboratorio / Marca -->
      <VCol cols="12" sm="6" md="2">
        <VAutocomplete
          :model-value="props.selectedLaboratory"
          :items="props.laboratories"
          :loading="props.loading"
          :placeholder="labels.laboratorySingular"
          item-title="name"
          item-value="id"
          clearable
          density="compact"
          hide-details
          prepend-inner-icon="tabler-flask"
          @update:model-value="emit('update:selectedLaboratory', $event)"
        />
      </VCol>

      <!-- Origen (Solo Farmacia) -->
      <VCol v-if="isPharmacy" cols="12" sm="6" md="2">
        <VSelect
          :model-value="props.selectedOrigin"
          placeholder="Origen"
          :items="props.origins"
          item-title="name"
          item-value="id"
          clearable
          density="compact"
          hide-details
          prepend-inner-icon="tabler-world"
          @update:model-value="emit('update:selectedOrigin', $event)"
        />
      </VCol>

      <VCol cols="12" class="pt-3 pb-1">
        <span class="text-body-2 font-weight-semibold text-high-emphasis">Reglas y estado</span>
      </VCol>

      <!-- Estado Stock -->
      <VCol cols="12" sm="6" md="2">
        <VSelect
          :model-value="props.stockStatusFilter"
          placeholder="Estado de stock"
          :items="stockOptions"
          clearable
          density="compact"
          hide-details
          prepend-inner-icon="tabler-package"
          @update:model-value="emit('update:stockStatusFilter', $event)"
        />
      </VCol>

      <!-- Estado del Lote -->
      <VCol cols="12" sm="6" md="2">
        <VSelect
          :model-value="props.statusFilter"
          placeholder="Estado del lote"
          :items="statusOptions"
          clearable
          density="compact"
          hide-details
          prepend-inner-icon="tabler-shield-check"
          @update:model-value="emit('update:statusFilter', $event || null)"
        />
      </VCol>

      <!-- Ubicación -->
      <VCol v-if="showLocationFilter" cols="12" sm="6" md="2">
        <VSelect
          :model-value="props.selectedLocation"
          placeholder="Ubicación"
          :items="locationOptions"
          item-title="name"
          item-value="id"
          clearable
          density="compact"
          hide-details
          prepend-inner-icon="tabler-map-pin"
          @update:model-value="emit('update:selectedLocation', $event ?? null)"
        />
      </VCol>

      <!-- Cadena de Frío -->
      <VCol v-if="showColdChainFilter" cols="12" sm="6" md="2" class="d-flex align-center">
        <VCheckbox
          :model-value="props.requiresColdChain"
          label="Cadena de frío"
          color="primary"
          density="compact"
          hide-details
          @update:model-value="emit('update:requiresColdChain', Boolean($event))"
        />
      </VCol>

      <!-- Psicotrópicos (Solo Farmacia) -->
      <VCol v-if="isPharmacy" cols="12" sm="6" md="2" class="d-flex align-center">
        <VCheckbox
          :model-value="props.psychotropic"
          label="Psicotrópicos"
          color="primary"
          density="compact"
          hide-details
          @update:model-value="emit('update:psychotropic', Boolean($event))"
        />
      </VCol>

      <!-- Sub-recetas / Preparaciones (Solo Restaurante con sub-recetas habilitadas) -->
      <VCol v-if="isRestaurant && brandingStore.settings?.enable_sub_recipes" cols="12" sm="6" md="2">
        <VSelect
          :model-value="props.subRecipesFilter"
          placeholder="Tipo de ítem"
          :items="subRecipeOptions"
          density="compact"
          hide-details
          prepend-inner-icon="tabler-tools-kitchen-2"
          @update:model-value="emit('update:subRecipesFilter', $event || 'exclude')"
        />
      </VCol>

      <template v-if="showExpirations">
        <VCol cols="12" class="pt-3 pb-1">
          <span class="text-body-2 font-weight-semibold text-high-emphasis">Fechas de vencimiento</span>
        </VCol>

        <!-- Fecha Inicial -->
        <VCol cols="12" sm="6" md="2">
          <AppDateTimePicker
            :model-value="props.startDate"
            placeholder="Fecha inicial"
            clearable
            density="compact"
            hide-details
            :config="{ altFormat: 'Y-m-d', dateFormat: 'Y-m-d' }"
            prepend-inner-icon="tabler-calendar-event"
            @update:model-value="emit('update:startDate', $event)"
          />
        </VCol>

        <!-- Fecha Final -->
        <VCol cols="12" sm="6" md="2">
          <AppDateTimePicker
            :model-value="props.endDate"
            placeholder="Fecha final"
            clearable
            density="compact"
            hide-details
            :config="{ altFormat: 'Y-m-d', dateFormat: 'Y-m-d' }"
            prepend-inner-icon="tabler-calendar-event"
            @update:model-value="emit('update:endDate', $event)"
          />
        </VCol>
      </template>
    </template>
  </AppFilterBase>
</template>

<style scoped>
.view-mode-segmented {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background-color: rgba(var(--v-theme-on-surface), 0.04);
  padding: 2px;
  gap: 2px;
  height: 36px;
}

.view-mode-btn {
  border: 0;
  background: transparent;
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  font-size: 0.78rem;
  font-weight: 500;
  padding: 0 10px;
  height: 30px;
  border-radius: 6px;
  cursor: pointer;
  white-space: nowrap;
  transition: background-color 0.15s ease, color 0.15s ease;
}

.view-mode-btn:hover {
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
}

.view-mode-btn--active {
  background-color: rgb(var(--v-theme-surface));
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
  font-weight: 600;
  box-shadow: 0 1px 2px rgba(0, 0, 0, 0.08);
}

.quiet-icon-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)) !important;
}

.gap-1 {
  gap: 4px !important;
}
</style>
