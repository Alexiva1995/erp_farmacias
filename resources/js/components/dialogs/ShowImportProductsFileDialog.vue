<script setup>
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { reactive, ref, watch } from "vue";

const props = defineProps({
  modelValue: { type: Boolean, required: true },
  selectedSupplier: { type: Object, default: () => ({}) },
});

const emit = defineEmits([
  "update:modelValue",
  "close-dialog",
  "refresh-products",
]);

const errors = ref({});
const activeFormat = ref("primary"); // 'primary' | 'secondary' | 'tertiary'

// Estructuras reactivas para formato principal, secundario y terciario
const formats = reactive({
  primary: {
    start_row: 1,
    cod_supplier: "",
    name: "",
    barcode_match: null,
    unit_cost: "",
    unit_cost_usd: "",
    unit_cost_usd_with_discount: "",
    active_ingredient: "",
    expiration: null,
    quantity: null,
    laboratory: "",
    credit_days: "",
    currency: null,
    file_keyword: "",
  },
  secondary: {
    start_row: 1,
    cod_supplier: "",
    name: "",
    barcode_match: null,
    unit_cost: "",
    unit_cost_usd: "",
    unit_cost_usd_with_discount: "",
    active_ingredient: "",
    expiration: null,
    quantity: null,
    laboratory: "",
    credit_days: "",
    currency: null,
    file_keyword: "",
  },
  tertiary: {
    start_row: 1,
    cod_supplier: "",
    name: "",
    barcode_match: null,
    unit_cost: "",
    unit_cost_usd: "",
    unit_cost_usd_with_discount: "",
    active_ingredient: "",
    expiration: null,
    quantity: null,
    laboratory: "",
    credit_days: "",
    currency: null,
    file_keyword: "",
  },
});

const file = ref(null);
const loading = ref(false);
const isSavingStructure = ref(false);

const formatDate = (dateString) => {
  if (!dateString || dateString === "No se ha establecido conexión")
    return "N/A";
  try {
    const date = new Date(dateString);
    const year = date.getUTCFullYear();
    const month = (date.getUTCMonth() + 1).toString().padStart(2, "0");
    const day = date.getUTCDate().toString().padStart(2, "0");
    return `${year}-${month}-${day}`;
  } catch (error) {
    return "Fecha inválida";
  }
};

const submitForm = async () => {
  errors.value = {};

  const current = formats[activeFormat.value];
  const form = new FormData();
  form.append("start_row", current.start_row || 1);
  form.append("cod_supplier", current.cod_supplier || "");
  form.append("name", current.name || "");
  form.append("barcode_match", current.barcode_match || "");
  form.append("quantity", current.quantity || "");
  form.append("unit_cost", current.unit_cost || "");
  form.append("unit_cost_usd", current.unit_cost_usd || "");
  form.append("unit_cost_usd_with_discount", current.unit_cost_usd_with_discount || "");
  form.append("active_ingredient", current.active_ingredient || "");
  form.append("laboratory", current.laboratory || "");
  form.append("expiration", current.expiration || "");
  form.append("credit_days", current.credit_days || "");
  form.append("fixed_credit_days", current.fixed_credit_days ?? "");
  form.append("file_keyword", current.file_keyword || "");
  form.append("format_type", activeFormat.value);
  form.append("save_as_secondary", activeFormat.value === "secondary" ? "1" : "0");
  form.append("save_as_tertiary", activeFormat.value === "tertiary" ? "1" : "0");

  if (current.currency !== null && current.currency !== "") {
    form.append("currency", current.currency);
  }

  let fileToUpload = file.value;
  if (Array.isArray(file.value) && file.value.length > 0) {
    fileToUpload = file.value[0];
  }

  if (!fileToUpload) {
    toast.error("Debes seleccionar un archivo Excel o CSV.");
    return;
  }

  form.append("file", fileToUpload);

  loading.value = true;
  try {
    const uploadUrl = `/suppliers/${props.selectedSupplier.id}/import`;

    const { data } = await axios.post(uploadUrl, form, {
      transformRequest: (data, headers) => {
        delete headers["Content-Type"];
        return data;
      },
    });

    const formatLabel = activeFormat.value === 'tertiary' ? 'Formato 3' : (activeFormat.value === 'secondary' ? 'Formato 2' : 'Formato 1');
    if (data?.master_sync_status === 'request_created') {
      toast.info(`Datos cargados (${formatLabel}). Se envió solicitud al Master para aprobar el cambio de plantilla.`);
    } else {
      toast.success(`Datos cargados correctamente para ${props.selectedSupplier.name} (${formatLabel})`);
    }

    file.value = null;
    emit("close-dialog");
    emit("refresh-products");
  } catch (error) {
    console.error("[Import] Error en la petición:", error);
    toast.error(
      `No se pudo cargar los datos del excel para el proveedor ${props.selectedSupplier.name}`
    );

    if (error.response && error.response.status === 422) {
      errors.value = error.response.data.errors || {};
    }
  } finally {
    loading.value = false;
  }
};

const saveOnlyStructure = async () => {
  if (!props.selectedSupplier?.id) {
    toast.error("No se ha seleccionado ningún proveedor.");
    return;
  }

  isSavingStructure.value = true;
  errors.value = {};

  const current = formats[activeFormat.value];
  const payload = {
    start_row: current.start_row || 1,
    cod_supplier: current.cod_supplier || "",
    name: current.name || "",
    barcode_match: current.barcode_match || "",
    quantity: current.quantity || "",
    unit_cost: current.unit_cost || "",
    unit_cost_usd: current.unit_cost_usd || "",
    unit_cost_usd_with_discount: current.unit_cost_usd_with_discount || "",
    active_ingredient: current.active_ingredient || "",
    laboratory: current.laboratory || "",
    expiration: current.expiration || "",
    credit_days: current.credit_days || "",
    file_keyword: current.file_keyword || "",
    format_type: activeFormat.value,
  };

  if (current.currency !== null && current.currency !== "") {
    payload.currency = current.currency;
  }

  try {
    const { data } = await axios.post(`/suppliers/${props.selectedSupplier.id}/save-structure`, payload);
    toast.success(data.message || "Configuración de columnas guardada correctamente.");
    emit("refresh-products");
  } catch (error) {
    console.error("[SaveStructure] Error:", error);
    if (error.response && error.response.status === 422) {
      errors.value = error.response.data.errors || {};
      toast.error("Por favor verifique los campos marcados en rojo.");
    } else {
      toast.error("No se pudo guardar la configuración del formato.");
    }
  } finally {
    isSavingStructure.value = false;
  }
};

const normalizeStructure = (raw) => {
  if (!raw) return {};
  if (Array.isArray(raw)) {
    const mapped = {};
    for (const item of raw) {
      if (item && item.target && item.file_field) {
        mapped[item.target] = item.file_field;
      }
    }
    return mapped;
  }
  return typeof raw === "object" ? raw : {};
};

const cleanCol = (val, fallback = "") => {
  if (val === undefined || val === null || val === "null") return fallback;
  return val;
};

const fetchSupplierConnection = async (id) => {
  try {
    const { data } = await axios.get(`suppliers/${id}/first-connection`);
    const structure = normalizeStructure(data.data?.structure);
    const secondaryStructure = normalizeStructure(data.data?.secondary_structure);
    const tertiaryStructure = normalizeStructure(data.data?.tertiary_structure);

    formats.primary = {
      start_row: structure.start_row ?? 1,
      cod_supplier: cleanCol(structure.cod_supplier),
      name: cleanCol(structure.name),
      barcode_match: cleanCol(structure.barcode_match, null),
      unit_cost: cleanCol(structure.unit_cost),
      unit_cost_usd: cleanCol(structure.unit_cost_usd),
      unit_cost_usd_with_discount: cleanCol(structure.unit_cost_usd_with_discount),
      active_ingredient: cleanCol(structure.active_ingredient),
      laboratory: cleanCol(structure.laboratory),
      expiration: cleanCol(structure.expiration, null),
      quantity: cleanCol(structure.quantity, null),
      credit_days: cleanCol(structure.credit_days),
      fixed_credit_days: structure.fixed_credit_days ?? "",
      currency: structure.currency ?? null,
      file_keyword: cleanCol(structure.file_keyword),
    };

    formats.secondary = {
      start_row: secondaryStructure.start_row ?? structure.start_row ?? 1,
      cod_supplier: cleanCol(secondaryStructure.cod_supplier),
      name: cleanCol(secondaryStructure.name),
      barcode_match: cleanCol(secondaryStructure.barcode_match, null),
      unit_cost: cleanCol(secondaryStructure.unit_cost),
      unit_cost_usd: cleanCol(secondaryStructure.unit_cost_usd),
      unit_cost_usd_with_discount: cleanCol(secondaryStructure.unit_cost_usd_with_discount),
      active_ingredient: cleanCol(secondaryStructure.active_ingredient),
      laboratory: cleanCol(secondaryStructure.laboratory, cleanCol(structure.laboratory)),
      expiration: cleanCol(secondaryStructure.expiration, null),
      quantity: cleanCol(secondaryStructure.quantity, null),
      credit_days: cleanCol(secondaryStructure.credit_days),
      fixed_credit_days: secondaryStructure.fixed_credit_days ?? "",
      currency: secondaryStructure.currency ?? null,
      file_keyword: cleanCol(secondaryStructure.file_keyword),
    };

    formats.tertiary = {
      start_row: tertiaryStructure.start_row ?? structure.start_row ?? 1,
      cod_supplier: cleanCol(tertiaryStructure.cod_supplier),
      name: cleanCol(tertiaryStructure.name),
      barcode_match: cleanCol(tertiaryStructure.barcode_match, null),
      unit_cost: cleanCol(tertiaryStructure.unit_cost),
      unit_cost_usd: cleanCol(tertiaryStructure.unit_cost_usd),
      unit_cost_usd_with_discount: cleanCol(tertiaryStructure.unit_cost_usd_with_discount),
      active_ingredient: cleanCol(tertiaryStructure.active_ingredient),
      laboratory: cleanCol(tertiaryStructure.laboratory, cleanCol(structure.laboratory)),
      expiration: cleanCol(tertiaryStructure.expiration, null),
      quantity: cleanCol(tertiaryStructure.quantity, null),
      credit_days: cleanCol(tertiaryStructure.credit_days),
      fixed_credit_days: tertiaryStructure.fixed_credit_days ?? "",
      currency: tertiaryStructure.currency ?? null,
      file_keyword: cleanCol(tertiaryStructure.file_keyword),
    };
  } catch (error) {
    console.error("Error al obtener estructura de conexión:", error);
  }
};

const handleCleanFormData = () => {
  file.value = null;
  activeFormat.value = "primary";
};

watch(
  () => props.selectedSupplier?.id,
  (supplierId) => {
    if (supplierId) {
      handleCleanFormData();
      fetchSupplierConnection(supplierId);
    }
  },
  { immediate: true }
);
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="840px"
    persistent
    scrollable
    @update:model-value="emit('close-dialog')"
  >
    <VCard class="detail-dialog-card overflow-hidden">
      <!-- Header Premium Institucional -->
      <VCardTitle class="pa-0">
        <div class="header-gradient pa-4 d-flex align-center shadow-sm">
          <VAvatar color="white" variant="flat" size="40" class="me-3 elevation-1 text-primary">
            <VIcon icon="tabler-file-upload" color="primary" size="22" />
          </VAvatar>
          <div class="d-flex flex-column leading-none text-white">
            <h2 class="text-h6 font-weight-black leading-tight mb-0 uppercase text-white">
              Cargar Productos desde Excel
            </h2>
            <span class="text-super-xs opacity-75 font-weight-bold uppercase letter-spacing-1">
              Importación Masiva • Soporte de Múltiples Formatos
            </span>
          </div>
          <VSpacer />
          <VBtn icon="tabler-x" variant="tonal" color="white" size="small" class="rounded-lg" @click="emit('close-dialog')" />
        </div>
      </VCardTitle>

      <VCardText class="pa-4 pa-sm-6 bg-light">

        <!-- Info del proveedor -->
        <div class="d-flex align-center gap-2 mb-3">
          <div class="header-indicator primary shadow-sm" />
          <span class="text-subtitle-2 font-weight-black text-high-emphasis uppercase letter-spacing-1">Información del Proveedor</span>
        </div>

        <VCard variant="flat" class="pa-4 bg-white rounded-xl border shadow-sm mb-4">
          <VRow>
            <VCol cols="12" sm="6">
              <div class="d-flex align-center gap-2 mb-1">
                <VIcon icon="tabler-building-store" size="14" color="primary" />
                <span class="text-super-xs font-weight-black text-disabled uppercase letter-spacing-1">Proveedor</span>
              </div>
              <div class="text-subtitle-2 font-weight-black text-high-emphasis">{{ selectedSupplier.name }}</div>
            </VCol>
            <VCol cols="12" sm="6">
              <div class="d-flex align-center gap-2 mb-1">
                <VIcon icon="tabler-calendar-time" size="14" color="primary" />
                <span class="text-super-xs font-weight-black text-disabled uppercase letter-spacing-1">Última Actualización</span>
              </div>
              <VChip
                :color="formatDate(selectedSupplier.last_connection) === 'N/A' ? 'warning' : 'success'"
                size="small"
                class="font-weight-black rounded-lg"
                variant="tonal"
              >
                {{ formatDate(selectedSupplier.last_connection) }}
              </VChip>
            </VCol>
          </VRow>
        </VCard>

        <!-- Tabs para seleccionar Formato 1, Formato 2 o Formato 3 -->
        <VCard variant="flat" class="mb-4 bg-white rounded-xl border shadow-sm pa-1">
          <VTabs
            v-model="activeFormat"
            color="primary"
            density="comfortable"
            grow
            class="format-tabs"
          >
            <VTab value="primary" class="text-none font-weight-bold py-2">
              <VIcon start icon="tabler-file-text" size="18" />
              Formato 1 (Principal)
            </VTab>
            <VTab value="secondary" class="text-none font-weight-bold py-2">
              <VIcon start icon="tabler-file-plus" size="18" />
              Formato 2 (Secundario)
            </VTab>
            <VTab value="tertiary" class="text-none font-weight-bold py-2">
              <VIcon start icon="tabler-file-star" size="18" />
              Formato 3 (Genial / Especial)
            </VTab>
          </VTabs>
        </VCard>

        <VCard variant="flat" class="pa-4 bg-white rounded-xl border shadow-sm mb-4">
          <VAlert
            :type="activeFormat === 'tertiary' ? 'success' : (activeFormat === 'secondary' ? 'warning' : 'info')"
            variant="tonal"
            density="compact"
            icon="tabler-info-circle"
            class="rounded-xl mb-4"
          >
            <span class="text-super-xs font-weight-black">
              Editando columnas para el <strong>{{ activeFormat === 'tertiary' ? 'Formato 3 (Genial / Tercero)' : (activeFormat === 'secondary' ? 'Formato 2 (Secundario / Alternativo)' : 'Formato 1 (Principal por Defecto)') }}</strong>.
              Indica la letra o número de columna en la que se encuentra cada campo en este archivo.
            </span>
          </VAlert>

          <VRow>
            <VCol cols="12">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">
                Palabra Clave en Archivo / Asunto (Opcional para detección automática en Gmail, ej: GENIAL, NACIONAL, IMPORTADOS)
              </span>
              <VTextField
                v-model="formats[activeFormat].file_keyword"
                type="text"
                placeholder="Ej: GENIAL"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                prepend-inner-icon="tabler-search"
                class="rounded-lg font-weight-black"
                :error-messages="errors.file_keyword"
              />
            </VCol>
            <VCol cols="6">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Fila de Inicio</span>
              <VTextField
                v-model="formats[activeFormat].start_row"
                type="text"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                prepend-inner-icon="tabler-row-insert-top"
                class="rounded-lg font-weight-black"
                :error-messages="errors.start_row"
              />
            </VCol>
            <VCol cols="6">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Nombre del Producto</span>
              <VTextField
                v-model="formats[activeFormat].name"
                type="text"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                prepend-inner-icon="tabler-tag"
                class="rounded-lg font-weight-black"
                :error-messages="errors.name"
              />
            </VCol>
            <VCol cols="6">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Código del Proveedor</span>
              <VTextField
                v-model="formats[activeFormat].cod_supplier"
                type="text"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                prepend-inner-icon="tabler-barcode"
                class="rounded-lg font-weight-black"
                :error-messages="errors.cod_supplier"
              />
            </VCol>
            <VCol cols="6">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Código de Barras</span>
              <VTextField
                v-model="formats[activeFormat].barcode_match"
                type="text"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                prepend-inner-icon="tabler-scan"
                class="rounded-lg font-weight-black"
                :error-messages="errors.barcode_match"
              />
            </VCol>
            <VCol cols="6">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Costo 1 (USD)</span>
              <VTextField
                v-model="formats[activeFormat].unit_cost_usd"
                type="text"
                placeholder="Ej. E o Columna Costo 1"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                prepend-inner-icon="tabler-currency-dollar"
                class="rounded-lg font-weight-black"
                :error-messages="errors.unit_cost_usd"
              />
            </VCol>
            <VCol cols="6">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Costo 2 (USD) (Opcional)</span>
              <VTextField
                v-model="formats[activeFormat].unit_cost_usd_with_discount"
                type="text"
                placeholder="Ej. F (Vacío = igual a Costo 1)"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                prepend-inner-icon="tabler-coin"
                class="rounded-lg font-weight-black"
                :error-messages="errors.unit_cost_usd_with_discount"
              />
            </VCol>
            <VCol cols="6">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Principio Activo</span>
              <VTextField
                v-model="formats[activeFormat].active_ingredient"
                type="text"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                prepend-inner-icon="tabler-flask"
                class="rounded-lg font-weight-black"
                :error-messages="errors.active_ingredient"
              />
            </VCol>
            <VCol cols="6">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Fecha de Expiración</span>
              <VTextField
                v-model="formats[activeFormat].expiration"
                type="text"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                prepend-inner-icon="tabler-calendar-x"
                class="rounded-lg font-weight-black"
                :error-messages="errors.expiration"
              />
            </VCol>
            <VCol cols="6">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Cantidad</span>
              <VTextField
                v-model="formats[activeFormat].quantity"
                type="text"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                prepend-inner-icon="tabler-packages"
                class="rounded-lg font-weight-black"
                :error-messages="errors.quantity"
              />
            </VCol>
            <VCol cols="6">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Laboratorio</span>
              <VTextField
                v-model="formats[activeFormat].laboratory"
                type="text"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                prepend-inner-icon="tabler-building-factory-2"
                class="rounded-lg font-weight-black"
                :error-messages="errors.laboratory"
              />
            </VCol>
            <VCol cols="6">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Días de Crédito (Columna)</span>
              <VTextField
                v-model="formats[activeFormat].credit_days"
                type="text"
                placeholder="Ej: F (opcional)"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                prepend-inner-icon="tabler-clock-dollar"
                class="rounded-lg font-weight-black"
                :error-messages="errors.credit_days"
              />
            </VCol>
            <VCol cols="6">
              <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Días de Crédito Fijos</span>
              <VTextField
                v-model="formats[activeFormat].fixed_credit_days"
                type="number"
                min="0"
                placeholder="Ej: 18 (si aplica a todo el archivo)"
                variant="outlined"
                density="comfortable"
                hide-details="auto"
                prepend-inner-icon="tabler-calendar-time"
                class="rounded-lg font-weight-black"
                :error-messages="errors.fixed_credit_days"
              />
            </VCol>
          </VRow>
        </VCard>

        <!-- Archivo Excel -->
        <div class="d-flex align-center gap-2 mb-3">
          <div class="header-indicator primary shadow-sm" />
          <span class="text-subtitle-2 font-weight-black text-high-emphasis uppercase letter-spacing-1">
            Archivo de Productos ({{ activeFormat === 'tertiary' ? 'Formato 3' : (activeFormat === 'secondary' ? 'Formato 2' : 'Formato 1') }})
          </span>
        </div>

        <VCard variant="flat" class="pa-4 bg-white rounded-xl border shadow-sm">
          <span class="text-super-xs font-weight-black text-disabled uppercase mb-1 d-block">Listado de Productos (.xlsx, .xls o .csv)</span>
          <VFileInput
            v-model="file"
            accept=".xlsx,.xls,.csv"
            variant="outlined"
            density="comfortable"
            prepend-inner-icon="tabler-file-spreadsheet"
            prepend-icon=""
            clearable
            hide-details="auto"
            class="rounded-lg font-weight-black"
            :error-messages="errors.file"
          />
        </VCard>

      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 pa-sm-6 bg-white border-t">
        <VRow dense class="w-100 ma-0">
          <VCol cols="12" sm="4" class="pa-1">
            <VBtn
              color="secondary"
              variant="outlined"
              height="50"
              block
              class="font-weight-black rounded-lg uppercase"
              @click="emit('close-dialog')"
            >
              Cancelar
            </VBtn>
          </VCol>
          <VCol cols="12" sm="4" class="pa-1">
            <VBtn
              color="info"
              variant="tonal"
              height="50"
              block
              class="font-weight-black rounded-lg uppercase"
              :loading="isSavingStructure"
              @click="saveOnlyStructure"
            >
              <VIcon start icon="tabler-device-floppy" size="18" />
              Guardar Configuración
            </VBtn>
          </VCol>
          <VCol cols="12" sm="4" class="pa-1">
            <VBtn
              color="primary"
              variant="flat"
              height="50"
              block
              class="font-weight-black rounded-lg shadow-primary uppercase"
              :loading="loading"
              @click="submitForm"
            >
              <VIcon start icon="tabler-upload" size="18" />
              Cargar con {{ activeFormat === 'tertiary' ? 'Formato 3' : (activeFormat === 'secondary' ? 'Formato 2' : 'Formato 1') }}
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

.header-indicator.primary { background-color: rgb(var(--v-theme-primary)); }
.header-indicator.secondary { background-color: rgb(var(--v-theme-secondary)); }

.shadow-primary {
  box-shadow: 0 4px 14px 0 rgba(var(--v-theme-primary), 0.39) !important;
}

.text-super-xs {
  font-size: 0.65rem !important;
  line-height: normal;
}

.letter-spacing-1 { letter-spacing: 1px !important; }
.leading-none { line-height: 1 !important; }
.leading-tight { line-height: 1.25 !important; }

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), 0.08) !important;
}
</style>
