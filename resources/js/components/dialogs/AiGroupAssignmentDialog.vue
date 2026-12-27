<script setup>
import AppEmptyState from "@/components/AppEmptyState.vue";
import { computed, reactive, ref, watch } from "vue";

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

const dialogOpen = computed({
  get: () => props.modelValue,
  set: (value) => emit("update:modelValue", value),
});

const draftRows = reactive({});
const selectedProductIds = ref([]);

const confidenceMeta = {
  high: { label: "Alta", color: "success" },
  medium: { label: "Media", color: "warning" },
  low: { label: "Baja", color: "secondary" },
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

const getConfidenceColor = (confidence) => confidenceMeta[confidence]?.color || "secondary";
const getConfidenceLabel = (confidence) => confidenceMeta[confidence]?.label || "Baja";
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
  <VDialog
    v-model="dialogOpen"
    max-width="1180"
    scrollable
    persistent
  >
    <VCard class="rounded-lg">
      <VCardTitle class="d-flex align-center justify-space-between flex-wrap gap-2 pa-4">
        <div class="d-flex align-center gap-2">
          <VIcon icon="tabler-sparkles" color="primary" size="22" />
          <div>
            <div class="text-h6 font-weight-bold">
              Aprobación de grupos sugeridos por IA
            </div>
            <div class="text-body-2 text-medium-emphasis">
              {{
                props.isMasterContext
                  ? "Revisa, ajusta y aprueba las propuestas para actualizar el Catálogo Maestro y propagar a los tenants."
                  : "Revisa, ajusta y aprueba las asignaciones para este tenant. Las solicitudes quedan registradas para el Catálogo Maestro."
              }}
            </div>
          </div>
        </div>
        <IconBtn
          :disabled="props.submitting"
          @click="dialogOpen = false"
        >
          <VIcon icon="tabler-x" />
        </IconBtn>
      </VCardTitle>

      <VDivider />

      <VProgressLinear v-if="props.loading || props.submitting" indeterminate color="primary" />

      <VCardText class="pa-4">
        <!-- Resumen del lote -->
        <VRow dense class="mb-3">
          <VCol cols="6" sm="3">
            <VChip color="primary" variant="tonal" size="small" class="w-100 justify-center font-weight-bold">
              Analizados: {{ props.meta?.analyzed ?? props.proposals.length }}
            </VChip>
          </VCol>
          <VCol cols="6" sm="3">
            <VChip color="success" variant="tonal" size="small" class="w-100 justify-center font-weight-bold">
              Grupos existentes: {{ props.meta?.matched_existing ?? 0 }}
            </VChip>
          </VCol>
          <VCol cols="6" sm="3">
            <VChip color="info" variant="tonal" size="small" class="w-100 justify-center font-weight-bold">
              Sugeridos nuevos: {{ props.meta?.suggested_new ?? 0 }}
            </VChip>
          </VCol>
          <VCol cols="6" sm="3">
            <VChip color="secondary" variant="tonal" size="small" class="w-100 justify-center font-weight-bold">
              Solicitudes creadas: {{ props.meta?.change_requests_created ?? 0 }}
            </VChip>
          </VCol>
        </VRow>

        <VAlert
          v-if="!props.loading && props.proposals.length > 0 && !props.meta?.ai_used"
          type="info"
          variant="tonal"
          density="compact"
          class="mb-3"
        >
          No se detectó una API Key de Gemini activa; se utilizaron reglas locales de coincidencia por principio activo y productos hermanos.
        </VAlert>

        <div v-if="!props.loading && props.proposals.length === 0" class="py-8">
          <AppEmptyState
            title="Sin propuestas pendientes"
            message="No hay productos sin grupo en este lote para aprobar."
            icon="tabler-checks"
          />
        </div>

        <VTable
          v-else-if="props.proposals.length > 0"
          density="compact"
          class="border rounded"
        >
          <thead>
            <tr>
              <th style="width: 44px;">
                <VCheckboxBtn
                  :model-value="allSelected"
                  :disabled="props.submitting"
                  @update:model-value="toggleSelectAll"
                />
              </th>
              <th>Producto</th>
              <th>Principio activo</th>
              <th style="min-width: 300px;">Grupo a asignar</th>
              <th>Confianza</th>
              <th class="text-end">Acción</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="item in props.proposals"
              :key="item.product_id"
            >
              <td>
                <VCheckboxBtn
                  :model-value="selectedProductIds.includes(item.product_id)"
                  :disabled="props.submitting"
                  @update:model-value="(val) => toggleRowSelection(item.product_id, val)"
                />
              </td>

              <td class="py-2">
                <div class="d-flex flex-column">
                  <span class="text-body-2 font-weight-bold text-high-emphasis">
                    #{{ item.product_id }} · {{ item.product_name }}
                  </span>
                  <div class="d-flex align-center flex-wrap gap-1 mt-1">
                    <span class="text-caption text-medium-emphasis">
                      {{ item.laboratory_name || "S/L" }}
                    </span>
                    <VChip
                      v-if="item.change_request_id"
                      size="x-small"
                      color="primary"
                      variant="tonal"
                      label
                    >
                      Solicitud #{{ item.change_request_id }}
                    </VChip>
                  </div>
                </div>
              </td>

              <td class="py-2" style="min-width: 190px;">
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

              <td class="py-2">
                <div v-if="draftRows[item.product_id]" class="d-flex flex-column gap-1">
                  <div class="d-flex align-center gap-1">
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
                      :disabled="props.submitting"
                    />
                    <IconBtn
                      size="small"
                      :color="draftRows[item.product_id].creating_group ? 'secondary' : 'primary'"
                      :disabled="props.submitting"
                      @click="toggleCreateMode(item.product_id)"
                    >
                      <VIcon :icon="draftRows[item.product_id].creating_group ? 'tabler-list' : 'tabler-plus'" size="18" />
                      <VTooltip activator="parent">
                        {{ draftRows[item.product_id].creating_group ? "Elegir grupo existente" : "Crear nuevo grupo" }}
                      </VTooltip>
                    </IconBtn>
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ getMatchLabel(item.match_type) }}
                    <span v-if="draftRows[item.product_id].creating_group"> · Se creará al aprobar</span>
                  </div>
                </div>
              </td>

              <td class="py-2">
                <VChip
                  :color="getConfidenceColor(item.confidence)"
                  size="x-small"
                  variant="tonal"
                  label
                  class="font-weight-bold"
                >
                  {{ getConfidenceLabel(item.confidence) }}
                </VChip>
              </td>

              <td class="py-2 text-end">
                <VBtn
                  size="small"
                  color="success"
                  variant="tonal"
                  :disabled="!isRowReady(item.product_id) || props.submitting"
                  @click="approveSingle(item)"
                >
                  Aprobar
                </VBtn>
              </td>
            </tr>
          </tbody>
        </VTable>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 d-flex justify-space-between flex-wrap gap-2">
        <VBtn
          color="secondary"
          variant="outlined"
          prepend-icon="tabler-refresh"
          :loading="props.loading"
          :disabled="props.loading || props.submitting"
          @click="emit('rerun-batch')"
        >
          Analizar otro lote
        </VBtn>

        <div class="d-flex align-center gap-2">
          <VBtn
            variant="text"
            color="secondary"
            :disabled="props.submitting"
            @click="dialogOpen = false"
          >
            Cerrar
          </VBtn>
          <VBtn
            color="primary"
            prepend-icon="tabler-check"
            :loading="props.submitting"
            :disabled="readySelectedApprovals.length === 0 || props.loading || props.submitting"
            @click="approveSelected"
          >
            Aprobar seleccionados ({{ readySelectedApprovals.length }})
          </VBtn>
        </div>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
