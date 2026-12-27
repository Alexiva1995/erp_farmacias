<script setup>
import { ref, computed, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  seller: {
    type: Object,
    default: null,
  },
  canManage: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'open-payout', 'generated'])

const isLoading = ref(false)
const isGenerating = ref(false)
const items = ref([])
const totalItems = ref(0)
const page = ref(1)
const perPage = ref(15)
const conceptFilter = ref(null)
const search = ref('')

const summary = ref({
  total_pending_usd: 0,
  ready_for_payout_usd: 0,
  in_progress_usd: 0,
  paid_total_usd: 0,
  unpaid_count: 0,
  next_cutoff_date: null,
})

const conceptOptions = [
  { title: 'Todos los conceptos', value: null },
  { title: 'Comisión Cierre', value: 'first_month_closing' },
  { title: 'Comisión Mensualidad', value: 'recurring' },
  { title: 'Bono por hito', value: 'milestone_bonus' },
  { title: 'Viático de ruta', value: 'per_diem' },
]

const headers = [
  { title: 'Cliente', key: 'client_name', sortable: false },
  { title: 'Concepto', key: 'concept_label', sortable: false },
  { title: 'Fecha', key: 'earned_at', sortable: false },
  { title: 'Período', key: 'period', align: 'center', sortable: false },
  { title: 'Monto', key: 'commission_usd', align: 'end', sortable: false },
  { title: 'Estado', key: 'status', align: 'center', sortable: false },
]

const itemsPerPageOptions = [
  { value: 15, title: '15' },
  { value: 25, title: '25' },
  { value: 50, title: '50' },
]

const hasPendingBalance = computed(() => Number(summary.value.total_pending_usd || 0) > 0)

const formatUsd = (val) =>
  `$${Number(val || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`

const formatDate = (iso) => {
  if (!iso) return '—'
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return String(iso).slice(0, 10)
  return date.toLocaleDateString('es-ES', { dateStyle: 'short' })
}

const fetchPending = async (resetPage = false) => {
  if (!props.seller?.id) return
  if (resetPage) page.value = 1
  isLoading.value = true
  try {
    const params = {
      page: page.value,
      per_page: perPage.value,
    }
    if (conceptFilter.value) params.concept = conceptFilter.value
    if (search.value) params.search = search.value

    const { data } = await axios.get(`/central/saas/sellers/${props.seller.id}/pending-commissions`, { params })
    items.value = Array.isArray(data?.data) ? data.data : []
    totalItems.value = Number(data?.meta?.total ?? items.value.length)
    if (data?.summary) {
      summary.value = {
        total_pending_usd: Number(data.summary.total_pending_usd ?? 0),
        ready_for_payout_usd: Number(data.summary.ready_for_payout_usd ?? 0),
        in_progress_usd: Number(data.summary.in_progress_usd ?? 0),
        paid_total_usd: Number(data.summary.paid_total_usd ?? 0),
        unpaid_count: Number(data.summary.unpaid_count ?? 0),
        next_cutoff_date: data.summary.next_cutoff_date ?? null,
      }
    }
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo cargar el detalle de comisiones por cobrar.')
  } finally {
    isLoading.value = false
  }
}

const onTableOptions = (options) => {
  const nextPage = Number(options?.page || 1)
  const nextPerPage = Number(options?.itemsPerPage || 15)
  if (nextPage === page.value && nextPerPage === perPage.value && items.value.length > 0) {
    return
  }
  page.value = nextPage
  perPage.value = nextPerPage
  fetchPending()
}

const isRecalculating = ref(false)

const generateForSeller = async (recalculate = false) => {
  if (!props.seller?.id) return
  if (recalculate) {
    isRecalculating.value = true
  } else {
    isGenerating.value = true
  }
  try {
    const { data } = await axios.post('/central/saas/sellers/commissions/generate-pending', {
      seller_id: props.seller.id,
      recalculate,
    })
    const created = Number(data?.data?.commissions_created ?? 0)
    const updated = Number(data?.data?.commissions_updated ?? 0)
    const amount = Number(data?.data?.total_generated_usd ?? 0)
    if (recalculate) {
      if (updated > 0 || created > 0) {
        toast.success(`Corregidas ${updated} y generadas ${created} comisiones pendientes.`)
      } else {
        toast.info('Las comisiones ya tienen los montos y conceptos correctos.')
      }
    } else if (created > 0) {
      toast.success(`Se generaron ${created} comisiones pendientes (${formatUsd(amount)}).`)
    } else {
      toast.info('No había comisiones nuevas pendientes por generar.')
    }
    await fetchPending(true)
    emit('generated')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudieron procesar las comisiones pendientes.')
  } finally {
    isGenerating.value = false
    isRecalculating.value = false
  }
}

const close = () => {
  emit('update:modelValue', false)
}

const goToPayout = () => {
  close()
  emit('open-payout', props.seller)
}

watch(
  () => props.modelValue,
  (open) => {
    if (!open || !props.seller?.id) return
    conceptFilter.value = null
    search.value = ''
    page.value = 1
    fetchPending(true)
  },
)
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="880"
    scrollable
    :fullscreen="$vuetify.display.xs"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-lg">
      <VCardTitle class="pa-4 d-flex align-center justify-space-between">
        <div>
          <div class="d-flex align-center ga-2">
            <VIcon icon="tabler-wallet" color="primary" />
            <span class="text-h6 font-weight-bold">
              Por Cobrar — {{ seller?.name }}
            </span>
          </div>
          <div class="text-caption text-medium-emphasis">
            Desglose de comisiones pendientes por liquidar · Cierre mensual día 5 de cada mes
          </div>
        </div>
        <VBtn icon="tabler-x" variant="text" size="small" @click="close" />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-5 pending-dialog-body">
        <VRow dense class="mb-4">
          <VCol cols="6" sm="3">
            <VCard variant="tonal" color="warning" class="pa-3 rounded-lg text-center">
              <div class="text-caption">Total por Cobrar</div>
              <div class="text-h6 font-weight-bold">{{ formatUsd(summary.total_pending_usd) }}</div>
            </VCard>
          </VCol>
          <VCol cols="6" sm="3">
            <VCard variant="tonal" color="info" class="pa-3 rounded-lg text-center">
              <div class="text-caption">Listo (Corte Día 5)</div>
              <div class="text-h6 font-weight-bold">{{ formatUsd(summary.ready_for_payout_usd) }}</div>
            </VCard>
          </VCol>
          <VCol cols="6" sm="3">
            <VCard variant="tonal" color="primary" class="pa-3 rounded-lg text-center">
              <div class="text-caption">En Curso</div>
              <div class="text-h6 font-weight-bold">{{ formatUsd(summary.in_progress_usd) }}</div>
            </VCard>
          </VCol>
          <VCol cols="6" sm="3">
            <VCard variant="tonal" color="secondary" class="pa-3 rounded-lg text-center">
              <div class="text-caption">Próximo Cierre</div>
              <div class="text-subtitle-1 font-weight-bold">{{ summary.next_cutoff_date || 'Día 5' }}</div>
            </VCard>
          </VCol>
        </VRow>

        <VRow dense align="center" class="mb-3">
          <VCol cols="12" sm="6">
            <VTextField
              v-model="search"
              density="compact"
              variant="outlined"
              placeholder="Buscar por cliente o concepto..."
              prepend-inner-icon="tabler-search"
              hide-details
              clearable
              @keyup.enter="fetchPending(true)"
              @click:clear="fetchPending(true)"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VSelect
              v-model="conceptFilter"
              :items="conceptOptions"
              density="compact"
              variant="outlined"
              hide-details
              @update:model-value="fetchPending(true)"
            />
          </VCol>
          <VCol cols="12" sm="2" class="d-flex justify-end">
            <VBtn
              variant="tonal"
              color="primary"
              size="small"
              icon="tabler-refresh"
              :loading="isLoading"
              title="Actualizar"
              @click="fetchPending(true)"
            />
          </VCol>
        </VRow>

        <VDataTableServer
          v-model:page="page"
          v-model:items-per-page="perPage"
          :headers="headers"
          :items="items"
          :items-length="totalItems"
          :items-per-page-options="itemsPerPageOptions"
          :loading="isLoading"
          density="comfortable"
          hover
          @update:options="onTableOptions"
        >
          <template #no-data>
            <div class="py-8 text-center">
              <VIcon icon="tabler-check" size="36" color="success" class="mb-2" />
              <div class="text-subtitle-2 font-weight-medium mb-1">
                Sin comisiones pendientes por liquidar
              </div>
              <div class="text-caption text-medium-emphasis mb-3">
                Si existen pagos aprobados sin comisión generada, puedes sincronizarlos ahora.
              </div>
              <VBtn
                v-if="canManage"
                size="small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-sparkles"
                :loading="isGenerating"
                @click="generateForSeller"
              >
                Generar pendientes de este vendedor
              </VBtn>
            </div>
          </template>

          <template #item.client_name="{ item }">
            <span class="font-weight-medium">{{ item.client_name }}</span>
          </template>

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

          <template #item.period="{ item }">
            <span class="text-caption font-weight-medium">{{ item.period }}</span>
          </template>

          <template #item.commission_usd="{ item }">
            <span class="font-weight-bold text-high-emphasis">{{ formatUsd(item.commission_usd) }}</span>
          </template>

          <template #item.status="{ item }">
            <VChip size="x-small" :color="item.status_color || 'warning'" variant="tonal">
              {{ item.status_label }}
            </VChip>
          </template>
        </VDataTableServer>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 flex-wrap justify-end ga-2">
        <VBtn variant="outlined" @click="close">
          Cerrar
        </VBtn>
        <VBtn
          v-if="canManage"
          variant="tonal"
          color="warning"
          prepend-icon="tabler-refresh-alert"
          :loading="isRecalculating"
          :disabled="isGenerating || isRecalculating"
          @click="generateForSeller(true)"
        >
          Corregir Ya Generadas
        </VBtn>
        <VBtn
          v-if="canManage"
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-sparkles"
          :loading="isGenerating"
          :disabled="isGenerating || isRecalculating"
          @click="generateForSeller(false)"
        >
          Generar Pendientes
        </VBtn>
        <VBtn
          v-if="canManage && hasPendingBalance"
          color="primary"
          variant="flat"
          prepend-icon="tabler-cash-banknote"
          @click="goToPayout"
        >
          Liquidar Comisiones
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.pending-dialog-body {
  max-block-size: 72vh;
}
</style>
