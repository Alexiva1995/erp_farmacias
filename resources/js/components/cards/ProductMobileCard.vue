<script setup>
import { computed } from "vue";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductPermissions } from "@/composables/useProductPermissions";
import { useProductFormatting } from "@/composables/useProductFormatting";
import { formatDateSimple } from "@/utils/formatters";

const props = defineProps({
  item: {
    type: Object,
    required: true,
  },
  mode: {
    type: String,
    default: "products",
  },
  onlyDeleted: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits([
  "toggle-favorite",
  "toggle-active",
  "view-stats",
  "edit",
  "restore",
  "merge",
  "delete",
  "count",
  "add-to-invoice",
]);

const brandingStore = useBrandingStore();
const { canViewPrice, canViewCost, canEdit, canEditPrice, canDelete, canMerge } = useProductPermissions();

const activeBranches = computed(() => (Array.isArray(props.item?.active_branches) ? props.item.active_branches : []));
const totalBranchStock = computed(() => activeBranches.value.reduce((acc, b) => acc + Number(b?.stock ?? 0), 0));
const branchSummaryColor = computed(() => (totalBranchStock.value > 0 ? "success" : "warning"));

const formatBranchQty = (qty) => {
  const num = Number(qty ?? 0);
  if (!Number.isFinite(num)) return "0";
  return Number.isInteger(num) ? String(num) : num.toFixed(2).replace(/\.?0+$/, "");
};

const {
  isPharmacy,
  isRestaurant,
  isMiniMarket,
  isSportsRental,
  isSaasAdmin,
  showStock,
  showExpirations,
  showLots,
  showLocations,
  getStockColor,
  formatPrimaryStock,
  formatSecondaryStock,
  calculateSalePriceWithIva,
  formatPriceWithCurrency,
  getProductLocations,
  nextExpirationDate,
  getMergedLots,
} = useProductFormatting();

const expirationColorClass = computed(() => {
  const raw = props.item?.ultima_fecha_vencimiento || props.item?.next_expiration;
  if (!raw) return "text-medium-emphasis";
  const exp = new Date(raw);
  if (Number.isNaN(exp.getTime())) return "text-medium-emphasis";
  const diffDays = Math.ceil((exp.getTime() - Date.now()) / (1000 * 60 * 60 * 24));
  if (diffDays <= 60) return "text-error font-weight-semibold";
  if (diffDays <= 180) return "text-warning font-weight-medium";
  return "text-medium-emphasis";
});

const isLowReorder = computed(() => {
  const rp = Number(props.item?.reorder_point);
  return Number.isFinite(rp) && rp > 0 && Number(props.item?.stock_calculado ?? 0) <= rp;
});

const isLossSale = computed(() => {
  if (props.item?.no_pvp) return false;
  if (!canViewCost.value || !canViewPrice.value) return false;
  const cost = Number(props.item?.unit_cost);
  const price = Number(props.item?.sale_price);
  return Number.isFinite(cost) && cost > 0 && Number.isFinite(price) && price <= cost;
});
</script>

<template>
  <VCard variant="flat" class="product-mobile-card border mb-1">
    <div class="pa-2 pa-sm-3">
      <div class="d-flex gap-2 align-start">
        <!-- Corazón interactivo de favorito para móvil -->
        <VBtn
          v-if="mode !== 'master' && canEdit && ((!isRestaurant && !isSportsRental && !isSaasAdmin) || isMiniMarket) && brandingStore.settings.enable_favorites"
          icon
          variant="text"
          density="compact"
          class="flex-shrink-0 mt-0"
          :color="item.is_favorite ? 'error' : 'secondary'"
          @click.stop="emit('toggle-favorite', item)"
        >
          <VIcon :icon="item.is_favorite ? 'tabler-heart-filled' : 'tabler-heart'" size="18" />
        </VBtn>
        <div class="flex-grow-1 min-width-0">
          <div class="d-flex align-center gap-1.5 mb-1">
            <span
              v-if="mode === 'master'"
              class="id-mono text-medium-emphasis flex-shrink-0"
            >
              #{{ item.id }}
            </span>
            <a
              v-else
              :href="'/inventory/traceability?q=' + item.id"
              target="_blank"
              class="text-decoration-none id-mono text-medium-emphasis flex-shrink-0"
            >
              #{{ item.id }}
            </a>
            <template v-if="!isMiniMarket && !isSaasAdmin">
              <span class="lab-badge text-truncate" style="max-inline-size: 160px;">
                {{ item.laboratory?.name || brandingStore.labels.noLabFallback }}
              </span>
            </template>
            <template v-else>
              <span class="lab-badge text-truncate" style="max-inline-size: 160px;">
                {{ item.category?.name || 'Sin categoría' }}
              </span>
            </template>
            <VSpacer />
            <VChip v-if="isPharmacy && item.psychotropic" color="warning" size="x-small" label variant="tonal" class="text-super-xs font-weight-semibold flex-shrink-0">PSI</VChip>
            <VIcon
              v-if="(isPharmacy || isRestaurant || isMiniMarket) && item.requires_cold_chain"
              icon="tabler-snowflake"
              size="14"
              class="text-medium-emphasis flex-shrink-0"
              :title="isRestaurant ? 'Refrigerado / Congelado' : (isMiniMarket ? 'Refrigerado / Nevera' : 'Cadena de frío')"
            />
            <VChip v-if="isPharmacy && item.allow_fractional_sale" size="x-small" label variant="outlined" class="text-super-xs text-medium-emphasis flex-shrink-0">
              {{ item.fraction_unit_name || 'Fracc.' }}
            </VChip>
          </div>

          <h3
            class="product-mobile-title text-high-emphasis truncate-2-lines mb-1"
            :class="{ 'text-warning': isPharmacy && (item.psychotropic == 1 || item.psychotropic === true) }"
          >
            {{ item.name }}
            <span v-if="item.iva == 1 || item.iva === true" class="text-caption text-medium-emphasis font-weight-regular"> (G)</span>
            <span v-if="mode !== 'master' && isPharmacy && (item.is_colombian_origin == 1 || item.is_colombian_origin === true)" class="text-caption text-medium-emphasis font-weight-regular"> (COL)</span>
            <span v-if="isPharmacy && (item.is_unified_group == 1 || item.is_unified_group === true)" class="text-caption text-medium-emphasis font-weight-medium"> (UNIF)</span>
          </h3>

          <div v-if="(isPharmacy && item.active_ingredient && item.active_ingredient !== 'N/A') || (isRestaurant && item.presentation) || (showLocations && getProductLocations(item).length > 0) || (item.variants && item.variants.length > 0)" class="d-flex align-center flex-wrap gap-1.5 text-caption">
            <span v-if="isPharmacy && item.active_ingredient && item.active_ingredient !== 'N/A'" class="text-medium-emphasis text-truncate" style="max-inline-size: 260px;">
              {{ item.active_ingredient }}
            </span>
            <span v-if="isRestaurant && item.presentation" class="text-medium-emphasis text-truncate" style="max-inline-size: 260px;">
              {{ item.presentation }} {{ item.unit_of_measure ? `(${item.unit_of_measure})` : '' }}
            </span>
            <template v-if="showLocations && getProductLocations(item).length > 0">
              <span class="location-pill d-inline-flex align-center gap-1 flex-shrink-0">
                <VIcon icon="tabler-map-pin" size="11" class="location-pill__icon" />
                <span class="id-mono">{{ getProductLocations(item).join(', ') }}</span>
              </span>
            </template>
            <template v-if="item.variants && item.variants.length > 0">
              <span v-if="(isPharmacy && item.active_ingredient && item.active_ingredient !== 'N/A') || (isRestaurant && item.presentation) || (showLocations && getProductLocations(item).length > 0)" class="text-disabled mx-1">|</span>
              <VMenu location="bottom start" offset="6px">
                <template #activator="{ props: vMenuProps }">
                  <VChip v-bind="vMenuProps" size="x-small" variant="tonal" color="primary" class="font-weight-black px-1" density="compact">
                    <VIcon icon="tabler-palette" size="10" class="me-0.5" />
                    {{ item.variants.length }} {{ item.variants.length === 1 ? 'variante' : 'variantes' }}
                  </VChip>
                </template>
                <VCard min-width="200" class="pa-2 rounded-lg border">
                  <div v-for="v in item.variants" :key="v.id" class="d-flex align-center justify-space-between gap-2 px-1 py-1 text-caption">
                    <div class="d-flex align-center gap-2 text-truncate">
                      <img
                        v-if="v.photo_url"
                        :src="v.photo_url"
                        :alt="v.attribute_value"
                        class="rounded border flex-shrink-0"
                        style="width: 20px; height: 20px; object-fit: cover;"
                      />
                      <span class="text-truncate font-weight-medium">{{ v.attribute_value }}</span>
                    </div>
                    <VChip size="x-small" :color="(v.stock || 0) > 0 ? 'success' : 'error'" variant="tonal" class="font-weight-black">
                      {{ v.stock ?? 0 }} u.
                    </VChip>
                  </div>
                </VCard>
              </VMenu>
            </template>
          </div>
        </div>
      </div>

      <!-- Modo Maestro: Sucursales activas con desglose de stock -->
      <div v-if="mode === 'master'" class="d-flex align-center justify-space-between bg-var-theme-background px-2 py-1 mt-2 rounded border-dashed-thin">
        <span class="text-super-xs text-disabled text-uppercase font-weight-bold letter-spacing-1">Sucursales:</span>
        <VMenu
          v-if="activeBranches.length > 0"
          location="bottom end"
          offset="4px"
        >
          <template #activator="{ props: branchMenuProps }">
            <VChip
              v-bind="branchMenuProps"
              size="x-small"
              variant="tonal"
              :color="branchSummaryColor"
              class="font-weight-bold cursor-pointer"
            >
              <VIcon icon="tabler-building-store" size="12" class="me-1" />
              {{ formatBranchQty(totalBranchStock) }} u. · {{ activeBranches.length }} suc.
              <VIcon icon="tabler-info-circle" size="12" class="ms-1" />
            </VChip>
          </template>
          <VCard min-width="250" class="rounded-lg border shadow-lg pa-2">
            <div class="text-xs font-weight-black text-primary mb-1 d-flex align-center gap-1">
              <VIcon icon="tabler-building-store" size="14" />
              Desglose por Sucursal
            </div>
            <VDivider class="mb-1" />
            <div
              v-for="branch in activeBranches"
              :key="branch.id || branch.name"
              class="d-flex align-center justify-space-between py-1 gap-2"
            >
              <div class="d-flex flex-column text-left">
                <span class="text-xs font-weight-bold">{{ branch.name || branch.id }}</span>
                <span v-if="branch.is_active === false" class="text-super-xs text-warning">Inactivo</span>
              </div>
              <VChip
                size="x-small"
                label
                :color="Number(branch.stock ?? 0) > 0 ? 'success' : 'error'"
                variant="flat"
                class="font-weight-black"
              >
                {{ formatBranchQty(branch.stock) }} u.
              </VChip>
            </div>
          </VCard>
        </VMenu>
        <span v-else class="text-xs text-disabled">Sin sucursales</span>
      </div>

      <!-- Caja compacta de Stock, Costo, Vencimiento y P.V.P -->
      <div v-if="mode !== 'master' && (showStock || canViewPrice || canViewCost || showExpirations)" class="d-flex flex-wrap align-center justify-space-between gap-2 bg-var-theme-background px-2 py-1.5 mt-2 rounded border-dashed-thin">
        <div v-if="showStock" class="d-flex flex-column">
          <div class="d-flex align-center gap-1.5">
            <span class="text-super-xs text-disabled text-uppercase font-weight-bold letter-spacing-1">Stock:</span>
            <VMenu v-if="item.lots && item.lots.length > 0 && showLots" location="bottom start" offset="4px">
              <template #activator="{ props: lotMenuProps }">
                <span v-bind="lotMenuProps" :class="`text-${getStockColor(item)}`" class="text-xs font-weight-bold cursor-pointer d-inline-flex align-center gap-0.5">
                  {{ formatPrimaryStock(item) }}
                  <VIcon icon="tabler-info-circle" size="12" />
                </span>
              </template>
              <VCard min-width="240" class="pa-2 rounded-lg border shadow-md">
                <div class="text-super-xs font-weight-black text-primary uppercase mb-1">Desglose de Lotes</div>
                <div v-for="lot in getMergedLots(item.lots)" :key="`${lot.lot_number}_${lot.expiration_date}`" class="d-flex justify-space-between py-1 text-caption border-b">
                  <span>{{ lot.lot_number }} ({{ formatDateSimple(lot.expiration_date) }})</span>
                  <span class="font-weight-bold">{{ formatPrimaryStock(item, lot.quantity) }}</span>
                </div>
              </VCard>
            </VMenu>
            <span v-else :class="`text-${getStockColor(item)}`" class="text-xs font-weight-bold">
              {{ formatPrimaryStock(item) }}
            </span>
            <VChip v-if="isLowReorder" size="x-small" color="warning" variant="tonal" density="compact" class="px-1 font-weight-bold">
              Reorden
            </VChip>
          </div>
          <span v-if="formatSecondaryStock(item)" class="text-super-xs text-disabled font-weight-medium">
            {{ formatSecondaryStock(item) }}
          </span>
        </div>

        <div v-if="showExpirations" class="d-flex align-center gap-1">
          <span class="text-super-xs text-medium-emphasis font-weight-medium">Exp:</span>
          <span class="text-super-xs tabular-cell" :class="expirationColorClass">{{ nextExpirationDate(item) }}</span>
        </div>

        <div v-if="canViewCost" class="d-flex align-center gap-1">
          <span class="text-super-xs text-medium-emphasis font-weight-medium">Costo:</span>
          <span class="text-xs font-weight-medium tabular-cell">{{ formatPriceWithCurrency(item.unit_cost) }}</span>
        </div>

        <div v-if="canViewPrice" class="d-flex align-center gap-1.5 text-right">
          <template v-if="item.no_pvp">
            <VChip size="x-small" variant="outlined" density="compact" class="font-weight-medium text-medium-emphasis">
              Insumo
            </VChip>
          </template>
          <template v-else>
            <VIcon
              v-if="isLossSale"
              icon="tabler-alert-triangle"
              color="error"
              size="14"
              title="Venta a pérdida: P.V.P ≤ Costo"
            />
            <span class="text-super-xs text-medium-emphasis font-weight-medium">
              {{ item.iva == 1 ? 'P.V.P (IVA):' : 'P.V.P:' }}
            </span>
            <span class="text-xs font-weight-semibold text-high-emphasis tabular-cell">
              {{ formatPriceWithCurrency(calculateSalePriceWithIva(item).price, calculateSalePriceWithIva(item).isAlreadyConverted) }}
            </span>
          </template>
        </div>
      </div>
    </div>

    <!-- Acciones Rectangulares perfectamente centradas -->
    <div class="d-flex align-center border-t border-opacity-10 mobile-actions-bar">
      <!-- Acciones limpias: 1 acción principal + menú contextual -->
      <template v-if="mode === 'products'">
        <VBtn
          color="default"
          variant="text"
          class="flex-grow-1 rounded-0 mobile-action-btn text-medium-emphasis"
          height="38"
          prepend-icon="tabler-chart-histogram"
          @click="emit('view-stats', item)"
        >
          Analítica
        </VBtn>
        <VDivider vertical class="border-opacity-10" />
        <VBtn
          v-if="canEdit || canEditPrice"
          color="default"
          variant="text"
          class="flex-grow-1 rounded-0 mobile-action-btn text-medium-emphasis"
          height="38"
          prepend-icon="tabler-edit"
          @click="emit('edit', item)"
        >
          Editar
        </VBtn>
        <VDivider v-if="canEdit || canEditPrice" vertical class="border-opacity-10" />
        <VMenu location="top end">
          <template #activator="{ props: menuProps }">
            <VBtn
              v-bind="menuProps"
              color="default"
              variant="text"
              class="rounded-0 mobile-action-btn text-medium-emphasis px-4"
              height="38"
            >
              <VIcon icon="tabler-dots-vertical" size="18" />
            </VBtn>
          </template>
          <VList density="compact" min-width="200">
            <VListItem
              v-if="canEdit && brandingStore.settings.enable_ecommerce_toggle !== false && !item.no_pvp"
              prepend-icon="tabler-power"
              :title="item.is_active !== false && item.is_active !== 0 ? 'Ocultar en e-commerce' : 'Activar en e-commerce'"
              @click="emit('toggle-active', item)"
            />
            <VListItem
              v-if="onlyDeleted && canDelete"
              prepend-icon="tabler-rotate-clockwise"
              title="Restaurar"
              @click="emit('restore', item.id)"
            />
            <VListItem
              v-if="canMerge && brandingStore.settings.enable_merge"
              prepend-icon="tabler-git-merge"
              title="Fusionar producto"
              @click="emit('merge', item)"
            />
            <template v-if="canDelete">
              <VDivider class="my-1" />
              <VListItem
                class="text-error"
                @click="emit('delete', item.id)"
              >
                <template #prepend>
                  <VIcon icon="tabler-trash" size="18" color="error" />
                </template>
                <VListItemTitle>Eliminar</VListItemTitle>
              </VListItem>
            </template>
          </VList>
        </VMenu>
      </template>

      <template v-else-if="mode === 'master'">
        <VBtn
          color="default"
          variant="text"
          class="flex-grow-1 rounded-0 mobile-action-btn text-medium-emphasis"
          height="38"
          prepend-icon="tabler-chart-histogram"
          @click="emit('view-stats', item)"
        >
          Analítica
        </VBtn>
        <VDivider vertical class="border-opacity-10" />
        <VBtn
          v-if="canEdit || canEditPrice"
          color="default"
          variant="text"
          class="flex-grow-1 rounded-0 mobile-action-btn text-medium-emphasis"
          height="38"
          prepend-icon="tabler-edit"
          @click="emit('edit', item)"
        >
          Editar
        </VBtn>
        <VDivider v-if="canEdit || canEditPrice" vertical class="border-opacity-10" />
        <VMenu location="top end">
          <template #activator="{ props: menuProps }">
            <VBtn
              v-bind="menuProps"
              color="default"
              variant="text"
              class="rounded-0 mobile-action-btn text-medium-emphasis px-4"
              height="38"
            >
              <VIcon icon="tabler-dots-vertical" size="18" />
            </VBtn>
          </template>
          <VList density="compact" min-width="190">
            <VListItem
              v-if="canMerge"
              prepend-icon="tabler-git-merge"
              title="Fusionar productos"
              @click="emit('merge', item)"
            />
            <template v-if="canDelete">
              <VDivider class="my-1" />
              <VListItem
                class="text-error"
                @click="emit('delete', item.id)"
              >
                <template #prepend>
                  <VIcon icon="tabler-trash" size="18" color="error" />
                </template>
                <VListItemTitle>Eliminar del Master</VListItemTitle>
              </VListItem>
            </template>
          </VList>
        </VMenu>
      </template>

      <template v-else-if="mode === 'inventory'">
        <VBtn 
          block 
          color="success" 
          variant="flat" 
          class="rounded-0 mobile-action-btn d-flex align-center justify-center"
          height="40"
          @click="emit('count', item)"
        >
          <VIcon icon="tabler-scan" size="20" />
        </VBtn>
      </template>

      <template v-else-if="mode === 'add-to-invoice'">
        <VBtn 
          block 
          color="success" 
          variant="flat" 
          class="rounded-0 mobile-action-btn d-flex align-center justify-center"
          height="40"
          @click="emit('add-to-invoice', item)"
        >
          <VIcon icon="tabler-plus" size="20" />
        </VBtn>
      </template>
    </div>
  </VCard>
</template>

<style scoped>
.product-mobile-card {
  overflow: hidden;
  border-radius: 8px !important;
  background: rgb(var(--v-theme-surface));
}

.product-mobile-title {
  font-size: 0.875rem !important;
  font-weight: 600 !important;
  line-height: 1.3 !important;
  letter-spacing: -0.01em;
}

.id-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-size: 0.7rem;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.lab-badge {
  font-size: 0.7rem;
  font-weight: 600;
  color: rgb(var(--v-theme-primary));
  background-color: rgba(var(--v-theme-primary), 0.08);
  padding: 1px 6px;
  border-radius: 4px;
  line-height: 1.35;
}

.location-pill {
  font-size: 0.68rem;
  font-weight: 600;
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

:global(.v-theme--dark) .lab-badge {
  background-color: rgba(var(--v-theme-primary), 0.16);
}

:global(.v-theme--dark) .location-pill {
  color: rgb(191, 219, 254);
  background-color: rgba(147, 197, 253, 0.14);
  border-color: rgba(147, 197, 253, 0.22);
}

.mobile-actions-bar {
  min-height: 38px;
}

.mobile-action-btn {
  padding: 0 !important;
  min-width: 0 !important;
}

.mobile-action-btn :deep(.v-btn__content) {
  display: flex !important;
  align-items: center !important;
  justify-content: center !important;
  width: 100% !important;
  height: 100% !important;
}

.truncate-2-lines {
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  line-clamp: 2;
}

.bg-primary-lighten-5 {
  background-color: rgba(var(--v-theme-primary), 0.08) !important;
}

.px-1-5 {
  padding-left: 6px !important;
  padding-right: 6px !important;
}

.py-0-5 {
  padding-top: 2px !important;
  padding-bottom: 2px !important;
}

.border-dashed-thin {
  border: 1px dashed rgba(var(--v-border-color), 0.3) !important;
}

.bg-var-theme-background {
  background-color: rgba(var(--v-border-color), 0.05);
}

.text-super-xs {
  font-size: 0.65rem !important;
  line-height: 1;
}

.text-xs {
  font-size: 0.75rem !important;
}

.tabular-cell {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.gap-1 { gap: 4px !important; }
.gap-2 { gap: 8px !important; }
.gap-3 { gap: 12px !important; }
</style>
