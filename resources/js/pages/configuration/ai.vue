<script setup>
import { ref, reactive, computed, onMounted, watch } from 'vue'
import { useRoute } from 'vue-router'
import axios from '@/plugins/axios'

const route = useRoute()

const loading = ref(false)
const saving = ref(false)
const testing = ref(false)
const syncingModels = ref(false)
const clearingCooldowns = ref(false)
const showPrimaryKey = ref(false)
const showBackupKey = ref(false)

const scope = computed(() => (route.query.scope === 'master' ? 'master' : 'current'))

const form = reactive({
  gemini_enabled: true,
  gemini_api_key: '',
  gemini_backup_api_key: '',
  has_api_key: false,
  api_key_masked: null,
  has_backup_api_key: false,
  backup_api_key_masked: null,
  gemini_strategy: 'cost_first',
  gemini_last_tested_at: null,
  gemini_last_status: null,
  connection: '',
})

const models = ref([])

const snackbar = reactive({
  show: false,
  text: '',
  color: 'success',
})

const strategyOptions = [
  {
    title: 'Más económico primero (Recomendado)',
    value: 'cost_first',
    subtitle: 'Usa primero modelos Flash-Lite, luego Flash y por último Pro/frontera',
  },
  {
    title: 'Equilibrado',
    value: 'balanced',
    subtitle: 'Usa primero Flash, luego Flash-Lite y por último Pro/frontera',
  },
  {
    title: 'Máxima calidad primero',
    value: 'quality_first',
    subtitle: 'Usa primero Pro/frontera (Hydrogen/Helium/3.x Pro), luego Flash y Lite',
  },
]

const tierMeta = {
  lite: { label: 'Económico (Lite)', color: 'success' },
  flash: { label: 'Equilibrado (Flash)', color: 'info' },
  pro: { label: 'Alta capacidad (Pro/Frontera)', color: 'warning' },
}

const modelHeaders = [
  { title: 'Orden', key: 'order', sortable: false, width: '96px' },
  { title: 'Modelo', key: 'id', sortable: false },
  { title: 'Nivel', key: 'tier', sortable: false },
  { title: 'Estado', key: 'status', sortable: false },
  { title: 'Uso / 429', key: 'usage', sortable: false },
  { title: 'Activo', key: 'enabled', sortable: false, align: 'center' },
]

const showToast = (text, color = 'success') => {
  snackbar.text = text
  snackbar.color = color
  snackbar.show = true
}

const formatDate = value => {
  if (!value) return '—'
  return new Date(value).toLocaleString('es-VE')
}

const applyConfigData = data => {
  if (!data) return
  form.gemini_enabled = Boolean(data.gemini_enabled)
  form.has_api_key = Boolean(data.has_api_key)
  form.api_key_masked = data.api_key_masked || null
  form.has_backup_api_key = Boolean(data.has_backup_api_key)
  form.backup_api_key_masked = data.backup_api_key_masked || null
  form.gemini_strategy = data.gemini_strategy || 'cost_first'
  form.gemini_last_tested_at = data.gemini_last_tested_at || null
  form.gemini_last_status = data.gemini_last_status || null
  form.connection = data.connection || ''
  form.gemini_api_key = ''
  form.gemini_backup_api_key = ''
  models.value = Array.isArray(data.models) ? data.models : []
}

const fetchConfig = async () => {
  loading.value = true
  try {
    const { data } = await axios.get('/configuration/ai', {
      params: scope.value === 'master' ? { scope: 'master' } : undefined,
    })
    applyConfigData(data?.data)
  } catch (error) {
    showToast(error?.response?.data?.message || 'Error al cargar la configuración de IA.', 'error')
  } finally {
    loading.value = false
  }
}

const saveConfig = async () => {
  if (saving.value) return
  saving.value = true
  try {
    const payload = {
      scope: scope.value,
      gemini_enabled: form.gemini_enabled,
      gemini_strategy: form.gemini_strategy,
      gemini_model_priority: models.value.map(m => m.id),
      gemini_disabled_models: models.value.filter(m => !m.enabled).map(m => m.id),
    }

    if (form.gemini_api_key.trim()) {
      payload.gemini_api_key = form.gemini_api_key.trim()
    }
    if (form.gemini_backup_api_key.trim()) {
      payload.gemini_backup_api_key = form.gemini_backup_api_key.trim()
    }

    const { data } = await axios.post('/configuration/ai', payload)
    applyConfigData(data?.data)
    showToast(data?.message || 'Configuración de IA guardada.')
  } catch (error) {
    showToast(error?.response?.data?.message || 'Error al guardar la configuración de IA.', 'error')
  } finally {
    saving.value = false
  }
}

const syncModels = async () => {
  if (syncingModels.value) return
  syncingModels.value = true
  try {
    const { data } = await axios.post('/configuration/ai/sync-models', { scope: scope.value })
    applyConfigData(data?.data)
    showToast(data?.message || 'Modelos sincronizados correctamente.')
  } catch (error) {
    showToast(error?.response?.data?.message || 'No se pudieron sincronizar los modelos.', 'error')
  } finally {
    syncingModels.value = false
  }
}

const testConnection = async () => {
  if (testing.value) return
  testing.value = true
  try {
    const { data } = await axios.post('/configuration/ai/test', { scope: scope.value })
    showToast(data?.message || 'Conexión exitosa con Gemini.', 'success')
    await fetchConfig()
  } catch (error) {
    showToast(error?.response?.data?.message || 'Falló la prueba de conexión con Gemini.', 'error')
    await fetchConfig()
  } finally {
    testing.value = false
  }
}

const clearCooldowns = async () => {
  if (clearingCooldowns.value) return
  clearingCooldowns.value = true
  try {
    const { data } = await axios.post('/configuration/ai/clear-cooldowns', { scope: scope.value })
    showToast(data?.message || 'Bloqueos temporales de cuota liberados.')
    await fetchConfig()
  } catch (error) {
    showToast(error?.response?.data?.message || 'No se pudieron liberar los bloqueos.', 'error')
  } finally {
    clearingCooldowns.value = false
  }
}

const moveModel = (index, direction) => {
  const target = index + direction
  if (target < 0 || target >= models.value.length) return
  const updated = [...models.value]
  const temp = updated[index]
  updated[index] = updated[target]
  updated[target] = temp
  models.value = updated
}

watch(scope, () => {
  fetchConfig()
})

onMounted(() => {
  fetchConfig()
})
</script>

<template>
  <div>
    <v-card>
      <v-card-title class="d-flex align-center justify-space-between flex-wrap ga-3">
        <div>
          <h1 class="text-h5 font-weight-bold">
            Inteligencia Artificial (Google Gemini)
          </h1>
          <div class="text-body-2 text-medium-emphasis">
            Configuración exclusiva en base de datos (sin usar archivo .env) con descubrimiento dinámico de modelos y rotación automática por cuota.
          </div>
        </div>
        <v-chip
          v-if="form.connection"
          color="primary"
          variant="tonal"
          size="small"
        >
          BD: {{ form.connection }}
        </v-chip>
      </v-card-title>

      <v-card-text>
        <v-skeleton-loader
          v-if="loading && !form.connection"
          type="article, table"
        />

        <div
          v-else
          class="d-flex flex-column ga-5"
        >
          <v-row>
            <v-col
              cols="12"
              md="4"
            >
              <v-switch
                v-model="form.gemini_enabled"
                color="primary"
                label="Habilitar Gemini para este entorno"
                hide-details
              />
            </v-col>
            <v-col
              cols="12"
              md="8"
              class="d-flex align-center justify-end flex-wrap ga-2"
            >
              <v-btn
                variant="outlined"
                color="secondary"
                prepend-icon="tabler-refresh"
                :loading="syncingModels"
                :disabled="!form.has_api_key && !form.has_backup_api_key"
                @click="syncModels"
              >
                Sincronizar modelos
              </v-btn>
              <v-btn
                variant="outlined"
                color="warning"
                prepend-icon="tabler-lock-open"
                :loading="clearingCooldowns"
                :disabled="!form.has_api_key && !form.has_backup_api_key"
                @click="clearCooldowns"
              >
                Limpiar bloqueos 429
              </v-btn>
              <v-btn
                variant="outlined"
                color="info"
                prepend-icon="tabler-plug-connected"
                :loading="testing"
                :disabled="!form.has_api_key && !form.has_backup_api_key"
                @click="testConnection"
              >
                Probar conexión
              </v-btn>
            </v-col>
          </v-row>

          <v-row>
            <v-col
              cols="12"
              md="6"
            >
              <v-text-field
                v-model="form.gemini_api_key"
                :type="showPrimaryKey ? 'text' : 'password'"
                label="API Key Principal de Gemini"
                :placeholder="form.has_api_key ? `${form.api_key_masked} (dejar en blanco para conservar)` : 'AIzaSy...'"
                :append-inner-icon="showPrimaryKey ? 'tabler-eye-off' : 'tabler-eye'"
                density="compact"
                variant="outlined"
                hint="Guardada cifrada en general_settings. Nunca se lee de .env."
                persistent-hint
                @click:append-inner="showPrimaryKey = !showPrimaryKey"
              />
            </v-col>

            <v-col
              cols="12"
              md="6"
            >
              <v-text-field
                v-model="form.gemini_backup_api_key"
                :type="showBackupKey ? 'text' : 'password'"
                label="API Key de Respaldo (Opcional)"
                :placeholder="form.has_backup_api_key ? `${form.backup_api_key_masked} (dejar en blanco para conservar)` : 'Se usa si la principal agota cuota'"
                :append-inner-icon="showBackupKey ? 'tabler-eye-off' : 'tabler-eye'"
                density="compact"
                variant="outlined"
                hint="Opcional: se utiliza automáticamente cuando todos los modelos de la principal están en 429."
                persistent-hint
                @click:append-inner="showBackupKey = !showBackupKey"
              />
            </v-col>

            <v-col
              cols="12"
              md="6"
            >
              <v-select
                v-model="form.gemini_strategy"
                :items="strategyOptions"
                item-title="title"
                item-value="value"
                label="Estrategia automática de modelos"
                density="compact"
                variant="outlined"
                hide-details
              />
            </v-col>

            <v-col
              cols="12"
              md="6"
              class="d-flex align-center"
            >
              <v-alert
                v-if="form.gemini_last_status"
                :type="form.gemini_last_status.startsWith('OK') ? 'success' : 'warning'"
                variant="tonal"
                density="compact"
                class="w-100"
              >
                <strong>Última prueba ({{ formatDate(form.gemini_last_tested_at) }}):</strong>
                {{ form.gemini_last_status }}
              </v-alert>
            </v-col>
          </v-row>

          <div class="d-flex justify-end">
            <v-btn
              color="primary"
              :loading="saving"
              :disabled="saving"
              prepend-icon="tabler-device-floppy"
              @click="saveConfig"
            >
              Guardar configuración
            </v-btn>
          </div>

          <v-divider />

          <div>
            <h2 class="text-subtitle-1 font-weight-bold mb-2">
              Modelos descubiertos en esta cuenta ({{ models.length }})
            </h2>
            <div class="text-body-2 text-medium-emphasis mb-3">
              El sistema consulta directamente a Google Gemini (familias 2.5, 3.x, Hydrogen, Helium, etc.) y salta automáticamente al siguiente modelo si uno agota cuota (HTTP 429) o falla (503/404).
            </div>

            <v-data-table
              :headers="modelHeaders"
              :items="models"
              item-value="id"
              :items-per-page="-1"
              hide-default-footer
              no-data-text="Guarda una API Key válida y pulsa 'Sincronizar modelos' para ver todos los modelos disponibles."
            >
              <template #item.order="{ index }">
                <div class="d-flex align-center ga-1">
                  <v-btn
                    icon="tabler-arrow-up"
                    size="x-small"
                    variant="text"
                    :disabled="index === 0"
                    @click="moveModel(index, -1)"
                  />
                  <v-btn
                    icon="tabler-arrow-down"
                    size="x-small"
                    variant="text"
                    :disabled="index === models.length - 1"
                    @click="moveModel(index, 1)"
                  />
                </div>
              </template>

              <template #item.id="{ item }">
                <div class="font-weight-medium">
                  {{ item.id }}
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ item.display_name }}
                </div>
              </template>

              <template #item.tier="{ item }">
                <v-chip
                  size="small"
                  variant="tonal"
                  :color="tierMeta[item.tier]?.color || 'default'"
                >
                  {{ tierMeta[item.tier]?.label || item.tier }}
                </v-chip>
              </template>

              <template #item.status="{ item }">
                <v-chip
                  size="small"
                  variant="tonal"
                  :color="item.status === 'cooldown' ? 'error' : 'success'"
                >
                  {{ item.status === 'cooldown' ? 'En cooldown' : 'Disponible' }}
                </v-chip>
                <div
                  v-if="item.cooldown_until"
                  class="text-caption text-medium-emphasis mt-1"
                >
                  Hasta: {{ formatDate(item.cooldown_until) }}
                </div>
              </template>

              <template #item.usage="{ item }">
                <div class="text-caption">
                  OK: {{ item.successes }} / {{ item.requests }} · 429: {{ item.quota_errors }}
                </div>
                <div
                  v-if="item.last_used_at"
                  class="text-caption text-medium-emphasis"
                >
                  {{ formatDate(item.last_used_at) }}
                </div>
              </template>

              <template #item.enabled="{ item }">
                <v-switch
                  v-model="item.enabled"
                  color="primary"
                  density="compact"
                  hide-details
                  class="d-inline-flex"
                />
              </template>
            </v-data-table>
          </div>
        </div>
      </v-card-text>
    </v-card>

    <v-snackbar
      v-model="snackbar.show"
      :color="snackbar.color"
      timeout="4500"
    >
      {{ snackbar.text }}
    </v-snackbar>
  </div>
</template>
