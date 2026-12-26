<script setup>
import { ref, reactive, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  plan: {
    type: Object,
    default: null,
  },
  billingCycleOptions: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isSaving = ref(false)

const form = reactive({
  code: '',
  name: '',
  description: '',
  billing_cycle: 'monthly',
  price_usd: 30,
  setup_fee_usd: 0,
  trial_days: 14,
  grace_days: 5,
  max_users: 5,
  max_branches: 1,
  features_text: '',
  is_active: true,
})

watch(() => props.modelValue, (open) => {
  if (!open) return
  if (props.plan?.id) {
    form.code = props.plan.code
    form.name = props.plan.name
    form.description = props.plan.description || ''
    form.billing_cycle = props.plan.billing_cycle || 'monthly'
    form.price_usd = Number(props.plan.price_usd || 0)
    form.setup_fee_usd = Number(props.plan.setup_fee_usd || 0)
    form.trial_days = Number(props.plan.trial_days ?? 14)
    form.grace_days = Number(props.plan.grace_days ?? 5)
    form.max_users = Number(props.plan.max_users ?? 5)
    form.max_branches = Number(props.plan.max_branches ?? 1)
    form.features_text = Array.isArray(props.plan.features) ? props.plan.features.join('\n') : ''
    form.is_active = Boolean(props.plan.is_active)
  } else {
    form.code = ''
    form.name = ''
    form.description = ''
    form.billing_cycle = 'monthly'
    form.price_usd = 30
    form.setup_fee_usd = 0
    form.trial_days = 14
    form.grace_days = 5
    form.max_users = 5
    form.max_branches = 1
    form.features_text = '1 Sede activa\nHasta 5 usuarios\nSoporte técnico incluido'
    form.is_active = true
  }
})

const close = () => {
  emit('update:modelValue', false)
}

const submit = async () => {
  isSaving.value = true
  try {
    const payload = {
      code: form.code,
      name: form.name,
      description: form.description,
      billing_cycle: form.billing_cycle,
      price_usd: form.price_usd,
      setup_fee_usd: form.setup_fee_usd,
      trial_days: form.trial_days,
      grace_days: form.grace_days,
      max_users: form.max_users,
      max_branches: form.max_branches,
      features: form.features_text
        .split('\n')
        .map(s => s.trim())
        .filter(Boolean),
      is_active: form.is_active,
    }

    if (props.plan?.id) {
      await axios.put(`/central/saas/plans/${props.plan.id}`, payload)
      toast.success('Plan actualizado exitosamente')
    } else {
      await axios.post('/central/saas/plans', payload)
      toast.success('Plan creado exitosamente')
    }
    close()
    emit('saved')
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al guardar el plan')
  } finally {
    isSaving.value = false
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="600"
    persistent
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-xl">
      <VCardTitle class="pa-5 d-flex align-center justify-space-between">
        <div class="d-flex align-center ga-2">
          <VIcon icon="tabler-tags" color="primary" />
          <span class="text-h6 font-weight-bold">
            {{ plan?.id ? 'Editar Plan SaaS' : 'Crear Nuevo Plan SaaS' }}
          </span>
        </div>
        <VBtn icon="tabler-x" variant="text" size="small" @click="close" />
      </VCardTitle>
      <VDivider />
      <VCardText class="pa-5">
        <VRow>
          <VCol cols="12" sm="4">
            <VTextField
              v-model="form.code"
              label="Código (ej. pro) *"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="8">
            <VTextField
              v-model="form.name"
              label="Nombre Comercial del Plan *"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VSelect
              v-model="form.billing_cycle"
              :items="billingCycleOptions"
              label="Ciclo de Cobro"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="form.price_usd"
              type="number"
              step="0.01"
              prefix="$"
              label="Precio (USD) *"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="form.setup_fee_usd"
              type="number"
              step="0.01"
              prefix="$"
              label="Costo Instalación"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VTextField
              v-model.number="form.trial_days"
              type="number"
              min="0"
              label="Días Prueba"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VTextField
              v-model.number="form.grace_days"
              type="number"
              min="0"
              label="Días Gracia"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12">
            <VTextarea
              v-model="form.description"
              rows="2"
              label="Descripción del Plan"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12">
            <VTextarea
              v-model="form.features_text"
              rows="3"
              label="Beneficios incluidos (uno por línea)"
              variant="outlined"
              density="compact"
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
          :loading="isSaving"
          :disabled="isSaving"
          @click="submit"
        >
          Guardar Plan
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
