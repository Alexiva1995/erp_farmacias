<script setup>
import { ref, reactive, onMounted } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

definePage({
  meta: {
    requiresAuth: true,
  },
})

const isLoading = ref(false)
const isClosing = ref(false)
const forecast = ref(null)

const simulator = reactive({
  revenue_goal_usd: 1000,
  arpu_usd: 30,
  new_from_ads: 0,
  new_from_reps: 0,
  new_organic: 0,
  churn_rate_pct: 0,
  fixed_costs_usd: 0,
})

const closeDialog = ref(false)
const closeForm = reactive({
  period: new Date().toISOString().slice(0, 7),
  fixed_costs_usd: 0,
  notes: '',
})

const formatUsd = (val) => `$${Number(val || 0).toFixed(2)}`

const fetchForecast = async (useSimulator = false) => {
  isLoading.value = true
  try {
    const params = useSimulator ? { ...simulator } : {}
    const { data } = await axios.get('/central/saas/growth/forecast', { params })
    forecast.value = data.data
    if (!useSimulator && forecast.value?.baseline_averages) {
      Object.assign(simulator, {
        revenue_goal_usd: forecast.value.goal.revenue_goal_usd,
        arpu_usd: forecast.value.goal.arpu_usd,
        new_from_ads: forecast.value.baseline_averages.new_from_ads,
        new_from_reps: forecast.value.baseline_averages.new_from_reps,
        new_organic: forecast.value.baseline_averages.new_organic,
        churn_rate_pct: forecast.value.baseline_averages.churn_rate_pct,
      })
    }
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar el Rolling Forecast.')
  } finally {
    isLoading.value = false
  }
}

const submitCloseSnapshot = async () => {
  isClosing.value = true
  try {
    await axios.post('/central/saas/growth/forecast/close-snapshot', closeForm)
    toast.success(`Cierre mensual ${closeForm.period} congelado correctamente.`)
    closeDialog.value = false
    await fetchForecast(false)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo congelar el mes.')
  } finally {
    isClosing.value = false
  }
}

onMounted(() => fetchForecast(false))
</script>

<template>
  <div>
    <VRow class="mb-4 align-center">
      <VCol cols="12" md="7">
        <h1 class="text-h4 font-weight-bold">
          Rolling Forecast Real (Próximos 90 días)
        </h1>
        <p class="text-body-2 text-medium-emphasis mb-0">
          Proyección bottom-up basada en promedios reales de meses cerrados (sin datos inventados).
        </p>
      </VCol>
      <VCol cols="12" md="5" class="d-flex gap-2 justify-md-end">
        <VBtn variant="outlined" to="/saas/growth" prepend-icon="tabler-arrow-left">
          Scorecard
        </VBtn>
        <VBtn color="primary" prepend-icon="tabler-lock" @click="closeDialog = true">
          Congelar Mes
        </VBtn>
      </VCol>
    </VRow>

    <VSkeletonLoader v-if="isLoading" type="card, table" />

    <template v-else-if="forecast">
      <!-- Barra de progreso hacia la meta -->
      <VCard class="mb-4">
        <VCardText>
          <div class="d-flex flex-wrap justify-space-between align-center gap-2 mb-2">
            <div>
              <div class="text-h6 font-weight-bold">
                Meta Mensual: {{ formatUsd(forecast.goal.revenue_goal_usd) }}
                ({{ forecast.goal.target_active_clients }} farmacias activas)
              </div>
              <div class="text-body-2 text-medium-emphasis">
                Actual: {{ formatUsd(forecast.goal.current_mrr_usd) }} ·
                {{ forecast.goal.current_active_clients }} activas ·
                Faltan {{ forecast.goal.missing_clients }} farmacias
              </div>
            </div>
            <VChip color="primary" size="large" variant="tonal">
              {{ forecast.goal.progress_pct }}%
            </VChip>
          </div>
          <VProgressLinear
            :model-value="forecast.goal.progress_pct"
            color="primary"
            height="14"
            rounded
          />
          <div v-if="!forecast.has_closed_history" class="text-caption text-warning mt-2">
            Aún no existen meses cerrados congelados. Usa "Congelar Mes" para alimentar la línea base histórica real.
          </div>
        </VCardText>
      </VCard>

      <!-- Simulador sin sobrescribir datos reales -->
      <VCard class="mb-4">
        <VCardTitle class="text-h6">Simulador de Escenarios (solo lectura, no modifica BD)</VCardTitle>
        <VCardText>
          <VRow>
            <VCol cols="12" sm="6" md="3">
              <VSlider v-model="simulator.new_from_ads" label="Altas Ads / mes" min="0" max="30" step="1" thumb-label />
            </VCol>
            <VCol cols="12" sm="6" md="3">
              <VSlider v-model="simulator.new_from_reps" label="Altas Vendedoras / mes" min="0" max="30" step="1" thumb-label />
            </VCol>
            <VCol cols="12" sm="6" md="3">
              <VSlider v-model="simulator.churn_rate_pct" label="Churn (%)" min="0" max="30" step="0.5" thumb-label />
            </VCol>
            <VCol cols="12" sm="6" md="3">
              <VTextField
                v-model.number="simulator.fixed_costs_usd"
                type="number"
                label="Costos fijos / mes (USD)"
                density="compact"
                hide-details
              />
            </VCol>
          </VRow>
          <div class="d-flex justify-end gap-2 mt-2">
            <VBtn variant="text" @click="fetchForecast(false)">Restablecer reales</VBtn>
            <VBtn color="primary" :loading="isLoading" @click="fetchForecast(true)">Simular</VBtn>
          </div>
        </VCardText>
      </VCard>

      <!-- Proyección 3 meses -->
      <VCard class="mb-4">
        <VCardTitle class="text-h6">Proyección 90 Días</VCardTitle>
        <VCardText>
          <VTable density="comfortable">
            <thead>
              <tr>
                <th>Mes</th>
                <th class="text-center">Activas Inicio</th>
                <th class="text-center">Altas Ads</th>
                <th class="text-center">Altas Vendedoras</th>
                <th class="text-center">Bajas</th>
                <th class="text-center">Activas Fin</th>
                <th class="text-end">MRR Proyectado</th>
                <th class="text-end">Flujo Neto</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="p in forecast.projections" :key="p.period">
                <td class="font-weight-bold">{{ p.period }}</td>
                <td class="text-center">{{ p.active_start }}</td>
                <td class="text-center">{{ p.new_from_ads }}</td>
                <td class="text-center">{{ p.new_from_reps }}</td>
                <td class="text-center text-error">{{ p.churned }}</td>
                <td class="text-center font-weight-bold">{{ p.active_end }}</td>
                <td class="text-end text-primary font-weight-bold">{{ formatUsd(p.projected_mrr_usd) }}</td>
                <td class="text-end">{{ formatUsd(p.projected_net_cashflow_usd) }}</td>
              </tr>
            </tbody>
          </VTable>
        </VCardText>
      </VCard>

      <!-- Histórico de snapshots congelados -->
      <VCard>
        <VCardTitle class="text-h6">Snapshots Mensuales Congelados</VCardTitle>
        <VCardText>
          <VTable density="compact">
            <thead>
              <tr>
                <th>Período</th>
                <th class="text-center">Activas Fin</th>
                <th class="text-end">MRR Real</th>
                <th class="text-end">Ads</th>
                <th class="text-end">Vendedoras</th>
                <th class="text-end">CAC Real</th>
                <th class="text-end">Flujo Neto</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="s in forecast.snapshots" :key="s.id">
                <td class="font-weight-medium">{{ s.period }}</td>
                <td class="text-center">{{ s.active_end }}</td>
                <td class="text-end">{{ formatUsd(s.mrr_real_usd) }}</td>
                <td class="text-end">{{ formatUsd(s.meta_ads_spend_usd) }}</td>
                <td class="text-end">{{ formatUsd(s.reps_cost_usd) }}</td>
                <td class="text-end">{{ formatUsd(s.cac_real_usd) }}</td>
                <td class="text-end font-weight-bold">{{ formatUsd(s.net_cashflow_usd) }}</td>
              </tr>
              <tr v-if="!forecast.snapshots.length">
                <td colspan="7" class="text-center text-medium-emphasis py-4">
                  Sin snapshots congelados todavía.
                </td>
              </tr>
            </tbody>
          </VTable>
        </VCardText>
      </VCard>
    </template>

    <VDialog v-model="closeDialog" max-width="460">
      <VCard>
        <VCardTitle>Congelar Cierre Mensual Real</VCardTitle>
        <VCardText>
          <VTextField v-model="closeForm.period" type="month" label="Período (YYYY-MM)" class="mb-3" />
          <VTextField
            v-model.number="closeForm.fixed_costs_usd"
            type="number"
            label="Costos fijos / servidores (USD)"
            class="mb-3"
          />
          <VTextarea v-model="closeForm.notes" label="Notas del cierre" rows="2" />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="closeDialog = false">Cancelar</VBtn>
          <VBtn color="primary" :loading="isClosing" @click="submitCloseSnapshot">Congelar</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>
