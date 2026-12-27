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
      cellClass: "font-weight-black text-primary",
    },
    { 
      title: "PRODUCTO", 
      key: "name", 
      sortable: true,
      width: "45%",
    },
    { 
      title: "EXP.", 
      key: "next_expiration", 
      sortable: true,
    },
    { 
      title: "STOCK", 
      key: "stock_calculado", 
      sortable: true, 
      align: "end" 
    },
  ];

  if (canEdit.value) {
    baseHeaders.push({ 
      title: "Acciones", 
      key: "actions", 
      sortable: false, 
      align: "center" 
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
    <div class="d-none d-sm-block">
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

        <!-- ID sin símbolo # -->
        <template #item.id="{ item }">
          <a
            :href="'/inventory/traceability?q=' + item.id"
            target="_blank"
            class="text-decoration-none font-weight-black text-primary"
          >
            {{ item.id }}
          </a>
        </template>

        <!-- Producto con imagen, activo y laboratorio idéntico a ProductTable -->
        <template #item.name="{ item }">
          <div
            class="d-flex align-center gap-x-2"
            :class="props.density === 'compact' ? 'py-0' : 'py-2'"
          >
            <VAvatar
              v-if="showProductPhotos"
              :size="props.density === 'compact' ? 28 : 40"
              rounded="sm"
              color="white"
              class="flex-shrink-0 border bg-white"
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
                      color="grey"
                    />
                  </div>
                </template>
              </VImg>
              <VIcon
                v-else
                icon="tabler-photo-off"
                size="18"
                color="grey"
              />
            </VAvatar>
            <div class="d-flex flex-column min-width-0">
              <div class="d-flex align-center gap-1 flex-wrap">
                <span
                  class="text-sm font-weight-black text-high-emphasis text-uppercase text-truncate"
                  :class="{ 'text-warning': isPsychotropicProduct(item) }"
                  style="max-inline-size: 320px;"
                  :title="item.name"
                >
                  {{ item.name?.toUpperCase() || "—" }}
                  <span v-if="isPharmacy && (item.iva == 1 || item.iva === true)" class="text-xs text-disabled"> (G)</span>
                  <span v-if="isPharmacy && (item.is_colombian_origin == 1 || item.is_colombian_origin === true)" class="text-xs text-disabled"> (COL)</span>
                </span>
                <VChip
                  v-if="isPsychotropicProduct(item)"
                  color="warning"
                  size="x-small"
                  label
                  variant="tonal"
                  class="font-weight-bold flex-shrink-0"
                >
                  PSI
                </VChip>
                <VChip
                  v-if="isColdChainProduct(item)"
                  color="info"
                  size="x-small"
                  label
                  variant="tonal"
                  class="font-weight-bold flex-shrink-0"
                >
                  <VIcon icon="tabler-snowflake" size="12" class="me-1" />
                  Frío
                  <VTooltip activator="parent" location="top">Requiere cadena de frío</VTooltip>
                </VChip>
              </div>
              <div class="d-flex align-center gap-1 text-super-xs">
                <span class="text-disabled truncate" style="max-inline-size: 200px;">
                  {{ item.active_ingredient || item.presentation || (isRestaurant && item.unit_of_measure ? item.unit_of_measure : 'Sin Especificación') }}
                </span>
                <span class="text-disabled mx-1">|</span>
                <span class="text-primary font-weight-black text-uppercase truncate" style="max-inline-size: 150px;">
                  {{ item.laboratory?.name || labels.noLabFallback }}
                </span>
              </div>
            </div>
          </div>
        </template>

        <!-- EXP. con semáforo -->
        <template #item.next_expiration="{ item }">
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
          <span v-else class="text-xs text-disabled">N/A</span>
        </template>

        <!-- STOCK con chip y desglose flotante al pasar el cursor -->
        <template #item.stock_calculado="{ item }">
          <div class="text-end">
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
                    class="font-weight-black cursor-pointer hover-chip"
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
              <VCard min-width="280" class="rounded-xl border shadow-lg pa-3">
                <div class="text-xs font-weight-black text-primary uppercase letter-spacing-1 mb-2 d-flex align-center gap-1">
                  <VIcon icon="tabler-clipboard-list" size="14" />
                  Desglose de Lotes
                </div>
                <VDivider class="mb-2" />
                <div style="max-height: 180px; overflow-y: auto;">
                  <div 
                    v-for="lot in getMergedLots(item.lots)" 
                    :key="`${lot.lot_number}_${lot.expiration_date}_${lot.location || ''}_${lot.status || 'available'}`"
                    class="d-flex align-center justify-space-between py-1 border-bottom-light"
                  >
                    <div class="d-flex flex-column text-left">
                      <div class="d-flex align-center gap-1">
                        <span class="text-xs font-weight-bold text-high-emphasis">Lote: {{ lot.lot_number }}</span>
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
                      class="font-weight-black"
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
            <div v-if="formatSecondaryStock(item)" class="text-super-xs text-disabled mt-1">
              {{ formatSecondaryStock(item) }}
            </div>
          </div>
        </template>

        <!-- Acciones con IconBtn limpio sin fondo -->
        <template #item.actions="{ item }">
          <div v-if="canEdit" class="d-flex justify-center gap-1">
            <IconBtn
              color="primary"
              size="small"
              @click.stop="emit('adjust-lots', item)"
            >
              <VIcon icon="tabler-package" size="18" />
              <VTooltip activator="parent" location="top">
                {{ Number(item.stock_calculado || 0) === 0 ? "Crear Lote" : "Ajustar Lotes" }}
              </VTooltip>
            </IconBtn>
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
                class="text-xs font-weight-black text-primary text-decoration-none"
                @click.stop
              >
                #{{ item.id }}
              </a>
              <span class="text-disabled">|</span>
              <span class="text-xs font-weight-black text-primary uppercase truncate" style="max-inline-size: 150px;">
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
