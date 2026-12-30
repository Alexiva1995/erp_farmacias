<script setup>
import AppEmptyState from "@/components/AppEmptyState.vue";
import AppMobilePagination from "@/components/AppMobilePagination.vue";
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { formatDateSimple } from "@/utils/formatters";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { computed, ref } from "vue";

const props = defineProps({
  products: { type: Array, required: true },
  loading: { type: Boolean, default: false },
  totalProduct: { type: Number, required: true },
  itemsPerPage: { type: Number, required: true },
  page: { type: Number, required: true },
  productWithError: { type: [Number, null], default: null },
  groups: { type: Array, default: () => [] },
});

const emit = defineEmits(["update:options", "update-product", "group-created"]);
const brandingStore = useBrandingStore();

const editingProductId = ref(null);
const editingValue = ref(null);
const searchInput = ref("");
const currentEditingProduct = ref(null);
const isSavingProductGroup = ref(false);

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
    key: "name",
    sortable: true,
    cellProps: { class: "col-product-fluid" },
    headerProps: { class: "col-product-fluid" },
  },
  {
    title: "Grupo",
    key: "group",
    sortable: true,
    cellProps: { class: "col-group-fluid" },
    headerProps: { class: "col-group-fluid" },
  },
  {
    title: "Stock",
    key: "stock_calculado",
    sortable: true,
    align: "end",
    width: "1%",
    cellProps: { class: "col-compact-fit tabular-cell" },
    headerProps: { class: "col-compact-fit" },
  },
  {
    title: "Acciones",
    key: "actions",
    sortable: false,
    align: "end",
    width: "1%",
    cellProps: { class: "col-compact-fit" },
    headerProps: { class: "col-compact-fit" },
  },
]);

const createGroup = async (name) => {
  try {
    const response = await axios.post("/groups", { name });
    toast.success("Grupo creado con éxito");
    const newGroup = response.data.group || response.data.data || response.data;
    emit("group-created", newGroup);
    return newGroup;
  } catch (err) {
    if (err.response?.status === 422) {
      const errorMessage = err.response.data?.errors?.name?.[0] || err.response.data?.message || "Error al crear el grupo";
      toast.error(errorMessage);
    } else {
      toast.error("Error al crear el grupo");
    }
    throw err;
  }
};

const saveInlineEdit = async (product) => {
  isSavingProductGroup.value = true;
  try {
    await emit("update-product", {
      id: product.id,
      group_id: editingValue.value,
    });
    cancelEdit();
  } catch (err) {
    console.error(err);
  } finally {
    isSavingProductGroup.value = false;
  }
};

const startEdit = (product) => {
  editingProductId.value = product.id;
  editingValue.value = product.group_id || null;
  currentEditingProduct.value = product;
  searchInput.value = "";
};

const cancelEdit = () => {
  editingProductId.value = null;
  editingValue.value = null;
  currentEditingProduct.value = null;
  searchInput.value = "";
  isSavingProductGroup.value = false;
};

const handleGroupSearch = (search) => {
  searchInput.value = search;
};

const handleCreateGroupOnEnter = async () => {
  if (!searchInput.value || !searchInput.value.trim()) return;

  const groupName = searchInput.value.trim();
  const exists = props.groups.some(
    (group) => group.name.toLowerCase() === groupName.toLowerCase()
  );

  if (exists) {
    toast.error("Ya existe un grupo con ese nombre");
    return;
  }

  try {
    const newGroup = await createGroup(groupName);
    editingValue.value = newGroup.id;
    if (currentEditingProduct.value) {
      await saveInlineEdit(currentEditingProduct.value);
    }
  } catch (err) {
    console.error(err);
  }
};

const formatStock = (item) => {
  const stock = Number(item.stock_calculado ?? 0);
  return stock % 1 === 0 ? stock.toString() : stock.toFixed(2).replace(".", ",");
};

const getMergedLots = (lots) => {
  if (!Array.isArray(lots) || lots.length === 0) return [];

  const map = new Map();
  for (const lot of lots) {
    if (!lot) continue;
    const lotNum = String(lot.lot_number || "").trim();
    const expDate = String(lot.expiration_date || "").split("T")[0].trim();
    const loc = String(lot.location || "").trim();
    const key = `${lotNum}|${expDate}|${loc}`;

    if (map.has(key)) {
      const existing = map.get(key);
      existing.quantity = (Number(existing.quantity) || 0) + (Number(lot.quantity) || 0);
    } else {
      map.set(key, {
        id: lot.id,
        lot_number: lot.lot_number,
        expiration_date: lot.expiration_date,
        location: lot.location,
        quantity: Number(lot.quantity) || 0,
      });
    }
  }

  const result = Array.from(map.values());
  const positiveLots = result.filter((l) => l.quantity > 0);
  return positiveLots.length > 0 ? positiveLots : result;
};
</script>

<template>
  <VCard class="rounded-lg border overflow-hidden bg-surface" elevation="0">
    <!-- Tabla de escritorio -->
    <div class="d-none d-sm-block">
      <VDataTableServer
        :headers="headers"
        :items="props.products"
        :items-length="props.totalProduct"
        :items-per-page="props.itemsPerPage"
        :page="props.page"
        :loading="props.loading"
        class="products-without-group-table"
        density="compact"
        item-value="id"
        @update:options="(opts) => emit('update:options', opts)"
      >
        <template #no-data>
          <AppEmptyState
            title="Todo organizado"
            message="No se encontraron productos pendientes de asignación de grupo."
            icon="tabler-packages"
          />
        </template>

        <!-- ID en monospace gris neutro -->
        <template #item.id="{ item }">
          <a
            :href="'/inventory/traceability?q=' + item.id"
            target="_blank"
            class="id-mono id-link text-decoration-none text-medium-emphasis"
          >
            {{ item.id }}
          </a>
        </template>

        <!-- Producto: máx. 2 líneas con paridad visual respecto a ProductTable -->
        <template #item.name="{ item }">
          <div class="d-flex flex-column min-width-0 py-0">
            <span
              class="product-row-title text-high-emphasis text-truncate"
              :class="{
                'text-warning': item.psychotropic == 1 || item.psychotropic === true,
              }"
              :title="item.name"
            >
              {{ item.name || "—" }}
              <span v-if="item.iva == 1 || item.iva === true" class="text-caption text-medium-emphasis font-weight-regular"> (G)</span>
              <span v-if="item.is_colombian_origin == 1 || item.is_colombian_origin === true" class="text-caption text-medium-emphasis font-weight-regular"> (COL)</span>
            </span>
            <div class="d-flex align-center flex-wrap gap-1.5 product-meta-line min-width-0 mt-0-5">
              <span
                class="text-caption text-medium-emphasis text-truncate"
                style="max-inline-size: 200px;"
              >
                {{ item.active_ingredient || item.presentation || "Sin especificación" }}
              </span>
              <span
                class="lab-badge text-truncate"
                style="max-inline-size: 160px;"
              >
                {{ item.laboratory?.name || "S/L" }}
              </span>
            </div>
          </div>
        </template>

        <!-- Columna Grupo con edición inline interactiva -->
        <template #item.group="{ item }">
          <template v-if="editingProductId === item.id">
            <div class="d-flex align-center gap-1">
              <VAutocomplete
                v-model="editingValue"
                :items="props.groups"
                item-title="name"
                item-value="id"
                variant="outlined"
                density="compact"
                hide-details
                class="group-inline-select"
                placeholder="Buscar o crear grupo..."
                clearable
                autofocus
                :loading="isSavingProductGroup"
                :disabled="isSavingProductGroup"
                :error="props.productWithError === item.id"
                @keydown.enter.prevent="
                  searchInput && searchInput.trim() && !editingValue
                    ? handleCreateGroupOnEnter()
                    : saveInlineEdit(item)
                "
                @update:search="handleGroupSearch"
                :no-data-text="
                  searchInput && searchInput.trim()
                    ? 'Presiona Enter para crear ' + searchInput
                    : 'No hay grupos disponibles.'
                "
              />
              <VBtn
                icon
                variant="tonal"
                color="success"
                size="x-small"
                :loading="isSavingProductGroup"
                @click="saveInlineEdit(item)"
              >
                <VIcon icon="tabler-check" size="16" />
                <VTooltip activator="parent">Guardar</VTooltip>
              </VBtn>
              <VBtn
                icon
                variant="text"
                color="default"
                size="x-small"
                class="text-medium-emphasis"
                :disabled="isSavingProductGroup"
                @click="cancelEdit"
              >
                <VIcon icon="tabler-x" size="16" />
                <VTooltip activator="parent">Cancelar</VTooltip>
              </VBtn>
            </div>
          </template>
          <template v-else>
            <VChip
              v-if="item.group?.name"
              size="small"
              variant="tonal"
              color="primary"
              class="font-weight-medium cursor-pointer"
              @click="startEdit(item)"
            >
              {{ item.group.name }}
            </VChip>
            <VBtn
              v-else
              size="x-small"
              variant="outlined"
              color="default"
              prepend-icon="tabler-plus"
              class="text-none font-weight-medium assign-group-btn"
              @click="startEdit(item)"
            >
              Asignar grupo
            </VBtn>
          </template>
        </template>

        <!-- Stock con chip tonal semántico y tabular-nums -->
        <template #item.stock_calculado="{ item }">
          <div class="text-end">
            <VMenu
              v-if="item.lots && item.lots.length > 0 && brandingStore.settings?.enable_lots !== false"
              open-on-hover
              location="bottom end"
              offset="8px"
            >
              <template #activator="{ props: menuProps }">
                <VChip
                  v-bind="menuProps"
                  :color="item.stock_calculado > 0 ? 'success' : 'error'"
                  label
                  size="x-small"
                  variant="tonal"
                  class="font-weight-semibold tabular-cell cursor-pointer hover-chip"
                >
                  {{ formatStock(item) }}
                  <VIcon icon="tabler-info-circle" size="12" class="ms-1" />
                </VChip>
              </template>
              <VCard min-width="280" class="rounded-lg border pa-3 bg-surface" elevation="2">
                <div class="text-caption font-weight-semibold text-high-emphasis mb-2 d-flex align-center gap-1">
                  <VIcon icon="tabler-clipboard-list" size="14" class="text-medium-emphasis" />
                  Desglose de lotes
                </div>
                <VDivider class="mb-2" />
                <div style="max-height: 180px; overflow-y: auto;">
                  <div
                    v-for="lot in getMergedLots(item.lots)"
                    :key="`${lot.lot_number}_${lot.expiration_date}`"
                    class="d-flex align-center justify-space-between py-1 border-bottom-light gap-3"
                  >
                    <div class="d-flex flex-column text-left">
                      <span class="text-caption font-weight-semibold text-high-emphasis">Lote: {{ lot.lot_number }}</span>
                      <span class="text-super-xs text-medium-emphasis tabular-cell">Exp: {{ formatDateSimple(lot.expiration_date) }}</span>
                    </div>
                    <VChip
                      size="x-small"
                      label
                      variant="outlined"
                      class="font-weight-semibold tabular-cell text-high-emphasis"
                    >
                      {{ lot.quantity }} uds.
                    </VChip>
                  </div>
                </div>
              </VCard>
            </VMenu>
            <VChip
              v-else
              :color="item.stock_calculado > 0 ? 'success' : 'error'"
              label
              size="x-small"
              variant="tonal"
              class="font-weight-semibold tabular-cell"
            >
              {{ formatStock(item) }}
            </VChip>
          </div>
        </template>

        <!-- Columna Acciones con botón neutro -->
        <template #item.actions="{ item }">
          <div class="d-flex align-center justify-end gap-1">
            <VBtn
              v-if="editingProductId !== item.id"
              icon
              variant="text"
              color="default"
              size="small"
              class="text-medium-emphasis action-icon-btn"
              @click="startEdit(item)"
            >
              <VIcon icon="tabler-edit" size="18" />
              <VTooltip activator="parent" location="top">Asignar grupo</VTooltip>
            </VBtn>
          </div>
        </template>
      </VDataTableServer>
    </div>

    <!-- Tarjetas móviles -->
    <div class="d-block d-sm-none pa-2">
      <VProgressLinear v-if="props.loading" indeterminate color="primary" class="mb-2" />

      <div v-if="props.products.length === 0 && !props.loading" class="text-center py-8 text-medium-emphasis">
        <AppEmptyState
          title="Todo organizado"
          message="No se encontraron productos pendientes de asignación de grupo."
          icon="tabler-packages"
        />
      </div>

      <div v-else class="d-flex flex-column gap-2">
        <VCard
          v-for="item in props.products"
          :key="item.id"
          class="border rounded-lg bg-surface pa-3"
          elevation="0"
        >
          <div class="d-flex align-center justify-space-between mb-1.5 gap-2">
            <div class="d-flex align-center gap-1.5 min-width-0">
              <span class="id-mono text-medium-emphasis">#{{ item.id }}</span>
              <span class="lab-badge text-truncate" style="max-inline-size: 160px;">
                {{ item.laboratory?.name || "S/L" }}
              </span>
            </div>
            <VChip
              :color="item.stock_calculado > 0 ? 'success' : 'error'"
              label
              size="x-small"
              variant="tonal"
              class="font-weight-semibold tabular-cell flex-shrink-0"
            >
              {{ formatStock(item) }} uds.
            </VChip>
          </div>

          <div class="product-row-title text-high-emphasis text-truncate">
            {{ item.name || "—" }}
          </div>
          <div class="text-caption text-medium-emphasis text-truncate mt-0-5">
            {{ item.active_ingredient || item.presentation || "Sin especificación" }}
          </div>

          <div v-if="editingProductId === item.id" class="mt-3 pt-2 border-t">
            <VAutocomplete
              v-model="editingValue"
              :items="props.groups"
              item-title="name"
              item-value="id"
              label="Asignar grupo"
              variant="outlined"
              density="compact"
              hide-details
              class="mb-2"
              placeholder="Buscar o crear grupo..."
              :loading="isSavingProductGroup"
              :disabled="isSavingProductGroup"
              @update:search="handleGroupSearch"
              @keydown.enter.prevent="handleCreateGroupOnEnter"
            />
            <div class="d-flex gap-2 justify-end">
              <VBtn
                size="small"
                variant="outlined"
                color="default"
                class="text-none"
                :disabled="isSavingProductGroup"
                @click="cancelEdit"
              >
                Cancelar
              </VBtn>
              <VBtn
                size="small"
                variant="flat"
                color="primary"
                class="text-none font-weight-medium"
                :loading="isSavingProductGroup"
                @click="saveInlineEdit(item)"
              >
                Guardar
              </VBtn>
            </div>
          </div>

          <div v-else class="d-flex align-center justify-end mt-2 pt-2 border-t">
            <VBtn
              size="x-small"
              variant="outlined"
              color="default"
              prepend-icon="tabler-plus"
              class="text-none font-weight-medium assign-group-btn"
              @click="startEdit(item)"
            >
              Asignar grupo
            </VBtn>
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
          @change="(options) => emit('update:options', { ...options, sortBy: [], groupBy: [] })"
        />
      </div>
    </div>
  </VCard>
</template>

<style scoped>
.hover-chip:hover {
  filter: brightness(0.95);
}

.border-bottom-light {
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
.border-bottom-light:last-child {
  border-bottom: none;
}

.mt-0-5 {
  margin-top: 2px;
}

.text-super-xs {
  font-size: 0.68rem;
  line-height: 1.2;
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

.assign-group-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
}

.assign-group-btn:hover {
  background-color: rgba(var(--v-theme-on-surface), 0.05);
}

.group-inline-select {
  min-inline-size: 180px;
  max-inline-size: 280px;
}

.action-icon-btn:hover {
  background-color: rgba(var(--v-theme-on-surface), 0.06);
}

.gap-1 { gap: 4px; }
.gap-1\.5 { gap: 6px; }
.gap-2 { gap: 8px; }

:deep(.products-without-group-table) {
  inline-size: 100%;
}

:deep(.products-without-group-table .v-table__wrapper) {
  inline-size: 100%;
  overflow-x: auto;
}

:deep(.products-without-group-table table) {
  inline-size: 100% !important;
  min-inline-size: 0 !important;
}

:deep(.products-without-group-table .col-compact-fit) {
  inline-size: 1%;
  white-space: nowrap !important;
}

:deep(.products-without-group-table .col-product-fluid) {
  inline-size: 56%;
  min-inline-size: 240px;
  max-inline-size: 0;
  overflow: hidden;
}

:deep(.products-without-group-table .col-group-fluid) {
  inline-size: 40%;
  min-inline-size: 200px;
}

:deep(.products-without-group-table th) {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
  font-size: 0.75rem !important;
  font-weight: 700 !important;
  text-transform: uppercase !important;
  padding-inline: 10px !important;
  white-space: nowrap;
}

/* Paridad exacta con la densidad compacta de ProductTable.vue */
:deep(.products-without-group-table.v-table--density-compact) {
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
