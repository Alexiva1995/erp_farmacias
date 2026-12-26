<script setup>
import { ref, reactive, computed, watch, onUnmounted } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  tenants: {
    type: Array,
    default: () => [],
  },
  planOptions: {
    type: Array,
    default: () => [],
  },
  paymentMethodOptions: {
    type: Array,
    default: () => [],
  },
  initialTenant: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isSaving = ref(false)
const isLoadingTenants = ref(false)
const remoteTenants = ref([])
const tenantSearch = ref('')
let searchTimer = null

const form = reactive({
  tenant_id: '',
  company_name: '',
  plan_code: 'basic',
  months_to_add: 1,
  amount_usd: 30,
  currency: 'USD',
  exchange_rate: 1,
  payment_method: 'transfer',
  reference_number: '',
  paid_at: new Date().toISOString().slice(0, 10),
  current_billing_date: '',
  period_ends_at: '',
  notes: '',
})

// Combina resultados remotos con initialTenant y props.tenants como respaldo sin duplicar IDs
const selectableTenants = computed(() => {
  const byId = new Map()
  const addItem = (item) => {
    const raw = item?.raw ?? item
    if (!raw?.id || raw.is_orphan || raw.is_master) return
    if (!byId.has(raw.id)) {
      byId.set(raw.id, raw)
    }
  }

  addItem(props.initialTenant)
  remoteTenants.value.forEach(addItem)
  if (remoteTenants.value.length === 0) {
    props.tenants.forEach(addItem)
  }

  return Array.from(byId.values())
})

const fetchRemoteTenants = async (search = '') => {
  isLoadingTenants.value = true
  try {
    const params = { per_page: 100 }
    const trimmed = String(search || '').trim()
    if (trimmed) params.search = trimmed
    const { data } = await axios.get('/central/tenants', { params })
    const rows = data?.data ?? data
    remoteTenants.value = Array.isArray(rows) ? rows : []
  } catch {
    remoteTenants.value = []
  } finally {
    isLoadingTenants.value = false
  }
}

const addMonthsNoOverflow = (dateStr, months) => {
  if (!dateStr) return ''
  const parts = String(dateStr).slice(0, 10).split('-').map(Number)
  if (parts.length !== 3 || parts.some(Number.isNaN)) return ''
  const [year, month, day] = parts
  const targetMonthIndex = (month - 1) + Number(months || 1)
  const targetYear = year + Math.floor(targetMonthIndex / 12)
  const normalizedMonth = ((targetMonthIndex % 12) + 12) % 12
  const lastDayOfTargetMonth = new Date(targetYear, normalizedMonth + 1, 0).getDate()
  const clampedDay = Math.min(day, lastDayOfTargetMonth)
  const mm = String(normalizedMonth + 1).padStart(2, '0')
  const dd = String(clampedDay).padStart(2, '0')
  return `${targetYear}-${mm}-${dd}`
}

const recalculateRenewal = () => {
  const baseDate = form.current_billing_date || form.paid_at
  form.period_ends_at = addMonthsNoOverflow(baseDate, form.months_to_add || 1)
  const foundTenant = selectableTenants.value.find(t => (t.id ?? t.raw?.id) === form.tenant_id)
  const selectedPlan = props.planOptions.find(p => p.value === form.plan_code)
  const unitPrice = Number(foundTenant?.monthly_price ?? foundTenant?.raw?.monthly_price ?? selectedPlan?.defaultPrice ?? 30)
  form.amount_usd = Number((unitPrice * Number(form.months_to_add || 1)).toFixed(2))
}

const initForm = () => {
  const raw = props.initialTenant?.raw ?? props.initialTenant
  const fallbackTenant = raw?.id ? raw : (selectableTenants.value[0] ?? null)
  const fallbackRaw = fallbackTenant?.raw ?? fallbackTenant
  form.tenant_id = fallbackRaw?.id || ''
  form.company_name = fallbackRaw?.company_name || ''
  form.plan_code = fallbackRaw?.plan || 'basic'
  form.months_to_add = 1
  form.amount_usd = Number(fallbackRaw?.monthly_price ?? 30)
  form.currency = 'USD'
  form.exchange_rate = 1
  form.payment_method = 'transfer'
  form.reference_number = ''
  form.paid_at = new Date().toISOString().slice(0, 10)
  form.current_billing_date = fallbackRaw?.billing_date || ''
  form.period_ends_at = addMonthsNoOverflow(
    form.current_billing_date || form.paid_at,
    form.months_to_add,
  )
  form.notes = ''
}

watch(() => props.modelValue, async (open) => {
  if (open) {
    tenantSearch.value = ''
    initForm()
    await fetchRemoteTenants()
    if (!form.tenant_id && selectableTenants.value.length > 0) {
      onTenantChange(selectableTenants.value[0].id)
    }
  }
})

watch(tenantSearch, (val) => {
  if (!props.modelValue) return
  if (searchTimer) clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    const selectedLabel = selectableTenants.value.find(t => t.id === form.tenant_id)?.company_name || ''
    if (val === selectedLabel) return
    fetchRemoteTenants(val)
  }, 300)
})

onUnmounted(() => {
  if (searchTimer) {
    clearTimeout(searchTimer)
    searchTimer = null
  }
})

const onTenantChange = (tenantId) => {
  const found = selectableTenants.value.find(t => (t.id ?? t.raw?.id) === tenantId)
  if (found) {
    const raw = found.raw ?? found
    form.company_name = raw.company_name
    form.plan_code = raw.plan || 'basic'
    form.current_billing_date = raw.billing_date || ''
    recalculateRenewal()
  }
}

const onPaidAtChange = () => {
  if (!form.current_billing_date) recalculateRenewal()
}

const close = () => {
  emit('update:modelValue', false)
}

const submit = async () => {
  if (!form.tenant_id) {
    toast.error('Selecciona la empresa a renovar')
    return
  }
  isSaving.value = true
  try {
    const { data } = await axios.post('/central/saas/payments', {
      ...form,
      period_ends_at: form.period_ends_at || null,
      auto_approve: true,
    })
    toast.success(data?.message || 'Pago registrado y licencia renovada')
    close()
    emit('saved')
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al registrar el pago')
  } finally {
    isSaving.value = false
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="560"
    persistent
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-xl">
      <VCardTitle class="pa-5 d-flex align-center justify-space-between">
        <div class="d-flex align-center ga-2">
          <VIcon icon="tabler-cash-banknote" color="success" />
          <span class="text-h6 font-weight-bold">Registrar Pago y Renovar Licencia</span>
        </div>
        <VBtn icon="tabler-x" variant="text" size="small" @click="close" />
      </VCardTitle>
      <VDivider />
      <VCardText class="pa-5">
        <VRow>
          <VCol cols="12">
            <VAutocomplete
              v-model="form.tenant_id"
              v-model:search="tenantSearch"
              :items="selectableTenants"
              :loading="isLoadingTenants"
              no-filter
              item-title="company_name"
              item-value="id"
              label="Empresa / Cliente *"
              placeholder="Buscar empresa o dominio..."
              variant="outlined"
              density="comfortable"
              no-data-text="No se encontraron empresas"
              @update:model-value="onTenantChange"
            />
          </VCol>
          <VCol cols="12">
            <VAlert
              type="info"
              variant="tonal"
              density="compact"
              class="mb-1"
            >
              <div class="d-flex flex-wrap justify-space-between ga-2 text-body-2">
                <span>
                  Vencimiento acordado actual:
                  <strong>{{ form.current_billing_date || 'Sin definir (se usará fecha de pago)' }}</strong>
                </span>
                <span>
                  Nuevo vencimiento:
                  <strong>{{ form.period_ends_at || 'Automático' }}</strong>
                </span>
              </div>
            </VAlert>
          </VCol>
          <VCol cols="12" sm="6">
            <VSelect
              v-model="form.plan_code"
              :items="planOptions"
              item-title="title"
              item-value="value"
              label="Plan a Renovar"
              variant="outlined"
              density="comfortable"
              @update:model-value="recalculateRenewal"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VTextField
              v-model.number="form.months_to_add"
              type="number"
              min="1"
              max="60"
              label="Meses / Periodos a Extender"
              variant="outlined"
              density="comfortable"
              @update:model-value="recalculateRenewal"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VTextField
              v-model.number="form.amount_usd"
              type="number"
              step="0.01"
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
              label="Nro. Referencia / Comprobante"
              variant="outlined"
              density="comfortable"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VTextField
              v-model="form.paid_at"
              type="date"
              label="Fecha de Pago"
              variant="outlined"
              density="comfortable"
              @update:model-value="onPaidAtChange"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VTextField
              v-model="form.period_ends_at"
              type="date"
              label="Nueva Fecha de Vencimiento (Acordada)"
              hint="Se calcula desde la fecha de vencimiento acordada actual"
              persistent-hint
              variant="outlined"
              density="comfortable"
            />
          </VCol>
          <VCol cols="12">
            <VTextarea
              v-model="form.notes"
              rows="2"
              label="Notas del Recibo"
              variant="outlined"
              density="comfortable"
            />
          </VCol>
        </VRow>
      </VCardText>
      <VDivider />
      <VCardActions class="pa-4 justify-end ga-2">
        <VBtn variant="text" @click="close">Cancelar</VBtn>
        <VBtn
          color="success"
          variant="flat"
          :loading="isSaving"
          :disabled="isSaving"
          prepend-icon="tabler-check"
          @click="submit"
        >
          Confirmar Pago y Extender Licencia
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
