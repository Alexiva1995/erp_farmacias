<script setup>
import { computed, ref } from "vue";
import { capitalizeFirstAndLastName } from "@/@core/utils/formatters";
import { formatAmountOnly } from "@/utils/currencyFormatter";
import { useDisplay } from "vuetify";
import AppEmptyState from "@/components/AppEmptyState.vue";

const props = defineProps({
  orders: { type: Array, required: true },
  loading: { type: Boolean, default: false },
  totalOrders: { type: Number, required: true },
  itemsPerPage: { type: Number, required: true },
  page: { type: Number, required: true },
  headers: { type: Array, required: true },
  sortBy: { type: [String, Array], default: () => [] },
  orderBy: { type: String, default: "desc" },
  showThermalPrint: { type: Boolean, default: false },
  showPrintActions: { type: Boolean, default: true },
  processingFiscalIds: { type: Array, default: () => [] },
});

const { mobile } = useDisplay();

const sortByModel = computed(() => {
  if (!props.sortBy) return [];
  const key = Array.isArray(props.sortBy) ? props.sortBy[0] : props.sortBy;
  return key ? [{ key, order: props.orderBy || "desc" }] : [];
});

const emit = defineEmits(["update:options", "print-order", "print-order-thermal", "view-order", "cancel-order", "return-order", "create-fiscal-invoice"]);

const hasFiscalInvoice = (item) => {
  return !!(item?.fiscal_history?.id || item?.fiscalHistory?.id);
};

const hasFiscalInvoiceNumber = (item) => {
  return !!(item?.fiscal_history?.invoice_number || item?.fiscalHistory?.invoice_number);
};

const canCancelOrder = (item) => {
  if (typeof item?.can_cancel === "boolean") return item.can_cancel;
  const st = String(item?.status || "");
  if (["Cancelled", "cancelled", "Abandoned", "Abandonada"].includes(st)) return false;
  return !hasFiscalInvoiceNumber(item);
};

const canReturnOrder = (item) => {
  if (typeof item?.can_return === "boolean") return item.can_return;
  return item?.status === "Completed" && !canCancelOrder(item);
};

const date = (order) => {
  if (!order) return "N/A";
  if (typeof order === "string") {
    return order.split("T")[0].split(" ")[0];
  }
  const time = new Date(order);
  const year = time.getFullYear();
  const month = String(time.getMonth() + 1).padStart(2, "0");
  const day = String(time.getDate()).padStart(2, "0");
  return `${year}-${month}-${day}`;
};

const handleView = (orderId) => {
  emit("view-order", orderId);
};

const getPaymentSummary = (payments) => {
  if (!payments || payments.length === 0) {
    return { totalAmount: 0, currency: "N/A" };
  }

  const totalAmount = payments.reduce(
    (acc, current) => acc + (current.amount || 0),
    0
  );
  const currency = payments[0].currency || "N/A";
  return { totalAmount, currency };
};

const expansionIcon = (expanded) => {
  return expanded ? "tabler-chevron-up" : "tabler-chevron-down";
};

const expandedRows = ref([]);

const toggleExpand = (itemId) => {
  const index = expandedRows.value.indexOf(itemId);
  if (index === -1) {
    expandedRows.value.push(itemId);
  } else {
    expandedRows.value.splice(index, 1);
  }
};
const paymentMethodLabels = {
  cash_cop: "Efectivo",
  bank_transfer: "Transferencia",
  cash_bs: "Efectivo",
  mobile_payment: "Pago Móvil",
  biopago: "BIOPAGO",
  bank_transfer_bs: "Transferencia",
  debit_card: "T. Débito",
  credit_card: "T. Crédito",
  cash_usd: "Efectivo",
  binance: "Binance",
  paypal: "PayPal",
  credit: "Crédito",
};
const getPaymentMethodLabel = (methodValue) => {
  return paymentMethodLabels[methodValue] || methodValue;
};
const renderIdentification = (item) => {
  if (item.client?.identification_type) {
    return `${item.client.identification_type} ${item.client.identification}`;
  } else {
    return "N/A";
  }
};
const renderUsername = (item) => {
  if (item.client?.name) {
    return `${item.client.name} ${item.client.last_name}`;
  } else {
    return "N/A";
  }
};

const renderSellerName = (item) => {
  const name = item.seller?.username;
  return name ? capitalizeFirstAndLastName(name) : "N/A";
};

const statusColor = (status) => {
  if (status === "Completed") return "success";
  if (status === "Abandoned") return "warning";
  if (status === "Pending" || status === "Reserved") return "info";
  return "error";
};

const statusLabel = (status) => {
  if (status === "Completed") return "Completada";
  if (status === "Abandoned") return "Abandonada";
  if (status === "Cancelled") return "Cancelada";
  if (status === "Pending") return "Abierta";
  if (status === "Reserved") return "En Mesa";
  return status || "N/A";
};
</script>
<template>
  <VCard variant="flat" border class="rounded-lg overflow-hidden shadow-sm">
    <template v-if="mobile">
      <VDataIterator
        :items="props.orders"
        :items-per-page="props.itemsPerPage"
        :loading="props.loading"
      >
        <template v-slot:default="{ items }">
          <div class="pa-4 d-flex flex-column gap-4">
            <VCard
              v-for="item in items"
              :key="item.raw.id"
              variant="flat"
              border
              class="rounded-lg pa-4"
            >
              <div class="d-flex justify-space-between align-center mb-2">
                <span class="text-caption font-weight-bold text-primary">ID: {{ item.raw.id }}</span>
                <VChip
                  size="x-small"
                  :color="
                    item.raw.status === 'Completed'
                      ? 'success'
                      : item.raw.status === 'Abandoned'
                      ? 'warning'
                      : 'error'
                  "
                  class="font-weight-bold text-uppercase"
                >
                  {{ item.raw.status === 'Completed' ? 'Completado' : item.raw.status }}
                </VChip>
              </div>

              <div class="mb-3">
                <div class="d-flex align-center gap-2 mb-1">
                  <VIcon size="16" color="secondary">tabler-user</VIcon>
                  <span class="text-body-2 font-weight-bold">{{ renderUsername(item.raw) }}</span>
                </div>
                <div class="d-flex align-center gap-2 mb-1 text-medium-emphasis">
                  <VIcon size="16">tabler-id</VIcon>
                  <span class="text-caption">{{ renderIdentification(item.raw) }}</span>
                </div>
                <div class="d-flex align-center gap-2 text-medium-emphasis">
                  <VIcon size="16">tabler-calendar</VIcon>
                  <span class="text-caption">{{ date(item.raw.order_date) }}</span>
                </div>
              </div>

              <VDivider class="border-dashed mb-3" />

              <div class="d-flex justify-space-between align-center">
                <div>
                  <div class="text-caption text-medium-emphasis mb-n1">Total</div>
                  <div class="d-flex align-center gap-1">
                    <VChip
                      v-if="item.raw.fiscal_history?.spe || Number(item.raw.fiscal_history?.spe_surcharge_amount) > 0 || Number(item.raw.spe_surcharge_amount) > 0"
                      size="x-small"
                      color="error"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      IGTF 3%
                    </VChip>
                    <div class="text-h6 font-weight-black text-primary">
                      {{ formatAmountOnly(Number(item.raw.total_amount) || 0, item.raw.currency || 'COP') }}
                    </div>
                  </div>
                </div>
                <div class="d-flex gap-1">
                  <VBtn
                    icon="tabler-eye"
                    variant="tonal"
                    color="primary"
                    size="small"
                    @click="handleView(item.raw.id)"
                  />
                  <VBtn
                    v-if="!hasFiscalInvoiceNumber(item.raw) && item.raw.status !== 'Cancelled' && item.raw.status !== 'cancelled' && item.raw.status !== 'Abandonada' && item.raw.status !== 'Abandoned'"
                    :icon="!hasFiscalInvoice(item.raw) ? 'tabler-file-invoice' : 'tabler-printer'"
                    variant="tonal"
                    :color="!hasFiscalInvoice(item.raw) ? 'info' : 'warning'"
                    size="small"
                    :loading="props.processingFiscalIds.includes(item.raw.id)"
                    :disabled="props.processingFiscalIds.includes(item.raw.id)"
                    :title="!hasFiscalInvoice(item.raw) ? 'Crear e Imprimir Factura Fiscal' : 'Reenviar a Impresora Fiscal'"
                    @click="$emit('create-fiscal-invoice', item.raw.id)"
                  />
                  <VBtn
                    v-if="canReturnOrder(item.raw)"
                    icon="tabler-receipt-refund"
                    variant="tonal"
                    color="warning"
                    size="small"
                    title="Devolver / Nota de Crédito"
                    @click="$emit('return-order', item.raw.id)"
                  />
                  <VBtn
                    v-if="showPrintActions"
                    icon="tabler-printer"
                    variant="tonal"
                    color="secondary"
                    size="small"
                    @click="$emit('print-order', item.raw.id)"
                  />
                </div>
              </div>
            </VCard>
          </div>
        </template>

        <template v-slot:no-data>
          <div class="pa-8 text-center text-medium-emphasis">
            No hay órdenes para mostrar
          </div>
        </template>
      </VDataIterator>

      <!-- Paginación Móvil -->
      <div class="pa-4 border-t d-flex justify-center">
        <VPagination
          :model-value="props.page"
          :length="Math.ceil(props.totalOrders / props.itemsPerPage)"
          size="small"
          total-visible="5"
          @update:model-value="(p) => emit('update:options', { ...props, page: p })"
        />
      </div>
    </template>

    <VDataTableServer
      v-else
      :items-per-page="props.itemsPerPage"
      :page="props.page"
      :headers="props.headers"
      :items="props.orders"
      :items-length="props.totalOrders"
      :loading="props.loading"
      :sort-by="sortByModel"
      class="text-no-wrap"
      @update:options="(options) => emit('update:options', options)"
      :expanded="expandedRows"
    >
      <template #no-data>
        <AppEmptyState
          title="No se encontraron pedidos"
          message="No hay pedidos registrados con los filtros seleccionados."
          icon="tabler-shopping-cart-off"
        />
      </template>
      <!-- Skeleton Loader -->
      <template v-slot:loading>
        <VSkeletonLoader
          v-for="n in 5"
          :key="n"
          type="table-row"
          class="border-b"
        />
      </template>

      <template v-slot:item.id="{ item }">
        <div class="d-flex align-center gap-1">
          <span class="text-primary font-weight-black">#{{ item.id }}</span>
          <VTooltip v-if="item.psychotropic_controls_count > 0" text="Contiene Psicotrópicos / Récipe" location="top">
            <template #activator="{ props: tooltipProps }">
              <VChip v-bind="tooltipProps" size="x-small" color="warning" variant="tonal" class="font-weight-bold">
                PSIC
              </VChip>
            </template>
          </VTooltip>
          <VTooltip v-if="item.returns_count > 0" text="Tiene devoluciones registradas" location="top">
            <template #activator="{ props: tooltipProps }">
              <VChip v-bind="tooltipProps" size="x-small" color="secondary" variant="tonal" class="font-weight-bold">
                DEV
              </VChip>
            </template>
          </VTooltip>
          <VTooltip v-if="item.parent_order_id" :text="`Cuenta dividida de #${item.parent_order_id}`" location="top">
            <template #activator="{ props: tooltipProps }">
              <VChip v-bind="tooltipProps" size="x-small" color="info" variant="tonal" class="font-weight-bold">
                DIV
              </VChip>
            </template>
          </VTooltip>
        </div>
      </template>

      <template v-slot:item.fiscal_invoice="{ item }">
        <VChip
          v-if="item.fiscal_history?.invoice_number"
          size="x-small"
          color="success"
          variant="tonal"
          class="font-weight-bold"
        >
          {{ item.fiscal_history.invoice_number }}
        </VChip>
        <VChip
          v-else-if="item.fiscal_history?.is_queued"
          size="x-small"
          color="warning"
          variant="tonal"
          class="font-weight-bold"
        >
          En cola
        </VChip>
        <span v-else class="text-caption text-disabled">—</span>
      </template>

      <template v-slot:item.dining_table="{ item }">
        <div class="d-flex align-center gap-1">
          <VIcon
            size="15"
            :color="item.dining_table ? 'primary' : 'secondary'"
            :icon="item.dining_table ? 'tabler-armchair' : 'tabler-shopping-bag'"
          />
          <span class="text-body-2 font-weight-medium">
            {{ item.dining_table?.name || "Para llevar / Barra" }}
          </span>
        </div>
      </template>

      <template v-slot:item.guests_count="{ item }">
        <VChip v-if="item.guests_count" size="x-small" variant="tonal" color="secondary" class="font-weight-bold">
          <VIcon icon="tabler-users" size="12" class="me-1" />
          {{ item.guests_count }}
        </VChip>
        <span v-else class="text-caption text-disabled">—</span>
      </template>

      <template v-slot:item.identification="{ item }">
        {{ renderIdentification(item) }}
      </template>
      <template v-slot:item.client_full_name="{ item }">
        {{ renderUsername(item) }}
      </template>

      <template #['item.seller.username']="{ item }">
        {{ renderSellerName(item) }}
      </template>

      <template v-slot:item.total_amount="{ item }">
        <div class="d-flex align-center justify-end gap-1">
          <VChip
            v-if="item.fiscal_history?.spe || Number(item.fiscal_history?.spe_surcharge_amount) > 0 || Number(item.spe_surcharge_amount) > 0"
            size="x-small"
            color="error"
            variant="tonal"
            class="font-weight-bold me-1"
          >
            IGTF 3%
          </VChip>
          <span class="text-sm font-weight-black text-primary text-end">
            {{ formatAmountOnly(Number(item.total_amount) || 0, item.currency || 'COP') }}
          </span>
          <IconBtn
            v-if="item.has_multiple_currencies === true"
            @click="toggleExpand(item.id)"
          >
            <VIcon
              :icon="
                expandedRows.includes(item.id)
                  ? 'tabler-chevron-up'
                  : 'tabler-chevron-down'
              "
            />
          </IconBtn>
        </div>
      </template>

      <template v-slot:item.currency="{ item }">
        <span
          v-if="
            Array.isArray(item.payment_methods) &&
            item.payment_methods?.some((p) => p.method === 'credit')
          "
        >
          {{ item.currency }}*
        </span>
        <span v-else>
          {{ item.currency }}
        </span>
      </template>

      <template v-slot:item.status="{ item }">
        <VChip size="small" variant="tonal" :color="statusColor(item.status)" class="font-weight-bold">
          {{ statusLabel(item.status) }}
        </VChip>
      </template>

      <template #item.date="{ item }">
        <span>{{ date(item.order_date) }}</span>
      </template>

      <template #item.actions="{ item }">
        <div class="d-flex align-center gap-2">
          <IconBtn @click="handleView(item.id)" color="primary" title="Ver Detalle">
            <VIcon icon="tabler-eye" />
          </IconBtn>
          <VTooltip v-if="canCancelOrder(item)" text="Cancelar Orden (Caja Abierta / Sin Factura)" location="top">
            <template #activator="{ props: tooltipProps }">
              <IconBtn v-bind="tooltipProps" color="error" @click="$emit('cancel-order', item.id)">
                <VIcon icon="tabler-circle-x" />
              </IconBtn>
            </template>
          </VTooltip>
          <VTooltip v-else-if="canReturnOrder(item)" text="Devolver / Nota de Crédito" location="top">
            <template #activator="{ props: tooltipProps }">
              <IconBtn v-bind="tooltipProps" color="warning" @click="$emit('return-order', item.id)">
                <VIcon icon="tabler-receipt-refund" />
              </IconBtn>
            </template>
          </VTooltip>
          <VTooltip
            v-if="!hasFiscalInvoiceNumber(item) && item.status !== 'Cancelled' && item.status !== 'cancelled' && item.status !== 'Abandonada' && item.status !== 'Abandoned'"
            :text="!hasFiscalInvoice(item) ? 'Crear e Imprimir Factura Fiscal' : 'Reenviar a Impresora Fiscal'"
            location="top"
          >
            <template #activator="{ props: tooltipProps }">
              <IconBtn
                v-bind="tooltipProps"
                :color="!hasFiscalInvoice(item) ? 'info' : 'warning'"
                :loading="props.processingFiscalIds.includes(item.id)"
                :disabled="props.processingFiscalIds.includes(item.id)"
                @click="$emit('create-fiscal-invoice', item.id)"
              >
                <VIcon :icon="!hasFiscalInvoice(item) ? 'tabler-file-invoice' : 'tabler-printer'" />
              </IconBtn>
            </template>
          </VTooltip>
          <VTooltip
            v-if="item.status === 'Completed' || item.status === 'completed'"
            text="Procesar Devolución"
            location="top"
          >
            <template #activator="{ props: tooltipProps }">
              <IconBtn
                v-bind="tooltipProps"
                color="secondary"
                :to="{ path: '/tpv/returns', query: { order_id: item.id } }"
              >
                <VIcon icon="tabler-arrow-back-up" />
              </IconBtn>
            </template>
          </VTooltip>
          <template v-if="showPrintActions">
            <IconBtn @click="$emit('print-order', item.id)">
              <VIcon icon="tabler-printer" />
            </IconBtn>
            <VTooltip v-if="showThermalPrint" text="Ticket 54mm térmico" location="top">
              <template #activator="{ props: tooltipProps }">
                <IconBtn v-bind="tooltipProps" @click="$emit('print-order-thermal', item.id)" color="secondary">
                  <VIcon icon="tabler-receipt" />
                </IconBtn>
              </template>
            </VTooltip>
          </template>
        </div>
      </template>

      <template v-slot:expanded-row="{ columns, item }">
        <tr>
          <td :colspan="columns.length">
            <VList>
              <VListItem
                v-for="(payment, index) in item.payment_methods"
                :key="index"
                class="my-2"
              >
                <VListItemTitle>
                  Método: {{ getPaymentMethodLabel(payment.method) }}
                </VListItemTitle>
                <VListItemSubtitle>
                  Monto: {{ formatAmountOnly(Number(payment.amount) || 0, payment.currency || 'COP') }}
                </VListItemSubtitle>
              </VListItem>
            </VList>
          </td>
        </tr>
      </template>
    </VDataTableServer>
  </VCard>
</template>

<style scoped>
:deep(.v-data-table) {
  .v-data-table-header th {
    background-color: rgb(var(--v-theme-surface)) !important;
    font-weight: 700 !important;
    text-transform: uppercase !important;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
  }
}
</style>
