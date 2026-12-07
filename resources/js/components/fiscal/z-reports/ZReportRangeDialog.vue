<script setup>
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { computed, reactive, ref, watch } from "vue";

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  report: { type: Object, default: () => ({}) },
});

const emit = defineEmits(["update:modelValue", "saved"]);

const isSaving = ref(false);
const autoRecalculate = ref(true);

const form = reactive({
  report_number: null,
  resequence_subsequent: true,
  cascade_subsequent_invoices: true,
  first_invoice_number: "",
  last_invoice_number: "",
  recalculate: true,
  exempt_amount: 0,
  base_16_amount: 0,
  iva_amount: 0,
  igtf_amount: 0,
  total_amount: 0,
});

const reportNumberChanged = computed(() => {
  const original = Number(props.report?.report_number || 0);
  const current = Number(form.report_number || 0);
  return current > 0 && current !== original;
});

watch(
  () => props.report,
  (newReport) => {
    if (newReport) {
      form.report_number = Number(newReport.report_number) || null;
      form.resequence_subsequent = true;
      form.cascade_subsequent_invoices = true;
      form.first_invoice_number = newReport.first_invoice_number || "";
      form.last_invoice_number = newReport.last_invoice_number || "";
      form.exempt_amount = Number(newReport.exempt_amount) || 0;
      form.base_16_amount = Number(newReport.base_16_amount) || 0;
      form.iva_amount = Number(newReport.iva_amount) || 0;
      form.igtf_amount = Number(newReport.igtf_amount) || 0;
      form.total_amount = Number(newReport.total_amount) || 0;
      autoRecalculate.value = true;
      form.recalculate = true;
    }
  },
  { immediate: true }
);

const handleSave = async () => {
  if (!props.report?.id) return;

  const parsedNumber = Number(form.report_number);
  if (!parsedNumber || parsedNumber < 1) {
    toast.error("Debes indicar un número de Reporte Z válido (mayor a 0).");
    return;
  }

  const hasFirst = String(form.first_invoice_number || "").trim() !== "";
  const hasLast = String(form.last_invoice_number || "").trim() !== "";
  if (hasFirst !== hasLast) {
    toast.error("Debes indicar tanto la factura inicial como la factura final.");
    return;
  }

  isSaving.value = true;

  const payload = {
    report_number: parsedNumber,
    resequence_subsequent: reportNumberChanged.value ? form.resequence_subsequent : false,
    cascade_subsequent_invoices: hasLast ? form.cascade_subsequent_invoices : false,
    first_invoice_number: hasFirst ? String(form.first_invoice_number).trim() : null,
    last_invoice_number: hasLast ? String(form.last_invoice_number).trim() : null,
    recalculate: autoRecalculate.value,
  };

  if (!autoRecalculate.value) {
    payload.exempt_amount = Number(form.exempt_amount) || 0;
    payload.base_16_amount = Number(form.base_16_amount) || 0;
    payload.iva_amount = Number(form.iva_amount) || 0;
    payload.igtf_amount = Number(form.igtf_amount) || 0;
    payload.total_amount = Number(form.total_amount) || 0;
  }

  try {
    const response = await axios.put(`/fiscal/z-reports/${props.report.id}/range`, payload);
    const updated = response.data?.data;
    toast.success("Reporte Z actualizado y Libro de Ventas recalculado.");
    emit("saved", updated);
    emit("update:modelValue", false);
  } catch (err) {
    console.error("Error al actualizar Reporte Z:", err);
    toast.error(err.response?.data?.message || "No se pudo actualizar el Reporte Z.");
  } finally {
    isSaving.value = false;
  }
};
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="560"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-xl overflow-hidden">
      <!-- Encabezado con Icono -->
      <VCardTitle class="d-flex align-center justify-space-between pa-4 bg-primary text-white">
        <div class="d-flex align-center gap-2">
          <VIcon icon="tabler-adjustments-alt" size="24" color="white" />
          <span class="text-h6 font-weight-bold text-white">
            Editar Reporte Z (Z {{ props.report?.report_number }})
          </span>
        </div>
        <VBtn icon="tabler-x" variant="text" color="white" size="small" @click="emit('update:modelValue', false)" />
      </VCardTitle>

      <VCardText class="pa-4 pt-5">
        <VAlert variant="tonal" color="info" density="compact" class="mb-4 rounded-lg">
          <div class="text-caption">
            Puedes ajustar el número de Reporte Z (los siguientes cortes continuarán desde este correlativo) y el rango de facturas para recalcular automáticamente el Reporte Z y el <strong>Libro de Ventas</strong> abierto.
          </div>
        </VAlert>

        <VRow density="comfortable">
          <VCol cols="12" sm="6">
            <VTextField
              v-model.number="form.report_number"
              type="number"
              min="1"
              label="N° Reporte Z"
              placeholder="Ej. 1"
              variant="outlined"
              density="compact"
              prepend-inner-icon="tabler-hash"
              required
            />
          </VCol>

          <VCol v-if="reportNumberChanged" cols="12" sm="6" class="d-flex align-center">
            <VSwitch
              v-model="form.resequence_subsequent"
              color="primary"
              label="Renumerar reportes posteriores en orden"
              density="compact"
              hide-details
            />
          </VCol>

          <VCol cols="12" sm="6">
            <VTextField
              v-model="form.first_invoice_number"
              label="Factura Inicial"
              placeholder="Ej. 14584"
              variant="outlined"
              density="compact"
              prepend-inner-icon="tabler-arrow-bar-to-right"
            />
          </VCol>

          <VCol cols="12" sm="6">
            <VTextField
              v-model="form.last_invoice_number"
              label="Factura Final"
              placeholder="Ej. 14592"
              variant="outlined"
              density="compact"
              prepend-inner-icon="tabler-arrow-bar-to-left"
            />
          </VCol>

          <VCol v-if="String(form.last_invoice_number || '').trim() !== ''" cols="12">
            <VSwitch
              v-model="form.cascade_subsequent_invoices"
              color="primary"
              label="Ajustar factura inicial de reportes posteriores en cascada"
              density="compact"
              hide-details
            />
          </VCol>

          <VCol cols="12">
            <VSwitch
              v-model="autoRecalculate"
              color="primary"
              label="Recalcular montos automáticamente según las facturas del rango"
              density="compact"
              hide-details
            />
          </VCol>

          <!-- Montos Manuales si no recalcula automáticamente -->
          <template v-if="!autoRecalculate">
            <VCol cols="12" sm="6">
              <VTextField
                v-model.number="form.exempt_amount"
                type="number"
                step="0.01"
                label="Ventas Exentas"
                variant="outlined"
                density="compact"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model.number="form.base_16_amount"
                type="number"
                step="0.01"
                label="Base Imponible (16%)"
                variant="outlined"
                density="compact"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model.number="form.iva_amount"
                type="number"
                step="0.01"
                label="IVA (16%)"
                variant="outlined"
                density="compact"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model.number="form.igtf_amount"
                type="number"
                step="0.01"
                label="IGTF (3%)"
                variant="outlined"
                density="compact"
              />
            </VCol>
          </template>
        </VRow>
      </VCardText>

      <VCardActions class="pa-4 d-flex justify-end gap-2 bg-background">
        <VBtn variant="text" color="secondary" @click="emit('update:modelValue', false)">
          Cancelar
        </VBtn>
        <VBtn
          color="primary"
          variant="elevated"
          :loading="isSaving"
          prepend-icon="tabler-check"
          @click="handleSave"
        >
          Guardar y Recalcular
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
