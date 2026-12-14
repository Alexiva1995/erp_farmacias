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
  exportLoading:      { type: Boolean, default: false },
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
const { showExpirations } = useProductFormatting();
const { canCreate, canEdit, canDelete } = useProductPermissions();
const currentUser = computed(() => authStore.user);
const selectedSort = ref(null);
const lastLoadedStorageKey = ref(null);

const getStorageKey = () => `product_lots_sort_filter_user_${currentUser.value?.id || "anonymous"}`;

const loadSavedSort = () => {
  const storageKey = getStorageKey();
  if (lastLoadedStorageKey.value === storageKey) return;
  lastLoadedStorageKey.value = storageKey;

  try {
    const saved = localStorage.getItem(storageKey);
    if (saved) {
      const parsedSort = JSON.parse(saved);
      const isValidSort = sortOptions.find(opt => opt.key === parsedSort.key && opt.order === parsedSort.order);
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
  if(sortFilter.key !== undefined) saveSortFilter(sortFilter);
  else { try { localStorage.removeItem(getStorageKey()); } catch(e){} }
  emit("sort", sortFilter);
};

watch(() => currentUser.value?.id, () => { loadSavedSort(); }, { immediate: true });

const hasAdvancedFilters = computed(() => {
  return !!(
    props.selectedLaboratory ||
    (isPharmacy.value && props.selectedOrigin) ||
    props.stockStatusFilter !== null ||
    (showExpirations.value && (props.startDate || props.endDate))
  );
});
</script>

<template>
  <AppFilterBase
    :search="props.searchQuery"
    :has-advanced-filters="hasAdvancedFilters"
    :show-sort="true"
    :sort-options="sortOptions"
    search-placeholder="Lote, Producto, Proveedor..."
    class="py-1"
    @update:search="emit('update:searchQuery', $event)"
    @clear="emit('clear')"
    @sort="handleSortClick"
  >
    <template #search-extra>
      <!-- Búsqueda Estricta -->
      <VCol cols="auto" class="d-none d-sm-flex">
        <VCheckbox
          :model-value="props.isStrictSearch"
          label="Estricta"
          color="primary"
          density="compact"
          hide-details
          @update:model-value="emit('update:isStrictSearch', $event)"
        />
      </VCol>
    </template>

    <template #actions-extra>
      <!-- Selector de Vista: Agrupada por Producto vs Plana FEFO -->
      <VBtnToggle
        :model-value="props.viewMode"
        mandatory
        density="compact"
        color="primary"
        variant="outlined"
        class="mr-1"
        @update:model-value="(val) => val && emit('update:viewMode', val)"
      >
        <VBtn value="grouped" size="small" icon>
          <VIcon icon="tabler-packages" size="18" />
          <VTooltip activator="parent" location="top">Agrupado por Producto</VTooltip>
        </VBtn>
        <VBtn value="fefo" size="small" icon>
          <VIcon icon="tabler-calendar-time" size="18" />
          <VTooltip activator="parent" location="top">Vista Plana FEFO</VTooltip>
        </VBtn>
      </VBtnToggle>

      <!-- Exportar Excel / PDF con filtros activos -->
      <VMenu location="bottom end">
        <template #activator="{ props: menuProps }">
          <VBtn
            v-bind="menuProps"
            icon
            color="secondary"
            variant="tonal"
            size="38"
            class="mr-1"
            :loading="props.exportLoading"
          >
            <VIcon icon="tabler-download" />
            <VTooltip activator="parent" location="top">Exportar Lotes</VTooltip>
          </VBtn>
        </template>
        <VList density="compact">
          <VListItem
            prepend-icon="tabler-file-spreadsheet"
            title="Exportar Excel (.xlsx)"
            @click="emit('export', 'xlsx')"
          />
          <VListItem
            prepend-icon="tabler-file-type-pdf"
            title="Exportar PDF (.pdf)"
            @click="emit('export', 'pdf')"
          />
        </VList>
      </VMenu>

      <!-- Añadir Lote (Supervisor, Almacén y Despacho, Admin) -->
      <VBtn
        v-if="(canCreate || canEdit) && props.showAdd"
        icon
        color="primary"
        variant="flat"
        size="38"
        :loading="props.addLotLoading"
        @click="emit('add-lot')"
      >
        <VIcon icon="tabler-plus" />
        <VTooltip activator="parent" location="top">Añadir Lote</VTooltip>
      </VBtn>

      <!-- Limpiar Cantidades Cero (Solo canDelete / Admin) -->
      <VBtn
        v-if="(canDelete || props.isAdmin) && props.showCleanZero"
        icon
        color="error"
        variant="tonal"
        size="38"
        class="ml-1"
        @click="emit('clean-zero-quantity')"
      >
        <VIcon icon="tabler-trash-x" />
        <VTooltip activator="parent" location="top">Limpiar Lotes en Cero</VTooltip>
      </VBtn>
    </template>

    <template #advanced-filters>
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

      <!-- Estado Stock -->
      <VCol cols="12" sm="6" md="2">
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

      <!-- Vencimiento Desde -->
      <VCol v-if="showExpirations" cols="12" sm="6" md="3">
        <AppDateTimePicker
          :model-value="props.startDate"
          placeholder="Vencimiento Desde"
          clearable
          density="compact"
          hide-details
          :config="{ altFormat: 'Y-m-d', dateFormat: 'Y-m-d' }"
          prepend-inner-icon="tabler-calendar-event"
          @update:model-value="emit('update:startDate', $event)"
        />
      </VCol>

      <!-- Vencimiento Hasta -->
      <VCol v-if="showExpirations" cols="12" sm="6" md="3">
        <AppDateTimePicker
          :model-value="props.endDate"
          placeholder="Vencimiento Hasta"
          clearable
          density="compact"
          hide-details
          :config="{ altFormat: 'Y-m-d', dateFormat: 'Y-m-d' }"
          prepend-inner-icon="tabler-calendar-event"
          @update:model-value="emit('update:endDate', $event)"
        />
      </VCol>
    </template>
  </AppFilterBase>
</template>
