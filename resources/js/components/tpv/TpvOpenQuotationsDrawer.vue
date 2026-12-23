<script setup>
import { ref, watch, onUnmounted } from 'vue'
import { useRouter } from 'vue-router'
import axios from '@/plugins/axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  currentUserId: {
    type: [Number, String],
    default: null,
  },
  isProcessing: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'checkout-quotation', 'counts-updated'])

const router = useRouter()
const activeTab = ref('open')
const searchQuery = ref('')
const loading = ref(false)
const actionLoadingId = ref(null)
const quotations = ref([])
const counts = ref({
  open: 0,
  in_checkout: 0,
  completed: 0,
  cancelled: 0,
})

let refreshInterval = null

const fetchQuotations = async (silent = false) => {
  if (!silent) loading.value = true
  try {
    const response = await axios.get('/tpv/quotations/today', {
      params: {
        status: activeTab.value,
        q: searchQuery.value.trim() || undefined,
        itemsPerPage: 50,
      },
    })
    quotations.value = response.data?.data || []
    if (response.data?.counts) {
      counts.value = response.data.counts
      emit('counts-updated', response.data.counts)
    }
  } catch (error) {
    console.error('Error al cargar precotizaciones:', error)
    if (!silent) toast.error('No se pudieron cargar las precotizaciones.')
  } finally {
    if (!silent) loading.value = false
  }
}

const formatTime = (dateStr) => {
  if (!dateStr) return ''
  const parsed = new Date(dateStr.replace(' ', 'T'))
  if (Number.isNaN(parsed.getTime())) return ''
  return parsed.toLocaleString('es-VE', {
    day: '2-digit',
    month: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  })
}

const clientDisplayName = (quotation) => {
  if (!quotation?.client) return 'Consumidor Final'
  const parts = [quotation.client.name, quotation.client.last_name].filter(Boolean)
  return parts.join(' ') || 'Consumidor Final'
}

const currencyColor = (currency) => {
  const code = String(currency || 'USD').toUpperCase()
  if (code === 'BS') return 'info'
  if (code === 'COP') return 'success'
  return 'primary'
}

const isLockedByMe = (quotation) => {
  return Boolean(
    quotation?.locked_by &&
    props.currentUserId &&
    Number(quotation.locked_by) === Number(props.currentUserId)
  )
}

const handleCheckout = (quotation) => {
  emit('checkout-quotation', quotation.id)
}

const handleEdit = (quotation) => {
  emit('update:modelValue', false)
  router.push({ path: '/tpv/quotation', query: { edit: quotation.id } })
}

const handleReopen = async (quotation) => {
  const isCompleted = quotation.status === 'completed'
  const confirmed = await confirmDialog({
    title: isCompleted
      ? '¿Crear precotización complementaria?'
      : '¿Devolver precotización a abiertas?',
    text: isCompleted
      ? `La precotización #${quotation.id} ya fue cobrada. Se creará un nuevo complemento en moneda ${quotation.currency} sin alterar la venta cerrada.`
      : `La precotización #${quotation.id} volverá al estado Abierta para que pueda editarse o cobrarse nuevamente.`,
    icon: 'question',
    confirmButtonText: isCompleted ? 'Sí, crear complemento' : 'Sí, devolver a abiertas',
    cancelButtonText: 'Cancelar',
  })

  if (!confirmed) return

  actionLoadingId.value = quotation.id
  try {
    const response = await axios.post(`/tpv/quotations/${quotation.id}/reopen`)
    const { mode, message, quotation: resultingQuotation } = response.data || {}
    toast.success(message || 'Operación completada.')
    await fetchQuotations(true)

    if (mode === 'complement_created' && resultingQuotation?.id) {
      emit('update:modelValue', false)
      router.push({ path: '/tpv/quotation', query: { edit: resultingQuotation.id } })
    }
  } catch (error) {
    toast.error(error.response?.data?.message || 'No se pudo reabrir la precotización.')
  } finally {
    actionLoadingId.value = null
  }
}

const handleCancel = async (quotation) => {
  const confirmed = await confirmDialog({
    title: `¿Anular precotización #${quotation.id}?`,
    text: 'La precotización dejará de aparecer como pendiente por cobrar.',
    icon: 'warning',
    confirmButtonText: 'Sí, anular',
    cancelButtonText: 'No',
  })

  if (!confirmed) return

  actionLoadingId.value = quotation.id
  try {
    const response = await axios.post(`/tpv/quotations/${quotation.id}/cancel`)
    toast.success(response.data?.message || 'Precotización anulada.')
    await fetchQuotations(true)
  } catch (error) {
    toast.error(error.response?.data?.message || 'No se pudo anular la precotización.')
  } finally {
    actionLoadingId.value = null
  }
}

const startAutoRefresh = () => {
  stopAutoRefresh()
  refreshInterval = setInterval(() => {
    if (props.modelValue) {
      fetchQuotations(true)
    }
  }, 20000)
}

const stopAutoRefresh = () => {
  if (refreshInterval) {
    clearInterval(refreshInterval)
    refreshInterval = null
  }
}

watch(
  () => props.modelValue,
  (isOpen) => {
    if (isOpen) {
      fetchQuotations()
      startAutoRefresh()
    } else {
      stopAutoRefresh()
    }
  }
)

watch(activeTab, () => {
  if (props.modelValue) {
    fetchQuotations()
  }
})

let searchTimer = null
watch(searchQuery, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    if (props.modelValue) {
      fetchQuotations()
    }
  }, 300)
})

onUnmounted(() => {
  stopAutoRefresh()
  clearTimeout(searchTimer)
})

defineExpose({ fetchQuotations })
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="920"
    scrollable
    @update:model-value="$emit('update:modelValue', $event)"
  >
    <VCard class="rounded-lg">
      <VCardItem class="px-5 py-4 border-b">
        <div class="d-flex flex-wrap align-center justify-space-between gap-2">
          <div class="d-flex align-center gap-2">
            <VAvatar color="primary" variant="tonal" size="38" class="rounded-lg">
              <VIcon icon="tabler-file-invoice" size="22" />
            </VAvatar>
            <div>
              <VCardTitle class="text-h6 font-weight-bold mb-0">
                Precotizaciones (últimas 48h)
              </VCardTitle>
              <VCardSubtitle class="text-caption">
                Selecciona una precotización abierta para abrirla en caja en su moneda original (USD, BS o COP).
              </VCardSubtitle>
            </div>
          </div>

          <div class="d-flex align-center gap-2">
            <VBtn
              variant="outlined"
              size="small"
              color="primary"
              prepend-icon="tabler-plus"
              to="/tpv/quotation"
              @click="$emit('update:modelValue', false)"
            >
              Nueva Precotización
            </VBtn>
            <VBtn
              icon="tabler-refresh"
              variant="text"
              size="small"
              :loading="loading"
              @click="fetchQuotations()"
            />
            <VBtn
              icon="tabler-x"
              variant="text"
              size="small"
              @click="$emit('update:modelValue', false)"
            />
          </div>
        </div>
      </VCardItem>

      <VCardText class="pa-5">
        <VRow class="mb-3" align="center">
          <VCol cols="12" md="7">
            <VTabs v-model="activeTab" color="primary" density="compact">
              <VTab value="open">
                Abiertas
                <VChip size="x-small" color="warning" variant="tonal" class="ms-2 font-weight-bold">
                  {{ counts.open }}
                </VChip>
              </VTab>
              <VTab value="in_checkout">
                En caja
                <VChip size="x-small" color="info" variant="tonal" class="ms-2 font-weight-bold">
                  {{ counts.in_checkout }}
                </VChip>
              </VTab>
              <VTab value="completed">
                Cobradas
                <VChip size="x-small" color="success" variant="tonal" class="ms-2 font-weight-bold">
                  {{ counts.completed }}
                </VChip>
              </VTab>
            </VTabs>
          </VCol>
          <VCol cols="12" md="5">
            <VTextField
              v-model="searchQuery"
              placeholder="Buscar #ID, cliente o cédula..."
              prepend-inner-icon="tabler-search"
              variant="outlined"
              density="compact"
              clearable
              hide-details
            />
          </VCol>
        </VRow>

        <div v-if="loading" class="py-6">
          <VSkeletonLoader type="list-item-two-line, list-item-two-line, list-item-two-line" />
        </div>

        <div
          v-else-if="quotations.length === 0"
          class="text-center py-10 text-medium-emphasis"
        >
          <VIcon icon="tabler-clipboard-off" size="42" class="mb-2 opacity-50" />
          <div class="text-subtitle-2 font-weight-bold">
            No hay precotizaciones en esta pestaña
          </div>
          <div class="text-caption mb-3">
            Las precotizaciones creadas en las últimas 48 horas aparecerán aquí automáticamente.
          </div>
          <VBtn
            v-if="activeTab === 'open'"
            color="primary"
            size="small"
            prepend-icon="tabler-plus"
            to="/tpv/quotation"
            @click="$emit('update:modelValue', false)"
          >
            Crear primera precotización
          </VBtn>
        </div>

        <VTable v-else density="comfortable" class="border rounded-lg">
          <thead>
            <tr>
              <th>#</th>
              <th>Fecha / Hora</th>
              <th>Cliente</th>
              <th>Moneda</th>
              <th>Ítems</th>
              <th>Total Ref. (USD)</th>
              <th>Creado por</th>
              <th class="text-end">Acciones</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in quotations" :key="item.id">
              <td class="font-weight-bold">#{{ item.id }}</td>
              <td class="text-caption">{{ formatTime(item.created_at) }}</td>
              <td>
                <div class="font-weight-medium">{{ clientDisplayName(item) }}</div>
                <div v-if="item.client?.identification" class="text-caption text-medium-emphasis">
                  {{ item.client.identification }}
                </div>
              </td>
              <td>
                <VChip
                  size="x-small"
                  :color="currencyColor(item.currency)"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ item.currency }}
                </VChip>
              </td>
              <td>{{ item.products_count }}</td>
              <td class="font-weight-bold">${{ Number(item.total || 0).toFixed(2) }}</td>
              <td class="text-caption">
                <div>{{ item.creator?.name || item.creator?.username || '-' }}</div>
                <div v-if="item.status === 'in_checkout' && item.locked_by_user" class="text-info">
                  En caja: {{ item.locked_by_user.name || item.locked_by_user.username }}
                </div>
              </td>
              <td class="text-end">
                <div class="d-inline-flex align-center gap-1 flex-wrap justify-end">
                  <template v-if="item.status === 'open'">
                    <VBtn
                      size="x-small"
                      color="primary"
                      prepend-icon="tabler-cash-register"
                      :loading="isProcessing && actionLoadingId === item.id"
                      :disabled="isProcessing"
                      @click="handleCheckout(item)"
                    >
                      Cobrar
                    </VBtn>
                    <VBtn
                      size="x-small"
                      variant="outlined"
                      color="secondary"
                      icon="tabler-edit"
                      title="Editar precotización"
                      @click="handleEdit(item)"
                    />
                    <VBtn
                      size="x-small"
                      variant="text"
                      color="error"
                      icon="tabler-trash"
                      title="Anular precotización"
                      :loading="actionLoadingId === item.id"
                      @click="handleCancel(item)"
                    />
                  </template>

                  <template v-else-if="item.status === 'in_checkout'">
                    <VBtn
                      v-if="isLockedByMe(item)"
                      size="x-small"
                      color="info"
                      prepend-icon="tabler-arrow-right"
                      @click="handleCheckout(item)"
                    >
                      Continuar
                    </VBtn>
                    <VBtn
                      size="x-small"
                      variant="outlined"
                      color="warning"
                      prepend-icon="tabler-arrow-back-up"
                      :loading="actionLoadingId === item.id"
                      @click="handleReopen(item)"
                    >
                      Devolver
                    </VBtn>
                  </template>

                  <template v-else-if="item.status === 'completed'">
                    <VBtn
                      size="x-small"
                      variant="outlined"
                      color="primary"
                      prepend-icon="tabler-copy-plus"
                      :loading="actionLoadingId === item.id"
                      @click="handleReopen(item)"
                    >
                      Complemento
                    </VBtn>
                  </template>
                </div>
              </td>
            </tr>
          </tbody>
        </VTable>
      </VCardText>
    </VCard>
  </VDialog>
</template>
