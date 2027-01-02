<script setup>
import { ref, reactive, computed, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    required: true,
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isLoading = ref(false)
const isSaving = ref(false)
const isTesting = ref(false)
const showAccessToken = ref(false)
const showMcpAuthToken = ref(false)

const form = reactive({
  name: 'Cuenta Tova ERP',
  meta_ads_enabled: false,
  ad_account_id: '',
  api_version: 'v21.0',
  access_token: '',
  clear_access_token: false,
  mcp_enabled: false,
  mcp_server_url: '',
  mcp_auth_token: '',
  clear_mcp_auth_token: false,
})

const metaState = reactive({
  has_access_token: false,
  access_token_last4: null,
  has_mcp_auth_token: false,
  mcp_auth_token_last4: null,
  last_synced_at: null,
  last_sync_status: null,
  last_sync_error: null,
})

const fieldErrors = reactive({})
const testResult = ref(null)
const generalError = ref('')

const isOpen = computed({
  get: () => props.modelValue,
  set: (value) => emit('update:modelValue', value),
})

const formattedLastSyncedAt = computed(() => {
  if (!metaState.last_synced_at) return 'Sin sincronizaciones registradas'
  const date = new Date(metaState.last_synced_at)
  if (Number.isNaN(date.getTime())) return metaState.last_synced_at

  return date.toLocaleString('es-VE', {
    dateStyle: 'medium',
    timeStyle: 'short',
  })
})

const clearErrors = () => {
  generalError.value = ''
  Object.keys(fieldErrors).forEach(key => {
    delete fieldErrors[key]
  })
}

const applyServerData = (payload) => {
  form.name = payload.name || 'Cuenta Tova ERP'
  form.meta_ads_enabled = Boolean(payload.meta_ads_enabled)
  form.ad_account_id = payload.ad_account_id || ''
  form.api_version = payload.api_version || 'v21.0'
  form.access_token = ''
  form.clear_access_token = false
  form.mcp_enabled = Boolean(payload.mcp_enabled)
  form.mcp_server_url = payload.mcp_server_url || ''
  form.mcp_auth_token = ''
  form.clear_mcp_auth_token = false

  metaState.has_access_token = Boolean(payload.has_access_token)
  metaState.access_token_last4 = payload.access_token_last4 || null
  metaState.has_mcp_auth_token = Boolean(payload.has_mcp_auth_token)
  metaState.mcp_auth_token_last4 = payload.mcp_auth_token_last4 || null
  metaState.last_synced_at = payload.last_synced_at || null
  metaState.last_sync_status = payload.last_sync_status || null
  metaState.last_sync_error = payload.last_sync_error || null
}

const fetchConfig = async () => {
  isLoading.value = true
  clearErrors()
  testResult.value = null

  try {
    const { data } = await axios.get('/central/saas/growth/meta-integration')
    if (data?.data) {
      applyServerData(data.data)
    }
  } catch (error) {
    generalError.value = error?.response?.data?.message || 'No se pudo cargar la configuración de Meta Ads y MCP.'
    toast.error(generalError.value)
  } finally {
    isLoading.value = false
  }
}

const saveConfig = async () => {
  isSaving.value = true
  clearErrors()

  try {
    const payload = {
      name: form.name,
      meta_ads_enabled: form.meta_ads_enabled,
      ad_account_id: form.ad_account_id || null,
      api_version: form.api_version || 'v21.0',
      access_token: form.access_token || null,
      clear_access_token: form.clear_access_token,
      mcp_enabled: form.mcp_enabled,
      mcp_server_url: form.mcp_server_url || null,
      mcp_auth_token: form.mcp_auth_token || null,
      clear_mcp_auth_token: form.clear_mcp_auth_token,
    }

    const { data } = await axios.put('/central/saas/growth/meta-integration', payload)
    if (data?.data) {
      applyServerData(data.data)
    }
    toast.success(data?.message || 'Configuración guardada correctamente.')
    emit('saved')
  } catch (error) {
    const status = error?.response?.status
    const responseData = error?.response?.data

    if (status === 422 && responseData?.errors) {
      Object.entries(responseData.errors).forEach(([key, messages]) => {
        fieldErrors[key] = Array.isArray(messages) ? messages[0] : String(messages)
      })
    }

    generalError.value = responseData?.message || 'No se pudo guardar la configuración.'
    toast.error(generalError.value)
  } finally {
    isSaving.value = false
  }
}

const testConnection = async () => {
  isTesting.value = true
  testResult.value = null
  generalError.value = ''

  try {
    const { data } = await axios.post('/central/saas/growth/meta-integration/test')
    testResult.value = data?.data || { ok: true, message: data?.message }
    toast.success(data?.message || 'Conexión verificada correctamente.')
  } catch (error) {
    const responseData = error?.response?.data
    testResult.value = responseData?.data || {
      ok: false,
      message: responseData?.message || 'No se pudo verificar la conexión.',
    }
    toast.error(testResult.value.message)
  } finally {
    isTesting.value = false
  }
}

watch(
  () => props.modelValue,
  (opened) => {
    if (opened) {
      showAccessToken.value = false
      showMcpAuthToken.value = false
      fetchConfig()
    }
  },
)
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="760"
    scrollable
  >
    <VCard class="bg-surface rounded-lg">
      <VCardTitle class="pa-4 d-flex align-center justify-space-between">
        <div class="d-flex align-center ga-2">
          <VIcon icon="tabler-brand-meta" color="primary" size="22" />
          <div>
            <div class="text-subtitle-1 font-weight-bold">
              Configurar Meta Ads &amp; MCP
            </div>
            <div class="text-caption text-medium-emphasis">
              Credenciales encriptadas en base de datos · Modo estrictamente de solo lectura
            </div>
          </div>
        </div>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          @click="isOpen = false"
        />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4">
        <VAlert
          v-if="generalError"
          type="error"
          variant="tonal"
          density="compact"
          class="mb-4"
          closable
          @click:close="generalError = ''"
        >
          {{ generalError }}
        </VAlert>

        <div v-if="isLoading">
          <VSkeletonLoader type="article, article" />
        </div>

        <VForm v-else @submit.prevent="saveConfig">
          <!-- Estado del último sync -->
          <VCard variant="outlined" class="pa-3 mb-4 rounded-lg">
            <div class="d-flex flex-wrap align-center justify-space-between ga-2">
              <div class="d-flex align-center ga-2">
                <VIcon icon="tabler-clock-check" size="18" color="primary" />
                <span class="text-body-2 font-weight-medium">Última sincronización:</span>
                <span class="text-body-2 text-medium-emphasis">{{ formattedLastSyncedAt }}</span>
              </div>
              <VChip
                v-if="metaState.last_sync_status"
                size="x-small"
                variant="tonal"
                :color="metaState.last_sync_status === 'ok' ? 'success' : 'error'"
              >
                {{ metaState.last_sync_status === 'ok' ? 'Exitosa' : 'Con error' }}
              </VChip>
            </div>
            <VAlert
              v-if="metaState.last_sync_error"
              type="warning"
              variant="tonal"
              density="compact"
              class="mt-2"
            >
              {{ metaState.last_sync_error }}
            </VAlert>
          </VCard>

          <!-- Sección Meta Marketing API -->
          <div class="d-flex align-center justify-space-between mb-2">
            <div>
              <div class="text-subtitle-2 font-weight-bold">
                1. Meta Marketing API (Solo lectura · <code>ads_read</code>)
              </div>
              <div class="text-caption text-medium-emphasis">
                Extrae gasto, impresiones, clics, reproducciones y conversaciones diarias por anuncio.
              </div>
            </div>
            <VSwitch
              v-model="form.meta_ads_enabled"
              color="primary"
              inset
              hide-details
              label="Activar Meta Ads"
            />
          </div>

          <VRow class="mb-2">
            <VCol cols="12" md="5">
              <VTextField
                v-model="form.name"
                label="Nombre de la conexión"
                placeholder="Cuenta Tova ERP"
                density="compact"
                variant="outlined"
                :error-messages="fieldErrors.name"
              />
            </VCol>
            <VCol cols="12" md="5">
              <VTextField
                v-model="form.ad_account_id"
                label="Ad Account ID"
                placeholder="act_123456789012"
                density="compact"
                variant="outlined"
                :error-messages="fieldErrors.ad_account_id"
              />
            </VCol>
            <VCol cols="12" md="2">
              <VTextField
                v-model="form.api_version"
                label="API"
                placeholder="v21.0"
                density="compact"
                variant="outlined"
                :error-messages="fieldErrors.api_version"
              />
            </VCol>

            <VCol cols="12">
              <div class="d-flex align-center justify-space-between mb-1 flex-wrap ga-2">
                <span class="text-caption font-weight-medium">System User Token (Meta)</span>
                <VChip
                  v-if="metaState.has_access_token && !form.clear_access_token"
                  size="x-small"
                  color="success"
                  variant="tonal"
                  prepend-icon="tabler-lock"
                >
                  Token guardado ••••{{ metaState.access_token_last4 }}
                </VChip>
                <VChip
                  v-else
                  size="x-small"
                  color="secondary"
                  variant="tonal"
                >
                  Sin token guardado
                </VChip>
              </div>
              <VTextField
                v-model="form.access_token"
                :type="showAccessToken ? 'text' : 'password'"
                :placeholder="metaState.has_access_token ? 'Dejar vacío para conservar el token actual' : 'EAAB...'"
                density="compact"
                variant="outlined"
                autocomplete="new-password"
                :disabled="form.clear_access_token"
                :append-inner-icon="showAccessToken ? 'tabler-eye-off' : 'tabler-eye'"
                :error-messages="fieldErrors.access_token"
                @click:append-inner="showAccessToken = !showAccessToken"
              />
              <VCheckbox
                v-if="metaState.has_access_token"
                v-model="form.clear_access_token"
                label="Eliminar System User Token guardado al guardar"
                density="compact"
                hide-details
                color="error"
              />
            </VCol>
          </VRow>

          <VDivider class="my-4" />

          <!-- Sección Meta MCP -->
          <div class="d-flex align-center justify-space-between mb-2">
            <div>
              <div class="text-subtitle-2 font-weight-bold">
                2. Servidor Meta MCP (Opcional · Solo lectura)
              </div>
              <div class="text-caption text-medium-emphasis">
                Puente JSON-RPC hacia un servidor MCP externo protegido con lista blanca y validación anti-SSRF.
              </div>
            </div>
            <VSwitch
              v-model="form.mcp_enabled"
              color="primary"
              inset
              hide-details
              label="Activar Meta MCP"
            />
          </div>

          <VRow>
            <VCol cols="12">
              <VTextField
                v-model="form.mcp_server_url"
                label="URL del servidor MCP"
                placeholder="https://mcp.tudominio.com/meta"
                hint="Debe usar HTTPS y un host público válido (bloquea localhost e IPs privadas por seguridad anti-SSRF)."
                persistent-hint
                density="compact"
                variant="outlined"
                :error-messages="fieldErrors.mcp_server_url"
              />
            </VCol>

            <VCol cols="12">
              <div class="d-flex align-center justify-space-between mb-1 flex-wrap ga-2">
                <span class="text-caption font-weight-medium">Auth Token MCP (Bearer)</span>
                <VChip
                  v-if="metaState.has_mcp_auth_token && !form.clear_mcp_auth_token"
                  size="x-small"
                  color="success"
                  variant="tonal"
                  prepend-icon="tabler-lock"
                >
                  Token guardado ••••{{ metaState.mcp_auth_token_last4 }}
                </VChip>
                <VChip
                  v-else
                  size="x-small"
                  color="secondary"
                  variant="tonal"
                >
                  Sin token guardado
                </VChip>
              </div>
              <VTextField
                v-model="form.mcp_auth_token"
                :type="showMcpAuthToken ? 'text' : 'password'"
                :placeholder="metaState.has_mcp_auth_token ? 'Dejar vacío para conservar el token MCP actual' : 'Token Bearer opcional'"
                density="compact"
                variant="outlined"
                autocomplete="new-password"
                :disabled="form.clear_mcp_auth_token"
                :append-inner-icon="showMcpAuthToken ? 'tabler-eye-off' : 'tabler-eye'"
                :error-messages="fieldErrors.mcp_auth_token"
                @click:append-inner="showMcpAuthToken = !showMcpAuthToken"
              />
              <VCheckbox
                v-if="metaState.has_mcp_auth_token"
                v-model="form.clear_mcp_auth_token"
                label="Eliminar Auth Token MCP guardado al guardar"
                density="compact"
                hide-details
                color="error"
              />
            </VCol>
          </VRow>

          <!-- Resultado de la prueba de conexión -->
          <VAlert
            v-if="testResult"
            :type="testResult.ok ? 'success' : 'error'"
            variant="tonal"
            density="compact"
            class="mt-4"
          >
            <div class="font-weight-bold mb-1">
              {{ testResult.message }}
            </div>
            <div v-if="testResult.meta_ads" class="text-caption">
              <strong>Meta Ads:</strong>
              <span v-if="testResult.meta_ads.ok">
                Cuenta <strong>{{ testResult.meta_ads.account_name || testResult.meta_ads.account_id }}</strong>
                <span v-if="testResult.meta_ads.currency"> · Moneda: <strong>{{ testResult.meta_ads.currency }}</strong></span>
              </span>
              <span v-else>{{ testResult.meta_ads.message }}</span>
            </div>
            <div v-if="testResult.mcp" class="text-caption mt-1">
              <strong>Meta MCP:</strong>
              <span>{{ testResult.mcp.message }}</span>
              <span v-if="testResult.mcp.tools_count !== null && testResult.mcp.tools_count !== undefined">
                ({{ testResult.mcp.tools_count }} herramientas disponibles)
              </span>
            </div>
          </VAlert>
        </VForm>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 d-flex flex-wrap justify-space-between ga-2">
        <VBtn
          variant="outlined"
          color="info"
          prepend-icon="tabler-plug-connected"
          class="text-none"
          :loading="isTesting"
          :disabled="isLoading || isSaving || isTesting"
          @click="testConnection"
        >
          Probar conexión
        </VBtn>

        <div class="d-flex align-center ga-2">
          <VBtn
            variant="text"
            color="secondary"
            class="text-none"
            :disabled="isSaving"
            @click="isOpen = false"
          >
            Cerrar
          </VBtn>
          <VBtn
            color="primary"
            variant="flat"
            prepend-icon="tabler-device-floppy"
            class="text-none"
            :loading="isSaving"
            :disabled="isLoading || isSaving"
            @click="saveConfig"
          >
            Guardar configuración
          </VBtn>
        </div>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
