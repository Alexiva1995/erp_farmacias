<script setup>
import { ref, onUnmounted, watch, nextTick } from 'vue';
import Cropper from 'cropperjs';
import 'cropperjs/dist/cropper.css';

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  imageSource: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue', 'confirm']);

const imageElement = ref(null);
const cropper     = ref(null);
const loading     = ref(false);
const ratioMode   = ref('1'); // 1:1 = proporción exacta del ecommerce

const ratios = [
  { label: '1:1 · Ecommerce', value: '1'    },
  { label: 'Libre',           value: 'free' },
  { label: '4:3',             value: '4/3'  },
  { label: '16:9',            value: '16/9' },
];

const getAspectRatio = () => {
  if (ratioMode.value === '1')   return 1;
  if (ratioMode.value === '4/3') return 4 / 3;
  if (ratioMode.value === '16/9') return 16 / 9;
  return NaN;
};

const initCropper = () => {
  if (cropper.value) { cropper.value.destroy(); cropper.value = null; }
  if (!imageElement.value) return;
  cropper.value = new Cropper(imageElement.value, {
    aspectRatio: getAspectRatio(),
    viewMode: 1,
    dragMode: 'move',
    autoCropArea: 0.85,
    restore: false,
    guides: true,
    center: true,
    highlight: false,
    cropBoxMovable: true,
    cropBoxResizable: true,
    toggleDragModeOnDblclick: false,
    responsive: true,
  });
};

watch(() => props.modelValue, async (val) => {
  if (val) {
    await nextTick();
    setTimeout(initCropper, 300);
  } else if (cropper.value) {
    cropper.value.destroy();
    cropper.value = null;
  }
});

watch(ratioMode, () => {
  cropper.value?.setAspectRatio(getAspectRatio());
});

onUnmounted(() => { if (cropper.value) cropper.value.destroy(); });

const rotateLeft  = () => cropper.value?.rotate(-90);
const rotateRight = () => cropper.value?.rotate(90);
const zoomIn      = () => cropper.value?.zoom(0.1);
const zoomOut     = () => cropper.value?.zoom(-0.1);
const reset       = () => cropper.value?.reset();

const handleConfirm = () => {
  if (!cropper.value) return;
  loading.value = true;
  const canvas = cropper.value.getCroppedCanvas({
    maxWidth: 1400, maxHeight: 1400,
    fillColor: '#fff',
    imageSmoothingEnabled: true,
    imageSmoothingQuality: 'high',
  });
  canvas.toBlob((blob) => {
    loading.value = false;
    const file = new File([blob], 'product-image.jpg', { type: 'image/jpeg', lastModified: Date.now() });
    emit('confirm', file);
    emit('update:modelValue', false);
  }, 'image/jpeg', 0.92);
};

const closeDialog = () => emit('update:modelValue', false);
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="600"
    persistent
    scrollable
    transition="scale-transition"
  >
    <VCard class="cropper-card rounded-lg border overflow-hidden bg-surface">
      <!-- Cabecera neutra -->
      <div class="px-5 py-3 bg-surface border-b d-flex align-center gap-3">
        <VAvatar color="primary" variant="tonal" size="34" rounded="lg">
          <VIcon icon="tabler-crop" size="18" />
        </VAvatar>
        <span class="text-subtitle-1 font-weight-semibold text-high-emphasis">Recortar fotografía</span>
        <VSpacer />
        <VBtn icon="tabler-x" variant="text" color="default" size="small" class="text-medium-emphasis" @click="closeDialog" />
      </div>

      <VCardText class="pa-4 bg-background">
        <div class="cropper-container rounded-lg border overflow-hidden">
          <img
            ref="imageElement"
            :src="props.imageSource"
            class="max-width-100"
            style="display: block; max-width: 100%;"
          />
        </div>

        <!-- Selector de relación de aspecto -->
        <div class="d-flex justify-center gap-2 mt-4 flex-wrap">
          <VChip
            v-for="r in ratios"
            :key="r.value"
            :color="ratioMode === r.value ? 'primary' : undefined"
            :variant="ratioMode === r.value ? 'tonal' : 'outlined'"
            size="small"
            density="comfortable"
            class="font-weight-medium cursor-pointer"
            @click="ratioMode = r.value"
          >{{ r.label }}</VChip>
        </div>

        <!-- Controles de transformación -->
        <div class="d-flex justify-center gap-2 mt-3 flex-wrap">
          <VBtn icon="tabler-zoom-in" variant="outlined" color="default" size="small" class="quiet-btn" @click="zoomIn" title="Acercar" />
          <VBtn icon="tabler-zoom-out" variant="outlined" color="default" size="small" class="quiet-btn" @click="zoomOut" title="Alejar" />
          <VBtn icon="tabler-rotate-2" variant="outlined" color="default" size="small" class="quiet-btn" @click="rotateLeft" title="Rotar izquierda" />
          <VBtn icon="tabler-rotate-clockwise" variant="outlined" color="default" size="small" class="quiet-btn" @click="rotateRight" title="Rotar derecha" />
          <VBtn icon="tabler-refresh" variant="outlined" color="default" size="small" class="quiet-btn" @click="reset" title="Restablecer" />
        </div>

        <div class="text-center mt-3 text-caption text-medium-emphasis">
          Arrastra para mover · Ajusta las esquinas para recortar
        </div>
      </VCardText>

      <div class="px-5 py-3 bg-surface border-t d-flex justify-end gap-2">
        <VBtn
          variant="outlined"
          color="default"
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
          :loading="loading"
          @click="handleConfirm"
        >
          Aplicar recorte
        </VBtn>
      </div>
    </VCard>
  </VDialog>
</template>

<style scoped>
.cropper-container {
  background-color: rgba(var(--v-theme-on-surface), 0.92);
  min-height: 300px;
  max-height: 400px;
  display: flex;
  align-items: center;
  justify-content: center;
}

.quiet-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)) !important;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

/* Personalización de Cropper.js */
:deep(.cropper-view-box),
:deep(.cropper-face) {
  border-radius: 8px;
}

:deep(.cropper-view-box) {
  outline: 0;
  box-shadow: 0 0 0 1px rgb(var(--v-theme-primary));
}
</style>
