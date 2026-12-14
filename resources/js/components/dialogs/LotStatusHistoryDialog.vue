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
    return { label: "Inicial", color: "secondary", icon: "tabler-circle-plus" };
  }

  return STATUS_META[status] || { label: status, color: "secondary", icon: "tabler-info-circle" };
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
    <VCard class="rounded-lg">
      <VCardTitle class="d-flex align-center justify-space-between pt-4 px-5 pb-3 border-b">
        <div class="d-flex align-center gap-3 min-width-0">
          <VAvatar color="info" variant="tonal" size="38" rounded>
            <VIcon icon="tabler-history" size="22" />
          </VAvatar>
          <div class="min-width-0">
            <div class="text-h6 font-weight-bold text-truncate">
              Historial sanitario de lote
            </div>
            <div class="text-caption text-medium-emphasis text-truncate">
              {{ displayLot.product_name || displayLot.product?.name || "Producto" }}
            </div>
          </div>
        </div>
        <IconBtn size="small" @click="closeDialog">
          <VIcon icon="tabler-x" />
        </IconBtn>
      </VCardTitle>

      <VCardText class="pa-5">
        <!-- Cabecera resumen del lote -->
        <VRow dense class="mb-4">
          <VCol cols="12" sm="4">
            <div class="text-caption text-disabled">N° de Lote</div>
            <div class="text-body-2 font-weight-bold text-high-emphasis">
              {{ displayLot.lot_number || "—" }}
            </div>
          </VCol>
          <VCol cols="6" sm="4">
            <div class="text-caption text-disabled mb-1">Estado actual</div>
            <VChip
              :color="getStatusMeta(displayLot.status || 'available').color"
              size="small"
              label
              variant="tonal"
              class="font-weight-bold"
            >
              <VIcon :icon="getStatusMeta(displayLot.status || 'available').icon" size="14" class="me-1" />
              {{ getStatusMeta(displayLot.status || 'available').label }}
            </VChip>
          </VCol>
          <VCol cols="6" sm="4">
            <div class="text-caption text-disabled mb-1">Factura origen</div>
            <VChip
              v-if="invoiceBadgeText"
              color="primary"
              size="small"
              label
              variant="tonal"
              class="font-weight-bold"
            >
              <VIcon icon="tabler-file-invoice" size="14" class="me-1" />
              {{ invoiceBadgeText }}
            </VChip>
            <span v-else class="text-caption text-disabled">Sin factura vinculada</span>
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
                <th class="text-uppercase text-caption font-weight-bold">Fecha</th>
                <th class="text-uppercase text-caption font-weight-bold">Transición</th>
                <th class="text-uppercase text-caption font-weight-bold text-end">Stock</th>
                <th class="text-uppercase text-caption font-weight-bold">Usuario</th>
                <th class="text-uppercase text-caption font-weight-bold">Motivo</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="entry in logs" :key="entry.id">
                <td class="text-caption text-medium-emphasis">
                  {{ entry.created_at || "—" }}
                </td>
                <td>
                  <div class="d-flex align-center gap-1 py-1">
                    <VChip
                      :color="getStatusMeta(entry.old_status).color"
                      size="x-small"
                      label
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ getStatusMeta(entry.old_status).label }}
                    </VChip>
                    <VIcon icon="tabler-arrow-right" size="14" class="text-disabled" />
                    <VChip
                      :color="getStatusMeta(entry.new_status).color"
                      size="x-small"
                      label
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ getStatusMeta(entry.new_status).label }}
                    </VChip>
                  </div>
                </td>
                <td class="text-caption font-weight-bold text-end">
                  {{ formatQuantity(entry.quantity_snapshot) }}
                </td>
                <td class="text-caption">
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

      <VCardActions class="px-5 pb-4 pt-0 justify-end">
        <VBtn
          variant="outlined"
          color="secondary"
          @click="closeDialog"
        >
          Cerrar
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
