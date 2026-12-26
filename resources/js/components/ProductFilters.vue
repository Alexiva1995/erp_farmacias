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
  addButtonText:      { type: String,  default: "" },
  isStrictSearch:     Boolean,
  flat:               { type: Boolean, default: false },
  isDemoTenant:       { type: Boolean, default: false },
  isSyncingDemo:      { type: Boolean, default: false },
  isHomologating:     { type: Boolean, default: false },
  homologationTooltip:{ type: String,  default: "Actualizar y Homologar Tenants" },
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

// Búsqueda remota con debounce para Laboratorios y Grupos
const remoteLaboratories = ref(null);
const isSearchingLabs = ref(false);
const lastSelectedLabItem = ref(null);
let labSearchTimer = null;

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
  const base = remoteLaboratories.value !== null ? remoteLaboratories.value : props.laboratories;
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
      remoteLaboratories.value = await catalogStore.searchLaboratories(term, 30);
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
    :add-button-text="props.addButtonText || labels.addProduct"
    :search-placeholder="isPharmacy ? 'ID, Producto, C. Activo, Barcode...' : `ID, ${labels.productSingular}...`"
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
          :placeholder="isPharmacy ? 'ID, Producto, C. Activo, Barcode...' : `ID, ${labels.productSingular}...`"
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
              variant="tonal"
              color="secondary"
              class="d-none d-md-inline-flex font-weight-bold px-1.5"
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
      </div>
    </template>

    <template #prepend-actions>
      <!-- Botones redondos del Catálogo Maestro (Estado de Normalización y Homologación) -->
      <VBtn
        v-if="props.mode === 'master'"
        icon
        variant="tonal"
        color="primary"
        size="38"
        rounded="circle"
        @click="emit('open-normalization')"
      >
        <VIcon icon="tabler-adjustments-check" />
        <VTooltip activator="parent" location="top">Estado de Normalización</VTooltip>
      </VBtn>

      <VBtn
        v-if="props.mode === 'master'"
        icon
        variant="tonal"
        color="primary"
        size="38"
        rounded="circle"
        :loading="props.isHomologating"
        :disabled="props.isHomologating"
        @click="emit('consolidate-homologate')"
      >
        <VIcon icon="tabler-refresh" />
        <VTooltip activator="parent" location="top">{{ props.homologationTooltip }}</VTooltip>
      </VBtn>

      <!-- Toggle Densidad Tabla -->
      <VBtn
        v-if="props.mode === 'products'"
        icon
        variant="tonal"
        color="grey-700"
        size="38"
        rounded="circle"
        class="d-none d-md-inline-flex"
        @click="toggleDensity"
      >
        <VIcon :icon="props.tableDensity === 'compact' ? 'tabler-layout-rows' : 'tabler-spacing-vertical'" />
        <VTooltip activator="parent" location="top">
          Densidad: {{ props.tableDensity === 'compact' ? 'Compacta' : 'Cómoda' }}
        </VTooltip>
      </VBtn>

      <!-- Botón Sincronizar Catálogo Master (Solo Demo) -->
      <VBtn
        v-if="props.isDemoTenant && props.mode !== 'master'"
        icon
        variant="tonal"
        color="primary"
        size="38"
        rounded="circle"
        :loading="props.isSyncingDemo"
        :disabled="props.isSyncingDemo"
        @click="emit('sync-demo-master')"
      >
        <VIcon icon="tabler-database-import" />
        <VTooltip activator="parent" location="top">Actualizar Productos desde Master (Demo)</VTooltip>
      </VBtn>

      <VBtn
        v-if="props.mode !== 'master' && canEdit && brandingStore.settings.enable_bulk_toggle_active !== false"
        icon
        variant="tonal"
        color="warning"
        size="38"
        rounded="circle"
        @click="emit('bulk-toggle-active')"
      >
        <VIcon icon="tabler-power" />
        <VTooltip activator="parent" location="top">Inhabilitar / Habilitar Seleccionados</VTooltip>
      </VBtn>

      <!-- Botón Eliminar Seleccionados (Soft Delete) -->
      <VBtn
        v-if="canDelete"
        icon
        variant="tonal"
        color="error"
        size="38"
        rounded="circle"
        @click="emit('bulk-delete')"
      >
        <VIcon icon="tabler-trash" />
        <VTooltip activator="parent" location="top">Eliminar Seleccionados</VTooltip>
      </VBtn>
    </template>

    <template #advanced-filters>
      <VCol cols="12" class="pb-1">
        <span class="text-caption font-weight-black text-primary uppercase">1. Clasificación</span>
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
        <span class="text-caption font-weight-black text-primary uppercase">2. Reglas y Estado</span>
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
          label="Solo Crónicos"
          color="purple"
          density="compact"
          hide-details
          @update:model-value="emit('update:isChronic', Boolean($event))"
        />
      </VCol>

      <template v-if="brandingStore.settings?.enable_expirations !== false && brandingStore.settings?.enable_lots !== false">
        <VCol cols="12" class="pt-2 pb-1">
          <span class="text-caption font-weight-black text-primary uppercase">3. Fechas de Vencimiento</span>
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
  <div v-if="props.mode === 'products' && showStockFilter" class="d-flex flex-wrap align-center gap-2 mb-3">
    <VChip
      size="small"
      :variant="props.lowReorder ? 'flat' : 'tonal'"
      :color="props.lowReorder ? 'info' : 'secondary'"
      class="font-weight-bold cursor-pointer"
      @click="emit('update:lowReorder', !props.lowReorder)"
    >
      <VIcon icon="tabler-alert-circle" size="15" class="me-1" />
      Bajo Reorden
    </VChip>

    <VChip
      v-if="isPharmacy"
      size="small"
      :variant="props.isPsychotropic ? 'flat' : 'tonal'"
      :color="props.isPsychotropic ? 'warning' : 'secondary'"
      class="font-weight-bold cursor-pointer"
      @click="emit('update:isPsychotropic', !props.isPsychotropic)"
    >
      <VIcon icon="tabler-pill" size="15" class="me-1" />
      Psicotrópico
    </VChip>

    <VChip
      v-if="isPharmacy || isRestaurant || isMiniMarket"
      size="small"
      :variant="props.requiresColdChain ? 'flat' : 'tonal'"
      :color="props.requiresColdChain ? 'info' : 'secondary'"
      class="font-weight-bold cursor-pointer"
      @click="emit('update:requiresColdChain', !props.requiresColdChain)"
    >
      <VIcon icon="tabler-snowflake" size="15" class="me-1" />
      {{ isPharmacy ? 'Cadena de Frío' : 'Refrigerado' }}
    </VChip>

    <VChip
      v-if="(isPharmacy || isMiniMarket) && brandingStore.settings.enable_expirations !== false && brandingStore.settings.enable_lots !== false"
      size="small"
      :variant="isExpiringSoonActive ? 'flat' : 'tonal'"
      :color="isExpiringSoonActive ? 'warning' : 'secondary'"
      class="font-weight-bold cursor-pointer"
      @click="toggleExpiringSoon"
    >
      <VIcon icon="tabler-calendar-time" size="15" class="me-1" />
      Por vencer
    </VChip>

    <VChip
      size="small"
      :variant="props.stockStatusFilter === false ? 'flat' : 'tonal'"
      :color="props.stockStatusFilter === false ? 'error' : 'secondary'"
      class="font-weight-bold cursor-pointer"
      @click="emit('update:stockStatusFilter', props.stockStatusFilter === false ? null : false)"
    >
      <VIcon icon="tabler-package-off" size="15" class="me-1" />
      Sin Stock
    </VChip>

    <VChip
      size="small"
      :variant="Number(props.noSalesDays) === 90 ? 'flat' : 'tonal'"
      :color="Number(props.noSalesDays) === 90 ? 'warning' : 'secondary'"
      class="font-weight-bold cursor-pointer"
      @click="emit('update:noSalesDays', Number(props.noSalesDays) === 90 ? null : 90)"
    >
      <VIcon icon="tabler-clock-pause" size="15" class="me-1" />
      {{ isRestaurant ? 'Sin consumo 90d' : 'Sin venta 90d' }}
    </VChip>
  </div>
  </div>
</template>
