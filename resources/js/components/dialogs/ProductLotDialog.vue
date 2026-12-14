<script setup>
import axios from "@/plugins/axios";
import { computed, onUnmounted, ref, watch } from "vue";
import { storeToRefs } from "pinia";
import { extractDateOnly, formatDateSimple } from "@/utils/formatters";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductFormatting } from "@/composables/useProductFormatting";
import { useProductPermissions } from "@/composables/useProductPermissions";

const props = defineProps({
  modelValue: { type: Boolean, required: true },
  loading: { type: Boolean, default: false },
  products: { type: Array, default: () => [] },
  preselectedProduct: { type: Object, default: null },
  suppliers: { type: Array, default: () => [] },
  origins: { type: Array, default: () => [] },
  locations: { type: Array, default: () => [] },
  isEditing: { type: Boolean, default: false },
  lotToEdit: { type: Object, default: null },
});

const emit = defineEmits(["update:modelValue", "save"]);

const brandingStore = useBrandingStore();
const { isRestaurant, isMiniMarket, labels } = storeToRefs(brandingStore);
const { showLocations } = useProductFormatting();
const { canViewCost } = useProductPermissions();

const remoteProducts = ref([]);
const productSearch = ref("");
const isSearchingProducts = ref(false);
const cachedSelectedProduct = ref(null);
let productSearchTimer = null;

const useRemoteSearch = computed(() => props.products.length === 0);

const getLaboratoryName = (item) => {
  if (!item?.laboratory) return "";
  return typeof item.laboratory === "string" ? item.laboratory : item.laboratory.name || "";
};

const formatProductTitle = (item) => {
  if (!item) return "";
  const labName = getLaboratoryName(item);
  return `[${item.id}] ${String(item.name || "").toUpperCase()}${labName ? ` - ${labName}` : ""}`;
};

const productItems = computed(() => {
  const baseList = useRemoteSearch.value ? remoteProducts.value : props.products;
  const items = Array.isArray(baseList) ? [...baseList] : [];

  const extras = [props.preselectedProduct, cachedSelectedProduct.value].filter(Boolean);
  for (const extra of extras) {
    if (extra?.id && !items.some((p) => p.id === extra.id)) {
      items.unshift(extra);
    }
  }

  return items;
});

const selectedProduct = computed(() => {
  if (props.isEditing && props.lotToEdit?.product) {
    return props.lotToEdit.product;
  }
  return productItems.value.find((p) => p.id === lotData.value.product_id) || null;
});

const fetchRemoteProducts = async (query = "") => {
  isSearchingProducts.value = true;
  try {
    const { data } = await axios.get("/products/autocomplete", {
      params: { q: query },
    });
    remoteProducts.value = Array.isArray(data?.data) ? data.data : [];
  } catch (error) {
    console.error("Error al buscar productos:", error);
    remoteProducts.value = [];
  } finally {
    isSearchingProducts.value = false;
  }
};

const LOT_STATUS_OPTIONS = [
  { title: "Disponible", value: "available" },
  { title: "Cuarentena", value: "quarantine" },
  { title: "Retirado", value: "recalled" },
  { title: "Vencido", value: "expired" },
];

const defaultLot = {
  product_id: null,
  product_variant_id: null,
  supplier_id: null,
  lot_number: "",
  quantity: null,
  unit_cost: null,
  expiration_date: "",
  location: "",
  status: "available",
  status_reason: "",
};

const lotData = ref({ ...defaultLot });
const hasNoExpiration = ref(false);
const hasUserEditedLotNumber = ref(false);
const isLoadingNextLotNumber = ref(false);

const formatVariantLabel = (variant) => {
  if (!variant) return "";
  if (variant.label) return variant.label;
  const type = String(variant.attribute_type || "").trim();
  const value = String(variant.attribute_value || "").trim();
  if (type && value) return `${type}: ${value}`;
  if (value) return value;
  return variant.sku || `Variante #${variant.id}`;
};

const fetchNextLotNumber = async (productId) => {
  if (!productId || props.isEditing) return;
  isLoadingNextLotNumber.value = true;
  try {
    const { data } = await axios.get(`/products/${productId}/next-lot-number`);
    const suggested = data?.next_lot_number;
    // Solo autocompletar si el usuario no escribió un número manualmente
    if (suggested && !hasUserEditedLotNumber.value && lotData.value.product_id === productId) {
      lotData.value.lot_number = String(suggested);
    }
  } catch (error) {
    // No bloquear el flujo si falla la sugerencia automática
  } finally {
    isLoadingNextLotNumber.value = false;
  }
};

const handleLotNumberInput = (value) => {
  hasUserEditedLotNumber.value = String(value || "").trim().length > 0;
};

const dialogTitle = computed(() => {
  return props.isEditing ? "Editar Lote" : "Crear Nuevo Lote";
});

const productName = computed(() => {
  if (props.isEditing && props.lotToEdit?.product) {
    return props.lotToEdit.product.name;
  }
  return "";
});

watch(
  () => lotData.value.product_id,
  (newId) => {
    if (!newId) return;
    const found = productItems.value.find((p) => p.id === newId);
    if (found) {
      cachedSelectedProduct.value = found;
    }
    if (!props.isEditing) {
      lotData.value.product_variant_id = null;
      fetchNextLotNumber(newId);
    }
  }
);

watch(productSearch, (val) => {
  if (!useRemoteSearch.value || !props.modelValue || props.isEditing) return;
  if (selectedProduct.value && val === formatProductTitle(selectedProduct.value)) {
    return;
  }

  clearTimeout(productSearchTimer);
  productSearchTimer = setTimeout(() => {
    fetchRemoteProducts(val || "");
  }, 300);
});

watch(
  hasNoExpiration,
  (isNonPerishable) => {
    if (isNonPerishable) {
      lotData.value.expiration_date = "";
    }
  }
);

watch(
  () => props.modelValue,
  (isVisible) => {
    if (isVisible) {
      if (props.isEditing && props.lotToEdit) {
        const formattedExp = formatDateForInput(props.lotToEdit.expiration_date);
        hasNoExpiration.value = !formattedExp;
        lotData.value = {
          id: props.lotToEdit.id,
          product_id: props.lotToEdit.product_id,
          product_variant_id: props.lotToEdit.product_variant_id || null,
          supplier_id: props.lotToEdit.supplier_id || null,
          lot_number: props.lotToEdit.lot_number || "",
          quantity: props.lotToEdit.quantity,
          unit_cost: props.lotToEdit.unit_cost || null,
          expiration_date: formattedExp,
          location: props.lotToEdit.location || (isMiniMarket.value ? "LOCAL" : ""),
          status: props.lotToEdit.status || "available",
          status_reason: props.lotToEdit.status_reason || "",
        };
      } else {
        hasNoExpiration.value = false;
        hasUserEditedLotNumber.value = false;
        cachedSelectedProduct.value = props.preselectedProduct || null;
        lotData.value = { 
          ...defaultLot,
          product_id: props.preselectedProduct?.id || null,
          location: isMiniMarket.value ? "LOCAL" : "",
        };

        if (props.preselectedProduct?.id) {
          fetchNextLotNumber(props.preselectedProduct.id);
        }

        if (useRemoteSearch.value && !props.preselectedProduct) {
          fetchRemoteProducts("");
        }
      }
    } else {
      clearTimeout(productSearchTimer);
      productSearch.value = "";
    }
  },
  { immediate: true }
);

onUnmounted(() => {
  clearTimeout(productSearchTimer);
});

const formatDateForInput = (dateString) => {
  return extractDateOnly(dateString);
};

const availableVariants = computed(() => {
  return Array.isArray(selectedProduct.value?.variants) ? selectedProduct.value.variants : [];
});

const onSave = () => {
  // Asegurar ubicación por defecto en Mini Market antes de guardar
  if (isMiniMarket.value && !lotData.value.location) {
    lotData.value.location = "LOCAL";
  }
  const payload = { ...lotData.value };
  if (hasNoExpiration.value || !payload.expiration_date || String(payload.expiration_date).trim() === "") {
    payload.expiration_date = null;
  }
  if (payload.status === "available") {
    payload.status_reason = null;
  } else if (typeof payload.status_reason === "string") {
    payload.status_reason = payload.status_reason.trim() || null;
  }
  if (!canViewCost.value) {
    delete payload.unit_cost;
  }
  emit("save", payload);
};
const onCancel = () => emit("update:modelValue", false);
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="800px"
    @update:model-value="onCancel"
    persistent
    :scrollable="true"
    content-class="d-flex"
  >
    <VCard :loading="props.loading" class="detail-dialog-card overflow-hidden border-0 elevation-12">
      <!-- Cabecera Compacta Premium -->
      <VCardTitle class="pa-0">
        <div class="header-gradient pa-3 d-flex align-center shadow-sm">
          <div class="d-flex align-center">
            <VAvatar
              color="white"
              variant="flat"
              size="40"
              class="me-3 elevation-2"
            >
              <VIcon
                :icon="props.isEditing ? 'tabler-edit' : 'tabler-plus'"
                color="primary"
                size="22"
              />
            </VAvatar>
            <div>
              <h2 class="text-subtitle-2 font-weight-black text-white leading-tight mb-0">
                {{ dialogTitle }}
              </h2>
              <span class="text-super-xs text-white opacity-75 uppercase font-weight-bold" style="font-size: 0.6rem">
                {{ props.isEditing ? "Modificación" : "Registro" }} de lote
              </span>
            </div>
          </div>

          <VSpacer />
          <VBtn
            icon
            variant="tonal"
            color="white"
            size="x-small"
            @click="onCancel"
          >
            <VIcon size="18">tabler-x</VIcon>
          </VBtn>
        </div>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4 pa-sm-6 bg-light d-flex flex-column gap-6 overflow-y-auto" style="max-height: 80vh;">
        <VContainer class="pa-0">
          <VRow>
            <VCol cols="12">
              <VCard variant="flat" class="border pa-4 bg-white elevation-1 rounded-lg mb-4">
                <div class="d-flex align-center gap-2 mb-4">
                  <div class="header-indicator primary"></div>
                  <span class="text-xs font-weight-black text-primary uppercase letter-spacing-1">Producto Vinculado</span>
                </div>
                
                <AppAutocomplete
                  v-if="!props.isEditing"
                  v-model="lotData.product_id"
                  v-model:search="productSearch"
                  label="Seleccionar Producto"
                  :items="productItems"
                  :item-title="formatProductTitle"
                  item-value="id"
                  :loading="isSearchingProducts"
                  :no-filter="useRemoteSearch"
                  placeholder="Busca un producto"
                  variant="outlined"
                  density="comfortable"
                  class="shadow-sm"
                >
                  <template #item="{ props: itemProps, item }">
                    <VListItem v-bind="itemProps">
                      <template #title>
                        <div class="d-flex flex-column">
                          <span class="font-weight-medium">[{{ item.raw.id }}] {{ String(item.raw.name || '').toUpperCase() }}</span>
                          <span class="text-xs text-secondary italic" v-if="getLaboratoryName(item.raw)">
                            {{ getLaboratoryName(item.raw) }}
                          </span>
                        </div>
                      </template>
                    </VListItem>
                  </template>
                </AppAutocomplete>
                <AppTextField
                  v-else
                  :model-value="productName"
                  label="Producto"
                  readonly
                  variant="outlined"
                  density="comfortable"
                  class="shadow-sm bg-grey-lighten-4"
                />
              </VCard>
            </VCol>

            <VCol cols="12">
              <VCard variant="flat" class="border pa-4 bg-white elevation-1 rounded-lg">
                <div class="d-flex align-center gap-2 mb-4">
                  <div class="header-indicator secondary"></div>
                  <span class="text-xs font-weight-black text-secondary uppercase letter-spacing-1">Detalles del Lote</span>
                </div>

                <VRow dense>
                  <VCol v-if="isMiniMarket && availableVariants.length > 0" cols="12" sm="6">
                    <AppSelect
                      v-model="lotData.product_variant_id"
                      label="Variante"
                      :items="availableVariants"
                      :item-title="formatVariantLabel"
                      item-value="id"
                      placeholder="Selecciona una variante"
                      variant="outlined"
                      density="comfortable"
                      clearable
                      class="shadow-sm"
                    />
                  </VCol>

                  <VCol cols="12" sm="6">
                    <AppTextField 
                      v-model="lotData.lot_number" 
                      label="Número de Lote" 
                      variant="outlined"
                      density="comfortable"
                      placeholder="Ej: L12345"
                      :loading="isLoadingNextLotNumber"
                      class="shadow-sm"
                      @update:model-value="handleLotNumberInput"
                    />
                  </VCol>

                  <VCol cols="12" sm="6">
                    <AppTextField
                      v-model="lotData.expiration_date"
                      label="Fecha de Vencimiento"
                      type="date"
                      placeholder="YYYY-MM-DD"
                      variant="outlined"
                      density="comfortable"
                      :disabled="hasNoExpiration"
                      class="shadow-sm"
                    />
                    <VCheckbox
                      v-model="hasNoExpiration"
                      label="Sin vencimiento (No perecedero)"
                      density="compact"
                      hide-details
                      class="mt-1"
                    />
                  </VCol>

                  <VCol cols="12" sm="6">
                    <AppTextField
                      v-model="lotData.quantity"
                      :label="isRestaurant && Number(selectedProduct?.presentation) > 0 ? `Cantidad (Empaques x ${selectedProduct.presentation} ${selectedProduct.unit_of_measure || ''})` : 'Cantidad'"
                      type="number"
                      step="any"
                      variant="outlined"
                      density="comfortable"
                      placeholder="0"
                      :disabled="props.isEditing"
                      class="shadow-sm"
                      :hint="isRestaurant && Number(selectedProduct?.presentation) > 0 ? `1 empaque = ${selectedProduct.presentation} ${selectedProduct.unit_of_measure || ''}` : undefined"
                      :persistent-hint="Boolean(isRestaurant && Number(selectedProduct?.presentation) > 0)"
                    />
                  </VCol>

                  <VCol v-if="canViewCost" cols="12" sm="6">
                    <AppTextField
                      v-model="lotData.unit_cost"
                      label="Precio de Costo"
                      type="number"
                      prefix="$"
                      variant="outlined"
                      density="comfortable"
                      placeholder="0.00"
                      :disabled="props.isEditing"
                      class="shadow-sm"
                    />
                  </VCol>

                  <VCol v-if="showLocations && !isMiniMarket" cols="12" sm="6">
                    <AppAutocomplete
                      v-model="lotData.location"
                      label="Ubicación"
                      :items="props.locations"
                      item-title="name"
                      item-value="name"
                      placeholder="Busca una ubicación"
                      variant="outlined"
                      density="comfortable"
                      clearable
                      class="shadow-sm"
                    />
                  </VCol>

                  <VCol cols="12" sm="6">
                    <AppAutocomplete
                      v-model="lotData.supplier_id"
                      label="Proveedor"
                      :items="props.suppliers"
                      item-title="name"
                      item-value="id"
                      placeholder="Busca un proveedor"
                      variant="outlined"
                      density="comfortable"
                      clearable
                      class="shadow-sm"
                    />
                  </VCol>

                  <VCol cols="12" sm="6">
                    <AppSelect
                      v-model="lotData.status"
                      label="Estado del Lote"
                      :items="LOT_STATUS_OPTIONS"
                      item-title="title"
                      item-value="value"
                      variant="outlined"
                      density="comfortable"
                      class="shadow-sm"
                    />
                  </VCol>

                  <VCol v-if="lotData.status !== 'available'" cols="12" sm="6">
                    <AppTextField
                      v-model="lotData.status_reason"
                      label="Motivo del Estado"
                      placeholder="Ej: Envase dañado, alerta sanitaria..."
                      variant="outlined"
                      density="comfortable"
                      class="shadow-sm"
                    />
                  </VCol>

                  <VCol v-if="lotData.status !== 'available'" cols="12">
                    <VAlert
                      :type="lotData.status === 'quarantine' ? 'warning' : 'error'"
                      variant="tonal"
                      density="compact"
                      icon="tabler-alert-triangle"
                    >
                      Este lote no se contabilizará como stock vendible en POS ni en ventas hasta que vuelva a estado Disponible.
                    </VAlert>
                  </VCol>
                </VRow>
              </VCard>
            </VCol>
          </VRow>
        </VContainer>
      </VCardText>

      <VDivider />
      
      <VCardActions class="pa-4 bg-light border-t">
        <VRow dense class="w-100 ma-0">
          <VCol cols="6" class="pa-1">
            <VBtn 
              color="secondary" 
              variant="outlined" 
              size="large"
              block
              height="50"
              class="font-weight-black rounded-lg text-button uppercase"
              @click="onCancel" 
            >
              Cancelar
            </VBtn>
          </VCol>
          <VCol cols="6" class="pa-1">
            <VBtn 
              color="primary" 
              variant="flat" 
              size="large"
              block
              height="50"
              :loading="props.loading"
              :disabled="props.loading"
              class="font-weight-black rounded-lg shadow-primary text-button uppercase"
              @click="onSave" 
            >
              {{ props.isEditing ? "Actualizar Lote" : "Guardar Lote" }}
            </VBtn>
          </VCol>
        </VRow>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.header-gradient {
  background: var(--brand-gradient) !important;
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

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), 0.08) !important;
}
</style>
