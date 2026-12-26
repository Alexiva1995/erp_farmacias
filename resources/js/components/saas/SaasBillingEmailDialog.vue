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
})

const emit = defineEmits(['update:modelValue', 'sent'])

const isSending = ref(false)
const isLoadingRate = ref(false)

const form = reactive({
  tenant_id: '',
  company_name: '',
  email: '',
  plan: '',
  usd_amount: 30,
  billing_date: '',
  rate: null,
})

const formatPlanLabel = (codeOrName) => {
  const normalized = String(codeOrName || 'basic').trim().toLowerCase()
  if (['basic', 'esencial', 'plan basic', 'plan básico', 'básico'].includes(normalized)) {
    return 'Esencial'
  }
  if (['pro', 'plan pro'].includes(normalized)) {
    return 'Pro'
  }
  return codeOrName || 'Esencial'
}

// Carga la tasa COP desde las tasas configuradas del sistema (con respaldo en Configuración Global SaaS)
const loadDefaultCopRate = async () => {
  isLoadingRate.value = true
  try {
    const { data } = await axios.get('/public/exchange-rates')
    const rates = Array.isArray(data) ? data : (Array.isArray(data?.data) ? data.data : [])
    const copRow = rates.find(r => String(r?.currency_code || r?.code || '').toUpperCase() === 'COP')
    const systemRate = Number(copRow?.rate)
    if (Number.isFinite(systemRate) && systemRate > 0) {
      form.rate = systemRate
      return
    }

    const fallbackResp = await axios.get('/central/saas/settings')
    const configuredRate = Number(fallbackResp?.data?.data?.default_cop_rate)
    form.rate = Number.isFinite(configuredRate) && configuredRate > 0 ? configuredRate : null
  } catch {
    form.rate = null
    toast.error('No se pudo cargar la tasa COP desde las tasas del sistema')
  } finally {
    isLoadingRate.value = false
  }
}

watch(() => props.modelValue, (open) => {
  if (!open || !props.tenant) return
  const raw = props.tenant?.raw ?? props.tenant
  form.tenant_id = raw.id
  form.company_name = raw.company_name || raw.id
  form.email = raw.contact_email || ''
  form.plan = raw.plan || 'basic'
  form.usd_amount = Number(raw.monthly_price ?? 30)
  form.billing_date = raw.billing_date || ''
  form.rate = null
  loadDefaultCopRate()
})

const close = () => {
  emit('update:modelValue', false)
}

const submit = async () => {
  if (!form.email) {
    toast.error('Ingresa el correo electrónico de destino')
    return
  }
  const numericRate = form.rate !== null && form.rate !== '' ? Number(form.rate) : null
  if (numericRate !== null && (!Number.isFinite(numericRate) || numericRate < 1)) {
    toast.error('Ingresa una tasa de cambio COP válida')
    return
  }

  isSending.value = true
  try {
    const payload = {
      email: form.email,
      ...(numericRate !== null ? { rate: numericRate } : {}),
    }
    const { data } = await axios.post(`/central/tenants/${form.tenant_id}/send-billing-email`, payload)
    toast.success(data?.message || 'Correo de cobro enviado exitosamente')
    close()
    emit('sent')
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al enviar el correo de cobro')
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
          <VIcon icon="tabler-mail-forward" color="info" />
          <span class="text-h6 font-weight-bold">Enviar Correo de Cobro</span>
        </div>
        <VBtn icon="tabler-x" variant="text" size="small" :disabled="isSending" @click="close" />
      </VCardTitle>
      <VDivider />
      <VCardText class="pa-5">
        <VAlert type="info" variant="tonal" density="compact" class="mb-4">
          <strong>{{ form.company_name }}</strong> · Plan: <strong>{{ formatPlanLabel(form.plan) }}</strong> ·
          <strong>${{ Number(form.usd_amount).toFixed(2) }} USD</strong> · Vence: <strong>{{ form.billing_date || 'Sin definir' }}</strong>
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
              hint="Si lo modificas, quedará guardado como correo de cobro del tenant."
              persistent-hint
            />
          </VCol>
          <VCol cols="12">
            <VTextField
              v-model.number="form.rate"
              label="Tasa de Cambio (COP)"
              type="number"
              min="1"
              step="0.01"
              prepend-inner-icon="tabler-currency-dollar"
              variant="outlined"
              density="comfortable"
              :loading="isLoadingRate"
              :disabled="isLoadingRate || isSending"
              hint="Precargada desde las tasas configuradas del sistema."
              persistent-hint
            />
          </VCol>
        </VRow>
      </VCardText>
      <VDivider />
      <VCardActions class="pa-4 justify-end ga-2">
        <VBtn variant="text" :disabled="isSending" @click="close">Cancelar</VBtn>
        <VBtn
          color="info"
          variant="flat"
          prepend-icon="tabler-send"
          :loading="isSending"
          :disabled="isSending || isLoadingRate"
          @click="submit"
        >
          Enviar Correo
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
