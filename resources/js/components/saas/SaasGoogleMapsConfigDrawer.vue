<script setup>
import { ref, reactive, watch, computed } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isLoading = ref(false)
const isSaving = ref(false)
const isTesting = ref(false)
const showServerKey = ref(false)
const showBrowserKey = ref(false)
const testFeedback = ref(null)

const integration = ref({
  enabled: false,
  has_api_key: false,
  api_key_last4: null,
  has_browser_api_key: false,
  browser_api_key_last4: null,
  default_country: 'VE',
  default_city: 'San Cristóbal, Táchira',
  last_tested_at: null,
  last_test_status: null,
  last_test_error: null,
})

const form = reactive({
  enabled: false,
  api_key: '',
  clear_api_key: false,
  browser_api_key: '',
  clear_browser_api_key: false,
  default_country: 'VE',
  default_city: 'San Cristóbal, Táchira',
})

const errors = reactive({})

const isOpen = computed({
  get: () => props.modelValue,
  set: value => emit('update:modelValue', value),
})

const statusChipColor = computed(() => {
  if (integration.value.last_test_status === 'ok')
    return 'success'
  if (integration.value.last_test_status === 'error')
    return 'error'

  return 'default'
})

const statusChipLabel = computed(() => {
  if (integration.value.last_test_status === 'ok')
    return 'Conexión verificada'
  if (integration.value.last_test_status === 'error')
    return 'Error en última prueba'

  return 'Sin probar'
})

const loadIntegration = async () => {
  isLoading.value = true
  testFeedback.value = null
  Object.keys(errors).forEach(key => delete errors[key])

  try {
    const { data } = await axios.get('/central/saas/growth/google-maps-integration')
    const item = data?.data || {}

    integration.value = item
    form.enabled = Boolean(item.enabled)
    form.api_key = ''
    form.clear_api_key = false
    form.browser_api_key = ''
    form.clear_browser_api_key = false
    form.default_country = item.default_country || 'VE'
    form.default_city = item.default_city || 'San Cristóbal, Táchira'
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo cargar la configuración de Google Maps.')
  } finally {
    isLoading.value = false
  }
}

const saveIntegration = async () => {
  isSaving.value = true
  Object.keys(errors).forEach(key => delete errors[key])

  try {
    const payload = {
      enabled: form.enabled,
      api_key: form.api_key || null,
      clear_api_key: form.clear_api_key,
      browser_api_key: form.browser_api_key || null,
      clear_browser_api_key: form.clear_browser_api_key,
      default_country: form.default_country || 'VE',
      default_city: form.default_city || 'San Cristóbal, Táchira',
    }

    const { data } = await axios.put('/central/saas/growth/google-maps-integration', payload)

    integration.value = data?.data || integration.value
    form.api_key = ''
    form.browser_api_key = ''
    form.clear_api_key = false
    form.clear_browser_api_key = false
    toast.success('Configuración de Google Maps guardada.')
    emit('saved', integration.value)
  } catch (error) {
    if (error?.response?.status === 422 && error.response.data?.errors) {
      Object.assign(errors, error.response.data.errors)
    } else {
      toast.error(error?.response?.data?.message || 'Error al guardar la configuración.')
    }
  } finally {
    isSaving.value = false
  }
}

const testConnection = async () => {
  isTesting.value = true
  testFeedback.value = null

  try {
    const { data } = await axios.post('/central/saas/growth/google-maps-integration/test')

    testFeedback.value = {
      type: 'success',
      message: data?.message || 'Conexión verificada correctamente.',
    }
    await loadIntegration()
    emit('saved', integration.value)
  } catch (error) {
    const msg = error?.response?.data?.message || 'Falló la prueba contra Google Places API.'

    testFeedback.value = {
      type: 'error',
      message: msg,
    }
    integration.value.last_test_status = 'error'
    integration.value.last_test_error = msg
  } finally {
    isTesting.value = false
  }
}

watch(
  () => props.modelValue,
  opened => {
    if (opened)
      loadIntegration()
  },
)
</script>

<template>
  <VNavigationDrawer
    v-model="isOpen"
    location="right"
    temporary
    :width="560"
    class="gmaps-config-drawer"
  >
    <div class="d-flex flex-column h-100 bg-surface">
      <!-- Cabecera neutra sticky -->
      <div class="d-flex align-center justify-space-between px-5 py-4 border-b flex-shrink-0 bg-surface">
        <div class="d-flex align-center gap-3">
          <VAvatar
            color="surface-variant"
            size="36"
            rounded
          >
            <VIcon icon="tabler-map-pin-cog" size="20" />
          </VAvatar>
          <div>
            <div class="text-subtitle-1 font-weight-semibold text-high-emphasis">
              Configuración de Google Maps
            </div>
            <div class="text-caption text-medium-emphasis">
              Credenciales encriptadas en base de datos central
            </div>
          </div>
        </div>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          @click="isOpen = false"
        />
      </div>

      <!-- Cuerpo scrollable -->
      <div class="flex-grow-1 overflow-y-auto pa-5">
        <VSkeletonLoader
          v-if="isLoading"
          type="article, actions"
        />

        <div v-else class="d-flex flex-column gap-4">
          <div class="d-flex align-center justify-space-between pa-3 rounded-lg border">
            <div>
              <div class="text-body-2 font-weight-semibold">
                Integración activa
              </div>
              <div class="text-caption text-medium-emphasis">
                Habilita búsqueda por ciudad, geocodificación y rutas
              </div>
            </div>
            <VSwitch
              v-model="form.enabled"
              color="primary"
              hide-details
              inset
            />
          </div>

          <div class="d-flex align-center justify-space-between">
            <VChip
              :color="statusChipColor"
              variant="tonal"
              size="small"
            >
              {{ statusChipLabel }}
            </VChip>
            <span
              v-if="integration.last_tested_at"
              class="text-caption text-medium-emphasis tabular-nums"
            >
              Última prueba: {{ new Date(integration.last_tested_at).toLocaleString('es-VE') }}
            </span>
          </div>

          <VAlert
            v-if="testFeedback"
            :type="testFeedback.type"
            variant="tonal"
            density="compact"
          >
            {{ testFeedback.message }}
          </VAlert>

          <VAlert
            v-else-if="integration.last_test_status === 'error' && integration.last_test_error"
            type="error"
            variant="tonal"
            density="compact"
          >
            {{ integration.last_test_error }}
          </VAlert>

          <VRow dense>
            <VCol cols="12">
              <div class="d-flex align-center justify-space-between mb-1">
                <span class="text-body-2 font-weight-semibold">API key de servidor (Places y Routes)</span>
                <span
                  v-if="integration.has_api_key"
                  class="text-caption text-medium-emphasis font-monospace"
                >
                  Guardada: ****{{ integration.api_key_last4 }}
                </span>
              </div>
              <VTextField
                v-model="form.api_key"
                :type="showServerKey ? 'text' : 'password'"
                :placeholder="integration.has_api_key ? 'Dejar vacío para conservar la clave actual' : 'Pegar API Key de Google Cloud'"
                :append-inner-icon="showServerKey ? 'tabler-eye-off' : 'tabler-eye'"
                :error-messages="errors.api_key"
                density="compact"
                variant="outlined"
                hide-details="auto"
                @click:append-inner="showServerKey = !showServerKey"
              />
              <VCheckbox
                v-if="integration.has_api_key"
                v-model="form.clear_api_key"
                label="Eliminar API key de servidor guardada"
                density="compact"
                hide-details
                class="mt-1"
              />
            </VCol>

            <VCol cols="12" class="mt-2">
              <div class="d-flex align-center justify-space-between mb-1">
                <span class="text-body-2 font-weight-semibold">API key de navegador (Maps JS, opcional)</span>
                <span
                  v-if="integration.has_browser_api_key"
                  class="text-caption text-medium-emphasis font-monospace"
                >
                  Guardada: ****{{ integration.browser_api_key_last4 }}
                </span>
              </div>
              <VTextField
                v-model="form.browser_api_key"
                :type="showBrowserKey ? 'text' : 'password'"
                :placeholder="integration.has_browser_api_key ? 'Dejar vacío para conservar la clave actual' : 'Opcional: restringida por HTTP Referrer'"
                :append-inner-icon="showBrowserKey ? 'tabler-eye-off' : 'tabler-eye'"
                :error-messages="errors.browser_api_key"
                density="compact"
                variant="outlined"
                hide-details="auto"
                @click:append-inner="showBrowserKey = !showBrowserKey"
              />
              <VCheckbox
                v-if="integration.has_browser_api_key"
                v-model="form.clear_browser_api_key"
                label="Eliminar API key de navegador guardada"
                density="compact"
                hide-details
                class="mt-1"
              />
            </VCol>

            <VCol cols="12" md="4" class="mt-2">
              <VTextField
                v-model="form.default_country"
                label="País (ISO)"
                placeholder="VE"
                maxlength="2"
                :error-messages="errors.default_country"
                density="compact"
                variant="outlined"
                hide-details="auto"
              />
            </VCol>

            <VCol cols="12" md="8" class="mt-2">
              <VTextField
                v-model="form.default_city"
                label="Ciudad por defecto"
                placeholder="San Cristóbal, Táchira"
                :error-messages="errors.default_city"
                density="compact"
                variant="outlined"
                hide-details="auto"
              />
            </VCol>
          </VRow>

          <div class="pa-3 rounded-lg border text-caption text-medium-emphasis">
            Activa en Google Cloud Console: <strong>Places API (New)</strong>, <strong>Routes API</strong> y <strong>Maps JavaScript API</strong>. Si no separas claves, el mapa usará la API key de servidor como respaldo solo para administradores SaaS.
          </div>
        </div>
      </div>

      <!-- Footer sticky -->
      <div class="d-flex align-center justify-end gap-2 px-5 py-3 border-t flex-shrink-0 bg-surface">
        <VBtn
          variant="text"
          @click="isOpen = false"
        >
          Cancelar
        </VBtn>
        <VBtn
          variant="outlined"
          :loading="isTesting"
          :disabled="isLoading || isSaving"
          prepend-icon="tabler-plug-connected"
          @click="testConnection"
        >
          Probar conexión
        </VBtn>
        <VBtn
          color="primary"
          :loading="isSaving"
          :disabled="isLoading || isTesting"
          @click="saveIntegration"
        >
          Guardar
        </VBtn>
      </div>
    </div>
  </VNavigationDrawer>
</template>

<style scoped>
.tabular-nums {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}
</style>
