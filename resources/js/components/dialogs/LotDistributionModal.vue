<script setup>
import axios from "@/plugins/axios";
import BarcodeScannerDialog from "@/components/dialogs/BarcodeScannerDialog.vue";
import { toast } from "@/plugins/sweetalert";
import { extractDateOnly, formatDateSimple, formatNumber } from "@/utils/formatters";
import { computed, ref, watch } from "vue";
import { storeToRefs } from "pinia";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductFormatting } from "@/composables/useProductFormatting";

const brandingStore = useBrandingStore();
const { isMiniMarket } = storeToRefs(brandingStore);
const { isRestaurant, showLocations, formatPrimaryStock } = useProductFormatting();
const hideLocationField = computed(() => isMiniMarket.value || !showLocations.value);

const props = defineProps({
  modelValue: { type: Boolean, required: true },
  product: { type: Object, default: null },
  productName: { type: String, default: "" },
  productId: { type: [String, Number], default: "" },
  laboratory: { type: String, default: "" },
  variants: { type: Array, default: () => [] },
  lots: { type: Array, default: () => [] },
  targetQuantity: { type: Number, required: true },
  mode: { type: String, default: "adjustment", validator: (v) => ["return", "adjustment"].includes(v) },
  locations: { type: Array, default: () => [] },
});

const emit = defineEmits(["update:modelValue", "save"]);

const distributedLots = ref([]);
const originalLots = ref([]);
const fetchedProduct = ref(null);
const isScannerVisible = ref(false);
const activeScannerLot = ref(null);
const isLoadingLots = ref(false);
const isPhysicalAdjustment = ref(false);
const adjustmentReason = ref("");

const effectiveProduct = computed(() => props.product || fetchedProduct.value || null);

const formatVariantLabel = (variant) => {
  if (!variant) return "";
  if (variant.label) return variant.label;
  const type = String(variant.attribute_type || "").trim();
  const value = String(variant.attribute_value || "").trim();
  if (type && value) return `${type}: ${value}`;
  if (value) return value;
  return variant.sku || variant.name || `Variante #${variant.id}`;
};

const availableVariants = computed(() => {
  const map = new Map();
  const sources = [
    ...(Array.isArray(props.variants) ? props.variants : []),
    ...(Array.isArray(effectiveProduct.value?.variants) ? effectiveProduct.value.variants : []),
  ];
  for (const variant of sources) {
    if (variant?.id && !map.has(variant.id)) {
      map.set(variant.id, variant);
    }
  }
  for (const lot of distributedLots.value) {
    if (lot?.variant?.id && !map.has(lot.variant.id)) {
      map.set(lot.variant.id, lot.variant);
    }
  }
  return Array.from(map.values());
});

const showVariantSelector = computed(() => {
  return (isMiniMarket.value || Boolean(brandingStore.settings?.enable_variations)) && availableVariants.value.length > 0;
});

const mobileQuantityUnit = computed(() => {
  if (isRestaurant.value && effectiveProduct.value) {
    const presentation = Number(effectiveProduct.value.presentation) || 1;
    const unit = effectiveProduct.value.unit_of_measure || "uds.";
    if (presentation > 1) {
      const packName = effectiveProduct.value.pack_unit_name || "paq.";
      return `${packName} (${presentation} ${unit})`;
    }
    return String(unit);
  }
  return "uds.";
});

const isVisible = computed({
  get: () => props.modelValue,
  set: (value) => emit("update:modelValue", value),
});

let tempIdCounter = 0;

const formatDateForInput = (dateString) => {
  return extractDateOnly(dateString);
};

const LOT_STATUS_OPTIONS = [
  { title: "Disponible", value: "available" },
  { title: "Cuarentena", value: "quarantine" },
  { title: "Retirado", value: "recalled" },
  { title: "Vencido", value: "expired" },
];

const initLots = (rawLots) => {
  const lotsArray = (Array.isArray(rawLots) ? rawLots : []).filter(lot => (Number(lot.quantity) || 0) > 0);
  distributedLots.value = lotsArray.map(lot => ({
    ...lot,
    id: lot.id,
    product_variant_id: lot.product_variant_id ?? null,
    quantity: Number(lot.quantity) || 0,
    location: lot.location || (hideLocationField.value ? "LOCAL" : ""),
    lot_number: lot.lot_number || "",
    expiration_date: lot.expiration_date ? formatDateForInput(lot.expiration_date) : "",
    status: lot.status || "available",
    status_reason: lot.status_reason || "",
  }));
  originalLots.value = JSON.parse(JSON.stringify(distributedLots.value));
  tempIdCounter = 0;
  lotErrors.value = {};
};

const loadFreshLots = async () => {
  if (!props.productId) {
    initLots(props.lots);
    return;
  }
  isLoadingLots.value = true;
  try {
    const response = await axios.get(`/lots/product/${props.productId}`);
    if (response.data?.data?.product) {
      fetchedProduct.value = response.data.data.product;
    }
    const fetched = response.data?.data?.data || response.data?.data || [];
    if (Array.isArray(fetched) && fetched.length > 0) {
      initLots(fetched);
    } else {
      initLots(props.lots);
    }
  } catch (e) {
    initLots(props.lots);
  } finally {
    isLoadingLots.value = false;
  }
};

watch(
  () => props.modelValue,
  (isOpening) => {
    if (isOpening) {
      isPhysicalAdjustment.value = false;
      adjustmentReason.value = "";
      loadFreshLots();
    }
  },
  { immediate: true }
);

const currentLotsStockSum = computed(() => {
  return originalLots.value.reduce((sum, lot) => sum + (Number(lot.quantity) || 0), 0);
});

const totalPhysicalStock = computed(() => {
  return distributedLots.value.reduce((sum, lot) => sum + (Number(lot.quantity) || 0), 0);
});

const availableAtpStock = computed(() => {
  return distributedLots.value.reduce((sum, lot) => {
    const status = lot.status || "available";
    return status === "available" ? sum + (Number(lot.quantity) || 0) : sum;
  }, 0);
});

const blockedStock = computed(() => {
  return distributedLots.value.reduce((sum, lot) => {
    const status = lot.status || "available";
    return status !== "available" ? sum + (Number(lot.quantity) || 0) : sum;
  }, 0);
});

const objective = computed(() => {
  if (props.mode === "adjustment") {
    return originalLots.value.length > 0
      ? currentLotsStockSum.value
      : (Number(props.targetQuantity) || 0);
  }
  return currentLotsStockSum.value + (Number(props.targetQuantity) || 0);
});

const totalDistributed = computed(() => {
  if (props.mode === "adjustment") {
    return distributedLots.value.reduce((sum, lot) => {
      return sum + (Number(lot.quantity) || 0);
    }, 0);
  }
  return distributedLots.value.reduce((sum, lot) => {
    const qty = Number(lot.quantity) || 0;
    if (lot.isNew) return sum + qty;
    const orig = originalLots.value.find((l) => l.id === lot.id);
    const origQty = Number(orig?.quantity) || 0;
    return sum + Math.max(0, qty - origQty);
  }, 0);
});

const discrepancy = computed(() => {
  if (props.mode === "adjustment") {
    return objective.value - totalDistributed.value;
  }
  return props.targetQuantity - totalDistributed.value;
});

const formatQty = (val) => {
  const num = Number(val) || 0;
  if (isRestaurant.value && effectiveProduct.value) {
    const presentation = Number(effectiveProduct.value.presentation) || 1;
    if (presentation > 1) {
      return formatPrimaryStock(effectiveProduct.value, num);
    }
    const unit = effectiveProduct.value.unit_of_measure || "und";
    const clean = Number.isInteger(num) ? num.toString() : parseFloat(num.toFixed(3)).toString().replace(".", ",");
    return `${clean} ${unit}`;
  }
  return formatNumber(num, Number.isInteger(num) ? 0 : 2);
};

const lotErrors = ref({});

const hasValidationErrors = computed(() => {
  const errors = {};
  let hasErrors = false;

  for (let i = 0; i < distributedLots.value.length; i++) {
    const lot = distributedLots.value[i];
    const lotQuantity = Number(lot.quantity) || 0;
    const currentLotErrors = {};

    if (lot.isNew && lotQuantity === 0) continue;

    if (!lot.lot_number || String(lot.lot_number).trim() === "") {
      currentLotErrors.lot_number = "Requerido";
      hasErrors = true;
    }

    if (!hideLocationField.value && (!lot.location || String(lot.location).trim() === "")) {
      currentLotErrors.location = "Ubicación requerida";
      hasErrors = true;
    }

    if (Object.keys(currentLotErrors).length > 0) {
      errors[lot.isNew ? lot.temp_id : lot.id] = currentLotErrors;
    }
  }

  lotErrors.value = errors;
  return hasErrors;
});

const isAdjustmentReasonValid = computed(() => {
  if (!isPhysicalAdjustment.value) return true;
  return String(adjustmentReason.value || "").trim().length > 0;
});

const adjustmentReasonError = computed(() => {
  if (!isPhysicalAdjustment.value || isAdjustmentReasonValid.value) return "";
  return "El motivo es obligatorio para registrar el ajuste en Kardex.";
});

const canSave = computed(() => {
  if (!isPhysicalAdjustment.value && Math.abs(discrepancy.value) > 0.0001) return false;
  if (!isAdjustmentReasonValid.value) return false;
  if (hasValidationErrors.value) return false;
  if (hideLocationField.value) return true;
  const missingLocation = distributedLots.value.some(
    lot => (Number(lot.quantity) || 0) > 0 && (!lot.location || String(lot.location).trim() === "")
  );
  return !missingLocation;
});

const handleAddNewLot = () => {
  distributedLots.value.push({
    temp_id: `new_${tempIdCounter++}`,
    product_variant_id: null,
    status: "available",
    status_reason: "",
    isNew: true,
    lot_number: "",
    expiration_date: "",
    location: hideLocationField.value ? "LOCAL" : "",
    quantity: 0,
  });
};

const handleRemoveNewLot = (tempId) => {
  distributedLots.value = distributedLots.value.filter(lot => lot.temp_id !== tempId);
};

const handleClearLotQuantity = (lot) => {
  lot.quantity = 0;
};

const handleSave = () => {
  if (hasValidationErrors.value) {
    toast.error("Todos los lotes mostrados deben tener número de lote y ubicación asignada.");
    return;
  }
  if (!isPhysicalAdjustment.value && Math.abs(discrepancy.value) > 0.0001) {
    toast.error("Asegúrese de que la diferencia sea 0 para guardar.");
    return;
  }
  if (!isAdjustmentReasonValid.value) {
    toast.error("Ingrese el motivo del ajuste físico para el Kardex.");
    return;
  }
  if (!canSave.value) {
    toast.error("Complete los campos obligatorios antes de continuar.");
    return;
  }

  const updatedLots = [];
  const newLots = [];

  for (const lot of distributedLots.value) {
    const lotQuantity = Number(lot.quantity) || 0;
    
    if (lot.isNew) {
      if (lotQuantity > 0) {
        newLots.push({
          status: lot.status || "available",
          status_reason: lot.status === "available" ? null : (String(lot.status_reason || "").trim() || null),
          product_variant_id: lot.product_variant_id ?? null,
          lot_number: lot.lot_number,
          expiration_date: String(lot.expiration_date || "").trim() || null,
          location: lot.location || "",
          quantity: lotQuantity,
        });
      }
    } else {
      const originalLot = originalLots.value.find(ol => ol.id === lot.id);
      const currentStatus = lot.status || "available";
      const originalStatus = originalLot?.status || "available";
      const currentReason = currentStatus === "available" ? "" : String(lot.status_reason || "").trim();
      const originalReason = originalStatus === "available" ? "" : String(originalLot?.status_reason || "").trim();
      const statusChanged = originalStatus !== currentStatus || originalReason !== currentReason;
      
      if (lotQuantity === 0) {
        if (originalLot && Number(originalLot.quantity) !== 0) {
          updatedLots.push({
            id: lot.id,
    product_variant_id: lot.product_variant_id ?? null,
            quantity: 0,
            lot_number: originalLot.lot_number || "",
            expiration_date: String(originalLot.expiration_date || "").trim() || null,
            location: originalLot.location || "",
          });
        }
      } else {
        const hasChanges = 
          (originalLot && Number(originalLot.quantity) !== lotQuantity) ||
          (originalLot && (originalLot.product_variant_id ?? null) !== (lot.product_variant_id ?? null)) ||
          (originalLot && originalLot.lot_number !== lot.lot_number) ||
          (originalLot && (originalLot.expiration_date || "") !== (lot.expiration_date || "")) ||
          (originalLot && (originalLot.location || "") !== (lot.location || "")) ||
          statusChanged;

        if (hasChanges) {
          updatedLots.push({
            id: lot.id,
    product_variant_id: lot.product_variant_id ?? null,
            quantity: lotQuantity,
            lot_number: lot.lot_number,
            expiration_date: String(lot.expiration_date || "").trim() || null,
            location: lot.location || "",
            status: currentStatus,
            status_reason: currentReason || null,
          });
        }
      }
    }
  }

  emit("save", {
    updatedLots,
    newLots,
    is_physical_adjustment: isPhysicalAdjustment.value,
    adjustment_reason: isPhysicalAdjustment.value ? String(adjustmentReason.value || "").trim() : null,
  });
  closeDialog();
};

const closeDialog = () => {
  emit("update:modelValue", false);
};

const openScanner = (lot) => {
  activeScannerLot.value = lot;
  isScannerVisible.value = true;
};

const handleScan = (code) => {
  if (activeScannerLot.value) {
    activeScannerLot.value.lot_number = code;
  }
  activeScannerLot.value = null;
  isScannerVisible.value = false;
};
</script>

<template>
  <VNavigationDrawer
    v-model="isVisible"
    location="right"
    temporary
    :width="880"
    class="lot-dist-drawer"
  >
    <div class="d-flex flex-column h-100 bg-surface">
      <!-- Cabecera neutra fija -->
      <div class="drawer-header d-flex align-center px-5 py-3 border-b bg-surface flex-shrink-0">
        <div class="d-flex align-center gap-3 min-width-0">
          <VAvatar
            color="primary"
            variant="tonal"
            size="36"
            rounded="lg"
            class="flex-shrink-0"
          >
            <VIcon icon="tabler-adjustments-horizontal" size="19" />
          </VAvatar>
          <div class="d-flex flex-column min-width-0">
            <h2 class="drawer-title text-high-emphasis mb-0 text-truncate">
              Ajustar stock por lotes
            </h2>
            <span class="text-caption text-medium-emphasis text-truncate">
              Distribución de existencias
            </span>
          </div>
        </div>
        <VSpacer />
        <IconBtn
          size="small"
          class="text-medium-emphasis"
          @click="closeDialog"
        >
          <VIcon icon="tabler-x" size="20" />
        </IconBtn>
      </div>

      <VProgressLinear
        v-if="isLoadingLots"
        indeterminate
        color="primary"
        height="2"
      />

      <!-- Cuerpo con scroll independiente -->
      <div class="flex-grow-1 overflow-y-auto pa-4 pa-sm-5 bg-background">
        <!-- Fila superior: perfil del producto + KPIs neutros -->
        <VRow dense class="mb-3 align-stretch">
          <VCol cols="12" md="6" class="d-flex">
            <VCard variant="outlined" class="pa-3 bg-surface rounded-lg w-100 d-flex align-center justify-space-between gap-3">
              <div class="min-width-0">
                <div class="d-flex align-center gap-2 mb-1 flex-wrap">
                  <span v-if="props.productId" class="id-mono text-medium-emphasis">
                    ID #{{ props.productId }}
                  </span>
                  <span v-if="props.laboratory" class="lab-badge truncate" style="max-inline-size: 200px;">
                    {{ props.laboratory }}
                  </span>
                </div>
                <h3 class="product-heading text-high-emphasis text-truncate mb-0" :title="props.productName">
                  {{ props.productName }}
                </h3>
              </div>
              <VBtn
                color="primary"
                variant="tonal"
                size="small"
                prepend-icon="tabler-plus"
                class="flex-shrink-0 font-weight-semibold"
                @click="handleAddNewLot"
              >
                Lote
              </VBtn>
            </VCard>
          </VCol>

          <!-- Stock objetivo -->
          <VCol cols="4" md="2" class="d-flex">
            <VCard variant="outlined" class="kpi-mini pa-3 bg-surface rounded-lg w-100 d-flex flex-column justify-center">
              <span class="text-caption text-medium-emphasis">Objetivo</span>
              <div class="text-h6 font-weight-bold text-high-emphasis tabular-cell mt-0-5">
                {{ formatQty(objective) }}
              </div>
            </VCard>
          </VCol>

          <!-- Total asignado -->
          <VCol cols="4" md="2" class="d-flex">
            <VCard variant="outlined" class="kpi-mini pa-3 bg-surface rounded-lg w-100 d-flex flex-column justify-center">
              <span class="text-caption text-medium-emphasis">Asignado</span>
              <div class="text-h6 font-weight-bold text-high-emphasis tabular-cell mt-0-5">
                {{ formatQty(totalDistributed) }}
              </div>
            </VCard>
          </VCol>

          <!-- Diferencia -->
          <VCol cols="4" md="2" class="d-flex">
            <VCard variant="outlined" class="kpi-mini pa-3 bg-surface rounded-lg w-100 d-flex flex-column justify-center">
              <span class="text-caption text-medium-emphasis">Diferencia</span>
              <div
                class="text-h6 font-weight-bold tabular-cell mt-0-5"
                :class="Math.abs(discrepancy) < 0.0001 ? 'text-success' : (isPhysicalAdjustment ? 'text-warning' : 'text-error')"
              >
                {{ discrepancy > 0 ? '+' : '' }}{{ formatQty(discrepancy) }}
              </div>
            </VCard>
          </VCol>
        </VRow>

        <!-- Barra de resumen discreta + modo ajuste físico -->
        <VCard variant="outlined" class="pa-3 mb-3 bg-surface rounded-lg">
          <VRow dense class="align-center">
            <VCol cols="12" md="7" class="d-flex flex-wrap align-center gap-2">
              <VChip size="small" variant="flat" class="neutral-summary-chip font-weight-semibold tabular-cell">
                Físico total: {{ formatQty(totalPhysicalStock) }}
              </VChip>
              <VChip color="success" variant="tonal" size="small" class="font-weight-semibold tabular-cell">
                Disponible (ATP): {{ formatQty(availableAtpStock) }}
              </VChip>
              <VChip
                :color="blockedStock > 0 ? 'warning' : undefined"
                :variant="blockedStock > 0 ? 'tonal' : 'flat'"
                size="small"
                class="font-weight-semibold tabular-cell"
                :class="{ 'neutral-summary-chip': blockedStock <= 0 }"
              >
                Bloqueado: {{ formatQty(blockedStock) }}
              </VChip>
            </VCol>
            <VCol v-if="props.mode === 'adjustment'" cols="12" md="5" class="d-flex justify-md-end">
              <VSwitch
                v-model="isPhysicalAdjustment"
                label="Modo ajuste físico (merma o conteo)"
                color="warning"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol v-if="props.mode === 'adjustment' && isPhysicalAdjustment" cols="12" class="mt-2">
              <AppTextField
                v-model="adjustmentReason"
                label="Motivo del ajuste físico (Kardex)"
                placeholder="Ej. Merma, conteo cíclico, rotura, sobrante..."
                variant="outlined"
                density="compact"
                hide-details="auto"
                :error-messages="adjustmentReasonError"
              />
            </VCol>
          </VRow>
        </VCard>

        <!-- Tabla escritorio -->
        <div class="d-none d-md-block">
          <VCard variant="outlined" class="bg-surface rounded-lg overflow-hidden">
            <VDataTable
              :headers="[
                { title: 'Información del lote', key: 'info', sortable: false },
                { title: 'Sist.', key: 'original_stock', sortable: false, align: 'end', width: '84px' },
                { title: 'Cantidad', key: 'quantity', sortable: false, align: 'end', width: '132px' },
                { title: '', key: 'actions', sortable: false, align: 'center', width: '56px' },
              ]"
              :items="distributedLots"
              :loading="isLoadingLots"
              :item-value="item => item.isNew ? item.temp_id : item.id"
              density="comfortable"
              class="table-standard"
              hide-default-footer
              :items-per-page="-1"
            >
              <template #item.info="{ item }">
                <VRow dense class="py-2">
                  <VCol :cols="hideLocationField ? 6 : 4">
                    <span class="field-caption text-medium-emphasis mb-1 d-block">Lote</span>
                    <AppTextField
                      v-model="(item.raw || item).lot_number"
                      placeholder="N.º de lote"
                      variant="outlined"
                      density="compact"
                      class="tabular-input"
                      hide-details="auto"
                      :error-messages="lotErrors[(item.raw || item).isNew ? (item.raw || item).temp_id : (item.raw || item).id]?.lot_number"
                    >
                      <template #append-inner>
                        <VBtn
                          icon="tabler-barcode"
                          variant="text"
                          size="x-small"
                          class="text-medium-emphasis"
                          @click.stop="openScanner(item.raw || item)"
                        >
                          <VIcon icon="tabler-barcode" size="16" />
                          <VTooltip activator="parent" location="top">Escanear código de lote</VTooltip>
                        </VBtn>
                      </template>
                    </AppTextField>
                  </VCol>
                  <VCol :cols="hideLocationField ? 6 : 4">
                    <span class="field-caption text-medium-emphasis mb-1 d-block">Vencimiento</span>
                    <AppTextField
                      v-model="(item.raw || item).expiration_date"
                      type="date"
                      placeholder="Sin vencimiento"
                      variant="outlined"
                      density="compact"
                      clearable
                      class="tabular-input"
                      hide-details="auto"
                      :error-messages="lotErrors[(item.raw || item).isNew ? (item.raw || item).temp_id : (item.raw || item).id]?.expiration_date"
                    />
                  </VCol>
                  <VCol v-if="!hideLocationField" cols="4">
                    <span class="field-caption text-medium-emphasis mb-1 d-block">Ubicación</span>
                    <VAutocomplete
                      v-model="(item.raw || item).location"
                      :items="props.locations"
                      item-title="name"
                      item-value="name"
                      placeholder="Seleccionar..."
                      variant="outlined"
                      density="compact"
                      hide-details="auto"
                      :error-messages="lotErrors[(item.raw || item).isNew ? (item.raw || item).temp_id : (item.raw || item).id]?.location"
                    />
                  </VCol>
                  <VCol v-if="showVariantSelector" cols="12" sm="6">
                    <span class="field-caption text-medium-emphasis mb-1 d-block">Variante</span>
                    <VSelect
                      v-model="(item.raw || item).product_variant_id"
                      :items="availableVariants"
                      :item-title="formatVariantLabel"
                      item-value="id"
                      placeholder="Sin variante"
                      variant="outlined"
                      density="compact"
                      clearable
                      hide-details
                    />
                  </VCol>
                  <VCol cols="12" :sm="(item.raw || item).status && (item.raw || item).status !== 'available' ? 5 : (showVariantSelector ? 6 : 12)">
                    <span class="field-caption text-medium-emphasis mb-1 d-block">Estado</span>
                    <VSelect
                      v-model="(item.raw || item).status"
                      :items="LOT_STATUS_OPTIONS"
                      item-title="title"
                      item-value="value"
                      variant="outlined"
                      density="compact"
                      hide-details
                    />
                  </VCol>
                  <VCol v-if="(item.raw || item).status && (item.raw || item).status !== 'available'" cols="12" sm="7">
                    <span class="field-caption text-warning mb-1 d-block">Motivo (no vendible)</span>
                    <AppTextField
                      v-model="(item.raw || item).status_reason"
                      placeholder="Motivo de cuarentena, retiro o vencimiento..."
                      variant="outlined"
                      density="compact"
                      hide-details
                    />
                  </VCol>
                </VRow>
              </template>

              <template #item.original_stock="{ item }">
                <span v-if="!(item.raw || item).isNew" class="id-mono text-medium-emphasis">
                  {{ formatQty(originalLots.find(l => l.id === (item.raw || item).id)?.quantity || 0) }}
                </span>
                <VChip v-else color="success" variant="tonal" size="x-small" class="font-weight-semibold">
                  Nuevo
                </VChip>
              </template>

              <template #item.quantity="{ item }">
                <AppTextField
                  v-model.number="(item.raw || item).quantity"
                  type="number"
                  min="0"
                  variant="outlined"
                  density="compact"
                  class="tabular-input lot-qty-input"
                  hide-details
                />
              </template>

              <template #item.actions="{ item }">
                <IconBtn
                  v-if="(item.raw || item).isNew"
                  color="error"
                  size="small"
                  @click="handleRemoveNewLot((item.raw || item).temp_id)"
                >
                  <VIcon icon="tabler-trash" size="18" />
                  <VTooltip activator="parent" location="top">Quitar lote</VTooltip>
                </IconBtn>
                <IconBtn
                  v-else
                  color="warning"
                  size="small"
                  :disabled="(item.raw || item).quantity === 0"
                  @click="handleClearLotQuantity(item.raw || item)"
                >
                  <VIcon icon="tabler-trash-x" size="18" />
                  <VTooltip activator="parent" location="top">Dejar en cero</VTooltip>
                </IconBtn>
              </template>

              <template #no-data>
                <div class="text-center py-8">
                  <VIcon icon="tabler-package-off" size="36" class="mb-2 text-medium-emphasis opacity-50" />
                  <div class="text-caption text-medium-emphasis">
                    No hay lotes registrados
                  </div>
                </div>
              </template>
            </VDataTable>
          </VCard>
        </div>

        <!-- Vista móvil -->
        <div class="d-block d-md-none">
          <div class="d-flex flex-column gap-3">
            <VCard
              v-for="item in distributedLots"
              :key="item.isNew ? item.temp_id : item.id"
              variant="outlined"
              class="pa-4 bg-surface rounded-lg"
            >
              <div class="d-flex justify-space-between align-center mb-3">
                <div class="d-flex align-center gap-2">
                  <VChip
                    v-if="item.isNew"
                    color="success"
                    variant="tonal"
                    size="x-small"
                    class="font-weight-semibold"
                  >
                    Nuevo ingreso
                  </VChip>
                  <span v-else class="text-caption text-medium-emphasis tabular-cell">
                    Sistema: {{ formatQty(originalLots.find(l => l.id === item.id)?.quantity || 0) }}
                  </span>
                </div>
                <IconBtn
                  :color="item.isNew ? 'error' : 'warning'"
                  size="small"
                  @click="item.isNew ? handleRemoveNewLot(item.temp_id) : handleClearLotQuantity(item)"
                >
                  <VIcon :icon="item.isNew ? 'tabler-trash' : 'tabler-trash-x'" size="18" />
                </IconBtn>
              </div>

              <VRow dense>
                <VCol cols="12">
                  <span class="field-caption text-medium-emphasis mb-1 d-block">Número de lote</span>
                  <AppTextField
                    v-model="item.lot_number"
                    placeholder="N.º de lote"
                    variant="outlined"
                    density="compact"
                    class="tabular-input"
                    :error-messages="lotErrors[item.isNew ? item.temp_id : item.id]?.lot_number"
                  >
                    <template #append-inner>
                      <VBtn
                        icon="tabler-barcode"
                        variant="text"
                        size="x-small"
                        class="text-medium-emphasis"
                        @click.stop="openScanner(item)"
                      >
                        <VIcon icon="tabler-barcode" size="16" />
                        <VTooltip activator="parent" location="top">Escanear código de lote</VTooltip>
                      </VBtn>
                    </template>
                  </AppTextField>
                </VCol>
                <VCol :cols="hideLocationField ? 12 : 6">
                  <span class="field-caption text-medium-emphasis mb-1 d-block">Vencimiento</span>
                  <AppTextField
                    v-model="item.expiration_date"
                    type="date"
                    placeholder="Sin vencimiento"
                    variant="outlined"
                    density="compact"
                    clearable
                    class="tabular-input"
                    :error-messages="lotErrors[item.isNew ? item.temp_id : item.id]?.expiration_date"
                  />
                </VCol>
                <VCol v-if="!hideLocationField" cols="6">
                  <span class="field-caption text-medium-emphasis mb-1 d-block">Ubicación</span>
                  <VAutocomplete
                    v-model="item.location"
                    :items="props.locations"
                    item-title="name"
                    item-value="name"
                    placeholder="Seleccionar..."
                    variant="outlined"
                    density="compact"
                    :error-messages="lotErrors[item.isNew ? item.temp_id : item.id]?.location"
                  />
                </VCol>
                <VCol v-if="showVariantSelector" cols="12">
                  <span class="field-caption text-medium-emphasis mb-1 d-block">Variante</span>
                  <VSelect
                    v-model="item.product_variant_id"
                    :items="availableVariants"
                    :item-title="formatVariantLabel"
                    item-value="id"
                    placeholder="Sin variante"
                    variant="outlined"
                    density="compact"
                    clearable
                    hide-details
                  />
                </VCol>
                <VCol cols="12" sm="6">
                  <span class="field-caption text-medium-emphasis mb-1 d-block">Estado</span>
                  <VSelect
                    v-model="item.status"
                    :items="LOT_STATUS_OPTIONS"
                    item-title="title"
                    item-value="value"
                    variant="outlined"
                    density="compact"
                    hide-details
                  />
                </VCol>
                <VCol v-if="item.status && item.status !== 'available'" cols="12" sm="6">
                  <span class="field-caption text-warning mb-1 d-block">Motivo (no vendible)</span>
                  <AppTextField
                    v-model="item.status_reason"
                    placeholder="Motivo..."
                    variant="outlined"
                    density="compact"
                    hide-details
                  />
                </VCol>
                <VCol cols="12">
                  <span class="field-caption text-medium-emphasis mb-1 d-block">Cantidad física ({{ mobileQuantityUnit }})</span>
                  <AppTextField
                    v-model.number="item.quantity"
                    type="number"
                    min="0"
                    variant="outlined"
                    density="compact"
                    hide-details
                    class="tabular-input lot-qty-input"
                  />
                </VCol>
              </VRow>
            </VCard>
          </div>
          <div v-if="distributedLots.length === 0" class="text-center py-8 pa-4 bg-surface rounded-lg border mt-3">
            <VIcon icon="tabler-package-off" size="36" class="mb-2 text-medium-emphasis opacity-50" />
            <div class="text-caption text-medium-emphasis">No hay lotes registrados</div>
          </div>
        </div>
      </div>

      <!-- Footer fijo alineado a la derecha -->
      <div class="drawer-footer d-flex flex-column flex-sm-row align-stretch align-sm-center justify-end gap-2 px-5 py-3 border-t bg-surface flex-shrink-0">
        <VBtn
          variant="text"
          color="default"
          class="text-medium-emphasis"
          @click="closeDialog"
        >
          Regresar
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          class="font-weight-semibold px-5"
          :disabled="!canSave"
          @click="handleSave"
        >
          Finalizar distribución
        </VBtn>
      </div>
    </div>

    <BarcodeScannerDialog
      v-model="isScannerVisible"
      @scan="handleScan"
    />
  </VNavigationDrawer>
</template>

<style scoped>
.lot-dist-drawer {
  max-width: 100vw !important;
}

.drawer-title {
  font-size: 1.05rem;
  font-weight: 600;
  line-height: 1.25;
}

.product-heading {
  font-size: 0.95rem;
  font-weight: 600;
  line-height: 1.3;
}

.kpi-mini {
  border-radius: 12px !important;
}

.mt-0-5 {
  margin-top: 2px !important;
}

.id-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-size: 0.75rem;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.tabular-cell {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.tabular-input :deep(input) {
  font-variant-numeric: tabular-nums;
}

.lot-qty-input :deep(input) {
  font-weight: 600;
  text-align: end;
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

:global(.v-theme--dark) .lab-badge {
  background-color: rgba(var(--v-theme-primary), 0.16);
}

.neutral-summary-chip {
  background-color: rgba(var(--v-theme-on-surface), 0.06);
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.field-caption {
  font-size: 0.72rem;
  font-weight: 500;
}

.border-b {
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.table-standard :deep(.v-data-table-header),
.table-standard :deep(thead) {
  background-color: rgba(var(--v-theme-on-surface), 0.03);
}

.table-standard :deep(th) {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
  font-size: 0.75rem !important;
  font-weight: 600 !important;
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.table-standard :deep(td) {
  padding-block: 8px !important;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.12) !important;
}

.truncate {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.gap-2 {
  gap: 8px !important;
}

.gap-3 {
  gap: 12px !important;
}

@media (max-width: 600px) {
  .lot-dist-drawer {
    width: 100% !important;
  }
}
</style>
