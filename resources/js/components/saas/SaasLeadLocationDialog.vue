<script setup>
import { ref, reactive, watch, computed } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  lead: {
    type: Object,
    default: null,
  },
  pickedCoords: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['update:modelValue', 'saved', 'pick-on-map'])

const activeMode = ref('url')
const isSaving = ref(false)
const errors = reactive({})

const form = reactive({
  google_maps_url: '',
  address: '',
  city: '',
  latitude: '',
  longitude: '',
})

const isOpen = computed({
  get: () => props.modelValue,
  set: value => emit('update:modelValue', value),
})

const leadTitle = computed(() => props.lead?.pharmacy_name || props.lead?.place_name || 'Prospecto')

const clearErrors = () => {
  Object.keys(errors).forEach(key => delete errors[key])
}

watch(
  () => [props.modelValue, props.lead],
  ([opened, lead]) => {
    if (!opened || !lead)
      return

    clearErrors()
    activeMode.value = 'url'
    form.google_maps_url = lead.google_maps_url || ''
    form.address = lead.address || ''
    form.city = lead.city || ''
    form.latitude = lead.latitude != null ? String(lead.latitude) : ''
    form.longitude = lead.longitude != null ? String(lead.longitude) : ''
  },
)

watch(
  () => props.pickedCoords,
  coords => {
    if (!coords || coords.lat == null || coords.lng == null)
      return

    activeMode.value = 'coords'
    form.latitude = String(Number(coords.lat).toFixed(7))
    form.longitude = String(Number(coords.lng).toFixed(7))
  },
)

const saveLocation = async () => {
  const leadId = props.lead?.lead_id || props.lead?.id
  if (!leadId) {
    toast.warning('Este lugar aún no está vinculado a un lead.')

    return
  }

  clearErrors()
  isSaving.value = true

  try {
    const payload = {
      mode: activeMode.value,
      address: form.address || null,
      city: form.city || null,
    }

    if (activeMode.value === 'url') {
      payload.google_maps_url = form.google_maps_url || null
    } else if (activeMode.value === 'coords') {
      payload.latitude = form.latitude !== '' ? Number(form.latitude) : null
      payload.longitude = form.longitude !== '' ? Number(form.longitude) : null
    }

    const { data } = await axios.put(`/central/saas/growth/maps/leads/${leadId}/location`, payload)
    toast.success(data?.message || 'Ubicación actualizada correctamente.')
    emit('saved', data?.data || null)
    isOpen.value = false
  } catch (error) {
    if (error?.response?.status === 422 && error.response.data?.errors) {
      Object.assign(errors, error.response.data.errors)
    } else {
      toast.error(error?.response?.data?.message || 'No se pudo actualizar la ubicación.')
    }
  } finally {
    isSaving.value = false
  }
}

const requestPickOnMap = () => {
  isOpen.value = false
  emit('pick-on-map', props.lead)
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="540"
  >
    <VCard class="bg-surface">
      <div class="d-flex align-center justify-space-between px-5 py-4 border-b">
        <div class="min-w-0">
          <div class="text-subtitle-1 font-weight-semibold text-high-emphasis text-truncate">
            Corregir ubicación
          </div>
          <div class="text-caption text-medium-emphasis text-truncate">
            {{ leadTitle }}
          </div>
        </div>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          @click="isOpen = false"
        />
      </div>

      <VTabs
        v-model="activeMode"
        color="primary"
        density="compact"
        grow
        class="border-b"
      >
        <VTab value="url">
          Enlace de Maps
        </VTab>
        <VTab value="address">
          Dirección
        </VTab>
        <VTab value="coords">
          Coordenadas
        </VTab>
      </VTabs>

      <VCardText class="pa-5">
        <div
          v-if="activeMode === 'url'"
          class="d-flex flex-column gap-3"
        >
          <VTextField
            v-model="form.google_maps_url"
            label="Enlace de Google Maps"
            placeholder="https://maps.app.goo.gl/... o https://www.google.com/maps/..."
            :error-messages="errors.google_maps_url"
            density="compact"
            variant="outlined"
            hide-details="auto"
          />
          <VTextField
            v-model="form.address"
            label="Dirección visible (opcional)"
            density="compact"
            variant="outlined"
            hide-details
          />
          <div class="text-caption text-medium-emphasis">
            Se extraen las coordenadas automáticamente del enlace (largo o corto) y se actualizan en todas las rutas pendientes de este lead.
          </div>
        </div>

        <div
          v-else-if="activeMode === 'address'"
          class="d-flex flex-column gap-3"
        >
          <VTextField
            v-model="form.address"
            label="Nueva dirección exacta"
            placeholder="Av. Principal, sector..."
            density="compact"
            variant="outlined"
            hide-details
          />
          <VTextField
            v-model="form.city"
            label="Ciudad"
            placeholder="San Cristóbal"
            density="compact"
            variant="outlined"
            hide-details
          />
          <div class="text-caption text-medium-emphasis">
            Al guardar, Google Places volverá a ubicar este lead con la nueva dirección y actualizará sus paradas en las rutas.
          </div>
        </div>

        <div
          v-else
          class="d-flex flex-column gap-3"
        >
          <VRow dense>
            <VCol cols="6">
              <VTextField
                v-model="form.latitude"
                label="Latitud"
                placeholder="7.7669000"
                :error-messages="errors.latitude"
                density="compact"
                variant="outlined"
                hide-details="auto"
              />
            </VCol>
            <VCol cols="6">
              <VTextField
                v-model="form.longitude"
                label="Longitud"
                placeholder="-72.2250000"
                :error-messages="errors.longitude"
                density="compact"
                variant="outlined"
                hide-details="auto"
              />
            </VCol>
          </VRow>
          <VTextField
            v-model="form.address"
            label="Dirección visible (opcional)"
            density="compact"
            variant="outlined"
            hide-details
          />
          <VBtn
            variant="outlined"
            size="small"
            prepend-icon="tabler-map-pin"
            @click="requestPickOnMap"
          >
            Elegir haciendo clic en el mapa
          </VBtn>
        </div>
      </VCardText>

      <div class="d-flex align-center justify-end gap-2 px-5 py-3 border-t">
        <VBtn
          variant="text"
          @click="isOpen = false"
        >
          Cancelar
        </VBtn>
        <VBtn
          color="primary"
          :loading="isSaving"
          @click="saveLocation"
        >
          Guardar ubicación
        </VBtn>
      </div>
    </VCard>
  </VDialog>
</template>
