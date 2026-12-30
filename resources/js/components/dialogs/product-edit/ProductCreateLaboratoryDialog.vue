<script setup>
import { ref } from "vue";
import { storeToRefs } from "pinia";
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { useBrandingStore } from "@/stores/useBrandingStore";

const props = defineProps({
  modelValue: { type: Boolean, required: true },
});

const emit = defineEmits(["update:modelValue", "created"]);

const brandingStore = useBrandingStore();
const { isPharmacy, labels } = storeToRefs(brandingStore);

const newLabName = ref("");
const isSavingLab = ref(false);

const closeDialog = () => {
  emit("update:modelValue", false);
  newLabName.value = "";
};

const createLaboratory = async () => {
  if (!newLabName.value.trim()) return;

  isSavingLab.value = true;
  try {
    const response = await axios.post("/laboratories", {
      name: newLabName.value,
    });

    toast.success(`${labels.value.laboratorySingular} registrado con éxito`);
    emit("created", response.data.laboratory);
    closeDialog();
  } catch (error) {
    if (error.response && error.response.status === 422) {
      toast.error(error.response.data.errors?.name?.[0] || "Error de validación");
    } else {
      toast.error(`Error al crear ${labels.value.laboratorySingular.toLowerCase()}`);
    }
  } finally {
    isSavingLab.value = false;
  }
};
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="450px"
    transition="dialog-bottom-transition"
    @update:model-value="closeDialog"
  >
    <VCard class="rounded-lg border overflow-hidden bg-surface">
      <div class="px-5 py-3 bg-surface border-b d-flex align-center gap-3">
        <VAvatar
          color="primary"
          variant="tonal"
          size="34"
          rounded="lg"
        >
          <VIcon icon="tabler-flask-2" size="18" />
        </VAvatar>
        <div class="d-flex flex-column min-width-0">
          <h2 class="text-subtitle-1 font-weight-semibold text-high-emphasis mb-0">
            {{ isPharmacy ? 'Nuevo laboratorio' : `Nueva ${labels.laboratorySingular.toLowerCase()}` }}
          </h2>
          <span class="text-caption text-medium-emphasis">Registro maestro</span>
        </div>
        <VSpacer />
        <VBtn
          icon="tabler-x"
          variant="text"
          color="default"
          size="small"
          class="text-medium-emphasis"
          @click="closeDialog"
        />
      </div>

      <VCardText class="pa-5 bg-surface">
        <span class="text-caption font-weight-medium text-medium-emphasis mb-2 d-block">
          {{ isPharmacy ? 'Nombre oficial del laboratorio' : `Nombre oficial de la ${labels.laboratorySingular.toLowerCase()}` }}
        </span>
        <VTextField
          v-model="newLabName"
          :placeholder="isPharmacy ? 'Ej. Laboratorios Govimar' : `Ej. ${labels.laboratorySingular} ejemplo`"
          variant="outlined"
          density="compact"
          autofocus
          hide-details="auto"
          class="rounded-lg"
          @keydown.enter="createLaboratory"
        />
      </VCardText>

      <div class="px-5 py-3 bg-surface border-t d-flex justify-end gap-2">
        <VBtn
          color="default"
          variant="outlined"
          height="38"
          class="quiet-btn font-weight-medium text-none px-4"
          @click="closeDialog"
        >
          Cancelar
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          height="38"
          class="font-weight-semibold text-none px-5"
          :loading="isSavingLab"
          :disabled="!newLabName.trim()"
          @click="createLaboratory"
        >
          Guardar
        </VBtn>
      </div>
    </VCard>
  </VDialog>
</template>

<style scoped>
.quiet-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)) !important;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}
</style>
