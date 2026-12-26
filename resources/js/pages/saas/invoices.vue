<script setup>
import { ref, computed, onMounted } from 'vue'
import axios from '@axios'
import { useBrandingStore } from '@/stores/useBrandingStore'
import SaasInvoicesPanel from '@/components/saas/SaasInvoicesPanel.vue'
import SaasRegisterPaymentDialog from '@/components/saas/SaasRegisterPaymentDialog.vue'
import SaasEditPaymentDialog from '@/components/saas/SaasEditPaymentDialog.vue'
import {
  PAYMENT_METHOD_OPTIONS,
  buildPlanOptions,
} from '@/composables/useSaasHelpers'

definePage({
  meta: {
    requiresAuth: true,
  },
})

const brandingStore = useBrandingStore()
const isMasterContext = computed(() => Boolean(brandingStore.isMaster))
const isRestrictedTenant = computed(() => Boolean(brandingStore.settings.is_tenant) && !isMasterContext.value)

const invoicesPanelRef = ref(null)
const tenants = ref([])
const saasSellers = ref([])
const saasPlans = ref([])

// Diálogos exclusivos de facturación y cobros
const isPaymentDialogOpen = ref(false)
const paymentInitialTenant = ref(null)
const isEditPaymentDialogOpen = ref(false)
const editPaymentTarget = ref(null)

const planOptions = computed(() => buildPlanOptions(saasPlans.value))

const nonOrphanTenants = computed(() =>
  tenants.value.filter(
    t => !(t.is_orphan ?? t.raw?.is_orphan) && !(t.is_master ?? t.raw?.is_master),
  ),
)

const fetchTenants = async () => {
  try {
    const response = await axios.get('/central/tenants', { params: { per_page: 100 } })
    const data = response.data?.data ?? response.data
    tenants.value = Array.isArray(data) ? data : []
  } catch {
    tenants.value = []
  }
}

const fetchSellers = async () => {
  try {
    const { data } = await axios.get('/central/saas/sellers', { params: { per_page: 100 } })
    saasSellers.value = Array.isArray(data?.data) ? data.data : []
  } catch {
    saasSellers.value = []
  }
}

const fetchPlans = async () => {
  try {
    const { data } = await axios.get('/central/saas/plans')
    saasPlans.value = Array.isArray(data?.data) ? data.data : []
  } catch {
    saasPlans.value = []
  }
}

const openPaymentDialog = (item = null) => {
  paymentInitialTenant.value = item
  isPaymentDialogOpen.value = true
}

const openEditPaymentDialog = (payment) => {
  editPaymentTarget.value = payment
  isEditPaymentDialogOpen.value = true
}

const handlePaymentSaved = async () => {
  await invoicesPanelRef.value?.reload?.()
}

onMounted(() => {
  if (isRestrictedTenant.value) return
  Promise.all([fetchTenants(), fetchSellers(), fetchPlans()])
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
      La facturación y cobranza SaaS solo está habilitada desde el dominio principal del sistema.
    </VAlert>
  </div>

  <div v-else>
    <!-- Encabezado principal -->
    <div class="d-flex flex-column flex-md-row align-stretch align-md-center justify-space-between mb-5 ga-3">
      <div class="d-flex align-center ga-2 flex-wrap">
        <h1 class="text-h5 font-weight-bold text-high-emphasis mb-0">
          Facturación y Cobros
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
    </div>

    <VCard class="rounded-lg border shadow-sm overflow-hidden">
      <SaasInvoicesPanel
        ref="invoicesPanelRef"
        :tenants="tenants"
        :sellers="saasSellers"
        sync-query
        @updated="handlePaymentSaved"
        @register-payment="openPaymentDialog(null)"
        @edit-payment="openEditPaymentDialog"
      />
    </VCard>

    <!-- Diálogos exclusivos de Facturación y Cobros -->
    <SaasRegisterPaymentDialog
      v-model="isPaymentDialogOpen"
      :tenants="nonOrphanTenants"
      :plan-options="planOptions"
      :payment-method-options="PAYMENT_METHOD_OPTIONS"
      :initial-tenant="paymentInitialTenant"
      @saved="handlePaymentSaved"
    />

    <SaasEditPaymentDialog
      v-model="isEditPaymentDialogOpen"
      :payment="editPaymentTarget"
      :payment-method-options="PAYMENT_METHOD_OPTIONS"
      @saved="handlePaymentSaved"
    />
  </div>
</template>
