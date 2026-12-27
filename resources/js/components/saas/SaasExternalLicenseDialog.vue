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
              icon="tabler-world-plus"
              :size="$vuetify.display.xs ? 20 : 24"
              class="modal-avatar-icon"
            />
          </VAvatar>
          <div class="d-flex flex-column leading-none">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
              Registrar Licencia Externa
            </h2>
            <div class="d-flex align-center gap-2 mt-1">
              <span
                class="text-white opacity-75 uppercase font-weight-bold"
                style="font-size: 0.65rem; letter-spacing: 0.05em;"
              >
                Instalación en otro servidor o entorno local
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
            :disabled="isSubmitting"
            @click="close"
          />
        </div>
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
      <VCardActions :class="[$vuetify.display.xs ? 'pa-2' : 'py-3 px-5', 'bg-surface border-t flex-shrink-0']">
        <div class="d-flex w-100 gap-3 flex-row">
          <div style="flex: 1 1 0;">
            <VBtn
              color="secondary"
              variant="outlined"
              :height="44"
              block
              class="font-weight-black rounded-lg text-button uppercase"
              :disabled="isSubmitting"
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
              :loading="isSubmitting"
              :disabled="isSubmitting"
              @click="submit"
            >
              Guardar Licencia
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
