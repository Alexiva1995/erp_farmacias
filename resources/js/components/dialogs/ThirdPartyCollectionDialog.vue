<script setup>
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { computed, reactive, ref, watch } from "vue";
import { useDisplay } from "vuetify";

const { mobile } = useDisplay();

const props = defineProps({
  isDialogVisible: {
    type: Boolean,
    required: true,
  },
});

const emit = defineEmits(["update:isDialogVisible", "saved"]);

const dialogVisible = computed({
  get: () => props.isDialogVisible,
  set: (val) => emit("update:isDialogVisible", val),
});

const providers = [
  { title: "Zoom (Guía)", value: "Zoom" },
  { title: "MRW (Guía)", value: "MRW" },
  { title: "Tealca (Guía)", value: "Tealca" },
  { title: "Otro Tercero", value: "Otro" },
];

const currencies = [
  { title: "Dólares (USD)", value: "USD" },
  { title: "Pesos (COP)", value: "COP" },
  { title: "Bolívares (BS)", value: "BS" },
];

const form = reactive({
  provider: "Zoom",
  reference: "",
  currency: "USD",
  payment_method: "CASH",
  amount: "",
  notes: "",
});

const errors = reactive({
  provider: [],
  reference: [],
  currency: [],
  amount: [],
  notes: [],
});

const submitting = ref(false);

const resetForm = () => {
  form.provider = "Zoom";
  form.reference = "";
  form.currency = "USD";
  form.payment_method = "CASH";
  form.amount = "";
  form.notes = "";
  Object.keys(errors).forEach((k) => {
    errors[k] = [];
  });
};

watch(
  () => props.isDialogVisible,
  (visible) => {
    if (visible) {
      resetForm();
    }
  }
);

const closeDialog = () => {
  dialogVisible.value = false;
};

const submitForm = async () => {
  Object.keys(errors).forEach((k) => {
    errors[k] = [];
  });

  if (!form.reference?.trim()) {
    errors.reference = ["El número de guía o referencia es obligatorio."];
  }
  const parsedAmount = parseFloat(form.amount);
  if (!parsedAmount || parsedAmount <= 0) {
    errors.amount = ["Ingresa un monto válido mayor a cero."];
  }

  if (errors.reference.length > 0 || errors.amount.length > 0) {
    return;
  }

  submitting.value = true;
  try {
    await axios.post("/finances/cash-closure/third-party-collections", {
      provider: form.provider,
      reference: form.reference.trim(),
      currency: form.currency,
      payment_method: "CASH",
      amount: parsedAmount,
      notes: form.notes?.trim() || null,
    });

    toast.success("Ingreso en efectivo por tercero registrado en caja.");
    emit("saved");
    closeDialog();
  } catch (error) {
    if (error.response?.status === 422 && error.response?.data?.errors) {
      const serverErrors = error.response.data.errors;
      Object.keys(serverErrors).forEach((field) => {
        if (errors[field] !== undefined) {
          errors[field] = serverErrors[field];
        }
      });
    } else {
      const msg = error.response?.data?.message || "No se pudo registrar el recaudo.";
      toast.error(msg);
    }
  } finally {
    submitting.value = false;
  }
};
</script>

<template>
  <VDialog
    v-model="dialogVisible"
    max-width="520"
    persistent
    :fullscreen="mobile"
  >
    <VCard class="rounded-xl">
      <VCardTitle class="d-flex align-center justify-space-between pa-5 pb-3">
        <div class="d-flex align-center gap-3">
          <VAvatar color="primary" variant="tonal" size="38" class="rounded-lg">
            <VIcon icon="tabler-package-import" size="20" />
          </VAvatar>
          <div>
            <div class="text-subtitle-1 font-weight-bold">
              Ingreso Efectivo Terceros
            </div>
            <div class="text-caption text-medium-emphasis">
              Guías Zoom u otros recaudos (no altera ventas del día)
            </div>
          </div>
        </div>
        <VBtn icon="tabler-x" variant="text" size="small" @click="closeDialog" />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-5">
        <VAlert type="info" variant="tonal" density="compact" class="mb-4 rounded-lg">
          Este monto suma únicamente al efectivo físico en gaveta para tu cuadre de cierre, sin inflar estadísticas de venta.
        </VAlert>

        <VRow dense>
          <VCol cols="12" sm="6">
            <VSelect
              v-model="form.provider"
              :items="providers"
              label="Aliado / Servicio"
              variant="outlined"
              density="comfortable"
              :error-messages="errors.provider"
            />
          </VCol>

          <VCol cols="12" sm="6">
            <VSelect
              v-model="form.currency"
              :items="currencies"
              label="Moneda en Efectivo"
              variant="outlined"
              density="comfortable"
              :error-messages="errors.currency"
            />
          </VCol>

          <VCol cols="12" sm="6">
            <VTextField
              v-model="form.reference"
              label="N° de Guía / Referencia"
              placeholder="Ej. ZOOM-123456"
              variant="outlined"
              density="comfortable"
              :error-messages="errors.reference"
            />
          </VCol>

          <VCol cols="12" sm="6">
            <VTextField
              v-model="form.amount"
              label="Monto Recibido"
              type="number"
              min="0.01"
              step="0.01"
              variant="outlined"
              density="comfortable"
              :error-messages="errors.amount"
            />
          </VCol>

          <VCol cols="12">
            <VTextField
              v-model="form.notes"
              label="Observación (opcional)"
              placeholder="Ej. Pago de flete guía cliente"
              variant="outlined"
              density="comfortable"
              :error-messages="errors.notes"
            />
          </VCol>
        </VRow>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 justify-end gap-2">
        <VBtn
          variant="text"
          :disabled="submitting"
          @click="closeDialog"
        >
          Cancelar
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          :loading="submitting"
          :disabled="submitting"
          prepend-icon="tabler-check"
          @click="submitForm"
        >
          Registrar en Caja
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
