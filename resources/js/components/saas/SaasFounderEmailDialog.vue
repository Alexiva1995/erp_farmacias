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
    max-width="500"
    persistent
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-xl">
      <VCardTitle class="pa-5 d-flex align-center justify-space-between">
        <div class="d-flex align-center ga-2">
          <VIcon icon="tabler-crown" color="warning" />
          <span class="text-h6 font-weight-bold">Enviar Correo Plan Fundador</span>
        </div>
        <VBtn icon="tabler-x" variant="text" size="small" @click="close" />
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
      <VCardActions class="pa-4 justify-end ga-2">
        <VBtn variant="text" @click="close">Cancelar</VBtn>
        <VBtn
          color="warning"
          variant="flat"
          prepend-icon="tabler-send"
          :loading="isSending"
          :disabled="isSending"
          @click="submit"
        >
          Enviar Propuesta
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
