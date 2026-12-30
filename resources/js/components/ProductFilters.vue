<script setup>
// Filtro principal de Productos (Configuración base global)
import AppFilterBase from "@/components/AppFilterBase.vue";
import { useAuthStore } from "@/stores/auth";
import { computed, ref, onMounted, onBeforeUnmount, watch } from "vue";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductCatalogStore } from "@/stores/useProductCatalogStore";
import { useProductPermissions } from "@/composables/useProductPermissions";
import { storeToRefs } from "pinia";

const props = defineProps({
  searchQuery:            String,
  selectedLaboratory:     [Number, String, null],
  selectedOrigin:         [Number, String, null],
  selectedGroup:          [Number, String, null],
  selectedSupplier:       [Number, String, null],
  stockStatusFilter:      [Boolean, null],
  productTypeFilter:      [String, null],
  selectedRestaurantType: [String, null],
  selectedCategory:       [Number, String, null],
  startDate:              [String, null],
  endDate:                [String, null],
  lowReorder:             Boolean,
  requiresColdChain:      Boolean,
  isPsychotropic:         Boolean,
  isChronic:              Boolean,
  isActiveFilter:         [String, null],
  selectedLocation:       [Number, String, null],
  noSalesDays:            [Number, String, null],
  locations:              { type: Array,   default: () => [] },
  tableDensity:           { type: String,  default: "compact" },
  dialogOpen:             { type: Boolean, default: false },
  laboratories:           { type: Array,   default: () => [] },
  origins:            { type: Array,   default: () => [] },
  groups:             { type: Array,   default: () => [] },
  suppliers:          { type: Array,   default: () => [] },
  categories:         { type: Array,   default: () => [] },
  loading:            { type: Boolean, default: false },
  mode:               { type: String,  default: "products" },
  showAddButton:      { type: Boolean, default: true },
  showActionsMenu:    { type: Boolean, default: true },
  showQuickChips:     { type: Boolean, default: true },
  addButtonText:      { type: String,  default: "" },
  isStrictSearch:     Boolean,
  flat:               { type: Boolean, default: false },
  isDemoTenant:       { type: Boolean, default: false },
  isSyncingDemo:      { type: Boolean, default: false },
  isHomologating:     { type: Boolean, default: false },
  homologationTooltip:{ type: String,  default: "Actualizar y Homologar Tenants" },
  selectionMode:      { type: Boolean, default: false },
});

const emit = defineEmits([
  "update:searchQuery",
  "update:selectedLaboratory",
  "update:selectedOrigin",
  "update:selectedGroup",
  "update:selectedSupplier",
  "update:selectedCategory",
  "update:stockStatusFilter",
  "update:productTypeFilter",
  "update:selectedRestaurantType",
  "update:startDate",
  "update:endDate",
  "update:isStrictSearch",
  "update:lowReorder",
  "update:requiresColdChain",
  "update:isPsychotropic",
  "update:isChronic",
  "update:isActiveFilter",
  "update:selectedLocation",
  "update:noSalesDays",
  "update:tableDensity",
  "clear",
  "export",
  "add-product",
  "sort",
  "bulk-toggle-active",
  "bulk-delete",
  "sync-demo-master",
  "open-normalization",
  "consolidate-homologate",
  "toggle-selection-mode",
]);

const stockOptions = [
  { title: "Con Stock", value: true  },
  { title: "Sin Stock", value: false },
];
const allProductTypeOptions = [
  { title: "Redundantes", value: "redundantes" },
  { title: "Origen Colombiano", value: "col" },
  { title: "Con IVA (G)", value: "iva" },
  { title: "Exento", value: "exento" },
  { title: "Novaventa", value: "novaventa" },
  { title: "Eliminados", value: "eliminados" },
  { title: "PVP", value: "pvp" },
  { title: "Ingredientes", value: "ingredients" },
  { title: "Mixto", value: "mixed" }
];

const productTypeOptions = computed(() => {
  const enabled = brandingStore.settings.enabled_product_types || ['redundantes', 'col', 'iva', 'exento', 'novaventa', 'eliminados', 'pvp', 'ingredients', 'mixed'];
  return [
    { title: "Todos", value: null },
    ...allProductTypeOptions.filter(opt => enabled.includes(opt.value))
  ];
});

const sortOptions = computed(() => {
  if (props.mode === 'master') {
    return [
      { title: "Nombre (A-Z)", icon: "tabler-sort-ascending-letters", key: "name", order: "asc" },
      { title: "Nombre (Z-A)", icon: "tabler-sort-descending-letters", key: "name", order: "desc" },
      { title: "ID Mayor", icon: "tabler-arrow-up", key: "id", order: "desc" },
      { title: "ID Menor", icon: "tabler-arrow-down", key: "id", order: "asc" },
    ];
  }
  const baseOptions = [
    { title: "Precio mayor",    icon: "tabler-arrow-up",      key: "sale_price",      order: "desc" },
    { title: "Precio Menor",    icon: "tabler-arrow-down",    key: "sale_price",      order: "asc"  },
    { title: "Más Vendidos",    icon: "tabler-trending-up",   key: "most_sold",       order: "desc" },
  ];
  if (brandingStore.settings?.enable_stock_control !== false) {
    baseOptions.push(
      { title: "Mayor Cantidad",  icon: "tabler-arrow-up",      key: "valid_stock",     order: "desc" },
      { title: "Menor Cantidad",  icon: "tabler-arrow-down",    key: "valid_stock",     order: "asc"  },
    );
  }
  if (brandingStore.settings?.enable_expirations !== false && brandingStore.settings?.enable_lots !== false) {
    baseOptions.push({ title: "Pronto a Vencer", icon: "tabler-calendar-time", key: "next_expiration", order: "asc" });
  }
  return baseOptions;
});

const formatYmd = (date) => {
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, "0");
  const d = String(date.getDate()).padStart(2, "0");
  return `${y}-${m}-${d}`;
};

const expiringSoonRange = computed(() => {
  const start = new Date();
  const end = new Date();
  end.setDate(end.getDate() + 90);
  return { start: formatYmd(start), end: formatYmd(end) };
});

const isExpiringSoonActive = computed(() => {
  return props.startDate === expiringSoonRange.value.start && props.endDate === expiringSoonRange.value.end;
});

const toggleExpiringSoon = () => {
  if (isExpiringSoonActive.value) {
    emit("update:startDate", null);
    emit("update:endDate", null);
  } else {
    emit("update:startDate", expiringSoonRange.value.start);
    emit("update:endDate", expiringSoonRange.value.end);
  }
};

const authStore = useAuthStore();
const catalogStore = useProductCatalogStore();
const { canCreate, canEdit, canDelete, canExport } = useProductPermissions();
const currentUser = computed(() => authStore.user);
const selectedSort = ref(null);
const brandingStore = useBrandingStore();
const {
  isPharmacy,
  isRestaurant,
  isMiniMarket,
  isSportsRental,
  isSaasAdmin,
  labels,
} = storeToRefs(brandingStore);

const isFieldEnabled = (fieldKey) => {
  const fields = brandingStore.settings?.product_form_fields;
  if (!fields || !Array.isArray(fields) || fields.length === 0) return true;
  return fields.includes(fieldKey);
};

const getStorageKey = () => `product_sort_filter_user_${currentUser.value?.id || "anonymous"}`;

const loadSavedSort = () => {
  try {
    const saved = localStorage.getItem(getStorageKey());
    if (saved) {
      const parsedSort = JSON.parse(saved);
      const isValidSort = sortOptions.value.find(opt => opt.key === parsedSort.key && opt.order === parsedSort.order);
      if (isValidSort) {
        selectedSort.value = parsedSort;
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
  selectedSort.value = sortFilter;
  if(sortFilter.key !== undefined) {
    saveSortFilter(sortFilter);
  } else {
    try { localStorage.removeItem(getStorageKey()); } catch(e){}
  }
  emit("sort", sortFilter);
};

onMounted(() => loadSavedSort());
watch(() => currentUser.value?.id, (newVal) => { if(newVal) loadSavedSort(); }, { immediate: true });

const hasAdvancedFilters = computed(() => {
  return !!(
    props.selectedLaboratory ||
    props.selectedOrigin ||
    props.selectedGroup ||
    props.selectedSupplier ||
    props.selectedCategory ||
    props.stockStatusFilter !== null ||
    props.productTypeFilter ||
    props.startDate ||
    props.endDate ||
    props.isActiveFilter !== null ||
    props.selectedLocation ||
    props.isChronic
  );
});

const activeFilterOptions = [
  { title: "Activos (E-commerce)", value: "1" },
  { title: "Inactivos (E-commerce)", value: "0" },
];

const showLocationsFilter = computed(() => brandingStore.settings?.enable_locations !== false);
const showStockFilter = computed(() => brandingStore.settings?.enable_stock_control !== false);

const toggleDensity = () => {
  const next = props.tableDensity === "compact" ? "comfortable" : "compact";
  emit("update:tableDensity", next);
};

// Atajos de teclado para lector de códigos de barra (/ o F2 enfoca buscador; Esc limpia)
const searchInputRef = ref(null);

const focusSearchInput = () => {
  const root = searchInputRef.value?.$el || searchInputRef.value;
  const input = root?.querySelector ? root.querySelector("input") : null;
  if (input) {
    input.focus();
    input.select();
  }
};

const handleSearchEsc = () => {
  if (props.searchQuery) {
    emit("update:searchQuery", "");
  }
};

const handleGlobalKeydown = (event) => {
  if (props.dialogOpen) return;

  const target = event.target;
  const tag = target?.tagName?.toUpperCase();
  const isEditable =
    tag === "INPUT" ||
    tag === "TEXTAREA" ||
    tag === "SELECT" ||
    Boolean(target?.isContentEditable);

  if (isEditable) return;

  if (event.key === "/" || event.key === "F2") {
    event.preventDefault();
    event.stopPropagation();
    focusSearchInput();
  }
};

onMounted(() => {
  if (typeof window !== "undefined") {
    window.addEventListener("keydown", handleGlobalKeydown, true);
  }
});

// Condiciones de props compuestas
const canAdd = computed(() => props.showAddButton && canCreate.value && (props.mode === 'products' || props.mode === 'minimal'));
const showExport = computed(() => props.mode === 'products' && canExport.value);

// Búsqueda remota con debounce para Laboratorios (solo con stock en modo productos) y Grupos
const stockLaboratories = ref(null);
const remoteLaboratories = ref(null);
const isSearchingLabs = ref(false);
const lastSelectedLabItem = ref(null);
let labSearchTimer = null;

const loadStockLaboratories = async () => {
  if (props.mode !== "products" || isSaasAdmin.value) return;
  try {
    stockLaboratories.value = await catalogStore.fetchLaboratoriesWithStock();
  } catch (error) {
    console.error("Error cargando laboratorios con stock:", error);
  }
};

onMounted(() => {
  loadStockLaboratories();
});

const remoteGroups = ref(null);
const isSearchingGroups = ref(false);
const lastSelectedGroupItem = ref(null);
let groupSearchTimer = null;

const mergeSelectedOption = (baseList, selectedId, fallbackList, cachedItem) => {
  if (!selectedId) {
    return baseList;
  }
  const exists = baseList.some((item) => item.id === selectedId);
  if (exists) {
    return baseList;
  }
  const found = fallbackList.find((item) => item.id === selectedId)
    || (cachedItem?.id === selectedId ? cachedItem : null);
  return found ? [found, ...baseList] : baseList;
};

const laboratoryItems = computed(() => {
  const defaultList = props.mode === "products" && stockLaboratories.value !== null
    ? stockLaboratories.value
    : props.laboratories;
  const base = remoteLaboratories.value !== null ? remoteLaboratories.value : defaultList;
  return mergeSelectedOption(base, props.selectedLaboratory, props.laboratories, lastSelectedLabItem.value);
});

const groupItems = computed(() => {
  const base = remoteGroups.value !== null ? remoteGroups.value : props.groups;
  return mergeSelectedOption(base, props.selectedGroup, props.groups, lastSelectedGroupItem.value);
});

watch(
  () => props.selectedLaboratory,
  (newId) => {
    if (!newId) {
      lastSelectedLabItem.value = null;
      return;
    }
    const found = laboratoryItems.value.find((item) => item.id === newId);
    if (found) {
      lastSelectedLabItem.value = found;
    }
  }
);

watch(
  () => props.selectedGroup,
  (newId) => {
    if (!newId) {
      lastSelectedGroupItem.value = null;
      return;
    }
    const found = groupItems.value.find((item) => item.id === newId);
    if (found) {
      lastSelectedGroupItem.value = found;
    }
  }
);

const handleLaboratorySearch = (val) => {
  clearTimeout(labSearchTimer);
  const term = String(val || "").trim();

  if (!term) {
    remoteLaboratories.value = null;
    return;
  }

  // Evitar búsqueda remota si el texto coincide con el ítem ya seleccionado
  if (props.selectedLaboratory && lastSelectedLabItem.value?.name === term) {
    return;
  }

  labSearchTimer = setTimeout(async () => {
    isSearchingLabs.value = true;
    try {
      const onlyWithStock = props.mode === "products";
      remoteLaboratories.value = await catalogStore.searchLaboratories(term, 30, onlyWithStock);
    } catch (error) {
      console.error("Error buscando laboratorios:", error);
    } finally {
      isSearchingLabs.value = false;
    }
  }, 300);
};

const handleGroupSearch = (val) => {
  clearTimeout(groupSearchTimer);
  const term = String(val || "").trim();

  if (!term) {
    remoteGroups.value = null;
    return;
  }

  // Evitar búsqueda remota si el texto coincide con el ítem ya seleccionado
  if (props.selectedGroup && lastSelectedGroupItem.value?.name === term) {
    return;
  }

  groupSearchTimer = setTimeout(async () => {
    isSearchingGroups.value = true;
    try {
      remoteGroups.value = await catalogStore.searchGroups(term, 30);
    } catch (error) {
      console.error("Error buscando grupos:", error);
    } finally {
      isSearchingGroups.value = false;
    }
  }, 300);
};

onBeforeUnmount(() => {
  clearTimeout(labSearchTimer);
  clearTimeout(groupSearchTimer);
  if (typeof window !== "undefined") {
    window.removeEventListener("keydown", handleGlobalKeydown, true);
  }
});
</script>

<template>
  <div>
  <AppFilterBase
    :search="props.searchQuery"
    :has-advanced-filters="hasAdvancedFilters"
    :show-sort="true"
    :sort-options="sortOptions"
    :show-export="showExport"
    :show-add="canAdd"
    :quiet-toolbar="true"
    :add-button-text="props.addButtonText || labels.addProduct"
    :search-placeholder="isPharmacy ? 'ID, producto, p. activo, código...' : `ID, ${labels.productSingular.toLowerCase()}...`"
    class="py-1"
    @update:search="emit('update:searchQuery', $event)"
    @clear="emit('clear')"
    @export="(ext) => emit('export', ext)"
    @add="emit('add-product')"
    @sort="handleSortClick"
  >
    <template #search>
      <div class="d-flex align-center gap-2 w-100">
        <AppTextField
          ref="searchInputRef"
          :model-value="props.searchQuery"
          :placeholder="isPharmacy ? 'ID, producto, p. activo, código...' : `ID, ${labels.productSingular.toLowerCase()}...`"
          prepend-inner-icon="tabler-search"
          clearable
          density="compact"
          persistent-placeholder
          hide-details
          class="flex-grow-1"
          @update:model-value="emit('update:searchQuery', $event)"
          @keydown.esc="handleSearchEsc"
        >
          <template #append-inner>
            <VChip
              size="x-small"
              variant="outlined"
              class="d-none d-md-inline-flex font-weight-medium text-medium-emphasis px-1.5"
              title="Presiona / o F2 para buscar"
            >
              /
            </VChip>
          </template>
        </AppTextField>

        <!-- Checkbox Estricta visible tanto en móvil como en escritorio -->
        <VCheckbox
          :model-value="props.isStrictSearch"
          label="Estricta"
          color="primary"
          density="compact"
          hide-details
          class="flex-shrink-0"
          @update:model-value="emit('update:isStrictSearch', $event)"
        />

        <!-- Badge compacto opcional junto al buscador -->
        <slot name="search-badge" />
      </div>
    </template>

    <template #prepend-actions>
      <!-- Controles discretos del Catálogo Maestro -->
      <VBtn
        v-if="props.mode === 'master'"
        variant="outlined"
        color="default"
        size="small"
        height="36"
        class="quiet-action-btn"
        prepend-icon="tabler-adjustments-check"
        @click="emit('open-normalization')"
      >
        Normalización
      </VBtn>

      <VBtn
        v-if="props.mode === 'master'"
        variant="outlined"
        color="default"
        size="small"
        height="36"
        class="quiet-action-btn"
        prepend-icon="tabler-refresh"
        :loading="props.isHomologating"
        :disabled="props.isHomologating"
        @click="emit('consolidate-homologate')"
      >
        Homologar
        <VTooltip activator="parent" location="top">{{ props.homologationTooltip }}</VTooltip>
      </VBtn>

      <!-- Menú unificado de herramientas y acciones masivas -->
      <VMenu v-if="props.showActionsMenu && (props.mode === 'products' || canDelete)">
        <template #activator="{ props: menuProps }">
          <VBtn
            v-bind="menuProps"
            variant="outlined"
            color="default"
            size="small"
            height="36"
            class="quiet-action-btn"
            prepend-icon="tabler-dots-vertical"
          >
            Acciones
          </VBtn>
        </template>
        <VList density="compact" min-width="240">
          <VListItem
            v-if="props.mode === 'products'"
            class="d-none d-md-flex"
            @click="toggleDensity"
          >
            <template #prepend>
              <VIcon :icon="props.tableDensity === 'compact' ? 'tabler-layout-rows' : 'tabler-spacing-vertical'" size="18" />
            </template>
            <VListItemTitle>
              Densidad: {{ props.tableDensity === 'compact' ? 'Compacta' : 'Cómoda' }}
            </VListItemTitle>
          </VListItem>

          <VListItem
            v-if="props.isDemoTenant && props.mode !== 'master'"
            :disabled="props.isSyncingDemo"
            @click="emit('sync-demo-master')"
          >
            <template #prepend>
              <VIcon icon="tabler-database-import" size="18" />
            </template>
            <VListItemTitle>Actualizar desde Master (Demo)</VListItemTitle>
          </VListItem>

          <VListItem
            v-if="props.mode === 'products' && (canEdit || canDelete)"
            @click="emit('toggle-selection-mode')"
          >
            <template #prepend>
              <VIcon :icon="props.selectionMode ? 'tabler-square-x' : 'tabler-checkbox'" size="18" />
            </template>
            <VListItemTitle>
              {{ props.selectionMode ? 'Cancelar selección' : 'Seleccionar' }}
            </VListItemTitle>
          </VListItem>

          <VListItem
            v-if="props.selectionMode && props.mode !== 'master' && canEdit && brandingStore.settings.enable_bulk_toggle_active !== false"
            @click="emit('bulk-toggle-active')"
          >
            <template #prepend>
              <VIcon icon="tabler-power" size="18" />
            </template>
            <VListItemTitle>Habilitar / inhabilitar seleccionados</VListItemTitle>
          </VListItem>

          <template v-if="canDelete && props.selectionMode">
            <VDivider class="my-1" />
            <VListItem
              class="text-error"
              @click="emit('bulk-delete')"
            >
              <template #prepend>
                <VIcon icon="tabler-trash" size="18" color="error" />
              </template>
              <VListItemTitle>Eliminar seleccionados</VListItemTitle>
            </VListItem>
          </template>
        </VList>
      </VMenu>
    </template>

    <template v-if="$slots['actions-extra']" #actions-extra>
      <VDivider vertical class="mx-1 my-1 d-none d-sm-block" />
      <slot name="actions-extra" />
    </template>

    <template #advanced-filters>
      <VCol cols="12" class="pb-1">
        <span class="text-caption font-weight-semibold text-medium-emphasis">1. Clasificación</span>
      </VCol>

      <!-- Laboratorio / Marca -->
      <VCol v-if="props.mode !== 'master' && !isSaasAdmin" cols="12" sm="6" md="2">
        <VAutocomplete
          :model-value="props.selectedLaboratory"
          :items="laboratoryItems"
          :loading="props.loading || isSearchingLabs"
          :placeholder="labels.laboratorySingular"
          item-title="name"
          item-value="id"
          clearable
          density="compact"
          hide-details
          prepend-inner-icon="tabler-flask"
          @update:search="handleLaboratorySearch"
          @update:model-value="emit('update:selectedLaboratory', $event)"
        />
      </VCol>

      <!-- Categorías (cuando category_id aplica a la vertical) -->
      <VCol v-if="props.mode !== 'master' && isFieldEnabled('category_id')" cols="12" sm="6" md="2">
        <VAutocomplete
          :model-value="props.selectedCategory"
          :items="props.categories"
          :loading="props.loading"
          placeholder="Categoría"
          item-title="name"
          item-value="id"
          clearable
          density="compact"
          hide-details
          prepend-inner-icon="tabler-category-2"
          @update:model-value="emit('update:selectedCategory', $event)"
        />
      </VCol>

      <!-- Grupo -->
      <VCol v-if="!isRestaurant && !isMiniMarket && !isSportsRental && !isSaasAdmin && brandingStore.settings.enable_groups !== false" cols="12" sm="6" md="2">
        <VAutocomplete
          :model-value="props.selectedGroup"
          :items="groupItems"
          :loading="props.loading || isSearchingGroups"
          placeholder="Grupo"
          item-title="name"
          item-value="id"
          clearable
          density="compact"
          hide-details
          prepend-inner-icon="tabler-hierarchy-2"
          @update:search="handleGroupSearch"
          @update:model-value="emit('update:selectedGroup', $event)"
        />
      </VCol>

      <!-- Origen (Oculto en Restaurante, Mini Market, Sports Rental, SaaS Admin y Master; requiere campo origin_id activo) -->
      <VCol v-if="props.mode !== 'master' && !isRestaurant && !isMiniMarket && !isSportsRental && !isSaasAdmin && isFieldEnabled('origin_id')" cols="12" sm="6" md="2">
        <VAutocomplete
          :model-value="props.selectedOrigin"
          :items="props.origins"
          :loading="props.loading"
          placeholder="Origen"
          item-title="name"
          item-value="id"
          clearable
          density="compact"
          hide-details
          prepend-inner-icon="tabler-world"
          @update:model-value="emit('update:selectedOrigin', $event)"
        />
      </VCol>

      <!-- Proveedor -->
      <VCol v-if="!isSaasAdmin" cols="12" sm="6" md="2">
        <VAutocomplete
          :model-value="props.selectedSupplier"
          :items="props.suppliers"
          :loading="props.loading"
          placeholder="Proveedor"
          item-title="name"
          item-value="id"
          clearable
          density="compact"
          hide-details
          prepend-inner-icon="tabler-truck"
          @update:model-value="emit('update:selectedSupplier', $event)"
        />
      </VCol>

      <VCol cols="12" class="pt-2 pb-1">
        <span class="text-caption font-weight-semibold text-medium-emphasis">2. Reglas y estado</span>
      </VCol>

      <!-- Tipo de Producto Unificado -->
      <VCol v-if="brandingStore.settings.enable_product_types" cols="12" sm="6" md="2">
        <VSelect
          :model-value="props.productTypeFilter"
          placeholder="Tipo"
          :items="productTypeOptions"
          clearable
          density="compact"
          hide-details
          prepend-inner-icon="tabler-tags"
          @update:model-value="emit('update:productTypeFilter', $event)"
        />
      </VCol>

      <!-- Estado Stock -->
      <VCol v-if="props.mode !== 'master' && showStockFilter" cols="12" sm="6" md="2">
        <VSelect
          :model-value="props.stockStatusFilter"
          placeholder="Estado Stock"
          :items="stockOptions"
          clearable
          density="compact"
          hide-details
          prepend-inner-icon="tabler-package"
          @update:model-value="emit('update:stockStatusFilter', $event)"
        />
      </VCol>

      <!-- Activo / Inactivo en E-commerce -->
      <VCol v-if="props.mode === 'products'" cols="12" sm="6" md="2">
        <VSelect
          :model-value="props.isActiveFilter"
          placeholder="Estado E-commerce"
          :items="activeFilterOptions"
          clearable
          density="compact"
          hide-details
          prepend-inner-icon="tabler-power"
          @update:model-value="emit('update:isActiveFilter', $event)"
        />
      </VCol>

      <!-- Ubicación -->
      <VCol v-if="props.mode === 'products' && showLocationsFilter && props.locations.length > 0" cols="12" sm="6" md="2">
        <VAutocomplete
          :model-value="props.selectedLocation"
          :items="props.locations"
          placeholder="Ubicación"
          item-title="name"
          item-value="id"
          clearable
          density="compact"
          hide-details
          prepend-inner-icon="tabler-map-pin"
          @update:model-value="emit('update:selectedLocation', $event)"
        />
      </VCol>

      <!-- Crónico (solo Farmacia) -->
      <VCol v-if="props.mode === 'products' && isPharmacy" cols="12" sm="6" md="2" class="d-flex align-center">
        <VCheckbox
          :model-value="props.isChronic"
          label="Solo crónicos"
          color="primary"
          density="compact"
          hide-details
          @update:model-value="emit('update:isChronic', Boolean($event))"
        />
      </VCol>

      <template v-if="brandingStore.settings?.enable_expirations !== false && brandingStore.settings?.enable_lots !== false">
        <VCol cols="12" class="pt-2 pb-1">
          <span class="text-caption font-weight-semibold text-medium-emphasis">3. Fechas de vencimiento</span>
        </VCol>

        <!-- Fecha Inicial -->
        <VCol cols="12" sm="6" md="2">
          <AppDateTimePicker
            :model-value="props.startDate"
            placeholder="Fecha Inicial"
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
            placeholder="Fecha Final"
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

  <!-- Chips rápidos de 1 clic -->
  <div v-if="props.showQuickChips && props.mode === 'products' && showStockFilter" class="d-flex flex-wrap align-center gap-2 mb-3">
    <VChip
      size="small"
      :variant="props.lowReorder ? 'tonal' : 'outlined'"
      :color="props.lowReorder ? 'warning' : undefined"
      class="font-weight-medium cursor-pointer"
      :class="{ 'text-medium-emphasis': !props.lowReorder }"
      @click="emit('update:lowReorder', !props.lowReorder)"
    >
      <VIcon icon="tabler-alert-circle" size="15" class="me-1" />
      Bajo reorden
    </VChip>

    <VChip
      v-if="isPharmacy"
      size="small"
      :variant="props.isPsychotropic ? 'tonal' : 'outlined'"
      :color="props.isPsychotropic ? 'warning' : undefined"
      class="font-weight-medium cursor-pointer"
      :class="{ 'text-medium-emphasis': !props.isPsychotropic }"
      @click="emit('update:isPsychotropic', !props.isPsychotropic)"
    >
      <VIcon icon="tabler-pill" size="15" class="me-1" />
      Psicotrópico
    </VChip>

    <VChip
      v-if="isPharmacy || isRestaurant || isMiniMarket"
      size="small"
      :variant="props.requiresColdChain ? 'tonal' : 'outlined'"
      :color="props.requiresColdChain ? 'primary' : undefined"
      class="font-weight-medium cursor-pointer"
      :class="{ 'text-medium-emphasis': !props.requiresColdChain }"
      @click="emit('update:requiresColdChain', !props.requiresColdChain)"
    >
      <VIcon icon="tabler-snowflake" size="15" class="me-1" />
      {{ isPharmacy ? 'Cadena de frío' : 'Refrigerado' }}
    </VChip>

    <VChip
      v-if="(isPharmacy || isMiniMarket) && brandingStore.settings.enable_expirations !== false && brandingStore.settings.enable_lots !== false"
      size="small"
      :variant="isExpiringSoonActive ? 'tonal' : 'outlined'"
      :color="isExpiringSoonActive ? 'warning' : undefined"
      class="font-weight-medium cursor-pointer"
      :class="{ 'text-medium-emphasis': !isExpiringSoonActive }"
      @click="toggleExpiringSoon"
    >
      <VIcon icon="tabler-calendar-time" size="15" class="me-1" />
      Por vencer
    </VChip>

    <VChip
      size="small"
      :variant="props.stockStatusFilter === false ? 'tonal' : 'outlined'"
      :color="props.stockStatusFilter === false ? 'error' : undefined"
      class="font-weight-medium cursor-pointer"
      :class="{ 'text-medium-emphasis': props.stockStatusFilter !== false }"
      @click="emit('update:stockStatusFilter', props.stockStatusFilter === false ? null : false)"
    >
      <VIcon icon="tabler-package-off" size="15" class="me-1" />
      Sin stock
    </VChip>

    <VChip
      size="small"
      :variant="Number(props.noSalesDays) === 90 ? 'tonal' : 'outlined'"
      :color="Number(props.noSalesDays) === 90 ? 'warning' : undefined"
      class="font-weight-medium cursor-pointer"
      :class="{ 'text-medium-emphasis': Number(props.noSalesDays) !== 90 }"
      @click="emit('update:noSalesDays', Number(props.noSalesDays) === 90 ? null : 90)"
    >
      <VIcon icon="tabler-clock-pause" size="15" class="me-1" />
      {{ isRestaurant ? 'Sin consumo 90d' : 'Sin venta 90d' }}
    </VChip>
  </div>
  </div>
</template>

<style scoped>
.quiet-action-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)) !important;
  font-weight: 500;
}
</style>
