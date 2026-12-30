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
  return props.isEditing ? "Editar lote" : "Nuevo lote";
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
  <VNavigationDrawer
    :model-value="props.modelValue"
    location="right"
    temporary
    :width="720"
    class="lot-drawer"
    @update:model-value="(val) => { if (!val) onCancel(); }"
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
            <VIcon
              :icon="props.isEditing ? 'tabler-edit' : 'tabler-plus'"
              size="19"
            />
          </VAvatar>
          <div class="min-width-0">
            <h2 class="drawer-title text-high-emphasis mb-0 text-truncate">
              {{ dialogTitle }}
            </h2>
            <span class="text-caption text-medium-emphasis">
              {{ props.isEditing ? "Modificación" : "Registro" }} de lote
            </span>
          </div>
        </div>

        <VSpacer />
        <IconBtn
          size="small"
          class="text-medium-emphasis"
          @click="onCancel"
        >
          <VIcon icon="tabler-x" size="20" />
        </IconBtn>
      </div>

      <VProgressLinear
        v-if="props.loading"
        indeterminate
        color="primary"
        height="2"
      />

      <!-- Cuerpo con scroll independiente -->
      <div class="flex-grow-1 overflow-y-auto pa-5 bg-background">
        <VCard variant="outlined" class="rounded-lg bg-surface pa-4 mb-4">
          <div class="section-title text-high-emphasis mb-3">
            Producto vinculado
          </div>

          <AppAutocomplete
            v-if="!props.isEditing"
            v-model="lotData.product_id"
            v-model:search="productSearch"
            label="Seleccionar producto"
            :items="productItems"
            :item-title="formatProductTitle"
            item-value="id"
            :loading="isSearchingProducts"
            :no-filter="useRemoteSearch"
            placeholder="Busca un producto"
            variant="outlined"
            density="comfortable"
          >
            <template #item="{ props: itemProps, item }">
              <VListItem v-bind="itemProps">
                <template #title>
                  <div class="d-flex flex-column">
                    <span class="font-weight-medium text-body-2">
                      <span class="id-mono text-medium-emphasis me-1">{{ item.raw.id }}</span>
                      {{ item.raw.name || '' }}
                    </span>
                    <span class="text-caption text-medium-emphasis" v-if="getLaboratoryName(item.raw)">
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
          />
        </VCard>

        <VCard variant="outlined" class="rounded-lg bg-surface pa-4">
          <div class="section-title text-high-emphasis mb-3">
            Detalles del lote
          </div>

          <VRow dense>
            <VCol v-if="isMiniMarket && availableVariants.length > 0" cols="12" md="6">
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
              />
            </VCol>

            <VCol cols="12" md="6">
              <AppTextField
                v-model="lotData.lot_number"
                label="Número de lote"
                variant="outlined"
                density="comfortable"
                placeholder="Ej: L12345"
                :loading="isLoadingNextLotNumber"
                class="tabular-input"
                @update:model-value="handleLotNumberInput"
              />
            </VCol>

            <VCol cols="12" md="6">
              <AppTextField
                v-model="lotData.expiration_date"
                label="Fecha de vencimiento"
                type="date"
                placeholder="YYYY-MM-DD"
                variant="outlined"
                density="comfortable"
                :disabled="hasNoExpiration"
                class="tabular-input"
              />
              <VCheckbox
                v-model="hasNoExpiration"
                label="Sin vencimiento (no perecedero)"
                density="compact"
                hide-details
                class="mt-1"
              />
            </VCol>

            <VCol cols="12" md="6">
              <AppTextField
                v-model="lotData.quantity"
                :label="isRestaurant && Number(selectedProduct?.presentation) > 0 ? `Cantidad (empaques x ${selectedProduct.presentation} ${selectedProduct.unit_of_measure || 'uds.'})` : 'Cantidad (uds.)'"
                type="number"
                step="any"
                variant="outlined"
                density="comfortable"
                placeholder="0"
                :disabled="props.isEditing"
                class="tabular-input"
                :hint="isRestaurant && Number(selectedProduct?.presentation) > 0 ? `1 empaque = ${selectedProduct.presentation} ${selectedProduct.unit_of_measure || 'uds.'}` : undefined"
                :persistent-hint="Boolean(isRestaurant && Number(selectedProduct?.presentation) > 0)"
              />
            </VCol>

            <VCol v-if="canViewCost" cols="12" md="6">
              <AppTextField
                v-model="lotData.unit_cost"
                label="Precio de costo"
                type="number"
                prefix="$"
                variant="outlined"
                density="comfortable"
                placeholder="0.00"
                :disabled="props.isEditing"
                class="tabular-input"
              />
            </VCol>

            <VCol v-if="showLocations && !isMiniMarket" cols="12" md="6">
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
              />
            </VCol>

            <VCol cols="12" md="6">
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
              />
            </VCol>

            <VCol cols="12" md="6">
              <AppSelect
                v-model="lotData.status"
                label="Estado del lote"
                :items="LOT_STATUS_OPTIONS"
                item-title="title"
                item-value="value"
                variant="outlined"
                density="comfortable"
              />
            </VCol>

            <VCol v-if="lotData.status !== 'available'" cols="12" md="6">
              <AppTextField
                v-model="lotData.status_reason"
                label="Motivo del estado"
                placeholder="Ej: Envase dañado, alerta sanitaria..."
                variant="outlined"
                density="comfortable"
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
      </div>

      <!-- Footer fijo alineado a la derecha -->
      <div class="drawer-footer d-flex flex-column flex-sm-row align-stretch align-sm-center justify-end gap-2 px-5 py-3 border-t bg-surface flex-shrink-0">
        <VBtn
          variant="text"
          color="default"
          class="text-medium-emphasis"
          :disabled="props.loading"
          @click="onCancel"
        >
          Cancelar
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          :loading="props.loading"
          :disabled="props.loading"
          class="font-weight-semibold px-5"
          @click="onSave"
        >
          {{ props.isEditing ? "Actualizar lote" : "Guardar lote" }}
        </VBtn>
      </div>
    </div>
  </VNavigationDrawer>
</template>

<style scoped>
.lot-drawer {
  max-width: 100vw !important;
}

.drawer-title {
  font-size: 1.05rem;
  font-weight: 600;
  line-height: 1.25;
}

.section-title {
  font-size: 0.9rem;
  font-weight: 600;
  line-height: 1.3;
}

.id-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-size: 0.78rem;
  font-variant-numeric: tabular-nums;
}

.tabular-input :deep(input) {
  font-variant-numeric: tabular-nums;
}

.border-b {
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.gap-2 {
  gap: 8px !important;
}

.gap-3 {
  gap: 12px !important;
}

@media (max-width: 600px) {
  .lot-drawer {
    width: 100% !important;
  }
}
</style>
