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
    :width="1020"
    :scrim="true"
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
        <!-- Fila superior: identidad compacta del producto + 3 KPIs -->
        <VRow dense class="mb-3 align-stretch">
          <VCol cols="12" md="6" class="d-flex">
            <VCard variant="outlined" class="px-4 py-3 bg-surface rounded-lg w-100 d-flex flex-column justify-center min-width-0">
              <div class="d-flex align-center gap-2 mb-1 flex-wrap">
                <span v-if="props.productId" class="id-mono text-medium-emphasis">
                  ID #{{ props.productId }}
                </span>
                <span v-if="props.laboratory" class="lab-badge truncate" style="max-inline-size: 220px;">
                  {{ props.laboratory }}
                </span>
              </div>
              <h3 class="product-heading text-high-emphasis text-truncate mb-0" :title="props.productName">
                {{ props.productName }}
              </h3>
            </VCard>
          </VCol>

          <!-- Stock objetivo -->
          <VCol cols="4" md="2" class="d-flex">
            <VCard variant="outlined" class="kpi-mini px-3 py-2 bg-surface rounded-lg w-100 d-flex flex-column justify-center">
              <span class="text-caption text-medium-emphasis">Objetivo</span>
              <div class="kpi-value text-high-emphasis tabular-cell">
                {{ formatQty(objective) }}
              </div>
            </VCard>
          </VCol>

          <!-- Total asignado -->
          <VCol cols="4" md="2" class="d-flex">
            <VCard variant="outlined" class="kpi-mini px-3 py-2 bg-surface rounded-lg w-100 d-flex flex-column justify-center">
              <span class="text-caption text-medium-emphasis">Asignado</span>
              <div class="kpi-value text-high-emphasis tabular-cell">
                {{ formatQty(totalDistributed) }}
              </div>
            </VCard>
          </VCol>

          <!-- Diferencia -->
          <VCol cols="4" md="2" class="d-flex">
            <VCard variant="outlined" class="kpi-mini px-3 py-2 bg-surface rounded-lg w-100 d-flex flex-column justify-center">
              <span class="text-caption text-medium-emphasis">Diferencia</span>
              <div
                class="kpi-value tabular-cell"
                :class="Math.abs(discrepancy) < 0.0001 ? 'text-high-emphasis' : (isPhysicalAdjustment ? 'text-warning' : 'text-error')"
              >
                {{ discrepancy > 0 ? '+' : '' }}{{ formatQty(discrepancy) }}
              </div>
            </VCard>
          </VCol>
        </VRow>

        <!-- Modo de operación + chips de resumen -->
        <VCard variant="outlined" class="px-4 py-3 mb-4 bg-surface rounded-lg">
          <div class="d-flex flex-column flex-md-row align-start align-md-center justify-space-between gap-3">
            <!-- Selector segmentado inequívoco -->
            <div v-if="props.mode === 'adjustment'" class="d-flex flex-column gap-1">
              <div class="mode-segmented d-inline-flex align-center rounded-lg" role="group" aria-label="Modo de operación">
                <button
                  type="button"
                  class="mode-btn"
                  :class="{ 'mode-btn--active': !isPhysicalAdjustment }"
                  @click="isPhysicalAdjustment = false"
                >
                  Redistribuir stock
                </button>
                <button
                  type="button"
                  class="mode-btn"
                  :class="{ 'mode-btn--active mode-btn--warning': isPhysicalAdjustment }"
                  @click="isPhysicalAdjustment = true"
                >
                  Ajuste físico (conteo / merma)
                </button>
              </div>
              <span class="text-caption text-medium-emphasis">
                {{ isPhysicalAdjustment
                  ? 'Permite cambiar el stock total hacia arriba (sobrante) o hacia abajo (merma). Requiere motivo.'
                  : 'Mueve cantidades entre lotes manteniendo fijo el total. La diferencia debe ser 0.' }}
              </span>
            </div>

            <!-- Resumen físico / ATP / bloqueado -->
            <div class="d-flex flex-wrap align-center gap-2">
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
            </div>
          </div>

          <div v-if="props.mode === 'adjustment' && isPhysicalAdjustment" class="mt-3 pt-3 border-t">
            <AppTextField
              v-model="adjustmentReason"
              label="Motivo del ajuste físico (Kardex)"
              placeholder="Ej. Merma, conteo cíclico, rotura, sobrante..."
              variant="outlined"
              density="compact"
              hide-details="auto"
              :error-messages="adjustmentReasonError"
            />
          </div>
        </VCard>

        <!-- Cabecera de la sección de lotes -->
        <div class="d-flex align-center justify-space-between mb-2">
          <div class="d-flex align-center gap-2">
            <span class="section-title text-high-emphasis">Lotes del producto</span>
            <span class="text-caption text-medium-emphasis tabular-cell">
              ({{ distributedLots.length }} {{ distributedLots.length === 1 ? 'lote' : 'lotes' }})
            </span>
          </div>
          <VBtn
            color="primary"
            variant="tonal"
            size="small"
            prepend-icon="tabler-plus"
            class="font-weight-semibold"
            @click="handleAddNewLot"
          >
            Añadir lote
          </VBtn>
        </div>

        <!-- Tabla compacta escritorio (1 fila editable por lote) -->
        <div class="d-none d-md-block">
          <VCard variant="outlined" class="bg-surface rounded-lg overflow-hidden">
            <div class="table-responsive">
              <table class="lots-inline-table w-100">
                <thead>
                  <tr>
                    <th class="col-lot">Lote</th>
                    <th class="col-exp">Vencimiento</th>
                    <th v-if="!hideLocationField" class="col-loc">Ubicación</th>
                    <th class="col-status">Estado</th>
                    <th class="col-sys text-end">Sist.</th>
                    <th class="col-qty text-end">Cantidad</th>
                    <th class="col-action" />
                  </tr>
                </thead>
                <tbody v-if="distributedLots.length > 0">
                  <template
                    v-for="item in distributedLots"
                    :key="item.isNew ? item.temp_id : item.id"
                  >
                    <tr class="lot-row">
                      <td class="col-lot">
                        <AppTextField
                          v-model="item.lot_number"
                          placeholder="N.º de lote"
                          variant="outlined"
                          density="compact"
                          class="lot-mono-input"
                          hide-details="auto"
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
                              <VIcon icon="tabler-barcode" size="15" />
                              <VTooltip activator="parent" location="top">Escanear código</VTooltip>
                            </VBtn>
                          </template>
                        </AppTextField>
                      </td>
                      <td class="col-exp">
                        <AppTextField
                          v-model="item.expiration_date"
                          type="date"
                          variant="outlined"
                          density="compact"
                          class="tabular-input"
                          hide-details="auto"
                          :error-messages="lotErrors[item.isNew ? item.temp_id : item.id]?.expiration_date"
                        />
                      </td>
                      <td v-if="!hideLocationField" class="col-loc">
                        <VAutocomplete
                          v-model="item.location"
                          :items="props.locations"
                          item-title="name"
                          item-value="name"
                          placeholder="Seleccionar"
                          variant="outlined"
                          density="compact"
                          hide-details="auto"
                          :error-messages="lotErrors[item.isNew ? item.temp_id : item.id]?.location"
                        />
                      </td>
                      <td class="col-status">
                        <VSelect
                          v-model="item.status"
                          :items="LOT_STATUS_OPTIONS"
                          item-title="title"
                          item-value="value"
                          variant="outlined"
                          density="compact"
                          hide-details
                        />
                      </td>
                      <td class="col-sys text-end">
                        <span v-if="!item.isNew" class="id-mono text-medium-emphasis">
                          {{ formatQty(originalLots.find(l => l.id === item.id)?.quantity || 0) }}
                        </span>
                        <VChip v-else color="success" variant="tonal" size="x-small" class="font-weight-semibold">
                          Nuevo
                        </VChip>
                      </td>
                      <td class="col-qty">
                        <AppTextField
                          v-model.number="item.quantity"
                          type="number"
                          min="0"
                          variant="outlined"
                          density="compact"
                          class="tabular-input lot-qty-input"
                          hide-details
                        />
                      </td>
                      <td class="col-action text-center">
                        <IconBtn
                          size="small"
                          class="delete-lot-btn"
                          @click="item.isNew ? handleRemoveNewLot(item.temp_id) : handleClearLotQuantity(item)"
                          :disabled="!item.isNew && item.quantity === 0"
                        >
                          <VIcon :icon="item.isNew ? 'tabler-trash' : 'tabler-trash-x'" size="17" />
                          <VTooltip activator="parent" location="top">
                            {{ item.isNew ? 'Quitar lote' : 'Dejar en cero' }}
                          </VTooltip>
                        </IconBtn>
                      </td>
                    </tr>
                    <!-- Fila auxiliar solo si se requiere variante o motivo de bloqueo -->
                    <tr
                      v-if="showVariantSelector || (item.status && item.status !== 'available')"
                      class="lot-subrow"
                    >
                      <td :colspan="hideLocationField ? 6 : 7" class="px-3 pb-2 pt-0">
                        <VRow dense>
                          <VCol v-if="showVariantSelector" cols="12" sm="4">
                            <VSelect
                              v-model="item.product_variant_id"
                              :items="availableVariants"
                              :item-title="formatVariantLabel"
                              item-value="id"
                              label="Variante"
                              placeholder="Sin variante"
                              variant="outlined"
                              density="compact"
                              clearable
                              hide-details
                            />
                          </VCol>
                          <VCol
                            v-if="item.status && item.status !== 'available'"
                            cols="12"
                            :sm="showVariantSelector ? 8 : 12"
                          >
                            <AppTextField
                              v-model="item.status_reason"
                              placeholder="Motivo del estado (cuarentena, retiro o vencimiento)"
                              variant="outlined"
                              density="compact"
                              hide-details
                            />
                          </VCol>
                        </VRow>
                      </td>
                    </tr>
                  </template>
                </tbody>
                <tbody v-else>
                  <tr>
                    <td :colspan="hideLocationField ? 6 : 7" class="text-center py-8">
                      <VIcon icon="tabler-package-off" size="34" class="mb-2 text-medium-emphasis opacity-50" />
                      <div class="text-caption text-medium-emphasis">
                        No hay lotes registrados. Usa «Añadir lote» para crear el primero.
                      </div>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </VCard>
        </div>

        <!-- Vista móvil / tablet estrecha (< 960px) en 2 líneas limpias -->
        <div class="d-block d-md-none">
          <div class="d-flex flex-column gap-2">
            <VCard
              v-for="item in distributedLots"
              :key="item.isNew ? item.temp_id : item.id"
              variant="outlined"
              class="pa-3 bg-surface rounded-lg"
            >
              <div class="d-flex justify-space-between align-center mb-2">
                <div class="d-flex align-center gap-2">
                  <VChip
                    v-if="item.isNew"
                    color="success"
                    variant="tonal"
                    size="x-small"
                    class="font-weight-semibold"
                  >
                    Nuevo
                  </VChip>
                  <span v-else class="text-caption text-medium-emphasis tabular-cell">
                    Sist.: {{ formatQty(originalLots.find(l => l.id === item.id)?.quantity || 0) }}
                  </span>
                </div>
                <IconBtn
                  size="small"
                  class="delete-lot-btn"
                  :disabled="!item.isNew && item.quantity === 0"
                  @click="item.isNew ? handleRemoveNewLot(item.temp_id) : handleClearLotQuantity(item)"
                >
                  <VIcon :icon="item.isNew ? 'tabler-trash' : 'tabler-trash-x'" size="17" />
                </IconBtn>
              </div>

              <VRow dense>
                <VCol cols="6">
                  <span class="field-caption text-medium-emphasis mb-1 d-block">Lote</span>
                  <AppTextField
                    v-model="item.lot_number"
                    placeholder="N.º de lote"
                    variant="outlined"
                    density="compact"
                    class="lot-mono-input"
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
                        <VIcon icon="tabler-barcode" size="15" />
                      </VBtn>
                    </template>
                  </AppTextField>
                </VCol>
                <VCol cols="6">
                  <span class="field-caption text-medium-emphasis mb-1 d-block">Cantidad ({{ mobileQuantityUnit }})</span>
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
                <VCol :cols="hideLocationField ? 6 : 4">
                  <span class="field-caption text-medium-emphasis mb-1 d-block">Vencimiento</span>
                  <AppTextField
                    v-model="item.expiration_date"
                    type="date"
                    variant="outlined"
                    density="compact"
                    class="tabular-input"
                    hide-details="auto"
                    :error-messages="lotErrors[item.isNew ? item.temp_id : item.id]?.expiration_date"
                  />
                </VCol>
                <VCol v-if="!hideLocationField" cols="4">
                  <span class="field-caption text-medium-emphasis mb-1 d-block">Ubicación</span>
                  <VAutocomplete
                    v-model="item.location"
                    :items="props.locations"
                    item-title="name"
                    item-value="name"
                    placeholder="Seleccionar"
                    variant="outlined"
                    density="compact"
                    hide-details="auto"
                    :error-messages="lotErrors[item.isNew ? item.temp_id : item.id]?.location"
                  />
                </VCol>
                <VCol :cols="hideLocationField ? 6 : 4">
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
                <VCol v-if="showVariantSelector" cols="12">
                  <VSelect
                    v-model="item.product_variant_id"
                    :items="availableVariants"
                    :item-title="formatVariantLabel"
                    item-value="id"
                    label="Variante"
                    placeholder="Sin variante"
                    variant="outlined"
                    density="compact"
                    clearable
                    hide-details
                  />
                </VCol>
                <VCol v-if="item.status && item.status !== 'available'" cols="12">
                  <AppTextField
                    v-model="item.status_reason"
                    placeholder="Motivo del estado (no vendible)"
                    variant="outlined"
                    density="compact"
                    hide-details
                  />
                </VCol>
              </VRow>
            </VCard>
          </div>
          <div v-if="distributedLots.length === 0" class="text-center py-8 pa-4 bg-surface rounded-lg border mt-2">
            <VIcon icon="tabler-package-off" size="34" class="mb-2 text-medium-emphasis opacity-50" />
            <div class="text-caption text-medium-emphasis">No hay lotes registrados</div>
          </div>
        </div>
      </div>

      <!-- Footer fijo alineado a la derecha -->
      <div class="drawer-footer d-flex flex-column flex-sm-row align-stretch align-sm-center justify-end gap-2 px-5 py-3 border-t bg-surface flex-shrink-0">
        <VBtn
          variant="text"
          color="default"
          height="38"
          class="text-medium-emphasis"
          @click="closeDialog"
        >
          Regresar
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          height="38"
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
/* Asegurar que el drawer y su scrim queden por encima del botón flotante de ayuda (z-index: 1005) */
:global(.v-navigation-drawer.lot-dist-drawer) {
  z-index: 1200 !important;
  max-width: 100vw !important;
}

:global(.v-navigation-drawer__scrim) {
  z-index: 1199;
}

.drawer-title {
  font-size: 1.05rem;
  font-weight: 600;
  line-height: 1.25;
}

.product-heading {
  font-size: 0.96rem;
  font-weight: 600;
  line-height: 1.3;
}

.section-title {
  font-size: 0.875rem;
  font-weight: 600;
  line-height: 1.3;
}

.kpi-mini {
  border-radius: 12px !important;
}

.kpi-value {
  font-size: 1.15rem;
  font-weight: 700;
  line-height: 1.25;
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

.lot-mono-input :deep(input) {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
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

.mode-segmented {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background-color: rgba(var(--v-theme-on-surface), 0.04);
  padding: 2px;
  gap: 2px;
}

.mode-btn {
  border: 0;
  background: transparent;
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  font-size: 0.78rem;
  font-weight: 500;
  padding: 5px 12px;
  border-radius: 6px;
  cursor: pointer;
  white-space: nowrap;
  transition: background-color 0.15s ease, color 0.15s ease;
}

.mode-btn:hover {
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
}

.mode-btn--active {
  background-color: rgb(var(--v-theme-surface));
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
  font-weight: 600;
  box-shadow: 0 1px 2px rgba(0, 0, 0, 0.08);
}

.mode-btn--warning {
  color: rgb(var(--v-theme-warning));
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

.table-responsive {
  width: 100%;
  overflow-x: auto;
}

.lots-inline-table {
  border-collapse: collapse;
  width: 100%;
}

.lots-inline-table thead {
  background-color: rgba(var(--v-theme-on-surface), 0.03);
}

.lots-inline-table th {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  font-size: 0.75rem;
  font-weight: 600;
  text-align: left;
  padding: 10px 8px;
  white-space: nowrap;
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.lots-inline-table td {
  padding: 8px;
  vertical-align: middle;
}

.lot-row {
  border-bottom: 1px solid rgba(var(--v-border-color), 0.14);
  transition: background-color 0.12s ease;
}

.lot-row:hover {
  background-color: rgba(var(--v-theme-on-surface), 0.025);
}

.lot-subrow {
  border-bottom: 1px solid rgba(var(--v-border-color), 0.14);
  background-color: rgba(var(--v-theme-on-surface), 0.015);
}

.col-lot {
  min-width: 170px;
}

.col-exp {
  width: 152px;
  white-space: nowrap;
}

.col-loc {
  min-width: 160px;
}

.col-status {
  width: 145px;
}

.col-sys {
  width: 68px;
  white-space: nowrap;
}

.col-qty {
  width: 108px;
}

.col-action {
  width: 44px;
}

.delete-lot-btn {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  transition: color 0.15s ease;
}

.delete-lot-btn:hover:not(:disabled) {
  color: rgb(var(--v-theme-error));
}

.truncate {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.gap-1 {
  gap: 4px !important;
}

.gap-2 {
  gap: 8px !important;
}

.gap-3 {
  gap: 12px !important;
}

@media (max-width: 960px) {
  :global(.v-navigation-drawer.lot-dist-drawer) {
    width: 100% !important;
  }
}
</style>
