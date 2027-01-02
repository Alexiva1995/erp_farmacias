<script setup>
import AppMobilePagination from "@/components/AppMobilePagination.vue";
import AppEmptyState from "@/components/AppEmptyState.vue";
import { formatDateSimple } from "@/utils/formatters";

const props = defineProps({
  lots: { type: Array, required: true },
  loading: { type: Boolean, default: false },
  totalLots: { type: Number, required: true },
  itemsPerPage: { type: Number, required: true },
  page: { type: Number, required: true },
  sortBy: { type: String, default: undefined },
  orderBy: { type: String, default: "asc" },
  lotWithError: { type: [Number, null], default: null },
  locations: { type: Array, default: () => [] },
  loadingLocations: { type: Boolean, default: false },
  editingLotId: { type: [Number, null], default: null },
  editingLocation: { type: String, default: "" },
  isSaving: { type: Boolean, default: false },
  searchInput: { type: String, default: "" },
});

const emit = defineEmits([
  "update:editingLocation",
  "update:options",
  "start-edit",
  "cancel-edit",
  "save-inline-edit",
  "search-location",
]);

const getLotId = (lot) => lot?.lot_id ?? lot?.id;

const formatStock = (quantity) => {
  const stock = Number(quantity ?? 0);
  return stock % 1 === 0 ? stock.toString() : stock.toFixed(2).replace(".", ",");
};

// Determina el estado tonal de vencimiento (solo warning/error cuando aplica)
const getExpirationStatus = (rawDate) => {
  if (!rawDate) return null;
  const exp = new Date(rawDate);
  if (Number.isNaN(exp.getTime())) return null;
  const diffDays = Math.ceil((exp.getTime() - Date.now()) / (1000 * 60 * 60 * 24));
  if (diffDays <= 60) return "error";
  if (diffDays <= 180) return "warning";
  return null;
};
</script>

<template>
  <div class="d-block d-sm-none pa-2">
    <VProgressLinear v-if="props.loading" indeterminate color="primary" class="mb-2" />
    
    <div v-if="props.lots.length === 0 && !props.loading" class="text-center py-8 text-medium-emphasis">
      <AppEmptyState
        title="Todo ubicado"
        message="No se encontraron lotes pendientes de asignación de ubicación en almacén."
        icon="tabler-map-pin-check"
      />
    </div>

    <div v-else class="d-flex flex-column gap-2">
      <VCard
        v-for="item in props.lots"
        :key="getLotId(item)"
        class="border rounded-lg bg-surface pa-3"
        elevation="0"
      >
        <div class="d-flex align-center justify-space-between mb-1.5 gap-2">
          <div class="d-flex align-center gap-1.5 min-width-0">
            <a
              :href="'/inventory/traceability?q=' + item.product?.id"
              target="_blank"
              class="id-mono id-link text-decoration-none text-medium-emphasis flex-shrink-0"
            >
              {{ item.id }}
            </a>
            <span class="lab-badge text-truncate mobile-lab-truncate">
              {{ item.product?.laboratory?.name || "S/L" }}
            </span>
          </div>
          <VChip
            :color="(item.quantity ?? 0) > 0 ? 'success' : 'error'"
            label
            size="x-small"
            variant="tonal"
            class="font-weight-semibold tabular-cell flex-shrink-0"
          >
            {{ formatStock(item.quantity) }} uds.
          </VChip>
        </div>

        <div
          class="product-row-title text-high-emphasis text-truncate"
          :class="{ 'text-warning': item.product?.psychotropic == 1 || item.product?.psychotropic === true }"
        >
          {{ item.product?.name || "—" }}
          <span v-if="item.product?.iva == 1 || item.product?.iva === true" class="text-caption text-medium-emphasis font-weight-regular"> (G)</span>
          <span v-if="item.product?.is_colombian_origin == 1 || item.product?.is_colombian_origin === true" class="text-caption text-medium-emphasis font-weight-regular"> (COL)</span>
        </div>

        <div class="d-flex align-center justify-space-between text-caption text-medium-emphasis mt-1">
          <span>
            Lote:
            <span class="lot-mono font-weight-medium text-high-emphasis">{{ item.lot_number || "—" }}</span>
          </span>
          <span class="d-inline-flex align-center gap-1">
            <span>Vence:</span>
            <VChip
              v-if="getExpirationStatus(item.expiration_date)"
              :color="getExpirationStatus(item.expiration_date)"
              label
              size="x-small"
              variant="tonal"
              class="font-weight-semibold tabular-cell"
            >
              {{ formatDateSimple(item.expiration_date) }}
            </VChip>
            <span v-else class="tabular-cell text-medium-emphasis">
              {{ formatDateSimple(item.expiration_date) }}
            </span>
          </span>
        </div>

        <!-- Formulario de edición móvil inline -->
        <div v-if="props.editingLotId === getLotId(item)" class="mt-3 pt-2 border-t d-flex flex-column gap-2">
          <VAutocomplete
            :model-value="props.editingLocation"
            :items="props.locations"
            item-title="name"
            item-value="name"
            label="Asignar ubicación"
            density="compact"
            variant="outlined"
            hide-details
            placeholder="Buscar ubicación..."
            :loading="props.loadingLocations || props.isSaving"
            :disabled="props.isSaving"
            :error="props.lotWithError === getLotId(item)"
            @update:model-value="(val) => emit('update:editingLocation', val)"
            @update:search="(val) => emit('search-location', val)"
            @keydown.enter.prevent="emit('save-inline-edit', item)"
          />
          <div class="d-flex gap-2 justify-end mt-1">
            <VBtn
              size="small"
              variant="outlined"
              color="default"
              class="text-none"
              :disabled="props.isSaving"
              @click="emit('cancel-edit')"
            >
              Cancelar
            </VBtn>
            <VBtn
              size="small"
              variant="flat"
              color="primary"
              class="text-none font-weight-medium"
              :loading="props.isSaving"
              @click="emit('save-inline-edit', item)"
            >
              Guardar ubicación
            </VBtn>
          </div>
        </div>

        <div v-else class="d-flex align-center justify-space-between mt-2 pt-2 border-t">
          <span
            v-if="item.location"
            class="location-pill d-inline-flex align-center gap-1 cursor-pointer"
            @click="emit('start-edit', item)"
          >
            <VIcon icon="tabler-map-pin" size="11" class="location-pill__icon" />
            <span class="lot-mono">{{ item.location }}</span>
          </span>
          <span v-else class="text-caption text-medium-emphasis">Sin ubicación</span>

          <VBtn
            size="x-small"
            variant="outlined"
            color="default"
            prepend-icon="tabler-plus"
            class="text-none font-weight-medium assign-location-btn"
            @click="emit('start-edit', item)"
          >
            {{ item.location ? "Cambiar ubicación" : "Asignar ubicación" }}
          </VBtn>
        </div>
      </VCard>
    </div>

    <!-- Paginación móvil -->
    <div class="mt-4">
      <AppMobilePagination
        :page="props.page"
        :items-per-page="props.itemsPerPage"
        :total-items="props.totalLots"
        :loading="props.loading"
        :sort-by="typeof props.sortBy === 'string' ? props.sortBy : (props.sortBy?.[0]?.key || undefined)"
        :order-by="props.orderBy"
        @change="(options) => emit('update:options', options)"
      />
    </div>
  </div>
</template>

<style scoped>
.tabular-cell {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.id-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-size: 0.75rem;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.id-link:hover {
  color: rgb(var(--v-theme-primary)) !important;
}

.lot-mono {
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
}

:global(.v-theme--dark) .lab-badge {
  background-color: rgba(var(--v-theme-primary), 0.16);
}

.location-pill {
  font-size: 0.7rem;
  font-weight: 600;
  color: rgb(30, 58, 138);
  background-color: rgba(30, 58, 138, 0.08);
  border: 1px solid rgba(30, 58, 138, 0.14);
  padding: 0 5px;
  border-radius: 4px;
  line-height: 1.4;
}

.location-pill__icon {
  color: inherit;
  opacity: 0.85;
}

:global(.v-theme--dark) .location-pill {
  color: rgb(191, 219, 254);
  background-color: rgba(147, 197, 253, 0.14);
  border-color: rgba(147, 197, 253, 0.22);
}

.assign-location-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
}

.assign-location-btn:hover {
  background-color: rgba(var(--v-theme-on-surface), 0.05);
}

.gap-1 { gap: 4px; }
.gap-1\.5 { gap: 6px; }
.gap-2 { gap: 8px; }

.mobile-lab-truncate {
  max-inline-size: 160px;
}
</style>
