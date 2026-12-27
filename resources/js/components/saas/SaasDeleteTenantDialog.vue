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
    max-width="540px"
    persistent
    content-class="d-flex"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column">
      <VCardTitle class="pa-0 flex-shrink-0">
        <div class="py-3 px-5 header-gradient d-flex align-center shadow-sm">
          <VAvatar
            color="white"
            variant="flat"
            size="40"
            class="me-3 elevation-1 rounded-lg"
          >
            <VIcon
              icon="tabler-alert-triangle"
              size="24"
              class="modal-avatar-icon"
            />
          </VAvatar>
          <div class="d-flex flex-column leading-none">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
              ¿Eliminar Empresa?
            </h2>
            <div class="d-flex align-center gap-2 mt-1">
              <span
                class="text-white opacity-75 uppercase font-weight-bold"
                style="font-size: 0.65rem; letter-spacing: 0.05em;"
              >
                Destrucción permanente de instancia y base de datos
              </span>
            </div>
          </div>
          <VSpacer />
          <VBtn
            icon="tabler-x"
            variant="tonal"
            color="white"
            size="small"
            class="rounded-lg"
            :disabled="isDeleting"
            @click="close"
          />
        </div>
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

      <VCardActions class="py-3 px-5 bg-surface border-t flex-shrink-0">
        <div class="d-flex w-100 gap-3 flex-row">
          <div style="flex: 1 1 0;">
            <VBtn
              color="secondary"
              variant="outlined"
              :height="44"
              block
              class="font-weight-black rounded-lg text-button uppercase"
              :disabled="isDeleting"
              @click="close"
            >
              Cancelar
            </VBtn>
          </div>
          <div style="flex: 1 1 0;">
            <VBtn
              color="error"
              variant="flat"
              :height="44"
              block
              class="font-weight-black rounded-lg text-button uppercase"
              prepend-icon="tabler-trash"
              :loading="isDeleting"
              :disabled="isDeleting || !isConfirmationValid"
              @click="submit"
            >
              {{ isDeleting ? 'Eliminando...' : 'Eliminar Empresa' }}
            </VBtn>
          </div>
        </div>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.header-gradient {
  background: linear-gradient(135deg, rgb(var(--v-theme-secondary)) 0%, rgb(var(--v-theme-primary)) 100%) !important;
}

.detail-dialog-card {
  border-radius: 12px !important;
}

.modal-avatar-icon {
  color: rgb(var(--v-theme-primary)) !important;
}

.leading-none {
  line-height: 1 !important;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), 0.08) !important;
}

.text-button {
  font-size: 0.875rem !important;
  letter-spacing: 1px !important;
}

.uppercase {
  text-transform: uppercase;
}
</style>
