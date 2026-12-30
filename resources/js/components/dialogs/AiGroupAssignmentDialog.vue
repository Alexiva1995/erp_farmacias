<script setup>
import AppEmptyState from "@/components/AppEmptyState.vue";
import { computed, reactive, ref, watch } from "vue";
import { useDisplay } from "vuetify";

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  proposals: { type: Array, default: () => [] },
  groups: { type: Array, default: () => [] },
  loading: { type: Boolean, default: false },
  submitting: { type: Boolean, default: false },
  isMasterContext: { type: Boolean, default: false },
  meta: {
    type: Object,
    default: () => ({
      analyzed: 0,
      matched_existing: 0,
      suggested_new: 0,
      change_requests_created: 0,
      change_requests_existing: 0,
      ai_used: false,
    }),
  },
});

const emit = defineEmits(["update:modelValue", "approve", "rerun-batch"]);
const display = useDisplay();

const dialogOpen = computed({
  get: () => props.modelValue,
  set: (value) => emit("update:modelValue", value),
});

const drawerWidth = computed(() => {
  const viewportWidth = Number(display.width.value) || 1280;
  if (display.smAndDown.value) return Math.max(320, viewportWidth);
  return Math.min(1480, Math.max(760, Math.round(viewportWidth * 0.94)));
});

const handleDrawerUpdate = (value) => {
  if (!props.submitting) {
    dialogOpen.value = value;
  }
};

const draftRows = reactive({});
const selectedProductIds = ref([]);

const confidenceMeta = {
  high: { label: "Alta", color: "success", variant: "tonal" },
  medium: { label: "Media", color: "warning", variant: "tonal" },
  low: { label: "Baja", color: "default", variant: "outlined" },
};

const matchTypeLabels = {
  exact_equivalence: "Equivalencia exacta",
  exact_ingredient: "Principio activo",
  sibling_product: "Producto hermano",
  ai_existing: "Grupo sugerido IA",
  suggested_new: "Grupo nuevo sugerido",
  none: "Sin coincidencia",
};

const initializeDrafts = (list) => {
  Object.keys(draftRows).forEach((key) => {
    delete draftRows[key];
  });

  const preselected = [];
  for (const item of list) {
    const hasExistingGroup = Boolean(item.proposed_group_id);
    const hasSuggestedNew = !hasExistingGroup && Boolean(item.suggested_group_name);

    draftRows[item.product_id] = {
      group_id: item.proposed_group_id || null,
      creating_group: hasSuggestedNew,
      new_group_name: item.suggested_group_name || "",
      active_ingredient: item.proposed_active_ingredient || item.current_active_ingredient || "",
    };

    if (hasExistingGroup || hasSuggestedNew) {
      preselected.push(item.product_id);
    }
  }
  selectedProductIds.value = preselected;
};

watch(
  () => props.proposals,
  (list) => {
    initializeDrafts(Array.isArray(list) ? list : []);
  },
  { immediate: true }
);

const allSelected = computed(
  () => props.proposals.length > 0 && selectedProductIds.value.length === props.proposals.length
);

const toggleSelectAll = (checked) => {
  selectedProductIds.value = checked ? props.proposals.map((p) => p.product_id) : [];
};

const toggleRowSelection = (productId, checked) => {
  if (checked) {
    if (!selectedProductIds.value.includes(productId)) {
      selectedProductIds.value.push(productId);
    }
  } else {
    selectedProductIds.value = selectedProductIds.value.filter((id) => id !== productId);
  }
};

const isRowReady = (productId) => {
  const draft = draftRows[productId];
  if (!draft) return false;
  if (draft.creating_group) {
    return Boolean(draft.new_group_name && draft.new_group_name.trim());
  }
  return Boolean(draft.group_id);
};

const readySelectedApprovals = computed(() => {
  return props.proposals
    .filter((item) => selectedProductIds.value.includes(item.product_id) && isRowReady(item.product_id))
    .map((item) => {
      const draft = draftRows[item.product_id];
      return {
        product_id: item.product_id,
        group_id: draft.creating_group ? null : draft.group_id,
        new_group_name: draft.creating_group ? draft.new_group_name.trim() : null,
        active_ingredient: draft.active_ingredient ? draft.active_ingredient.trim() : null,
        change_request_id: item.change_request_id || null,
      };
    });
});

const getConfidenceMeta = (confidence) => confidenceMeta[confidence] || confidenceMeta.low;
const getMatchLabel = (matchType) => matchTypeLabels[matchType] || "Sugerencia";

const approveSingle = (item) => {
  if (!isRowReady(item.product_id) || props.submitting) return;
  const draft = draftRows[item.product_id];
  emit("approve", [
    {
      product_id: item.product_id,
      group_id: draft.creating_group ? null : draft.group_id,
      new_group_name: draft.creating_group ? draft.new_group_name.trim() : null,
      active_ingredient: draft.active_ingredient ? draft.active_ingredient.trim() : null,
      change_request_id: item.change_request_id || null,
    },
  ]);
};

const approveSelected = () => {
  if (readySelectedApprovals.value.length === 0 || props.submitting) return;
  emit("approve", readySelectedApprovals.value);
};

const toggleCreateMode = (productId) => {
  const draft = draftRows[productId];
  if (!draft) return;
  draft.creating_group = !draft.creating_group;
};
</script>

<template>
  <VNavigationDrawer
    :model-value="dialogOpen"
    location="right"
    temporary
    :width="drawerWidth"
    class="ai-group-drawer bg-surface"
    :scrim="true"
    style="z-index: 1500;"
    elevation="12"
    @update:model-value="handleDrawerUpdate"
  >
    <div class="d-flex flex-column fill-height">
      <!-- Cabecera neutra fija (sticky top) -->
      <div class="drawer-header bg-surface border-b flex-shrink-0">
        <div class="d-flex align-center justify-space-between gap-3">
          <div class="d-flex align-center gap-3 min-width-0">
            <VAvatar
              size="36"
              rounded="lg"
              color="primary"
              variant="tonal"
              class="flex-shrink-0"
            >
              <VIcon icon="tabler-sparkles" size="20" />
            </VAvatar>
            <div class="min-width-0">
              <div class="drawer-title text-high-emphasis text-truncate">
                Aprobación de grupos sugeridos por IA
              </div>
              <div class="drawer-subtitle text-medium-emphasis">
                {{
                  props.isMasterContext
                    ? "Revisa, ajusta y aprueba las propuestas para actualizar el Catálogo Maestro y propagar a los tenants."
                    : "Revisa, ajusta y aprueba las asignaciones para este tenant. Las solicitudes quedan registradas para el Catálogo Maestro."
                }}
              </div>
            </div>
          </div>

          <VBtn
            icon
            variant="text"
            color="default"
            size="small"
            class="text-medium-emphasis flex-shrink-0"
            aria-label="Cerrar"
            :disabled="props.submitting"
            @click="dialogOpen = false"
          >
            <VIcon icon="tabler-x" size="20" />
            <VTooltip activator="parent" location="bottom">Cerrar</VTooltip>
          </VBtn>
        </div>
      </div>

      <VProgressLinear v-if="props.loading || props.submitting" indeterminate color="primary" class="flex-shrink-0" />

      <!-- Franja horizontal limpia de contadores alineados a la izquierda -->
      <div class="summary-strip bg-surface border-b d-flex align-center flex-wrap flex-shrink-0">
        <div class="summary-item">
          <span class="summary-label text-medium-emphasis">Analizados</span>
          <span class="summary-value text-high-emphasis tabular-cell">
            {{ props.meta?.analyzed ?? props.proposals.length }}
          </span>
        </div>

        <span class="summary-divider d-none d-sm-inline-block" aria-hidden="true" />

        <div class="summary-item">
          <span class="summary-label text-medium-emphasis">Grupos existentes</span>
          <VChip
            size="x-small"
            color="success"
            variant="tonal"
            class="summary-value-chip font-weight-semibold tabular-cell"
          >
            {{ props.meta?.matched_existing ?? 0 }}
          </VChip>
        </div>

        <span class="summary-divider d-none d-sm-inline-block" aria-hidden="true" />

        <div class="summary-item">
          <span class="summary-label text-medium-emphasis">Sugeridos nuevos</span>
          <span class="summary-value text-high-emphasis tabular-cell">
            {{ props.meta?.suggested_new ?? 0 }}
          </span>
        </div>

        <span class="summary-divider d-none d-sm-inline-block" aria-hidden="true" />

        <div class="summary-item">
          <span class="summary-label text-medium-emphasis">Solicitudes creadas</span>
          <span class="summary-value text-high-emphasis tabular-cell">
            {{ props.meta?.change_requests_created ?? 0 }}
          </span>
        </div>
      </div>

      <!-- Cuerpo desplazable -->
      <div class="flex-grow-1 overflow-y-auto px-4 px-sm-6 py-3">

        <!-- Aviso discreto si no hubo API Key de Gemini -->
        <div
          v-if="!props.loading && props.proposals.length > 0 && !props.meta?.ai_used"
          class="neutral-notice rounded-lg border px-3 py-2 mb-3 d-flex align-center gap-2 text-caption text-medium-emphasis"
        >
          <VIcon icon="tabler-info-circle" size="16" class="flex-shrink-0 text-medium-emphasis" />
          <span>
            No se detectó una API Key de Gemini activa; se utilizaron reglas locales de coincidencia por principio activo y productos hermanos.
          </span>
        </div>

        <!-- Estado vacío -->
        <div v-if="!props.loading && props.proposals.length === 0" class="py-10">
          <AppEmptyState
            title="Sin propuestas pendientes"
            message="No hay productos sin grupo en este lote para aprobar."
            icon="tabler-checks"
          />
        </div>

        <!-- Tabla de propuestas -->
        <div
          v-else-if="props.proposals.length > 0"
          class="border rounded-lg overflow-hidden bg-surface"
        >
          <VTable density="compact" class="ai-proposals-table">
            <thead>
              <tr>
                <th class="col-check px-2">
                  <VCheckboxBtn
                    :model-value="allSelected"
                    :disabled="props.submitting"
                    @update:model-value="toggleSelectAll"
                  />
                </th>
                <th class="col-product px-2">Producto</th>
                <th class="col-ingredient px-2">Principio activo</th>
                <th class="col-group px-2">Grupo a asignar</th>
                <th class="col-confidence px-2">Confianza</th>
                <th class="col-action px-2 text-end">Acción</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="item in props.proposals"
                :key="item.product_id"
              >
                <td class="col-check px-2 py-2">
                  <VCheckboxBtn
                    :model-value="selectedProductIds.includes(item.product_id)"
                    :disabled="props.submitting"
                    @update:model-value="(val) => toggleRowSelection(item.product_id, val)"
                  />
                </td>

                <!-- Producto: 2 líneas compactas en línea -->
                <td class="py-2 px-2 col-product">
                  <div class="d-flex flex-column min-width-0">
                    <div class="d-flex align-center gap-1.5 min-width-0">
                      <span class="id-mono text-medium-emphasis flex-shrink-0">#{{ item.product_id }}</span>
                      <span class="product-row-title text-high-emphasis text-truncate">
                        {{ item.product_name }}
                        <VTooltip activator="parent" location="top start" max-width="420">
                          {{ item.product_name }}
                        </VTooltip>
                      </span>
                    </div>
                    <div class="d-flex align-center flex-nowrap gap-1.5 mt-0-5 min-width-0">
                      <span class="lab-badge text-truncate" style="max-inline-size: 130px;">
                        {{ item.laboratory_name || "S/L" }}
                      </span>
                      <span
                        v-if="item.change_request_id"
                        class="request-chip id-mono text-medium-emphasis flex-shrink-0"
                      >
                        Solicitud #{{ item.change_request_id }}
                      </span>
                    </div>
                  </div>
                </td>

                <!-- Principio activo -->
                <td class="py-2 px-2 col-ingredient">
                  <VTextField
                    v-if="draftRows[item.product_id]"
                    v-model="draftRows[item.product_id].active_ingredient"
                    density="compact"
                    variant="outlined"
                    hide-details
                    placeholder="Sin principio activo"
                    :disabled="props.submitting"
                  />
                </td>

                <!-- Grupo a asignar -->
                <td class="py-2 px-2 col-group">
                  <div v-if="draftRows[item.product_id]" class="d-flex flex-column">
                    <div class="d-flex align-center gap-1.5">
                      <div class="flex-grow-1 min-width-0">
                        <VTextField
                          v-if="draftRows[item.product_id].creating_group"
                          v-model="draftRows[item.product_id].new_group_name"
                          density="compact"
                          variant="outlined"
                          hide-details
                          placeholder="Nombre del nuevo grupo"
                          :disabled="props.submitting"
                        />
                        <VAutocomplete
                          v-else
                          v-model="draftRows[item.product_id].group_id"
                          :items="props.groups"
                          item-title="name"
                          item-value="id"
                          density="compact"
                          variant="outlined"
                          hide-details
                          clearable
                          placeholder="Seleccionar grupo existente..."
                          no-data-text="No se encontraron grupos coincidentes"
                          :disabled="props.submitting"
                        />
                      </div>
                      <VBtn
                        icon
                        variant="outlined"
                        color="default"
                        size="small"
                        class="text-medium-emphasis toggle-create-btn flex-shrink-0"
                        :disabled="props.submitting"
                        @click="toggleCreateMode(item.product_id)"
                      >
                        <VIcon :icon="draftRows[item.product_id].creating_group ? 'tabler-list' : 'tabler-plus'" size="16" />
                        <VTooltip activator="parent">
                          {{ draftRows[item.product_id].creating_group ? "Elegir grupo existente" : "Crear nuevo grupo" }}
                        </VTooltip>
                      </VBtn>
                    </div>
                    <div class="match-note text-medium-emphasis mt-0-5 text-truncate">
                      {{ getMatchLabel(item.match_type) }}
                      <span v-if="draftRows[item.product_id].creating_group"> · Se creará al aprobar</span>
                    </div>
                  </div>
                </td>

                <!-- Confianza -->
                <td class="py-2 px-2 col-confidence">
                  <VChip
                    :color="getConfidenceMeta(item.confidence).color"
                    :variant="getConfidenceMeta(item.confidence).variant"
                    size="x-small"
                    label
                    class="font-weight-semibold"
                  >
                    {{ getConfidenceMeta(item.confidence).label }}
                  </VChip>
                </td>

                <!-- Acción -->
                <td class="py-2 px-2 col-action text-end">
                  <VBtn
                    size="small"
                    color="success"
                    variant="tonal"
                    class="text-none font-weight-medium"
                    :disabled="!isRowReady(item.product_id) || props.submitting"
                    @click="approveSingle(item)"
                  >
                    Aprobar
                  </VBtn>
                </td>
              </tr>
            </tbody>
          </VTable>
        </div>
      </div>

      <!-- Footer fijo (sticky bottom) -->
      <div class="drawer-footer bg-surface border-t px-4 px-sm-5 py-3 d-flex align-center justify-space-between flex-wrap gap-2 flex-shrink-0">
        <VBtn
          color="default"
          variant="outlined"
          prepend-icon="tabler-refresh"
          height="38"
          class="text-none font-weight-medium footer-secondary-btn"
          :loading="props.loading"
          :disabled="props.loading || props.submitting"
          @click="emit('rerun-batch')"
        >
          Analizar otro lote
        </VBtn>

        <div class="d-flex align-center gap-2">
          <VBtn
            variant="outlined"
            color="default"
            height="38"
            class="text-none font-weight-medium footer-secondary-btn"
            :disabled="props.submitting"
            @click="dialogOpen = false"
          >
            Cerrar
          </VBtn>
          <VBtn
            color="primary"
            variant="flat"
            prepend-icon="tabler-check"
            height="38"
            class="text-none font-weight-medium"
            :loading="props.submitting"
            :disabled="readySelectedApprovals.length === 0 || props.loading || props.submitting"
            @click="approveSelected"
          >
            Aprobar seleccionados ({{ readySelectedApprovals.length }})
          </VBtn>
        </div>
      </div>
    </div>
  </VNavigationDrawer>
</template>

<style scoped>
.ai-group-drawer {
  max-inline-size: 100vw;
  z-index: 1500 !important;
}

.drawer-header {
  padding: 14px 24px;
}

.drawer-title {
  font-size: 1.0625rem;
  font-weight: 600;
  line-height: 1.3;
  letter-spacing: -0.01em;
}

.drawer-subtitle {
  font-size: 0.78rem;
  line-height: 1.35;
}

.summary-strip {
  padding: 10px 24px;
  gap: 24px;
}

.summary-item {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.summary-label {
  font-size: 12.5px;
  line-height: 1.3;
  white-space: nowrap;
}

.summary-value {
  font-size: 13.5px;
  font-weight: 600;
  line-height: 1.3;
}

.summary-value-chip {
  font-size: 13px;
  block-size: 22px;
  padding-inline: 8px;
}

.summary-divider {
  inline-size: 1px;
  block-size: 16px;
  background-color: rgba(var(--v-border-color), var(--v-border-opacity));
}

.neutral-notice {
  background-color: rgba(var(--v-theme-on-surface), 0.03);
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.tabular-cell {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.id-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-size: 0.72rem;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.product-row-title {
  font-size: 0.85rem;
  font-weight: 600;
  line-height: 1.3;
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

.request-chip {
  font-size: 0.69rem;
  padding: 1px 6px;
  border-radius: 4px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background-color: rgba(var(--v-theme-on-surface), 0.04);
  line-height: 1.35;
}

.match-note {
  font-size: 11px;
  line-height: 1.2;
}

.mt-0-5 {
  margin-top: 2px;
}

.mb-2\.5 {
  margin-bottom: 10px;
}

.toggle-create-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
  block-size: 34px;
  inline-size: 34px;
}

.footer-secondary-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
}

.gap-1 { gap: 4px; }
.gap-1\.5 { gap: 6px; }
.gap-2 { gap: 8px; }
.gap-3 { gap: 12px; }

:deep(.ai-proposals-table table) {
  inline-size: 100%;
  table-layout: fixed;
  min-inline-size: 980px;
}

:deep(.ai-proposals-table th) {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
  font-size: 0.75rem !important;
  font-weight: 600 !important;
  text-transform: none !important;
  letter-spacing: normal !important;
  white-space: nowrap;
  height: 36px !important;
}

:deep(.ai-proposals-table .col-check) {
  inline-size: 40px;
}

:deep(.ai-proposals-table .col-product) {
  inline-size: 27%;
}

:deep(.ai-proposals-table .col-ingredient) {
  inline-size: 23%;
}

:deep(.ai-proposals-table .col-group) {
  inline-size: auto;
}

:deep(.ai-proposals-table .col-confidence) {
  inline-size: 84px;
  white-space: nowrap;
}

:deep(.ai-proposals-table .col-action) {
  inline-size: 96px;
  white-space: nowrap;
}
</style>
