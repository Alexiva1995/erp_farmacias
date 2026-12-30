<script setup>
import AppEmptyState from "@/components/AppEmptyState.vue";
import AppMobilePagination from "@/components/AppMobilePagination.vue";

const props = defineProps({
  products: { type: Array, required: true },
  loading: { type: Boolean, default: false },
  totalProduct: { type: Number, required: true },
  itemsPerPage: { type: Number, required: true },
  page: { type: Number, required: true },
  sortBy: { type: String, default: undefined },
  orderBy: { type: String, default: "asc" },
  productWithError: { type: [Number, null], default: null },
  laboratories: { type: Array, default: () => [] },
  origins: { type: Array, default: () => [] },
  isRestaurant: { type: Boolean, default: false },
  editingProductId: { type: [Number, null], default: null },
  editingBarcode: { type: String, default: "" },
  editingLaboratoryId: { type: [Number, null], default: null },
  editingOriginId: { type: [Number, null], default: null },
  isSaving: { type: Boolean, default: false },
  searchInput: { type: String, default: "" },
  canEdit: { type: Boolean, default: true },
});

const emit = defineEmits([
  "update:editingBarcode",
  "update:editingLaboratoryId",
  "update:editingOriginId",
  "update:options",
  "start-edit",
  "cancel-edit",
  "save-inline-edit",
  "open-scanner",
  "search-laboratory",
  "search-origin",
  "create-laboratory",
  "create-origin",
]);

const isGenericLabName = (name) => {
  const normalized = String(name || "").trim().toUpperCase();
  return normalized === "" || normalized === "S/L" || normalized === "SIN LABORATORIO";
};

const isMissing = (product, field) => {
  if (!product) return false;
  if (field === "barcode") return !String(product.barcode || "").trim();
  if (field === "laboratory") return !product.laboratory_id || isGenericLabName(product.laboratory?.name);
  if (field === "origin") return !props.isRestaurant && !product.origin_id;
  return false;
};
</script>

<template>
  <div class="d-block d-sm-none pa-2">
    <VProgressLinear v-if="props.loading" indeterminate color="primary" class="mb-2" />

    <div v-if="props.products.length === 0 && !props.loading" class="text-center py-8 text-disabled">
      <AppEmptyState
        title="Todo completo"
        message="No se encontraron productos pendientes de código de barras, laboratorio u origen."
        icon="tabler-circle-check"
      />
    </div>

    <div v-else class="d-flex flex-column gap-2">
      <VCard
        v-for="item in props.products"
        :key="item.id"
        class="border rounded-lg bg-surface pa-3 shadow-none"
      >
        <div class="d-flex align-center justify-space-between mb-1">
          <div class="d-flex align-center gap-2 min-width-0">
            <span class="id-mono text-medium-emphasis">#{{ item.id }}</span>
            <span
              v-if="!isMissing(item, 'laboratory')"
              class="lab-badge text-truncate"
            >
              {{ item.laboratory?.name }}
            </span>
          </div>
          <VBtn
            v-if="props.canEdit && props.editingProductId !== item.id"
            icon
            variant="text"
            color="default"
            size="small"
            class="text-medium-emphasis"
            @click="emit('start-edit', item)"
          >
            <VIcon icon="tabler-edit" size="18" />
            <VTooltip activator="parent" location="top">Completar datos</VTooltip>
          </VBtn>
        </div>

        <h4 class="product-row-title text-high-emphasis mb-1 text-truncate">
          {{ item.name || "—" }}
        </h4>
        <div class="text-caption text-medium-emphasis text-truncate mb-2">
          {{ item.active_ingredient || item.presentation || "Sin especificación" }}
        </div>

        <!-- Formulario de edición móvil inline -->
        <div v-if="props.editingProductId === item.id" class="mt-2 pt-2 border-t d-flex flex-column gap-2">
          <VTextField
            v-if="isMissing(item, 'barcode')"
            :model-value="props.editingBarcode"
            density="compact"
            variant="outlined"
            label="Código de barras"
            placeholder="Escribir código..."
            hide-details
            append-inner-icon="tabler-camera"
            :error="props.productWithError === item.id"
            @update:model-value="(val) => emit('update:editingBarcode', val)"
            @click:append-inner="emit('open-scanner', item)"
          />
          <VAutocomplete
            v-if="isMissing(item, 'laboratory')"
            :model-value="props.editingLaboratoryId"
            :items="props.laboratories"
            item-title="name"
            item-value="id"
            :label="props.isRestaurant ? 'Marca' : 'Laboratorio'"
            density="compact"
            variant="outlined"
            hide-details
            placeholder="Buscar o crear..."
            @update:model-value="(val) => emit('update:editingLaboratoryId', val)"
            @update:search="(val) => emit('search-laboratory', val)"
            @keydown.enter.prevent="emit('create-laboratory')"
          />
          <VAutocomplete
            v-if="isMissing(item, 'origin') && !props.isRestaurant"
            :model-value="props.editingOriginId"
            :items="props.origins"
            item-title="name"
            item-value="id"
            label="Origen"
            density="compact"
            variant="outlined"
            hide-details
            placeholder="Buscar o crear..."
            @update:model-value="(val) => emit('update:editingOriginId', val)"
            @update:search="(val) => emit('search-origin', val)"
            @keydown.enter.prevent="emit('create-origin')"
          />
          <div class="d-flex gap-2 justify-end mt-1">
            <VBtn
              size="small"
              variant="outlined"
              color="default"
              :disabled="props.isSaving"
              @click="emit('cancel-edit')"
            >
              Cancelar
            </VBtn>
            <VBtn
              size="small"
              color="primary"
              :loading="props.isSaving"
              @click="emit('save-inline-edit', item)"
            >
              Guardar
            </VBtn>
          </div>
        </div>

        <!-- Resumen de campos faltantes -->
        <div v-else class="d-flex flex-wrap align-center gap-1 pt-2 border-t">
          <VChip
            v-if="isMissing(item, 'barcode')"
            size="x-small"
            color="warning"
            variant="tonal"
            class="font-weight-medium"
          >
            Falta código
          </VChip>
          <span v-else class="barcode-mono text-caption text-medium-emphasis">
            {{ item.barcode }}
          </span>

          <VChip
            v-if="isMissing(item, 'laboratory')"
            size="x-small"
            color="warning"
            variant="tonal"
            class="font-weight-medium"
          >
            {{ props.isRestaurant ? "Falta marca" : "Falta laboratorio" }}
          </VChip>

          <VChip
            v-if="isMissing(item, 'origin') && !props.isRestaurant"
            size="x-small"
            color="warning"
            variant="tonal"
            class="font-weight-medium"
          >
            Falta origen
          </VChip>
          <span v-else-if="!props.isRestaurant && item.origin?.name" class="text-caption text-medium-emphasis">
            · {{ item.origin.name }}
          </span>
        </div>
      </VCard>
    </div>

    <!-- Paginación móvil -->
    <div class="mt-4">
      <AppMobilePagination
        :page="props.page"
        :items-per-page="props.itemsPerPage"
        :total-items="props.totalProduct"
        :loading="props.loading"
        :sort-by="typeof props.sortBy === 'string' ? props.sortBy : (props.sortBy?.[0]?.key || undefined)"
        :order-by="props.orderBy"
        @change="(options) => emit('update:options', options)"
      />
    </div>
  </div>
</template>

<style scoped>
.gap-1 { gap: 4px !important; }
.gap-2 { gap: 8px !important; }

.id-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-size: 0.75rem;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.barcode-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.product-row-title {
  font-size: 0.875rem;
  font-weight: 600;
  line-height: 1.3;
  letter-spacing: -0.01em;
}

.lab-badge {
  font-size: 0.72rem;
  font-weight: 600;
  color: rgb(var(--v-theme-primary));
  background-color: rgba(var(--v-theme-primary), 0.08);
  padding: 1px 6px;
  border-radius: 4px;
  line-height: 1.35;
  max-inline-size: 160px;
}

:global(.v-theme--dark) .lab-badge {
  background-color: rgba(var(--v-theme-primary), 0.16);
}
</style>
