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

const errors = reactive({
  code: '',
  name: '',
  description: '',
  billing_cycle: '',
  price_usd: '',
  setup_fee_usd: '',
  trial_days: '',
  grace_days: '',
  max_branches: '',
})

const clearErrors = () => {
  Object.keys(errors).forEach((key) => {
    errors[key] = ''
  })
}

watch(() => props.modelValue, (open) => {
  if (!open) return
  clearErrors()
  if (props.plan?.id) {
    form.code = props.plan.code
    form.name = props.plan.commercial_name || props.plan.name || ''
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
    form.features_text = '1 Sede activa\nSoporte técnico incluido'
    form.is_active = true
  }
})

const close = () => {
  emit('update:modelValue', false)
}

const submit = async () => {
  isSaving.value = true
  clearErrors()
  try {
    const payload = {
      code: String(form.code || '').trim().toLowerCase(),
      name: String(form.name || '').trim(),
      description: form.description,
      billing_cycle: form.billing_cycle,
      price_usd: Number(form.price_usd),
      setup_fee_usd: Number(form.setup_fee_usd || 0),
      trial_days: Number(form.trial_days ?? 0),
      grace_days: Number(form.grace_days ?? 0),
      max_users: Number(form.max_users || 5),
      max_branches: Math.max(1, Number(form.max_branches || 1)),
      features: form.features_text
        .split('\n')
        .map(s => s.trim())
        .filter(Boolean),
      is_active: Boolean(form.is_active),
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
    if (error.response?.status === 422 && error.response?.data?.errors) {
      const serverErrors = error.response.data.errors
      Object.keys(serverErrors).forEach((key) => {
        if (key in errors) {
          errors[key] = Array.isArray(serverErrors[key]) ? serverErrors[key][0] : String(serverErrors[key])
        }
      })
    }
    toast.error(error.response?.data?.message || 'Error al guardar el plan')
  } finally {
    isSaving.value = false
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="680px"
    persistent
    content-class="d-flex"
    :fullscreen="$vuetify.display.xs"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard
      :class="[$vuetify.display.xs ? 'rounded-0 d-flex flex-column h-100' : 'detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column']"
      :style="$vuetify.display.xs ? undefined : 'max-block-size: 92vh;'"
    >
      <VCardTitle class="pa-0 flex-shrink-0">
        <div :class="[$vuetify.display.xs ? 'pa-2' : 'py-3 px-5', 'header-gradient d-flex align-center shadow-sm']">
          <VAvatar
            color="white"
            variant="flat"
            :size="$vuetify.display.xs ? 34 : 40"
            class="me-3 elevation-1 rounded-lg"
          >
            <VIcon
              icon="tabler-tags"
              :size="$vuetify.display.xs ? 20 : 24"
              class="modal-avatar-icon"
            />
          </VAvatar>
          <div class="d-flex flex-column leading-none">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
              {{ plan?.id ? 'Editar Plan SaaS' : 'Crear Nuevo Plan SaaS' }}
            </h2>
            <div class="d-flex align-center gap-2 mt-1">
              <span
                class="text-white opacity-75 uppercase font-weight-bold"
                style="font-size: 0.65rem; letter-spacing: 0.05em;"
              >
                Configuración comercial, precios y beneficios del plan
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
            :disabled="isSaving"
            @click="close"
          />
        </div>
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
              :error-messages="errors.code"
              hint="Solo minúsculas, números, - o _"
            />
          </VCol>
          <VCol cols="12" sm="8">
            <VTextField
              v-model="form.name"
              label="Nombre Comercial del Plan *"
              variant="outlined"
              density="compact"
              :error-messages="errors.name"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VSelect
              v-model="form.billing_cycle"
              :items="billingCycleOptions"
              label="Ciclo de Cobro"
              variant="outlined"
              density="compact"
              :error-messages="errors.billing_cycle"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="form.price_usd"
              type="number"
              step="0.01"
              min="0"
              prefix="$"
              label="Precio (USD) *"
              variant="outlined"
              density="compact"
              :error-messages="errors.price_usd"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="form.setup_fee_usd"
              type="number"
              step="0.01"
              min="0"
              prefix="$"
              label="Costo Instalación"
              variant="outlined"
              density="compact"
              :error-messages="errors.setup_fee_usd"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="form.trial_days"
              type="number"
              min="0"
              max="365"
              label="Días Prueba"
              variant="outlined"
              density="compact"
              :error-messages="errors.trial_days"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="form.grace_days"
              type="number"
              min="0"
              max="90"
              label="Días Gracia"
              variant="outlined"
              density="compact"
              :error-messages="errors.grace_days"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="form.max_branches"
              type="number"
              min="1"
              max="500"
              label="Máx. Sedes"
              variant="outlined"
              density="compact"
              :error-messages="errors.max_branches"
            />
          </VCol>
          <VCol cols="12">
            <VTextarea
              v-model="form.description"
              rows="2"
              label="Descripción del Plan"
              variant="outlined"
              density="compact"
              :error-messages="errors.description"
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
          <VCol cols="12">
            <VSwitch
              v-model="form.is_active"
              color="primary"
              inset
              hide-details
              label="Plan activo (disponible en selectores al crear o editar clientes)"
            />
          </VCol>
        </VRow>
      </VCardText>
      <VDivider />
      <VCardActions :class="[$vuetify.display.xs ? 'pa-2' : 'py-3 px-5', 'bg-surface border-t flex-shrink-0']">
        <div class="d-flex w-100 gap-3 flex-row">
          <div style="flex: 1 1 0;">
            <VBtn
              color="secondary"
              variant="outlined"
              :height="44"
              block
              class="font-weight-black rounded-lg text-button uppercase"
              :disabled="isSaving"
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
              prepend-icon="tabler-device-floppy"
              :loading="isSaving"
              :disabled="isSaving"
              @click="submit"
            >
              Guardar Plan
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
