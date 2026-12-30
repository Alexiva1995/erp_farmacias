<script setup>
import { computed, ref, watch } from "vue";
import { formatCurrency } from "@/utils/currencyFormatter";
import { roundUpToNearestHundred } from "@/utils/roundUpToNearesHundred.js";

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  product: {
    type: Object,
    default: null,
  },
  currency: {
    type: String,
    default: "USD",
  },
  exchangeRates: {
    type: Object,
    default: () => ({}),
  },
  initialQuantity: {
    type: Number,
    default: 1,
  },
});

const emit = defineEmits(["update:modelValue", "confirm"]);

const selectedVariantId = ref(null);
const quantity = ref(1);

const activeVariants = computed(() => {
  if (!props.product || !Array.isArray(props.product.variants)) return [];
  return props.product.variants.filter((v) => v && v.is_active !== false);
});

const getVariantStock = (variant) => {
  if (!variant) return 0;
  return Math.max(0, Number(variant.available_stock ?? variant.stock ?? 0));
};

const selectedVariant = computed(() => {
  return activeVariants.value.find((v) => v.id === selectedVariantId.value) || null;
});

const maxQuantity = computed(() => getVariantStock(selectedVariant.value));

const previewImageUrl = computed(() => {
  return selectedVariant.value?.photo_url || props.product?.photo_url || null;
});

const dialogVisible = computed({
  get: () => props.modelValue,
  set: (val) => emit("update:modelValue", val),
});

const getRate = (from, to) => {
  if (from === to) return 1;
  return Number(props.exchangeRates?.[from]?.[to] || 0);
};

const getBaseUsdPrice = () => {
  return Number(
    props.product?.designated_price ??
      props.product?.sale_price ??
      props.product?.price ??
      0
  );
};

// Calcula el precio unitario de la variante en la moneda activa
const getVariantPrice = (variant, targetCurrency = props.currency) => {
  const baseUsd = getBaseUsdPrice();
  const modifierUsd = Number(variant?.price_modifier ?? 0);
  const adjustedUsd = Math.max(0, baseUsd + modifierUsd);
  const curr = String(targetCurrency || "USD").toUpperCase();

  if (curr === "BS") {
    const baseBs = Number(props.product?.price_bs ?? 0);
    const rateBs = baseUsd > 0 && baseBs > 0 ? baseBs / baseUsd : (getRate("USD", "BS") || 1);
    return Number((adjustedUsd * rateBs).toFixed(2));
  }

  if (curr === "COP") {
    const designatedCop = Number(props.product?.designated_price_cop ?? 0);
    if (modifierUsd === 0 && designatedCop > 0) {
      return Math.round(designatedCop);
    }
    const baseCop = Number(props.product?.price_cop ?? 0);
    const rateCop = baseUsd > 0 && baseCop > 0 ? baseCop / baseUsd : (getRate("USD", "COP") || 1);
    return roundUpToNearestHundred(adjustedUsd * rateCop);
  }

  return Number(adjustedUsd.toFixed(2));
};

const formatVariantPrice = (variant) => {
  return formatCurrency(getVariantPrice(variant, props.currency), props.currency);
};

const formatModifierBadge = (variant) => {
  const mod = Number(variant?.price_modifier ?? 0);
  if (mod === 0) return "";
  const sign = mod > 0 ? "+" : "";
  return `${sign}${formatCurrency(mod, "USD")}`;
};

const canConfirm = computed(() => {
  return (
    Boolean(selectedVariant.value) &&
    maxQuantity.value > 0 &&
    Number(quantity.value) >= 1 &&
    Number(quantity.value) <= maxQuantity.value
  );
});

watch(
  () => [props.modelValue, props.product],
  ([isOpen]) => {
    if (!isOpen) return;
    const firstAvailable = activeVariants.value.find((v) => getVariantStock(v) > 0);
    selectedVariantId.value = firstAvailable ? firstAvailable.id : null;
    const max = getVariantStock(firstAvailable);
    const initQty = Math.max(1, Number(props.initialQuantity) || 1);
    quantity.value = max > 0 ? Math.min(initQty, max) : 0;
  },
  { immediate: true }
);

watch(selectedVariantId, () => {
  const max = maxQuantity.value;
  if (max <= 0) {
    quantity.value = 0;
  } else if (quantity.value < 1 || quantity.value > max) {
    quantity.value = Math.min(Math.max(1, Number(quantity.value) || 1), max);
  }
});

const selectVariant = (variant) => {
  if (getVariantStock(variant) <= 0) return;
  selectedVariantId.value = variant.id;
};

const handleQuantityInput = (val) => {
  let clean = parseInt(val, 10);
  if (isNaN(clean) || clean < 1) clean = maxQuantity.value > 0 ? 1 : 0;
  if (maxQuantity.value > 0 && clean > maxQuantity.value) clean = maxQuantity.value;
  quantity.value = clean;
};

const closeDialog = () => {
  dialogVisible.value = false;
};

const handleConfirm = () => {
  if (!canConfirm.value || !selectedVariant.value || !props.product) return;
  emit("confirm", {
    productId: props.product.id,
    quantity: Number(quantity.value),
    productData: props.product,
    variantId: selectedVariant.value.id,
    variantData: selectedVariant.value,
  });
  closeDialog();
};
</script>

<template>
  <VDialog v-model="dialogVisible" max-width="580" scrollable>
    <VCard class="rounded-lg">
      <VCardTitle class="d-flex align-center justify-space-between px-5 py-4 border-b">
        <div class="d-flex align-center gap-3 overflow-hidden">
          <VAvatar color="primary" variant="tonal" rounded="lg" size="40">
            <VIcon icon="tabler-palette" size="20" />
          </VAvatar>
          <div class="overflow-hidden">
            <div class="text-subtitle-1 font-weight-bold text-truncate">
              Seleccionar variación
            </div>
            <div class="text-caption text-medium-emphasis text-truncate">
              {{ props.product?.name || "Producto" }}
            </div>
          </div>
        </div>
        <VBtn icon="tabler-x" variant="text" size="small" @click="closeDialog" />
      </VCardTitle>

      <VCardText class="pa-5">
        <VRow class="mb-3" align="center">
          <VCol v-if="previewImageUrl" cols="12" sm="4" class="d-flex justify-center">
            <VImg
              :src="previewImageUrl"
              :alt="props.product?.name || 'Producto'"
              max-width="140"
              max-height="140"
              contain
              class="rounded-lg border pa-1"
            />
          </VCol>
          <VCol cols="12" :sm="previewImageUrl ? 8 : 12">
            <div class="text-body-2 font-weight-medium mb-1">
              {{ props.product?.name }}
            </div>
            <div class="text-caption text-medium-emphasis mb-2">
              Elige la presentación o color antes de agregarlo a la orden.
            </div>
            <div v-if="selectedVariant" class="d-flex align-center gap-2 flex-wrap">
              <VChip color="primary" variant="tonal" size="small" class="font-weight-bold">
                {{ formatVariantPrice(selectedVariant) }}
              </VChip>
              <VChip
                :color="maxQuantity > 0 ? 'success' : 'error'"
                variant="tonal"
                size="small"
                class="font-weight-bold"
              >
                Stock: {{ maxQuantity }}
              </VChip>
            </div>
          </VCol>
        </VRow>

        <div class="text-caption font-weight-bold text-uppercase text-medium-emphasis mb-2">
          Variaciones disponibles
        </div>

        <VAlert
          v-if="activeVariants.length === 0"
          type="info"
          variant="tonal"
          density="compact"
          class="mb-4"
        >
          No hay variaciones activas disponibles para este producto.
        </VAlert>

        <div v-else class="d-flex flex-wrap gap-2 mb-4">
          <VChip
            v-for="variant in activeVariants"
            :key="variant.id"
            :color="selectedVariantId === variant.id ? 'primary' : 'default'"
            :variant="selectedVariantId === variant.id ? 'flat' : 'outlined'"
            :disabled="getVariantStock(variant) <= 0"
            size="large"
            class="px-3 py-2 cursor-pointer"
            @click="selectVariant(variant)"
          >
            <template #prepend>
              <VAvatar
                v-if="variant.color_hex"
                size="14"
                class="me-2 border"
                :style="{ backgroundColor: variant.color_hex }"
              />
            </template>
            <div class="d-flex align-center gap-2">
              <span class="font-weight-medium">
                <template v-if="variant.attribute_type">
                  {{ variant.attribute_type }}:
                </template>
                {{ variant.attribute_value }}
              </span>
              <span
                v-if="formatModifierBadge(variant)"
                class="text-caption font-weight-bold"
              >
                ({{ formatModifierBadge(variant) }})
              </span>
              <span class="text-caption opacity-80">
                [{{ getVariantStock(variant) }}]
              </span>
            </div>
          </VChip>
        </div>

        <VRow align="center" class="pt-2">
          <VCol cols="12" sm="6">
            <VTextField
              :model-value="quantity"
              type="number"
              label="Cantidad a agregar"
              variant="outlined"
              density="compact"
              :min="maxQuantity > 0 ? 1 : 0"
              :max="maxQuantity"
              :disabled="!selectedVariant || maxQuantity <= 0"
              hide-details="auto"
              @update:model-value="handleQuantityInput"
              @keyup.enter="handleConfirm"
            />
          </VCol>
          <VCol cols="12" sm="6" class="text-sm-end">
            <div v-if="selectedVariant" class="text-caption text-medium-emphasis">
              Subtotal estimado
            </div>
            <div v-if="selectedVariant" class="text-h6 font-weight-bold text-primary">
              {{ formatCurrency(getVariantPrice(selectedVariant, props.currency) * (quantity || 0), props.currency) }}
            </div>
          </VCol>
        </VRow>
      </VCardText>

      <VDivider />

      <VCardActions class="px-5 py-3 d-flex justify-end gap-2">
        <VBtn variant="outlined" color="secondary" @click="closeDialog">
          Cancelar
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          prepend-icon="tabler-shopping-cart-plus"
          :disabled="!canConfirm"
          @click="handleConfirm"
        >
          Agregar al pedido
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
