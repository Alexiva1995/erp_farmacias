<script setup>
import { computed } from "vue";
import { storeToRefs } from "pinia";
import AppMobilePagination from "@/components/AppMobilePagination.vue";
import AppEmptyState from "@/components/AppEmptyState.vue";
import { formatDateSimple, parseLocalDate } from "@/utils/formatters";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductFormatting } from "@/composables/useProductFormatting";
import { useProductPermissions } from "@/composables/useProductPermissions";

const props = defineProps({
  lots: { type: Array, required: true },
  totalLots: { type: Number, required: true },
  loading: { type: Boolean, default: false },
  itemsPerPage: { type: Number, required: true },
  page: { type: Number, required: true },
  emptyTitle: { type: String, default: "Sin lotes encontrados" },
  emptyMessage: { type: String, default: "No hay lotes que coincidan con los filtros seleccionados." },
  emptyIcon: { type: String, default: "tabler-package-off" },
});

const emit = defineEmits(["update:options", "adjust-lot"]);

const brandingStore = useBrandingStore();
const { labels } = storeToRefs(brandingStore);
const { isPharmacy, isRestaurant, showExpirations } = useProductFormatting();
const { canEdit } = useProductPermissions();

const WARNING_EXPIRATION_DAYS = 90;

const headers = computed(() => {
  const baseHeaders = [
    { title: "ID", key: "product_id", sortable: false },
    { title: "PRODUCTO", key: "product.name", sortable: true, width: "34%" },
    { title: "LOTE", key: "lot_number", sortable: true },
    { title: "UBICACIÓN", key: "location", sortable: true },
  ];

  if (showExpirations.value) {
    baseHeaders.push({ title: "EXP. (FEFO)", key: "expiration_date", sortable: true });
  }

  baseHeaders.push({ title: "ESTADO", key: "status", sortable: true });
  baseHeaders.push({ title: "STOCK LOTE", key: "quantity", sortable: true, align: "end" });

  if (canEdit.value) {
    baseHeaders.push({ title: "Acciones", key: "actions", sortable: false, align: "center" });
  }

  return baseHeaders;
});

const getExpirationInfo = (expirationDate) => {
  const parsed = parseLocalDate(expirationDate);
  if (!parsed) {
    return { text: "N/A", color: "secondary", status: "none" };
  }

  const today = new Date();
  today.setHours(0, 0, 0, 0);

  if (parsed < today) {
    return { text: `EXPIRADO (${formatDateSimple(expirationDate)})`, color: "error", status: "expired" };
  }

  const diffDays = Math.ceil((parsed - today) / (1000 * 60 * 60 * 24));

  return {
    text: formatDateSimple(expirationDate),
    color: diffDays <= WARNING_EXPIRATION_DAYS ? "warning" : "success",
    status: diffDays <= WARNING_EXPIRATION_DAYS ? "warning" : "valid",
  };
};

const formatLotQuantity = (quantity) => {
  const num = Number(quantity ?? 0);
  return num % 1 === 0 ? num.toString() : num.toFixed(2).replace(".", ",");
};

const LOT_STATUS_META = {
  available: { label: "Disponible", color: "success", icon: "tabler-check" },
  quarantine: { label: "Cuarentena", color: "warning", icon: "tabler-alert-triangle" },
  recalled: { label: "Retirado", color: "error", icon: "tabler-ban" },
  expired: { label: "Vencido", color: "error", icon: "tabler-calendar-off" },
};

const getLotStatusMeta = (status) => {
  return LOT_STATUS_META[status || "available"] || LOT_STATUS_META.available;
};

const getQuantityColor = (quantity) => {
  const num = Number(quantity ?? 0);
  if (num <= 0) return "error";
  if (num <= 5) return "warning";
  return "success";
};
</script>

<template>
  <VCard class="rounded-lg border shadow-sm overflow-hidden bg-surface">
    <!-- Tabla Escritorio -->
    <div class="d-none d-sm-block">
      <VDataTableServer
        :items-per-page="props.itemsPerPage"
        :page="props.page"
        :headers="headers"
        :items="props.lots"
        :items-length="props.totalLots"
        :loading="props.loading"
        class="text-no-wrap"
        density="compact"
        item-value="id"
        @update:options="(options) => emit('update:options', options)"
      >
        <template #no-data>
          <AppEmptyState
            :title="props.emptyTitle"
            :message="props.emptyMessage"
            :icon="props.emptyIcon"
          />
        </template>

        <template #item.product_id="{ item }">
          <a
            :href="'/inventory/traceability?q=' + item.product_id"
            target="_blank"
            class="text-decoration-none font-weight-black text-primary"
          >
            {{ item.product_id }}
          </a>
        </template>

        <template #item.product.name="{ item }">
          <div class="d-flex flex-column py-2 min-width-0">
            <span
              class="text-sm font-weight-black text-high-emphasis text-uppercase text-truncate"
              :class="{ 'text-warning': isPharmacy && item.product?.psychotropic }"
              style="max-inline-size: 300px;"
              :title="item.product?.name"
            >
              {{ item.product?.name?.toUpperCase() || "—" }}
              <span v-if="isPharmacy && item.product?.iva" class="text-xs text-disabled"> (G)</span>
              <span v-if="isPharmacy && item.product?.is_colombian_origin" class="text-xs text-disabled"> (COL)</span>
            </span>
            <div class="d-flex align-center gap-1 text-super-xs">
              <span class="text-disabled truncate" style="max-inline-size: 180px;">
                {{ item.product?.active_ingredient || item.product?.presentation || (isRestaurant && item.product?.unit_of_measure ? item.product.unit_of_measure : "Sin Especificación") }}
              </span>
              <span class="text-disabled mx-1">|</span>
              <span class="text-primary font-weight-black text-uppercase truncate" style="max-inline-size: 140px;">
                {{ item.product?.laboratory?.name || labels.noLabFallback }}
              </span>
            </div>
          </div>
        </template>

        <template #item.lot_number="{ item }">
          <span class="text-xs font-weight-bold text-high-emphasis">
            {{ item.lot_number || "—" }}
          </span>
        </template>

        <template #item.location="{ item }">
          <span v-if="item.location" class="text-xs text-primary font-weight-medium d-inline-flex align-center gap-1">
            <VIcon icon="tabler-map-pin" size="13" />
            {{ item.location }}
          </span>
          <span v-else class="text-xs text-disabled">Sin ubicación</span>
        </template>

        <template #item.expiration_date="{ item }">
          <VChip
            v-if="getExpirationInfo(item.expiration_date).status !== 'none'"
            :color="getExpirationInfo(item.expiration_date).color"
            size="x-small"
            label
            variant="tonal"
            class="font-weight-bold"
          >
            {{ getExpirationInfo(item.expiration_date).text }}
          </VChip>
          <span v-else class="text-xs text-disabled">N/A</span>
        </template>

        <template #item.status="{ item }">
          <div class="d-flex align-center gap-1">
            <VChip
              :color="getLotStatusMeta(item.status).color"
              size="x-small"
              label
              variant="tonal"
              class="font-weight-bold"
            >
              <VIcon :icon="getLotStatusMeta(item.status).icon" size="12" class="me-1" />
              {{ getLotStatusMeta(item.status).label }}
            </VChip>
            <VTooltip v-if="item.status_reason" location="top">
              <template #activator="{ props: tipProps }">
                <VIcon
                  v-bind="tipProps"
                  icon="tabler-info-circle"
                  size="15"
                  :color="getLotStatusMeta(item.status).color"
                />
              </template>
              <span>{{ item.status_reason }}</span>
            </VTooltip>
          </div>
        </template>

        <template #item.quantity="{ item }">
          <VChip
            :color="getQuantityColor(item.quantity)"
            label
            size="x-small"
            variant="tonal"
            class="font-weight-black"
          >
            {{ formatLotQuantity(item.quantity) }}
          </VChip>
        </template>

        <template #item.actions="{ item }">
          <div v-if="canEdit" class="d-flex justify-center gap-1">
            <IconBtn
              color="primary"
              size="small"
              @click.stop="emit('adjust-lot', item)"
            >
              <VIcon icon="tabler-package" size="18" />
              <VTooltip activator="parent" location="top">Ajustar Lotes</VTooltip>
            </IconBtn>
          </div>
        </template>
      </VDataTableServer>
    </div>

    <!-- Tarjetas Móvil -->
    <div class="d-block d-sm-none pa-2">
      <VProgressLinear v-if="props.loading" indeterminate color="primary" class="mb-2" />

      <div v-if="props.lots.length === 0 && !props.loading" class="text-center py-8 text-disabled">
        <AppEmptyState
          :title="props.emptyTitle"
          :message="props.emptyMessage"
          :icon="props.emptyIcon"
        />
      </div>

      <div v-else class="d-flex flex-column gap-2">
        <VCard
          v-for="item in props.lots"
          :key="item.id"
          class="border rounded-lg bg-surface pa-3 shadow-none"
        >
          <div class="d-flex align-center justify-space-between mb-2">
            <div class="d-flex align-center gap-1 min-width-0">
              <span class="text-xs font-weight-black text-primary">#{{ item.product_id }}</span>
              <span class="text-disabled">|</span>
              <span class="text-xs font-weight-black text-primary text-uppercase truncate" style="max-inline-size: 140px;">
                {{ item.product?.laboratory?.name || labels.noLabFallback }}
              </span>
            </div>
            <VChip
              :color="getQuantityColor(item.quantity)"
              label
              size="x-small"
              variant="tonal"
              class="font-weight-black"
            >
              {{ formatLotQuantity(item.quantity) }}
            </VChip>
          </div>

          <h4 class="text-xs font-weight-black text-high-emphasis text-uppercase mb-1 text-truncate">
            {{ item.product?.name || "—" }}
          </h4>

          <div class="d-flex align-center justify-space-between text-super-xs text-medium-emphasis mb-2">
            <span>Lote: <strong>{{ item.lot_number || "—" }}</strong></span>
            <VChip
              :color="getLotStatusMeta(item.status).color"
              size="x-small"
              label
              variant="tonal"
              class="font-weight-bold"
            >
              {{ getLotStatusMeta(item.status).label }}
            </VChip>
          </div>
          <div v-if="item.status_reason" class="text-super-xs text-warning mb-2">
            Motivo: {{ item.status_reason }}
          </div>
          <div class="text-super-xs text-medium-emphasis mb-2">
            Ubicación: {{ item.location || "Sin ubicación" }}
          </div>

          <div class="d-flex align-center justify-space-between text-super-xs text-medium-emphasis pt-2 border-t">
            <div v-if="showExpirations" class="d-flex align-center gap-1">
              <span>Exp:</span>
              <VChip
                v-if="getExpirationInfo(item.expiration_date).status !== 'none'"
                :color="getExpirationInfo(item.expiration_date).color"
                size="x-small"
                label
                variant="tonal"
                class="font-weight-bold"
              >
                {{ getExpirationInfo(item.expiration_date).text }}
              </VChip>
              <span v-else class="text-disabled">N/A</span>
            </div>
            <IconBtn
              v-if="canEdit"
              color="primary"
              size="small"
              @click.stop="emit('adjust-lot', item)"
            >
              <VIcon icon="tabler-package" size="18" />
              <VTooltip activator="parent">Ajustar Lotes</VTooltip>
            </IconBtn>
          </div>
        </VCard>
      </div>

      <div class="mt-4">
        <AppMobilePagination
          :page="props.page"
          :items-per-page="props.itemsPerPage"
          :total-items="props.totalLots"
          :loading="props.loading"
          @change="(options) => emit('update:options', { ...options, sortBy: [], groupBy: [] })"
        />
      </div>
    </div>
  </VCard>
</template>

<style scoped>
.text-super-xs {
  font-size: 0.65rem !important;
  line-height: 1;
}

.text-xs {
  font-size: 0.75rem !important;
}

.gap-1 { gap: 4px !important; }
.gap-2 { gap: 8px !important; }

:deep(.v-data-table th) {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
  font-size: 0.75rem !important;
  font-weight: 700 !important;
  text-transform: uppercase;
}

.truncate {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
