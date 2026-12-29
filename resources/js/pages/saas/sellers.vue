<script setup>
import { ref, computed, onMounted } from 'vue'
import axios from '@axios'
import { useBrandingStore } from '@/stores/useBrandingStore'
import SaasSellersPanel from '@/components/saas/SaasSellersPanel.vue'
import SaasRouteValidationDialog from '@/components/saas/SaasRouteValidationDialog.vue'

definePage({
  meta: {
    requiresAuth: true,
  },
})

const brandingStore = useBrandingStore()
const isMasterContext = computed(() => Boolean(brandingStore.isMaster))
const isRestrictedTenant = computed(() => Boolean(brandingStore.settings.is_tenant) && !isMasterContext.value)

const tenants = ref([])
const isRouteValidationOpen = ref(false)

// Carga mínima de empresas para reasignación de cartera en el panel comercial
const fetchTenants = async () => {
  try {
    const response = await axios.get('/central/tenants')
    const data = response.data?.data ?? response.data
    tenants.value = Array.isArray(data) ? data : []
  } catch {
    tenants.value = []
  }
}

onMounted(() => {
  if (isRestrictedTenant.value) return
  fetchTenants()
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
      La gestión del equipo comercial SaaS solo está habilitada desde el dominio principal del sistema.
    </VAlert>
  </div>

  <div v-else>
    <!-- Encabezado principal -->
    <div class="d-flex flex-column flex-md-row align-stretch align-md-center justify-space-between mb-5 ga-3">
      <div class="d-flex align-center ga-2 flex-wrap">
        <h1 class="text-h5 font-weight-bold text-high-emphasis mb-0">
          Equipo Comercial
        </h1>
        <VChip
          size="x-small"
          color="primary"
          variant="tonal"
          class="font-weight-medium"
        >
          Control SaaS
        </VChip>
      </div>

      <VBtn
        variant="outlined"
        color="primary"
        prepend-icon="tabler-map-pin-check"
        @click="isRouteValidationOpen = true"
      >
        Validar Rutas y Viáticos
      </VBtn>
    </div>

    <VCard class="rounded-lg border shadow-sm overflow-hidden">
      <SaasSellersPanel
        :tenants="tenants"
        sync-query
        @updated="fetchTenants"
      />
    </VCard>

    <SaasRouteValidationDialog
      v-model="isRouteValidationOpen"
    />
  </div>
</template>
