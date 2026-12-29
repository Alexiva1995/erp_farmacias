<script setup>
import { ref, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'updated'])

const isLoading = ref(false)
const updatingId = ref(null)
const statusFilter = ref('all')
const routeLogs = ref([])
const previewPhotoUrl = ref(null)

const statusItems = [
  { title: 'Todos', value: 'all' },
  { title: 'Pendientes', value: 'pending' },
  { title: 'Validados', value: 'validated' },
  { title: 'Rechazados', value: 'rejected' },
]

const statusMeta = status => {
  if (status === 'validated') return { label: 'Validado', color: 'success' }
  if (status === 'rejected') return { label: 'Rechazado', color: 'error' }

  return { label: 'Pendiente', color: 'warning' }
}

const fetchLogs = async () => {
  isLoading.value = true
  try {
    const response = await axios.get('/central/saas/sellers/route-logs', {
      params: {
        status: statusFilter.value,
      },
    })
    routeLogs.value = response.data?.data || []
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar jornadas de ruta.')
  } finally {
    isLoading.value = false
  }
}

watch(
  () => props.modelValue,
  isOpen => {
    if (isOpen) fetchLogs()
  },
)

watch(statusFilter, () => {
  if (props.modelValue) fetchLogs()
})

const handleValidate = async (log, status) => {
  updatingId.value = log.id
  try {
    const response = await axios.patch(`/central/saas/sellers/route-logs/${log.id}/validate`, {
      status,
    })
    toast.success(response.data?.message || 'Actualizado.')
    await fetchLogs()
    emit('updated')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo actualizar la jornada.')
  } finally {
    updatingId.value = null
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="960"
    scrollable
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard>
      <VCardTitle class="d-flex align-center justify-space-between pa-4">
        <div class="d-flex align-center ga-2">
          <VIcon
            icon="tabler-map-pin-check"
            color="primary"
          />
          <span class="text-h6">Validación de Rutas y Viáticos</span>
        </div>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          @click="emit('update:modelValue', false)"
        />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4">
        <VRow class="mb-3 align-center">
          <VCol
            cols="12"
            sm="4"
          >
            <VSelect
              v-model="statusFilter"
              :items="statusItems"
              item-title="title"
              item-value="value"
              label="Estado"
              variant="outlined"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol
            cols="12"
            sm="8"
            class="text-caption text-medium-emphasis"
          >
            Revisa las evidencias (nombre, hora y foto) de cada jornada. Mínimo 5 visitas para validar el viático diario ($15 USD).
          </VCol>
        </VRow>

        <VSkeletonLoader
          v-if="isLoading"
          type="article, article"
        />

        <div
          v-else-if="routeLogs.length === 0"
          class="text-center py-8 text-medium-emphasis"
        >
          No hay jornadas de ruta registradas con este filtro.
        </div>

        <div
          v-else
          class="d-flex flex-column ga-3"
        >
          <VCard
            v-for="log in routeLogs"
            :key="log.id"
            variant="outlined"
          >
            <VCardText class="pa-3">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                <div>
                  <span class="font-weight-semibold">{{ log.seller_name || `Vendedor #${log.seller_id}` }}</span>
                  <span class="text-caption text-medium-emphasis ms-2">{{ log.route_date }}</span>
                  <VChip
                    v-if="log.zone"
                    size="x-small"
                    variant="tonal"
                    class="ms-2"
                  >
                    {{ log.zone }}
                  </VChip>
                </div>

                <div class="d-flex align-center ga-2">
                  <VChip
                    size="small"
                    :color="log.visits_count >= 5 ? 'info' : 'secondary'"
                    variant="tonal"
                  >
                    {{ log.visits_count }} visitas ({{ (log.visits || []).length }} fotos)
                  </VChip>
                  <VChip
                    size="small"
                    :color="statusMeta(log.status).color"
                    variant="tonal"
                  >
                    {{ statusMeta(log.status).label }}
                  </VChip>
                </div>
              </div>

              <div
                v-if="log.visits && log.visits.length > 0"
                class="d-flex flex-wrap ga-2 my-2"
              >
                <VCard
                  v-for="visit in log.visits"
                  :key="visit.id"
                  variant="tonal"
                  width="170"
                  @click="previewPhotoUrl = visit.photo_url"
                >
                  <VImg
                    v-if="visit.photo_url"
                    :src="visit.photo_url"
                    height="90"
                    cover
                  />
                  <div class="pa-2">
                    <div class="text-caption font-weight-medium text-truncate">
                      {{ visit.pharmacy_name }}
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      {{ visit.visited_at || 'Sin hora' }}
                    </div>
                  </div>
                </VCard>
              </div>
              <div
                v-else
                class="text-caption text-medium-emphasis my-1"
              >
                Sin fotos de evidencia adjuntas.
              </div>

              <div class="d-flex justify-end ga-2 mt-2">
                <VBtn
                  size="small"
                  variant="outlined"
                  color="error"
                  :loading="updatingId === log.id"
                  :disabled="updatingId === log.id || log.status === 'rejected'"
                  @click="handleValidate(log, 'rejected')"
                >
                  Rechazar
                </VBtn>
                <VBtn
                  size="small"
                  color="success"
                  :loading="updatingId === log.id"
                  :disabled="updatingId === log.id || log.status === 'validated'"
                  @click="handleValidate(log, 'validated')"
                >
                  Validar ($15)
                </VBtn>
              </div>
            </VCardText>
          </VCard>
        </div>
      </VCardText>
    </VCard>

    <VDialog
      :model-value="Boolean(previewPhotoUrl)"
      max-width="720"
      @update:model-value="previewPhotoUrl = null"
    >
      <VCard v-if="previewPhotoUrl">
        <VImg
          :src="previewPhotoUrl"
          max-height="600"
          contain
        />
      </VCard>
    </VDialog>
  </VDialog>
</template>
