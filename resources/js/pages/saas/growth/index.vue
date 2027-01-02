<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

definePage({
  meta: {
    requiresAuth: true,
  },
})

const isLoadingScorecard = ref(false)
const isLoadingRocks = ref(false)
const isSavingRock = ref(false)
const isSavingTarget = ref(false)

const weekStart = ref('')
const scorecard = reactive({
  week_start: '',
  week_end: '',
  metrics: [],
  meta_ads_conversations: 0,
  whatsapp_leads: 0,
})

const rocks = ref([])
const selectedQuarter = ref('')
const rockDialog = ref(false)
const editingRockId = ref(null)

const rockForm = reactive({
  title: '',
  description: '',
  quarter: getCurrentQuarter(),
  owner_name: '',
  due_date: '',
  status: 'on_track',
  progress_pct: 0,
  notes: '',
})

const targetDialog = ref(false)
const targetForm = reactive({
  metric_key: '',
  label: '',
  target_value: 0,
  warning_value: 0,
  direction: 'higher_is_better',
})

const statusOptions = [
  { title: 'En camino', value: 'on_track' },
  { title: 'En riesgo', value: 'off_track' },
  { title: 'Completada', value: 'done' },
]

function getCurrentQuarter() {
  const now = new Date()
  const q = Math.floor(now.getMonth() / 3) + 1
  return `${now.getFullYear()}-Q${q}`
}

const scorecardSummary = computed(() => {
  const counts = { green: 0, yellow: 0, red: 0 }
  for (const m of scorecard.metrics) {
    if (counts[m.traffic_light] !== undefined) {
      counts[m.traffic_light]++
    }
  }
  return counts
})

const rockAverageProgress = computed(() => {
  if (!rocks.value.length) return 0
  const sum = rocks.value.reduce((acc, r) => acc + Number(r.progress_pct || 0), 0)
  return Math.round(sum / rocks.value.length)
})

const formatMetricValue = (metric) => {
  if (metric.unit === 'pct') return `${Number(metric.actual_value).toFixed(1)}%`
  if (metric.unit === 'usd') return `$${Number(metric.actual_value).toFixed(2)}`
  return String(Math.round(Number(metric.actual_value)))
}

const formatThresholdValue = (value, unit) => {
  if (unit === 'pct') return `${Number(value).toFixed(1)}%`
  if (unit === 'usd') return `$${Number(value).toFixed(2)}`
  return String(Number(value))
}

const fetchScorecard = async () => {
  isLoadingScorecard.value = true
  try {
    const params = weekStart.value ? { week_start: weekStart.value } : {}
    const { data } = await axios.get('/central/saas/growth/scorecard', { params })
    Object.assign(scorecard, data.data)
    if (!weekStart.value) {
      weekStart.value = scorecard.week_start
    }
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar el Scorecard Semanal.')
  } finally {
    isLoadingScorecard.value = false
  }
}

const fetchRocks = async () => {
  isLoadingRocks.value = true
  try {
    const params = selectedQuarter.value ? { quarter: selectedQuarter.value } : {}
    const { data } = await axios.get('/central/saas/growth/rocks', { params })
    rocks.value = data.data || []
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar las rocas trimestrales.')
  } finally {
    isLoadingRocks.value = false
  }
}

const openCreateRock = () => {
  editingRockId.value = null
  Object.assign(rockForm, {
    title: '',
    description: '',
    quarter: getCurrentQuarter(),
    owner_name: '',
    due_date: '',
    status: 'on_track',
    progress_pct: 0,
    notes: '',
  })
  rockDialog.value = true
}

const openEditRock = (rock) => {
  editingRockId.value = rock.id
  Object.assign(rockForm, {
    title: rock.title,
    description: rock.description || '',
    quarter: rock.quarter,
    owner_name: rock.owner_name,
    due_date: rock.due_date,
    status: rock.status,
    progress_pct: Number(rock.progress_pct || 0),
    notes: rock.notes || '',
  })
  rockDialog.value = true
}

const saveRock = async () => {
  isSavingRock.value = true
  try {
    if (editingRockId.value) {
      await axios.put(`/central/saas/growth/rocks/${editingRockId.value}`, rockForm)
      toast.success('Roca trimestral actualizada.')
    } else {
      await axios.post('/central/saas/growth/rocks', rockForm)
      toast.success('Roca trimestral creada.')
    }
    rockDialog.value = false
    await fetchRocks()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo guardar la roca.')
  } finally {
    isSavingRock.value = false
  }
}

const deleteRock = async (rock) => {
  try {
    await axios.delete(`/central/saas/growth/rocks/${rock.id}`)
    toast.success('Roca eliminada.')
    await fetchRocks()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo eliminar la roca.')
  }
}

const openEditTarget = (metric) => {
  Object.assign(targetForm, {
    metric_key: metric.metric_key,
    label: metric.label,
    target_value: Number(metric.target_value),
    warning_value: Number(metric.warning_value),
    direction: metric.direction,
  })
  targetDialog.value = true
}

const saveTarget = async () => {
  isSavingTarget.value = true
  try {
    await axios.put(`/central/saas/growth/scorecard/targets/${targetForm.metric_key}`, {
      label: targetForm.label,
      target_value: targetForm.target_value,
      warning_value: targetForm.warning_value,
      direction: targetForm.direction,
    })
    toast.success('Umbrales de semáforo actualizados.')
    targetDialog.value = false
    await fetchScorecard()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al actualizar la meta.')
  } finally {
    isSavingTarget.value = false
  }
}

onMounted(() => {
  fetchScorecard()
  fetchRocks()
})
</script>

<template>
  <div>
    <VRow class="mb-4 align-center">
      <VCol cols="12" md="7">
        <h1 class="text-h4 font-weight-bold">
          Growth &amp; Control Comercial — Scorecard EOS
        </h1>
        <p class="text-body-2 text-medium-emphasis mb-0">
          Seguimiento semanal (Lunes–Domingo) y rocas trimestrales de 90 días.
        </p>
      </VCol>
      <VCol cols="12" md="5" class="d-flex gap-2 justify-md-end flex-wrap">
        <VBtn variant="outlined" to="/saas/growth/pipeline" prepend-icon="tabler-users-group">
          Pipeline
        </VBtn>
        <VBtn variant="outlined" to="/saas/growth/settlements" prepend-icon="tabler-calculator">
          Liquidación
        </VBtn>
        <VBtn variant="outlined" to="/saas/growth/forecast" prepend-icon="tabler-chart-line">
          Forecast 90d
        </VBtn>
      </VCol>
    </VRow>

    <!-- Resumen de semáforo y rocas -->
    <VRow class="mb-4">
      <VCol cols="12" sm="6" md="3">
        <VCard>
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-caption text-medium-emphasis">Métricas en Verde</div>
              <div class="text-h4 font-weight-bold text-success">{{ scorecardSummary.green }}</div>
            </div>
            <VAvatar color="success" variant="tonal" size="44">
              <VIcon icon="tabler-circle-check" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>
      <VCol cols="12" sm="6" md="3">
        <VCard>
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-caption text-medium-emphasis">En Amarillo</div>
              <div class="text-h4 font-weight-bold text-warning">{{ scorecardSummary.yellow }}</div>
            </div>
            <VAvatar color="warning" variant="tonal" size="44">
              <VIcon icon="tabler-alert-triangle" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>
      <VCol cols="12" sm="6" md="3">
        <VCard>
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-caption text-medium-emphasis">En Rojo</div>
              <div class="text-h4 font-weight-bold text-error">{{ scorecardSummary.red }}</div>
            </div>
            <VAvatar color="error" variant="tonal" size="44">
              <VIcon icon="tabler-alert-circle" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>
      <VCol cols="12" sm="6" md="3">
        <VCard>
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-caption text-medium-emphasis">Progreso Rocas</div>
              <div class="text-h4 font-weight-bold text-primary">{{ rockAverageProgress }}%</div>
            </div>
            <VAvatar color="primary" variant="tonal" size="44">
              <VIcon icon="tabler-target" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- Scorecard Semanal -->
    <VCard class="mb-6">
      <VCardTitle class="d-flex flex-wrap align-center justify-space-between gap-3 py-4">
        <div>
          <span class="text-h6">Scorecard Semanal</span>
          <div class="text-caption text-medium-emphasis">
            Semana: {{ scorecard.week_start }} al {{ scorecard.week_end }}
            (Meta Ads: {{ scorecard.meta_ads_conversations }} | WhatsApp Leads: {{ scorecard.whatsapp_leads }})
          </div>
        </div>
        <div class="d-flex align-center gap-2">
          <VTextField
            v-model="weekStart"
            type="date"
            label="Semana (fecha)"
            density="compact"
            hide-details
            style="max-width: 190px"
          />
          <VBtn color="primary" :loading="isLoadingScorecard" @click="fetchScorecard">
            Actualizar
          </VBtn>
        </div>
      </VCardTitle>
      <VDivider />
      <VCardText>
        <VSkeletonLoader v-if="isLoadingScorecard" type="table" />
        <VTable v-else density="comfortable">
          <thead>
            <tr>
              <th>Métrica</th>
              <th class="text-center">Resultado Real</th>
              <th class="text-center">Meta Verde</th>
              <th class="text-center">Umbral Amarillo</th>
              <th class="text-center">Semáforo</th>
              <th class="text-end">Acción</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="metric in scorecard.metrics" :key="metric.metric_key">
              <td class="font-weight-medium">{{ metric.label }}</td>
              <td class="text-center font-weight-bold">{{ formatMetricValue(metric) }}</td>
              <td class="text-center">{{ formatThresholdValue(metric.target_value, metric.unit) }}</td>
              <td class="text-center">{{ formatThresholdValue(metric.warning_value, metric.unit) }}</td>
              <td class="text-center">
                <VChip :color="metric.traffic_light_color" size="small" variant="tonal">
                  {{ metric.traffic_light_label }}
                </VChip>
              </td>
              <td class="text-end">
                <VBtn
                  size="small"
                  variant="text"
                  icon="tabler-settings"
                  @click="openEditTarget(metric)"
                />
              </td>
            </tr>
            <tr v-if="!scorecard.metrics.length">
              <td colspan="6" class="text-center text-medium-emphasis py-6">
                No hay métricas configuradas en el Scorecard.
              </td>
            </tr>
          </tbody>
        </VTable>
      </VCardText>
    </VCard>

    <!-- Rocas Trimestrales (90 días) -->
    <VCard>
      <VCardTitle class="d-flex flex-wrap align-center justify-space-between gap-3 py-4">
        <span class="text-h6">Rocas de 90 Días (EOS)</span>
        <div class="d-flex align-center gap-2">
          <VTextField
            v-model="selectedQuarter"
            placeholder="Ej: 2026-Q4"
            label="Trimestre"
            density="compact"
            hide-details
            clearable
            style="max-width: 150px"
            @keyup.enter="fetchRocks"
          />
          <VBtn variant="outlined" :loading="isLoadingRocks" @click="fetchRocks">
            Filtrar
          </VBtn>
          <VBtn color="primary" prepend-icon="tabler-plus" @click="openCreateRock">
            Nueva Roca
          </VBtn>
        </div>
      </VCardTitle>
      <VDivider />
      <VCardText>
        <VSkeletonLoader v-if="isLoadingRocks" type="list-item-two-line@3" />
        <VRow v-else-if="rocks.length">
          <VCol v-for="rock in rocks" :key="rock.id" cols="12" md="6">
            <VCard variant="outlined" class="h-100">
              <VCardText>
                <div class="d-flex justify-space-between align-start gap-2 mb-2">
                  <div>
                    <div class="text-subtitle-1 font-weight-bold">{{ rock.title }}</div>
                    <div class="text-caption text-medium-emphasis">
                      {{ rock.owner_name }} · {{ rock.quarter }} · Vence: {{ rock.due_date }}
                    </div>
                  </div>
                  <VChip :color="rock.status_color" size="small" variant="tonal">
                    {{ rock.status_label }}
                  </VChip>
                </div>
                <p v-if="rock.description" class="text-body-2 text-medium-emphasis mb-3">
                  {{ rock.description }}
                </p>
                <div class="d-flex align-center gap-3 mb-2">
                  <VProgressLinear
                    :model-value="rock.progress_pct"
                    :color="rock.status_color"
                    height="8"
                    rounded
                    class="flex-grow-1"
                  />
                  <span class="text-body-2 font-weight-bold">{{ rock.progress_pct }}%</span>
                </div>
                <div class="d-flex justify-end gap-1">
                  <VBtn size="small" variant="text" @click="openEditRock(rock)">
                    Editar
                  </VBtn>
                  <VBtn size="small" variant="text" color="error" @click="deleteRock(rock)">
                    Eliminar
                  </VBtn>
                </div>
              </VCardText>
            </VCard>
          </VCol>
        </VRow>
        <VAlert v-else type="info" variant="tonal">
          No hay rocas registradas todavía. Crea la primera meta trimestral de 90 días.
        </VAlert>
      </VCardText>
    </VCard>

    <!-- Diálogo Roca -->
    <VDialog v-model="rockDialog" max-width="600">
      <VCard>
        <VCardTitle>{{ editingRockId ? 'Editar Roca EOS' : 'Nueva Roca EOS' }}</VCardTitle>
        <VCardText>
          <VRow>
            <VCol cols="12">
              <VTextField v-model="rockForm.title" label="Título de la meta" required />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField v-model="rockForm.owner_name" label="Responsable" required />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField v-model="rockForm.quarter" label="Trimestre (YYYY-Q1..Q4)" required />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField v-model="rockForm.due_date" type="date" label="Fecha límite" required />
            </VCol>
            <VCol cols="12" sm="6">
              <VSelect
                v-model="rockForm.status"
                :items="statusOptions"
                label="Estado"
              />
            </VCol>
            <VCol cols="12">
              <VSlider
                v-model="rockForm.progress_pct"
                label="Progreso (%)"
                min="0"
                max="100"
                step="5"
                thumb-label
              />
            </VCol>
            <VCol cols="12">
              <VTextarea v-model="rockForm.description" label="Descripción / criterio de éxito" rows="2" />
            </VCol>
          </VRow>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="rockDialog = false">Cancelar</VBtn>
          <VBtn color="primary" :loading="isSavingRock" @click="saveRock">Guardar</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- Diálogo Umbral Scorecard -->
    <VDialog v-model="targetDialog" max-width="460">
      <VCard>
        <VCardTitle>Configurar Semáforo</VCardTitle>
        <VCardText>
          <VTextField v-model="targetForm.label" label="Nombre métrica" class="mb-3" />
          <VTextField v-model.number="targetForm.target_value" type="number" label="Meta Verde" class="mb-3" />
          <VTextField v-model.number="targetForm.warning_value" type="number" label="Umbral Amarillo" class="mb-3" />
          <VSelect
            v-model="targetForm.direction"
            :items="[
              { title: 'Mayor es mejor', value: 'higher_is_better' },
              { title: 'Menor es mejor', value: 'lower_is_better' },
            ]"
            label="Regla de evaluación"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="targetDialog = false">Cancelar</VBtn>
          <VBtn color="primary" :loading="isSavingTarget" @click="saveTarget">Guardar</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>
