<script setup>
import { ref, onMounted } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

definePage({
  meta: {
    requiresAuth: true,
  },
})

const isLoading = ref(false)
const sellers = ref([])
const selectedSellerId = ref(null)
const selectedPeriod = ref(new Date().toISOString().slice(0, 7))
const report = ref(null)

const formatUsd = (val) => `$${Number(val || 0).toFixed(2)}`

const fetchSellers = async () => {
  try {
    const { data } = await axios.get('/central/saas/sellers')
    sellers.value = data.data || []
    if (!selectedSellerId.value && sellers.value.length) {
      selectedSellerId.value = sellers.value[0].id
    }
  } catch {
    sellers.value = []
  }
}

const fetchSettlement = async () => {
  if (!selectedSellerId.value) return
  isLoading.value = true
  try {
    const { data } = await axios.get('/central/saas/growth/settlements', {
      params: {
        seller_id: selectedSellerId.value,
        period: selectedPeriod.value,
      },
    })
    report.value = data.data
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al calcular liquidación.')
  } finally {
    isLoading.value = false
  }
}

const exportCsv = () => {
  if (!report.value) return
  const r = report.value
  const lines = [
    ['Reporte Liquidacion', r.seller.name, r.period].join(','),
    [],
    ['Concepto', 'Detalle', 'Base USD', 'Tasa %', 'Comision USD'].join(','),
  ]

  for (const c of r.closings) {
    lines.push(['Cierre 1er mes', c.company_name, c.base_amount_usd, c.rate_pct, c.commission_usd].join(','))
  }
  for (const rec of r.recurring) {
    lines.push(['Recurrente', rec.company_name, rec.base_amount_usd, rec.rate_pct, rec.commission_usd].join(','))
  }
  for (const b of r.milestone_bonuses) {
    lines.push(['Bono hito', `Hito ${b.milestone_number} (${b.min_active_clients} activas)`, 0, 0, b.bonus_usd].join(','))
  }
  lines.push(['Viaticos', `${r.summary.payable_viaticum_days} dias pagables`, r.summary.viaticum_daily_usd, 0, r.summary.viaticum_total_usd].join(','))
  lines.push(['TOTAL A PAGAR', '', '', '', r.summary.grand_total_usd].join(','))

  const blob = new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8;' })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = `liquidacion_${r.seller.code}_${r.period}.csv`
  link.click()
  URL.revokeObjectURL(url)
}

onMounted(async () => {
  await fetchSellers()
  await fetchSettlement()
})
</script>

<template>
  <div>
    <VRow class="mb-4 align-center">
      <VCol cols="12" md="7">
        <h1 class="text-h4 font-weight-bold">
          Liquidación Mensual de Vendedoras
        </h1>
        <p class="text-body-2 text-medium-emphasis mb-0">
          Cierres (100%), recurrente (15% / 20% desde 30 activas), viáticos validados y bonos por hitos.
        </p>
      </VCol>
      <VCol cols="12" md="5" class="d-flex gap-2 justify-md-end">
        <VBtn variant="outlined" to="/saas/growth" prepend-icon="tabler-arrow-left">
          Scorecard
        </VBtn>
        <VBtn
          color="secondary"
          variant="outlined"
          prepend-icon="tabler-download"
          :disabled="!report"
          @click="exportCsv"
        >
          Exportar CSV
        </VBtn>
      </VCol>
    </VRow>

    <VCard class="mb-4">
      <VCardText>
        <VRow class="align-center">
          <VCol cols="12" md="5">
            <VSelect
              v-model="selectedSellerId"
              :items="sellers"
              item-title="name"
              item-value="id"
              label="Vendedora"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol cols="12" sm="6" md="4">
            <VTextField
              v-model="selectedPeriod"
              type="month"
              label="Período"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol cols="12" sm="6" md="3" class="text-md-end">
            <VBtn color="primary" :loading="isLoading" @click="fetchSettlement">
              Calcular Cierre
            </VBtn>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <VSkeletonLoader v-if="isLoading" type="card, table" />

    <template v-else-if="report">
      <VRow class="mb-4">
        <VCol cols="12" sm="6" md="3">
          <VCard>
            <VCardText>
              <div class="text-caption text-medium-emphasis">Total a Liquidar</div>
              <div class="text-h4 font-weight-bold text-primary">{{ formatUsd(report.summary.grand_total_usd) }}</div>
            </VCardText>
          </VCard>
        </VCol>
        <VCol cols="12" sm="6" md="3">
          <VCard>
            <VCardText>
              <div class="text-caption text-medium-emphasis">Cierres ({{ report.summary.closings_count }})</div>
              <div class="text-h5 font-weight-bold">{{ formatUsd(report.summary.closing_total_usd) }}</div>
            </VCardText>
          </VCard>
        </VCol>
        <VCol cols="12" sm="6" md="3">
          <VCard>
            <VCardText>
              <div class="text-caption text-medium-emphasis">
                Recurrente ({{ report.summary.active_clients_count }} activas · {{ report.summary.recurring_rate_pct }}%)
              </div>
              <div class="text-h5 font-weight-bold text-success">{{ formatUsd(report.summary.recurring_total_usd) }}</div>
            </VCardText>
          </VCard>
        </VCol>
        <VCol cols="12" sm="6" md="3">
          <VCard>
            <VCardText>
              <div class="text-caption text-medium-emphasis">
                Viáticos ({{ report.summary.payable_viaticum_days }}/{{ report.summary.max_viaticum_days_cap }} días)
              </div>
              <div class="text-h5 font-weight-bold">{{ formatUsd(report.summary.viaticum_total_usd) }}</div>
              <VChip
                :color="report.summary.viaticum_eligible ? 'success' : 'warning'"
                size="x-small"
                variant="tonal"
                class="mt-1"
              >
                {{ report.summary.viaticum_eligible ? 'Elegible' : 'Requiere ≥1 cierre mes previo' }}
              </VChip>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>

      <VRow>
        <VCol cols="12" md="6">
          <VCard class="mb-4">
            <VCardTitle class="text-h6">Cierres del Mes (1er pago)</VCardTitle>
            <VCardText>
              <VTable density="compact">
                <thead>
                  <tr>
                    <th>Farmacia</th>
                    <th>Fecha</th>
                    <th class="text-end">Comisión</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="c in report.closings" :key="c.subscription_id">
                    <td>{{ c.company_name }}</td>
                    <td>{{ c.paid_at }}</td>
                    <td class="text-end font-weight-bold">{{ formatUsd(c.commission_usd) }}</td>
                  </tr>
                  <tr v-if="!report.closings.length">
                    <td colspan="3" class="text-center text-medium-emphasis py-4">Sin cierres en este período.</td>
                  </tr>
                </tbody>
              </VTable>
            </VCardText>
          </VCard>
        </VCol>

        <VCol cols="12" md="6">
          <VCard class="mb-4">
            <VCardTitle class="text-h6">Jornadas de Ruta (Viáticos)</VCardTitle>
            <VCardText>
              <VTable density="compact">
                <thead>
                  <tr>
                    <th>Fecha</th>
                    <th class="text-center">Visitas con foto</th>
                    <th class="text-end">Válido</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="d in report.route_days" :key="d.route_log_id">
                    <td>{{ d.route_date }}</td>
                    <td class="text-center">{{ d.qualified_visits_count }} / {{ d.required_visits }}</td>
                    <td class="text-end">
                      <VChip :color="d.is_valid_day ? 'success' : 'error'" size="x-small" variant="tonal">
                        {{ d.is_valid_day ? 'Sí' : 'No' }}
                      </VChip>
                    </td>
                  </tr>
                  <tr v-if="!report.route_days.length">
                    <td colspan="3" class="text-center text-medium-emphasis py-4">Sin jornadas registradas.</td>
                  </tr>
                </tbody>
              </VTable>
            </VCardText>
          </VCard>
        </VCol>

        <VCol cols="12">
          <VCard class="mb-4">
            <VCardTitle class="text-h6">Cartera Recurrente Activa vs. Suspendidas por Mora</VCardTitle>
            <VCardText>
              <VTable density="compact">
                <thead>
                  <tr>
                    <th>Farmacia</th>
                    <th class="text-center">Meses consecutivos</th>
                    <th class="text-center">Estado</th>
                    <th class="text-end">Comisión</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="rec in report.recurring" :key="`rec-${rec.subscription_id}`">
                    <td>{{ rec.company_name }}</td>
                    <td class="text-center">{{ rec.consecutive_paid_months }}</td>
                    <td class="text-center">
                      <VChip color="success" size="x-small" variant="tonal">Activa</VChip>
                    </td>
                    <td class="text-end font-weight-bold">{{ formatUsd(rec.commission_usd) }}</td>
                  </tr>
                  <tr v-for="sus in report.suspended_clients" :key="`sus-${sus.subscription_id}`">
                    <td>{{ sus.company_name }}</td>
                    <td class="text-center">{{ sus.consecutive_paid_months }}</td>
                    <td class="text-center">
                      <VChip :color="sus.is_overdue ? 'error' : 'warning'" size="x-small" variant="tonal">
                        {{ sus.reason }}
                      </VChip>
                    </td>
                    <td class="text-end text-medium-emphasis">$0.00</td>
                  </tr>
                  <tr v-if="!report.recurring.length && !report.suspended_clients.length">
                    <td colspan="4" class="text-center text-medium-emphasis py-4">Sin cartera recurrente en este período.</td>
                  </tr>
                </tbody>
              </VTable>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>
    </template>
  </div>
</template>
