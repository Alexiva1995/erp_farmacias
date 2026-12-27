<script setup>
import { ref, reactive, watch } from 'vue'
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
  domain: {
    type: String,
    default: '',
  },
})

const emit = defineEmits(['update:modelValue', 'sent'])

const isSending = ref(false)

const form = reactive({
  tenant_id: '',
  company_name: '',
  email: '',
  domain: '',
})

watch(() => props.modelValue, (open) => {
  if (!open || !props.tenant) return
  const raw = props.tenant?.raw ?? props.tenant
  form.tenant_id = raw.id
  form.company_name = raw.company_name || raw.id
  form.email = raw.contact_email || ''
  form.domain = props.domain || ''
})

const close = () => {
  emit('update:modelValue', false)
}

const submit = async () => {
  if (!form.email) {
    toast.error('Ingresa el correo electrónico de destino')
    return
  }
  isSending.value = true
  try {
    const { data } = await axios.post(`/central/tenants/${form.tenant_id}/send-founder-plan-email`, {
      email: form.email,
    })
    toast.success(data?.message || 'Correo Plan Fundador enviado exitosamente')
    close()
    emit('sent')
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al enviar el correo del Plan Fundador')
  } finally {
    isSending.value = false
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
              icon="tabler-crown"
              size="24"
              class="modal-avatar-icon"
            />
          </VAvatar>
          <div class="d-flex flex-column leading-none">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
              Enviar Correo Plan Fundador
            </h2>
            <div class="d-flex align-center gap-2 mt-1">
              <span
                class="text-white opacity-75 uppercase font-weight-bold"
                style="font-size: 0.65rem; letter-spacing: 0.05em;"
              >
                {{ form.company_name || 'Propuesta comercial Plan Fundador' }}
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
            :disabled="isSending"
            @click="close"
          />
        </div>
      </VCardTitle>
      <VDivider />
      <VCardText class="pa-5">
        <VAlert type="warning" variant="tonal" density="compact" class="mb-4">
          <strong>{{ form.company_name }}</strong>
          <span v-if="form.domain"> · {{ form.domain }}</span>
          <div class="text-caption mt-1">
            Envía la propuesta comercial del Plan Fundador: beneficios completos del Plan Pro ($50 USD) a tarifa vitalicia de $30 USD/mes, AI Assistance, carga automática de facturas y usuarios/equipos ilimitados.
          </div>
        </VAlert>

        <VRow>
          <VCol cols="12">
            <VTextField
              v-model="form.email"
              label="Correo Electrónico de Destino *"
              type="email"
              placeholder="cliente@empresa.com"
              prepend-inner-icon="tabler-mail"
              variant="outlined"
              density="comfortable"
              hint="Si lo modificas, quedará guardado como correo de contacto del tenant."
              persistent-hint
            />
          </VCol>
        </VRow>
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
              :disabled="isSending"
              @click="close"
            >
              Cancelar
            </VBtn>
          </div>
          <div style="flex: 1 1 0;">
            <VBtn
              color="primary"
              variant="flat"
              :height="44"
              block
              class="font-weight-black rounded-lg shadow-primary text-button uppercase"
              prepend-icon="tabler-send"
              :loading="isSending"
              :disabled="isSending"
              @click="submit"
            >
              Enviar Propuesta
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

.shadow-primary {
  box-shadow: 0 4px 14px 0 rgba(var(--v-theme-primary), 0.39) !important;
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
