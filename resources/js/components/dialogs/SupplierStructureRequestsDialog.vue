<script setup>
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import Swal from "sweetalert2";
import { computed, ref, watch } from "vue";

const props = defineProps({
  modelValue: { type: Boolean, required: true },
});

const emit = defineEmits(["update:modelValue", "reviewed"]);

const loading = ref(false);
const processingId = ref(null);
const requests = ref([]);
const statusFilter = ref("pending");
const search = ref("");

const FIELD_LABELS = {
  start_row: "Fila inicio",
  cod_supplier: "Código proveedor",
  name: "Nombre",
  barcode_match: "Código de barras",
  unit_cost: "Costo Bs",
  unit_cost_usd: "Costo 1 USD",
  unit_cost_usd_with_discount: "Costo 2 USD",
  active_ingredient: "Principio activo",
  laboratory: "Laboratorio",
  expiration: "Fecha expiración",
  quantity: "Cantidad",
  credit_days: "Días crédito (col)",
  fixed_credit_days: "Días crédito fijos",
  currency: "Moneda",
  file_keyword: "Palabra clave",
};

const statusOptions = [
  { title: "Pendientes", value: "pending" },
  { title: "Aprobadas", value: "approved" },
  { title: "Rechazadas", value: "rejected" },
  { title: "Todas", value: "all" },
];

const formatLabel = (fmt) => {
  if (fmt === "secondary") return "Formato 2";
  if (fmt === "tertiary") return "Formato 3";
  return "Formato 1";
};

const statusColor = (status) => {
  if (status === "approved") return "success";
  if (status === "rejected") return "error";
  return "warning";
};

const statusText = (status) => {
  if (status === "approved") return "Aprobada";
  if (status === "rejected") return "Rechazada";
  return "Pendiente";
};

const buildDiffRows = (req) => {
  const current = req.current_structure || {};
  const proposed = req.proposed_structure || {};
  const keys = Array.from(new Set([...Object.keys(current), ...Object.keys(proposed)]));

  return keys.map((key) => ({
    key,
    label: FIELD_LABELS[key] || key,
    currentVal: current[key] ?? "—",
    proposedVal: proposed[key] ?? "—",
    changed: String(current[key] ?? "") !== String(proposed[key] ?? ""),
  }));
};

const fetchRequests = async () => {
  loading.value = true;
  try {
    const { data } = await axios.get("/suppliers/structure-requests", {
      params: {
        status: statusFilter.value,
        search: search.value || undefined,
        per_page: 50,
      },
    });
    requests.value = data?.data || [];
  } catch (error) {
    console.error("Error cargando solicitudes de plantilla:", error);
    toast.error("No se pudieron cargar las solicitudes de plantilla.");
  } finally {
    loading.value = false;
  }
};

const approveRequest = async (req) => {
  const confirm = await Swal.fire({
    title: "¿Aprobar y propagar plantilla?",
    text: `Se actualizará la plantilla de ${req.supplier_name} (${formatLabel(req.format_type)}) en el Master y se propagará a todos los tenants.`,
    icon: "question",
    showCancelButton: true,
    confirmButtonText: "Aprobar y propagar",
    cancelButtonText: "Cancelar",
    reverseButtons: true,
  });

  if (!confirm.isConfirmed) return;

  processingId.value = req.id;
  try {
    const { data } = await axios.post(`/suppliers/structure-requests/${req.id}/approve`);
    toast.success(data?.message || "Plantilla aprobada y propagada.");
    await fetchRequests();
    emit("reviewed");
  } catch (error) {
    toast.error(error.response?.data?.message || "No se pudo aprobar la solicitud.");
  } finally {
    processingId.value = null;
  }
};

const rejectRequest = async (req) => {
  const result = await Swal.fire({
    title: "¿Rechazar solicitud?",
    input: "text",
    inputLabel: "Motivo del rechazo (opcional)",
    inputPlaceholder: "Ej: Columna de costo incorrecta",
    icon: "warning",
    showCancelButton: true,
    confirmButtonText: "Rechazar",
    cancelButtonText: "Cancelar",
    reverseButtons: true,
  });

  if (!result.isConfirmed) return;

  processingId.value = req.id;
  try {
    const { data } = await axios.post(`/suppliers/structure-requests/${req.id}/reject`, {
      review_notes: result.value || null,
    });
    toast.success(data?.message || "Solicitud rechazada.");
    await fetchRequests();
    emit("reviewed");
  } catch (error) {
    toast.error(error.response?.data?.message || "No se pudo rechazar la solicitud.");
  } finally {
    processingId.value = null;
  }
};

const close = () => emit("update:modelValue", false);

const isEmpty = computed(() => !loading.value && requests.value.length === 0);

watch(
  () => props.modelValue,
  (open) => {
    if (open) fetchRequests();
  },
);

watch([statusFilter], () => {
  if (props.modelValue) fetchRequests();
});
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="960px"
    :fullscreen="$vuetify.display.mobile"
    scrollable
    @update:model-value="close"
  >
    <VCard class="rounded-xl overflow-hidden">
      <VCardTitle class="pa-4 bg-primary text-white d-flex align-center justify-space-between">
        <div class="d-flex align-center gap-3">
          <VIcon icon="tabler-git-pull-request" size="24" />
          <div>
            <div class="text-h6 font-weight-bold text-white">
              Solicitudes de Actualización de Plantillas Excel
            </div>
            <div class="text-caption text-white opacity-80">
              Revisa los cambios de columnas propuestos por las farmacias antes de propagarlos al Master
            </div>
          </div>
        </div>
        <VBtn icon="tabler-x" variant="tonal" color="white" size="small" @click="close" />
      </VCardTitle>

      <div class="pa-4 bg-surface border-b">
        <VRow dense align="center">
          <VCol cols="12" sm="5">
            <VTextField
              v-model="search"
              placeholder="Buscar por proveedor, RIF o farmacia..."
              prepend-inner-icon="tabler-search"
              density="compact"
              variant="outlined"
              hide-details
              clearable
              @keyup.enter="fetchRequests"
              @click:clear="() => { search = ''; fetchRequests(); }"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VSelect
              v-model="statusFilter"
              :items="statusOptions"
              density="compact"
              variant="outlined"
              hide-details
            />
          </VCol>
          <VCol cols="12" sm="3">
            <VBtn
              color="primary"
              variant="tonal"
              block
              prepend-icon="tabler-refresh"
              :loading="loading"
              @click="fetchRequests"
            >
              Actualizar
            </VBtn>
          </VCol>
        </VRow>
      </div>

      <VCardText class="pa-4 bg-background">
        <div v-if="loading" class="d-flex flex-column gap-3">
          <VSkeletonLoader v-for="n in 3" :key="n" type="article" class="rounded-lg" />
        </div>

        <div v-else-if="isEmpty" class="text-center py-10">
          <VIcon icon="tabler-inbox" size="48" color="disabled" class="mb-2" />
          <div class="text-subtitle-1 font-weight-bold text-high-emphasis">
            No hay solicitudes en este estado
          </div>
          <div class="text-caption text-medium-emphasis">
            Cuando una farmacia modifique una plantilla existente en Master, aparecerá aquí para su aprobación.
          </div>
        </div>

        <div v-else class="d-flex flex-column gap-4">
          <VCard v-for="req in requests" :key="req.id" variant="outlined" class="rounded-lg bg-surface">
            <VCardItem class="pb-2">
              <template #title>
                <div class="d-flex align-center flex-wrap gap-2">
                  <span class="font-weight-bold">{{ req.supplier_name }}</span>
                  <VChip size="x-small" color="primary" variant="tonal">
                    {{ formatLabel(req.format_type) }}
                  </VChip>
                  <VChip size="x-small" :color="statusColor(req.status)" variant="flat">
                    {{ statusText(req.status) }}
                  </VChip>
                </div>
              </template>
              <template #subtitle>
                <span>
                  Tenant: <strong>{{ req.tenant_name || req.tenant_id }}</strong>
                  <span v-if="req.requested_by_name"> · Solicitado por: {{ req.requested_by_name }}</span>
                  <span v-if="req.supplier_rif"> · RIF: {{ req.supplier_rif }}</span>
                </span>
              </template>
            </VCardItem>

            <VDivider />

            <VCardText class="pt-3">
              <VTable density="compact" class="border rounded-lg">
                <thead>
                  <tr>
                    <th>Campo</th>
                    <th>Master Actual</th>
                    <th>Propuesto por Tenant</th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="row in buildDiffRows(req)"
                    :key="row.key"
                    :class="row.changed ? 'bg-warning-lighten-5' : ''"
                  >
                    <td class="font-weight-medium">{{ row.label }}</td>
                    <td>{{ row.currentVal }}</td>
                    <td>
                      <span :class="row.changed ? 'font-weight-bold text-primary' : ''">
                        {{ row.proposedVal }}
                      </span>
                    </td>
                  </tr>
                </tbody>
              </VTable>

              <div v-if="req.review_notes" class="mt-2 text-caption text-medium-emphasis">
                Nota de revisión: {{ req.review_notes }}
              </div>
            </VCardText>

            <VCardActions v-if="req.status === 'pending'" class="px-4 pb-3 justify-end gap-2">
              <VBtn
                color="error"
                variant="outlined"
                size="small"
                prepend-icon="tabler-x"
                :loading="processingId === req.id"
                :disabled="processingId === req.id"
                @click="rejectRequest(req)"
              >
                Rechazar
              </VBtn>
              <VBtn
                color="primary"
                variant="flat"
                size="small"
                prepend-icon="tabler-check"
                :loading="processingId === req.id"
                :disabled="processingId === req.id"
                @click="approveRequest(req)"
              >
                Aprobar y Propagar
              </VBtn>
            </VCardActions>
          </VCard>
        </div>
      </VCardText>
    </VCard>
  </VDialog>
</template>
