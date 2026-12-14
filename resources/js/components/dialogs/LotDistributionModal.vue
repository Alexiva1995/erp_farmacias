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
    const unit = effectiveProduct.value.unit_of_measure || "und";
    if (presentation > 1) {
      const packName = effectiveProduct.value.pack_unit_name || "PAQ.";
      return `${packName} (${presentation} ${unit})`;
    }
    return String(unit).toUpperCase();
  }
  return "UNID.";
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
  <VDialog
    v-model="isVisible"
    max-width="1200"
    persistent
    :fullscreen="$vuetify.display.xs"
    transition="dialog-bottom-transition"
    class="premium-dialog"
  >
    <VCard class="detail-dialog-card rounded-xl overflow-hidden border-0 shadow-xl bg-surface">
      <!-- Cabecera Premium -->
      <VCardTitle class="pa-0">
        <div class="header-gradient pa-4 d-flex align-center shadow-sm">
          <VAvatar
            color="white"
            variant="flat"
            size="40"
            class="me-3 elevation-1 rounded-lg"
          >
            <VIcon icon="tabler-truck-delivery" size="24" class="modal-avatar-icon" />
          </VAvatar>
          <div class="d-flex flex-column leading-none text-white">
            <h2 class="text-h6 font-weight-black leading-tight mb-0 uppercase">
              Ajustar Stock por Lotes
            </h2>
            <span class="text-super-xs opacity-75 font-weight-bold uppercase letter-spacing-1">
              Logística Interna • Distribución de Existencias
            </span>
          </div>
          <VSpacer />
          <VBtn
            icon="tabler-x"
            variant="tonal"
            color="white"
            size="small"
            class="rounded-lg"
            @click="closeDialog"
          />
        </div>
      </VCardTitle>

      <VProgressLinear
        v-if="isLoadingLots"
        indeterminate
        color="primary"
        height="3"
      />

      <VCardText class="pa-4 pa-sm-6 bg-light overflow-y-auto" style="max-height: 75vh;">
        <!-- Fila Única: Perfil del Producto + Resumen de Métricas -->
        <VRow dense class="mb-4 align-stretch">
          <!-- Card de Producto con Botón Agregar -->
          <VCol cols="12" md="6" class="d-flex">
            <VCard variant="flat" class="pa-3 bg-white rounded-xl border shadow-sm w-100 d-flex align-center justify-space-between gap-3">
              <div class="min-width-0">
                <div class="d-flex align-center gap-2 mb-1">
                  <span v-if="props.productId" class="text-super-xs font-weight-black text-primary uppercase letter-spacing-1">
                    ID #{{ props.productId }}
                  </span>
                  <span v-if="props.laboratory" class="text-super-xs text-disabled">|</span>
                  <span v-if="props.laboratory" class="text-super-xs font-weight-bold text-disabled uppercase truncate" style="max-inline-size: 180px;">
                    {{ props.laboratory }}
                  </span>
                </div>
                <h3 class="text-subtitle-1 font-weight-black text-high-emphasis leading-tight uppercase truncate">
                  {{ props.productName }}
                </h3>
              </div>
              <VBtn
                color="primary"
                icon="tabler-plus"
                variant="flat"
                size="default"
                class="rounded-lg shadow-primary flex-shrink-0"
                @click="handleAddNewLot"
              >
                <VIcon icon="tabler-plus" size="20" />
                <VTooltip activator="parent">Añadir Lote</VTooltip>
              </VBtn>
            </VCard>
          </VCol>

          <!-- Stock Objetivo -->
          <VCol cols="4" md="2" class="d-flex">
            <VCard variant="flat" class="pa-2 bg-white text-center rounded-xl border shadow-sm w-100 d-flex flex-column justify-center border-l-primary">
              <span class="text-super-xs font-weight-black text-disabled d-block uppercase mb-1 letter-spacing-1">Objetivo</span>
              <div class="text-h5 font-weight-black text-primary leading-none">
                {{ formatQty(objective) }}
              </div>
            </VCard>
          </VCol>
          
          <!-- Total Asignado -->
          <VCol cols="4" md="2" class="d-flex">
            <VCard variant="flat" class="pa-2 bg-white text-center rounded-xl border shadow-sm w-100 d-flex flex-column justify-center">
              <span class="text-super-xs font-weight-black text-disabled d-block uppercase mb-1 letter-spacing-1">Asignado</span>
              <div class="text-h5 font-weight-black text-info leading-none">
                {{ formatQty(totalDistributed) }}
              </div>
            </VCard>
          </VCol>

          <!-- Diferencia -->
          <VCol cols="4" md="2" class="d-flex">
            <VCard variant="flat" class="pa-2 bg-white text-center rounded-xl border shadow-sm w-100 d-flex flex-column justify-center">
              <span class="text-super-xs font-weight-black text-disabled d-block uppercase mb-1 letter-spacing-1">Diferencia</span>
              <div 
                class="text-h5 font-weight-black leading-none"
                :class="Math.abs(discrepancy) < 0.0001 ? 'text-success' : (isPhysicalAdjustment ? 'text-warning' : 'text-error')"
              >
                {{ discrepancy > 0 ? '+' : '' }}{{ formatQty(discrepancy) }}
              </div>
            </VCard>
          </VCol>
        </VRow>

        <!-- Desglose Físico vs ATP vs Bloqueado + Modo Ajuste Físico -->
        <VCard variant="flat" class="pa-3 mb-4 bg-white rounded-xl border shadow-sm">
          <VRow dense class="align-center">
            <VCol cols="12" md="6" class="d-flex flex-wrap align-center gap-2">
              <VChip color="primary" variant="tonal" size="small" class="font-weight-bold">
                Físico Total: {{ formatQty(totalPhysicalStock) }}
              </VChip>
              <VChip color="success" variant="tonal" size="small" class="font-weight-bold">
                Disponible (ATP): {{ formatQty(availableAtpStock) }}
              </VChip>
              <VChip :color="blockedStock > 0 ? 'warning' : 'secondary'" variant="tonal" size="small" class="font-weight-bold">
                Bloqueado: {{ formatQty(blockedStock) }}
              </VChip>
            </VCol>
            <VCol v-if="props.mode === 'adjustment'" cols="12" md="6" class="d-flex justify-md-end">
              <VSwitch
                v-model="isPhysicalAdjustment"
                label="Modo Ajuste Físico (Merma / Conteo)"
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

        <!-- Tabla Escritorio Premium -->
        <div class="d-none d-md-block">
          <VCard variant="flat" class="bg-white rounded-xl border shadow-sm overflow-hidden">
            <VDataTable
              :headers="[
                { title: 'Información del Lote', key: 'info', sortable: false },
                { title: 'Sist.', key: 'original_stock', sortable: false, align: 'center', width: '100px' },
                { title: 'Cantidad', key: 'quantity', sortable: false, align: 'center', width: '150px' },
                { title: '', key: 'actions', sortable: false, align: 'center', width: '70px' },
              ]"
              :items="distributedLots"
              :loading="isLoadingLots"
              :item-value="item => item.isNew ? item.temp_id : item.id"
              density="comfortable"
              class="table-standard"
              hide-default-footer
            >
              <template #item.info="{ item }">
                <VRow dense class="py-2">
                  <VCol :cols="hideLocationField ? 6 : 4">
                    <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Lote</span>
                    <AppTextField
                      v-model="(item.raw || item).lot_number"
                      placeholder="Nº..."
                      variant="outlined"
                      density="comfortable"
                      class="rounded-lg font-weight-black"
                      hide-details="auto"
                      :error-messages="lotErrors[(item.raw || item).isNew ? (item.raw || item).temp_id : (item.raw || item).id]?.lot_number"
                    >
                      <template #append-inner>
                        <VBtn
                          icon="tabler-barcode"
                          variant="text"
                          size="x-small"
                          color="primary"
                          @click.stop="openScanner(item.raw || item)"
                        >
                          <VIcon icon="tabler-barcode" size="18" />
                          <VTooltip activator="parent" location="top">Escanear código de lote</VTooltip>
                        </VBtn>
                      </template>
                    </AppTextField>
                  </VCol>
                  <VCol :cols="hideLocationField ? 6 : 4">
                    <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Vencimiento</span>
                    <AppTextField
                      v-model="(item.raw || item).expiration_date"
                      type="date"
                      placeholder="Sin vencimiento"
                      variant="outlined"
                      density="comfortable"
                      clearable
                      class="rounded-lg font-weight-black"
                      hide-details="auto"
                      :error-messages="lotErrors[(item.raw || item).isNew ? (item.raw || item).temp_id : (item.raw || item).id]?.expiration_date"
                    />
                  </VCol>
                  <VCol v-if="!hideLocationField" cols="4">
                    <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Ubicación</span>
                    <VAutocomplete
                      v-model="(item.raw || item).location"
                      :items="props.locations"
                      item-title="name"
                      item-value="name"
                      placeholder="SEL..."
                      variant="outlined"
                      density="comfortable"
                      class="rounded-lg font-weight-black"
                      hide-details="auto"
                      :error-messages="lotErrors[(item.raw || item).isNew ? (item.raw || item).temp_id : (item.raw || item).id]?.location"
                    />
                  </VCol>
                  <VCol v-if="showVariantSelector" cols="12" sm="6">
                    <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Variante</span>
                    <VSelect
                      v-model="(item.raw || item).product_variant_id"
                      :items="availableVariants"
                      :item-title="formatVariantLabel"
                      item-value="id"
                      placeholder="Sin variante"
                      variant="outlined"
                      density="compact"
                      clearable
                      class="rounded-lg font-weight-bold"
                      hide-details
                    />
                  </VCol>
                  <VCol cols="12" :sm="(item.raw || item).status && (item.raw || item).status !== 'available' ? 5 : (showVariantSelector ? 6 : 12)">
                    <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Estado</span>
                    <VSelect
                      v-model="(item.raw || item).status"
                      :items="LOT_STATUS_OPTIONS"
                      item-title="title"
                      item-value="value"
                      variant="outlined"
                      density="compact"
                      class="rounded-lg font-weight-bold"
                      hide-details
                    />
                  </VCol>
                  <VCol v-if="(item.raw || item).status && (item.raw || item).status !== 'available'" cols="12" sm="7">
                    <span class="text-super-xs font-weight-black text-warning uppercase mb-1 d-block">Motivo (no vendible)</span>
                    <AppTextField
                      v-model="(item.raw || item).status_reason"
                      placeholder="Motivo de cuarentena, retiro o vencimiento..."
                      variant="outlined"
                      density="compact"
                      class="rounded-lg"
                      hide-details
                    />
                  </VCol>
                </VRow>
              </template>

              <template #item.original_stock="{ item }">
                <VChip v-if="!(item.raw || item).isNew" color="primary" variant="tonal" size="small" class="font-weight-black rounded-lg">
                  {{ formatQty(originalLots.find(l => l.id === (item.raw || item).id)?.quantity || 0) }}
                </VChip>
                <VChip v-else color="success" variant="flat" size="x-small" class="font-weight-black uppercase shadow-sm rounded-lg">
                  NUEVO
                </VChip>
              </template>

              <template #item.quantity="{ item }">
                <div class="pa-1 bg-light rounded-lg border-dashed-2">
                  <AppTextField
                    v-model.number="(item.raw || item).quantity"
                    type="number"
                    min="0"
                    variant="plain"
                    density="compact"
                    class="text-center font-weight-950 table-input-huge"
                    hide-details
                  />
                </div>
              </template>

              <template #item.actions="{ item }">
                <VBtn 
                  v-if="(item.raw || item).isNew" 
                  icon="tabler-trash"
                  color="error" 
                  variant="tonal" 
                  size="small" 
                  class="rounded-lg"
                  @click="handleRemoveNewLot((item.raw || item).temp_id)"
                />
                <VBtn 
                  v-else 
                  icon="tabler-trash-x"
                  color="warning" 
                  variant="tonal" 
                  size="small" 
                  class="rounded-lg"
                  :disabled="(item.raw || item).quantity === 0"
                  @click="handleClearLotQuantity(item.raw || item)"
                />
              </template>

              <template #no-data>
                <div class="text-center py-8">
                  <VIcon icon="tabler-package-off" size="40" color="disabled" class="mb-2 opacity-50" />
                  <div class="text-xs font-weight-black text-disabled uppercase letter-spacing-1">
                    No hay lotes registrados
                  </div>
                </div>
              </template>
            </VDataTable>
          </VCard>
        </div>

        <!-- Vista Móvil Premium -->
        <div class="d-block d-md-none">
          <div class="d-flex flex-column gap-3">
            <VCard
              v-for="item in distributedLots"
              :key="item.isNew ? item.temp_id : item.id"
              variant="flat"
              class="pa-4 bg-white rounded-xl border shadow-sm"
            >
              <div class="d-flex justify-space-between align-center mb-4">
                <div class="d-flex align-center gap-2">
                  <VAvatar :color="item.isNew ? 'success' : 'primary'" variant="flat" size="24" class="shadow-sm">
                    <VIcon :icon="item.isNew ? 'tabler-plus' : 'tabler-package'" size="14" color="white" />
                  </VAvatar>
                  <span class="text-xs font-weight-black uppercase letter-spacing-1" :class="item.isNew ? 'text-success' : 'text-primary'">
                    {{ item.isNew ? 'Nuevo Ingreso' : `Sistema: ${formatQty(originalLots.find(l => l.id === item.id)?.quantity || 0)}` }}
                  </span>
                </div>
                <VBtn 
                  :color="item.isNew ? 'error' : 'warning'" 
                  size="small" 
                  variant="tonal"
                  class="rounded-lg"
                  icon="tabler-trash"
                  @click="item.isNew ? handleRemoveNewLot(item.temp_id) : handleClearLotQuantity(item)"
                />
              </div>

              <VRow dense>
                <VCol cols="12">
                  <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Número de Lote</span>
                  <AppTextField
                    v-model="item.lot_number"
                    placeholder="LOTE..."
                    variant="outlined"
                    density="comfortable"
                    class="rounded-lg font-weight-black"
                    :error-messages="lotErrors[item.isNew ? item.temp_id : item.id]?.lot_number"
                  >
                    <template #append-inner>
                      <VBtn
                        icon="tabler-barcode"
                        variant="text"
                        size="x-small"
                        color="primary"
                        @click.stop="openScanner(item)"
                      >
                        <VIcon icon="tabler-barcode" size="18" />
                        <VTooltip activator="parent" location="top">Escanear código de lote</VTooltip>
                      </VBtn>
                    </template>
                  </AppTextField>
                </VCol>
                <VCol :cols="hideLocationField ? 12 : 6">
                  <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Vencimiento</span>
                  <AppTextField
                    v-model="item.expiration_date"
                    type="date"
                    placeholder="Sin vencimiento"
                    variant="outlined"
                    density="comfortable"
                    clearable
                    class="rounded-lg font-weight-black"
                    :error-messages="lotErrors[item.isNew ? item.temp_id : item.id]?.expiration_date"
                  />
                </VCol>
                <VCol v-if="!hideLocationField" cols="6">
                  <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Ubicación</span>
                  <VAutocomplete
                    v-model="item.location"
                    :items="props.locations"
                    item-title="name"
                    item-value="name"
                    placeholder="SEL..."
                    variant="outlined"
                    density="comfortable"
                    class="rounded-lg font-weight-black"
                    :error-messages="lotErrors[item.isNew ? item.temp_id : item.id]?.location"
                  />
                </VCol>
                <VCol v-if="showVariantSelector" cols="12">
                  <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Variante</span>
                  <VSelect
                    v-model="item.product_variant_id"
                    :items="availableVariants"
                    :item-title="formatVariantLabel"
                    item-value="id"
                    placeholder="Sin variante"
                    variant="outlined"
                    density="compact"
                    clearable
                    class="rounded-lg font-weight-bold"
                    hide-details
                  />
                </VCol>
                <VCol cols="12" sm="6">
                  <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Estado</span>
                  <VSelect
                    v-model="item.status"
                    :items="LOT_STATUS_OPTIONS"
                    item-title="title"
                    item-value="value"
                    variant="outlined"
                    density="compact"
                    class="rounded-lg font-weight-bold"
                    hide-details
                  />
                </VCol>
                <VCol v-if="item.status && item.status !== 'available'" cols="12" sm="6">
                  <span class="text-super-xs font-weight-black text-warning uppercase mb-1 d-block">Motivo (no vendible)</span>
                  <AppTextField
                    v-model="item.status_reason"
                    placeholder="Motivo..."
                    variant="outlined"
                    density="compact"
                    class="rounded-lg"
                    hide-details
                  />
                </VCol>
                <VCol cols="12">
                  <div class="pa-3 bg-light rounded-xl border-dashed-2 d-flex align-center justify-space-between mt-2">
                    <span class="text-super-xs font-weight-black text-high-emphasis uppercase letter-spacing-1">Cantidad Física</span>
                    <div class="d-flex align-center gap-2">
                      <AppTextField
                        v-model.number="item.quantity"
                        type="number"
                        variant="plain"
                        hide-details
                        class="mobile-lot-input font-weight-black"
                      />
                      <span class="text-xs font-weight-black text-primary">{{ mobileQuantityUnit }}</span>
                    </div>
                  </div>
                </VCol>
              </VRow>
            </VCard>
          </div>
          <div v-if="distributedLots.length === 0" class="text-center py-12 pa-6 bg-white rounded-xl border mt-4">
            <VIcon icon="tabler-package-off" size="48" color="disabled" class="mb-2 opacity-25" />
            <div class="text-xs font-weight-black text-disabled uppercase letter-spacing-1">No hay lotes registrados</div>
          </div>
        </div>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 pa-sm-6 bg-white border-t">
        <VRow dense class="w-100 ma-0">
          <VCol cols="12" sm="6" class="pa-1">
            <VBtn
              color="secondary"
              variant="tonal"
              height="50"
              block
              class="font-weight-black rounded-lg text-button uppercase"
              @click="closeDialog"
            >
              Regresar
            </VBtn>
          </VCol>
          <VCol cols="12" sm="6" class="pa-1">
            <VBtn
              color="primary"
              variant="flat"
              height="50"
              block
              class="font-weight-black rounded-lg shadow-primary text-button uppercase"
              :disabled="!canSave"
              @click="handleSave"
            >
              <VIcon icon="tabler-check" class="me-2" size="18" />
              Finalizar Distribución
            </VBtn>
          </VCol>
        </VRow>
      </VCardActions>
    </VCard>

    <BarcodeScannerDialog
      v-model="isScannerVisible"
      @scan="handleScan"
    />
  </VDialog>
</template>

<style scoped>
.header-gradient {
  background: var(--brand-gradient) !important;
}

.modal-avatar-icon {
  color: rgb(var(--v-theme-primary)) !important;
}

.detail-dialog-card {
  border-radius: 12px !important;
}

.header-indicator {
  inline-size: 4px;
  block-size: 16px;
  border-radius: 10px;
}

.header-indicator.primary {
  background-color: rgb(var(--v-theme-primary));
}

.header-indicator.secondary {
  background-color: rgb(var(--v-theme-secondary));
}

.shadow-primary {
  box-shadow: 0 4px 14px 0 rgba(var(--v-theme-primary), 0.39) !important;
}

.text-super-xs {
  font-size: 0.65rem !important;
  line-height: normal;
}

.letter-spacing-1 {
  letter-spacing: 1px !important;
}

.leading-none {
  line-height: 1 !important;
}

.leading-tight {
  line-height: 1.25 !important;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), 0.08) !important;
}

.border-dashed-2 {
  border: 1px dashed rgba(var(--v-border-color), 0.3) !important;
}

.table-standard :deep(.v-data-table-header) {
  background-color: #f1f5f9;
}

.table-standard :deep(.v-data-table-header th) {
  color: #64748b !important;
  font-size: 0.65rem !important;
  font-weight: 800 !important;
  letter-spacing: 0.05em;
  text-transform: uppercase;
  border-bottom: 2px solid #e2e8f0 !important;
}

.table-standard :deep(td) {
  padding-block: 8px !important;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.05) !important;
}

.table-input-huge :deep(input) {
  font-size: 1.25rem !important;
  font-weight: 900 !important;
  text-align: center !important;
  color: rgb(var(--v-theme-primary)) !important;
}

.mobile-lot-input :deep(input) {
  font-size: 1.5rem !important;
  font-weight: 950 !important;
  text-align: end !important;
  color: rgb(var(--v-theme-primary)) !important;
}

.text-button {
  font-size: 0.875rem !important;
  letter-spacing: 1px !important;
}

.uppercase {
  text-transform: uppercase;
}

.truncate {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.truncate-1-line {
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 1;
  line-clamp: 1;
}

.text-button {
  font-size: 0.875rem !important;
  letter-spacing: 1px !important;
}

.uppercase {
  text-transform: uppercase;
}

.truncate {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.header-icon-box {
  display: flex;
  align-items: center;
  justify-content: center;
  block-size: 60px;
  inline-size: 60px;
}
</style>
