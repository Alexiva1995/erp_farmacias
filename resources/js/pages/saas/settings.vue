<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'
import { useBrandingStore } from '@/stores/useBrandingStore'
import SaasGlobalSettingsPanel from '@/components/saas/SaasGlobalSettingsPanel.vue'
import SaasPlanFormDialog from '@/components/saas/SaasPlanFormDialog.vue'
import {
  BILLING_CYCLE_OPTIONS,
  formatPlanLabel,
  normalizeQueryString,
} from '@/composables/useSaasHelpers'

definePage({
  meta: {
    requiresAuth: true,
  },
})

const route = useRoute()
const router = useRouter()
const brandingStore = useBrandingStore()

const isMasterContext = computed(() => Boolean(brandingStore.isMaster))
const isRestrictedTenant = computed(() => Boolean(brandingStore.settings.is_tenant) && !isMasterContext.value)

const saasPlans = ref([])
const isLoadingPlans = ref(false)
const planStatusFilter = ref('all')

// Diálogo exclusivo de planes SaaS
const isPlanDialogOpen = ref(false)
const editingPlanTarget = ref(null)

const planStatusOptions = [
  { title: 'Todos los planes', value: 'all' },
  { title: 'Solo activos', value: 'active' },
  { title: 'Solo inactivos', value: 'inactive' },
]

const filteredPlans = computed(() => {
  if (planStatusFilter.value === 'active') {
    return saasPlans.value.filter(p => Boolean(p.is_active))
  }
  if (planStatusFilter.value === 'inactive') {
    return saasPlans.value.filter(p => !p.is_active)
  }
  return saasPlans.value
})

const hydrateFromQuery = () => {
  const statusParam = normalizeQueryString(route.query.status, 'all')
  planStatusFilter.value = ['all', 'active', 'inactive'].includes(statusParam) ? statusParam : 'all'
}

const syncToQuery = () => {
  const nextQuery = {}
  if (planStatusFilter.value && planStatusFilter.value !== 'all') {
    nextQuery.status = planStatusFilter.value
  }
  router.replace({ query: nextQuery }).catch(() => {})
}

const fetchPlans = async () => {
  isLoadingPlans.value = true
  try {
    const { data } = await axios.get('/central/saas/plans')
    saasPlans.value = Array.isArray(data?.data) ? data.data : []
  } catch (error) {
    console.error('Error cargando planes SaaS:', error)
    toast.error(error?.response?.data?.message || 'Error al cargar el catálogo de planes SaaS')
  } finally {
    isLoadingPlans.value = false
  }
}

const openCreatePlanDialog = () => {
  editingPlanTarget.value = null
  isPlanDialogOpen.value = true
}

const openEditPlanDialog = (plan) => {
  editingPlanTarget.value = plan
  isPlanDialogOpen.value = true
}

const handleDeletePlan = async (plan) => {
  const confirmed = await confirmDialog({
    title: `¿Eliminar "${plan.name}"?`,
    text: 'Las suscripciones existentes conservarán su tarifa acordada.',
    icon: 'warning',
    confirmButtonText: 'Sí, eliminar',
    cancelButtonText: 'Cancelar',
  })
  if (!confirmed) return

  try {
    await axios.delete(`/central/saas/plans/${plan.id}`)
    toast.success('Plan eliminado')
    await fetchPlans()
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al eliminar el plan')
  }
}

watch(planStatusFilter, () => {
  syncToQuery()
})

watch(
  () => route.query.status,
  () => {
    hydrateFromQuery()
  },
)

onMounted(() => {
  if (isRestrictedTenant.value) return
  hydrateFromQuery()
  fetchPlans()
})
</script>

<template>
  <div v-if="isRestrictedTenant">
    <VAlert
      type="warning"
      variant="tonal"
      class="mb-6"
      title="Módulo Exclusivo de la Consola Central"
    >
      Los planes y la configuración global SaaS solo están habilitados desde el dominio principal del sistema.
    </VAlert>
  </div>

  <div v-else>
    <!-- Encabezado principal -->
    <div class="d-flex flex-column flex-md-row align-stretch align-md-center justify-space-between mb-5 ga-3">
      <div class="d-flex align-center ga-2 flex-wrap">
        <h1 class="text-h5 font-weight-bold text-high-emphasis mb-0">
          Planes y Configuración
        </h1>
        <VChip
          size="x-small"
          color="primary"
          variant="tonal"
          class="font-weight-medium"
        >
          {{ saasPlans.length }} planes
        </VChip>
      </div>

      <div class="d-flex align-center flex-wrap ga-2 justify-start justify-md-end">
        <VBtn
          color="primary"
          variant="flat"
          prepend-icon="tabler-plus"
          class="font-weight-medium text-none"
          @click="openCreatePlanDialog"
        >
          Nuevo Plan SaaS
        </VBtn>
      </div>
    </div>

    <VCard class="rounded-lg border shadow-sm overflow-hidden">
      <VCardText class="pa-5">
        <div class="d-flex flex-column flex-sm-row align-stretch align-sm-center justify-space-between ga-3 mb-4">
          <div>
            <h2 class="text-h6 font-weight-bold mb-0">
              Catálogo Comercial de Planes y Licencias
            </h2>
            <p class="text-caption text-medium-emphasis mb-0">
              Define las tarifas recurrentes, días de gracia y beneficios por nivel de licencia (1 tenant = 1 sede).
            </p>
          </div>

          <div class="saas-plan-filter-select">
            <VSelect
              v-model="planStatusFilter"
              :items="planStatusOptions"
              density="compact"
              variant="outlined"
              hide-details
            />
          </div>
        </div>

        <VRow v-if="isLoadingPlans">
          <VCol v-for="n in 3" :key="n" cols="12" md="4">
            <VSkeletonLoader type="card, actions" />
          </VCol>
        </VRow>

        <div
          v-else-if="filteredPlans.length === 0"
          class="pa-8 text-center d-flex flex-column align-center border rounded-lg"
        >
          <VAvatar color="primary" variant="tonal" size="48" class="mb-3">
            <VIcon icon="tabler-tags" size="26" />
          </VAvatar>
          <div class="text-subtitle-2 font-weight-bold text-high-emphasis mb-1">
            No se encontraron planes SaaS
          </div>
          <p class="text-caption text-medium-emphasis mb-4">
            Ajusta el filtro de estado o crea un nuevo plan comercial.
          </p>
          <VBtn
            color="primary"
            variant="flat"
            size="small"
            prepend-icon="tabler-plus"
            @click="openCreatePlanDialog"
          >
            Nuevo Plan SaaS
          </VBtn>
        </div>

        <VRow v-else>
          <VCol
            v-for="plan in filteredPlans"
            :key="plan.id"
            cols="12"
            md="4"
          >
            <VCard variant="outlined" class="pa-5 rounded-lg h-100 d-flex flex-column justify-space-between bg-surface">
              <div>
                <div class="d-flex align-center justify-space-between mb-2">
                  <VChip size="small" color="primary" variant="tonal" class="font-weight-bold">
                    {{ plan.commercial_name || formatPlanLabel(plan.code) }}
                  </VChip>
                  <VChip
                    size="x-small"
                    :color="plan.is_active ? 'success' : 'secondary'"
                    variant="tonal"
                  >
                    {{ plan.is_active ? 'Activo' : 'Inactivo' }}
                  </VChip>
                </div>

                <div class="text-h6 font-weight-bold text-high-emphasis">
                  {{ formatPlanLabel(plan.name || plan.code) }}
                </div>

                <div class="text-h3 font-weight-black text-primary my-3">
                  ${{ Number(plan.price_usd).toFixed(2) }}
                  <span class="text-body-2 text-medium-emphasis font-weight-regular">
                    USD / {{ plan.billing_cycle_label }}
                  </span>
                </div>

                <p class="text-body-2 text-medium-emphasis mb-3">
                  {{ plan.description }}
                </p>

                <VDivider class="my-3" />

                <div class="d-flex flex-column ga-1 text-body-2 mb-3">
                  <div>
                    <VIcon icon="tabler-building-store" size="16" color="primary" class="me-2" />
                    Hasta <strong>{{ plan.max_branches }}</strong> {{ Number(plan.max_branches) === 1 ? 'sede' : 'sedes' }}
                    <span v-if="plan.subscriptions_count !== undefined" class="text-medium-emphasis">
                      · {{ plan.subscriptions_count }} {{ Number(plan.subscriptions_count) === 1 ? 'cliente' : 'clientes' }}
                    </span>
                  </div>
                  <div>
                    <VIcon icon="tabler-clock" size="16" color="primary" class="me-2" />
                    Prueba: <strong>{{ plan.trial_days }}d</strong> · Gracia antes de corte: <strong>{{ plan.grace_days }}d</strong>
                  </div>
                  <div v-if="Number(plan.setup_fee_usd) > 0">
                    <VIcon icon="tabler-tool" size="16" color="primary" class="me-2" />
                    Implementación inicial: <strong>${{ Number(plan.setup_fee_usd).toFixed(2) }} USD</strong>
                  </div>
                </div>
              </div>

              <div class="d-flex justify-end ga-2 pt-3 border-t">
                <VBtn
                  variant="outlined"
                  color="primary"
                  size="small"
                  prepend-icon="tabler-edit"
                  @click="openEditPlanDialog(plan)"
                >
                  Editar Plan
                </VBtn>
                <VBtn
                  variant="text"
                  color="error"
                  size="small"
                  icon="tabler-trash"
                  title="Eliminar plan"
                  @click="handleDeletePlan(plan)"
                />
              </div>
            </VCard>
          </VCol>
        </VRow>

        <VDivider class="my-6" />

        <SaasGlobalSettingsPanel v-if="isMasterContext" />
      </VCardText>
    </VCard>

    <!-- Diálogo exclusivo de planes -->
    <SaasPlanFormDialog
      v-model="isPlanDialogOpen"
      :plan="editingPlanTarget"
      :billing-cycle-options="BILLING_CYCLE_OPTIONS"
      @saved="fetchPlans"
    />
  </div>
</template>

<style scoped>
.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), 0.1) !important;
}

.saas-plan-filter-select {
  min-inline-size: 200px;
}
</style>
