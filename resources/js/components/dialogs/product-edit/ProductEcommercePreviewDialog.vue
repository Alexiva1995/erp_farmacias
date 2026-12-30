<script setup>
const props = defineProps({
  modelValue: { type: Boolean, required: true },
  imagePreviewUrl: { type: String, default: null },
});

const emit = defineEmits(["update:modelValue"]);

const closeDialog = () => {
  emit("update:modelValue", false);
};
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="340"
    scrollable
    @update:model-value="closeDialog"
  >
    <VCard class="rounded-lg border overflow-hidden pa-0 bg-surface">
      <div class="d-flex align-center justify-space-between px-4 py-3 border-b bg-surface">
        <span class="text-subtitle-2 font-weight-semibold text-high-emphasis">Vista previa en tienda</span>
        <VBtn
          icon="tabler-x"
          variant="text"
          color="default"
          size="small"
          density="compact"
          class="text-medium-emphasis"
          @click="closeDialog"
        />
      </div>
      <div class="bg-background" style="aspect-ratio: 1; overflow: hidden;">
        <img
          v-if="props.imagePreviewUrl"
          :src="props.imagePreviewUrl"
          style="width: 100%; height: 100%; object-fit: cover; display: block;"
          alt="Vista previa"
        />
      </div>
      <div class="px-4 py-2 text-center border-t bg-surface">
        <span class="text-caption text-medium-emphasis">Así se verá en el e-commerce</span>
      </div>
    </VCard>
  </VDialog>
</template>
