<script setup>
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { ref, watch, computed } from "vue";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { formatCurrency as formatRawCurrency, formatAmountOnly } from "@/utils/currencyFormatter";

const props = defineProps({
  dialog: { type: Boolean, required: true },
  product: { type: Object, required: true },
  settings: { type: Object, default: () => ({}) },
});

const emit = defineEmits(["refresh", "close-modal", "productUpdated"]);

const percentage = ref(0);
const inputTargetPrice = ref("");
const isInputFocused = ref(false);
const useDesignatedPrice = ref(false);
const designatedUsd = ref(0);
const designatedCop = ref(null);
const includeIvaInTargetPrice = ref(false);
const shippingCost = ref(0);
const packagingCost = ref(0);
const expenseMargin = ref(0);
const profitMargin = ref(0);
const taxUsa = ref(0);
const loading = ref(false);

const brandingStore = useBrandingStore();
const isRestaurant = computed(() => brandingStore.isRestaurant);
const priceDecimals = computed(() => (isRestaurant.value ? 4 : 2));
const isTaxable = computed(() => props.product.iva == 1 || props.product.iva === true);
const IVA_MULTIPLIER = 1.16;

const isMinimarket = computed(() => {
  return brandingStore.settings?.business_type === "minimarket" || props.settings?.profitability_calculation_type === "compound";
});

// Moneda activa del sistema y tasa de conversión vigente
const defaultCurrency = computed(() => brandingStore.settings?.default_currency || "USD");

const activeExchangeRate = computed(() => {
  const currency = defaultCurrency.value;
  if (currency === "USD") return 1;

  const rates = Array.isArray(brandingStore.exchangeRates) ? brandingStore.exchangeRates : [];

  if (currency === "COP") {
    const copObj =
      rates.find((r) => r && r.currency_code === "COP") ||
      rates.find((r) => r && r.currency_code === "COPC");
    return Number(copObj?.rate || 4000);
  }

  if (currency === "BS" || currency === "Bs") {
    const bsObj = rates.find((r) => r && r.currency_code === "BS");
    return Number(bsObj?.rate || 1);
  }

  return 1;
});

const currencySuffix = computed(() => {
  if (defaultCurrency.value === "COP") return "COP";
  if (defaultCurrency.value === "BS" || defaultCurrency.value === "Bs") return "Bs";
  return "USD";
});

const currencyPrefix = computed(() => {
  if (defaultCurrency.value === "USD") return "$";
  return "";
});

// Formatea montos USD a la moneda activa respetando precios designados en COP y costos exactos
const formatDisplayCurrency = (usdAmount, { isCost = false, fixedCop = null } = {}) => {
  const numUsd = Number(usdAmount || 0);
  const currency = defaultCurrency.value;

  if (currency === "USD") {
    return `$${numUsd.toFixed(priceDecimals.value)} USD`;
  }

  const rate = activeExchangeRate.value || 1;

  if (currency === "COP") {
    if (!isCost && fixedCop !== null && fixedCop !== undefined && Number(fixedCop) > 0) {
      return formatRawCurrency(Math.round(Number(fixedCop)), "COP");
    }

    const rawCop = numUsd * rate;
    const cleanInt = Math.round(rawCop);

    if (isCost) {
      return formatRawCurrency(cleanInt, "COP");
    }

    if (rawCop > 0 && rawCop < 100) {
      return formatRawCurrency(cleanInt, "COP");
    }

    const rounded = cleanInt % 100 === 0 ? cleanInt : Math.ceil(cleanInt / 100) * 100;
    return formatRawCurrency(rounded, "COP");
  }

  if (currency === "BS" || currency === "Bs") {
    return formatRawCurrency(numUsd * rate, "BS");
  }

  return formatRawCurrency(numUsd, currency);
};

// Precio base en USD calculado según margen
const marginCalculatedUsd = computed(() => {
  const cost = Number(props.product.unit_cost || 0);
  const roundUp = !!(brandingStore.settings?.round_usd_up || props.settings?.round_usd_up);
  const decimals = priceDecimals.value;
  let price = 0;

  if (isMinimarket.value) {
    const costWithTax = cost * (1 + Number(taxUsa.value) / 100);
    const fixedExpenseAmount = costWithTax * (Number(expenseMargin.value) / 100);
    const profitDenominator = 1 - Number(profitMargin.value) / 100;
    if (profitDenominator <= 0) return Number(decimals === 4 ? 9999.9999 : 9999.99);
    price = (costWithTax + Number(shippingCost.value) + Number(packagingCost.value) + fixedExpenseAmount) / profitDenominator;
  } else {
    price = cost * (1 + Number(percentage.value) / 100);
  }

  return roundUp ? Math.ceil(price) : Number(price.toFixed(decimals));
});

// Precio base efectivo en USD (designado fijo o proyectado por margen)
const effectiveBaseUsd = computed(() => {
  if (useDesignatedPrice.value && designatedUsd.value > 0) {
    return designatedUsd.value;
  }
  return marginCalculatedUsd.value;
});

// Texto principal de PVP Proyectado / Designado en el encabezado financiero
const displayedProjectedFormatted = computed(() => {
  const applyIva = isTaxable.value && includeIvaInTargetPrice.value;

  if (useDesignatedPrice.value) {
    if (defaultCurrency.value === "COP" && designatedCop.value !== null && Number(designatedCop.value) > 0) {
      const copAmount = applyIva ? Math.round(Number(designatedCop.value) * IVA_MULTIPLIER) : Math.round(Number(designatedCop.value));
      return formatRawCurrency(copAmount, "COP");
    }
    const usdAmount = applyIva ? designatedUsd.value * IVA_MULTIPLIER : designatedUsd.value;
    if (defaultCurrency.value === "USD") {
      return `$${usdAmount.toFixed(priceDecimals.value)} USD`;
    }
    return formatRawCurrency(usdAmount * activeExchangeRate.value, defaultCurrency.value);
  }

  const usdVal = applyIva ? marginCalculatedUsd.value * IVA_MULTIPLIER : marginCalculatedUsd.value;
  return formatDisplayCurrency(usdVal);
});

const quickPercentages = [15, 20, 25, 30, 35];

// Convierte un monto USD (o COP fijo) a cadena para mostrar en el campo de Precio Designado
const buildFormattedInputValue = () => {
  const applyIva = isTaxable.value && includeIvaInTargetPrice.value;
  const currency = defaultCurrency.value;
  const rate = activeExchangeRate.value || 1;

  if (useDesignatedPrice.value) {
    if (currency === "COP") {
      const baseCop = designatedCop.value !== null && Number(designatedCop.value) > 0
        ? Math.round(Number(designatedCop.value))
        : Math.round(designatedUsd.value * rate);
      const finalCop = applyIva ? Math.round(baseCop * IVA_MULTIPLIER) : baseCop;
      return formatAmountOnly(finalCop, "COP");
    }
    if (currency === "USD") {
      const finalUsd = applyIva ? designatedUsd.value * IVA_MULTIPLIER : designatedUsd.value;
      return finalUsd.toFixed(priceDecimals.value);
    }
    const finalOther = (applyIva ? designatedUsd.value * IVA_MULTIPLIER : designatedUsd.value) * rate;
    return formatAmountOnly(finalOther, currency);
  }

  const baseUsd = applyIva ? marginCalculatedUsd.value * IVA_MULTIPLIER : marginCalculatedUsd.value;
  if (currency === "COP") {
    const rawCop = baseUsd * rate;
    const cleanInt = Math.round(rawCop);
    const rounded = rawCop > 0 && rawCop >= 100 && cleanInt % 100 !== 0
      ? Math.ceil(cleanInt / 100) * 100
      : cleanInt;
    return formatAmountOnly(rounded, "COP");
  }
  if (currency === "USD") {
    return baseUsd.toFixed(priceDecimals.value);
  }
  return formatAmountOnly(baseUsd * rate, currency);
};

// Sincroniza el campo de precio desde el cálculo por margen (desactiva precio fijo)
const syncTargetPriceFromMargin = () => {
  if (!isInputFocused.value) {
    inputTargetPrice.value = buildFormattedInputValue();
  }
};

// Extrae el valor numérico ingresado soportando separadores de miles '.' o decimales ','
const parsePriceInput = (val) => {
  if (val === null || val === undefined || val === "") return 0;
  let str = String(val).trim();
  str = str.replace(/[A-Za-z$\s]/g, "");

  if (defaultCurrency.value === "COP") {
    const clean = str.replace(/\./g, "").replace(",", ".");
    const num = parseFloat(clean);
    return Number.isFinite(num) ? Math.max(0, num) : 0;
  }

  if (str.includes(".") && str.includes(",")) {
    if (str.lastIndexOf(",") > str.lastIndexOf(".")) {
      str = str.replace(/\./g, "").replace(",", ".");
    } else {
      str = str.replace(/,/g, "");
    }
  } else if (str.includes(",")) {
    str = str.replace(",", ".");
  }

  const num = parseFloat(str);
  return Number.isFinite(num) ? Math.max(0, num) : 0;
};

// Recalcula el porcentaje informativo equivalente según el precio base en USD
const updateInformativeMarginFromUsd = (baseSaleUsd) => {
  const cost = Number(props.product.unit_cost || 0);
  if (isMinimarket.value) {
    if (baseSaleUsd <= 0) return;
    const costWithTax = cost * (1 + Number(taxUsa.value) / 100);
    const fixedExpenseAmount = costWithTax * (Number(expenseMargin.value) / 100);
    const totalBase = costWithTax + Number(shippingCost.value) + Number(packagingCost.value) + fixedExpenseAmount;
    const calculatedMargin = (1 - totalBase / baseSaleUsd) * 100;
    profitMargin.value = Math.max(0, Math.min(99.99, Number(calculatedMargin.toFixed(2))));
    return;
  }

  if (cost <= 0) return;
  const calculatedPercentage = (baseSaleUsd / cost - 1) * 100;
  percentage.value = Math.max(0, Math.min(9999.99, Number(calculatedPercentage.toFixed(2))));
};

// Al enfocar el campo: mostrar número limpio para edición directa igual que en Platos
const onPriceFocus = (e) => {
  isInputFocused.value = true;
  const applyIva = isTaxable.value && includeIvaInTargetPrice.value;
  const currency = defaultCurrency.value;
  const rate = activeExchangeRate.value || 1;

  if (currency === "COP") {
    let rawCop = 0;
    if (useDesignatedPrice.value && designatedCop.value !== null && Number(designatedCop.value) > 0) {
      rawCop = Math.round(Number(designatedCop.value));
    } else {
      const currentUsd = effectiveBaseUsd.value;
      const calcCop = Math.round(currentUsd * rate);
      rawCop = !useDesignatedPrice.value && calcCop >= 100 && calcCop % 100 !== 0
        ? Math.ceil(calcCop / 100) * 100
        : calcCop;
    }
    const finalCop = applyIva ? Math.round(rawCop * IVA_MULTIPLIER) : rawCop;
    inputTargetPrice.value = finalCop > 0 ? String(finalCop) : "";
  } else if (currency === "USD") {
    const usdVal = applyIva ? effectiveBaseUsd.value * IVA_MULTIPLIER : effectiveBaseUsd.value;
    inputTargetPrice.value = usdVal > 0 ? String(Number(usdVal.toFixed(priceDecimals.value))) : "";
  } else {
    const otherVal = (applyIva ? effectiveBaseUsd.value * IVA_MULTIPLIER : effectiveBaseUsd.value) * rate;
    inputTargetPrice.value = otherVal > 0 ? String(Number(otherVal.toFixed(2))) : "";
  }

  setTimeout(() => {
    e?.target?.select?.();
  }, 50);
};

// Mientras escribe en Precio Designado: activar modo Precio Fijo y calcular equivalencias sin redondear en vivo
const onPriceInput = (val) => {
  inputTargetPrice.value = val;
  const numericVal = parsePriceInput(val);

  if (numericVal <= 0) {
    useDesignatedPrice.value = false;
    designatedUsd.value = 0;
    designatedCop.value = null;
    return;
  }

  useDesignatedPrice.value = true;
  const applyIva = isTaxable.value && includeIvaInTargetPrice.value;
  const baseInActiveCurrency = applyIva ? numericVal / IVA_MULTIPLIER : numericVal;
  const rate = activeExchangeRate.value || 1;

  if (defaultCurrency.value === "COP") {
    const exactCop = Math.round(baseInActiveCurrency);
    designatedCop.value = exactCop;
    designatedUsd.value = Number((exactCop / rate).toFixed(4));
  } else if (defaultCurrency.value === "USD") {
    designatedCop.value = null;
    designatedUsd.value = Number(baseInActiveCurrency.toFixed(4));
  } else {
    designatedCop.value = null;
    designatedUsd.value = Number((baseInActiveCurrency / rate).toFixed(4));
  }

  updateInformativeMarginFromUsd(designatedUsd.value);
};

// Al salir del campo: aplicar formato visual conservando el precio designado exacto
const onPriceBlur = () => {
  isInputFocused.value = false;
  const numericVal = parsePriceInput(inputTargetPrice.value);

  if (useDesignatedPrice.value && numericVal > 0) {
    const applyIva = isTaxable.value && includeIvaInTargetPrice.value;
    const baseInActiveCurrency = applyIva ? numericVal / IVA_MULTIPLIER : numericVal;
    const rate = activeExchangeRate.value || 1;

    if (defaultCurrency.value === "COP") {
      const exactCop = Math.round(baseInActiveCurrency);
      designatedCop.value = exactCop;
      designatedUsd.value = Number((exactCop / rate).toFixed(4));
    } else if (defaultCurrency.value === "USD") {
      designatedCop.value = null;
      designatedUsd.value = Number(baseInActiveCurrency.toFixed(4));
    } else {
      designatedCop.value = null;
      designatedUsd.value = Number((baseInActiveCurrency / rate).toFixed(4));
    }
    updateInformativeMarginFromUsd(designatedUsd.value);
  }

  inputTargetPrice.value = buildFormattedInputValue();
};

// Cambia explícitamente a cálculo dinámico por margen limpiando el precio designado fijo
const switchToMarginMode = () => {
  useDesignatedPrice.value = false;
  designatedUsd.value = 0;
  designatedCop.value = null;
  syncTargetPriceFromMargin();
};

const adjustPercentage = (delta) => {
  const current = Number(percentage.value) || 0;
  percentage.value = Math.max(0, Number((current + delta).toFixed(2)));
  switchToMarginMode();
};

const setQuickPercentage = (val) => {
  percentage.value = val;
  switchToMarginMode();
};

const onMarginManualInput = () => {
  switchToMarginMode();
};

const onIncludeIvaToggle = (checked) => {
  includeIvaInTargetPrice.value = !!checked;
  if (useDesignatedPrice.value) {
    inputTargetPrice.value = buildFormattedInputValue();
  } else {
    syncTargetPriceFromMargin();
  }
};

watch(
  () => props.product,
  (val) => {
    if (val) {
      percentage.value = val.percentage || 0;
      shippingCost.value = val.shipping_cost || 0;
      packagingCost.value = val.packaging_cost || 0;
      expenseMargin.value = val.expense_margin || 0;
      profitMargin.value = val.profit_margin || 0;
      taxUsa.value = val.tax_usa || 0;
      includeIvaInTargetPrice.value = false;
      isInputFocused.value = false;

      const hasFixedCop = val.designated_price_cop !== null && val.designated_price_cop !== undefined && Number(val.designated_price_cop) > 0;
      const hasFixedUsd = val.designated_price !== null && val.designated_price !== undefined && Number(val.designated_price) > 0;

      if (hasFixedCop || hasFixedUsd) {
        useDesignatedPrice.value = true;
        const rate = activeExchangeRate.value || 1;
        designatedCop.value = hasFixedCop ? Math.round(Number(val.designated_price_cop)) : null;
        designatedUsd.value = hasFixedUsd
          ? Number(val.designated_price)
          : (hasFixedCop ? Number((Number(val.designated_price_cop) / rate).toFixed(4)) : Number(val.sale_price || 0));
      } else {
        useDesignatedPrice.value = false;
        designatedUsd.value = 0;
        designatedCop.value = null;
      }

      inputTargetPrice.value = buildFormattedInputValue();
    }
  },
  { immediate: true, deep: true }
);

watch([defaultCurrency, activeExchangeRate], () => {
  if (!isInputFocused.value) {
    inputTargetPrice.value = buildFormattedInputValue();
  }
});

async function saveProfitability() {
  onPriceBlur();
  loading.value = true;

  const isUpdate = !!props.product.id;
  const url = isUpdate
    ? "/finances/profitability/product/update"
    : "/finances/profitability/product/store";

  const percentageValue = isMinimarket.value
    ? Number(expenseMargin.value) + Number(profitMargin.value)
    : Number(percentage.value || 0);

  const isFixedPriceActive = Boolean(useDesignatedPrice.value && designatedUsd.value > 0);

  const data = {
    id: props.product.id,
    product_id: props.product.product_id,
    profitability_percentage: percentageValue,
    is_locked: 1,
    shipping_cost: shippingCost.value,
    packaging_cost: packagingCost.value,
    expense_margin: expenseMargin.value,
    profit_margin: profitMargin.value,
    tax_usa: taxUsa.value,
    use_designated_price: isFixedPriceActive,
    designated_price: isFixedPriceActive ? designatedUsd.value : null,
    designated_price_cop:
      isFixedPriceActive && defaultCurrency.value === "COP"
        ? designatedCop.value
        : null,
  };

  try {
    const response = await axios.post(url, data);
    toast.success(
      isFixedPriceActive
        ? "Precio designado guardado correctamente."
        : "Rentabilidad del producto actualizada correctamente."
    );
    emit("close-modal");
    if (response.data?.data) {
      emit("productUpdated", response.data.data);
    } else {
      emit("refresh");
    }
  } catch (error) {
    console.error("Error al guardar rentabilidad:", error);
    toast.error(error.response?.data?.message || "Error al guardar la rentabilidad del producto.");
  } finally {
    loading.value = false;
  }
}

const checkExistenceAndSave = async () => {
  if (props.product.id) {
    await saveProfitability();
    return;
  }

  try {
    const response = await axios.get(`/finances/profitability/product/${props.product.product_id}`);
    if (response.status === 200) {
      await saveProfitability();
    }
  } catch (error) {
    await saveProfitability();
  }
};
</script>

<template>
  <VDialog
    :model-value="props.dialog"
    max-width="640px"
    persistent
    scrollable
    :fullscreen="$vuetify.display.smAndDown"
    @update:model-value="emit('close-modal')"
  >
    <VCard
      class="detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column"
      :style="$vuetify.display.smAndDown ? undefined : 'max-block-size: 92vh;'"
    >
      <!-- Encabezado Corporativo Estándar -->
      <VCardTitle class="pa-0 flex-shrink-0">
        <div class="header-gradient pa-4 d-flex align-center shadow-sm">
          <VAvatar
            color="white"
            variant="flat"
            size="40"
            class="me-3 elevation-1"
          >
            <VIcon
              icon="tabler-trending-up"
              size="24"
              color="primary"
            />
          </VAvatar>
          <div class="d-flex flex-column leading-none">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0">
              Ajuste de Rentabilidad
            </h2>
            <div class="d-flex align-center gap-2 mt-1">
              <span
                class="text-white opacity-75 uppercase font-weight-bold"
                style="font-size: 0.6rem; letter-spacing: 0.05em;"
              >
                Configuración Individual • {{ brandingStore.settings?.branch_name || 'Sucursal Principal' }}
              </span>
            </div>
          </div>
          <VSpacer />
          <IconBtn
            color="white"
            variant="tonal"
            size="small"
            class="rounded-lg"
            :disabled="loading"
            @click="emit('close-modal')"
          >
            <VIcon icon="tabler-x" size="20" />
            <VTooltip activator="parent" location="top">Cerrar</VTooltip>
          </IconBtn>
        </div>
      </VCardTitle>

      <VCardText class="pa-4 pa-sm-5 bg-background dialog-scroll-body">
        <div class="d-flex flex-column gap-4">
        <!-- Perfil del Producto -->
        <VCard
          variant="flat"
          class="pa-4 bg-surface rounded-lg border"
        >
          <div class="d-flex align-center justify-space-between mb-2">
            <VChip
              size="small"
              color="primary"
              variant="tonal"
              class="font-weight-black rounded"
            >
              ID: {{ props.product.product_id }}
            </VChip>
            <div class="d-flex align-center gap-1 text-disabled">
              <VIcon
                icon="tabler-barcode"
                size="15"
              />
              <span class="text-super-xs font-weight-bold uppercase">Producto TPV • {{ currencySuffix }}</span>
            </div>
          </div>
          <h3 class="text-subtitle-1 font-weight-black text-high-emphasis leading-snug uppercase mb-0">
            {{ props.product.name || "Ajuste Directo de Margen" }}
          </h3>
        </VCard>

        <!-- Resumen Financiero en Vivo (en moneda activa del sistema) -->
        <VCard variant="flat" class="pa-3 bg-surface rounded-lg border">
          <div class="d-flex align-center justify-space-between">
            <div class="d-flex flex-column">
              <span class="text-super-xs font-weight-bold text-medium-emphasis uppercase">Costo Base</span>
              <span class="text-sm font-weight-bold text-high-emphasis">
                {{ formatDisplayCurrency(props.product.unit_cost, { isCost: true }) }}
              </span>
            </div>
            <VDivider vertical class="mx-2" style="block-size: 32px;" />
            <div class="d-flex flex-column">
              <span class="text-super-xs font-weight-bold text-medium-emphasis uppercase">PVP Actual</span>
              <span class="text-sm font-weight-bold text-medium-emphasis">
                {{ formatDisplayCurrency(props.product.sale_price, { fixedCop: props.product.designated_price_cop }) }}
              </span>
            </div>
            <VDivider vertical class="mx-2" style="block-size: 32px;" />
            <div class="d-flex flex-column align-end">
              <span class="text-super-xs font-weight-bold text-primary uppercase">
                {{ useDesignatedPrice ? "PVP Designado" : "PVP Proyectado" }}
              </span>
              <span class="text-base font-weight-black text-success">
                {{ displayedProjectedFormatted }}
              </span>
              <span
                v-if="isTaxable && includeIvaInTargetPrice"
                class="text-super-xs text-medium-emphasis font-weight-medium"
              >
                Base s/IVA: {{ formatDisplayCurrency(effectiveBaseUsd, { fixedCop: useDesignatedPrice ? designatedCop : null }) }}
              </span>
            </div>
          </div>
        </VCard>

        <!-- Precio Designado (Precio exacto a cobrar en TPV igual que en Platos) -->
        <VCard variant="flat" class="pa-4 bg-surface rounded-lg border">
          <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-2">
            <span class="text-xs font-weight-bold text-disabled uppercase letter-spacing-1">
              Precio Designado (Precio a Cobrar)
            </span>
            <div class="d-flex align-center gap-1">
              <VChip
                :color="useDesignatedPrice ? 'success' : 'primary'"
                size="x-small"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ useDesignatedPrice ? "Precio Fijo Exacto" : "Calculado por Margen" }}
              </VChip>
              <VBtn
                v-if="useDesignatedPrice"
                variant="text"
                color="secondary"
                size="x-small"
                class="px-1 font-weight-bold"
                @click="switchToMarginMode"
              >
                Usar % margen
              </VBtn>
              <VChip
                v-if="isTaxable"
                size="x-small"
                color="warning"
                variant="tonal"
                class="font-weight-bold"
              >
                IVA 16%
              </VChip>
            </div>
          </div>

          <VTextField
            :model-value="inputTargetPrice"
            type="text"
            inputmode="decimal"
            :prefix="currencyPrefix"
            :suffix="currencySuffix"
            variant="outlined"
            density="comfortable"
            class="font-weight-bold"
            :hint="useDesignatedPrice
              ? 'Este monto fijo se cobrará tal cual en el TPV sin variaciones por tasa ni redondeos.'
              : 'Escribe el precio exacto que deseas cobrar (como en Platos) o ajusta el porcentaje abajo.'"
            persistent-hint
            @focus="onPriceFocus"
            @update:model-value="onPriceInput"
            @blur="onPriceBlur"
            @keyup.enter="checkExistenceAndSave"
          />

          <VCheckbox
            v-if="isTaxable"
            :model-value="includeIvaInTargetPrice"
            label="El precio de venta ingresado incluye IVA (16%)"
            color="primary"
            density="compact"
            hide-details
            class="mt-2"
            @update:model-value="onIncludeIvaToggle"
          />
        </VCard>

        <!-- Sección Minimarket (Campos Compuestos) -->
        <VCard
          v-if="isMinimarket"
          variant="flat"
          class="pa-4 bg-surface rounded-lg border"
        >
          <div class="text-xs font-weight-bold text-disabled uppercase mb-3 letter-spacing-1">
            Parámetros de Costo y Margen
          </div>
          <VRow dense>
            <VCol cols="12" sm="4">
              <AppTextField
                v-model="taxUsa"
                label="TAX (USA) (%)"
                placeholder="Ej: 7"
                type="number"
                suffix="%"
                prepend-inner-icon="tabler-receipt-tax"
                density="compact"
                hide-details="auto"
                @update:model-value="onMarginManualInput"
              />
            </VCol>
            <VCol cols="12" sm="4">
              <AppTextField
                v-model="shippingCost"
                label="Envío / Ud (USD)"
                placeholder="Ej: 0.90"
                type="number"
                prepend-inner-icon="tabler-truck-delivery"
                density="compact"
                hide-details="auto"
                @update:model-value="onMarginManualInput"
              />
            </VCol>
            <VCol cols="12" sm="4">
              <AppTextField
                v-model="packagingCost"
                label="Embalaje / Ud (USD)"
                placeholder="Ej: 1.20"
                type="number"
                prepend-inner-icon="tabler-box"
                density="compact"
                hide-details="auto"
                @update:model-value="onMarginManualInput"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <AppTextField
                v-model="expenseMargin"
                label="Margen Gasto Fijo (%)"
                placeholder="Ej: 26"
                type="number"
                suffix="%"
                prepend-inner-icon="tabler-percentage"
                density="compact"
                hide-details="auto"
                @update:model-value="onMarginManualInput"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <AppTextField
                v-model="profitMargin"
                label="Margen Ganancia (%)"
                placeholder="Ej: 30"
                type="number"
                suffix="%"
                prepend-inner-icon="tabler-trending-up"
                density="compact"
                hide-details="auto"
                @update:model-value="onMarginManualInput"
              />
            </VCol>
          </VRow>
        </VCard>

        <!-- Sección Estándar / Restaurante / Farmacia -->
        <VCard
          v-else
          variant="flat"
          class="pa-4 bg-surface rounded-lg border"
        >
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-xs font-weight-bold text-disabled uppercase letter-spacing-1">
              Margen de Utilidad Objetivo
            </span>
          </div>

          <div class="d-flex align-center gap-2 mb-3">
            <VBtn
              icon
              variant="tonal"
              color="secondary"
              size="40"
              class="rounded-lg"
              :disabled="Number(percentage) <= 0"
              @click="adjustPercentage(-5)"
            >
              <VIcon icon="tabler-minus" size="20" />
              <VTooltip activator="parent" location="top">-5%</VTooltip>
            </VBtn>

            <VTextField
              v-model="percentage"
              type="number"
              suffix="%"
              placeholder="0"
              variant="outlined"
              density="comfortable"
              class="text-center font-weight-bold"
              hide-details
              @update:model-value="onMarginManualInput"
              @keyup.enter="checkExistenceAndSave"
            />

            <VBtn
              icon
              variant="tonal"
              color="primary"
              size="40"
              class="rounded-lg"
              @click="adjustPercentage(5)"
            >
              <VIcon icon="tabler-plus" size="20" />
              <VTooltip activator="parent" location="top">+5%</VTooltip>
            </VBtn>
          </div>

          <!-- Botones de Sugerencia Rápida -->
          <div class="d-flex align-center justify-space-between flex-wrap gap-1">
            <span class="text-super-xs font-weight-bold text-medium-emphasis">Sugeridos:</span>
            <div class="d-flex align-center gap-1">
              <VChip
                v-for="p in quickPercentages"
                :key="p"
                size="small"
                variant="tonal"
                :color="!useDesignatedPrice && Number(percentage) === p ? 'primary' : 'secondary'"
                class="font-weight-black cursor-pointer"
                @click="setQuickPercentage(p)"
              >
                {{ p }}%
              </VChip>
            </div>
          </div>
        </VCard>

        <!-- Alerta Semántica Tonal -->
        <VAlert
          type="warning"
          variant="tonal"
          density="compact"
          class="rounded-lg border-0"
          icon="tabler-shield-lock"
        >
          <span class="text-caption font-weight-medium text-high-emphasis">
            Al guardar, el producto quedará <strong>bloqueado</strong> y excluido de ajustes masivos de rentabilidad global.
          </span>
        </VAlert>
        </div>
      </VCardText>

      <VDivider class="flex-shrink-0" />

      <!-- Acciones del Modal -->
      <VCardActions class="pa-4 bg-surface px-5 flex-shrink-0">
        <VRow dense class="w-100 ma-0">
          <VCol cols="6" class="pa-1">
            <VBtn
              color="secondary"
              variant="outlined"
              height="44"
              block
              class="font-weight-black rounded-lg text-button uppercase"
              :disabled="loading"
              @click="emit('close-modal')"
            >
              Cancelar
            </VBtn>
          </VCol>
          <VCol cols="6" class="pa-1">
            <VBtn
              color="primary"
              variant="flat"
              height="44"
              block
              class="font-weight-black rounded-lg shadow-primary text-button uppercase"
              :loading="loading"
              :disabled="loading || (!isMinimarket && !useDesignatedPrice && (percentage === null || percentage === ''))"
              @click="checkExistenceAndSave"
            >
              <VIcon
                start
                icon="tabler-device-floppy"
                size="18"
              />
              {{ props.product.id ? 'Actualizar' : 'Guardar' }}
            </VBtn>
          </VCol>
        </VRow>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.header-gradient {
  background: linear-gradient(
    135deg,
    rgb(var(--v-theme-primary)) 0%,
    rgb(var(--v-theme-gradient-end)) 100%
  );
}

.detail-dialog-card {
  border-radius: 12px !important;
}

.dialog-scroll-body {
  flex: 1 1 auto;
  min-block-size: 0;
  overflow-y: auto;
}

.text-super-xs {
  font-size: 0.65rem !important;
  line-height: normal;
}

.letter-spacing-1 {
  letter-spacing: 0.05rem !important;
}

.leading-tight {
  line-height: 1.25 !important;
}

.leading-snug {
  line-height: 1.35 !important;
}

.leading-none {
  line-height: 1 !important;
}

.border-b {
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}
</style>
