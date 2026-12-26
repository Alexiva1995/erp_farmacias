<script setup>
import { ref, computed, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  tenant: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['update:modelValue', 'deleted'])

const isDeleting = ref(false)
const confirmationInput = ref('')

const expectedTenantId = computed(() =>
  String(props.tenant?.id ?? props.tenant?.raw?.id ?? '').trim(),
)

const companyName = computed(() =>
  props.tenant?.company_name
  ?? props.tenant?.raw?.company_name
  ?? expectedTenantId.value,
)

const databaseName = computed(() =>
  props.tenant?.database ?? props.tenant?.raw?.database ?? '',
)

const isConfirmationValid = computed(() =>
  expectedTenantId.value !== ''
  && confirmationInput.value.trim() === expectedTenantId.value,
)

watch(() => props.modelValue, () => {
  confirmationInput.value = ''
})

const close = () => {
  confirmationInput.value = ''
  emit('update:modelValue', false)
}

const submit = async () => {
  if (!props.tenant || !isConfirmationValid.value) return
  isDeleting.value = true
  try {
    const response = await axios.delete(`/central/tenants/${expectedTenantId.value}`, {
      params: { database: databaseName.value || undefined },
    })
    toast.success(response.data.message || 'Empresa y base de datos eliminadas exitosamente')
    close()
    emit('deleted')
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al eliminar la empresa')
  } finally {
    isDeleting.value = false
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="500"
    persistent
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-xl">
      <VCardTitle class="pa-5 d-flex align-center justify-space-between">
        <div>
          <div class="d-flex align-center ga-2">
            <VIcon icon="tabler-alert-triangle" color="error" />
            <span class="text-h6 font-weight-bold">¿Eliminar Empresa?</span>
          </div>
          <div class="text-caption text-medium-emphasis">
            Destrucción permanente de instancia y base de datos
          </div>
        </div>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          :disabled="isDeleting"
          @click="close"
        />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-5">
        <VAlert type="error" variant="tonal" density="compact" class="mb-4">
          ¿Estás seguro de que deseas eliminar permanentemente a
          <strong>{{ companyName }}</strong>?
          <div v-if="databaseName" class="text-caption font-weight-bold mt-1">
            Base de datos que se destruirá en MySQL: {{ databaseName }}
          </div>
          <div class="text-caption mt-1">
            Esta acción eliminará el subdominio, revocará su licencia y destruirá su base de datos física en MySQL.
          </div>
        </VAlert>

        <VTextField
          v-model="confirmationInput"
          :label="`Escribe '${expectedTenantId}' para confirmar`"
          :placeholder="expectedTenantId"
          variant="outlined"
          density="comfortable"
          autocomplete="off"
          :disabled="isDeleting"
          hint="Debes escribir el identificador exacto de la empresa para habilitar la eliminación."
          persistent-hint
        />
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 justify-end ga-2">
        <VBtn
          variant="text"
          :disabled="isDeleting"
          @click="close"
        >
          Cancelar
        </VBtn>
        <VBtn
          color="error"
          variant="flat"
          prepend-icon="tabler-trash"
          :loading="isDeleting"
          :disabled="isDeleting || !isConfirmationValid"
          @click="submit"
        >
          {{ isDeleting ? 'Eliminando...' : 'Eliminar Empresa' }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
