<script setup>
import AppEmptyState from "@/components/AppEmptyState.vue";
import LotsWithoutLocationMobileCards from "@/components/LotsWithoutLocationMobileCards.vue";
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { formatDateSimple } from "@/utils/formatters";
import { computed, onMounted, ref } from "vue";

const props = defineProps({
  lots: { type: Array, required: true },
  loading: { type: Boolean, default: false },
  totalLots: { type: Number, required: true },
  itemsPerPage: { type: Number, required: true },
  page: { type: Number, required: true },
  sortBy: { type: String, default: undefined },
  orderBy: { type: String, default: "asc" },
  lotWithError: { type: [Number, null], default: null },
  errorMessage: { type: String, default: "" },
});

const sortByModel = computed(() => {
  if (!props.sortBy) return [];
  return [{ key: props.sortBy, order: props.orderBy || "asc" }];
});

const emit = defineEmits(["update:options", "update-lot"]);

const editingLotId = ref(null);
const editingLocation = ref("");
const searchInput = ref("");
const currentEditingLot = ref(null);
const isSavingLocation = ref(false);

const locationsList = ref([]);
const loadingLocations = ref(false);

const fetchLocations = async () => {
  loadingLocations.value = true;
  try {
    const response = await axios.get("/locations");
    locationsList.value = response.data.data || response.data || [];
  } catch (error) {
    console.error("Error al cargar ubicaciones:", error);
    toast.error("No se pudieron cargar las ubicaciones.");
  } finally {
    loadingLocations.value = false;
  }
};

onMounted(() => {
  fetchLocations();
});

const headers = computed(() => [
  {
    title: "ID",
    key: "id",
    sortable: true,
    width: "1%",
    cellProps: { class: "col-compact-fit tabular-cell d-none d-sm-table-cell" },
    headerProps: { class: "col-compact-fit d-none d-sm-table-cell" },
  },
  {
    title: "Producto",
    key: "product.name",
    sortable: true,
    cellProps: { class: "col-product-fluid" },
    headerProps: { class: "col-product-fluid" },
  },
  {
    title: "# Lote",
    key: "lot_number",
    sortable: true,
    width: "1%",
    cellProps: { class: "col-compact-fit tabular-cell" },
    headerProps: { class: "col-compact-fit" },
  },
  {
    title: "Stock",
    key: "quantity",
    sortable: true,
    align: "end",
    width: "1%",
    cellProps: { class: "col-compact-fit tabular-cell" },
    headerProps: { class: "col-compact-fit" },
  },
  {
    title: "Vencimiento",
    key: "expiration_date",
    sortable: true,
    align: "end",
    width: "1%",
    cellProps: { class: "col-compact-fit tabular-cell" },
    headerProps: { class: "col-compact-fit" },
  },
  {
    title: "Ubicación",
    key: "location",
    sortable: false,
    width: "1%",
    cellProps: { class: "col-location-fit" },
    headerProps: { class: "col-location-fit" },
  },
  {
    title: "Acciones",
    key: "actions",
    sortable: false,
    align: "end",
    width: "1%",
    cellProps: { class: "col-compact-fit col-actions-sticky" },
    headerProps: { class: "col-compact-fit col-actions-sticky" },
  },
]);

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

const saveInlineEdit = async (lot) => {
  if (!editingLocation.value || !editingLocation.value.trim()) {
    toast.warning("Por favor ingrese una ubicación");
    return;
  }

  isSavingLocation.value = true;
  try {
    await emit("update-lot", {
      lot_id: lot.id,
      location: editingLocation.value.trim(),
    });
    cancelEdit();
  } catch (err) {
    console.error(err);
  } finally {
    isSavingLocation.value = false;
  }
};

const startEdit = (lot) => {
  editingLotId.value = lot.id;
  editingLocation.value = lot.location || "";
  currentEditingLot.value = lot;
  searchInput.value = "";
};

const cancelEdit = () => {
  editingLotId.value = null;
  editingLocation.value = "";
  currentEditingLot.value = null;
  searchInput.value = "";
  isSavingLocation.value = false;
};

const handleLocationSearch = (search) => {
  searchInput.value = search;
};

const formatStock = (quantity) => {
  const stock = Number(quantity ?? 0);
  return stock % 1 === 0 ? stock.toString() : stock.toFixed(2).replace(".", ",");
};
</script>

<template>
  <VCard class="rounded-lg border overflow-hidden bg-surface" elevation="0">
    <!-- Vista de tabla para escritorio -->
    <div class="d-none d-sm-block">
      <VDataTableServer
        :headers="headers"
        :items="props.lots"
        :items-length="props.totalLots"
        :items-per-page="props.itemsPerPage"
        :page="props.page"
        :loading="props.loading"
        :sort-by="sortByModel"
        class="lots-without-location-table"
        density="compact"
        item-value="id"
        @update:options="(opts) => emit('update:options', opts)"
      >
        <template #no-data>
          <AppEmptyState
            title="Todo ubicado"
            message="No se encontraron lotes pendientes de asignación de ubicación en almacén."
            icon="tabler-map-pin-check"
          />
        </template>

        <!-- ID en monospace gris neutro con enlace a trazabilidad -->
        <template #item.id="{ item }">
          <a
            :href="'/inventory/traceability?q=' + item.product?.id"
            target="_blank"
            class="id-mono id-link text-decoration-none text-medium-emphasis"
          >
            {{ item.id }}
          </a>
        </template>

        <!-- Producto: máx. 2 líneas con paridad visual respecto a ProductTable -->
        <template #item.product.name="{ item }">
          <div class="d-flex flex-column min-width-0 py-0">
            <span
              class="product-row-title text-high-emphasis text-truncate"
              :class="{
                'text-warning': item.product?.psychotropic == 1 || item.product?.psychotropic === true,
              }"
              :title="item.product?.name"
            >
              {{ item.product?.name || "—" }}
              <span v-if="item.product?.iva == 1 || item.product?.iva === true" class="text-caption text-medium-emphasis font-weight-regular"> (G)</span>
              <span v-if="item.product?.is_colombian_origin == 1 || item.product?.is_colombian_origin === true" class="text-caption text-medium-emphasis font-weight-regular"> (COL)</span>
            </span>
            <div class="d-flex align-center flex-wrap gap-1.5 product-meta-line min-width-0 mt-0-5">
              <span
                class="text-caption text-medium-emphasis text-truncate"
                style="max-inline-size: 200px;"
              >
                {{ item.product?.active_ingredient || item.product?.presentation || "Sin especificación" }}
              </span>
              <span
                class="lab-badge text-truncate"
                style="max-inline-size: 160px;"
              >
                {{ item.product?.laboratory?.name || "S/L" }}
              </span>
            </div>
          </div>
        </template>

        <!-- # Lote en monospace tabular -->
        <template #item.lot_number="{ item }">
          <span class="lot-mono font-weight-medium text-high-emphasis">
            {{ item.lot_number || "—" }}
          </span>
        </template>

        <!-- Stock con chip tonal semántico y tabular-nums -->
        <template #item.quantity="{ item }">
          <div class="text-end">
            <VChip
              :color="(item.quantity ?? 0) > 0 ? 'success' : 'error'"
              label
              size="x-small"
              variant="tonal"
              class="font-weight-semibold tabular-cell"
            >
              {{ formatStock(item.quantity) }}
            </VChip>
          </div>
        </template>

        <!-- Vencimiento: neutro para fechas lejanas; chip tonal solo si está próximo a vencer o vencido -->
        <template #item.expiration_date="{ item }">
          <div class="text-end">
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
          </div>
        </template>

        <!-- Ubicación accionable con edición inline compacta -->
        <template #item.location="{ item }">
          <template v-if="editingLotId === item.id">
            <div class="d-flex align-center gap-1">
              <VAutocomplete
                v-model="editingLocation"
                :items="locationsList"
                item-title="name"
                item-value="name"
                density="compact"
                variant="outlined"
                class="field-autocomplete-input"
                placeholder="Buscar ubicación..."
                clearable
                hide-details
                autofocus
                :loading="loadingLocations || isSavingLocation"
                :disabled="isSavingLocation"
                :error="props.lotWithError === item.id"
                @keydown.enter.prevent="saveInlineEdit(item)"
                @update:search="handleLocationSearch"
              />
              <VBtn
                icon
                variant="tonal"
                color="success"
                size="x-small"
                :loading="isSavingLocation"
                @click="saveInlineEdit(item)"
              >
                <VIcon icon="tabler-check" size="16" />
                <VTooltip activator="parent">Guardar ubicación</VTooltip>
              </VBtn>
              <VBtn
                icon
                variant="text"
                color="default"
                size="x-small"
                class="text-medium-emphasis"
                :disabled="isSavingLocation"
                @click="cancelEdit"
              >
                <VIcon icon="tabler-x" size="16" />
                <VTooltip activator="parent">Cancelar</VTooltip>
              </VBtn>
            </div>
          </template>
          <template v-else>
            <span
              v-if="item.location"
              class="location-pill d-inline-flex align-center gap-1 cursor-pointer"
              :title="`Ubicación: ${item.location}`"
              @click="startEdit(item)"
            >
              <VIcon icon="tabler-map-pin" size="11" class="location-pill__icon" />
              <span class="lot-mono">{{ item.location }}</span>
            </span>
            <VBtn
              v-else
              size="x-small"
              variant="outlined"
              color="default"
              prepend-icon="tabler-plus"
              class="text-none font-weight-medium assign-location-btn"
              @click="startEdit(item)"
            >
              Asignar ubicación
            </VBtn>
          </template>
        </template>

        <!-- Acciones con ícono neutro de trazo fino -->
        <template #item.actions="{ item }">
          <div class="d-flex align-center justify-end gap-1">
            <VBtn
              v-if="editingLotId !== item.id"
              icon
              variant="text"
              color="default"
              size="small"
              class="text-medium-emphasis action-icon-btn"
              @click="startEdit(item)"
            >
              <VIcon icon="tabler-map-pin" size="18" />
              <VTooltip activator="parent" location="top">Asignar ubicación</VTooltip>
            </VBtn>
          </div>
        </template>
      </VDataTableServer>
    </div>

    <!-- Vista de tarjetas para móviles -->
    <LotsWithoutLocationMobileCards
      :lots="props.lots"
      :loading="props.loading"
      :total-lots="props.totalLots"
      :items-per-page="props.itemsPerPage"
      :page="props.page"
      :sort-by="props.sortBy"
      :order-by="props.orderBy"
      :lot-with-error="props.lotWithError"
      :locations="locationsList"
      :loading-locations="loadingLocations"
      :editing-lot-id="editingLotId"
      v-model:editing-location="editingLocation"
      :is-saving="isSavingLocation"
      :search-input="searchInput"
      @update:options="(opts) => emit('update:options', opts)"
      @start-edit="startEdit"
      @cancel-edit="cancelEdit"
      @save-inline-edit="saveInlineEdit"
      @search-location="handleLocationSearch"
    />
  </VCard>
</template>

<style scoped>
.mt-0-5 {
  margin-top: 2px;
}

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
  font-size: 0.75rem;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.product-row-title {
  font-size: 0.875rem;
  font-weight: 600;
  line-height: 1.3;
  letter-spacing: -0.01em;
}

.product-meta-line {
  line-height: 1.35;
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

.action-icon-btn:hover {
  background-color: rgba(var(--v-theme-on-surface), 0.06);
}

.field-autocomplete-input {
  min-inline-size: 165px;
  max-inline-size: 220px;
}

.gap-1 { gap: 4px; }
.gap-1\.5 { gap: 6px; }

:deep(.lots-without-location-table) {
  inline-size: 100%;
}

:deep(.lots-without-location-table .v-table__wrapper) {
  inline-size: 100%;
  overflow-x: auto;
}

:deep(.lots-without-location-table table) {
  inline-size: 100% !important;
  min-inline-size: 0 !important;
}

:deep(.lots-without-location-table .col-compact-fit) {
  inline-size: 1%;
  white-space: nowrap !important;
}

:deep(.lots-without-location-table .col-location-fit) {
  inline-size: 1%;
  white-space: nowrap !important;
  min-inline-size: 170px;
}

:deep(.lots-without-location-table .col-product-fluid) {
  inline-size: auto;
  min-inline-size: 220px;
  max-inline-size: 0;
  overflow: hidden;
}

:deep(.lots-without-location-table .col-actions-sticky) {
  position: sticky;
  inset-inline-end: 0;
  background-color: rgb(var(--v-theme-surface)) !important;
  z-index: 1;
}

:deep(.lots-without-location-table thead .col-actions-sticky) {
  z-index: 2;
}

:deep(.lots-without-location-table th) {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
  font-size: 0.75rem !important;
  font-weight: 700 !important;
  text-transform: uppercase !important;
  padding-inline: 10px !important;
  white-space: nowrap;
}

/* Paridad exacta con la densidad compacta de ProductTable.vue */
:deep(.lots-without-location-table.v-table--density-compact) {
  --v-table-row-height: 36px;

  th,
  .v-data-table__th,
  .v-data-table-header th {
    height: 34px !important;
    padding-inline: 10px !important;
  }

  td,
  .v-data-table__td {
    padding-block: 2px !important;
    padding-inline: 10px !important;
    font-size: 0.78rem !important;
  }

  td:last-child:has(.v-btn--icon) .v-btn--icon,
  td.text-center:has(.v-btn--icon) .v-btn--icon {
    width: 28px !important;
    height: 28px !important;
    min-width: 28px !important;
    min-height: 28px !important;
  }
}
</style>
