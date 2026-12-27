<script setup>
import { ref, reactive, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  payment: {
    type: Object,
    default: null,
  },
  paymentMethodOptions: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isUpdating = ref(false)

const paymentStatusOptions = [
  { title: 'Aprobado', value: 'approved' },
  { title: 'Pendiente', value: 'pending' },
  { title: 'Rechazado', value: 'rejected' },
]

const form = reactive({
  id: null,
  receipt_number: '',
  company_name: '',
  plan_code: 'basic',
  amount_usd: 30,
  payment_method: 'transfer',
  reference_number: '',
  paid_at: '',
  period_starts_at: '',
  period_ends_at: '',
  status: 'approved',
  notes: '',
  sync_subscription: true,
})

watch(() => props.modelValue, (open) => {
  if (!open || !props.payment) return
  const raw = props.payment?.raw ?? props.payment
  form.id = raw.id
  form.receipt_number = raw.receipt_number || ''
  form.company_name = raw.company_name || raw.tenant_id || ''
  form.plan_code = raw.plan_code || 'basic'
  form.amount_usd = Number(raw.amount_usd ?? 0)
  form.payment_method = raw.payment_method || 'transfer'
  form.reference_number = raw.reference_number || ''
  form.paid_at = raw.paid_at ? String(raw.paid_at).slice(0, 10) : ''
  form.period_starts_at = raw.period_starts_at || ''
  form.period_ends_at = raw.period_ends_at || ''
  form.status = raw.status || 'approved'
  form.notes = raw.notes || ''
  form.sync_subscription = true
})

const close = () => {
  emit('update:modelValue', false)
}

const submit = async () => {
  if (!form.id) return
  isUpdating.value = true
  try {
    const { data } = await axios.put(`/central/saas/payments/${form.id}`, {
      plan_code: form.plan_code,
      amount_usd: form.amount_usd,
      payment_method: form.payment_method,
      reference_number: form.reference_number || null,
      paid_at: form.paid_at || null,
      period_starts_at: form.period_starts_at || null,
      period_ends_at: form.period_ends_at || null,
      status: form.status,
      notes: form.notes || null,
      sync_subscription: form.sync_subscription,
    })
    toast.success(data?.message || 'Pago actualizado exitosamente')
    close()
    emit('saved')
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al actualizar el pago')
  } finally {
    isUpdating.value = false
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="620px"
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
              icon="tabler-edit"
              :size="$vuetify.display.xs ? 20 : 24"
              class="modal-avatar-icon"
            />
          </VAvatar>
          <div class="d-flex flex-column leading-none">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
              Editar Pago {{ form.id ? `#${String(form.id).padStart(4, '0')}` : form.receipt_number }}
            </h2>
            <div class="d-flex align-center gap-2 mt-1">
              <span
                class="text-white opacity-75 uppercase font-weight-bold"
                style="font-size: 0.65rem; letter-spacing: 0.05em;"
              >
                {{ form.company_name || 'Registro de pago SaaS' }}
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
            :disabled="isUpdating"
            @click="close"
          />
        </div>
      </VCardTitle>
      <VDivider />
      <VCardText class="pa-5">
        <VRow>
          <VCol cols="12">
            <div class="text-body-2 font-weight-bold text-high-emphasis">
              Empresa: {{ form.company_name }}
            </div>
          </VCol>
          <VCol cols="12" sm="6">
            <VSelect
              v-model="form.status"
              :items="paymentStatusOptions"
              label="Estado del Pago"
              variant="outlined"
              density="comfortable"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VTextField
              v-model.number="form.amount_usd"
              type="number"
              step="0.01"
              min="0"
              prefix="$"
              label="Monto Cobrado (USD) *"
              variant="outlined"
              density="comfortable"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VSelect
              v-model="form.payment_method"
              :items="paymentMethodOptions"
              label="Método de Pago"
              variant="outlined"
              density="comfortable"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VTextField
              v-model="form.reference_number"
              label="Nro. Referencia"
              variant="outlined"
              density="comfortable"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model="form.paid_at"
              type="date"
              label="Fecha de Pago"
              variant="outlined"
              density="comfortable"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model="form.period_starts_at"
              type="date"
              label="Inicio Periodo"
              variant="outlined"
              density="comfortable"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model="form.period_ends_at"
              type="date"
              label="Vencimiento Cubierto"
              variant="outlined"
              density="comfortable"
            />
          </VCol>
          <VCol cols="12">
            <VSwitch
              v-model="form.sync_subscription"
              label="Sincronizar fecha de vencimiento y estado de la empresa al guardar"
              color="primary"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol cols="12">
            <VTextarea
              v-model="form.notes"
              rows="2"
              label="Notas"
              variant="outlined"
              density="comfortable"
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
              :disabled="isUpdating"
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
              :loading="isUpdating"
              :disabled="isUpdating"
              prepend-icon="tabler-check"
              @click="submit"
            >
              Guardar Cambios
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
