<script setup>
import axios from "@/plugins/axios";
import { toast, Swal } from "@/plugins/sweetalert";
import { pdfPurchaseOrderGenerator } from "@/utils/pdfPurchaseOrderGenerator";
import { computed, ref, watch } from "vue";
import { useDisplay } from "vuetify";

const props = defineProps({
  modelValue: { type: Boolean, required: true },
  purchaseOrder: { type: Object, default: () => ({}) },
  isAdmin: { type: Boolean, default: false },
});

const emit = defineEmits(["update:modelValue", "refresh"]);

const { mobile } = useDisplay();

const loading = ref(false);
const saving = ref(false);
const sending = ref(false);
const resending = ref(false);
const reverting = ref(false);
const details = ref([]);
const page = ref(1);
const itemsPerPage = ref(10);
const totalDetails = ref(0);
const searchQuery = ref("");

// Estado de edición
const affectedRows = ref(new Map());
const isDirty = computed(() => {
  return details.value.some(
    (r) =>
      r.quantity !== affectedRows.value.get(r.id)?.quantity ||
      r.unit_cost !== affectedRows.value.get(r.id)?.unit_cost
  );
});

const isBelowMinOrder = computed(() => {
  const isPending = props.purchaseOrder?.status === 0 || props.purchaseOrder?.status === "0";
  const min = Number(props.purchaseOrder?.min_order_amount || 0);
  const total = Number(props.purchaseOrder?.total_amount || 0);
  return isPending && min > 0 && total < min;
});

// Optimización de precios en vivo ("Revisar mejor precio")
const bestPriceLoading = ref(false);
const applyingBestPrices = ref(false);
const showBestPriceDialog = ref(false);
const bestPriceData = ref({ count: 0, total_savings_usd: 0, items: [] });

const checkBestPrices = async () => {
  const isPending = props.purchaseOrder?.status === 0 || props.purchaseOrder?.status === "0";
  if (!isPending || !props.purchaseOrder?.id) {
    bestPriceData.value = { count: 0, total_savings_usd: 0, items: [] };
    return;
  }
  bestPriceLoading.value = true;
  try {
    const { data } = await axios.get(`/suppliers/purchase-orders/${props.purchaseOrder.id}/check-best-prices`);
    bestPriceData.value = data.data || { count: 0, total_savings_usd: 0, items: [] };
  } catch {
    bestPriceData.value = { count: 0, total_savings_usd: 0, items: [] };
  } finally {
    bestPriceLoading.value = false;
  }
};

const applyBestPrices = async (detailIds) => {
  if (!detailIds?.length) return;
  applyingBestPrices.value = true;
  try {
    const { data } = await axios.post(`/suppliers/purchase-orders/${props.purchaseOrder.id}/apply-best-prices`, {
      detail_ids: detailIds,
    });
    toast.success(`Se reasignaron ${data.data?.moved_count || detailIds.length} producto(s) al mejor precio.`);
    showBestPriceDialog.value = false;
    await fetchDetails();
    await checkBestPrices();
    emit("refresh");
  } catch (error) {
    toast.error(error.response?.data?.message || "No se pudo optimizar el pedido.");
  } finally {
    applyingBestPrices.value = false;
  }
};

let searchDebounceTimer;
watch(searchQuery, () => {
  clearTimeout(searchDebounceTimer);
  searchDebounceTimer = setTimeout(() => {
    page.value = 1;
    fetchDetails();
  }, 300);
});

const closeDialog = () => {
  emit("update:modelValue", false);
  page.value = 1;
  searchQuery.value = "";
};

const formatDate = (dateString) => {
  if (!dateString) return "N/A";
  try {
    const date = new Date(dateString);
    return date.toLocaleDateString("es-ES", {
      year: "numeric",
      month: "long",
      day: "numeric",
    });
  } catch (error) {
    return "Fecha inválida";
  }
};

const headers = [
  { title: "Producto", key: "product_name", sortable: true },
  { title: "Cantidad", key: "quantity", sortable: true, width: "150px" },
  { title: "Costo Unit.", key: "unit_cost", sortable: true },
  { title: "Subtotal", key: "subtotal", sortable: true },
  { title: "Estado", key: "actions", sortable: false, align: "center" },
];

const getStatusLabel = (status) => {
  const labels = {
    0: "PENDIENTE",
    1: "ENVIADA",
    2: "COMPLETADA",
  };
  if (status === true || status === 2) return "COMPLETADA";
  return labels[status] || "PENDIENTE";
};

const getStatusColor = (status) => {
  const colors = {
    0: "warning",
    1: "info",
    2: "success",
  };
  if (status === true || status === 2) return "success";
  return colors[status] || "warning";
};

const sortBy = ref([]);

const fetchDetails = async (options = null) => {
  if (!props.purchaseOrder?.id) return;
  
  if (options) {
    if (options.page !== undefined) page.value = options.page;
    if (options.itemsPerPage !== undefined) itemsPerPage.value = options.itemsPerPage;
    if (options.sortBy !== undefined) sortBy.value = options.sortBy;
  }

  loading.value = true;
  const currentSort = sortBy.value?.[0];

  try {
    const { data } = await axios.get(`/suppliers/purchase-orders/${props.purchaseOrder.id}`, {
      params: { 
        page: page.value, 
        perPage: itemsPerPage.value,
        search: searchQuery.value,
        sortBy: currentSort?.key || null,
        sortOrder: currentSort?.order || null,
      },
    });
    details.value = data.data;
    totalDetails.value = data.total;

    // Inicializar estado para detección de cambios
    affectedRows.value = new Map(
      data.data.map((d) => [d.id, { quantity: d.quantity, unit_cost: d.unit_cost }])
    );
  } catch (error) {
    toast.error("Error al cargar los productos de la orden.");
  } finally {
    loading.value = false;
  }
};

const handleSave = async () => {
  const affected = details.value.filter(
    (r) =>
      r.quantity !== affectedRows.value.get(r.id)?.quantity ||
      r.unit_cost !== affectedRows.value.get(r.id)?.unit_cost
  );

  if (affected.length === 0) return;

  saving.value = true;
  try {
    const { data } = await axios.put(`/suppliers/purchase-orders/${props.purchaseOrder.id}`, {
      details: affected,
    });
    if (data.status === "ok" || data.success) {
      toast.success("Cambios guardados correctamente.");
      fetchDetails();
      emit("refresh");
    }
  } catch (error) {
    toast.error("Error al guardar los cambios.");
  } finally {
    saving.value = false;
  }
};

const handleConfirmSent = async (force = false) => {
  const isFinishing = props.purchaseOrder.status === 1 || props.purchaseOrder.sent_at;

  // Validación de pedido mínimo para órdenes en estado pendiente (status 0)
  if (!isFinishing && Number(props.purchaseOrder?.min_order_amount || 0) > 0) {
    const total = Number(props.purchaseOrder.total_amount || 0);
    const min = Number(props.purchaseOrder.min_order_amount);
    if (total < min) {
      toast.error(`El monto total de la orden (${total.toFixed(2)}) no alcanza el pedido mínimo configurado (${min.toFixed(2)}).`);
      return;
    }
  }

  sending.value = true;
  try {
    const url = isFinishing 
      ? `/suppliers/purchase-orders/${props.purchaseOrder.id}/finish` 
      : `/suppliers/purchase-orders/${props.purchaseOrder.id}/confirm-sent`;
      
    const payload = isFinishing ? {} : { force: force === true };
    const { data } = await axios.post(url, payload);
    if (data.success !== false) {
      toast.success(data.message || (isFinishing ? "Orden finalizada correctamente." : "Orden marcada como enviada."));
      emit("refresh");
      closeDialog(false);
    } else {
      toast.error(data.message || "Error al procesar la solicitud.");
    }
  } catch (error) {
    const errorMsg = error.response?.data?.message || "Error al procesar la solicitud.";
    
    // Si la transmisión falló y estamos confirmando el envío de una orden pendiente
    if (!isFinishing && !force && (error.response?.data?.can_force || error.response?.status === 400)) {
      sending.value = false;
      const confirmManual = await Swal.fire({
        title: "Fallo en Transmisión con el Proveedor",
        html: `
          <div style="font-size: 13px; text-align: left; line-height: 1.5;">
            <p style="margin-bottom: 8px; color: #ea5455; font-weight: 600;">Detalle reportado:</p>
            <p style="margin-bottom: 12px; padding: 8px; background: rgba(0,0,0,0.05); border-radius: 6px; word-break: break-word;">${errorMsg}</p>
            <p style="margin-bottom: 0;">¿Deseas marcar la orden de compra como <strong>Enviada</strong> en el sistema de todas formas para gestionarla manualmente (por WhatsApp o PDF)?</p>
          </div>
        `,
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Sí, marcar como enviada",
        cancelButtonText: "Cancelar",
        confirmButtonColor: "#28c76f",
        cancelButtonColor: "#808390",
      });

      if (confirmManual.isConfirmed) {
        sending.value = true;
        try {
          const forceResp = await axios.post(`/suppliers/purchase-orders/${props.purchaseOrder.id}/confirm-sent`, { force: true });
          toast.success(forceResp.data?.message || "Orden de compra marcada como enviada correctamente.");
          emit("refresh");
          closeDialog(false);
          return;
        } catch (forceErr) {
          toast.error(forceErr.response?.data?.message || "No se pudo marcar la orden como enviada.");
          return;
        } finally {
          sending.value = false;
        }
      }
      return;
    }

    toast.error(errorMsg);
  } finally {
    sending.value = false;
  }
};

const resendLabel = computed(() => {
  if (props.purchaseOrder?.transmission_type === "api") return "API";
  if (props.purchaseOrder?.transmission_type === "email") return "CORREO";
  if (props.purchaseOrder?.transmission_type === "ftp") return "FTP";
  return "ENVIAR";
});

const canResend = computed(() => {
  return props.purchaseOrder?.status === 1 && Boolean(props.purchaseOrder?.transmission_type);
});

// Reenviar pedido al proveedor (FTP, API o Correo)
const handleResendFtp = async () => {
  resending.value = true;
  try {
    const { data } = await axios.post(`/suppliers/purchase-orders/${props.purchaseOrder.id}/resend-ftp`);
    if (data.success) {
      toast.success(data.message || "Pedido retransmitido con éxito.");
      emit("refresh");
    } else {
      toast.error(data.message || "Error al transmitir el pedido.");
    }
  } catch (error) {
    toast.error(error.response?.data?.message || "Error al transmitir el pedido al proveedor.");
  } finally {
    resending.value = false;
  }
};

// Revertir el estado de la orden de compra a Enviada
const handleRevertToSent = async () => {
  reverting.value = true;
  try {
    await axios.post(`/suppliers/purchase-orders/${props.purchaseOrder.id}/revert-to-sent`);
    toast.success("Orden devuelta a estado enviada correctamente.");
    emit("refresh");
    closeDialog(false);
  } catch (error) {
    toast.error("Error al devolver la orden a enviada.");
  } finally {
    reverting.value = false;
  }
};

const handleExport = async () => {
  toast.info("Generando PDF...");
  try {
    const { data } = await axios.get(`/suppliers/purchase-orders/${props.purchaseOrder.id}/export`);
    pdfPurchaseOrderGenerator({
      details: data.data,
      supplier: props.purchaseOrder.supplier_name,
      total_quantity: props.purchaseOrder.total_quantity,
      total_cost: props.purchaseOrder.total_amount,
      id: props.purchaseOrder.id,
    });
  } catch (error) {
    toast.error("Error al exportar PDF.");
  }
};

const updateStatus = async (detailId, status) => {
  try {
    const { data } = await axios.put(`/suppliers/purchase-orders/details/update-status/${detailId}`, { status });
    if (data.status) {
      toast.success(data.message);
      fetchDetails();
    }
  } catch (error) {
    toast.error("Error al actualizar estado del producto.");
  }
};

const deleteDetail = async (id) => {
  try {
    await axios.delete(`/suppliers/purchase-orders/details/${id}`);
    toast.success("Producto eliminado de la orden.");
    fetchDetails();
    emit("refresh");
  } catch (error) {
    toast.error("Error al eliminar el producto.");
  }
};

watch(
  [() => props.purchaseOrder, () => props.modelValue],
  ([po, open]) => {
    if (po?.id && open) {
      fetchDetails();
      checkBestPrices();
    }
  },
  { deep: true }
);
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-inline-size="1000px"
    :fullscreen="mobile"
    @update:model-value="closeDialog"
    persistent
    scrollable
  >
    <VCard class="management-dialog rounded-lg overflow-hidden">
      <VCardTitle class="pa-0">
        <div class="header-gradient pa-4 d-flex align-center text-white">
          <div class="d-flex align-center gap-3">
            <VAvatar color="white" variant="tonal" size="44" class="rounded-lg">
              <VIcon icon="tabler-clipboard-list" color="white" />
            </VAvatar>
            <div>
              <div class="text-h6 font-weight-black leading-tight">Orden de Compra {{ purchaseOrder.id }}</div>
              <div class="text-caption text-white opacity-80 font-weight-bold uppercase truncate" style="max-inline-size: 250px;">
                {{ purchaseOrder.supplier_name }}
              </div>
            </div>
          </div>
          <VSpacer />
          <VBtn icon variant="tonal" color="white" @click="closeDialog" density="comfortable" class="rounded-lg">
            <VIcon>tabler-x</VIcon>
          </VBtn>
        </div>
      </VCardTitle>

      <VCardText class="pa-0 bg-surface">
        <!-- Resumen Superior Adaptativo -->
        <div class="pa-4 bg-var-theme-background border-b shadow-inner-sm">
          <VRow no-gutters class="gap-y-4">
            <VCol cols="6" md="3">
              <div class="text-xxs text-uppercase text-disabled font-weight-black mb-1">Solicitud</div>
              <div class="d-flex align-center gap-1">
                <VIcon icon="tabler-calendar" size="16" class="text-primary" />
                <span class="text-sm font-weight-bold">{{ formatDate(purchaseOrder.order_date) }}</span>
              </div>
            </VCol>
            <VCol cols="6" md="3" class="text-right text-md-left">
              <div class="text-xxs text-uppercase text-disabled font-weight-black mb-1">Entrega Est.</div>
              <div class="d-flex align-center gap-1 justify-end justify-md-start">
                <span class="text-sm font-weight-bold" :class="purchaseOrder.tentative_delivery_date ? 'text-success' : 'text-warning'">
                  {{ formatDate(purchaseOrder.tentative_delivery_date) || 'No definida' }}
                </span>
                <VIcon icon="tabler-truck-delivery" size="16" :class="purchaseOrder.tentative_delivery_date ? 'text-success' : 'text-warning'" />
              </div>
            </VCol>
            <VCol cols="6" md="3">
              <div class="text-xxs text-uppercase text-disabled font-weight-black mb-1">Estado</div>
              <VChip
                :color="getStatusColor(purchaseOrder.status)"
                size="x-small"
                label
                variant="tonal"
                class="font-weight-black rounded"
              >
                {{ getStatusLabel(purchaseOrder.status) }}
              </VChip>
            </VCol>
            <VCol cols="6" md="3" class="text-right">
              <div class="text-xxs text-uppercase text-disabled font-weight-black mb-1">
                Total Orden
                <span v-if="Number(purchaseOrder.min_order_amount || 0) > 0" class="text-warning ms-1">
                  (Mín: {{ Number(purchaseOrder.min_order_amount).toLocaleString('es-ES', { minimumFractionDigits: 2 }) }})
                </span>
              </div>
              <div class="text-h6 font-weight-black leading-tight" :class="isBelowMinOrder ? 'text-error' : 'text-primary'">
                {{ Number(purchaseOrder.total_amount).toLocaleString('es-ES', { minimumFractionDigits: 2 }) }}
              </div>
            </VCol>
          </VRow>

          <!-- Alerta de Pedido Mínimo no alcanzado -->
          <VAlert
            v-if="isBelowMinOrder"
            type="warning"
            variant="tonal"
            density="compact"
            icon="tabler-alert-triangle"
            class="mt-3 rounded-lg"
          >
            <span class="text-xs font-weight-bold">
              Pedido mínimo no alcanzado: Este proveedor requiere un monto mínimo de 
              <strong>{{ Number(purchaseOrder.min_order_amount).toLocaleString('es-ES', { minimumFractionDigits: 2 }) }}</strong>. 
              No se puede enviar la orden hasta alcanzar el monto exigido.
            </span>
          </VAlert>

          <VAlert
            v-if="bestPriceData.count > 0"
            color="success"
            variant="tonal"
            density="compact"
            icon="tabler-discount-2"
            class="mt-3 rounded-lg"
          >
            <div class="d-flex flex-wrap align-center justify-space-between gap-2">
              <span class="text-xs font-weight-bold">
                {{ bestPriceData.count }} producto(s) tienen mejor precio en otra droguería (Ahorro estimado: <strong>${{ Number(bestPriceData.total_savings_usd).toFixed(2) }}</strong>).
              </span>
              <div class="d-flex align-center gap-2">
                <VBtn
                  size="x-small"
                  variant="outlined"
                  color="success"
                  @click="showBestPriceDialog = true"
                >
                  Revisar detalle
                </VBtn>
                <VBtn
                  size="x-small"
                  variant="flat"
                  color="success"
                  :loading="applyingBestPrices"
                  @click="applyBestPrices(bestPriceData.items.map(i => i.detail_id))"
                >
                  Cambiar todos al mejor precio
                </VBtn>
              </div>
            </div>
          </VAlert>
        </div>

        <!-- Buscador de Productos -->
        <div class="px-4 py-3 border-b bg-surface d-flex align-center">
          <AppTextField
            v-model="searchQuery"
            placeholder="Buscar producto por nombre..."
            prepend-inner-icon="tabler-search"
            density="compact"
            hide-details
            clearable
            class="w-100 max-w-sm"
          />
        </div>

        <!-- Vista Escritorio -->
        <VDataTableServer
          v-if="!mobile"
          v-model:items-per-page="itemsPerPage"
          v-model:page="page"
          :headers="headers"
          :items="details"
          :items-length="totalDetails"
          :loading="loading"
          @update:options="fetchDetails"
          density="comfortable"
          hover
          class="premium-table min-h-400"
        >
          <template #item.product_name="{ item }">
            <div class="d-flex flex-column py-2">
              <span class="font-weight-black text-sm text-high-emphasis">{{ item.product_name }}</span>
            </div>
          </template>
 
          <template #item.quantity="{ item }">
            <div class="d-flex align-center gap-2" :class="mobile ? 'py-2' : ''">
              <AppTextField
                v-if="purchaseOrder.status === 0"
                v-model.number="item.quantity"
                type="number"
                density="compact"
                hide-details
                class="max-inline-size-100 font-weight-black"
                @input="item.quantity = Math.max(0, item.quantity)"
              />
              <span v-else class="text-sm font-weight-black">{{ item.quantity }} u.</span>
            </div>
          </template>
 
          <template #item.unit_cost="{ item }">
            <span class="text-sm font-weight-bold text-disabled">{{ Number(item.unit_cost).toFixed(2) }}</span>
          </template>

          <template #item.subtotal="{ item }">
            <span class="font-weight-black text-sm text-primary">{{ (item.quantity * item.unit_cost).toFixed(2) }}</span>
          </template>

          <template #item.actions="{ item }">
            <div class="d-flex align-center justify-center gap-2">
              <!-- En estado Pendiente: Solo botón de eliminar -->
              <template v-if="purchaseOrder.status === 0">
                <VBtn
                  icon
                  size="32"
                  variant="text"
                  color="error"
                  class="rounded-lg"
                  @click="deleteDetail(item.id)"
                >
                  <VIcon icon="tabler-trash" size="18" />
                  <VTooltip activator="parent" location="top">Eliminar de la orden</VTooltip>
                </VBtn>
              </template>

              <!-- En estado Enviada u otro: Acciones de recepción / rechazo -->
              <template v-else-if="item.received === null">
                <VBtn
                  icon
                  size="32"
                  variant="tonal"
                  color="success"
                  class="rounded-lg"
                  @click="updateStatus(item.id, true)"
                >
                  <VIcon icon="tabler-check" size="18" />
                  <VTooltip activator="parent" location="top">Recibir</VTooltip>
                </VBtn>
                <VBtn
                  icon
                  size="32"
                  variant="tonal"
                  color="error"
                  class="rounded-lg"
                  @click="updateStatus(item.id, false)"
                >
                  <VIcon icon="tabler-x" size="18" />
                  <VTooltip activator="parent" location="top">Rechazar</VTooltip>
                </VBtn>
              </template>

              <VChip
                v-else
                :color="item.received ? 'success' : 'error'"
                size="x-small"
                label
                class="font-weight-black rounded"
              >
                {{ item.received ? 'RECIBIDO' : 'RECHAZADO' }}
              </VChip>
            </div>
          </template>
        </VDataTableServer>

        <!-- Vista Móvil (Cards) -->
        <div v-else class="mobile-products-view pa-4 d-flex flex-column gap-4 bg-var-theme-background">
          <template v-if="details.length > 0">
            <VCard
              v-for="item in details"
              :key="item.id"
              variant="flat"
              border
              class="rounded-lg premium-card overflow-hidden"
            >
              <div class="pa-4 bg-white border-b position-relative">
                <div class="text-sm font-weight-black text-high-emphasis mb-2 uppercase leading-tight">
                  {{ item.product_name }}
                </div>
                <div class="d-flex justify-space-between align-center">
                  <VChip size="x-small" color="primary" variant="tonal" class="font-weight-black">
                    {{ Number(item.unit_cost).toFixed(2) }} /u
                  </VChip>
                  <div class="text-xs font-weight-black text-primary">
                    SUBTOTAL: {{ (item.quantity * item.unit_cost).toFixed(2) }}
                  </div>
                </div>
              </div>

              <VCardText class="pa-4 bg-var-theme-background-light">
                <div class="d-flex align-center justify-space-between gap-4">
                  <!-- Control de Cantidad -->
                  <div class="d-flex flex-column flex-grow-1">
                    <span class="text-xxs text-disabled font-weight-black uppercase mb-1">Cantidad</span>
                    <AppTextField
                      v-if="purchaseOrder.status === 0"
                      v-model.number="item.quantity"
                      type="number"
                      density="compact"
                      hide-details
                      class="max-inline-size-100 font-weight-black"
                      @input="item.quantity = Math.max(0, item.quantity)"
                    />
                    <span v-else class="text-sm font-weight-black text-primary">{{ item.quantity }} u.</span>
                  </div>

                  <!-- Acciones de Estado Móvil -->
                  <div class="d-flex align-center gap-2">
                    <template v-if="purchaseOrder.status === 0">
                      <VBtn
                        icon
                        size="36"
                        variant="tonal"
                        color="error"
                        class="rounded-lg"
                        @click="deleteDetail(item.id)"
                      >
                        <VIcon icon="tabler-trash" size="20" />
                      </VBtn>
                    </template>
                    <template v-else-if="item.received === null">
                      <VBtn
                        icon
                        size="36"
                        variant="elevated"
                        color="success"
                        class="rounded-lg shadow-sm"
                        @click="updateStatus(item.id, true)"
                      >
                        <VIcon icon="tabler-check" size="20" />
                      </VBtn>
                      <VBtn
                        icon
                        size="36"
                        variant="elevated"
                        color="error"
                        class="rounded-lg shadow-sm"
                        @click="updateStatus(item.id, false)"
                      >
                        <VIcon icon="tabler-x" size="20" />
                      </VBtn>
                    </template>
                    <VChip
                      v-else
                      :color="item.received ? 'success' : 'error'"
                      size="small"
                      label
                      class="font-weight-black rounded px-4"
                    >
                      {{ item.received ? 'RECIBIDO' : 'RECHAZADO' }}
                    </VChip>
                  </div>
                </div>
              </VCardText>
            </VCard>
          </template>

          <!-- Paginación Móvil -->
          <div class="d-flex justify-center mt-4" v-if="totalDetails > itemsPerPage">
            <VPagination
              v-model="page"
              :length="Math.ceil(totalDetails / itemsPerPage)"
              total-visible="3"
              size="small"
              @update:model-value="fetchDetails"
            />
          </div>
        </div>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 bg-surface gap-3 flex-wrap flex-md-nowrap">
        <VBtn
          color="secondary"
          variant="tonal"
          prepend-icon="tabler-download"
          @click="handleExport"
          class="flex-grow-1 font-weight-black rounded-lg"
          size="large"
        >
          PDF
        </VBtn>

        <!-- Botón Reenviar al Proveedor (Solo en Enviadas y si tiene conexión/transmisión configurada) -->
        <VBtn
          v-if="canResend"
          color="info"
          variant="tonal"
          :prepend-icon="purchaseOrder.transmission_type === 'email' ? 'tabler-mail-forward' : (purchaseOrder.transmission_type === 'api' ? 'tabler-api-app' : 'tabler-upload')"
          @click="handleResendFtp"
          :loading="resending"
          class="flex-grow-1 font-weight-black rounded-lg shadow-sm"
          size="large"
        >
          {{ resendLabel }}
        </VBtn>

        <VTooltip
          :disabled="!isBelowMinOrder"
          text="El monto de la orden no alcanza el pedido mínimo configurado para este proveedor"
        >
          <template #activator="{ props: tooltipProps }">
            <span v-bind="tooltipProps" class="flex-grow-1">
              <VBtn
                v-if="purchaseOrder.status !== 2"
                :color="purchaseOrder.status === 1 ? 'primary' : 'success'"
                variant="elevated"
                :prepend-icon="purchaseOrder.status === 1 ? 'tabler-circle-check' : 'tabler-send'"
                @click="() => handleConfirmSent(false)"
                :loading="sending"
                :disabled="isBelowMinOrder"
                class="w-100 font-weight-black rounded-lg shadow-sm"
                size="large"
              >
                {{ purchaseOrder.status === 1 ? 'Finalizar' : 'Confirmar Envío' }}
              </VBtn>
            </span>
          </template>
        </VTooltip>

        <!-- Botón para marcar directamente como enviada de forma manual (sin transmisión externa) -->
        <VBtn
          v-if="purchaseOrder.status === 0"
          color="success"
          variant="outlined"
          prepend-icon="tabler-check"
          @click="handleConfirmSent(true)"
          :loading="sending"
          :disabled="isBelowMinOrder"
          class="flex-grow-1 font-weight-black rounded-lg shadow-sm"
          size="large"
        >
          Marcar Enviada (Manual)
        </VBtn>

        <VBtn
          v-if="isDirty"
          color="warning"
          variant="elevated"
          prepend-icon="tabler-device-floppy"
          @click="handleSave"
          :loading="saving"
          class="flex-grow-1 font-weight-black rounded-lg shadow-sm"
          size="large"
        >
          Guardar Cambios
        </VBtn>
        
        <VBtn
          color="secondary"
          variant="outlined"
          @click="closeDialog"
          class="flex-grow-1 font-weight-black rounded-lg d-none d-md-flex"
          size="large"
        >
          Cerrar
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- Modal Detalle Revisar Mejor Precio -->
  <VDialog v-model="showBestPriceDialog" max-width="860">
    <VCard class="rounded-xl">
      <VCardTitle class="d-flex align-center justify-space-between pa-4 bg-success text-white">
        <div class="d-flex align-center gap-2">
          <VIcon icon="tabler-discount-2" />
          <span class="font-weight-bold">Oportunidades de Mejor Precio en Otra Droguería</span>
        </div>
        <VBtn icon="tabler-x" variant="text" color="white" size="small" @click="showBestPriceDialog = false" />
      </VCardTitle>
      <VCardText class="pa-4">
        <VTable density="compact" hover>
          <thead>
            <tr>
              <th>Producto</th>
              <th class="text-center">Cant.</th>
              <th>Actual</th>
              <th class="text-end">Precio Actual</th>
              <th>Mejor Droguería</th>
              <th class="text-end">Mejor Precio</th>
              <th class="text-end">Ahorro</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="opp in bestPriceData.items" :key="opp.detail_id">
              <td class="font-weight-bold text-xs">{{ opp.product_name }}</td>
              <td class="text-center text-xs">{{ opp.quantity }}</td>
              <td class="text-xs text-medium-emphasis">{{ opp.current_supplier }}</td>
              <td class="text-end text-xs">${{ Number(opp.current_cost_usd).toFixed(2) }}</td>
              <td class="text-xs font-weight-bold text-success">{{ opp.best_supplier }}</td>
              <td class="text-end text-xs font-weight-bold text-success">${{ Number(opp.best_cost_usd).toFixed(2) }}</td>
              <td class="text-end text-xs">
                <VChip size="x-small" color="success" variant="tonal">
                  -${{ Number(opp.savings_usd).toFixed(2) }} ({{ opp.savings_pct }}%)
                </VChip>
              </td>
            </tr>
          </tbody>
        </VTable>
      </VCardText>
      <VCardActions class="pa-4 pt-0 justify-end gap-2">
        <VBtn variant="outlined" color="secondary" @click="showBestPriceDialog = false">Cerrar</VBtn>
        <VBtn
          color="success"
          variant="flat"
          :loading="applyingBestPrices"
          @click="applyBestPrices(bestPriceData.items.map(i => i.detail_id))"
        >
          Cambiar todos al mejor precio (${{ Number(bestPriceData.total_savings_usd).toFixed(2) }})
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.header-gradient {
  background: linear-gradient(135deg, rgb(var(--v-theme-primary)) 0%, #1e293b 100%);
}

.shadow-inner-sm {
  box-shadow: inset 0 2px 4px 0 rgba(0, 0, 0, 5%);
}

.max-inline-size-100 {
  max-inline-size: 100px;
}

.text-xxs {
  font-size: 0.65rem !important;
}

.text-disabled {
  color: rgba(var(--v-theme-on-surface), var(--v-disabled-opacity)) !important;
}

.min-h-400 {
  min-block-size: 400px;
}

.leading-tight {
  line-height: 1.25;
}

.truncate {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.premium-table :deep(th) {
  background-color: white !important;
  block-size: 52px !important;
  border-block-end: 1px solid rgba(var(--v-border-color), 0.05) !important;
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
  font-size: 0.75rem !important;
  font-weight: 700 !important;
  letter-spacing: 0.05em;
  text-transform: uppercase;
}

.premium-table :deep(td) {
  padding-block: 8px !important;
  border-block-end: 1px dashed rgba(var(--v-border-color), 0.1) !important;
}

@media (max-width: 600px) {
  .management-dialog {
    border-radius: 0 !important;
  }
}
</style>
