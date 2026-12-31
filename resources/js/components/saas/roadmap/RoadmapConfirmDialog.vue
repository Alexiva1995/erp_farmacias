<script setup>
defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  title: {
    type: String,
    default: 'Confirmar eliminación',
  },
  message: {
    type: String,
    default: '¿Seguro que deseas eliminar este registro? Esta acción no se puede deshacer.',
  },
  confirmText: {
    type: String,
    default: 'Eliminar',
  },
  cancelText: {
    type: String,
    default: 'Cancelar',
  },
  loading: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'confirm', 'cancel'])

const close = () => {
  emit('update:modelValue', false)
  emit('cancel')
}

const confirm = () => {
  emit('confirm')
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="440"
    :persistent="loading"
    :z-index="2500"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard
      elevation="0"
      class="roadmap-confirm-card bg-surface rounded-lg overflow-hidden"
    >
      <div class="d-flex align-start gap-3 pa-5">
        <VAvatar
          color="error"
          variant="tonal"
          size="38"
          rounded="lg"
          class="flex-shrink-0"
        >
          <VIcon
            icon="tabler-alert-triangle"
            size="20"
          />
        </VAvatar>

        <div class="min-width-0 flex-grow-1">
          <h3 class="text-subtitle-1 font-weight-semibold text-high-emphasis mb-1">
            {{ title }}
          </h3>
          <p class="text-body-2 text-medium-emphasis mb-0">
            {{ message }}
          </p>
        </div>

        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          color="default"
          class="text-medium-emphasis flex-shrink-0"
          :disabled="loading"
          aria-label="Cerrar"
          @click="close"
        />
      </div>

      <div class="roadmap-confirm-footer d-flex align-center justify-end gap-2 px-5 py-3 bg-surface">
        <VBtn
          variant="outlined"
          color="default"
          height="38"
          class="text-none text-body-2 font-weight-medium"
          :disabled="loading"
          @click="close"
        >
          {{ cancelText }}
        </VBtn>
        <VBtn
          color="error"
          variant="flat"
          height="38"
          class="text-none text-body-2 font-weight-medium"
          :loading="loading"
          :disabled="loading"
          @click="confirm"
        >
          {{ confirmText }}
        </VBtn>
      </div>
    </VCard>
  </VDialog>
</template>

<style scoped>
.roadmap-confirm-card {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.roadmap-confirm-footer {
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
</style>
