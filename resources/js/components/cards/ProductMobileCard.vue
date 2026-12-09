<script setup>
import { computed } from "vue";
import { useAuthStore } from "@/stores/auth";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductPermissions } from "@/composables/useProductPermissions";
import { formatCurrency } from "@/utils/currencyFormatter";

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

const authStore = useAuthStore();
const brandingStore = useBrandingStore();
const { canViewPrice, canEdit, canEditPrice, canDelete, canMerge } = useProductPermissions();

const isRestaurant = computed(() => brandingStore.settings.business_type === "restaurant");
const isMiniMarket = computed(() => brandingStore.settings.business_type === "minimarket");
const isSportsRental = computed(() => brandingStore.settings.business_type === "sports_rental");

const getStockColor = (item, customStock = null) => {
  const stock = Number(customStock !== null ? customStock : (item.stock_calculado ?? 0));
  if (stock <= 0) return "error";

  if (isRestaurant.value) {
    const presentation = Number(item.presentation) || 0;
    const isGramOrMl = item.unit_of_measure === "g" || item.unit_of_measure === "ml";
    if ((presentation > 1 || isGramOrMl) && stock < 1) {
      return "warning";
    }
  }

  return "success";
};

const formatPrimaryStock = (item, customStock = null) => {
  const stock = Number(customStock !== null ? customStock : (item.stock_calculado ?? 0));
  if (isSportsRental.value || isMiniMarket.value) {
    return Math.round(stock).toString();
  }
  if (!isRestaurant.value) {
    return stock % 1 === 0 ? stock.toString() : stock.toFixed(2).replace(".", ",");
  }
  const presentation = Number(item.presentation) || 1;
  const unit = item.unit_of_measure || "und";

  if (presentation > 1) {
    const totalUnits = Math.round(stock * presentation);
    return `${totalUnits.toLocaleString("es-CO")} ${unit}`;
  }

  const formatted = stock % 1 === 0 ? stock.toString() : stock.toFixed(2).replace(".", ",");
  return `${formatted} ${unit}`;
};

const formatSecondaryStock = (item, customStock = null) => {
  if (!isRestaurant.value) return null;
  const stock = Number(customStock !== null ? customStock : (item.stock_calculado ?? 0));
  const presentation = Number(item.presentation) || 0;
  if (presentation <= 1) return null;

  const unit = item.unit_of_measure || "und";
  const totalUnits = Math.round(stock * presentation);
  if (totalUnits <= 0) return null;

  const fullPackages = Math.floor(totalUnits / presentation);
  const remainder = totalUnits % presentation;

  if (fullPackages > 0 && remainder > 0) {
    return `${fullPackages} paq + ${remainder} ${unit}`;
  }
  if (fullPackages > 0) {
    return `${fullPackages} paq ${fullPackages === 1 ? 'completo' : 'completos'}`;
  }
  return `0 paq (${remainder} ${unit} abierto)`;
};

const formatStock = (item, customStock = null) => formatPrimaryStock(item, customStock);

const calculateSalePriceWithIva = (product) => {
  const isCopPrice = isRestaurant.value && Boolean(product.sale_price_cop);
  const basePrice = isRestaurant.value
    ? Number(product.sale_price_cop || 0)
    : Number(product.sale_price || 0);
  const finalPrice = product.iva == 1 ? basePrice * 1.16 : basePrice;
  return { price: finalPrice, isAlreadyConverted: isCopPrice };
};

const formatPriceWithCurrency = (price, isAlreadyConverted = false) => {
  const numPrice = Number(price);
  if (isNaN(numPrice)) return "—";

  const currency = brandingStore.settings?.default_currency || "USD";

  if (isAlreadyConverted || currency === "USD") {
    return formatCurrency(numPrice, currency);
  }

  const rates = Array.isArray(brandingStore.exchangeRates) ? brandingStore.exchangeRates : [];

  if (currency === "COP") {
    const copObj = rates.find((r) => r && r.currency_code === "COP")
      || rates.find((r) => r && r.currency_code === "COPC");
    const copRate = Number(copObj?.rate || 4000);
    const rounded = Math.ceil((numPrice * copRate) / 100) * 100;
    return formatCurrency(rounded, "COP");
  }

  if (currency === "BS" || currency === "Bs") {
    const bsObj = rates.find((r) => r && r.currency_code === "BS");
    const bsRate = Number(bsObj?.rate || 1);
    return formatCurrency(numPrice * bsRate, "BS");
  }

  return formatCurrency(numPrice, currency);
};

const getProductLocations = (item) => {
  if (item.lot_locations && Array.isArray(item.lot_locations) && item.lot_locations.length > 0) {
    return item.lot_locations.filter(Boolean);
  }
  if (item.lots && Array.isArray(item.lots)) {
    const locs = item.lots.map(l => l.location).filter(l => l && String(l).trim() !== '');
    return [...new Set(locs)];
  }
  if (item.location) {
    return [item.location];
  }
  return [];
};
</script>

<template>
  <VCard variant="flat" class="product-mobile-card border mb-1">
    <div class="pa-2 pa-sm-3">
      <div class="d-flex gap-2 align-start">
        <!-- Corazón interactivo de favorito para móvil -->
        <VBtn
          v-if="mode !== 'master' && canEdit && ((!isRestaurant && !isSportsRental) || isMiniMarket) && brandingStore.settings.enable_favorites"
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
          <div class="d-flex align-center gap-1 mb-1">
            <span
              v-if="mode === 'master'"
              class="text-primary font-weight-black text-super-xs bg-primary-lighten-5 px-1-5 py-0-5 rounded flex-shrink-0"
            >
              ID: {{ item.id }}
            </span>
            <a
              v-else
              :href="'/inventory/traceability?q=' + item.id"
              target="_blank"
              class="text-decoration-none text-primary font-weight-black text-super-xs bg-primary-lighten-5 px-1-5 py-0-5 rounded flex-shrink-0"
            >
              ID: {{ item.id }}
            </a>
            <template v-if="!isMiniMarket && item.laboratory?.name">
              <span class="text-primary font-weight-bold text-super-xs text-uppercase truncate" style="max-inline-size: 140px;">
                {{ item.laboratory.name }}
              </span>
            </template>
            <template v-else-if="isMiniMarket && item.category?.name">
              <span class="text-primary font-weight-bold text-super-xs text-uppercase truncate" style="max-inline-size: 140px;">
                {{ item.category.name }}
              </span>
            </template>
            <VSpacer />
            <VChip v-if="item.psychotropic" color="warning" size="x-small" label variant="flat" class="text-super-xs flex-shrink-0">PSI</VChip>
          </div>

          <h3 class="product-mobile-title font-weight-black text-high-emphasis text-uppercase truncate-2-lines mb-1 text-body-2">
            {{ item.name.toUpperCase() }}
            <span v-if="item.iva == 1 || item.iva === true" class="text-xs text-disabled font-weight-regular"> (G)</span>
            <span v-if="mode !== 'master' && (item.is_colombian_origin == 1 || item.is_colombian_origin === true)" class="text-xs text-disabled font-weight-regular"> (COL)</span>
            <span v-if="item.is_unified_group == 1 || item.is_unified_group === true" class="text-xs text-info font-weight-bold"> (UNIF)</span>
          </h3>
          
          <div v-if="(!isRestaurant && item.active_ingredient && item.active_ingredient !== 'N/A') || (isRestaurant && item.presentation) || getProductLocations(item).length > 0" class="d-flex align-center flex-wrap gap-x-1 text-super-xs">
            <span v-if="!isRestaurant && item.active_ingredient && item.active_ingredient !== 'N/A'" class="text-medium-emphasis text-truncate" style="max-inline-size: 260px;">
              {{ item.active_ingredient }}
            </span>
            <span v-if="isRestaurant && item.presentation" class="text-medium-emphasis text-truncate" style="max-inline-size: 260px;">
              {{ item.presentation }} {{ item.unit_of_measure ? `(${item.unit_of_measure})` : '' }}
            </span>
            <template v-if="getProductLocations(item).length > 0">
              <span class="text-disabled mx-1">|</span>
              <span class="text-success font-weight-black text-uppercase">
                📍 {{ getProductLocations(item).join(', ') }}
              </span>
            </template>
            <template v-if="item.variants && item.variants.length > 0">
              <span class="text-disabled mx-1">|</span>
              <VMenu location="bottom start" offset="6px">
                <template #activator="{ props: vMenuProps }">
                  <VChip v-bind="vMenuProps" size="x-small" variant="tonal" color="primary" class="font-weight-black px-1" density="compact">
                    <VIcon icon="tabler-palette" size="10" class="me-0.5" />
                    {{ item.variants.length }} {{ item.variants.length === 1 ? 'variante' : 'variantes' }}
                  </VChip>
                </template>
                <VCard min-width="200" class="pa-2 rounded-lg border">
                  <div v-for="v in item.variants" :key="v.id" class="d-flex align-center justify-space-between px-1 py-1 text-caption">
                    <span class="text-truncate font-weight-medium">{{ v.attribute_value }}</span>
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

      <!-- Modo Maestro: Sucursales activas -->
      <div v-if="mode === 'master'" class="d-flex align-center justify-space-between bg-var-theme-background px-2 py-1 mt-2 rounded border-dashed-thin">
        <span class="text-super-xs text-disabled text-uppercase font-weight-bold letter-spacing-1">Sucursales:</span>
        <div v-if="item.active_branches && item.active_branches.length > 0" class="d-flex flex-wrap gap-1">
          <VChip
            v-for="branch in item.active_branches"
            :key="branch.id || branch.name"
            size="x-small"
            variant="tonal"
            color="success"
            class="font-weight-bold text-uppercase text-super-xs"
          >
            {{ branch.name || branch.id }}
          </VChip>
        </div>
        <span v-else class="text-xs text-disabled">Sin sucursales</span>
      </div>

      <!-- Caja compacta de Stock y P.V.P -->
      <div v-if="mode !== 'master'" class="d-flex align-center justify-space-between bg-var-theme-background px-2 py-1 mt-2 rounded border-dashed-thin">
        <div class="d-flex flex-column">
          <div class="d-flex align-center gap-1.5">
            <span class="text-super-xs text-disabled text-uppercase font-weight-bold letter-spacing-1">Stock:</span>
            <span :class="`text-${getStockColor(item)}`" class="text-xs font-weight-bold">
              {{ formatPrimaryStock(item) }}
            </span>
          </div>
          <span v-if="formatSecondaryStock(item)" class="text-super-xs text-disabled font-weight-medium">
            {{ formatSecondaryStock(item) }}
          </span>
        </div>
        <div v-if="canViewPrice && !isRestaurant" class="d-flex align-center gap-1.5 text-right">
          <span class="text-super-xs text-disabled text-uppercase font-weight-bold letter-spacing-1">
            {{ item.iva == 1 ? 'P.V.P (IVA):' : 'P.V.P:' }}
          </span>
          <span class="text-xs font-weight-black text-primary">
            {{ formatPriceWithCurrency(calculateSalePriceWithIva(item).price, calculateSalePriceWithIva(item).isAlreadyConverted) }}
          </span>
        </div>
      </div>
    </div>

    <!-- Acciones Rectangulares perfectamente centradas -->
    <div class="d-flex align-center border-t border-opacity-10 mobile-actions-bar">
      <template v-if="mode === 'products'">
        <VBtn 
          v-if="canEdit && brandingStore.settings.enable_ecommerce_toggle !== false"
          :color="item.is_active !== false && item.is_active !== 0 ? 'success' : 'error'" 
          variant="text" 
          class="flex-grow-1 rounded-0 mobile-action-btn d-flex align-center justify-center" 
          height="38"
          @click="emit('toggle-active', item)"
        >
          <VIcon icon="tabler-power" size="18" />
        </VBtn>
        <VDivider v-if="canEdit && brandingStore.settings.enable_ecommerce_toggle !== false" vertical class="border-opacity-10" />
        <VBtn 
          color="primary" 
          variant="text" 
          class="flex-grow-1 rounded-0 mobile-action-btn d-flex align-center justify-center" 
          height="38"
          @click="emit('view-stats', item)"
        >
          <VIcon icon="tabler-eye" size="18" />
        </VBtn>
        <VDivider v-if="canEdit || canEditPrice" vertical class="border-opacity-10" />
        <VBtn 
          v-if="canEdit || canEditPrice"
          color="warning" 
          variant="text" 
          class="flex-grow-1 rounded-0 mobile-action-btn d-flex align-center justify-center" 
          height="38"
          @click="emit('edit', item)"
        >
          <VIcon icon="tabler-edit" size="18" />
        </VBtn>
        <VDivider v-if="onlyDeleted && canDelete" vertical class="border-opacity-10" />
        <VBtn 
          v-if="onlyDeleted && canDelete"
          color="success" 
          variant="text" 
          class="flex-grow-1 rounded-0 mobile-action-btn d-flex align-center justify-center" 
          height="38"
          @click="emit('restore', item.id)"
        >
          <VIcon icon="tabler-rotate-clockwise" size="18" />
        </VBtn>
        <VDivider v-if="canMerge && brandingStore.settings.enable_merge" vertical class="border-opacity-10" />
        <VBtn 
          v-if="canMerge && brandingStore.settings.enable_merge" 
          color="info" 
          variant="text" 
          class="flex-grow-1 rounded-0 mobile-action-btn d-flex align-center justify-center" 
          height="38"
          @click="emit('merge', item)"
        >
          <VIcon icon="tabler-package" size="18" />
        </VBtn>
        <VDivider v-if="canDelete" vertical class="border-opacity-10" />
        <VBtn 
          v-if="canDelete" 
          color="error" 
          variant="text" 
          class="flex-grow-1 rounded-0 mobile-action-btn d-flex align-center justify-center" 
          height="38"
          @click="emit('delete', item.id)"
        >
          <VIcon icon="tabler-trash" size="18" />
        </VBtn>
      </template>

      <template v-else-if="mode === 'master'">
        <VBtn 
          v-if="canEdit || canEditPrice"
          color="warning" 
          variant="text" 
          class="flex-grow-1 rounded-0 mobile-action-btn d-flex align-center justify-center" 
          height="38"
          @click="emit('edit', item)"
        >
          <VIcon icon="tabler-edit" size="18" />
        </VBtn>
        <VDivider v-if="canMerge && brandingStore.settings.enable_merge !== false" vertical class="border-opacity-10" />
        <VBtn 
          v-if="canMerge && brandingStore.settings.enable_merge !== false" 
          color="info" 
          variant="text" 
          class="flex-grow-1 rounded-0 mobile-action-btn d-flex align-center justify-center" 
          height="38"
          @click="emit('merge', item)"
        >
          <VIcon icon="tabler-package" size="18" />
        </VBtn>
        <VDivider v-if="canDelete" vertical class="border-opacity-10" />
        <VBtn 
          v-if="canDelete" 
          color="error" 
          variant="text" 
          class="flex-grow-1 rounded-0 mobile-action-btn d-flex align-center justify-center" 
          height="38"
          @click="emit('delete', item.id)"
        >
          <VIcon icon="tabler-trash" size="18" />
        </VBtn>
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
  font-size: 0.8125rem !important;
  line-height: 1.25 !important;
  letter-spacing: -0.01em;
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

.gap-1 { gap: 4px !important; }
.gap-2 { gap: 8px !important; }
.gap-3 { gap: 12px !important; }
</style>
