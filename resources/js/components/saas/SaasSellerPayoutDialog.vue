<script setup>
import { ref, reactive, computed, watch } from 'vue'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  seller: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isLoading = ref(false)
const isSaving = ref(false)
const errors = ref({})
const payouts = ref([])
const paidTotalUsd = ref(0)
const summaryData = ref(null)

const paymentMethodOptions = [
  { title: 'Transferencia', value: 'transfer' },
  { title: 'Zelle', value: 'zelle' },
  { title: 'Binance / USDT', value: 'binance' },
  { title: 'Pago Móvil', value: 'pago_movil' },
  { title: 'Efectivo', value: 'cash' },
  { title: 'Otro', value: 'other' },
]

const today = new Date()
const firstOfMonth = new Date(today.getFullYear(), today.getMonth(), 1).toISOString().slice(0, 10)
const lastOfMonth = new Date(today.getFullYear(), today.getMonth() + 1, 0).toISOString().slice(0, 10)

const form = reactive({
  period_from: firstOfMonth,
  period_to: lastOfMonth,
  first_month_usd: 0,
  recurring_usd: 0,
  bonuses_usd: 0,
  total_usd: 0,
  payment_method: 'transfer',
  reference_number: '',
  paid_at: today.toISOString().slice(0, 10),
  notes: '',
})

const estimatedTotalUsd = computed(() =>
  Number(summaryData.value?.compensation?.estimated_total_usd ?? 0),
)

const pendingToPayUsd = computed(() =>
  Math.max(0, Number((estimatedTotalUsd.value - paidTotalUsd.value).toFixed(2))),
)

const formatUsd = (val) =>
  `$${Number(val || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`

const formatDateTime = (iso) => {
  if (!iso) return '—'
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  return date.toLocaleString('es-ES', { dateStyle: 'short', timeStyle: 'short' })
}

const loadData = async () => {
  if (!props.seller?.id) return
  isLoading.value = true
  try {
    const [compRes, payoutsRes] = await Promise.all([
      axios.get(`/central/saas/sellers/${props.seller.id}/compensation`, {
        params: { from: form.period_from, to: form.period_to },
      }),
      axios.get(`/central/saas/sellers/${props.seller.id}/payouts`, {
        params: { from: form.period_from, to: form.period_to, per_page: 25 },
      }),
    ])
    summaryData.value = compRes.data?.data || null
    payouts.value = payoutsRes.data?.data || []
    paidTotalUsd.value = Number(payoutsRes.data?.meta?.paid_total_usd ?? 0)

    const breakdown = summaryData.value?.compensation?.alliance_breakdown || {}
    form.first_month_usd = Number(breakdown.closing_commission_usd ?? 0)
    form.recurring_usd = Number(breakdown.recurring_commission_usd ?? 0)
    form.bonuses_usd = Number((Number(breakdown.milestone_bonus_usd ?? 0) + Number(breakdown.per_diem_usd ?? 0)).toFixed(2))
    form.total_usd = pendingToPayUsd.value
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar liquidaciones del vendedor.')
  } finally {
    isLoading.value = false
  }
}

watch(() => props.modelValue, (open) => {
  if (open && props.seller?.id) {
    errors.value = {}
    form.reference_number = ''
    form.notes = ''
    loadData()
  }
})

const submitPayout = async () => {
  if (!props.seller?.id) return
  if (Number(form.total_usd || 0) <= 0) {
    toast.error('El monto a pagar debe ser mayor a cero.')
    return
  }
  isSaving.value = true
  errors.value = {}
  try {
    const { data } = await axios.post(`/central/saas/sellers/${props.seller.id}/payouts`, {
      ...form,
      total_usd: Number(form.total_usd),
    })
    toast.success(data?.message || 'Pago registrado como gasto y egreso.')
    form.reference_number = ''
    form.notes = ''
    await loadData()
    emit('saved')
  } catch (error) {
    if (error?.response?.status === 422 && error?.response?.data?.errors) {
      errors.value = error.response.data.errors
    }
    toast.error(error?.response?.data?.message || 'No se pudo registrar el pago al vendedor.')
  } finally {
    isSaving.value = false
  }
}

const deletePayout = async (payout) => {
  const confirmed = await confirmDialog({
    title: 'Eliminar liquidación',
    text: `¿Eliminar el pago de ${formatUsd(payout.total_usd)} y revertir el gasto/egreso vinculado?`,
    icon: 'warning',
    confirmButtonText: 'Eliminar y revertir',
  })
  if (!confirmed) return
  try {
    const { data } = await axios.delete(`/central/saas/sellers/${props.seller.id}/payouts/${payout.id}`)
    toast.success(data?.message || 'Liquidación eliminada.')
    await loadData()
    emit('saved')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo eliminar la liquidación.')
  }
}

const close = () => {
  emit('update:modelValue', false)
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="760"
    persistent
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-lg">
      <VCardTitle class="pa-5 d-flex align-center justify-space-between">
        <div>
          <div class="text-h6 font-weight-bold">Liquidación de Comisiones</div>
          <div class="text-caption text-medium-emphasis">
            {{ seller?.name }} ({{ seller?.code }})
          </div>
        </div>
        <VBtn icon="tabler-x" variant="text" size="small" :disabled="isSaving" @click="close" />
      </VCardTitle>
      <VDivider />
      <VCardText class="pa-5">
        <div v-if="isLoading" class="py-8 text-center">
          <VProgressCircular indeterminate color="primary" size="36" />
        </div>
        <template v-else>
          <VRow dense class="mb-4">
            <VCol cols="12" sm="4">
              <VTextField
                v-model="form.period_from"
                label="Desde"
                type="date"
                variant="outlined"
                density="compact"
                hide-details
                @change="loadData"
              />
            </VCol>
            <VCol cols="12" sm="4">
              <VTextField
                v-model="form.period_to"
                label="Hasta"
                type="date"
                variant="outlined"
                density="compact"
                hide-details
                @change="loadData"
              />
            </VCol>
            <VCol cols="12" sm="4" class="d-flex align-center justify-end">
              <VBtn variant="tonal" color="primary" size="small" prepend-icon="tabler-refresh" @click="loadData">
                Recalcular
              </VBtn>
            </VCol>
          </VRow>

          <VRow dense class="mb-4">
            <VCol cols="4">
              <VCard variant="tonal" color="primary" class="pa-3 rounded-lg text-center">
                <div class="text-caption">Devengado</div>
                <div class="text-subtitle-1 font-weight-bold">{{ formatUsd(estimatedTotalUsd) }}</div>
              </VCard>
            </VCol>
            <VCol cols="4">
              <VCard variant="tonal" color="success" class="pa-3 rounded-lg text-center">
                <div class="text-caption">Ya Pagado</div>
                <div class="text-subtitle-1 font-weight-bold">{{ formatUsd(paidTotalUsd) }}</div>
              </VCard>
            </VCol>
            <VCol cols="4">
              <VCard variant="tonal" color="warning" class="pa-3 rounded-lg text-center">
                <div class="text-caption">Pendiente</div>
                <div class="text-subtitle-1 font-weight-bold">{{ formatUsd(pendingToPayUsd) }}</div>
              </VCard>
            </VCol>
          </VRow>

          <VAlert type="info" variant="tonal" density="compact" class="mb-4">
            Al registrar el pago se creará automáticamente un <strong>Gasto aprobado</strong> y un <strong>Egreso</strong> en la base central bajo la categoría <em>Comisiones Vendedores SaaS</em>.
          </VAlert>

          <VRow>
            <VCol cols="12" sm="4">
              <VTextField
                v-model.number="form.total_usd"
                label="Monto a pagar (USD) *"
                type="number"
                min="0.01"
                step="0.01"
                variant="outlined"
                density="comfortable"
                :error-messages="errors.total_usd"
              />
            </VCol>
            <VCol cols="12" sm="4">
              <VSelect
                v-model="form.payment_method"
                :items="paymentMethodOptions"
                label="Método de pago *"
                variant="outlined"
                density="comfortable"
                :error-messages="errors.payment_method"
              />
            </VCol>
            <VCol cols="12" sm="4">
              <VTextField
                v-model="form.paid_at"
                label="Fecha de pago"
                type="date"
                variant="outlined"
                density="comfortable"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model="form.reference_number"
                label="Nro. referencia"
                variant="outlined"
                density="comfortable"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model="form.notes"
                label="Notas"
                variant="outlined"
                density="comfortable"
              />
            </VCol>
          </VRow>

          <div class="d-flex justify-end mb-5">
            <VBtn
              color="primary"
              :loading="isSaving"
              :disabled="isSaving"
              prepend-icon="tabler-cash-banknote"
              @click="submitPayout"
            >
              Registrar Pago a Vendedor
            </VBtn>
          </div>

          <VDivider class="mb-3" />
          <div class="text-subtitle-2 font-weight-bold mb-2">Pagos registrados en el periodo</div>
          <VList v-if="payouts.length > 0" density="compact" class="border rounded">
            <VListItem
              v-for="p in payouts"
              :key="p.id"
              :title="`${formatUsd(p.total_usd)} · ${p.payment_method}${p.reference_number ? ` · Ref: ${p.reference_number}` : ''}`"
              :subtitle="`${formatDateTime(p.paid_at)}${p.expense_id ? ` · Gasto #${p.expense_id}` : ''}${p.transaction_id ? ` · Egreso #${p.transaction_id}` : ''}`"
            >
              <template #append>
                <VBtn
                  icon="tabler-trash"
                  variant="text"
                  size="small"
                  color="error"
                  title="Eliminar y revertir gasto"
                  @click="deletePayout(p)"
                />
              </template>
            </VListItem>
          </VList>
          <div v-else class="text-caption text-medium-emphasis">
            No hay pagos registrados para este vendedor en el periodo seleccionado.
          </div>
        </template>
      </VCardText>
      <VDivider />
      <VCardActions class="pa-4 justify-end">
        <VBtn variant="outlined" @click="close">Cerrar</VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
