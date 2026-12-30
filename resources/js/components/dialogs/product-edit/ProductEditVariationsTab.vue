<script setup>
import { computed, onBeforeUnmount } from "vue";
import { storeToRefs } from "pinia";
import { useBrandingStore } from "@/stores/useBrandingStore";

const props = defineProps({
  formData: { type: Object, required: true },
  xs: { type: Boolean, default: false },
});

const brandingStore = useBrandingStore();
const { isSportsRental } = storeToRefs(brandingStore);

const sectionTitle = computed(() =>
  isSportsRental.value ? "Tallas y Variantes" : "Variantes y Presentaciones"
);

const valueLabel = computed(() =>
  isSportsRental.value ? "Talla / Modelo" : "Valor / Variante"
);

const valuePlaceholder = computed(() =>
  isSportsRental.value
    ? "Ej: Talla M / Modelo Pro"
    : "Ej: Presentación 500ml / Rojo / Talla M"
);

const attributeTypeOptions = [
  { title: "Tono / Color", value: "shade" },
  { title: "Talla", value: "size" },
  { title: "Volumen / Medida", value: "volume" },
  { title: "Presentación", value: "presentation" },
  { title: "Sabor", value: "flavor" },
];

const emit = defineEmits([
  "add-variant",
  "remove-variant",
  "crop-variant-photo",
]);

const revokeBlobUrl = (url) => {
  if (typeof url === "string" && url.startsWith("blob:")) {
    URL.revokeObjectURL(url);
  }
};

const triggerFileInput = (index) => {
  const fileInput = document.getElementById(`variant-file-input-${index}`);
  if (fileInput) {
    fileInput.click();
  }
};

const onPhotoSelected = (event, variant, index) => {
  const file = event.target.files?.[0];
  event.target.value = "";
  if (!file) return;

  emit("crop-variant-photo", { index, file });
};

const removeVariantPhoto = (variant, index) => {
  revokeBlobUrl(variant.preview_url);
  variant.imageFile = null;
  variant.preview_url = null;
  variant.photo_url = null;
  variant.remove_photo = true;
  const fileInput = document.getElementById(`variant-file-input-${index}`);
  if (fileInput) {
    fileInput.value = "";
  }
};

const handleRemoveVariant = (variant, index) => {
  revokeBlobUrl(variant?.preview_url);
  emit("remove-variant", index);
};

onBeforeUnmount(() => {
  if (Array.isArray(props.formData?.variants)) {
    props.formData.variants.forEach((variant) => revokeBlobUrl(variant?.preview_url));
  }
});
</script>

<template>
  <div :class="[xs ? 'gap-4' : 'gap-6', 'd-flex flex-column']">
    <div class="d-flex flex-column gap-3">
      <div class="d-flex align-center justify-space-between">
        <div class="d-flex align-center gap-2">
          <div class="header-indicator primary shadow-sm" />
          <span class="text-subtitle-2 font-weight-black text-high-emphasis uppercase letter-spacing-1">{{ sectionTitle }}</span>
        </div>
        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          size="small"
          variant="flat"
          class="font-weight-black rounded-lg shadow-sm"
          @click="emit('add-variant')"
        >
          Añadir Variante
        </VBtn>
      </div>

      <VCard
        variant="flat"
        :class="[xs ? 'pa-3' : 'pa-5', 'bg-surface rounded-xl border shadow-sm']"
      >
        <div v-if="!formData.variants || formData.variants.length === 0" class="text-center py-6">
          <VIcon icon="tabler-palette" size="48" class="text-disabled mb-2" />
          <p class="text-caption font-weight-black text-disabled uppercase mb-0">No se han registrado variantes para este producto.</p>
        </div>

        <div v-else class="d-flex flex-column gap-4">
          <VRow
            v-for="(variant, index) in formData.variants"
            :key="variant.id || variant._uid || index"
            dense
            align="center"
            class="border-b pb-4 mb-2"
          >
            <!-- Tipo de Atributo -->
            <VCol cols="12" sm="2">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-2 d-block">Tipo</span>
              <VSelect
                v-model="variant.attribute_type"
                :items="attributeTypeOptions"
                item-title="title"
                item-value="value"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                class="rounded-lg font-weight-bold"
              />
            </VCol>

            <!-- Nombre de la Variante -->
            <VCol cols="12" sm="3">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-2 d-block">{{ valueLabel }}</span>
              <AppTextField
                v-model="variant.attribute_value"
                :placeholder="valuePlaceholder"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                class="rounded-lg font-weight-black"
              />
            </VCol>

            <!-- Código de Barras / SKU -->
            <VCol cols="12" sm="2">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-2 d-block">Cód. Barras</span>
              <AppTextField
                v-model="variant.barcode"
                placeholder="Opcional"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                class="rounded-lg"
              />
            </VCol>

            <!-- Selector Hexadecimal de Color (relevante para tonos) -->
            <VCol cols="12" sm="2">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-2 d-block">Color Hex</span>
              <div class="d-flex align-center gap-2">
                <input
                  type="color"
                  :value="/^#[0-9A-Fa-f]{6}$/.test(variant.color_hex) ? variant.color_hex : '#000000'"
                  @input="variant.color_hex = $event.target.value"
                  style="width: 36px; height: 36px; border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)); border-radius: 8px; cursor: pointer; padding: 0; background: none;"
                />
                <AppTextField
                  v-model="variant.color_hex"
                  placeholder="#E20074"
                  variant="outlined"
                  density="comfortable"
                  :rules="[
                    v => !v || /^#[0-9A-Fa-f]{6}$/.test(v) || 'Formato #RRGGBB inválido'
                  ]"
                  hide-details="auto"
                  class="rounded-lg font-weight-black flex-grow-1"
                  maxlength="7"
                />
              </div>
            </VCol>

            <!-- Stock Inicial (nueva) o Stock Actual (existente) -->
            <VCol cols="12" sm="2">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-2 d-block">
                {{ variant.id ? 'Stock Actual' : 'Stock Inicial' }}
              </span>
              <VChip
                v-if="variant.id"
                :color="(variant.stock || 0) > 0 ? 'success' : 'error'"
                variant="tonal"
                size="small"
                class="font-weight-semibold w-100 justify-center"
                style="font-variant-numeric: tabular-nums; white-space: nowrap;"
              >
                {{ variant.stock ?? 0 }} uds.
              </VChip>
              <AppTextField
                v-else
                v-model.number="variant.initial_stock"
                type="number"
                min="0"
                step="1"
                placeholder="0"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                class="rounded-lg font-weight-black"
              />
            </VCol>

            <!-- Eliminar Fila -->
            <VCol cols="12" sm="1" class="d-flex justify-end mt-sm-6">
              <VBtn
                icon="tabler-trash"
                color="error"
                variant="tonal"
                size="small"
                class="rounded-lg"
                :disabled="Boolean(variant.id && (variant.stock || 0) > 0)"
                :title="variant.id && (variant.stock || 0) > 0 ? 'Debe ajustar el stock a 0 antes de eliminar' : 'Eliminar variante'"
                @click="handleRemoveVariant(variant, index)"
              />
            </VCol>

            <!-- Fila secundaria: Foto y Modificador de Precio -->
            <VCol cols="12" sm="6">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-2 d-block">Foto de la Variante</span>
              <div class="d-flex align-center gap-2">
                <div
                  class="variant-photo-preview border rounded-lg d-flex align-center justify-center overflow-hidden position-relative bg-background"
                  style="width: 42px; height: 42px; min-width: 42px;"
                >
                  <img
                    v-if="variant.preview_url || variant.photo_url || variant.image_url"
                    :src="variant.preview_url || variant.photo_url || variant.image_url"
                    alt="Foto variante"
                    style="width: 100%; height: 100%; object-fit: cover;"
                  />
                  <VIcon v-else icon="tabler-photo" size="20" class="text-disabled" />
                </div>

                <input
                  :id="`variant-file-input-${index}`"
                  type="file"
                  accept="image/*"
                  class="d-none"
                  @change="onPhotoSelected($event, variant, index)"
                />

                <VBtn
                  size="small"
                  variant="tonal"
                  color="primary"
                  density="comfortable"
                  class="rounded-lg text-none"
                  prepend-icon="tabler-camera"
                  @click="triggerFileInput(index)"
                >
                  {{ (variant.preview_url || variant.photo_url || variant.image_url) ? 'Cambiar' : 'Foto' }}
                </VBtn>

                <VBtn
                  v-if="variant.preview_url || variant.photo_url || variant.image_url"
                  icon="tabler-x"
                  size="x-small"
                  variant="text"
                  color="error"
                  density="compact"
                  title="Quitar foto"
                  @click="removeVariantPhoto(variant, index)"
                />
              </div>
            </VCol>

            <!-- Modificador de Precio -->
            <VCol cols="12" sm="3">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-2 d-block" title="Monto a sumar o restar del precio de venta base">Ajuste / Dif. ($)</span>
              <AppTextField
                v-model="variant.price_modifier"
                type="number"
                step="0.01"
                placeholder="0.00"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                class="rounded-lg font-weight-black"
                prefix="$"
              />
            </VCol>

            <!-- SKU opcional -->
            <VCol cols="12" sm="3">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-2 d-block">SKU</span>
              <AppTextField
                v-model="variant.sku"
                placeholder="Opcional"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                class="rounded-lg"
              />
            </VCol>
          </VRow>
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
