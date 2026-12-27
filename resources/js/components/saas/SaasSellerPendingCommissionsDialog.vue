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

const emit = defineEmits(['update:modelValue', 'open-payout'])

const isLoading = ref(false)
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
    max-width="920px"
    scrollable
    content-class="d-flex"
    :fullscreen="$vuetify.display.xs"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard
      :class="[$vuetify.display.xs ? 'rounded-0 d-flex flex-column h-100' : 'detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column']"
      :style="$vuetify.display.xs ? undefined : 'max-block-size: 92vh;'"
    >
      <!-- Cabecera estilo modal de producto/inventario -->
      <VCardTitle class="pa-0 flex-shrink-0">
        <div :class="[$vuetify.display.xs ? 'pa-2' : 'py-3 px-5', 'header-gradient d-flex align-center shadow-sm']">
          <VAvatar
            color="white"
            variant="flat"
            :size="$vuetify.display.xs ? 34 : 40"
            class="me-3 elevation-1 rounded-lg"
          >
            <VIcon
              icon="tabler-wallet"
              :size="$vuetify.display.xs ? 20 : 24"
              class="modal-avatar-icon"
            />
          </VAvatar>
          <div class="d-flex flex-column leading-none">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
              Por Cobrar — {{ seller?.name }}
            </h2>
            <div class="d-flex align-center gap-2 mt-1">
              <span
                class="text-white opacity-75 uppercase font-weight-bold"
                style="font-size: 0.65rem; letter-spacing: 0.05em;"
              >
                Desglose de comisiones pendientes por liquidar · Cierre mensual día 5 de cada mes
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
            @click="close"
          />
        </div>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-5">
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
              <div class="text-caption text-medium-emphasis">
                Las comisiones se generan automáticamente al registrar o aprobar un pago.
              </div>
            </div>
          </template>

          <template #item.client_name="{ item }">
            <span class="font-weight-medium">{{ item.client_name }}</span>
          </template>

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

      <!-- Acciones de modal al 50% -->
      <VCardActions :class="[$vuetify.display.xs ? 'pa-2' : 'py-3 px-5', 'bg-surface border-t flex-shrink-0']">
        <div class="d-flex w-100 gap-3 flex-row">
          <div style="flex: 1 1 0;">
            <VBtn
              color="secondary"
              variant="outlined"
              :height="44"
              block
              class="font-weight-black rounded-lg text-button uppercase"
              @click="close"
            >
              Cerrar
            </VBtn>
          </div>
          <div
            v-if="canManage && hasPendingBalance"
            style="flex: 1 1 0;"
          >
            <VBtn
              color="primary"
              variant="flat"
              :height="44"
              block
              class="font-weight-black rounded-lg shadow-primary text-button uppercase"
              prepend-icon="tabler-cash-banknote"
              @click="goToPayout"
            >
              Liquidar Comisiones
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
