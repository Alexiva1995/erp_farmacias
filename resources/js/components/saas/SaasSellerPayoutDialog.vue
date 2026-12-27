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
    max-width="920px"
    persistent
    scrollable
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
              icon="tabler-cash-banknote"
              :size="$vuetify.display.xs ? 20 : 24"
              class="modal-avatar-icon"
            />
          </VAvatar>
          <div class="d-flex flex-column leading-none">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
              Liquidación de Comisiones
            </h2>
            <div class="d-flex align-center gap-2 mt-1">
              <span
                class="text-white opacity-75 uppercase font-weight-bold"
                style="font-size: 0.65rem; letter-spacing: 0.05em;"
              >
                {{ seller?.name }} · Selecciona las comisiones acumuladas a liquidar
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
              <VChip
                size="small"
                :color="item.concept_color || 'primary'"
                variant="tonal"
                class="font-weight-medium"
              >
                {{ item.concept_label }}
              </VChip>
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
              prepend-icon="tabler-cash-banknote"
              :loading="isSaving"
              :disabled="isSaving || isLoading || effectiveAmountToPay <= 0"
              @click="submitPayout"
            >
              Registrar Pago ({{ formatUsd(effectiveAmountToPay) }})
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

.payout-dialog-body {
  max-block-size: 72vh;
}
</style>
