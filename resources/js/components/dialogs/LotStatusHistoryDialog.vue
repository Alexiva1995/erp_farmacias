<script setup>
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { computed, ref, watch } from "vue";
import AppEmptyState from "@/components/AppEmptyState.vue";

const props = defineProps({
  modelValue: { type: Boolean, required: true },
  lot: { type: Object, default: null },
});

const emit = defineEmits(["update:modelValue"]);

const loading = ref(false);
const errorMessage = ref("");
const lotSummary = ref(null);
const logs = ref([]);

const STATUS_META = {
  available: { label: "Disponible", color: "success", icon: "tabler-check" },
  quarantine: { label: "Cuarentena", color: "warning", icon: "tabler-alert-triangle" },
  recalled: { label: "Retirado", color: "error", icon: "tabler-ban" },
  expired: { label: "Vencido", color: "error", icon: "tabler-calendar-off" },
};

const getStatusMeta = (status) => {
  if (!status) {
    return { label: "Inicial", color: "default", icon: "tabler-circle-plus", neutral: true };
  }

  return STATUS_META[status] || { label: status, color: "default", icon: "tabler-info-circle", neutral: true };
};

const displayLot = computed(() => lotSummary.value || props.lot || {});

const invoiceBadgeText = computed(() => {
  const refText = displayLot.value?.invoice_reference || displayLot.value?.invoice?.reference;
  const invoiceId = displayLot.value?.invoice_id;
  if (!invoiceId && !refText) return null;
  return refText ? `Factura ${refText}` : `Factura #${invoiceId}`;
});

const formatQuantity = (qty) => {
  const num = Number(qty ?? 0);
  return Number.isInteger(num) ? num.toString() : parseFloat(num.toFixed(3)).toString().replace(".", ",");
};

const fetchHistory = async () => {
  const lotId = props.lot?.id;
  if (!lotId) return;

  loading.value = true;
  errorMessage.value = "";
  logs.value = [];

  try {
    const response = await axios.get(`/product-lots/${lotId}/status-logs`);
    const payload = response.data?.data || {};
    lotSummary.value = payload.lot || null;
    logs.value = Array.isArray(payload.logs) ? payload.logs : [];
  } catch (error) {
    console.error("Error al consultar historial sanitario del lote:", error);
    errorMessage.value = error.response?.data?.message || "No se pudo cargar el historial sanitario del lote.";
    toast.error(errorMessage.value);
  } finally {
    loading.value = false;
  }
};

watch(
  () => [props.modelValue, props.lot?.id],
  ([isOpen, lotId]) => {
    if (isOpen && lotId) {
      lotSummary.value = null;
      fetchHistory();
    }
  },
  { immediate: true }
);

const closeDialog = () => {
  emit("update:modelValue", false);
};
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="760"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-lg bg-surface">
      <VCardTitle class="d-flex align-center justify-space-between px-5 py-3 border-b">
        <div class="d-flex align-center gap-3 min-width-0">
          <VAvatar color="primary" variant="tonal" size="36" rounded="lg">
            <VIcon icon="tabler-history" size="19" />
          </VAvatar>
          <div class="min-width-0">
            <div class="text-subtitle-1 font-weight-semibold text-high-emphasis text-truncate">
              Historial sanitario de lote
            </div>
            <div class="text-caption text-medium-emphasis text-truncate">
              {{ displayLot.product_name || displayLot.product?.name || "Producto" }}
            </div>
          </div>
        </div>
        <IconBtn size="small" class="text-medium-emphasis" @click="closeDialog">
          <VIcon icon="tabler-x" size="20" />
        </IconBtn>
      </VCardTitle>

      <VCardText class="pa-5">
        <!-- Cabecera resumen del lote -->
        <VRow dense class="mb-4">
          <VCol cols="12" sm="4">
            <div class="text-caption text-medium-emphasis">N.º de lote</div>
            <div class="text-body-2 font-weight-semibold text-high-emphasis id-mono">
              {{ displayLot.lot_number || "—" }}
            </div>
          </VCol>
          <VCol cols="6" sm="4">
            <div class="text-caption text-medium-emphasis mb-1">Estado actual</div>
            <VChip
              :color="getStatusMeta(displayLot.status || 'available').neutral ? undefined : getStatusMeta(displayLot.status || 'available').color"
              size="small"
              label
              :variant="getStatusMeta(displayLot.status || 'available').neutral ? 'flat' : 'tonal'"
              class="font-weight-semibold"
              :class="{ 'neutral-status-chip': getStatusMeta(displayLot.status || 'available').neutral }"
            >
              <VIcon :icon="getStatusMeta(displayLot.status || 'available').icon" size="14" class="me-1" />
              {{ getStatusMeta(displayLot.status || 'available').label }}
            </VChip>
          </VCol>
          <VCol cols="6" sm="4">
            <div class="text-caption text-medium-emphasis mb-1">Factura origen</div>
            <VChip
              v-if="invoiceBadgeText"
              size="small"
              label
              variant="flat"
              class="neutral-status-chip font-weight-semibold id-mono"
            >
              <VIcon icon="tabler-file-invoice" size="13" class="me-1" />
              {{ invoiceBadgeText }}
            </VChip>
            <span v-else class="text-caption text-medium-emphasis">Sin factura vinculada</span>
          </VCol>
        </VRow>

        <VProgressLinear v-if="loading" indeterminate color="primary" class="mb-3" />

        <VAlert
          v-else-if="errorMessage"
          type="error"
          variant="tonal"
          class="mb-0"
        >
          {{ errorMessage }}
        </VAlert>

        <AppEmptyState
          v-else-if="logs.length === 0"
          icon="tabler-clipboard-check"
          title="Sin cambios de estado registrados"
          message="Este lote no registra transiciones sanitarias desde su creación."
        />

        <div v-else class="border rounded-lg overflow-hidden">
          <VTable density="compact" class="text-no-wrap">
            <thead>
              <tr>
                <th class="text-caption font-weight-semibold text-medium-emphasis">Fecha</th>
                <th class="text-caption font-weight-semibold text-medium-emphasis">Transición</th>
                <th class="text-caption font-weight-semibold text-medium-emphasis text-end">Stock</th>
                <th class="text-caption font-weight-semibold text-medium-emphasis">Usuario</th>
                <th class="text-caption font-weight-semibold text-medium-emphasis">Motivo</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="entry in logs" :key="entry.id">
                <td class="text-caption text-medium-emphasis tabular-cell">
                  {{ entry.created_at || "—" }}
                </td>
                <td>
                  <div class="d-flex align-center gap-1 py-1">
                    <VChip
                      :color="getStatusMeta(entry.old_status).neutral ? undefined : getStatusMeta(entry.old_status).color"
                      size="x-small"
                      label
                      :variant="getStatusMeta(entry.old_status).neutral ? 'flat' : 'tonal'"
                      class="font-weight-semibold"
                      :class="{ 'neutral-status-chip': getStatusMeta(entry.old_status).neutral }"
                    >
                      {{ getStatusMeta(entry.old_status).label }}
                    </VChip>
                    <VIcon icon="tabler-arrow-right" size="14" class="text-medium-emphasis" />
                    <VChip
                      :color="getStatusMeta(entry.new_status).neutral ? undefined : getStatusMeta(entry.new_status).color"
                      size="x-small"
                      label
                      :variant="getStatusMeta(entry.new_status).neutral ? 'flat' : 'tonal'"
                      class="font-weight-semibold"
                      :class="{ 'neutral-status-chip': getStatusMeta(entry.new_status).neutral }"
                    >
                      {{ getStatusMeta(entry.new_status).label }}
                    </VChip>
                  </div>
                </td>
                <td class="text-caption font-weight-semibold text-end tabular-cell">
                  {{ formatQuantity(entry.quantity_snapshot) }}
                </td>
                <td class="text-caption text-high-emphasis">
                  {{ entry.user_name || "Sistema" }}
                </td>
                <td class="text-caption text-medium-emphasis" style="white-space: normal; min-inline-size: 160px;">
                  {{ entry.reason || "—" }}
                </td>
              </tr>
            </tbody>
          </VTable>
        </div>
      </VCardText>

      <VCardActions class="px-5 py-3 border-t justify-end">
        <VBtn
          variant="outlined"
          color="default"
          class="text-medium-emphasis"
          @click="closeDialog"
        >
          Cerrar
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.id-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.tabular-cell {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.neutral-status-chip {
  background-color: rgba(var(--v-theme-on-surface), 0.06);
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.border-b {
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.gap-1 {
  gap: 4px !important;
}

.gap-3 {
  gap: 12px !important;
}
</style>
