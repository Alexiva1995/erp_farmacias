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
    max-width="580"
    persistent
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-xl overflow-hidden">
      <div class="pa-5 d-flex align-center justify-space-between bg-var-theme-background">
        <div class="d-flex align-center ga-3">
          <VAvatar size="44" rounded="lg" color="primary" variant="tonal">
            <VIcon icon="tabler-edit" size="24" />
          </VAvatar>
          <div>
            <h3 class="text-h6 font-weight-bold text-high-emphasis mb-0">
              Editar Pago {{ form.id ? `#${String(form.id).padStart(4, '0')}` : form.receipt_number }}
            </h3>
            <div class="text-caption text-medium-emphasis">
              {{ form.company_name || 'Registro de pago SaaS' }}
            </div>
          </div>
        </div>
        <VBtn
          icon="tabler-x"
          variant="tonal"
          color="secondary"
          size="small"
          rounded="lg"
          :disabled="isUpdating"
          @click="close"
        />
      </div>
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
      <VCardActions class="pa-4">
        <VRow dense class="w-100 ma-0">
          <VCol cols="12" sm="5">
            <VBtn
              block
              variant="outlined"
              color="secondary"
              :disabled="isUpdating"
              @click="close"
            >
              Cancelar
            </VBtn>
          </VCol>
          <VCol cols="12" sm="7">
            <VBtn
              block
              color="primary"
              variant="flat"
              :loading="isUpdating"
              :disabled="isUpdating"
              prepend-icon="tabler-check"
              @click="submit"
            >
              Guardar Cambios
            </VBtn>
          </VCol>
        </VRow>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
