<script setup>
import { ref, reactive, computed, watch } from 'vue'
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
  <VNavigationDrawer
    v-model="isOpen"
    location="right"
    temporary
    :width="760"
    class="saas-meta-drawer bg-surface"
  >
    <div class="d-flex flex-column h-100">
      <!-- Cabecera fija neutra (sticky top) -->
      <div class="saas-drawer-header pa-4 d-flex align-center justify-space-between bg-surface border-b">
        <div class="d-flex align-center ga-3">
          <VAvatar variant="tonal" size="36" rounded class="saas-avatar-neutral">
            <VIcon icon="tabler-brand-meta" size="20" class="text-medium-emphasis" />
          </VAvatar>
          <div>
            <h2 class="saas-drawer-title text-high-emphasis mb-0">
              Configurar Meta Ads y MCP
            </h2>
            <p class="text-caption text-medium-emphasis mb-0">
              Credenciales encriptadas en base de datos · Modo estrictamente de solo lectura
            </p>
          </div>
        </div>
        <VBtn
          icon="tabler-x"
          variant="text"
          color="default"
          size="small"
          aria-label="Cerrar panel"
          @click="isOpen = false"
        />
      </div>

      <!-- Cuerpo desplazable -->
      <div class="flex-grow-1 overflow-y-auto pa-5">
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
          <div class="pa-3 mb-5 rounded-lg border d-flex flex-wrap align-center justify-space-between ga-2">
            <div class="d-flex align-center ga-2">
              <VIcon icon="tabler-clock-check" size="18" class="text-medium-emphasis" />
              <span class="text-body-2 font-weight-medium text-high-emphasis">Última sincronización:</span>
              <span class="text-body-2 text-medium-emphasis saas-tabular">{{ formattedLastSyncedAt }}</span>
            </div>
            <VChip
              v-if="metaState.last_sync_status"
              size="x-small"
              variant="tonal"
              :color="metaState.last_sync_status === 'ok' ? 'success' : 'error'"
              class="font-weight-medium"
            >
              {{ metaState.last_sync_status === 'ok' ? 'Exitosa' : 'Con error' }}
            </VChip>
          </div>

          <VAlert
            v-if="metaState.last_sync_error"
            type="warning"
            variant="tonal"
            density="compact"
            class="mb-5"
          >
            {{ metaState.last_sync_error }}
          </VAlert>

          <!-- Sección Meta Marketing API -->
          <div class="mb-3">
            <h3 class="saas-section-title text-high-emphasis mb-1">
              Meta Marketing API (solo lectura · <code class="font-monospace">ads_read</code>)
            </h3>
            <p class="text-caption text-medium-emphasis mb-0">
              Extrae gasto, impresiones, clics, reproducciones y conversaciones diarias por anuncio.
            </p>
          </div>

          <div class="pa-3 mb-4 rounded-lg border bg-surface">
            <VSwitch
              v-model="form.meta_ads_enabled"
              color="primary"
              inset
              hide-details
              label="Activar sincronización con Meta Ads"
            />
          </div>

          <VRow class="mb-2">
            <VCol cols="12">
              <VTextField
                v-model="form.name"
                label="Nombre de la conexión"
                placeholder="Cuenta Tova ERP"
                density="compact"
                variant="outlined"
                :error-messages="fieldErrors.name"
              />
            </VCol>
            <VCol cols="12" md="6">
              <VTextField
                v-model="form.ad_account_id"
                label="Ad Account ID"
                placeholder="act_123456789012"
                density="compact"
                variant="outlined"
                class="saas-tabular"
                :error-messages="fieldErrors.ad_account_id"
              />
            </VCol>
            <VCol cols="12" md="6">
              <VTextField
                v-model="form.api_version"
                label="Versión de API"
                placeholder="v21.0"
                density="compact"
                variant="outlined"
                class="saas-tabular"
                :error-messages="fieldErrors.api_version"
              />
            </VCol>

            <VCol cols="12">
              <div class="d-flex align-center justify-space-between mb-1 flex-wrap ga-2">
                <span class="text-caption font-weight-medium text-high-emphasis">System User Token (Meta)</span>
                <VChip
                  v-if="metaState.has_access_token && !form.clear_access_token"
                  size="x-small"
                  color="success"
                  variant="tonal"
                  prepend-icon="tabler-lock"
                  class="font-monospace"
                >
                  Token guardado ••••{{ metaState.access_token_last4 }}
                </VChip>
                <VChip
                  v-else
                  size="x-small"
                  variant="flat"
                  class="saas-chip-neutral"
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

          <VDivider class="my-5" />

          <!-- Sección Meta MCP -->
          <div class="mb-3">
            <h3 class="saas-section-title text-high-emphasis mb-1">
              Servidor Meta MCP (opcional · solo lectura)
            </h3>
            <p class="text-caption text-medium-emphasis mb-0">
              Puente JSON-RPC hacia un servidor MCP externo protegido con lista blanca y validación anti-SSRF.
            </p>
          </div>

          <div class="pa-3 mb-4 rounded-lg border bg-surface">
            <VSwitch
              v-model="form.mcp_enabled"
              color="primary"
              inset
              hide-details
              label="Activar cliente Meta MCP"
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
                <span class="text-caption font-weight-medium text-high-emphasis">Auth Token MCP (Bearer)</span>
                <VChip
                  v-if="metaState.has_mcp_auth_token && !form.clear_mcp_auth_token"
                  size="x-small"
                  color="success"
                  variant="tonal"
                  prepend-icon="tabler-lock"
                  class="font-monospace"
                >
                  Token guardado ••••{{ metaState.mcp_auth_token_last4 }}
                </VChip>
                <VChip
                  v-else
                  size="x-small"
                  variant="flat"
                  class="saas-chip-neutral"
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
            class="mt-5"
          >
            <div class="font-weight-semibold mb-1">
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
      </div>

      <!-- Footer fijo (sticky bottom) -->
      <div class="saas-drawer-footer pa-4 border-t bg-surface d-flex flex-wrap align-center justify-space-between ga-2">
        <VBtn
          variant="outlined"
          color="default"
          rounded="pill"
          height="38"
          prepend-icon="tabler-plug-connected"
          class="text-none saas-neutral-btn"
          :loading="isTesting"
          :disabled="isLoading || isSaving || isTesting"
          @click="testConnection"
        >
          Probar conexión
        </VBtn>

        <div class="d-flex align-center ga-2">
          <VBtn
            variant="text"
            color="default"
            rounded="pill"
            height="38"
            class="text-none"
            :disabled="isSaving"
            @click="isOpen = false"
          >
            Cancelar
          </VBtn>
          <VBtn
            color="primary"
            variant="flat"
            rounded="pill"
            height="38"
            prepend-icon="tabler-device-floppy"
            class="text-none"
            :loading="isSaving"
            :disabled="isLoading || isSaving"
            @click="saveConfig"
          >
            Guardar configuración
          </VBtn>
        </div>
      </div>
    </div>
  </VNavigationDrawer>
</template>

<style scoped>
.saas-meta-drawer {
  max-inline-size: 100vw;
  z-index: 2400 !important;
}

.saas-drawer-header {
  position: sticky;
  inset-block-start: 0;
  z-index: 2;
}

.saas-drawer-footer {
  position: sticky;
  inset-block-end: 0;
  z-index: 2;
}

.saas-drawer-title {
  font-size: 1.0625rem;
  font-weight: 600;
  line-height: 1.3;
}

.saas-section-title {
  font-size: 0.9375rem;
  font-weight: 600;
  line-height: 1.35;
}

.saas-tabular {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.saas-neutral-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
  color: rgb(var(--v-theme-on-surface));
}

.saas-chip-neutral {
  background-color: rgba(var(--v-theme-on-surface), 0.08);
  color: rgba(var(--v-theme-on-surface), 0.85);
}

.saas-avatar-neutral {
  background-color: rgba(var(--v-theme-on-surface), 0.06);
}
</style>
