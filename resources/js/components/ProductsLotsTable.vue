<script setup>
import { computed, ref } from "vue";
import { storeToRefs } from "pinia";
import AppMobilePagination from "@/components/AppMobilePagination.vue";
import AppEmptyState from "@/components/AppEmptyState.vue";
import { extractDateOnly, formatDateSimple, parseLocalDate } from "@/utils/formatters";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductFormatting } from "@/composables/useProductFormatting";
import { useProductPermissions } from "@/composables/useProductPermissions";

const props = defineProps({
  products: { type: Array, required: true },
  totalProducts: { type: Number, required: true },
  loading: { type: Boolean, default: false },
  itemsPerPage: { type: Number, required: true },
  page: { type: Number, required: true },
  emptyTitle: { type: String, default: "Sin resultados" },
  emptyMessage: { type: String, default: "No se encontraron productos que coincidan con los filtros." },
  emptyIcon: { type: String, default: "tabler-package-off" },
  hasActiveFilters: { type: Boolean, default: false },
  canAddLot: { type: Boolean, default: false },
  density: { type: String, default: "compact" },
});

const emit = defineEmits(["update:options", "adjust-lots", "clear-filters", "add-lot"]);
const brandingStore = useBrandingStore();
const { labels } = storeToRefs(brandingStore);
const {
  isPharmacy,
  isRestaurant,
  isMiniMarket,
  showLots,
  formatPrimaryStock,
  formatSecondaryStock,
  getStockColor,
} = useProductFormatting();
const { canEdit } = useProductPermissions();

const showProductPhotos = computed(() => Boolean(brandingStore.settings?.show_product_photos));

const previewPhoto = ref({
  show: false,
  url: "",
  name: "",
});

const openPhotoPreview = (item) => {
  if (!item?.photo_url) return;
  previewPhoto.value = {
    show: true,
    url: item.photo_url,
    name: item.name || "Producto",
  };
};

const headers = computed(() => {
  const baseHeaders = [
    {
      title: "ID",
      key: "id",
      sortable: true,
      width: "1%",
      cellProps: { class: "col-compact tabular-cell text-medium-emphasis" },
      headerProps: { class: "col-compact" },
    },
    {
      title: "Producto",
      key: "name",
      sortable: true,
      cellProps: { class: "col-product" },
      headerProps: { class: "col-product" },
    },
    {
      title: "Exp.",
      key: "next_expiration",
      sortable: true,
      align: "end",
      width: "1%",
      cellProps: { class: "col-compact" },
      headerProps: { class: "col-compact" },
    },
    {
      title: "Stock",
      key: "stock_calculado",
      sortable: true,
      align: "end",
      width: "1%",
      cellProps: { class: "col-compact" },
      headerProps: { class: "col-compact" },
    },
  ];

  if (canEdit.value) {
    baseHeaders.push({
      title: "Acciones",
      key: "actions",
      sortable: false,
      align: "end",
      width: "1%",
      cellProps: { class: "col-compact col-actions-sticky" },
      headerProps: { class: "col-compact col-actions-sticky" },
    });
  }

  return baseHeaders;
});

const WARNING_EXPIRATION_DAYS = 90;

const LOT_STATUS_META = {
  available: { label: "Disponible", color: "success", icon: "tabler-check" },
  quarantine: { label: "Cuarentena", color: "warning", icon: "tabler-alert-triangle" },
  recalled: { label: "Retirado", color: "error", icon: "tabler-ban" },
  expired: { label: "Vencido", color: "error", icon: "tabler-calendar-off" },
};

const getLotStatusMeta = (status) => {
  return LOT_STATUS_META[status || "available"] || LOT_STATUS_META.available;
};

const isPsychotropicProduct = (item) =>
  isPharmacy.value && (item?.psychotropic == 1 || item?.psychotropic === true);

const isColdChainProduct = (item) =>
  (isPharmacy.value || isRestaurant.value) && (item?.requires_cold_chain == 1 || item?.requires_cold_chain === true);

const getBlockedLotsCount = (product) => {
  if (!Array.isArray(product?.lots)) return 0;
  return product.lots.filter(
    (lot) => Number(lot?.quantity || 0) > 0 && lot?.status && lot.status !== "available"
  ).length;
};

const getExpirationInfo = (product) => {
  const today = new Date();
  today.setHours(0, 0, 0, 0);

  const lotsWithDate = Array.isArray(product.lots)
    ? product.lots.filter((lot) => Boolean(parseLocalDate(lot?.expiration_date)))
    : [];

  if (lotsWithDate.length === 0) {
    const fallbackDate = parseLocalDate(product.ultima_fecha_vencimiento);
    if (!fallbackDate) {
      const hasStockOrLots = (Array.isArray(product.lots) && product.lots.length > 0) || Number(product.stock_calculado || 0) > 0;
      if (hasStockOrLots) {
        return { text: "Sin venc.", color: "secondary", status: "no_expiration" };
      }
      return { text: "N/A", color: "secondary", status: "none" };
    }
    if (fallbackDate < today) {
      return { text: "EXPIRADO", color: "error", status: "expired" };
    }
    const diffDays = Math.ceil((fallbackDate - today) / (1000 * 60 * 60 * 24));
    return {
      text: formatDateSimple(product.ultima_fecha_vencimiento),
      color: diffDays <= WARNING_EXPIRATION_DAYS ? "warning" : "success",
      status: diffDays <= WARNING_EXPIRATION_DAYS ? "warning" : "valid",
    };
  }

  // Priorizar lotes disponibles con existencia positiva para calcular el próximo vencimiento real
  const availablePositiveLots = lotsWithDate.filter(
    (lot) => Number(lot.quantity || 0) > 0 && (!lot.status || lot.status === "available")
  );
  const positiveLots = availablePositiveLots.length > 0
    ? availablePositiveLots
    : lotsWithDate.filter((lot) => Number(lot.quantity || 0) > 0);
  const targetLots = positiveLots.length > 0 ? positiveLots : lotsWithDate;

  const validLots = targetLots.filter((lot) => {
    const expirationDate = parseLocalDate(lot.expiration_date);
    return expirationDate && expirationDate >= today;
  });

  if (validLots.length === 0) {
    return { text: "EXPIRADO", color: "error", status: "expired" };
  }

  validLots.sort((a, b) => parseLocalDate(a.expiration_date) - parseLocalDate(b.expiration_date));
  const closestLot = validLots[0];
  const closestDate = parseLocalDate(closestLot.expiration_date);
  const diffDays = Math.ceil((closestDate - today) / (1000 * 60 * 60 * 24));

  return {
    text: formatDateSimple(closestLot.expiration_date),
    color: diffDays <= WARNING_EXPIRATION_DAYS ? "warning" : "success",
    status: diffDays <= WARNING_EXPIRATION_DAYS ? "warning" : "valid",
  };
};

const formatStock = (item) => {
  const stock = Number(item.stock_calculado ?? 0);
  if (isRestaurant.value) {
    return formatPrimaryStock(item);
  }
  return stock % 1 === 0 ? stock.toString() : stock.toFixed(2).replace(".", ",");
};

const formatLotDetailQuantity = (product, quantity) => {
  const num = Number(quantity ?? 0);
  if (isRestaurant.value && product) {
    const presentation = Number(product.presentation) || 1;
    if (presentation > 1) {
      return formatPrimaryStock(product, num);
    }
    const unit = product.unit_of_measure || "und";
    const clean = Number.isInteger(num) ? num.toString() : parseFloat(num.toFixed(3)).toString().replace(".", ",");
    return `${clean} ${unit}`;
  }
  return num % 1 === 0 ? num.toString() : num.toFixed(2).replace(".", ",");
};

const getMergedLots = (lots) => {
  if (!Array.isArray(lots) || lots.length === 0) return [];

  const map = new Map();
  for (const lot of lots) {
    if (!lot) continue;
    const lotNum = String(lot.lot_number || '').trim();
    const expDate = extractDateOnly(lot.expiration_date);
    const loc = String(lot.location || '').trim();
    const status = String(lot.status || 'available').trim();
    const key = `${lotNum}|${expDate}|${loc}|${status}`;

    if (map.has(key)) {
      const existing = map.get(key);
      existing.quantity = (Number(existing.quantity) || 0) + (Number(lot.quantity) || 0);
    } else {
      map.set(key, {
        id: lot.id,
        lot_number: lot.lot_number,
        expiration_date: lot.expiration_date,
        location: lot.location,
        status,
        status_reason: lot.status_reason || null,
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
  <VCard class="rounded-lg border shadow-sm overflow-hidden bg-surface">
    <!-- Desktop Table -->
    <div class="d-none d-sm-block lots-table-wrapper">
      <VDataTableServer
        :items-per-page="props.itemsPerPage"
        :page="props.page"
        :headers="headers"
        :items="props.products"
        :items-length="props.totalProducts"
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

        <!-- ID monospace neutro -->
        <template #item.id="{ item }">
          <a
            :href="'/inventory/traceability?q=' + item.id"
            target="_blank"
            class="text-decoration-none id-mono text-medium-emphasis id-link"
          >
            {{ item.id }}
          </a>
        </template>

        <!-- Producto con paridad visual respecto a ProductTable -->
        <template #item.name="{ item }">
          <div
            class="d-flex align-center gap-x-2"
            :class="props.density === 'compact' ? 'py-1' : 'py-2'"
          >
            <VAvatar
              v-if="showProductPhotos"
              :size="props.density === 'compact' ? 28 : 40"
              rounded="sm"
              class="flex-shrink-0 border bg-surface"
              :class="{ 'cursor-pointer': Boolean(item.photo_url) }"
              @click.stop="openPhotoPreview(item)"
            >
              <VImg
                v-if="item.photo_url"
                :src="item.photo_url"
                :alt="item.name"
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
              <div class="d-flex align-center gap-1 flex-wrap">
                <span
                  class="product-row-title text-high-emphasis text-truncate"
                  :class="{ 'text-warning': isPsychotropicProduct(item) }"
                  style="max-inline-size: 360px;"
                  :title="item.name"
                >
                  {{ item.name || "—" }}
                  <span v-if="isPharmacy && (item.iva == 1 || item.iva === true)" class="text-xs text-medium-emphasis font-weight-regular"> (G)</span>
                  <span v-if="isPharmacy && (item.is_colombian_origin == 1 || item.is_colombian_origin === true)" class="text-xs text-medium-emphasis font-weight-regular"> (COL)</span>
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
              </div>
              <div class="d-flex align-center gap-1 flex-wrap product-meta-line mt-0-5">
                <span class="text-xs text-medium-emphasis truncate" style="max-inline-size: 220px;">
                  {{ item.active_ingredient || item.presentation || (isRestaurant && item.unit_of_measure ? item.unit_of_measure : 'Sin especificación') }}
                </span>
                <span class="lab-badge truncate" style="max-inline-size: 180px;">
                  {{ item.laboratory?.name || labels.noLabFallback }}
                </span>
              </div>
            </div>
          </div>
        </template>

        <!-- EXP. con disciplina semántica (fechas normales en texto neutro tabular) -->
        <template #item.next_expiration="{ item }">
          <span v-if="getExpirationInfo(item).status === 'none'" class="text-xs text-medium-emphasis tabular-cell">—</span>
          <span v-else-if="getExpirationInfo(item).status === 'no_expiration'" class="text-xs text-medium-emphasis tabular-cell">Sin venc.</span>
          <VChip
            v-else-if="getExpirationInfo(item).status === 'expired'"
            color="error"
            size="x-small"
            label
            variant="tonal"
            class="font-weight-semibold tabular-cell"
          >
            Vencido
          </VChip>
          <VChip
            v-else-if="getExpirationInfo(item).status === 'warning'"
            color="warning"
            size="x-small"
            label
            variant="tonal"
            class="font-weight-semibold tabular-cell"
          >
            {{ getExpirationInfo(item).text }}
          </VChip>
          <span v-else class="text-xs text-medium-emphasis tabular-cell">
            {{ getExpirationInfo(item).text }}
          </span>
        </template>

        <!-- STOCK con chip tonal suave y desglose flotante -->
        <template #item.stock_calculado="{ item }">
          <div class="text-end tabular-cell">
            <VMenu
              v-if="item.lots && item.lots.length > 0 && showLots"
              open-on-hover
              location="bottom end"
              offset="8px"
            >
              <template #activator="{ props: menuProps }">
                <VChip
                  v-bind="menuProps"
                  :color="getStockColor(item)"
                  label
                  size="x-small"
                  variant="tonal"
                  class="font-weight-semibold cursor-pointer hover-chip tabular-cell"
                >
                  {{ formatStock(item) }}
                  <VIcon
                    v-if="getBlockedLotsCount(item) > 0"
                    icon="tabler-alert-triangle"
                    size="12"
                    color="warning"
                    class="ms-1"
                  />
                  <VIcon v-else icon="tabler-info-circle" size="12" class="ms-1 opacity-75" />
                </VChip>
              </template>
              <VCard min-width="290" class="rounded-lg border bg-surface pa-3">
                <div class="text-caption font-weight-semibold text-high-emphasis mb-2 d-flex align-center gap-1">
                  <VIcon icon="tabler-clipboard-list" size="14" class="text-medium-emphasis" />
                  Desglose de lotes
                </div>
                <VDivider class="mb-2" />
                <div style="max-height: 190px; overflow-y: auto;">
                  <div
                    v-for="lot in getMergedLots(item.lots)"
                    :key="`${lot.lot_number}_${lot.expiration_date}_${lot.location || ''}_${lot.status || 'available'}`"
                    class="d-flex align-center justify-space-between py-1-5 gap-3 border-bottom-light"
                  >
                    <div class="d-flex flex-column text-left min-width-0">
                      <div class="d-flex align-center gap-1">
                        <span class="text-xs font-weight-semibold text-high-emphasis id-mono">{{ lot.lot_number || '—' }}</span>
                        <VChip
                          v-if="lot.status && lot.status !== 'available'"
                          :color="getLotStatusMeta(lot.status).color"
                          size="x-small"
                          label
                          variant="tonal"
                          class="font-weight-semibold"
                        >
                          {{ getLotStatusMeta(lot.status).label }}
                        </VChip>
                      </div>
                      <span class="text-super-xs text-medium-emphasis tabular-cell mt-0-5">
                        Exp: {{ lot.expiration_date ? formatDateSimple(lot.expiration_date) : "Sin venc." }}
                      </span>
                      <span v-if="lot.location" class="location-pill d-inline-flex align-center gap-1 mt-1 align-self-start">
                        <VIcon icon="tabler-map-pin" size="10" class="location-pill__icon" />
                        {{ lot.location }}
                      </span>
                      <span v-if="lot.status_reason" class="text-super-xs text-warning mt-1">
                        Motivo: {{ lot.status_reason }}
                      </span>
                    </div>
                    <VChip
                      size="x-small"
                      label
                      :color="lot.status && lot.status !== 'available' ? getLotStatusMeta(lot.status).color : undefined"
                      :variant="lot.status && lot.status !== 'available' ? 'tonal' : 'flat'"
                      class="font-weight-semibold tabular-cell flex-shrink-0"
                      :class="{ 'neutral-qty-chip': !lot.status || lot.status === 'available' }"
                    >
                      {{ formatLotDetailQuantity(item, lot.quantity) }}
                    </VChip>
                  </div>
                </div>
              </VCard>
            </VMenu>
            <VChip
              v-else
              :color="getStockColor(item)"
              label
              size="x-small"
              variant="tonal"
              class="font-weight-semibold tabular-cell"
            >
              {{ formatStock(item) }}
            </VChip>
            <div v-if="formatSecondaryStock(item)" class="text-super-xs text-medium-emphasis mt-1 tabular-cell">
              {{ formatSecondaryStock(item) }}
            </div>
          </div>
        </template>

        <!-- Acciones con ícono neutro + menú contextual -->
        <template #item.actions="{ item }">
          <div v-if="canEdit" class="d-flex justify-end align-center gap-1">
            <IconBtn
              size="small"
              class="text-medium-emphasis"
              @click.stop="emit('adjust-lots', item)"
            >
              <VIcon icon="tabler-adjustments-horizontal" size="18" />
              <VTooltip activator="parent" location="top">
                {{ Number(item.stock_calculado || 0) === 0 ? "Crear lote" : "Ajustar lotes" }}
              </VTooltip>
            </IconBtn>
            <VMenu location="bottom end">
              <template #activator="{ props: menuProps }">
                <IconBtn v-bind="menuProps" size="small" class="text-medium-emphasis" @click.stop>
                  <VIcon icon="tabler-dots-vertical" size="17" />
                </IconBtn>
              </template>
              <VList density="compact" min-width="170">
                <VListItem
                  prepend-icon="tabler-route"
                  title="Ver trazabilidad"
                  :href="'/inventory/traceability?q=' + item.id"
                  target="_blank"
                />
              </VList>
            </VMenu>
          </div>
        </template>
      </VDataTableServer>
    </div>

    <!-- Mobile Cards -->
    <div class="d-block d-sm-none pa-2">
      <VProgressLinear v-if="props.loading" indeterminate color="primary" class="mb-2" />
      
      <div v-if="props.products.length === 0 && !props.loading" class="text-center py-8 text-disabled">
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
          v-for="item in props.products"
          :key="item.id"
          class="product-mobile-card border rounded-lg bg-surface pa-3 shadow-none position-relative"
        >
          <div class="d-flex align-center justify-space-between mb-2">
            <div class="d-flex align-center gap-1 min-width-0">
              <a
                :href="'/inventory/traceability?q=' + item.id"
                target="_blank"
                class="id-mono text-medium-emphasis text-decoration-none"
                @click.stop
              >
                {{ item.id }}
              </a>
              <span class="lab-badge truncate" style="max-inline-size: 160px;">
                {{ item.laboratory?.name || labels.noLabFallback }}
              </span>
            </div>
            <div class="d-flex flex-column align-end">
              <VMenu
                v-if="item.lots && item.lots.length > 0 && showLots"
                open-on-click
                location="bottom end"
                offset="8px"
              >
                <template #activator="{ props: menuProps }">
                  <VChip
                    v-bind="menuProps"
                    :color="getStockColor(item)"
                    label
                    size="x-small"
                    variant="tonal"
                    class="font-weight-black cursor-pointer"
                  >
                    {{ formatStock(item) }}
                    <VIcon
                      v-if="getBlockedLotsCount(item) > 0"
                      icon="tabler-alert-triangle"
                      size="12"
                      color="warning"
                      class="ms-1"
                    />
                    <VIcon v-else icon="tabler-info-circle" size="12" class="ms-1" />
                  </VChip>
                </template>
                <VCard min-width="260" max-width="310" class="rounded-xl border shadow-lg pa-3">
                  <div class="text-xs font-weight-black text-primary uppercase letter-spacing-1 mb-2 d-flex align-center gap-1">
                    <VIcon icon="tabler-clipboard-list" size="14" />
                    Desglose de Lotes
                  </div>
                  <VDivider class="mb-2" />
                  <div style="max-height: 200px; overflow-y: auto;">
                    <div
                      v-for="lot in getMergedLots(item.lots)"
                      :key="`${lot.lot_number}_${lot.expiration_date}_${lot.location || ''}_${lot.status || 'available'}`"
                      class="d-flex align-center justify-space-between py-1 border-bottom-light"
                    >
                      <div class="d-flex flex-column text-left pe-2">
                        <div class="d-flex align-center gap-1 flex-wrap">
                          <span class="text-xs font-weight-bold text-high-emphasis">Lote: {{ lot.lot_number || "—" }}</span>
                          <VChip
                            v-if="lot.status && lot.status !== 'available'"
                            :color="getLotStatusMeta(lot.status).color"
                            size="x-small"
                            label
                            variant="tonal"
                            class="font-weight-bold"
                          >
                            {{ getLotStatusMeta(lot.status).label }}
                          </VChip>
                        </div>
                        <span class="text-super-xs text-disabled">Exp: {{ lot.expiration_date ? formatDateSimple(lot.expiration_date) : "Sin venc." }}</span>
                        <span v-if="lot.location" class="text-super-xs text-primary font-weight-medium d-flex align-center gap-1 mt-1">
                          <VIcon icon="tabler-map-pin" size="11" />
                          {{ lot.location }}
                        </span>
                        <span v-if="lot.status_reason" class="text-super-xs text-warning mt-1">
                          Motivo: {{ lot.status_reason }}
                        </span>
                      </div>
                      <VChip
                        size="x-small"
                        label
                        :color="lot.status && lot.status !== 'available' ? getLotStatusMeta(lot.status).color : 'secondary'"
                        variant="flat"
                        class="font-weight-black flex-shrink-0"
                      >
                        {{ formatLotDetailQuantity(item, lot.quantity) }}
                      </VChip>
                    </div>
                  </div>
                </VCard>
              </VMenu>
              <VChip
                v-else
                :color="getStockColor(item)"
                label
                size="x-small"
                variant="tonal"
                class="font-weight-black"
              >
                {{ formatStock(item) }}
              </VChip>
              <span v-if="formatSecondaryStock(item)" class="text-super-xs text-disabled mt-1">
                {{ formatSecondaryStock(item) }}
              </span>
            </div>
          </div>

          <div class="d-flex align-center gap-1 flex-wrap mb-1">
            <h4
              class="text-xs font-weight-black text-high-emphasis uppercase leading-tight text-truncate"
              :class="{ 'text-warning': isPsychotropicProduct(item) }"
            >
              {{ item.name?.toUpperCase() || "—" }}
              <span v-if="isPharmacy && (item.iva == 1 || item.iva === true)" class="text-super-xs text-disabled"> (G)</span>
              <span v-if="isPharmacy && (item.is_colombian_origin == 1 || item.is_colombian_origin === true)" class="text-super-xs text-disabled"> (COL)</span>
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
          </div>
          <div
            v-if="item.active_ingredient || item.presentation || (isRestaurant && item.unit_of_measure)"
            class="text-super-xs text-disabled text-truncate mb-1"
          >
            {{ item.active_ingredient || item.presentation || item.unit_of_measure }}
          </div>

          <div class="d-flex align-center justify-space-between text-super-xs text-medium-emphasis mt-2 pt-2 border-t">
            <div class="d-flex align-center gap-1">
              <span>Exp:</span>
              <VChip
                v-if="getExpirationInfo(item).status !== 'none'"
                :color="getExpirationInfo(item).color"
                size="x-small"
                label
                variant="tonal"
                class="font-weight-bold"
              >
                {{ getExpirationInfo(item).text }}
              </VChip>
              <span v-else class="text-disabled">N/A</span>
            </div>
            <IconBtn
              v-if="canEdit"
              color="primary"
              size="small"
              @click.stop="emit('adjust-lots', item)"
            >
              <VIcon icon="tabler-package" size="18" />
              <VTooltip activator="parent">
                {{ Number(item.stock_calculado || 0) === 0 ? "Crear Lote" : "Ajustar Lotes" }}
              </VTooltip>
            </IconBtn>
          </div>
        </VCard>
      </div>

      <!-- Paginación Móvil -->
      <div class="mt-4">
        <AppMobilePagination
          :page="props.page"
          :items-per-page="props.itemsPerPage"
          :total-items="props.totalProducts"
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
.hover-chip:hover {
  filter: brightness(0.95);
  box-shadow: 0 2px 4px rgba(0,0,0,0.08);
}

.border-bottom-light {
  border-bottom: 1px solid rgba(var(--v-border-color), 0.08);
}
.border-bottom-light:last-child {
  border-bottom: none;
}

.mt-0-5 {
  margin-top: 2px !important;
}

.py-1-5 {
  padding-block: 6px !important;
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
  padding: 0 5px;
  border-radius: 4px;
  line-height: 1.4;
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

.neutral-qty-chip {
  background-color: rgba(var(--v-theme-on-surface), 0.08);
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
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
.gap-3 { gap: 12px !important; }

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
