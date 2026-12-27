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
const isGenerating = ref(false)
const isSaving = ref(false)
const errors = ref({})

const pendingCommissions = ref([])
const selectedCommissionIds = ref([])
const payouts = ref([])

const summary = ref({
  total_pending_usd: 0,
  ready_for_payout_usd: 0,
  in_progress_usd: 0,
  paid_total_usd: 0,
  next_cutoff_date: null,
})

const paymentMethodOptions = [
  { title: 'Transferencia', value: 'transfer' },
  { title: 'Zelle', value: 'zelle' },
  { title: 'Binance / USDT', value: 'binance' },
  { title: 'Pago Móvil', value: 'pago_movil' },
  { title: 'Efectivo', value: 'cash' },
  { title: 'Otro', value: 'other' },
]

const pendingHeaders = [
  { title: 'Cliente', key: 'client_name', sortable: false },
  { title: 'Concepto', key: 'concept_label', sortable: false },
  { title: 'Fecha', key: 'earned_at', sortable: false },
  { title: 'Monto', key: 'commission_usd', align: 'end', sortable: false },
  { title: 'Estado', key: 'status', align: 'center', sortable: false },
]

const todayIso = () => new Date().toISOString().slice(0, 10)

const form = reactive({
  total_usd: 0,
  payment_method: 'transfer',
  reference_number: '',
  paid_at: todayIso(),
  notes: '',
})

const hasSelectedCommissions = computed(() => selectedCommissionIds.value.length > 0)

const selectedTotalUsd = computed(() => {
  if (!selectedCommissionIds.value.length) return 0
  const selectedSet = new Set(selectedCommissionIds.value)
  const total = pendingCommissions.value
    .filter(item => selectedSet.has(item.id))
    .reduce((acc, item) => acc + Number(item.commission_usd || 0), 0)
  return Number(total.toFixed(2))
})

const effectiveAmountToPay = computed(() =>
  hasSelectedCommissions.value ? selectedTotalUsd.value : Number(form.total_usd || 0),
)

const formatUsd = (val) =>
  `$${Number(val || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`

const formatDate = (iso) => {
  if (!iso) return '—'
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return String(iso).slice(0, 10)
  return date.toLocaleDateString('es-ES', { dateStyle: 'short' })
}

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
    const [pendingRes, payoutsRes] = await Promise.all([
      axios.get(`/central/saas/sellers/${props.seller.id}/pending-commissions`, {
        params: { per_page: 100 },
      }),
      axios.get(`/central/saas/sellers/${props.seller.id}/payouts`, {
        params: { per_page: 10 },
      }),
    ])

    pendingCommissions.value = Array.isArray(pendingRes.data?.data) ? pendingRes.data.data : []
    selectedCommissionIds.value = pendingCommissions.value.map(item => item.id)

    if (pendingRes.data?.summary) {
      summary.value = {
        total_pending_usd: Number(pendingRes.data.summary.total_pending_usd ?? 0),
        ready_for_payout_usd: Number(pendingRes.data.summary.ready_for_payout_usd ?? 0),
        in_progress_usd: Number(pendingRes.data.summary.in_progress_usd ?? 0),
        paid_total_usd: Number(pendingRes.data.summary.paid_total_usd ?? 0),
        next_cutoff_date: pendingRes.data.summary.next_cutoff_date ?? null,
      }
    }

    payouts.value = Array.isArray(payoutsRes.data?.data) ? payoutsRes.data.data : []
    form.total_usd = selectedTotalUsd.value
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar liquidaciones del vendedor.')
  } finally {
    isLoading.value = false
  }
}

const generatePendingForSeller = async () => {
  if (!props.seller?.id) return
  isGenerating.value = true
  try {
    const { data } = await axios.post('/central/saas/sellers/commissions/generate-pending', {
      seller_id: props.seller.id,
    })
    const created = Number(data?.data?.commissions_created ?? 0)
    const amount = Number(data?.data?.total_generated_usd ?? 0)
    if (created > 0) {
      toast.success(`Se generaron ${created} comisiones pendientes (${formatUsd(amount)}).`)
    } else {
      toast.info('No había comisiones nuevas por generar para este vendedor.')
    }
    await loadData()
    emit('saved')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudieron generar las comisiones pendientes.')
  } finally {
    isGenerating.value = false
  }
}

const submitPayout = async () => {
  if (!props.seller?.id) return
  if (effectiveAmountToPay.value <= 0) {
    toast.error('Selecciona al menos una comisión o indica un monto mayor a cero.')
    return
  }

  isSaving.value = true
  errors.value = {}
  try {
    const payload = {
      payment_method: form.payment_method,
      reference_number: form.reference_number || null,
      paid_at: form.paid_at || todayIso(),
      notes: form.notes || null,
    }

    if (hasSelectedCommissions.value) {
      payload.commission_ids = selectedCommissionIds.value
    } else {
      payload.total_usd = Number(form.total_usd)
    }

    const { data } = await axios.post(`/central/saas/sellers/${props.seller.id}/payouts`, payload)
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
    text: `¿Eliminar el pago de ${formatUsd(payout.total_usd)}, revertir el gasto/egreso y reabrir las comisiones vinculadas?`,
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

watch(
  () => props.modelValue,
  (open) => {
    if (open && props.seller?.id) {
      errors.value = {}
      form.reference_number = ''
      form.notes = ''
      form.paid_at = todayIso()
      loadData()
    }
  },
)
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="860"
    persistent
    scrollable
    :fullscreen="$vuetify.display.xs"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-lg">
      <VCardTitle class="pa-4 d-flex align-center justify-space-between">
        <div>
          <div class="d-flex align-center ga-2">
            <VIcon icon="tabler-cash-banknote" color="primary" />
            <span class="text-h6 font-weight-bold">Liquidación de Comisiones</span>
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ seller?.name }} · Selecciona las comisiones acumuladas a liquidar
          </div>
        </div>
        <VBtn icon="tabler-x" variant="text" size="small" :disabled="isSaving" @click="close" />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-5 payout-dialog-body">
        <div v-if="isLoading" class="py-8 text-center">
          <VProgressCircular indeterminate color="primary" size="36" />
        </div>

        <template v-else>
          <VRow dense class="mb-4">
            <VCol cols="12" sm="4">
              <VCard variant="tonal" color="warning" class="pa-3 rounded-lg text-center">
                <div class="text-caption">Pendiente Acumulado</div>
                <div class="text-h6 font-weight-bold">{{ formatUsd(summary.total_pending_usd) }}</div>
              </VCard>
            </VCol>
            <VCol cols="12" sm="4">
              <VCard variant="tonal" color="info" class="pa-3 rounded-lg text-center">
                <div class="text-caption">Listo Corte Día 5</div>
                <div class="text-h6 font-weight-bold">{{ formatUsd(summary.ready_for_payout_usd) }}</div>
              </VCard>
            </VCol>
            <VCol cols="12" sm="4">
              <VCard variant="tonal" color="primary" class="pa-3 rounded-lg text-center">
                <div class="text-caption">A Liquidar Ahora</div>
                <div class="text-h6 font-weight-bold">{{ formatUsd(effectiveAmountToPay) }}</div>
              </VCard>
            </VCol>
          </VRow>

          <div class="d-flex flex-wrap align-center justify-space-between ga-2 mb-2">
            <div class="text-subtitle-2 font-weight-bold">
              Comisiones pendientes ({{ pendingCommissions.length }})
            </div>
            <VBtn
              size="small"
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-sparkles"
              :loading="isGenerating"
              :disabled="isSaving || isGenerating"
              @click="generatePendingForSeller"
            >
              Generar Pendientes
            </VBtn>
          </div>

          <VDataTable
            v-model="selectedCommissionIds"
            :headers="pendingHeaders"
            :items="pendingCommissions"
            item-value="id"
            show-select
            density="compact"
            items-per-page="10"
            class="border rounded-lg mb-4"
            no-data-text="Sin comisiones pendientes en el ledger. Pulsa 'Generar Pendientes' o registra un monto manual."
          >
            <template #item.concept_label="{ item }">
              <div class="d-flex flex-column align-start py-1 ga-1">
                <VChip
                  size="small"
                  :color="item.concept_color || 'primary'"
                  variant="tonal"
                  class="font-weight-medium"
                >
                  {{ item.concept_label }}
                </VChip>
                <span v-if="item.base_amount_usd > 0" class="text-caption text-medium-emphasis">
                  Base: {{ formatUsd(item.base_amount_usd) }}{{ item.rate_percent !== null && item.rate_percent !== undefined ? ` · ${item.rate_percent}%` : '' }}
                </span>
              </div>
            </template>

            <template #item.earned_at="{ item }">
              <span class="text-caption">{{ formatDate(item.earned_at) }}</span>
            </template>

            <template #item.commission_usd="{ item }">
              <span class="font-weight-bold">{{ formatUsd(item.commission_usd) }}</span>
            </template>

            <template #item.status="{ item }">
              <VChip size="x-small" :color="item.status_color || 'warning'" variant="tonal">
                {{ item.status_label }}
              </VChip>
            </template>
          </VDataTable>

          <VAlert type="info" variant="tonal" density="compact" class="mb-4">
            Al confirmar se generará automáticamente un <strong>Gasto aprobado</strong> y un <strong>Egreso</strong> bajo <em>Comisiones Vendedores SaaS</em>, y las comisiones seleccionadas pasarán a estado <strong>Pagada</strong>.
          </VAlert>

          <VRow>
            <VCol cols="12" sm="4">
              <VTextField
                v-if="hasSelectedCommissions"
                :model-value="selectedTotalUsd.toFixed(2)"
                label="Monto a pagar (USD)"
                prefix="$"
                variant="outlined"
                density="comfortable"
                readonly
                hide-details="auto"
              />
              <VTextField
                v-else
                v-model.number="form.total_usd"
                label="Monto manual a pagar (USD) *"
                type="number"
                min="0.01"
                step="0.01"
                prefix="$"
                variant="outlined"
                density="comfortable"
                :disabled="isSaving"
                :error-messages="errors.total_usd"
                hide-details="auto"
              />
            </VCol>
            <VCol cols="12" sm="4">
              <VSelect
                v-model="form.payment_method"
                :items="paymentMethodOptions"
                label="Método de pago *"
                variant="outlined"
                density="comfortable"
                :disabled="isSaving"
                :error-messages="errors.payment_method"
                hide-details="auto"
              />
            </VCol>
            <VCol cols="12" sm="4">
              <VTextField
                v-model="form.paid_at"
                label="Fecha de pago"
                type="date"
                variant="outlined"
                density="comfortable"
                :disabled="isSaving"
                hide-details="auto"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model="form.reference_number"
                label="Nro. referencia"
                variant="outlined"
                density="comfortable"
                :disabled="isSaving"
                hide-details="auto"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model="form.notes"
                label="Notas"
                variant="outlined"
                density="comfortable"
                :disabled="isSaving"
                hide-details="auto"
              />
            </VCol>
          </VRow>

          <template v-if="payouts.length > 0">
            <VDivider class="my-4" />
            <div class="text-subtitle-2 font-weight-bold mb-2">Últimas liquidaciones del vendedor</div>
            <VList density="compact" class="border rounded-lg">
              <VListItem
                v-for="p in payouts"
                :key="p.id"
                :title="`${formatUsd(p.total_usd)} · ${p.payment_method}${p.reference_number ? ` · Ref: ${p.reference_number}` : ''}`"
                :subtitle="`${formatDateTime(p.paid_at)}${p.commissions_count ? ` · ${p.commissions_count} comisiones` : ''}${p.expense_id ? ` · Gasto #${p.expense_id}` : ''}`"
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
          </template>
        </template>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 justify-end ga-2">
        <VBtn variant="outlined" :disabled="isSaving" @click="close">
          Cancelar
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          prepend-icon="tabler-cash-banknote"
          :loading="isSaving"
          :disabled="isSaving || isLoading || effectiveAmountToPay <= 0"
          @click="submitPayout"
        >
          Registrar Pago ({{ formatUsd(effectiveAmountToPay) }})
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.payout-dialog-body {
  max-block-size: 72vh;
}
</style>
