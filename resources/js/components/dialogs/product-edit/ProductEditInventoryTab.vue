<script setup>
import { computed, ref, watch } from "vue";
import { storeToRefs } from "pinia";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductPermissions } from "@/composables/useProductPermissions";
import { formatDateSimple } from "@/utils/formatters";

const props = defineProps({
  formData: { type: Object, required: true },
  formErrors: { type: Object, default: () => ({}) },
  isNewProduct: { type: Boolean, default: false },
  showSwitches: { type: Boolean, default: true },
  showPricingAndStock: { type: Boolean, default: true },
  showLots: { type: Boolean, default: true },
  compactPricing: { type: Boolean, default: false },
  xs: { type: Boolean, default: false },
});

const brandingStore = useBrandingStore();
const { canViewCost, canViewPrice, canEdit, canEditPrice } = useProductPermissions();
const { isPharmacy, isRestaurant, isMiniMarket, isSportsRental, isSaasAdmin } = storeToRefs(brandingStore);
const showLocations = computed(() => brandingStore.settings?.enable_locations !== false);
const showExpirations = computed(() => brandingStore.settings?.enable_expirations !== false);

const fractionUnitSuggestions = ["Blíster", "Sobre", "Ampolla", "Unidad"];
const purchaseUnitSuggestions = ["Bulto", "Caja", "Paquete", "Display"];

const buysInBulk = ref(false);

watch(
  () => props.formData,
  (fd) => {
    buysInBulk.value = Number(fd?.units_per_inner_pack) > 1;
  },
  { immediate: true }
);

const onBulkToggle = (enabled) => {
  buysInBulk.value = Boolean(enabled);
  if (!buysInBulk.value) {
    props.formData.units_per_inner_pack = 1;
    props.formData.purchase_unit_name = "Unidad";
  } else {
    if (!props.formData.units_per_inner_pack || Number(props.formData.units_per_inner_pack) <= 1) {
      props.formData.units_per_inner_pack = 2;
    }
    if (!props.formData.purchase_unit_name || props.formData.purchase_unit_name === "Unidad") {
      props.formData.purchase_unit_name = "Bulto";
    }
  }
};

// Resumen en vivo de los 3 niveles: Empaque de compra → Unidad base de stock/lote → Fracción de venta
const unitChainSummary = computed(() => {
  const hasBulk = buysInBulk.value && Number(props.formData.units_per_inner_pack) > 1;
  const hasFraction = Boolean(props.formData.allow_fractional_sale) && Number(props.formData.fractions_per_box) >= 2;
  if (!hasBulk && !hasFraction) return null;

  const purchaseUnit = props.formData.purchase_unit_name || "Bulto";
  const innerUnits = Number(props.formData.units_per_inner_pack) || 1;
  const fractionUnit = props.formData.fraction_unit_name || "fracciones";
  const fractionsPerBase = Number(props.formData.fractions_per_box) || 1;

  if (hasBulk && hasFraction) {
    const totalFractions = Number((innerUnits * fractionsPerBase).toFixed(4));
    return `1 ${purchaseUnit} = ${innerUnits} unidades base = ${totalFractions} ${fractionUnit}`;
  }
  if (hasBulk) {
    return `1 ${purchaseUnit} = ${innerUnits} unidades base (stock/lote)`;
  }
  return `1 unidad base (stock/lote) = ${fractionsPerBase} ${fractionUnit}`;
});

const suggestedFractionPrice = computed(() => {
  const salePrice = Number(props.formData.sale_price);
  const perBox = Number(props.formData.fractions_per_box);
  if (!Number.isFinite(salePrice) || salePrice <= 0 || !Number.isFinite(perBox) || perBox < 2) {
    return null;
  }
  return Number((salePrice / perBox).toFixed(4));
});

const applySuggestedFractionPrice = () => {
  if (suggestedFractionPrice.value !== null && canEditPrice.value) {
    props.formData.fraction_sale_price = suggestedFractionPrice.value;
  }
};

const isFieldEnabled = (fieldKey) => {
  const fields = brandingStore.settings?.product_form_fields;
  if (!fields || !Array.isArray(fields) || fields.length === 0) return true;
  return fields.includes(fieldKey);
};

const lotHeaders = computed(() => {
  const headers = [
    { title: "Nº DE LOTE", key: "lot_number", sortable: false },
    { title: "CANTIDAD", key: "quantity", sortable: false },
  ];

  if (showExpirations.value) {
    headers.push({ title: "FECHA EXPIRACIÓN", key: "expiration_date", sortable: false });
  }

  if (showLocations.value) {
    headers.push({ title: "UBICACIÓN", key: "location", sortable: false });
  }

  return headers;
});

// Sincronizar purchase_cost en segundo plano cuando cambie unit_cost o units_per_inner_pack
watch(
  [() => props.formData.unit_cost, () => props.formData.units_per_inner_pack],
  ([uCostVal, innerVal]) => {
    if (!isRestaurant.value && !isPharmacy.value && !isMiniMarket.value) return;
    const uCost = parseFloat(uCostVal) || 0;
    const inner = parseFloat(innerVal) || 1;
    props.formData.purchase_cost = uCost > 0 ? parseFloat((uCost * inner).toFixed(4)) : null;
  },
  { immediate: true }
);

const recipeUnitCost = computed(() => {
  const uCost = parseFloat(props.formData.unit_cost) || 0;
  const pres = parseFloat(props.formData.presentation) || 1;
  return pres > 0 ? (uCost / pres) : uCost;
});

// Selector Solo Insumo / Venta Directa (restaurante)
const pricingMode = computed(() => (props.formData.no_pvp ? 'supply' : 'sale'));
const onPricingModeChange = (mode) => {
  if (!mode) return;
  props.formData.no_pvp = mode === 'supply';
};

// Costo en receta visible solo si el contenido difiere de 1 und (evita repetir el mismo valor)
const showRecipeCost = computed(() => canViewCost.value && (canEditPrice.value || !props.isNewProduct) && isRestaurant.value && Number(props.formData.presentation) > 1);

// Referencia discreta de compra al mayor (solo lectura)
const showPurchaseRef = computed(() => {
  return canViewCost.value && (canEditPrice.value || !props.isNewProduct) && (isRestaurant.value || isMiniMarket.value) && Number(props.formData.units_per_inner_pack) > 1 && Number(props.formData.unit_cost) > 0;
});
const purchaseRefCost = computed(() => {
  return ((Number(props.formData.unit_cost) || 0) * (Number(props.formData.units_per_inner_pack) || 1)).toFixed(2);
});

// Cálculo de margen en vivo sobre PVP (oculto en insumos NO PVP o sin permisos)
const liveMargin = computed(() => {
  if (props.formData.no_pvp) return null;
  if (!canViewCost.value || !canViewPrice.value) return null;
  const salePrice = Number(props.formData.sale_price);
  if (!Number.isFinite(salePrice) || salePrice <= 0) return null;

  const unitCost = Number(props.formData.unit_cost) || 0;
  const profit = salePrice - unitCost;
  const marginPct = (profit / salePrice) * 100;

  return {
    profit,
    marginPct,
    isLossOrZero: salePrice <= unitCost,
  };
});

watch(
  () => props.formData.no_pvp,
  (val) => {
    if (val) {
      props.formData.sale_price = 0;
      props.formData.is_active = false;
    }
  }
);
</script>

<template>
  <!-- Modo compacto lado a lado para Restaurante (Tab 0, md=6) -->
  <VCard
    v-if="isRestaurant && compactPricing && showPricingAndStock"
    variant="flat"
    class="pa-3 bg-surface rounded-lg border h-100 d-flex flex-column justify-space-between gap-2"
  >
    <div class="d-flex flex-column gap-2">
      <!-- Cabecera en 1 sola línea: título a la izquierda + toggle Insumo / P.V.P. a la derecha -->
      <div class="d-flex align-center justify-space-between gap-2 flex-wrap">
        <span class="text-subtitle-2 font-weight-bold text-high-emphasis">
          {{ isNewProduct ? 'Precios, Costos y Stock' : 'Precios y Costos' }}
        </span>
        <VBtnToggle
          v-if="canEditPrice || !isNewProduct"
          :model-value="pricingMode"
          mandatory
          density="compact"
          color="primary"
          variant="text"
          class="segmented-toggle rounded-lg bg-grey-lighten-4 pa-1"
          :disabled="!canEditPrice"
          @update:model-value="onPricingModeChange"
        >
          <VBtn value="supply" size="small" variant="text" class="font-weight-bold text-none">Insumo</VBtn>
          <VBtn value="sale" size="small" variant="text" class="font-weight-bold text-none">P.V.P.</VBtn>
        </VBtnToggle>
      </div>

      <VAlert
        v-if="isNewProduct && !canEditPrice"
        type="info"
        variant="tonal"
        density="compact"
        icon="tabler-info-circle"
        class="rounded-lg"
      >
        No tienes permiso para asignar precios o costos. El producto se creará pendiente de precio.
      </VAlert>

      <VRow dense class="align-center">
        <!-- Costo por unidad de almacén -->
        <VCol
          v-if="canViewCost && (canEditPrice || !isNewProduct) && isFieldEnabled('unit_cost')"
          :cols="formData.no_pvp ? 12 : 6"
        >
          <VTextField
            v-model="formData.unit_cost"
            :label="`Costo por ${formData.pack_unit_name || 'Unidad'}`"
            type="number"
            step="any"
            prefix="$"
            variant="outlined"
            density="compact"
            :readonly="!canEditPrice"
            :error-messages="formErrors.unit_cost"
            class="rounded-lg font-weight-bold"
            hide-details="auto"
          />
        </VCol>

        <!-- Precio de Venta (solo P.V.P.) -->
        <VCol
          v-if="(canEditPrice || (!isNewProduct && canViewPrice)) && isFieldEnabled('sale_price') && !formData.no_pvp"
          cols="6"
        >
          <VTextField
            v-model="formData.sale_price"
            label="Precio de Venta"
            type="number"
            step="any"
            prefix="$"
            variant="outlined"
            density="compact"
            :readonly="!canEditPrice"
            :error-messages="formErrors.sale_price"
            class="rounded-lg font-weight-bold"
            hide-details="auto"
          />
        </VCol>

        <!-- Stock Inicial (al crear) -->
        <VCol v-if="isNewProduct && isFieldEnabled('stock')" cols="8" sm="7">
          <VTextField
            v-model="formData.initial_stock"
            :label="`Stock Inicial (${formData.pack_unit_name || 'paq.'})`"
            type="number"
            step="any"
            :suffix="formData.pack_unit_name || 'paq.'"
            variant="outlined"
            density="compact"
            :disabled="!canEdit"
            :error-messages="formErrors.initial_stock"
            class="rounded-lg font-weight-bold"
            hide-details="auto"
          />
        </VCol>

        <!-- Switch IVA compacto integrado -->
        <VCol v-if="canEditPrice || !isNewProduct" cols="auto" class="d-flex align-center">
          <VSwitch
            v-model="formData.iva"
            label="IVA"
            :true-value="1"
            :false-value="0"
            :disabled="!canEditPrice"
            color="success"
            density="compact"
            hide-details
            class="font-weight-bold"
          />
        </VCol>

        <!-- Lote Inicial y Vencimiento Opcional (solo al crear con stock > 0) -->
        <template v-if="isNewProduct && isFieldEnabled('stock') && Number(formData.initial_stock) > 0">
          <VCol cols="12" :sm="showExpirations ? 6 : 12">
            <VTextField
              v-model="formData.initial_lot_number"
              label="N° Lote Inicial — opcional"
              placeholder="Ej: LOTE-001"
              variant="outlined"
              density="compact"
              :disabled="!canEdit"
              :error-messages="formErrors.initial_lot_number"
              prepend-inner-icon="tabler-tag"
              class="rounded-lg font-weight-bold"
              hide-details="auto"
            />
          </VCol>
          <VCol v-if="showExpirations" cols="12" sm="6">
            <VTextField
              v-model="formData.initial_expiration_date"
              label="Vencimiento — opcional"
              type="date"
              variant="outlined"
              density="compact"
              :disabled="!canEdit"
              :error-messages="formErrors.initial_expiration_date"
              class="rounded-lg font-weight-bold"
              hide-details="auto"
            />
          </VCol>
        </template>
      </VRow>
    </div>

    <!-- Pie compacto: Costo en receta / Ref. compra a la izquierda y chip de Margen a la derecha -->
    <div
      v-if="showRecipeCost || showPurchaseRef || liveMargin"
      class="pt-2 border-t d-flex align-center justify-space-between flex-wrap gap-2 text-caption"
    >
      <div class="d-flex align-center flex-wrap gap-2 text-medium-emphasis">
        <span v-if="showRecipeCost" class="d-flex align-center gap-1">
          <VIcon icon="tabler-calculator" size="15" color="success" />
          Costo en receta:
          <strong class="text-success">${{ recipeUnitCost.toFixed(4) }}</strong> / {{ formData.unit_of_measure || 'und' }}
        </span>
        <span v-if="showPurchaseRef" class="d-flex align-center gap-1">
          <VIcon icon="tabler-package" size="15" color="primary" />
          Ref. compra:
          <strong>${{ purchaseRefCost }}</strong> / {{ formData.purchase_unit_name || 'Caja' }} (x{{ formData.units_per_inner_pack }})
        </span>
      </div>

      <VChip
        v-if="liveMargin"
        size="x-small"
        :color="liveMargin.isLossOrZero ? 'error' : 'success'"
        variant="tonal"
        class="font-weight-bold ms-auto"
      >
        Margen {{ liveMargin.marginPct.toFixed(1) }}% | ${{ liveMargin.profit.toFixed(2) }}
      </VChip>
    </div>
  </VCard>

  <div v-else :class="[xs ? 'gap-4' : 'gap-6', 'd-flex flex-column']">
    <div v-if="showSwitches || showPricingAndStock" class="d-flex flex-column gap-3">
      <div class="d-flex align-center justify-space-between flex-wrap gap-2">
        <div class="d-flex align-center">
          <span class="text-subtitle-2 font-weight-semibold text-high-emphasis">
            {{ isSaasAdmin ? 'Configuración del plan y precios' : ((compactPricing && showPricingAndStock) ? (isRestaurant ? (isNewProduct ? 'Precios, costos y stock inicial' : 'Precios y costos') : (isNewProduct ? 'Precios, margen y stock inicial' : 'Precios y margen')) : (showSwitches && !showPricingAndStock ? (isRestaurant ? 'Control, umbrales y reglas' : (isMiniMarket ? 'Control y reglas de inventario' : (isSportsRental ? 'Control y reglas' : 'Control y reglas farmacéuticas'))) : 'Configuración logística')) }}
          </span>
        </div>

        <!-- Selector Solo Insumo / Venta Directa en el encabezado de Precios (Restaurante) -->
        <VBtnToggle
          v-if="showPricingAndStock && isRestaurant && (canEditPrice || !isNewProduct)"
          :model-value="pricingMode"
          mandatory
          divided
          density="compact"
          color="primary"
          variant="outlined"
          class="rounded-lg"
          :disabled="!canEditPrice"
          @update:model-value="onPricingModeChange"
        >
          <VBtn value="supply" size="small" class="font-weight-bold text-none">Solo Insumo (Sin P.V.P.)</VBtn>
          <VBtn value="sale" size="small" class="font-weight-bold text-none">Venta Directa (P.V.P.)</VBtn>
        </VBtnToggle>
      </div>

      <VCard
        variant="flat"
        :class="[xs ? 'pa-3' : 'pa-5', 'bg-surface rounded-xl border shadow-sm']"
      >
        <VRow dense>
          <VCol v-if="showSwitches" cols="12">
            <VRow dense class="mb-1">
              <VCol
                v-if="!compactPricing && (canEditPrice || !isNewProduct)"
                cols="12"
                sm="6"
                md="4"
              >
                <div class="switch-tile d-flex align-center px-3 py-2 rounded-lg border bg-surface h-100">
                  <VSwitch
                    v-model="formData.iva"
                    label="IVA"
                    :true-value="1"
                    :false-value="0"
                    :disabled="!canEditPrice"
                    color="success"
                    density="compact"
                    hide-details
                    class="font-weight-medium w-100"
                  />
                </div>
              </VCol>

              <VCol
                v-if="!isRestaurant && !isMiniMarket && !isSportsRental && !isSaasAdmin"
                cols="12"
                sm="6"
                md="4"
              >
                <div class="switch-tile d-flex align-center px-3 py-2 rounded-lg border bg-surface h-100">
                  <VSwitch
                    v-model="formData.is_novaventa"
                    label="Novaventa"
                    :true-value="1"
                    :false-value="0"
                    :disabled="!canEdit"
                    color="primary"
                    density="compact"
                    hide-details
                    class="font-weight-medium w-100"
                  />
                </div>
              </VCol>

              <VCol
                v-if="!isRestaurant && !isMiniMarket && !isSportsRental && !isSaasAdmin && isFieldEnabled('psychotropic')"
                cols="12"
                sm="6"
                md="4"
              >
                <div class="switch-tile d-flex align-center px-3 py-2 rounded-lg border bg-surface h-100">
                  <VSwitch
                    v-model="formData.psychotropic"
                    label="Psicotrópico"
                    :true-value="1"
                    :false-value="0"
                    :disabled="!canEdit"
                    color="warning"
                    density="compact"
                    hide-details
                    class="font-weight-medium w-100"
                  />
                </div>
              </VCol>

              <VCol
                v-if="(isPharmacy || isRestaurant || isMiniMarket) && isFieldEnabled('requires_cold_chain')"
                cols="12"
                sm="6"
                md="4"
              >
                <div class="switch-tile d-flex align-center px-3 py-2 rounded-lg border bg-surface h-100">
                  <VSwitch
                    v-model="formData.requires_cold_chain"
                    :label="isRestaurant ? 'Refrigerado / congelado' : (isMiniMarket ? 'Refrigerado / nevera' : 'Cadena de frío')"
                    :true-value="1"
                    :false-value="0"
                    :disabled="!canEdit"
                    color="primary"
                    density="compact"
                    hide-details
                    class="font-weight-medium w-100"
                  />
                </div>
              </VCol>

              <VCol
                v-if="!isRestaurant && !isMiniMarket && !isSportsRental && !isSaasAdmin"
                cols="12"
                sm="6"
                md="4"
              >
                <div class="switch-tile d-flex align-center px-3 py-2 rounded-lg border bg-surface h-100">
                  <VSwitch
                    v-model="formData.is_colombian_origin"
                    label="COL"
                    :true-value="1"
                    :false-value="0"
                    :disabled="!canEdit"
                    color="primary"
                    density="compact"
                    hide-details
                    class="font-weight-medium w-100"
                  />
                </div>
              </VCol>

              <VCol
                v-if="!isRestaurant && !isMiniMarket && !isSportsRental && !isSaasAdmin"
                cols="12"
                sm="6"
                md="4"
              >
                <div class="switch-tile d-flex align-center px-3 py-2 rounded-lg border bg-surface h-100">
                  <VSwitch
                    v-model="formData.is_scarce"
                    label="Redundante"
                    :true-value="1"
                    :false-value="0"
                    :disabled="!canEdit"
                    color="error"
                    density="compact"
                    hide-details
                    class="font-weight-medium w-100"
                  />
                </div>
              </VCol>

              <VCol
                v-if="!isRestaurant && !isMiniMarket && !isSportsRental && !isSaasAdmin"
                cols="12"
                sm="6"
                md="4"
              >
                <div class="switch-tile d-flex align-center px-3 py-2 rounded-lg border bg-surface h-100">
                  <VSwitch
                    v-model="formData.is_unified_group"
                    label="Unificado"
                    :true-value="1"
                    :false-value="0"
                    :disabled="!canEdit"
                    color="primary"
                    density="compact"
                    hide-details
                    class="font-weight-medium w-100"
                  />
                </div>
              </VCol>

              <VCol
                v-if="!isRestaurant && !isMiniMarket && !isSportsRental && !isSaasAdmin"
                cols="12"
                sm="6"
                md="4"
              >
                <div class="switch-tile d-flex align-center px-3 py-2 rounded-lg border bg-surface h-100">
                  <VSwitch
                    v-model="formData.is_chronic"
                    label="Crónico"
                    :true-value="1"
                    :false-value="0"
                    :disabled="!canEdit"
                    color="primary"
                    density="compact"
                    hide-details
                    class="font-weight-medium w-100"
                  />
                </div>
              </VCol>

              <VCol
                v-if="!isRestaurant && !isMiniMarket && !isSportsRental && !isSaasAdmin && isFieldEnabled('exclude_from_promotions')"
                cols="12"
                sm="6"
                md="4"
              >
                <div class="switch-tile d-flex align-center px-3 py-2 rounded-lg border bg-surface h-100">
                  <VSwitch
                    v-model="formData.exclude_from_promotions"
                    label="Excluir de promos"
                    :true-value="1"
                    :false-value="0"
                    :disabled="!canEdit"
                    color="warning"
                    density="compact"
                    hide-details
                    class="font-weight-medium w-100"
                  />
                </div>
              </VCol>
            </VRow>
          </VCol>

          <!-- Días de Duración del Tratamiento Crónico -->
          <VCol v-if="showSwitches && formData.is_chronic" cols="12" md="6" class="mt-2 mb-2">
            <VTextField v-model="formData.treatment_duration_days" label="Días de tratamiento por unidad"
              type="number"
              variant="outlined"
              density="comfortable"
              :disabled="!canEdit"
              prepend-inner-icon="tabler-calendar-time"
              :error-messages="formErrors.treatment_duration_days"
              class="rounded-lg font-weight-black"
              hide-details="auto"
            />
          </VCol>

          <!-- Umbrales de Stock y Venta Fraccionada -->
          <template v-if="showSwitches && (isPharmacy || isRestaurant || isMiniMarket || isSportsRental)">
            <VCol cols="12" class="mt-3">
              <div class="pa-3 bg-light rounded-xl border-dashed-2">
                <div class="d-flex align-center gap-2 mb-3">
                  <VIcon icon="tabler-adjustments-horizontal" size="18" color="primary" />
                  <span class="text-caption font-weight-black text-high-emphasis uppercase letter-spacing-1">
                    Umbrales de Reposición de Stock
                  </span>
                </div>
                <VRow dense>
                  <VCol cols="12" sm="4">
                    <VTextField
                      v-model="formData.min_stock"
                      label="Stock Mínimo"
                      type="number"
                      step="any"
                      min="0"
                      :suffix="isRestaurant ? (formData.pack_unit_name || 'paq.') : undefined"
                      variant="outlined"
                      density="compact"
                      :disabled="!canEdit"
                      :error-messages="formErrors.min_stock"
                      class="bg-surface rounded-lg font-weight-bold"
                      hide-details="auto"
                    />
                  </VCol>
                  <VCol cols="12" sm="4">
                    <VTextField
                      v-model="formData.reorder_point"
                      label="Punto de Reorden"
                      type="number"
                      step="any"
                      min="0"
                      :suffix="isRestaurant ? (formData.pack_unit_name || 'paq.') : undefined"
                      variant="outlined"
                      density="compact"
                      :disabled="!canEdit"
                      :error-messages="formErrors.reorder_point"
                      class="bg-surface rounded-lg font-weight-bold"
                      hide-details="auto"
                    />
                  </VCol>
                  <VCol cols="12" sm="4">
                    <VTextField
                      v-model="formData.max_stock"
                      label="Stock Máximo"
                      type="number"
                      step="any"
                      min="0"
                      :suffix="isRestaurant ? (formData.pack_unit_name || 'paq.') : undefined"
                      variant="outlined"
                      density="compact"
                      :disabled="!canEdit"
                      :error-messages="formErrors.max_stock"
                      class="bg-surface rounded-lg font-weight-bold"
                      hide-details="auto"
                    />
                  </VCol>
                </VRow>
              </div>
            </VCol>

            <VCol v-if="isPharmacy" cols="12" class="mt-2">
              <div class="pa-3 bg-light rounded-xl border-dashed-2 d-flex flex-column gap-3">
                <div class="d-flex align-center justify-space-between flex-wrap gap-2">
                  <div class="d-flex align-center gap-2">
                    <VIcon icon="tabler-packages" size="18" color="primary" />
                    <span class="text-caption font-weight-black text-high-emphasis uppercase letter-spacing-1">
                      Empaque de Compra, Stock Base y Venta Fraccionada
                    </span>
                  </div>
                  <VChip
                    v-if="unitChainSummary"
                    size="x-small"
                    color="info"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    {{ unitChainSummary }}
                  </VChip>
                </div>

                <!-- Nivel 1: Empaque de compra (entrada → unidad base) -->
                <div>
                  <VSwitch
                    :model-value="buysInBulk"
                    label="Compra por caja, bulto o paquete"
                    :disabled="!canEdit"
                    color="primary"
                    density="compact"
                    hide-details
                    class="font-weight-black"
                    @update:model-value="onBulkToggle"
                  />
                  <VRow v-if="buysInBulk" dense class="mt-2">
                    <VCol cols="12" sm="6">
                      <VCombobox
                        v-model="formData.purchase_unit_name"
                        :items="purchaseUnitSuggestions"
                        label="Empaque de compra"
                        placeholder="Ej: Bulto, Caja, Paquete"
                        variant="outlined"
                        density="compact"
                        :disabled="!canEdit"
                        :error-messages="formErrors.purchase_unit_name"
                        class="bg-surface rounded-lg font-weight-bold"
                        hide-details="auto"
                      />
                    </VCol>
                    <VCol cols="12" sm="6">
                      <VTextField
                        v-model.number="formData.units_per_inner_pack"
                        label="Unidades base que trae"
                        type="number"
                        step="any"
                        min="2"
                        variant="outlined"
                        density="compact"
                        :disabled="!canEdit"
                        :error-messages="formErrors.units_per_inner_pack"
                        class="bg-surface rounded-lg font-weight-bold"
                        hide-details="auto"
                      />
                    </VCol>
                  </VRow>
                </div>

                <VDivider />

                <!-- Nivel 3: Venta fraccionada (unidad base → fracción de venta) -->
                <div>
                  <VSwitch
                    v-model="formData.allow_fractional_sale"
                    label="Permitir venta fraccionada / por blíster"
                    :true-value="1"
                    :false-value="0"
                    :disabled="!canEdit"
                    color="primary"
                    density="compact"
                    hide-details
                    class="font-weight-black"
                  />

                  <VRow v-if="formData.allow_fractional_sale" dense class="mt-2">
                    <VCol cols="12" sm="4">
                      <VCombobox
                        v-model="formData.fraction_unit_name"
                        :items="fractionUnitSuggestions"
                        label="Unidad de fracción"
                        placeholder="Ej: Blíster, Sobre"
                        variant="outlined"
                        density="compact"
                        :disabled="!canEdit"
                        :error-messages="formErrors.fraction_unit_name"
                        class="bg-surface rounded-lg font-weight-bold"
                        hide-details="auto"
                      />
                    </VCol>
                    <VCol cols="12" sm="4">
                      <VTextField
                        v-model.number="formData.fractions_per_box"
                        label="Fracciones por unidad base"
                        type="number"
                        min="2"
                        max="1000"
                        variant="outlined"
                        density="compact"
                        :disabled="!canEdit"
                        :error-messages="formErrors.fractions_per_box"
                        class="bg-surface rounded-lg font-weight-bold"
                        hide-details="auto"
                      />
                    </VCol>
                    <VCol cols="12" sm="4">
                      <VTextField
                        v-model="formData.fraction_sale_price"
                        label="Precio por fracción"
                        type="number"
                        step="any"
                        min="0"
                        prefix="$"
                        variant="outlined"
                        density="compact"
                        :readonly="!canEditPrice"
                        :error-messages="formErrors.fraction_sale_price"
                        :hint="suggestedFractionPrice !== null ? `Sugerido: $${suggestedFractionPrice}` : undefined"
                        :persistent-hint="suggestedFractionPrice !== null"
                        class="bg-surface rounded-lg font-weight-bold"
                        hide-details="auto"
                      >
                        <template v-if="suggestedFractionPrice !== null && canEditPrice" #append-inner>
                          <VBtn
                            icon="tabler-wand"
                            variant="text"
                            size="x-small"
                            color="primary"
                            title="Aplicar precio sugerido"
                            @click="applySuggestedFractionPrice"
                          />
                        </template>
                      </VTextField>
                    </VCol>
                  </VRow>
                </div>

                <span class="text-caption text-medium-emphasis">
                  El inventario y los lotes siempre se controlan en la <strong>unidad base</strong>.
                </span>
              </div>
            </VCol>
          </template>

          <template v-if="showPricingAndStock">
            <VCol v-if="isNewProduct && !canEditPrice" cols="12" class="mt-2">
              <VAlert type="info" variant="tonal" density="compact" icon="tabler-info-circle" class="rounded-lg">
                {{ isSaasAdmin ? 'No tienes permiso para asignar precios o costos. El plan se creará pendiente de precio en Registros Incompletos.' : 'No tienes permiso para asignar precios o costos. El producto se creará pendiente de precio en Productos Incompletos.' }}
              </VAlert>
            </VCol>

            <!-- IVA inline en bloque compacto (Farmacia / Restaurante Tab 0) -->
            <VCol v-if="compactPricing && (canEditPrice || !isNewProduct)" cols="12" sm="4" md="2" class="mt-2 d-flex align-center">
              <VSwitch
                v-model="formData.iva"
                label="IVA"
                :true-value="1"
                :false-value="0"
                :disabled="!canEditPrice"
                color="success"
                density="compact"
                hide-details
                class="font-weight-black"
              />
            </VCol>

            <!-- Costo de Compra Estándar (único input conectado a unit_cost) -->
            <template v-if="canViewCost && (canEditPrice || !isNewProduct)">
              <VCol v-if="isFieldEnabled('unit_cost')" cols="12" :md="compactPricing ? (isNewProduct ? 3 : (formData.no_pvp ? 10 : 5)) : (isNewProduct ? 4 : 6)" :class="compactPricing ? 'mt-2' : 'mt-4'">
                <VTextField
                  v-model="formData.unit_cost"
                  :label="isRestaurant ? `Costo por ${formData.pack_unit_name || 'Unidad'}` : 'Costo de Compra'"
                  type="number"
                  step="any"
                  prefix="$"
                  variant="outlined"
                  density="comfortable"
                  :readonly="!canEditPrice"
                  :error-messages="formErrors.unit_cost"
                  class="rounded-lg font-weight-black"
                  hide-details="auto"
                />
              </VCol>
            </template>

            <!-- Precio de Venta -->
            <VCol v-if="(canEditPrice || (!isNewProduct && canViewPrice)) && isFieldEnabled('sale_price') && !formData.no_pvp" cols="12" :md="compactPricing ? (isNewProduct ? 3 : 5) : (isNewProduct ? 4 : 6)" :class="compactPricing ? 'mt-2' : 'mt-4'">
              <VTextField v-model="formData.sale_price" label="Precio de Venta"
                type="number"
                step="any"
                prefix="$"
                variant="outlined"
                density="comfortable"
                :readonly="!canEditPrice"
                :error-messages="formErrors.sale_price"
                class="rounded-lg font-weight-black"
                hide-details="auto"
              />
            </VCol>

            <!-- Stock Inicial -->
            <VCol v-if="isNewProduct && isFieldEnabled('stock')" cols="12" :md="compactPricing ? (formData.no_pvp ? 7 : 4) : 4" :class="compactPricing ? 'mt-2' : 'mt-4'">
              <VTextField v-model="formData.initial_stock"
                :label="isRestaurant && Number(formData.presentation) > 0 ? `Stock Inicial (${formData.pack_unit_name || 'paq.'})` : 'Stock Inicial'"
                type="number"
                step="any"
                :suffix="isRestaurant ? (formData.pack_unit_name || 'paq.') : undefined"
                variant="outlined"
                density="comfortable"
                :disabled="!canEdit"
                :error-messages="formErrors.initial_stock"
                class="rounded-lg font-weight-black"
                :hint="isRestaurant && Number(formData.presentation) > 0 ? `En ${formData.pack_unit_name || 'paq.'} (${formData.presentation} ${formData.unit_of_measure || ''} c/u)` : undefined"
                :persistent-hint="Boolean(isRestaurant && Number(formData.presentation) > 0)"
                hide-details="auto"
              />
            </VCol>

            <!-- Lote Inicial y Vencimiento Opcional (solo al crear con stock > 0 y lotes habilitados) -->
            <template v-if="isNewProduct && isFieldEnabled('stock') && Number(formData.initial_stock) > 0 && brandingStore.settings?.enable_lots !== false">
              <VCol cols="12" :md="showExpirations ? 6 : 12" class="mt-2">
                <VTextField
                  v-model="formData.initial_lot_number"
                  label="N° Lote Inicial — opcional"
                  placeholder="Ej: LOTE-001 (si se omite: LOTE-INICIAL)"
                  variant="outlined"
                  density="comfortable"
                  :disabled="!canEdit"
                  :error-messages="formErrors.initial_lot_number"
                  prepend-inner-icon="tabler-tag"
                  class="rounded-lg font-weight-black"
                  hide-details="auto"
                />
              </VCol>
              <VCol v-if="showExpirations" cols="12" md="6" class="mt-2">
                <VTextField
                  v-model="formData.initial_expiration_date"
                  label="Vencimiento — opcional"
                  type="date"
                  variant="outlined"
                  density="comfortable"
                  :disabled="!canEdit"
                  :error-messages="formErrors.initial_expiration_date"
                  class="rounded-lg font-weight-black"
                  hide-details="auto"
                />
              </VCol>
            </template>

            <!-- Barra única: Margen / Utilidad (izquierda), Costo en receta y Ref. compra (derecha) -->
            <VCol v-if="liveMargin || showRecipeCost || showPurchaseRef" cols="12" class="pt-2">
              <div
                :class="[
                  'd-flex align-center justify-space-between flex-wrap gap-2 px-3 py-2 rounded-lg text-caption font-weight-bold',
                  liveMargin ? (liveMargin.isLossOrZero ? 'bg-error-lighten' : 'bg-success-lighten') : 'bg-light border',
                ]"
              >
                <span v-if="liveMargin" :class="['d-flex align-center gap-1 flex-wrap', liveMargin.isLossOrZero ? 'text-error' : 'text-success']">
                  <VIcon :icon="liveMargin.isLossOrZero ? 'tabler-alert-triangle' : 'tabler-chart-line'" size="16" />
                  {{ isMiniMarket ? 'Margen bruto:' : 'Margen:' }} <strong>{{ liveMargin.marginPct.toFixed(1) }}%</strong>
                  <span class="mx-1">|</span>
                  {{ isMiniMarket ? 'Utilidad bruta:' : 'Utilidad:' }} <strong>${{ liveMargin.profit.toFixed(2) }}</strong>
                  <span v-if="isMiniMarket && !liveMargin.isLossOrZero" class="text-medium-emphasis font-weight-medium ms-1">
                    (sin TAX USA, envío, embalaje ni gastos)
                  </span>
                  <span v-if="liveMargin.isLossOrZero" class="font-weight-black uppercase ms-2">
                    Atención: precio menor o igual al costo
                  </span>
                </span>
                <div v-if="showRecipeCost || showPurchaseRef" class="d-flex align-center flex-wrap gap-3 text-medium-emphasis ms-auto">
                  <span v-if="showRecipeCost" class="d-flex align-center gap-1">
                    <VIcon icon="tabler-calculator" size="16" color="success" />
                    Costo en receta:
                    <strong class="text-success">${{ recipeUnitCost.toFixed(4) }}</strong> / {{ formData.unit_of_measure || 'und' }}
                  </span>
                  <span v-if="showPurchaseRef" class="d-flex align-center gap-1">
                    <VIcon icon="tabler-package" size="16" color="primary" />
                    Ref. compra:
                    <strong>${{ purchaseRefCost }}</strong> / {{ formData.purchase_unit_name || 'Caja' }} (x{{ formData.units_per_inner_pack }})
                  </span>
                </div>
              </div>
            </VCol>          </template>
        </VRow>
      </VCard>
    </div>

    <!-- Lotes y Ubicación -->
    <div
      v-if="showLots && !isNewProduct && formData.lots?.length > 0 && brandingStore.settings?.enable_lots !== false"
      class="d-flex flex-column gap-3"
    >
      <div class="d-flex align-center justify-space-between mb-0">
        <div class="d-flex align-center gap-2">
          <div class="header-indicator secondary shadow-sm" />
          <span class="text-subtitle-2 font-weight-black text-high-emphasis uppercase letter-spacing-1">
            {{ showLocations ? 'Lotes y Ubicación' : 'Lotes Activos' }}
          </span>
        </div>
        <VChip
          size="x-small"
          color="secondary"
          variant="flat"
          class="font-weight-black rounded-lg px-3 shadow-sm"
        >
          {{ formData.lots.length }} LOTES ACTIVOS
        </VChip>
      </div>

      <VCard
        variant="flat"
        class="bg-surface rounded-xl border shadow-sm overflow-hidden"
      >
        <!-- Desktop Table -->
        <div class="d-none d-sm-block">
          <VDataTable
            :headers="lotHeaders"
            :items="formData.lots"
            density="comfortable"
            class="table-standard"
            hide-default-footer
          >
            <template #item.quantity="{ item }">
              <VChip
                size="x-small"
                :color="item.quantity > 0 ? 'success' : 'error'"
                variant="tonal"
                class="font-weight-black px-2 rounded-lg"
              >
                {{ item.quantity }} {{ isRestaurant ? 'PAQ.' : 'UNID.' }}
              </VChip>
            </template>
            <template #item.expiration_date="{ item }">
              <span class="text-caption font-weight-black text-high-emphasis">{{ formatDateSimple(item.expiration_date) }}</span>
            </template>
          </VDataTable>
        </div>

        <!-- Mobile Cards -->
        <div class="d-block d-sm-none pa-3">
          <div class="d-flex flex-column gap-2">
            <VCard
              v-for="item in formData.lots"
              :key="item.id"
              variant="flat"
              class="pa-3 bg-light rounded-xl border"
            >
              <div class="d-flex justify-space-between align-center mb-2">
                <span class="text-xs font-weight-black text-primary uppercase letter-spacing-1">LOTE: {{ item.lot_number }}</span>
                <VChip
                  size="x-small"
                  :color="item.quantity > 0 ? 'success' : 'error'"
                  variant="flat"
                  class="font-weight-black"
                >
                  {{ item.quantity }} <small class="ml-1 font-weight-bold">UNDS</small>
                </VChip>
              </div>
              <div
                v-if="showLocations || showExpirations"
                class="d-flex justify-space-between text-super-xs text-medium-emphasis mt-2 border-t pt-2 opacity-80"
              >
                <span v-if="showLocations" class="d-flex align-center gap-1">
                  <VIcon icon="tabler-map-pin" size="12" color="primary" />
                  {{ item.location || "SIN UBICACIÓN" }}
                </span>
                <span v-if="showExpirations" class="d-flex align-center gap-1">
                  <VIcon icon="tabler-calendar" size="12" color="primary" />
                  {{ formatDateSimple(item.expiration_date) }}
                </span>
              </div>
            </VCard>
          </div>
        </div>
      </VCard>
    </div>
  </div>
</template>

<style scoped>
.header-indicator {
  border-radius: 8px !important;
  block-size: 16px;
  inline-size: 4px;
}
.header-indicator.primary {
  background-color: rgb(var(--v-theme-primary));
}
.header-indicator.secondary {
  background-color: rgb(var(--v-theme-secondary));
}
.border-dashed-2 {
  border: 1px dashed rgba(var(--v-border-color), 0.3) !important;
}
.bg-error-lighten {
  background-color: rgba(var(--v-theme-error), 0.08);
}
.bg-success-lighten {
  background-color: rgba(var(--v-theme-success), 0.08);
}
.segmented-toggle {
  border: none !important;
}
.segmented-toggle :deep(.v-btn) {
  border: none !important;
  border-radius: 6px !important;
  color: rgba(var(--v-theme-on-surface), 0.7);
}
.segmented-toggle :deep(.v-btn--active) {
  background-color: rgb(var(--v-theme-surface)) !important;
  color: rgb(var(--v-theme-primary)) !important;
  box-shadow: 0 1px 2px rgba(0, 0, 0, 0.08) !important;
}
.scale-90 {
  transform: scale(0.9);
  transform-origin: left center;
}
.letter-spacing-1 {
  letter-spacing: 1px !important;
}
.uppercase {
  text-transform: uppercase;
}
.text-super-xs {
  font-size: 0.65rem !important;
  line-height: normal;
}
</style>
