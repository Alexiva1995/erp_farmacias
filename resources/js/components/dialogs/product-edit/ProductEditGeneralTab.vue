<script setup>
import { computed, ref, watch } from "vue";
import { storeToRefs } from "pinia";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { toast } from "@/plugins/sweetalert";

const props = defineProps({
  formData: { type: Object, required: true },
  formErrors: { type: Object, default: () => ({}) },
  laboratories: { type: Array, default: () => [] },
  origins: { type: Array, default: () => [] },
  categories: { type: Array, default: () => [] },
  suppliers: { type: Array, default: () => [] },
  imageFile: { type: [Object, File, null], default: null },
  imagePreviewUrl: { type: String, default: null },
  isMasterSearching: { type: Boolean, default: false },
  masterFound: { type: Boolean, default: false },
  masterFoundProduct: { type: Object, default: null },
  showGroupSelector: { type: Boolean, default: false },
  groups: { type: Array, default: () => [] },
  loadingGroups: { type: Boolean, default: false },
  selectedGroup: { type: Object, default: null },
  section: { type: String, default: "all" },
  xs: { type: Boolean, default: false },
});

const emit = defineEmits([
  "update:formData",
  "update:imageFile",
  "open-lab-dialog",
  "open-img-preview",
  "group-selected",
  "remove-group",
  "submit",
]);

const brandingStore = useBrandingStore();
const { isPharmacy, isRestaurant, isMiniMarket, isSportsRental, isSaasAdmin, labels } = storeToRefs(brandingStore);
const fieldDensity = computed(() => (isRestaurant.value ? "compact" : "comfortable"));

const showAlternateBarcodes = ref(false);
const newAltBarcode = ref("");
const newAltLabel = ref("");

const hasAlternateBarcodes = computed(() => {
  return Array.isArray(props.formData.alternate_barcodes) && props.formData.alternate_barcodes.length > 0;
});

const alternateBarcodesError = computed(() => {
  const errs = props.formErrors || {};
  if (errs.alternate_barcodes) return errs.alternate_barcodes;
  const nestedKey = Object.keys(errs).find((k) => k.startsWith("alternate_barcodes."));
  return nestedKey ? errs[nestedKey] : null;
});

const toggleAlternateBarcodes = () => {
  showAlternateBarcodes.value = !showAlternateBarcodes.value;
};

const addAlternateBarcode = () => {
  const code = (newAltBarcode.value || "").trim();
  if (!code) {
    toast.error("Ingresa un código de barras alterno válido.");
    return;
  }

  const mainCode = (props.formData.barcode || "").trim();
  if (mainCode && code === mainCode) {
    toast.error("El código alterno no puede ser igual al código de barras principal.");
    return;
  }

  if (!Array.isArray(props.formData.alternate_barcodes)) {
    props.formData.alternate_barcodes = [];
  }

  const alreadyExists = props.formData.alternate_barcodes.some(
    (item) => (item.barcode || "").trim() === code
  );
  if (alreadyExists) {
    toast.error("Este código de barras alterno ya fue agregado.");
    return;
  }

  props.formData.alternate_barcodes.push({
    barcode: code,
    label: (newAltLabel.value || "").trim() || null,
  });

  newAltBarcode.value = "";
  newAltLabel.value = "";
};

const removeAlternateBarcode = (index) => {
  if (!Array.isArray(props.formData.alternate_barcodes)) return;
  props.formData.alternate_barcodes.splice(index, 1);
};

const isFieldEnabled = (fieldKey) => {
  const fields = brandingStore.settings?.product_form_fields;
  if (!fields || !Array.isArray(fields) || fields.length === 0) return true;
  return fields.includes(fieldKey);
};

// Opciones concisas para unidad de receta (solo el símbolo o abreviatura)
const recipeUnits = [
  { title: "und", value: "und" },
  { title: "g", value: "g" },
  { title: "ml", value: "ml" },
  { title: "oz", value: "oz" },
  { title: "porción", value: "porción" },
];

// Modo de medida rápido para restaurante: 'unit' | 'weight' | 'volume'
const measureMode = ref("unit");
const buysInBulk = ref(false);
// Switch progresivo: ¿viene en empaques, paquetes o cajas?
const hasPackaging = ref(false);

const fmtNum = (n) => Number(n).toLocaleString("en-US", { maximumFractionDigits: 4 });

// Determina si el producto existente ya tiene empaque personalizado (abre el switch automáticamente)
const resolveHasPackaging = (fd) => {
  if (!fd) return false;
  if (Number(fd.units_per_inner_pack) > 1) return true;
  const unit = fd.unit_of_measure;
  const hasPres = fd.presentation !== null && fd.presentation !== undefined && fd.presentation !== "";
  const pres = Number(fd.presentation);
  if (unit === "g" || unit === "ml") {
    const defaultName = unit === "g" ? "Kg" : "Litro";
    const customName = Boolean(fd.pack_unit_name) && fd.pack_unit_name !== defaultName;
    return (hasPres && pres !== 1000) || customName;
  }
  return hasPres && pres > 1;
};

const simpleModeNote = computed(() => {
  if (measureMode.value === "weight") return "1 Kg = 1,000 g en recetas";
  if (measureMode.value === "volume") return "1 Litro = 1,000 ml en recetas";
  return "Se controla por unidad (1 und)";
});

// Resumen de una línea al pie del bloque
const unitsSummary = computed(() => {
  const fd = props.formData;
  const pack = fd.pack_unit_name || "Unidad";
  const uom = fd.unit_of_measure || "und";
  const pres = Number(fd.presentation) || 1;
  if (buysInBulk.value && Number(fd.units_per_inner_pack) > 1) {
    const inner = Number(fd.units_per_inner_pack);
    return `1 ${fd.purchase_unit_name || "Caja"} → ${fmtNum(inner)} ${pack} → ${fmtNum(inner * pres)} ${uom} en receta`;
  }
  if (pres > 1) return `1 ${pack} → ${fmtNum(pres)} ${uom} en receta`;
  return null;
});

const onPackagingToggle = (enabled) => {
  hasPackaging.value = Boolean(enabled);
  if (!hasPackaging.value) {
    // Se vuelve a los valores por defecto del modo activo
    onBulkToggle(false);
    selectMeasureMode(measureMode.value);
  }
};
const resolveMeasureModeFromUnit = (unit) => {
  if (unit === "g") return "weight";
  if (unit === "ml") return "volume";
  return "unit";
};

watch(
  () => props.formData,
  (fd) => {
    measureMode.value = resolveMeasureModeFromUnit(fd?.unit_of_measure);
    buysInBulk.value = Number(fd?.units_per_inner_pack) > 1;
    hasPackaging.value = resolveHasPackaging(fd);
  },
  { immediate: true }
);

watch(
  () => props.formData.pack_unit_name,
  (val) => {
    if (isRestaurant.value && !buysInBulk.value) {
      props.formData.purchase_unit_name = val || "Unidad";
    }
  }
);

const selectMeasureMode = (mode) => {
  if (!mode) return;
  measureMode.value = mode;
  if (mode === "weight") {
    props.formData.pack_unit_name = "Kg";
    props.formData.presentation = 1000;
    props.formData.unit_of_measure = "g";
  } else if (mode === "volume") {
    props.formData.pack_unit_name = "Litro";
    props.formData.presentation = 1000;
    props.formData.unit_of_measure = "ml";
  } else {
    props.formData.pack_unit_name = "Unidad";
    props.formData.presentation = 1;
    props.formData.unit_of_measure = "und";
  }

  if (!buysInBulk.value) {
    props.formData.purchase_unit_name = props.formData.pack_unit_name;
  }
};

const onBulkToggle = (enabled) => {
  buysInBulk.value = Boolean(enabled);
  if (!buysInBulk.value) {
    props.formData.units_per_inner_pack = 1;
    props.formData.purchase_unit_name = isRestaurant.value ? (props.formData.pack_unit_name || "Unidad") : "Unidad";
  } else {
    if (Number(props.formData.units_per_inner_pack) <= 1 || !props.formData.units_per_inner_pack) {
      props.formData.units_per_inner_pack = 2;
    }
    if (!props.formData.purchase_unit_name || props.formData.purchase_unit_name === props.formData.pack_unit_name || props.formData.purchase_unit_name === "Unidad") {
      props.formData.purchase_unit_name = isRestaurant.value ? "Caja" : "Paquete";
    }
  }
};

// Limpiar formato si contiene paréntesis heredados
watch(
  () => props.formData.unit_of_measure,
  (val) => {
    if (val && /\(([^)]+)\)/.test(val)) {
      const match = val.match(/\(([^)]+)\)/);
      if (match) props.formData.unit_of_measure = match[1];
    }
  },
  { immediate: true }
);
</script>

<template>
  <div :class="[xs || isRestaurant ? 'gap-3' : 'gap-4', section === 'units' ? 'h-100' : '', 'd-flex flex-column']">
    <div v-if="section !== 'units'" class="d-flex flex-column gap-2.5">
      <div v-if="!isRestaurant" class="d-flex align-center">
        <span class="text-subtitle-2 font-weight-semibold text-high-emphasis">Información general del {{ (labels.productSingular || 'producto').toLowerCase() }}</span>
      </div>

      <VCard
        variant="flat"
        :class="[xs || isRestaurant ? 'pa-3' : 'pa-5', isRestaurant ? 'bg-surface rounded-lg border' : 'bg-surface rounded-xl border shadow-sm']"
      >
        <VForm @submit.prevent="emit('submit')">
          <VRow dense>
            <!-- Nombre del Producto a ancho completo -->
            <VCol v-if="isFieldEnabled('name')" cols="12">
              <VTextField v-model="formData.name" :label="`Nombre del ${(labels.productSingular || 'producto').toLowerCase()}`"
                variant="outlined"
                :density="fieldDensity"
                :error-messages="formErrors.name"
                class="rounded-lg font-weight-semibold"
                hide-details="auto"
              />
            </VCol>

            <!-- Imagen del Producto -->
            <VCol v-if="isFieldEnabled('photo_url')" cols="12" md="6" :class="isRestaurant ? 'order-md-last' : ''">
              <div class="d-flex align-center gap-2">
                <VFileInput
                  :model-value="imageFile"
                  @update:model-value="emit('update:imageFile', $event)"
                  :label="`Imagen del ${(labels.productSingular || 'producto').toLowerCase()}`"
                  accept="image/*"
                  variant="outlined"
                  :placeholder="`Imagen del ${(labels.productSingular || 'producto').toLowerCase()}`"
                  :prepend-icon="null"
                  prepend-inner-icon="tabler-camera"
                  clearable
                  :error-messages="formErrors.photo_url"
                  :density="fieldDensity"
                  class="rounded-lg flex-1-1"
                  hide-details="auto"
                />
                <VBtn
                  v-if="imagePreviewUrl"
                  icon="tabler-eye"
                  variant="tonal"
                  color="primary"
                  size="small"
                  density="comfortable"
                  class="rounded-lg flex-shrink-0"
                  title="Ver preview ecommerce"
                  @click="emit('open-img-preview')"
                />
              </div>
            </VCol>

            <!-- Código de Barras -->
            <VCol v-if="isFieldEnabled('barcode')" cols="12" md="6">
              <VTextField v-model="formData.barcode" label="Código de Barras (SCAN O MANUAL)"
                variant="outlined"
                :density="fieldDensity"
                :loading="isMasterSearching"
                :error-messages="formErrors.barcode"
                prepend-inner-icon="tabler-barcode"
                class="rounded-lg font-weight-black"
                hide-details="auto"
              >
                <template #append-inner>
                  <div class="d-flex align-center gap-1">
                    <VChip
                      v-if="masterFound"
                      size="x-small"
                      color="success"
                      variant="elevated"
                      class="font-weight-bold cursor-pointer"
                      title="Producto homologado en el Catálogo Maestro"
                    >
                      <VIcon start size="13" icon="tabler-cloud-check" />
                      ID #{{ masterFoundProduct?.id }}
                    </VChip>
                    <VBtn
                      v-if="isPharmacy || isRestaurant || isMiniMarket || isSportsRental"
                      icon="tabler-plus"
                      variant="tonal"
                      color="primary"
                      size="x-small"
                      class="rounded-lg"
                      title="Añadir código de barras alterno"
                      @click.stop="toggleAlternateBarcodes"
                    />
                  </div>
                </template>
              </VTextField>
            </VCol>

            <!-- Códigos de Barras Alternos (solo cuando se pulsa + o ya existen) -->
            <VCol
              v-if="(isPharmacy || isRestaurant || isMiniMarket || isSportsRental) && isFieldEnabled('barcode') && (showAlternateBarcodes || hasAlternateBarcodes || alternateBarcodesError)"
              cols="12"
            >
              <div class="pa-3 bg-light rounded-xl border-dashed-2 d-flex flex-column gap-2">
                <div class="d-flex align-center justify-space-between flex-wrap gap-2">
                  <span class="text-caption font-weight-black text-primary uppercase letter-spacing-1">
                    Códigos de Barras Alternos ({{ formData.alternate_barcodes?.length || 0 }}/15)
                  </span>
                  <VAlert
                    v-if="alternateBarcodesError"
                    type="error"
                    variant="tonal"
                    density="compact"
                    class="py-1 px-2 text-caption mb-0"
                  >
                    {{ Array.isArray(alternateBarcodesError) ? alternateBarcodesError[0] : alternateBarcodesError }}
                  </VAlert>
                </div>

                <div v-if="hasAlternateBarcodes" class="d-flex flex-wrap gap-2">
                  <VChip
                    v-for="(alt, idx) in formData.alternate_barcodes"
                    :key="`${alt.barcode}-${idx}`"
                    color="primary"
                    variant="tonal"
                    size="small"
                    closable
                    class="font-weight-bold"
                    @click:close="removeAlternateBarcode(idx)"
                  >
                    <VIcon icon="tabler-barcode" size="14" class="me-1" />
                    {{ alt.barcode }}
                    <span v-if="alt.label" class="ms-1 text-medium-emphasis">({{ alt.label }})</span>
                  </VChip>
                </div>

                <VRow dense class="align-center">
                  <VCol cols="12" sm="5">
                    <VTextField
                      v-model="newAltBarcode"
                      label="Código alterno"
                      placeholder="Escanea o escribe el código"
                      variant="outlined"
                      density="compact"
                      hide-details
                      class="bg-surface rounded-lg"
                      @keydown.enter.prevent="addAlternateBarcode"
                    />
                  </VCol>
                  <VCol cols="12" sm="5">
                    <VTextField
                      v-model="newAltLabel"
                      label="Etiqueta (opcional)"
                      placeholder="Ej: Empaque promo, Versión COL"
                      variant="outlined"
                      density="compact"
                      hide-details
                      class="bg-surface rounded-lg"
                      @keydown.enter.prevent="addAlternateBarcode"
                    />
                  </VCol>
                  <VCol cols="12" sm="2">
                    <VBtn
                      color="primary"
                      variant="flat"
                      size="small"
                      block
                      class="rounded-lg font-weight-bold"
                      @click="addAlternateBarcode"
                    >
                      Agregar
                    </VBtn>
                  </VCol>
                </VRow>
              </div>
            </VCol>

            <!-- Principio Activo -->
            <VCol v-if="!isRestaurant && !isMiniMarket && !isSportsRental && !isSaasAdmin && isFieldEnabled('active_ingredient')" cols="12" md="6">
              <VTextField v-model="formData.active_ingredient" label="Principio activo"
                variant="outlined"
                density="comfortable"
                :error-messages="formErrors.active_ingredient"
                class="rounded-lg"
                hide-details="auto"
              />
            </VCol>

            <!-- Laboratorio / Marca -->
            <VCol v-if="isFieldEnabled('laboratory_id')" cols="12" md="6">
              <VAutocomplete v-model="formData.laboratory_id" :label="labels.laboratorySingular"
                :items="laboratories"
                item-title="name"
                item-value="id"
                variant="outlined"
                :density="fieldDensity"
                clearable
                :error-messages="formErrors.laboratory_id"
                class="rounded-lg"
                hide-details="auto"
              >
                <template #append-inner>
                  <VBtn
                    icon="tabler-plus"
                    variant="tonal"
                    color="primary"
                    size="x-small"
                    class="rounded-lg"
                    @click.stop="emit('open-lab-dialog')"
                  />
                </template>
              </VAutocomplete>
            </VCol>

            <!-- Categoría -->
            <VCol v-if="isFieldEnabled('category_id')" cols="12" md="6">
              <VAutocomplete v-model="formData.category_id" label="Categoría"
                :items="categories"
                item-title="name"
                item-value="id"
                variant="outlined"
                :density="fieldDensity"
                clearable
                :error-messages="formErrors.category_id"
                class="rounded-lg"
                hide-details="auto"
              />
            </VCol>

            <!-- Origen -->
            <VCol v-if="!isRestaurant && !isMiniMarket && !isSportsRental && !isSaasAdmin && isFieldEnabled('origin_id')" cols="12" md="6">
              <VAutocomplete v-model="formData.origin_id" label="Origen"
                :items="origins"
                item-title="name"
                item-value="id"
                variant="outlined"
                density="comfortable"
                clearable
                :error-messages="formErrors.origin_id"
                class="rounded-lg"
                hide-details="auto"
              />
            </VCol>

            <!-- Grupo (integrado en Ficha para Farmacia, neutro y legible con tooltip) -->
            <VCol v-if="showGroupSelector && brandingStore.settings?.enable_groups !== false" cols="12" md="6">
              <div v-if="formData.group?.name" class="d-flex align-center h-100">
                <VChip
                  variant="outlined"
                  closable
                  class="group-neutral-chip px-3 rounded-lg w-100 justify-space-between"
                  style="block-size: 46px;"
                  @click:close="emit('remove-group')"
                >
                  <span class="text-truncate">
                    <span class="text-medium-emphasis font-weight-regular me-1">Grupo:</span>
                    <span class="text-high-emphasis font-weight-medium">{{ formData.group.name }}</span>
                  </span>
                  <VTooltip activator="parent" location="top">
                    Grupo: {{ formData.group.name }}
                  </VTooltip>
                </VChip>
              </div>
              <VAutocomplete
                v-else
                :model-value="selectedGroup"
                :items="groups"
                item-title="name"
                item-value="id"
                label="Grupo (terapéutico / equivalentes)"
                placeholder="Buscar grupo..."
                variant="outlined"
                density="comfortable"
                clearable
                return-object
                :loading="loadingGroups"
                :error-messages="formErrors.group_id"
                class="rounded-lg"
                hide-details="auto"
                @update:model-value="emit('group-selected', $event)"
              />
            </VCol>

            <!-- Proveedores unificados (Restaurante: múltiple) -->
            <VCol v-if="isRestaurant" cols="12" md="4">
              <VAutocomplete
                v-model="formData.supplier_ids"
                label="Proveedores"
                :items="suppliers"
                item-title="name"
                item-value="id"
                variant="outlined"
                :density="fieldDensity"
                multiple
                chips
                closable-chips
                clearable
                :error-messages="formErrors.supplier_ids"
                class="rounded-lg font-weight-black"
                hide-details="auto"
              />
            </VCol>

            <!-- Proveedor único (Alquileres Deportivos) -->
            <VCol v-else-if="isSportsRental && isFieldEnabled('supplier_id')" cols="12" md="4">
              <VAutocomplete v-model="formData.supplier_id" label="Proveedor"
                :items="suppliers"
                item-title="name"
                item-value="id"
                variant="outlined"
                density="comfortable"
                clearable
                :error-messages="formErrors.supplier_id"
                class="rounded-lg font-weight-black"
                hide-details="auto"
              />
            </VCol>

            <!-- Unidades de medida inline cuando section === 'all' en Restaurante -->
            <template v-if="isRestaurant && section === 'all'">
              <VCol cols="12" class="mt-1">
                <div class="pa-3 rounded-lg border d-flex flex-column gap-2">
                  <div class="d-flex align-center justify-space-between gap-2">
                    <span class="text-subtitle-2 font-weight-bold text-high-emphasis">Unidades</span>
                    <VChip v-if="unitsSummary" size="x-small" color="primary" variant="tonal" class="font-weight-bold">
                      {{ unitsSummary }}
                    </VChip>
                  </div>
                  <VBtnToggle
                    :model-value="measureMode"
                    mandatory
                    density="compact"
                    color="primary"
                    variant="text"
                    class="segmented-toggle rounded-lg bg-grey-lighten-4 pa-1 w-100"
                    @update:model-value="selectMeasureMode"
                  >
                    <VBtn value="unit" size="small" variant="text" class="font-weight-bold text-none flex-grow-1">Unidad</VBtn>
                    <VBtn value="weight" size="small" variant="text" class="font-weight-bold text-none flex-grow-1">Peso (Kg→g)</VBtn>
                    <VBtn value="volume" size="small" variant="text" class="font-weight-bold text-none flex-grow-1">Volumen (L→ml)</VBtn>
                  </VBtnToggle>
                </div>
              </VCol>
            </template>
            <!-- Empaque de compra opcional (Minimarket) -->
            <VCol v-if="isMiniMarket && section !== 'units'" cols="12" class="mt-1">
              <div class="pa-3 rounded-lg border d-flex flex-column gap-2">
                <VSwitch
                  :model-value="buysInBulk"
                  label="¿Lo compras por caja, bulto o paquete?"
                  color="primary"
                  density="compact"
                  hide-details
                  class="font-weight-bold"
                  @update:model-value="onBulkToggle"
                />
                <template v-if="buysInBulk">
                  <VRow dense class="align-center">
                    <VCol cols="12" sm="6">
                      <VCombobox
                        v-model="formData.purchase_unit_name"
                        label="Empaque de compra"
                        placeholder="Ej: Paquete, Caja"
                        :items="['Paquete', 'Caja', 'Bulto', 'Display']"
                        variant="outlined"
                        density="compact"
                        class="rounded-lg font-weight-bold"
                        hide-details="auto"
                        :error-messages="formErrors.purchase_unit_name"
                      />
                    </VCol>
                    <VCol cols="12" sm="6">
                      <VTextField
                        v-model.number="formData.units_per_inner_pack"
                        label="Unidades que trae"
                        type="number"
                        step="any"
                        min="2"
                        variant="outlined"
                        density="compact"
                        class="rounded-lg font-weight-bold"
                        hide-details="auto"
                        :error-messages="formErrors.units_per_inner_pack"
                      />
                    </VCol>
                  </VRow>
                  <span class="text-caption text-medium-emphasis">
                    Al comprar 1 <strong>{{ formData.purchase_unit_name || 'Paquete' }}</strong> ingresan <strong>{{ formData.units_per_inner_pack || 1 }}</strong> unidades al inventario.
                  </span>
                </template>
              </div>
            </VCol>

            <!-- Descripción -->
            <VCol
              v-if="!isPharmacy && isFieldEnabled('description')"
              cols="12"
              :md="isRestaurant && isFieldEnabled('photo_url') ? 8 : 12"
              :class="isRestaurant ? 'order-md-last' : ''"
            >
              <VTextarea v-model="formData.description" :label="`Descripción del ${labels.productSingular || 'Producto'}`"
                variant="outlined"
                :density="fieldDensity"
                rows="1"
                auto-grow
                persistent-placeholder
                :error-messages="formErrors.description"
                class="rounded-lg font-weight-black"
                hide-details="auto"
              />
            </VCol>
          </VRow>
        </VForm>
      </VCard>
    </div>

    <!-- Bloque Unidades y Empaque para Restaurante (columna izquierda en Tab 0) -->
    <VCard
      v-if="isRestaurant && section === 'units'"
      variant="flat"
      class="pa-3 bg-surface rounded-lg border h-100 d-flex flex-column gap-2"
    >
      <div class="d-flex align-center justify-space-between gap-2">
        <span class="text-subtitle-2 font-weight-bold text-high-emphasis">Unidades</span>
        <VChip v-if="unitsSummary" size="x-small" color="primary" variant="tonal" class="font-weight-bold">
          {{ unitsSummary }}
        </VChip>
      </div>

      <VBtnToggle
        :model-value="measureMode"
        mandatory
        density="compact"
        color="primary"
        variant="text"
        class="segmented-toggle rounded-lg bg-grey-lighten-4 pa-1 w-100"
        @update:model-value="selectMeasureMode"
      >
        <VBtn value="unit" size="small" variant="text" class="font-weight-bold text-none flex-grow-1">Unidad</VBtn>
        <VBtn value="weight" size="small" variant="text" class="font-weight-bold text-none flex-grow-1">Peso (Kg→g)</VBtn>
        <VBtn value="volume" size="small" variant="text" class="font-weight-bold text-none flex-grow-1">Volumen (L→ml)</VBtn>
      </VBtnToggle>

      <span v-if="!hasPackaging" class="text-caption text-medium-emphasis d-flex align-center gap-1">
        <VIcon icon="tabler-info-circle" size="15" class="flex-shrink-0" />
        {{ simpleModeNote }}
      </span>

      <VSwitch
        :model-value="hasPackaging"
        label="Empaques o cajas"
        color="primary"
        density="compact"
        hide-details
        class="font-weight-bold"
        @update:model-value="onPackagingToggle"
      />

      <template v-if="hasPackaging">
        <!-- Fila de envase: sin hueco muerto tras "Cada" -->
        <div class="d-flex align-center ga-2">
          <span class="text-caption font-weight-bold text-medium-emphasis flex-shrink-0">Cada</span>
          <VCombobox
            v-model="formData.pack_unit_name"
            label="Envase"
            placeholder="Paquetico, Bolsa"
            :items="['Unidad', 'Kg', 'Litro', 'Paquete', 'Envase', 'Bolsa', 'Botella', 'Lata', 'Porción']"
            variant="outlined"
            density="compact"
            class="rounded-lg font-weight-bold flex-grow-1"
            hide-details="auto"
            :error-messages="formErrors.pack_unit_name"
          />
          <VTextField
            v-model.number="formData.presentation"
            label="Trae"
            type="number"
            step="any"
            min="0.0001"
            variant="outlined"
            density="compact"
            style="max-width: 80px;"
            class="rounded-lg font-weight-bold flex-shrink-0"
            hide-details="auto"
            :error-messages="formErrors.presentation"
          />
          <VSelect
            v-model="formData.unit_of_measure"
            label="Medida"
            :items="recipeUnits"
            item-title="title"
            item-value="value"
            variant="outlined"
            density="compact"
            style="max-width: 90px;"
            class="rounded-lg font-weight-bold flex-shrink-0"
            hide-details="auto"
            :error-messages="formErrors.unit_of_measure"
          />
        </div>

        <!-- Compra por caja / display -->
        <div class="d-flex flex-column gap-1">
          <VCheckbox
            :model-value="buysInBulk"
            label="Compra por caja / display"
            color="primary"
            density="compact"
            hide-details
            class="font-weight-bold"
            @update:model-value="onBulkToggle"
          />
          <template v-if="buysInBulk">
            <div class="d-flex align-center ga-2">
              <span class="text-caption font-weight-bold text-medium-emphasis flex-shrink-0">1</span>
              <VCombobox
                v-model="formData.purchase_unit_name"
                label="Empaque mayor"
                placeholder="Caja, Display"
                :items="['Caja', 'Bulto', 'Paquete', 'Display', 'Fardo', 'Saco', 'Galón', 'Cubeta']"
                variant="outlined"
                density="compact"
                class="rounded-lg font-weight-bold flex-grow-1"
                hide-details="auto"
                :error-messages="formErrors.purchase_unit_name"
              />
              <VTextField
                v-model.number="formData.units_per_inner_pack"
                label="Trae"
                type="number"
                step="any"
                min="2"
                variant="outlined"
                density="compact"
                :suffix="formData.pack_unit_name || 'unid.'"
                style="max-width: 130px;"
                class="rounded-lg font-weight-bold flex-shrink-0"
                hide-details="auto"
                :error-messages="formErrors.units_per_inner_pack"
              />
            </div>
            <span class="text-caption text-medium-emphasis">
              Solo para conversión al registrar compras
            </span>
          </template>
        </div>
      </template>
    </VCard>
  </div>
</template>

<style scoped>
.group-neutral-chip {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  background-color: rgba(var(--v-theme-on-surface), 0.04) !important;
}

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
</style>
