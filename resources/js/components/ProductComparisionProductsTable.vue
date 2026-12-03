<script setup>
import { useBrandingStore } from "@/stores/useBrandingStore";
import { roundIaAnalysis } from "@/utils/iaAnalysisRounding";
import { computed, reactive, ref, watch } from "vue";
import { useDisplay } from "vuetify";

const brandingStore = useBrandingStore();
const showProductPhotos = computed(() => Boolean(brandingStore.settings?.show_product_photos));

const previewPhoto = ref({
  show: false,
  url: "",
  name: "",
});

const openPhotoPreview = (item) => {
  if (!item?.photo_url) return;
  previewPhoto.value = {
    show: true,
    url: item.photo_url,
    name: item.name || "Producto",
  };
};

const props = defineProps({
  products: { type: Array, required: true },
  loading: { type: Boolean, default: false },
  totalProducts: { type: Number, required: true },
  itemsPerPage: { type: Number, required: true },
  page: { type: Number, required: true },
  quantityErrors: { type: Object, default: () => ({}) },
  enableUsdAmountCol: { type: Boolean, default: false },
  enableDiscountCol: { type: Boolean, default: false },
  // Props de búsqueda
  searchQuery: { type: String, default: "" },
  isStrictSearch: { type: Boolean, default: false },
  // Producto seleccionado desde la tabla inferior (para calcular diferencia de precio)
  selectedProduct: { type: Object, default: null },
  sortBy: { type: Array, default: () => [] },
  // Filtros avanzados
  laboratories: { type: Array, default: () => [] },
  selectedLaboratory: { type: Array, default: () => [] },
  groups: { type: Array, default: () => [] },
  selectedGroup: { type: Array, default: () => [] },
  origins: { type: Array, default: () => [] },
  selectedOrigin: [Number, String, null],
  suppliers: { type: Array, default: () => [] },
  selectedSupplier: [Number, String, null],
  enableDiscounts: Boolean,
  isNeedsVisible: { type: Boolean, default: false },
  isUpdatingAll: { type: Boolean, default: false },
});

const emit = defineEmits([
  "update:options",
  "send-product",
  "toggle-status",
  "update:searchQuery",
  "update:isStrictSearch",
  "update:selectedLaboratory",
  "update:selectedGroup",
  "update:selectedOrigin",
  "update:selectedSupplier",
  "update:enableDiscounts",
  "update:enableUsdAmountCol",
  "update:enableDiscountCol",
  "update:sortBy",
  "sync-apis",
  "toggle-needs",
]);

const { mdAndUp } = useDisplay();
const localSearch = ref(props.searchQuery);
const isAdvancedFiltersVisible = ref(false);
const isTogglingStatus = reactive({});

const onToggleStatusClick = (item) => {
  isTogglingStatus[item.id] = true;
  emit('toggle-status', item);
  setTimeout(() => {
    delete isTogglingStatus[item.id];
  }, 1200);
};

const toggleAdvancedFilters = () => {
  isAdvancedFiltersVisible.value = !isAdvancedFiltersVisible.value;
};

const hasActiveAdvancedFilters = computed(() => {
  return props.selectedLaboratory?.length > 0;
});

// Emitir cambios hacia el padre inmediatamente
watch(localSearch, (newVal) => {
  emit('update:searchQuery', newVal ?? '');
});

// Sincronizar localSearch si cambia desde fuera
watch(
  () => props.searchQuery,
  (newVal) => {
    if (newVal !== localSearch.value) {
      localSearch.value = newVal ?? '';
    }
  },
);

const rows = reactive({});
const getQty = (id) => {
  if (id in rows) return rows[id];
  // Si no se ha modificado manualmente, traer la sugerencia de la IA si existe un producto seleccionado
  if (props.selectedProduct && props.selectedProduct.solicitar) {
    const suggested = roundIaAnalysis(props.selectedProduct.solicitar);
    return suggested > 0 ? suggested : 1;
  }
  return 1;
};

const formatBs = (amount) => {
  return (
    new Intl.NumberFormat("es-VE", {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    }).format(amount) + " Bs."
  );
};
const formatUsd = (amount) => {
  const num = parseFloat(amount);
  if (isNaN(num)) return "0.00";
  return new Intl.NumberFormat("es-VE", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(num);
};

const getEffectiveCost = (item) => {
  const c1 = parseFloat(item.unit_cost_usd || 0);
  const c2 = parseFloat(item.final_cost_usd || 0);
  if (props.enableDiscounts) {
    return c2 > 0 ? c2 : c1;
  }
  return c1 > 0 ? c1 : c2;
};

const getPriceDiff = (item) => {
  const currentCost = parseFloat(
    props.selectedProduct?.current_unit_cost ?? 
    props.selectedProduct?.unit_cost ?? 
    item.our_cost_usd ?? 
    0
  );
  if (!currentCost || currentCost === 0) return null;

  const supplierCost = getEffectiveCost(item);
  if (!supplierCost || isNaN(supplierCost) || supplierCost <= 0) return null;

  const diff = ((currentCost - supplierCost) / currentCost) * 100;
  const absDiff = Math.abs(diff).toFixed(1);

  if (diff > 0.5) {
    return { diff, shortLabel: `${absDiff}%`, label: `${absDiff}% más barato`, color: "success", icon: 'tabler-trending-down' };
  } else if (diff < -0.5) {
    return { diff, shortLabel: `${absDiff}%`, label: `${absDiff}% más caro`, color: "error", icon: 'tabler-trending-up' };
  }
  return { diff: 0, shortLabel: "0%", label: "Precio igual", color: "warning", icon: 'tabler-minus' };
};

const hasUsdDiscount = (item) => {
  const full = parseFloat(item.unit_cost_usd || 0);
  const disc = parseFloat(item.final_cost_usd || 0);
  return disc > 0 && disc < full;
};

const hasBsDiscount = (item) => {
  const full = parseFloat(item.unit_cost || 0);
  const disc = parseFloat(item.final_cost_bs || 0);
  return disc > 0 && disc < full;
};

const usdDiscountPercent = (item) => {
  const full = parseFloat(item.unit_cost_usd || 0);
  const disc = parseFloat(item.final_cost_usd || 0);
  if (full <= 0) return 0;
  return Math.round((1 - (disc / full)) * 100);
};

const bsDiscountPercent = (item) => {
  const full = parseFloat(item.unit_cost || 0);
  const disc = parseFloat(item.final_cost_bs || 0);
  if (full <= 0) return 0;
  return Math.round((1 - (disc / full)) * 100);
};

const isProcessing = ref({});

const focusAdjacentQtyInput = (currentEl, direction) => {
  const inputs = Array.from(document.querySelectorAll('.compact-qty-input input'));
  const idx = inputs.indexOf(currentEl);
  if (idx === -1) return;
  const next = inputs[idx + direction];
  if (next) {
    next.focus();
    next.select();
  }
};

const onQtyKeydown = (e, item) => {
  if (e.key === 'Enter') {
    onActionClick(item);
    focusAdjacentQtyInput(e.target, 1);
  } else if (e.key === 'ArrowDown') {
    focusAdjacentQtyInput(e.target, 1);
  } else if (e.key === 'ArrowUp') {
    focusAdjacentQtyInput(e.target, -1);
  }
};

const onActionClick = (item) => {
  const qty = getQty(item.id);
  isProcessing.value[item.id] = true;
  emit('send-product', { 
    id: item.id, 
    quantity: qty, 
    item: item 
  }, () => {
    isProcessing.value[item.id] = false;
  });
};

const headers = computed(() => [
  { title: "PRODUCTO / PROVEEDOR", key: "name", sortable: true, width: "170px" },
  { title: "MI COSTO", key: "our_cost", sortable: false, width: "95px", align: 'end' },
  { title: "COSTO 1", key: "unit_cost_usd", sortable: true, width: "105px", align: 'end' },
  { title: "COSTO 2", key: "final_cost_usd", sortable: true, width: "105px", align: 'end' },
  { title: "CRÉDITO", key: "credit_days", sortable: true, width: "85px", align: 'center' },
  { title: "EXP", key: "expiration", sortable: true, width: "90px", align: 'center' },
  { title: "ACCIÓN", key: "actions", sortable: false, width: "110px", align: "end" },
]);
</script>

<template>
  <div class="comparator-products-container">
    <!-- Header de Sección y Búsqueda (Estandarizado) -->
    <VCard class="mb-4 rounded-lg border shadow-sm overflow-hidden bg-surface">
      <VCardText class="pa-4">
        <VRow align="center" no-gutters class="gap-2">
          <!-- Buscador Principal con botón integrado de Búsqueda Estricta -->
          <VCol cols="12" sm="7" md="8" lg="7" class="flex-grow-1">
            <VTextField
              :model-value="props.searchQuery"
              @update:model-value="(val) => emit('update:searchQuery', val ?? '')"
              placeholder="Buscar producto o proveedor..."
              clearable
              density="compact"
              hide-details
              prepend-inner-icon="tabler-search"
            >
              <template #append-inner>
                <VBtn
                  size="x-small"
                  :variant="props.isStrictSearch ? 'flat' : 'tonal'"
                  :color="props.isStrictSearch ? 'warning' : 'secondary'"
                  class="text-super-xs font-weight-bold px-2"
                  @click.stop="emit('update:isStrictSearch', !props.isStrictSearch)"
                >
                  <VIcon
                    :icon="props.isStrictSearch ? 'tabler-check' : 'tabler-switch-horizontal'"
                    size="12"
                    class="me-1"
                  />
                  {{ props.isStrictSearch ? 'Estricta' : 'Flexible' }}
                  <VTooltip activator="parent" location="top">
                    {{ props.isStrictSearch ? 'Modo Estricto (código/id exacto). Clic para cambiar a flexible.' : 'Modo Flexible (por palabras). Clic para cambiar a estricto.' }}
                  </VTooltip>
                </VBtn>
              </template>
            </VTextField>
          </VCol>

          <VSpacer />

          <!-- Acciones (Solo Iconos) -->
          <div class="d-flex align-center gap-1">
            <!-- Toggle Filtros -->
            <VBtn
              icon
              variant="tonal"
              :color="isAdvancedFiltersVisible ? 'primary' : 'secondary'"
              size="38"
              class="rounded-circle shadow-sm"
              @click="toggleAdvancedFilters"
            >
              <VIcon :icon="isAdvancedFiltersVisible ? 'tabler-filter-off' : 'tabler-filter'" size="20" />
              <VTooltip activator="parent" location="top">Filtros Avanzados</VTooltip>
              <VBadge
                v-if="hasActiveAdvancedFilters && !isAdvancedFiltersVisible"
                color="error"
                dot
                offset-x="2"
                offset-y="-2"
              />
            </VBtn>

            <!-- Sincronizar APIs (Movido desde el panel avanzado) -->
            <VBtn
              icon
              variant="tonal"
              color="info"
              size="38"
              class="rounded-circle shadow-sm"
              :disabled="props.isUpdatingAll"
              @click="emit('sync-apis')"
            >
              <VIcon
                :icon="props.isUpdatingAll ? 'tabler-loader-2' : 'tabler-cloud-download'"
                :class="{ 'spin-icon': props.isUpdatingAll }"
                size="20"
              />
              <VTooltip activator="parent" location="top">
                {{ props.isUpdatingAll ? 'Sincronizando APIs...' : 'Actualizar APIs' }}
              </VTooltip>
            </VBtn>

            <VDivider vertical class="mx-1 my-2 border-opacity-10" />

            <!-- Limpiar Filtros -->
            <VBtn
              icon
              variant="text"
              color="secondary"
              size="38"
              class="rounded-circle shadow-sm"
              @click="$emit('update:searchQuery', '')"
            >
              <VIcon icon="tabler-eraser" size="20" />
              <VTooltip activator="parent" location="top">Limpiar Filtros</VTooltip>
            </VBtn>

            <VDivider vertical class="mx-1 my-2 border-opacity-10" />

            <!-- Botón para Mostrar / Ocultar Necesidades IA -->
            <VBtn
              icon
              :variant="props.isNeedsVisible ? 'tonal' : 'elevated'"
              :color="props.isNeedsVisible ? 'primary' : 'primary'"
              size="38"
              class="rounded-circle shadow-sm"
              @click="emit('toggle-needs')"
            >
              <VIcon
                :icon="props.isNeedsVisible ? 'tabler-layout-sidebar-right-collapse' : 'tabler-layout-sidebar-right-expand'"
                size="20"
              />
              <VTooltip activator="parent" location="top">
                {{ props.isNeedsVisible ? 'Ocultar Necesidades IA' : 'Ver Necesidades IA' }}
              </VTooltip>
            </VBtn>
          </div>
        </VRow>

        <!-- Panel de Filtros Avanzados -->
        <VExpandTransition>
          <div v-show="isAdvancedFiltersVisible" class="pt-4 mt-4 border-t">
            <VRow dense align="center">
              <!-- Selecciones Principales en 1 Sola Línea -->
              <VCol cols="12" sm="6" md="3">
                <VAutocomplete
                  :model-value="props.selectedLaboratory"
                  :items="props.laboratories"
                  placeholder="Laboratorios"
                  item-title="name"
                  item-value="id"
                  multiple
                  chips
                  closable-chips
                  clearable
                  hide-details
                  density="compact"
                  prepend-inner-icon="tabler-flask"
                  @update:model-value="emit('update:selectedLaboratory', $event)"
                />
              </VCol>
              
              <VCol cols="12" sm="6" md="3">
                <VAutocomplete
                  :model-value="props.selectedGroup"
                  :items="props.groups"
                  placeholder="Grupos"
                  item-title="name"
                  item-value="id"
                  multiple
                  chips
                  closable-chips
                  clearable
                  hide-details
                  density="compact"
                  prepend-inner-icon="tabler-tags"
                  @update:model-value="emit('update:selectedGroup', $event)"
                />
              </VCol>

              <VCol cols="12" sm="6" md="3">
                <VSelect
                  :model-value="props.selectedOrigin"
                  :items="props.origins"
                  placeholder="Origen"
                  item-title="name"
                  item-value="id"
                  clearable
                  hide-details
                  density="compact"
                  prepend-inner-icon="tabler-map-pin"
                  @update:model-value="emit('update:selectedOrigin', $event)"
                />
              </VCol>

              <VCol cols="12" sm="6" md="3">
                <VAutocomplete
                  :model-value="props.selectedSupplier"
                  :items="props.suppliers"
                  placeholder="Proveedor Específico"
                  item-title="name"
                  item-value="id"
                  clearable
                  hide-details
                  density="compact"
                  prepend-inner-icon="tabler-building-warehouse"
                  @update:model-value="emit('update:selectedSupplier', $event)"
                />
              </VCol>

              <!-- Switches Principales -->
              <VCol cols="12" class="mt-2">
                <div class="d-flex flex-wrap ga-6 align-center">
                  <VSwitch
                    :model-value="props.enableDiscounts"
                    label="Usar Costo 2"
                    color="primary"
                    density="compact"
                    hide-details
                    @update:model-value="emit('update:enableDiscounts', $event)"
                  />
                  <span class="text-caption text-disabled">
                    {{ props.enableDiscounts ? 'Comparando y pidiendo con Costo 2' : 'Comparando y pidiendo con Costo 1' }}
                  </span>
                  <VSpacer />
                </div>
              </VCol>
            </VRow>
          </div>
        </VExpandTransition>
      </VCardText>
    </VCard>

    <!-- Alerta de Comparación -->
    <VAlert
      v-if="selectedProduct"
      type="info"
      variant="tonal"
      density="compact"
      class="mb-4 border-0"
      rounded="lg"
      icon="tabler-arrows-exchange"
    >
      <div class="text-xs">
        Comparando: <strong>{{ selectedProduct.name }}</strong>
        <span v-if="selectedProduct.current_unit_cost" class="opacity-70 ml-1">
          (${{ parseFloat(selectedProduct.current_unit_cost).toFixed(2) }})
        </span>
      </div>
    </VAlert>

    <!-- Tabla Principal (Unified VCard) -->
    <VCard class="rounded-lg border shadow-sm overflow-hidden bg-surface">
      <!-- Vista Desktop -->
      <div v-if="mdAndUp" class="d-none d-md-block">
        <VDataTableServer
          :items-per-page="props.itemsPerPage"
          :page="props.page"
          :headers="headers"
          :items="props.products"
          :items-length="props.totalProducts"
          :loading="props.loading"
          :sort-by="props.sortBy"
          @update:sort-by="emit('update:sortBy', $event)"
          hover
          density="compact"
          class="text-no-wrap premium-table"
          @update:options="(options) => emit('update:options', options)"
        >
          <template #item.name="{ item }">
            <div
              class="d-flex align-center gap-x-3 py-2"
              :class="{ 'opacity-60': item.is_active === false }"
              style="min-inline-size: 175px; white-space: normal !important;"
            >
              <v-avatar
                size="52"
                rounded="sm"
                color="white"
                class="flex-shrink-0 border bg-white"
                :class="{ 'cursor-pointer': Boolean(item.photo_url) }"
                @click.stop="openPhotoPreview(item)"
              >
                <v-img
                  v-if="item.photo_url"
                  :src="item.photo_url"
                  :alt="item.name"
                  contain
                />
                <v-icon
                  v-else
                  icon="tabler-photo-off"
                  size="22"
                  color="grey"
                />
              </v-avatar>
              <div class="d-flex flex-column">
                <div class="d-flex align-center flex-wrap gap-1 mb-1">
                <span
                  class="text-xs font-weight-black text-uppercase leading-tight"
                  :class="item.is_active === false ? 'text-disabled text-decoration-line-through' : 'text-high-emphasis'"
                  :title="item.name"
                >
                  {{ item.name.toUpperCase() }}
                </span>
                <VChip
                  v-if="item.is_active === false"
                  color="error"
                  size="x-small"
                  variant="tonal"
                  density="compact"
                  class="font-weight-bold ms-1"
                >
                  Desactivado
                </VChip>
              </div>
                
              <div class="d-flex align-center flex-wrap gap-x-2 text-super-xs font-weight-bold">
                <span v-if="item.active_ingredient" class="text-disabled uppercase">
                  {{ item.active_ingredient.toUpperCase() }}
                </span>
                <span v-if="item.active_ingredient && item.laboratory_name" class="text-disabled">|</span>
                <span v-if="item.laboratory_name" class="text-primary uppercase">
                  {{ item.laboratory_name.toUpperCase() }}
                </span>
                <span v-if="(item.laboratory_name || item.active_ingredient) && item.supplier_name" class="text-disabled">|</span>
                <div class="d-flex align-center gap-1">
                  <VIcon icon="tabler-building-warehouse" size="10" class="text-disabled" />
                  <span class="text-disabled uppercase">{{ item.supplier_name }}</span>
                </div>
              </div>
              </div>
            </div>
          </template>

          <template #item.our_cost="{ item }">
            <span v-if="parseFloat(selectedProduct?.current_unit_cost ?? selectedProduct?.unit_cost ?? item.our_cost_usd ?? 0) > 0" class="text-sm font-weight-medium text-disabled">
              ${{ formatUsd(selectedProduct?.current_unit_cost ?? selectedProduct?.unit_cost ?? item.our_cost_usd) }}
            </span>
            <span v-else class="text-disabled text-xs">—</span>
          </template>

          <template #item.unit_cost_usd="{ item }">
            <div class="d-flex flex-column align-end ga-1">
              <span
                class="text-sm font-weight-bold"
                :class="!props.enableDiscounts ? 'text-primary font-weight-black' : 'text-high-emphasis'"
              >
                ${{ formatUsd(item.unit_cost_usd) }}
              </span>

              <!-- Ahorro / Diferencia cuando se usa Costo 1 -->
              <div v-if="!props.enableDiscounts && getPriceDiff(item)">
                <VChip
                  :color="getPriceDiff(item).color"
                  size="x-small"
                  variant="tonal"
                  density="compact"
                  :prepend-icon="getPriceDiff(item).icon"
                  class="font-weight-bold text-super-xs"
                >
                  {{ props.isNeedsVisible ? getPriceDiff(item).shortLabel : getPriceDiff(item).label }}
                  <VTooltip activator="parent" location="top">
                    {{ getPriceDiff(item).label }}
                  </VTooltip>
                </VChip>
              </div>
            </div>
          </template>

          <template #item.final_cost_usd="{ item }">
            <div class="d-flex flex-column align-end ga-1">
              <span
                class="text-sm font-weight-bold"
                :class="props.enableDiscounts ? 'text-primary font-weight-black' : 'text-high-emphasis'"
              >
                ${{ formatUsd(parseFloat(item.final_cost_usd) > 0 ? item.final_cost_usd : item.unit_cost_usd) }}
              </span>

              <!-- Ahorro / Diferencia cuando se usa Costo 2 -->
              <div v-if="props.enableDiscounts && getPriceDiff(item)">
                <VChip
                  :color="getPriceDiff(item).color"
                  size="x-small"
                  variant="tonal"
                  density="compact"
                  :prepend-icon="getPriceDiff(item).icon"
                  class="font-weight-bold text-super-xs"
                >
                  {{ props.isNeedsVisible ? getPriceDiff(item).shortLabel : getPriceDiff(item).label }}
                  <VTooltip activator="parent" location="top">
                    {{ getPriceDiff(item).label }}
                  </VTooltip>
                </VChip>
              </div>
            </div>
          </template>

          <template #item.credit_days="{ item }">
            <VChip
              v-if="item.credit_days !== null && item.credit_days !== undefined"
              :color="Number(item.credit_days) > 0 ? 'info' : 'secondary'"
              size="x-small"
              variant="tonal"
              density="compact"
              class="font-weight-bold"
            >
              {{ Number(item.credit_days) > 0 ? `${item.credit_days} días` : 'Contado' }}
            </VChip>
            <span v-else class="text-disabled text-xs">—</span>
          </template>

          <template #item.expiration="{ item }">
            <span v-if="item.expiration" class="text-xs font-weight-medium">
              {{ item.expiration }}
            </span>
            <span v-else class="text-disabled text-xs">—</span>
          </template>

          <template #item.actions="{ item }">
            <div class="d-flex align-center justify-end ga-1">
              <!-- Acciones cuando está Activo -->
              <template v-if="item.is_active !== false">
                <VTextField
                  :model-value="getQty(item.id)"
                  @update:model-value="(val) => (rows[item.id] = Number(val))"
                  type="number"
                  variant="outlined"
                  density="compact"
                  hide-details
                  class="compact-qty-input"
                  :error="!!quantityErrors[item.id]"
                  @keydown="onQtyKeydown($event, item)"
                />
                <VBtn
                  icon="tabler-shopping-cart-plus"
                  variant="flat"
                  color="primary"
                  size="small"
                  class="rounded-circle shadow-sm"
                  :loading="isProcessing[item.id]"
                  @click="onActionClick(item)"
                >
                  <VIcon icon="tabler-shopping-cart-plus" size="18" />
                  <VTooltip activator="parent" location="top">Añadir al pedido</VTooltip>
                </VBtn>
              </template>

              <!-- Acciones cuando está Desactivado -->
              <template v-else>
                <VBtn
                  variant="tonal"
                  color="success"
                  size="small"
                  class="rounded-pill px-2 font-weight-bold"
                  :loading="isTogglingStatus[item.id]"
                  @click="onToggleStatusClick(item)"
                >
                  <VIcon icon="tabler-eye" size="16" class="me-1" />
                  Habilitar
                  <VTooltip activator="parent" location="top">Habilitar oferta</VTooltip>
                </VBtn>
              </template>
            </div>
          </template>

          <template #no-data>
            <div class="text-center py-8 text-disabled text-sm">Use el buscador para filtrar productos</div>
          </template>
        </VDataTableServer>
      </div>

      <!-- Vista Móvil (Cards) -->
      <div v-else class="d-md-none pa-4 bg-var-theme-background">
        <div v-if="loading" class="d-flex justify-center py-8">
          <VProgressCircular indeterminate color="primary" />
        </div>
        <div v-else-if="props.products.length === 0" class="text-center py-8 text-disabled text-sm">
          No hay productos disponibles
        </div>
        <div v-else class="d-flex flex-column gap-3">
          <VCard
            v-for="item in props.products"
            :key="item.id"
            class="mobile-card border shadow-none"
            :class="{ 'opacity-60': item.is_active === false }"
          >
            <VCardText class="pa-4">
              <div class="mb-3">
                <div class="d-flex align-center justify-space-between gap-1 mb-1">
                  <span
                    class="text-sm font-weight-black text-uppercase leading-tight"
                    :class="item.is_active === false ? 'text-disabled text-decoration-line-through' : 'text-high-emphasis'"
                  >
                    {{ item.name }}
                  </span>
                  <VChip
                    v-if="item.is_active === false"
                    color="error"
                    size="x-small"
                    variant="tonal"
                    density="compact"
                    class="font-weight-bold"
                  >
                    Desactivado
                  </VChip>
                </div>
                <div class="d-flex align-center flex-wrap gap-x-2 text-super-xs font-weight-bold">
                  <span v-if="item.active_ingredient" class="text-disabled uppercase">
                    {{ item.active_ingredient.toUpperCase() }}
                  </span>
                  <span v-if="item.active_ingredient && item.laboratory_name" class="text-disabled">|</span>
                  <span v-if="item.laboratory_name" class="text-primary uppercase">
                    {{ item.laboratory_name.toUpperCase() }}
                  </span>
                  <span v-if="(item.laboratory_name || item.active_ingredient) && item.supplier_name" class="text-disabled">|</span>
                  <div class="d-flex align-center gap-1">
                    <VIcon icon="tabler-building-warehouse" size="10" class="text-disabled" />
                    <span class="text-disabled uppercase">{{ item.supplier_name }}</span>
                  </div>
                </div>
              </div>

              <div class="d-flex justify-space-between align-center mb-3">
                <div class="d-flex flex-column">
                  <span class="text-xs text-disabled uppercase font-weight-bold">COSTO 1</span>
                  <span
                    class="text-sm font-weight-bold"
                    :class="!props.enableDiscounts ? 'text-primary font-weight-black' : 'text-high-emphasis'"
                  >
                    ${{ formatUsd(item.unit_cost_usd) }}
                  </span>
                </div>

                <div class="d-flex flex-column align-center">
                  <span class="text-xs text-disabled uppercase font-weight-bold">COSTO 2</span>
                  <span
                    class="text-sm font-weight-bold"
                    :class="props.enableDiscounts ? 'text-primary font-weight-black' : 'text-high-emphasis'"
                  >
                    ${{ formatUsd(parseFloat(item.final_cost_usd) > 0 ? item.final_cost_usd : item.unit_cost_usd) }}
                  </span>
                </div>

                <div class="d-flex flex-column align-end">
                  <span class="text-xs text-disabled uppercase font-weight-bold">DÍAS CRÉDITO</span>
                  <VChip
                    v-if="item.credit_days !== null && item.credit_days !== undefined"
                    :color="Number(item.credit_days) > 0 ? 'info' : 'secondary'"
                    size="x-small"
                    variant="tonal"
                    density="compact"
                    class="font-weight-bold mt-1"
                  >
                    {{ Number(item.credit_days) > 0 ? `${item.credit_days} días` : 'Contado' }}
                  </VChip>
                  <span v-else class="text-disabled text-xs">—</span>
                </div>
              </div>

              <div v-if="getPriceDiff(item)" class="mb-3">
                <VChip
                  :color="getPriceDiff(item).color"
                  size="x-small"
                  variant="tonal"
                  class="font-weight-bold w-full justify-center"
                  :prepend-icon="getPriceDiff(item).icon"
                >
                  {{ getPriceDiff(item).label }}
                </VChip>
              </div>

              <VDivider class="mb-3" />

              <div v-if="item.is_active !== false" class="d-flex align-center ga-2">
                <VTextField
                  :model-value="getQty(item.id)"
                  @update:model-value="(val) => (rows[item.id] = Number(val))"
                  type="number"
                  variant="outlined"
                  density="compact"
                  hide-details
                  label="Cant."
                  class="flex-grow-1"
                />
                <VBtn
                  color="primary"
                  icon="tabler-shopping-cart-plus"
                  size="small"
                  :loading="isProcessing[item.id]"
                  @click="onActionClick(item)"
                />
              </div>

              <div v-else class="d-flex justify-end">
                <VBtn
                  color="success"
                  variant="tonal"
                  block
                  size="small"
                  prepend-icon="tabler-eye"
                  :loading="isTogglingStatus[item.id]"
                  @click="onToggleStatusClick(item)"
                >
                  Habilitar Oferta
                </VBtn>
              </div>
            </VCardText>
          </VCard>

          <VPagination
            v-model="props.page"
            :length="Math.ceil(totalProducts / itemsPerPage)"
            :total-visible="3"
            density="compact"
            @update:model-value="(val) => emit('update:options', { page: val, itemsPerPage: itemsPerPage })"
          />
        </div>
      </div>
    </VCard>

    <!-- Diálogo de previsualización de foto -->
    <v-dialog
      v-model="previewPhoto.show"
      max-width="460"
    >
      <v-card class="rounded-xl overflow-hidden">
        <v-card-title class="d-flex align-center justify-space-between text-subtitle-1 font-weight-bold px-4 py-3 border-b">
          <span class="text-truncate">{{ previewPhoto.name }}</span>
          <v-btn
            icon="tabler-x"
            variant="text"
            size="small"
            @click="previewPhoto.show = false"
          />
        </v-card-title>
        <v-card-text class="pa-4 d-flex justify-center align-center bg-white">
          <v-img
            :src="previewPhoto.url"
            :alt="previewPhoto.name"
            max-height="360"
            contain
          />
        </v-card-text>
      </v-card>
    </v-dialog>
  </div>
</template>

<style scoped>
.premium-table :deep(th) {
  background-color: #fff !important;
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
  font-size: 0.75rem !important;
  font-weight: 700 !important;
  text-transform: uppercase !important;
  letter-spacing: 0.5px !important;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.08) !important;
}

.text-super-xs {
  font-size: 0.65rem !important;
  line-height: 1;
}

.text-xs { font-size: 0.75rem !important; }

.compact-qty-input {
  max-width: 60px;
}

.compact-qty-input :deep(.v-field__input) {
  padding-block: 4px;
  padding-inline: 4px;
  text-align: center;
  font-size: 0.85rem;
}

/* Ocultar flechas de incremento / decremento (spinners) */
.compact-qty-input :deep(input[type="number"]::-webkit-outer-spin-button),
.compact-qty-input :deep(input[type="number"]::-webkit-inner-spin-button) {
  -webkit-appearance: none;
  margin: 0;
}

.compact-qty-input :deep(input[type="number"]) {
  -moz-appearance: textfield;
  appearance: textfield;
}

.bg-var-theme-background {
  background-color: rgba(var(--v-border-color), 0.05);
}

.mobile-card {
  transition: all 0.2s ease;
}

.ga-2 { gap: 8px !important; }
</style>
