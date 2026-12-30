<script setup>
import { computed, ref } from "vue";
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
  hasActiveFilters: { type: Boolean, default: false },
  canAddLot: { type: Boolean, default: false },
  density: { type: String, default: "compact" },
});

const emit = defineEmits(["update:options", "adjust-lot", "change-status", "view-history", "clear-filters", "add-lot"]);

const brandingStore = useBrandingStore();
const { labels } = storeToRefs(brandingStore);
const {
  isPharmacy,
  isRestaurant,
  isMiniMarket,
  showExpirations,
  showLocations,
  formatPrimaryStock,
  formatSecondaryStock,
} = useProductFormatting();
const { canEdit } = useProductPermissions();

const showProductPhotos = computed(() => Boolean(brandingStore.settings?.show_product_photos));

const previewPhoto = ref({
  show: false,
  url: "",
  name: "",
});

const openPhotoPreview = (product) => {
  if (!product?.photo_url) return;
  previewPhoto.value = {
    show: true,
    url: product.photo_url,
    name: product.name || "Producto",
  };
};

const shouldShowLocation = computed(() => showLocations.value && !isMiniMarket.value);

const WARNING_EXPIRATION_DAYS = 90;

const headers = computed(() => {
  const baseHeaders = [
    {
      title: "ID",
      key: "product_id",
      sortable: false,
      width: "1%",
      cellProps: { class: "col-compact tabular-cell text-medium-emphasis" },
      headerProps: { class: "col-compact" },
    },
    {
      title: "Producto",
      key: "product.name",
      sortable: true,
      cellProps: { class: "col-product" },
      headerProps: { class: "col-product" },
    },
    {
      title: "Lote",
      key: "lot_number",
      sortable: true,
      width: "1%",
      cellProps: { class: "col-compact" },
      headerProps: { class: "col-compact" },
    },
  ];

  if (shouldShowLocation.value) {
    baseHeaders.push({
      title: "Ubicación",
      key: "location",
      sortable: true,
      width: "1%",
      cellProps: { class: "col-compact" },
      headerProps: { class: "col-compact" },
    });
  }

  if (showExpirations.value) {
    baseHeaders.push({
      title: "Exp. (FEFO)",
      key: "expiration_date",
      sortable: true,
      align: "end",
      width: "1%",
      cellProps: { class: "col-compact" },
      headerProps: { class: "col-compact" },
    });
  }

  baseHeaders.push({
    title: "Estado",
    key: "status",
    sortable: true,
    width: "1%",
    cellProps: { class: "col-compact" },
    headerProps: { class: "col-compact" },
  });
  baseHeaders.push({
    title: "Stock",
    key: "quantity",
    sortable: true,
    align: "end",
    width: "1%",
    cellProps: { class: "col-compact" },
    headerProps: { class: "col-compact" },
  });
  baseHeaders.push({
    title: "Acciones",
    key: "actions",
    sortable: false,
    align: "end",
    width: "1%",
    cellProps: { class: "col-compact col-actions-sticky" },
    headerProps: { class: "col-compact col-actions-sticky" },
  });

  return baseHeaders;
});

const getExpirationInfo = (expirationDate) => {
  const parsed = parseLocalDate(expirationDate);
  if (!parsed) {
    return { text: "Sin venc.", color: "default", status: "no_expiration" };
  }

  const today = new Date();
  today.setHours(0, 0, 0, 0);

  if (parsed < today) {
    return { text: formatDateSimple(expirationDate), color: "error", status: "expired" };
  }

  const diffDays = Math.ceil((parsed - today) / (1000 * 60 * 60 * 24));

  return {
    text: formatDateSimple(expirationDate),
    color: diffDays <= WARNING_EXPIRATION_DAYS ? "warning" : "default",
    status: diffDays <= WARNING_EXPIRATION_DAYS ? "warning" : "valid",
  };
};

const formatLotQuantity = (item) => {
  const quantity = item?.quantity ?? 0;
  const num = Number(quantity);

  if (isRestaurant.value && item?.product) {
    const presentation = Number(item.product.presentation) || 1;
    if (presentation > 1) {
      return formatPrimaryStock(item.product, num);
    }
    const unit = item.product.unit_of_measure || "und";
    const clean = Number.isInteger(num) ? num.toString() : parseFloat(num.toFixed(3)).toString().replace(".", ",");
    return `${clean} ${unit}`;
  }

  return num % 1 === 0 ? num.toString() : num.toFixed(2).replace(".", ",");
};

const getVariantLabel = (variant) => {
  if (!variant) return "";
  if (variant.label) return variant.label;
  const type = String(variant.attribute_type || "").trim();
  const value = String(variant.attribute_value || "").trim();
  if (type && value) return `${type}: ${value}`;
  if (value) return value;
  return variant.sku || variant.name || "";
};

const LOT_STATUS_META = {
  available: { label: "Disponible", color: "success", icon: "tabler-check" },
  quarantine: { label: "Cuarentena", color: "warning", icon: "tabler-alert-triangle" },
  recalled: { label: "Retirado", color: "error", icon: "tabler-ban" },
  expired: { label: "Vencido", color: "error", icon: "tabler-calendar-off" },
};

const PAST_DUE_META = { label: "Vencido", color: "error", icon: "tabler-calendar-off" };

// Lote marcado como disponible pero con fecha de vencimiento ya superada
const isPastDueAvailable = (item) => {
  if ((item?.status || "available") !== "available") return false;
  const parsed = parseLocalDate(item?.expiration_date);
  if (!parsed) return false;

  const today = new Date();
  today.setHours(0, 0, 0, 0);

  return parsed < today;
};

const getLotStatusMeta = (status, item = null) => {
  if (item && isPastDueAvailable(item)) return PAST_DUE_META;

  return LOT_STATUS_META[status || "available"] || LOT_STATUS_META.available;
};

const handleQuickStatus = (item, status) => {
  emit("change-status", { lot: item, status });
};

const getQuantityColor = (quantity) => {
  const num = Number(quantity ?? 0);
  if (num <= 0) return "error";
  if (num <= 5) return "warning";
  return "success";
};

const isPsychotropicProduct = (item) =>
  isPharmacy.value && (item?.product?.psychotropic == 1 || item?.product?.psychotropic === true);

const isColdChainProduct = (item) =>
  (isPharmacy.value || isRestaurant.value) && (item?.product?.requires_cold_chain == 1 || item?.product?.requires_cold_chain === true);
</script>

<template>
  <VCard class="rounded-lg border shadow-sm overflow-hidden bg-surface">
    <!-- Tabla Escritorio -->
    <div class="d-none d-sm-block lots-table-wrapper">
      <VDataTableServer
        :items-per-page="props.itemsPerPage"
        :page="props.page"
        :headers="headers"
        :items="props.lots"
        :items-length="props.totalLots"
        :loading="props.loading"
        class="text-no-wrap lots-table-desktop"
        :density="props.density === 'comfortable' ? 'comfortable' : 'compact'"
        item-value="id"
        @update:options="(options) => emit('update:options', options)"
      >
        <template #no-data>
          <AppEmptyState
            :title="props.emptyTitle"
            :message="props.emptyMessage"
            :icon="props.emptyIcon"
          >
            <template #actions>
              <VBtn
                v-if="props.hasActiveFilters"
                color="primary"
                variant="outlined"
                prepend-icon="tabler-filter-off"
                @click="emit('clear-filters')"
              >
                Limpiar filtros
              </VBtn>
              <VBtn
                v-else-if="props.canAddLot"
                color="primary"
                variant="flat"
                prepend-icon="tabler-plus"
                @click="emit('add-lot')"
              >
                Añadir lote
              </VBtn>
            </template>
          </AppEmptyState>
        </template>

        <template #item.product_id="{ item }">
          <a
            :href="'/inventory/traceability?q=' + item.product_id"
            target="_blank"
            class="text-decoration-none id-mono text-medium-emphasis id-link"
          >
            {{ item.product_id }}
          </a>
        </template>

        <template #item.product.name="{ item }">
          <div
            class="d-flex align-center gap-x-2"
            :class="props.density === 'compact' ? 'py-1' : 'py-2'"
          >
            <VAvatar
              v-if="showProductPhotos"
              :size="props.density === 'compact' ? 28 : 40"
              rounded="sm"
              class="flex-shrink-0 border bg-surface"
              :class="{ 'cursor-pointer': Boolean(item.product?.photo_url) }"
              @click.stop="openPhotoPreview(item.product)"
            >
              <VImg
                v-if="item.product?.photo_url"
                :src="item.product.photo_url"
                :alt="item.product?.name"
                contain
              >
                <template #error>
                  <div class="d-flex align-center justify-center fill-height">
                    <VIcon
                      icon="tabler-photo-off"
                      size="18"
                      class="text-medium-emphasis"
                    />
                  </div>
                </template>
              </VImg>
              <VIcon
                v-else
                icon="tabler-photo-off"
                size="18"
                class="text-medium-emphasis"
              />
            </VAvatar>
            <div class="d-flex flex-column min-width-0">
              <div class="d-flex align-center gap-1 min-width-0">
                <span
                  class="product-row-title text-high-emphasis text-truncate"
                  :class="{ 'text-warning': isPsychotropicProduct(item) }"
                  style="max-inline-size: 270px;"
                  :title="item.product?.name"
                >
                  {{ item.product?.name || "—" }}
                  <span v-if="isPharmacy && item.product?.iva" class="text-xs text-medium-emphasis font-weight-regular"> (G)</span>
                  <span v-if="isPharmacy && item.product?.is_colombian_origin" class="text-xs text-medium-emphasis font-weight-regular"> (COL)</span>
                </span>
                <VChip
                  v-if="isPsychotropicProduct(item)"
                  color="warning"
                  size="x-small"
                  label
                  variant="tonal"
                  class="font-weight-semibold flex-shrink-0"
                >
                  PSI
                </VChip>
                <VChip
                  v-if="isColdChainProduct(item)"
                  size="x-small"
                  label
                  variant="flat"
                  class="cold-pill font-weight-semibold flex-shrink-0"
                >
                  <VIcon icon="tabler-snowflake" size="11" class="me-1" />
                  Frío
                  <VTooltip activator="parent" location="top">Requiere cadena de frío</VTooltip>
                </VChip>
                <VChip
                  v-if="item.variant && getVariantLabel(item.variant)"
                  size="x-small"
                  label
                  variant="flat"
                  class="cold-pill font-weight-semibold flex-shrink-0"
                >
                  {{ getVariantLabel(item.variant) }}
                </VChip>
              </div>
              <div class="d-flex align-center gap-1 flex-wrap product-meta-line mt-0-5">
                <span class="text-xs text-medium-emphasis truncate" style="max-inline-size: 165px;">
                  {{ item.product?.active_ingredient || item.product?.presentation || (isRestaurant && item.product?.unit_of_measure ? item.product.unit_of_measure : "Sin especificación") }}
                </span>
                <span class="lab-badge truncate" style="max-inline-size: 145px;">
                  {{ item.product?.laboratory?.name || labels.noLabFallback }}
                </span>
              </div>
            </div>
          </div>
        </template>

        <template #item.lot_number="{ item }">
          <span class="id-mono text-medium-emphasis">
            {{ item.lot_number || "—" }}
          </span>
        </template>

        <template #item.location="{ item }">
          <span v-if="item.location" class="location-pill d-inline-flex align-center gap-1">
            <VIcon icon="tabler-map-pin" size="11" class="location-pill__icon" />
            {{ item.location }}
          </span>
          <span v-else class="text-xs text-medium-emphasis">Sin ubicación</span>
        </template>

        <template #item.expiration_date="{ item }">
          <span v-if="getExpirationInfo(item.expiration_date).status === 'none'" class="text-xs text-medium-emphasis tabular-cell">—</span>
          <span v-else-if="getExpirationInfo(item.expiration_date).status === 'no_expiration'" class="text-xs text-medium-emphasis tabular-cell">Sin venc.</span>
          <VChip
            v-else-if="getExpirationInfo(item.expiration_date).status === 'expired'"
            color="error"
            size="x-small"
            label
            variant="tonal"
            class="font-weight-semibold tabular-cell"
          >
            {{ getExpirationInfo(item.expiration_date).text }}
          </VChip>
          <VChip
            v-else-if="getExpirationInfo(item.expiration_date).status === 'warning'"
            color="warning"
            size="x-small"
            label
            variant="tonal"
            class="font-weight-semibold tabular-cell"
          >
            {{ getExpirationInfo(item.expiration_date).text }}
          </VChip>
          <span v-else class="text-xs text-medium-emphasis tabular-cell">
            {{ getExpirationInfo(item.expiration_date).text }}
          </span>
        </template>

        <template #item.status="{ item }">
          <div class="d-flex align-center gap-1">
            <VChip
              :color="getLotStatusMeta(item.status, item).color"
              size="x-small"
              label
              variant="tonal"
              class="font-weight-semibold"
            >
              <VIcon :icon="getLotStatusMeta(item.status, item).icon" size="12" class="me-1" />
              {{ getLotStatusMeta(item.status, item).label }}
              <VTooltip v-if="isPastDueAvailable(item)" activator="parent" location="top">
                Fecha de vencimiento superada (marcado como disponible)
              </VTooltip>
            </VChip>
            <VTooltip v-if="item.status_reason" location="top">
              <template #activator="{ props: tipProps }">
                <VIcon
                  v-bind="tipProps"
                  icon="tabler-info-circle"
                  size="14"
                  class="text-medium-emphasis"
                />
              </template>
              <span>{{ item.status_reason }}</span>
            </VTooltip>
          </div>
        </template>

        <template #item.quantity="{ item }">
          <div class="d-flex flex-column align-end tabular-cell">
            <VChip
              :color="getQuantityColor(item.quantity)"
              label
              size="x-small"
              variant="tonal"
              class="font-weight-semibold tabular-cell"
            >
              {{ formatLotQuantity(item) }}
            </VChip>
            <span
              v-if="isRestaurant && item.product && formatSecondaryStock(item.product, item.quantity)"
              class="text-super-xs text-medium-emphasis mt-1 tabular-cell"
            >
              {{ formatSecondaryStock(item.product, item.quantity) }}
            </span>
          </div>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end align-center gap-1">
            <IconBtn
              v-if="canEdit"
              size="small"
              class="text-medium-emphasis"
              @click.stop="emit('adjust-lot', item)"
            >
              <VIcon icon="tabler-adjustments-horizontal" size="18" />
              <VTooltip activator="parent" location="top">Ajustar lotes</VTooltip>
            </IconBtn>
            <IconBtn
              v-else
              size="small"
              class="text-medium-emphasis"
              @click.stop="emit('view-history', item)"
            >
              <VIcon icon="tabler-history" size="18" />
              <VTooltip activator="parent" location="top">Historial sanitario</VTooltip>
            </IconBtn>

            <VMenu location="bottom end">
              <template #activator="{ props: menuProps }">
                <IconBtn v-bind="menuProps" size="small" class="text-medium-emphasis" @click.stop>
                  <VIcon icon="tabler-dots-vertical" size="17" />
                </IconBtn>
              </template>
              <VList density="compact" min-width="200">
                <VListItem
                  prepend-icon="tabler-history"
                  title="Historial sanitario"
                  @click="emit('view-history', item)"
                />
                <template v-if="canEdit && isPastDueAvailable(item)">
                  <VDivider class="my-1" />
                  <VListItem
                    prepend-icon="tabler-calendar-off"
                    title="Marcar como vencido"
                    base-color="error"
                    @click="handleQuickStatus(item, 'expired')"
                  />
                  <VListItem
                    prepend-icon="tabler-alert-triangle"
                    title="Pasar a cuarentena"
                    base-color="warning"
                    @click="handleQuickStatus(item, 'quarantine')"
                  />
                </template>
              </VList>
            </VMenu>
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
        >
          <template #actions>
            <VBtn
              v-if="props.hasActiveFilters"
              color="primary"
              variant="outlined"
              prepend-icon="tabler-filter-off"
              @click="emit('clear-filters')"
            >
              Limpiar filtros
            </VBtn>
            <VBtn
              v-else-if="props.canAddLot"
              color="primary"
              variant="flat"
              prepend-icon="tabler-plus"
              @click="emit('add-lot')"
            >
              Añadir lote
            </VBtn>
          </template>
        </AppEmptyState>
      </div>

      <div v-else class="d-flex flex-column gap-2">
        <VCard
          v-for="item in props.lots"
          :key="item.id"
          class="border rounded-lg bg-surface pa-3 shadow-none"
        >
          <div class="d-flex align-center justify-space-between mb-2">
            <div class="d-flex align-center gap-1 min-width-0">
              <a
                :href="'/inventory/traceability?q=' + item.product_id"
                target="_blank"
                class="text-xs font-weight-black text-primary text-decoration-none"
                @click.stop
              >
                #{{ item.product_id }}
              </a>
              <span class="text-disabled">|</span>
              <span class="text-xs font-weight-black text-primary text-uppercase truncate" style="max-inline-size: 140px;">
                {{ item.product?.laboratory?.name || labels.noLabFallback }}
              </span>
            </div>
            <div class="d-flex flex-column align-end">
              <VChip
                :color="getQuantityColor(item.quantity)"
                label
                size="x-small"
                variant="tonal"
                class="font-weight-black"
              >
                {{ formatLotQuantity(item) }}
              </VChip>
              <span
                v-if="isRestaurant && item.product && formatSecondaryStock(item.product, item.quantity)"
                class="text-super-xs text-disabled mt-1"
              >
                {{ formatSecondaryStock(item.product, item.quantity) }}
              </span>
            </div>
          </div>

          <div class="d-flex align-center gap-1 flex-wrap mb-1">
            <h4
              class="text-xs font-weight-black text-high-emphasis text-uppercase text-truncate"
              :class="{ 'text-warning': isPsychotropicProduct(item) }"
            >
              {{ item.product?.name?.toUpperCase() || "—" }}
              <span v-if="isPharmacy && item.product?.iva" class="text-super-xs text-disabled"> (G)</span>
              <span v-if="isPharmacy && item.product?.is_colombian_origin" class="text-super-xs text-disabled"> (COL)</span>
            </h4>
            <VChip
              v-if="isPsychotropicProduct(item)"
              color="warning"
              size="x-small"
              label
              variant="tonal"
              class="font-weight-bold"
            >
              PSI
            </VChip>
            <VChip
              v-if="isColdChainProduct(item)"
              color="info"
              size="x-small"
              label
              variant="tonal"
              class="font-weight-bold"
            >
              <VIcon icon="tabler-snowflake" size="11" class="me-1" />
              Frío
            </VChip>
            <VChip
              v-if="item.variant && getVariantLabel(item.variant)"
              color="info"
              size="x-small"
              label
              variant="tonal"
              class="font-weight-bold"
            >
              {{ getVariantLabel(item.variant) }}
            </VChip>
          </div>

          <div class="d-flex align-center justify-space-between text-super-xs text-medium-emphasis mb-2">
            <span>Lote: <strong>{{ item.lot_number || "—" }}</strong></span>
            <VChip
              :color="getLotStatusMeta(item.status, item).color"
              size="x-small"
              label
              :variant="isPastDueAvailable(item) ? 'flat' : 'tonal'"
              class="font-weight-bold"
            >
              {{ getLotStatusMeta(item.status, item).label }}
            </VChip>
          </div>
          <div v-if="item.status_reason" class="text-super-xs text-warning mb-2">
            Motivo: {{ item.status_reason }}
          </div>
          <div v-if="shouldShowLocation" class="text-super-xs text-medium-emphasis mb-2">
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
            <div class="d-flex align-center gap-1">
              <IconBtn
                color="info"
                size="small"
                @click.stop="emit('view-history', item)"
              >
                <VIcon icon="tabler-history" size="18" />
                <VTooltip activator="parent">Historial sanitario</VTooltip>
              </IconBtn>
              <template v-if="canEdit">
                <VMenu v-if="isPastDueAvailable(item)" location="top end">
                  <template #activator="{ props: menuProps }">
                    <IconBtn v-bind="menuProps" color="error" size="small" @click.stop>
                      <VIcon icon="tabler-alert-octagon" size="18" />
                    </IconBtn>
                  </template>
                  <VList density="compact">
                    <VListItem
                      prepend-icon="tabler-calendar-off"
                      title="Marcar como Vencido"
                      @click="handleQuickStatus(item, 'expired')"
                    />
                    <VListItem
                      prepend-icon="tabler-alert-triangle"
                      title="Pasar a Cuarentena"
                      @click="handleQuickStatus(item, 'quarantine')"
                    />
                  </VList>
                </VMenu>
                <IconBtn
                  color="primary"
                  size="small"
                  @click.stop="emit('adjust-lot', item)"
                >
                  <VIcon icon="tabler-package" size="18" />
                  <VTooltip activator="parent">Ajustar Lotes</VTooltip>
                </IconBtn>
              </template>
            </div>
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

    <VDialog
      v-model="previewPhoto.show"
      max-width="500"
    >
      <VCard>
        <VCardTitle class="d-flex align-center justify-space-between text-subtitle-1">
          <span class="text-truncate">{{ previewPhoto.name }}</span>
          <VBtn
            icon="tabler-x"
            variant="text"
            size="small"
            @click="previewPhoto.show = false"
          />
        </VCardTitle>
        <VCardText class="bg-white pa-4 d-flex justify-center">
          <VImg
            :src="previewPhoto.url"
            :alt="previewPhoto.name"
            max-height="380"
            contain
          />
        </VCardText>
      </VCard>
    </VDialog>
  </VCard>
</template>

<style scoped>
.mt-0-5 {
  margin-top: 2px !important;
}

.text-super-xs {
  font-size: 0.65rem !important;
  line-height: 1.2;
}

.text-xs {
  font-size: 0.75rem !important;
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

.location-pill {
  font-size: 0.7rem;
  font-weight: 600;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  color: rgb(30, 58, 138);
  background-color: rgba(30, 58, 138, 0.08);
  border: 1px solid rgba(30, 58, 138, 0.14);
  padding: 1px 6px;
  border-radius: 4px;
  line-height: 1.4;
  white-space: nowrap;
}

.location-pill__icon {
  color: inherit;
  opacity: 0.85;
}

.cold-pill {
  background-color: rgba(var(--v-theme-on-surface), 0.06);
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

:global(.v-theme--dark) .lab-badge {
  background-color: rgba(var(--v-theme-primary), 0.16);
}

:global(.v-theme--dark) .location-pill {
  color: rgb(191, 219, 254);
  background-color: rgba(147, 197, 253, 0.14);
  border-color: rgba(147, 197, 253, 0.22);
}

.gap-1 { gap: 4px !important; }
.gap-2 { gap: 8px !important; }

:deep(.v-data-table th) {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
  font-size: 0.75rem !important;
  font-weight: 700 !important;
  text-transform: uppercase;
}

.lots-table-wrapper {
  width: 100%;
  overflow-x: auto;
}

:deep(.lots-table-desktop .v-table__wrapper) {
  overflow-x: auto;
}

:deep(.lots-table-desktop table) {
  width: 100% !important;
  table-layout: auto;
}

:deep(.lots-table-desktop th),
:deep(.lots-table-desktop td) {
  padding-inline: 10px !important;
}

:deep(.lots-table-desktop th.col-compact),
:deep(.lots-table-desktop td.col-compact) {
  width: 1%;
  white-space: nowrap !important;
}

:deep(.lots-table-desktop th.col-product),
:deep(.lots-table-desktop td.col-product) {
  min-width: 220px;
  max-width: 0;
  width: 100%;
  overflow: hidden;
}

:deep(.lots-table-desktop th.col-actions-sticky),
:deep(.lots-table-desktop td.col-actions-sticky) {
  position: sticky;
  right: 0;
  z-index: 2;
  background-color: rgb(var(--v-theme-surface)) !important;
  padding-inline: 8px 12px !important;
}

:deep(.lots-table-desktop th.col-actions-sticky) {
  z-index: 3;
}

/* Respetar densidad seleccionada sobre los estilos globales de tablas */
:deep(.lots-table-desktop.v-table--density-compact) {
  --v-table-row-height: 36px;

  th,
  .v-data-table__th,
  .v-data-table-header th {
    height: 34px !important;
  }

  td,
  .v-data-table__td {
    padding-block: 2px !important;
    padding-inline: 8px !important;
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

:deep(.lots-table-desktop.v-table--density-comfortable) {
  --v-table-row-height: 56px;

  th,
  .v-data-table__th,
  .v-data-table-header th {
    height: 48px !important;
  }

  td,
  .v-data-table__td {
    padding-block: 14px !important;
    padding-inline: 14px !important;
  }
}

.truncate {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
