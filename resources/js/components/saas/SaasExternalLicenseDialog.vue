<script setup>
import { ref, reactive, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  verticalOptions: {
    type: Array,
    default: () => [],
  },
  planOptions: {
    type: Array,
    default: () => [],
  },
  sellerSelectOptions: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isSubmitting = ref(false)

const form = reactive({
  company_name: '',
  tenant_id: '',
  domain: '',
  vertical: 'pharmacy',
  plan: 'basic',
  billing_cycle: 'monthly',
  status: 'active',
  monthly_price: 30,
  billing_date: '',
  contact_name: '',
  contact_email: '',
  contact_phone: '',
  seller_id: null,
  notes: '',
})

const errors = reactive({
  company_name: '',
  tenant_id: '',
  domain: '',
  plan: '',
  monthly_price: '',
  starts_at: '',
  billing_date: '',
  seller_id: '',
})

watch(() => props.modelValue, (open) => {
  if (!open) return
  form.company_name = ''
  form.tenant_id = ''
  form.domain = ''
  form.vertical = 'pharmacy'
  form.plan = 'basic'
  form.billing_cycle = 'monthly'
  form.status = 'active'
  form.monthly_price = 30
  form.billing_date = new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10)
  form.contact_name = ''
  form.contact_email = ''
  form.contact_phone = ''
  form.seller_id = null
  form.notes = ''
  Object.keys(errors).forEach(k => { errors[k] = '' })
})

const onPlanChange = (planValue) => {
  const found = props.planOptions.find(p => p.value === planValue)
  if (found) {
    form.monthly_price = found.defaultPrice
  }
}

const close = () => {
  emit('update:modelValue', false)
}

const submit = async () => {
  isSubmitting.value = true
  Object.keys(errors).forEach(k => { errors[k] = '' })
  try {
    await axios.post('/central/tenants/external', form)
    toast.success('Licencia externa registrada correctamente')
    close()
    emit('saved')
  } catch (error) {
    if (error.response?.status === 422 && error.response?.data?.errors) {
      const errs = error.response.data.errors
      Object.keys(errs).forEach((k) => {
        if (k in errors) {
          errors[k] = Array.isArray(errs[k]) ? errs[k][0] : errs[k]
        }
      })
    }
    toast.error(error.response?.data?.message || 'Error al registrar licencia externa')
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="640"
    persistent
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-xl">
      <VCardTitle class="pa-5 d-flex align-center justify-space-between">
        <div class="d-flex align-center ga-2">
          <VIcon icon="tabler-world-plus" color="primary" />
          <span class="text-h6 font-weight-bold">Registrar Licencia Externa (Otro Servidor / Local)</span>
        </div>
        <VBtn icon="tabler-x" variant="text" size="small" @click="close" />
      </VCardTitle>
      <VDivider />
      <VCardText class="pa-5">
        <VRow>
          <VCol cols="12" sm="6">
            <VTextField
              v-model="form.company_name"
              label="Empresa / Razón Social *"
              variant="outlined"
              density="compact"
              :error-messages="errors.company_name"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VTextField
              v-model="form.tenant_id"
              label="Identificador (ID único) *"
              placeholder="ej. farmacia_norte"
              variant="outlined"
              density="compact"
              :error-messages="errors.tenant_id"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VTextField
              v-model="form.domain"
              label="Dominio o IP *"
              placeholder="ej. app.otra-farmacia.com"
              variant="outlined"
              density="compact"
              :error-messages="errors.domain"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VSelect
              v-model="form.vertical"
              :items="verticalOptions"
              item-title="title"
              item-value="value"
              label="Tipo de Negocio"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VSelect
              v-model="form.plan"
              :items="planOptions"
              item-title="title"
              item-value="value"
              label="Plan *"
              variant="outlined"
              density="compact"
              :error-messages="errors.plan"
              @update:model-value="onPlanChange"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="form.monthly_price"
              label="Tarifa Acordada (USD) *"
              type="number"
              min="0"
              step="0.01"
              prefix="$"
              variant="outlined"
              density="compact"
              :error-messages="errors.monthly_price"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model="form.billing_date"
              label="Fecha de Vencimiento *"
              type="date"
              variant="outlined"
              density="compact"
              :error-messages="errors.billing_date"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VTextField
              v-model="form.contact_name"
              label="Persona de Contacto"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VSelect
              v-model="form.seller_id"
              :items="sellerSelectOptions"
              label="Vendedor Asignado (opcional)"
              placeholder="Sin asignar"
              variant="outlined"
              density="compact"
              clearable
              :error-messages="errors.seller_id"
            />
          </VCol>
        </VRow>
      </VCardText>
      <VDivider />
      <VCardActions class="pa-4 justify-end ga-2">
        <VBtn variant="text" @click="close">Cancelar</VBtn>
        <VBtn
          color="primary"
          variant="flat"
          :loading="isSubmitting"
          :disabled="isSubmitting"
          @click="submit"
        >
          Guardar y Emitir Licencia
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
