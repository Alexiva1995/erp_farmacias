<script setup>
import { ref, computed } from 'vue'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'

const props = defineProps({
  payments: {
    type: Array,
    default: () => [],
  },
  isLoading: {
    type: Boolean,
    default: false,
  },
  sellerSelectOptions: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['filter-change', 'register-payment', 'edit-payment', 'updated'])

const paymentSearch = ref('')
const paymentStatusFilter = ref('')
const paymentSellerFilter = ref('')

const paymentHeaders = [
  { title: 'Recibo', key: 'receipt_number', sortable: true },
  { title: 'Empresa / Tenant', key: 'company_name', sortable: true },
  { title: 'Plan', key: 'plan_code', sortable: true },
  { title: 'Monto (USD)', key: 'amount_usd', sortable: true },
  { title: 'Método / Referencia', key: 'payment_method', sortable: false },
  { title: 'Periodo Cubierto', key: 'period', sortable: false },
  { title: 'Estado', key: 'status', sortable: true },
  { title: 'Acciones', key: 'actions', sortable: false, align: 'end' },
]

const sellerFilterItems = computed(() => [
  { title: 'Todos los Vendedores', value: '' },
  { title: 'Sin asignar', value: 'unassigned' },
  ...props.sellerSelectOptions,
])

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

const formatPaymentMethodLabel = (method) => {
  const map = {
    transfer: 'Transferencia Bancaria',
    bank_transfer: 'Transferencia Bancaria',
    pago_movil: 'Pago Móvil',
    zelle: 'Zelle (USD)',
    binance: 'Binance Pay (USDT)',
    cash_usd: 'Efectivo Divisas',
    cash: 'Efectivo',
  }
  const key = String(method || '').trim().toLowerCase()
  return map[key] || method || 'Transferencia'
}

const emitFilters = () => {
  emit('filter-change', {
    search: paymentSearch.value || undefined,
    status: paymentStatusFilter.value || undefined,
    seller_id: paymentSellerFilter.value || undefined,
  })
}

const handleApprovePayment = async (payment) => {
  try {
    const { data } = await axios.post(`/central/saas/payments/${payment.id}/approve`)
    toast.success(data?.message || 'Pago aprobado y licencia renovada')
    emit('updated')
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al aprobar el pago')
  }
}

const handleRejectPayment = async (payment) => {
  try {
    const { data } = await axios.post(`/central/saas/payments/${payment.id}/reject`)
    toast.success(data?.message || 'Pago rechazado')
    emit('updated')
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al rechazar el pago')
  }
}

const handleDeletePayment = async (payment) => {
  const raw = payment?.raw ?? payment
  const confirmed = await confirmDialog({
    title: `¿Eliminar pago "${raw.receipt_number}"?`,
    text: raw.status === 'approved' && raw.period_starts_at
      ? `Si corresponde al último pago aprobado, la fecha de vencimiento de "${raw.company_name || raw.tenant_id}" se revertirá a ${raw.period_starts_at}.`
      : 'Se eliminará este registro del historial de pagos.',
    icon: 'warning',
    confirmButtonText: 'Sí, eliminar pago',
    cancelButtonText: 'Cancelar',
  })
  if (!confirmed) return

  try {
    const { data } = await axios.delete(`/central/saas/payments/${raw.id}`)
    toast.success(data?.message || 'Pago eliminado exitosamente')
    emit('updated')
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al eliminar el pago')
  }
}
</script>

<template>
  <div>
    <VCardText class="pa-4">
      <VRow align="center">
        <VCol cols="12" sm="4">
          <VTextField
            v-model="paymentSearch"
            density="compact"
            placeholder="Buscar por recibo, referencia o empresa..."
            prepend-inner-icon="tabler-search"
            variant="outlined"
            hide-details
            clearable
            @keyup.enter="emitFilters"
          />
        </VCol>
        <VCol cols="12" sm="3">
          <VSelect
            v-model="paymentStatusFilter"
            :items="[
              { title: 'Todos los Pagos', value: '' },
              { title: 'Pendientes de Aprobación', value: 'pending' },
              { title: 'Aprobados', value: 'approved' },
              { title: 'Rechazados', value: 'rejected' },
            ]"
            density="compact"
            variant="outlined"
            hide-details
            @update:model-value="emitFilters"
          />
        </VCol>
        <VCol cols="12" sm="3">
          <VSelect
            v-model="paymentSellerFilter"
            :items="sellerFilterItems"
            item-title="title"
            item-value="value"
            density="compact"
            variant="outlined"
            hide-details
            @update:model-value="emitFilters"
          />
        </VCol>
        <VCol cols="12" sm="2" class="d-flex justify-end ga-2">
          <VBtn
            color="primary"
            prepend-icon="tabler-cash-banknote"
            @click="emit('register-payment')"
          >
            Registrar Pago
          </VBtn>
        </VCol>
      </VRow>
    </VCardText>

    <VDivider />

    <VDataTable
      :headers="paymentHeaders"
      :items="payments"
      :loading="isLoading"
      loading-text="Cargando historial de pagos y renovaciones..."
      no-data-text="No hay pagos de suscripciones registrados"
      class="elevation-0 text-no-wrap"
    >
      <template #item.receipt_number="{ item }">
        <span class="font-weight-bold text-primary">
          {{ item.receipt_number ?? item.raw?.receipt_number }}
        </span>
      </template>

      <template #item.company_name="{ item }">
        <div>
          <div class="font-weight-bold">
            {{ item.company_name ?? item.raw?.company_name ?? item.tenant_id }}
          </div>
          <div class="text-caption text-medium-emphasis">
            Reportado por: {{ item.reported_by ?? item.raw?.reported_by ?? 'Admin' }}
          </div>
        </div>
      </template>

      <template #item.plan_code="{ item }">
        <VChip
          size="x-small"
          :color="String(item.plan_code ?? item.raw?.plan_code ?? 'basic').toLowerCase() === 'pro' ? 'secondary' : 'primary'"
          variant="tonal"
          class="font-weight-bold"
        >
          {{ formatPlanLabel(item.plan_code ?? item.raw?.plan_code) }}
        </VChip>
      </template>

      <template #item.amount_usd="{ item }">
        <span class="font-weight-black text-success">
          ${{ Number(item.amount_usd ?? item.raw?.amount_usd ?? 0).toFixed(2) }} USD
        </span>
      </template>

      <template #item.payment_method="{ item }">
        <div>
          <div class="text-body-2 font-weight-medium">
            {{ formatPaymentMethodLabel(item.payment_method ?? item.raw?.payment_method) }}
          </div>
          <div class="text-caption text-medium-emphasis">
            Ref: {{ item.reference_number ?? item.raw?.reference_number ?? 'S/R' }}
          </div>
        </div>
      </template>

      <template #item.period="{ item }">
        <div>
          <div class="text-caption font-weight-medium">
            {{ item.period_starts_at ?? item.raw?.period_starts_at ?? '—' }} → {{ item.period_ends_at ?? item.raw?.period_ends_at ?? '—' }}
          </div>
          <div v-if="item.paid_at ?? item.raw?.paid_at" class="text-caption text-medium-emphasis">
            Pagado: {{ String(item.paid_at ?? item.raw?.paid_at).slice(0, 10) }}
          </div>
        </div>
      </template>

      <template #item.status="{ item }">
        <VChip
          size="small"
          :color="(item.status ?? item.raw?.status) === 'approved' ? 'success' : ((item.status ?? item.raw?.status) === 'rejected' ? 'error' : 'warning')"
          variant="tonal"
          class="font-weight-bold"
        >
          {{ (item.status ?? item.raw?.status) === 'approved' ? 'Aprobado' : ((item.status ?? item.raw?.status) === 'rejected' ? 'Rechazado' : 'Pendiente') }}
        </VChip>
      </template>

      <template #item.actions="{ item }">
        <div class="d-flex justify-end align-center ga-1">
          <template v-if="(item.status ?? item.raw?.status) === 'pending'">
            <VBtn
              size="small"
              color="success"
              variant="tonal"
              prepend-icon="tabler-check"
              @click="handleApprovePayment(item.raw ?? item)"
            >
              Aprobar
            </VBtn>
            <VBtn
              size="small"
              color="error"
              variant="text"
              icon="tabler-x"
              title="Rechazar pago"
              @click="handleRejectPayment(item.raw ?? item)"
            />
          </template>
          <VBtn
            size="small"
            color="primary"
            variant="text"
            icon="tabler-edit"
            title="Editar pago y fechas"
            @click="emit('edit-payment', item)"
          />
          <VBtn
            size="small"
            color="error"
            variant="text"
            icon="tabler-trash"
            title="Anular / Eliminar pago"
            @click="handleDeletePayment(item)"
          />
        </div>
      </template>

      <template #no-data>
        <div class="pa-8 text-center d-flex flex-column align-center">
          <VAvatar color="success" variant="tonal" size="48" class="mb-3">
            <VIcon icon="tabler-receipt-2" size="26" />
          </VAvatar>
          <div class="text-subtitle-2 font-weight-bold text-high-emphasis mb-1">
            Sin recibos de cobranza registrados
          </div>
          <p class="text-caption text-medium-emphasis mb-4">
            Registra un pago para renovar licencias y generar el recibo correspondiente.
          </p>
          <VBtn
            color="primary"
            variant="flat"
            size="small"
            prepend-icon="tabler-cash-banknote"
            @click="emit('register-payment')"
          >
            Registrar Pago
          </VBtn>
        </div>
      </template>
    </VDataTable>
  </div>
</template>
