<script setup>
import { reactive, ref, watch } from "vue";

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  isImporting: { type: Boolean, default: false },
});

const emit = defineEmits(["update:modelValue", "submit"]);

const monthsList = [
  { value: 1, title: "Enero" },
  { value: 2, title: "Febrero" },
  { value: 3, title: "Marzo" },
  { value: 4, title: "Abril" },
  { value: 5, title: "Mayo" },
  { value: 6, title: "Junio" },
  { value: 7, title: "Julio" },
  { value: 8, title: "Agosto" },
  { value: 9, title: "Septiembre" },
  { value: 10, title: "Octubre" },
  { value: 11, title: "Noviembre" },
  { value: 12, title: "Diciembre" },
];

const currentYear = new Date().getFullYear();
const yearsList = [currentYear - 2, currentYear - 1, currentYear, currentYear + 1];

const form = reactive({
  year: currentYear,
  month: 9,
  file: null,
});

const fileError = ref("");

watch(
  () => props.modelValue,
  (open) => {
    if (open) {
      form.file = null;
      fileError.value = "";
    }
  }
);

const closeDialog = () => {
  emit("update:modelValue", false);
};

const handleSubmit = () => {
  const selectedFile = Array.isArray(form.file) ? form.file[0] : form.file;
  if (!selectedFile) {
    fileError.value = "Debes seleccionar un archivo Excel o CSV.";
    return;
  }

  fileError.value = "";
  emit("submit", {
    year: form.year,
    month: form.month,
    file: selectedFile,
  });
};
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="540"
    persistent
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-lg">
      <VCardTitle class="d-flex align-center justify-space-between pa-4">
        <div class="d-flex align-center gap-2">
          <VIcon icon="tabler-file-upload" color="primary" />
          <span class="text-h6 font-weight-bold">Importar Libro Base de Inventario</span>
        </div>
        <VBtn icon variant="text" size="small" :disabled="isImporting" @click="closeDialog">
          <VIcon>tabler-x</VIcon>
        </VBtn>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4">
        <VAlert type="info" variant="tonal" density="compact" class="mb-4">
          Este archivo se guardará como período <strong>Cerrado</strong> para que el mes siguiente tome su columna <strong>EXISTENCIA</strong> y <strong>COSTO PROMEDIO UNITARIO</strong> como inventario inicial. No modifica el stock actual del catálogo.
        </VAlert>

        <VRow dense>
          <VCol cols="12" sm="6">
            <VSelect
              v-model="form.year"
              :items="yearsList"
              label="Año Fiscal del Archivo"
              density="compact"
              variant="outlined"
              :disabled="isImporting"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VSelect
              v-model="form.month"
              :items="monthsList"
              item-title="title"
              item-value="value"
              label="Mes del Archivo"
              density="compact"
              variant="outlined"
              :disabled="isImporting"
            />
          </VCol>
          <VCol cols="12">
            <VFileInput
              v-model="form.file"
              label="Archivo Excel o CSV (Art. 177 LISR)"
              accept=".xlsx,.xls,.csv"
              prepend-icon=""
              prepend-inner-icon="tabler-file-spreadsheet"
              density="compact"
              variant="outlined"
              show-size
              :error-messages="fileError"
              :disabled="isImporting"
              @update:model-value="fileError = ''"
            />
          </VCol>
        </VRow>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 justify-end gap-2">
        <VBtn variant="outlined" color="secondary" :disabled="isImporting" @click="closeDialog">
          Cancelar
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-upload"
          :loading="isImporting"
          :disabled="isImporting"
          @click="handleSubmit"
        >
          Importar y Cerrar Período
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
