<script setup>
import { ref, reactive, computed, onMounted, watch } from 'vue'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'
import { useBrandingStore } from '@/stores/useBrandingStore'
import SaasExecutiveDashboard from '@/components/saas/SaasExecutiveDashboard.vue'
import SaasSellersPanel from '@/components/saas/SaasSellersPanel.vue'
import SaasInvoicesPanel from '@/components/saas/SaasInvoicesPanel.vue'
import SaasLicenseDrawer from '@/components/saas/SaasLicenseDrawer.vue'
import SaasGlobalSettingsPanel from '@/components/saas/SaasGlobalSettingsPanel.vue'
import SaasRegisterPaymentDialog from '@/components/saas/SaasRegisterPaymentDialog.vue'
import SaasEditPaymentDialog from '@/components/saas/SaasEditPaymentDialog.vue'
import SaasPlanFormDialog from '@/components/saas/SaasPlanFormDialog.vue'
import SaasBillingEditDialog from '@/components/saas/SaasBillingEditDialog.vue'
import SaasTenantFormDialog from '@/components/saas/SaasTenantFormDialog.vue'
import SaasExternalLicenseDialog from '@/components/saas/SaasExternalLicenseDialog.vue'
import SaasTenantDomainsDialog from '@/components/saas/SaasTenantDomainsDialog.vue'
import SaasLinkOrphanDialog from '@/components/saas/SaasLinkOrphanDialog.vue'
import SaasDeleteTenantDialog from '@/components/saas/SaasDeleteTenantDialog.vue'
import SaasBillingEmailDialog from '@/components/saas/SaasBillingEmailDialog.vue'
import SaasFounderEmailDialog from '@/components/saas/SaasFounderEmailDialog.vue'
import SaasLicenseKeyVerifier from '@/components/saas/SaasLicenseKeyVerifier.vue'
import SaasDirectPaymentsPanel from '@/components/saas/SaasDirectPaymentsPanel.vue'

const brandingStore = useBrandingStore()
const isTenantInstance = computed(() => Boolean(brandingStore.settings.is_tenant))
const isMasterContext = computed(() => brandingStore.isMaster)
const isRestrictedTenant = computed(() => isTenantInstance.value && !isMasterContext.value)

// Referencia al panel unificado de facturación y pagos (para recarga cruzada)
const invoicesPanelRef = ref(null)

// Estado compartido entre los paneles ejecutivos SaaS
const saasSellers = ref([])
const isLicenseDrawerOpen = ref(false)
const licenseDrawerTenantId = ref('')

const sellerSelectOptions = computed(() =>
  saasSellers.value.map(s => ({
    title: `${s.name} (${s.code})${s.is_active ? '' : ' [Inactivo]'}`,
    value: s.id,
  })),
)

const fetchSellers = async () => {
  try {
    const { data } = await axios.get('/central/saas/sellers', { params: { per_page: 100 } })
    saasSellers.value = Array.isArray(data?.data) ? data.data : []
  } catch {
    saasSellers.value = []
  }
}

const openLicenseDrawer = (item) => {
  const raw = item?.raw ?? item
  licenseDrawerTenantId.value = String(raw?.id || '')
  if (licenseDrawerTenantId.value) {
    isLicenseDrawerOpen.value = true
  }
}

// Rango del mes en curso por defecto para los KPIs ejecutivos unificados
const nowDate = new Date()
const defaultPeriodFrom = new Date(nowDate.getFullYear(), nowDate.getMonth(), 1).toISOString().slice(0, 10)
const defaultPeriodTo = new Date(nowDate.getFullYear(), nowDate.getMonth() + 1, 0).toISOString().slice(0, 10)

const executiveFilters = reactive({
  from: defaultPeriodFrom,
  to: defaultPeriodTo,
  seller_id: null,
})

const executiveSellerOptions = computed(() => [
  { title: 'Sin asignar (venta directa)', value: 'unassigned' },
  ...sellerSelectOptions.value,
])

const handleSaasDataUpdated = () => {
  fetchTenants()
  fetchMetrics()
  fetchSellers()
  if (!isMasterContext.value) {
    fetchDirectPayments()
  }
}

const handlePaymentDialogSaved = async () => {
  await Promise.all([fetchTenants(), fetchMetrics()])
  if (isMasterContext.value) {
    invoicesPanelRef.value?.reload?.()
  } else {
    await fetchDirectPayments()
  }
}

// Pestaña activa de la consola SaaS (Resumen por defecto en Master)
const activeTab = ref(brandingStore.isMaster ? 'executive' : 'tenants')

// Estados reactivos principales
const isLoading = ref(false)
const isLoadingMetrics = ref(false)
const hasLoadedMetricsOnce = ref(false)
const isProcessingExpirations = ref(false)
const isReplicatingDemoId = ref(null)
const searchQuery = ref('')
const statusFilter = ref('all')
const verticalFilter = ref('all')
const sellerFilter = ref('all')
const planFilter = ref('all')
const tenants = ref([])

// Estados de modales extraídos
const isCreateDialogOpen = ref(false)
const isExternalDialogOpen = ref(false)
const isBillingDialogOpen = ref(false)
const billingTarget = ref(null)
const isPaymentDialogOpen = ref(false)
const paymentInitialTenant = ref(null)
const isEditPaymentDialogOpen = ref(false)
const editPaymentTarget = ref(null)
const isPlanDialogOpen = ref(false)
const editingPlanTarget = ref(null)
const isDeleteDialogOpen = ref(false)
const tenantToDelete = ref(null)
const isLinkDialogOpen = ref(false)
const tenantToLink = ref(null)
const isManageDomainsDialogOpen = ref(false)
const tenantForDomains = ref(null)
const isSendBillingEmailDialogOpen = ref(false)
const billingEmailTarget = ref(null)
const isSendFounderEmailDialogOpen = ref(false)
const founderEmailTarget = ref(null)

// Fuente única de verdad de métricas SaaS (excluye siempre la instancia principal)
const metrics = reactive({
  period_from: defaultPeriodFrom,
  period_to: defaultPeriodTo,
  mrr_usd: 0,
  arr_usd: 0,
  collected_this_month_usd: 0,
  pending_approvals_count: 0,
  total_subscriptions: 0,
  active_count: 0,
  trial_count: 0,
  grace_count: 0,
  past_due_count: 0,
  suspended_count: 0,
  at_risk_count: 0,
  expiring_soon_count: 0,
  by_vertical: {},
  by_plan: {},
})

const portfolioMetrics = reactive({
  period_from: defaultPeriodFrom,
  period_to: defaultPeriodTo,
  accounts_receivable_usd: 0,
  overdue_usd: 0,
  overdue_count: 0,
  open_invoices_count: 0,
  paid_invoices_count: 0,
  voided_invoices_count: 0,
  collected_in_period_usd: 0,
  pending_payments_count: 0,
  earned_commissions_usd: 0,
  estimated_commissions_usd: 0,
  by_seller: [],
})

// Listado de pagos directos (solo utilizado cuando !isMasterContext)
const directPayments = ref([])
const isLoadingDirectPayments = ref(false)
const directPaymentFilters = reactive({
  search: undefined,
  status: undefined,
  seller_id: undefined,
})

// Catálogo dinámico de planes SaaS
const saasPlans = ref([])
const isLoadingPlans = ref(false)

const atRiskSubscriptionsCount = computed(() =>
  Number(metrics.grace_count || 0)
  + Number(metrics.past_due_count || 0)
  + Number(metrics.suspended_count || 0),
)

const formatUsd = (value) => {
  const num = Number(value || 0)
  return `$${num.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
}

const formatPlanLabel = (codeOrName) => {
  const normalized = String(codeOrName || 'basic').trim().toLowerCase()
  if (['basic', 'esencial', 'plan basic', 'plan básico', 'básico'].includes(normalized)) {
    return 'Esencial'
  }
  if (['pro', 'plan pro'].includes(normalized)) {
    return 'Pro'
  }
  return codeOrName || 'Esencial'
}

const isMasterRow = (item) => Boolean(item?.is_master ?? item?.raw?.is_master)

const getSubscriptionStatusMeta = (item) => {
  const raw = item?.raw ?? item ?? {}
  if (raw.is_orphan) {
    return { label: 'Sin vincular', color: 'error', icon: 'tabler-database-off' }
  }
  if (raw.is_master) {
    return { label: 'Instancia Principal', color: 'primary', icon: 'tabler-shield-check' }
  }
  const status = String(raw.subscription_status || 'active').toLowerCase()
  switch (status) {
    case 'trial':
      return { label: 'En prueba', color: 'info', icon: 'tabler-clock-play' }
    case 'grace':
      return { label: 'En gracia', color: 'warning', icon: 'tabler-clock-exclamation' }
    case 'past_due':
      return { label: 'Vencida', color: 'error', icon: 'tabler-alert-circle' }
    case 'suspended':
      return { label: 'Suspendida', color: 'error', icon: 'tabler-ban' }
    case 'cancelled':
      return { label: 'Cancelada', color: 'secondary', icon: 'tabler-circle-x' }
    case 'active':
    default:
      return { label: 'Al día', color: 'success', icon: 'tabler-circle-check' }
  }
}

// Helpers para resolución robusta de dominio y enlace
const getTenantDomain = (item) => {
  const doms = item?.domains ?? item?.raw?.domains
  if (Array.isArray(doms) && doms.length > 0 && doms[0]?.domain) {
    return doms[0].domain
  }
  const id = item?.id ?? item?.raw?.id
  return id ? `${id}.tovaerp.com` : ''
}

const getTenantUrl = (item) => {
  const domain = getTenantDomain(item)
  return domain ? `https://${domain}` : '#'
}

// Catálogo base de verticales del sistema
const defaultVerticalOptions = [
  {
    title: 'Farmacia & Salud Integral',
    value: 'pharmacy',
    icon: 'tabler-pill',
    color: 'primary',
    description: 'Control de medicamentos, lotes FEFO, vencimientos, psicotrópicos y récipes.',
  },
  {
    title: 'Restaurante con Salón (Mesas & Comandas)',
    value: 'restaurant',
    icon: 'tabler-tools-kitchen-2',
    color: 'success',
    description: 'Gestión de mesas, comanderas/KDS por estación, recetas y división de cuentas.',
  },
  {
    title: 'Bodegón / Minimarket / Retail',
    value: 'minimarket',
    icon: 'tabler-building-store',
    color: 'secondary',
    description: 'Venta minorista de alta rotación, códigos de barras, bultos y promociones.',
  },
  {
    title: 'Complejo & Alquiler Deportivo',
    value: 'sports_rental',
    icon: 'tabler-ball-football',
    color: 'info',
    description: 'Reservas de canchas, horarios fijos, equipamiento deportivo y punto de venta.',
  },
  {
    title: 'Consola de Suscripciones SaaS & Licencias',
    value: 'saas_admin',
    icon: 'tabler-cloud-lock',
    color: 'primary',
    description: 'Consola comercial de software: venta de licencias, catálogo de planes y cobros recurrentes.',
  },
]

const verticalOptions = ref([...defaultVerticalOptions])

const getVerticalBadge = (key) => {
  switch (key) {
    case 'restaurant':
      return { label: 'Restaurante', color: 'success', icon: 'tabler-tools-kitchen-2' }
    case 'minimarket':
      return { label: 'Minimarket', color: 'secondary', icon: 'tabler-building-store' }
    case 'sports_rental':
      return { label: 'Alquiler Deportivo', color: 'info', icon: 'tabler-ball-football' }
    case 'saas_admin':
      return { label: 'Consola SaaS', color: 'primary', icon: 'tabler-cloud-lock' }
    case 'orphan':
      return { label: 'Sin vincular', color: 'error', icon: 'tabler-database-off' }
    case 'pharmacy':
      return { label: 'Farmacia', color: 'primary', icon: 'tabler-pill' }
    default: {
      const custom = verticalOptions.value.find(v => v.value === key)
      if (custom) {
        return { label: custom.title, color: custom.color || 'primary', icon: custom.icon || 'tabler-building' }
      }
      return { label: 'Farmacia', color: 'primary', icon: 'tabler-pill' }
    }
  }
}

const fetchVerticalPresets = async () => {
  try {
    const response = await axios.get('/public/general-settings/presets')
    const presets = response.data?.data ?? []
    if (Array.isArray(presets) && presets.length > 0) {
      const merged = [...defaultVerticalOptions]
      presets.forEach((p) => {
        if (!merged.some(item => item.value === p.key)) {
          merged.push({
            title: p.label,
            value: p.key,
            icon: 'tabler-building',
            color: 'primary',
            description: p.description || 'Vertical personalizada del sistema.',
          })
        }
      })
      verticalOptions.value = merged
    }
  } catch {
    // Mantiene el catálogo base
  }
}

// Encabezados de la tabla de Empresas y Licencias
const headers = [
  { title: 'Empresa / Dominio', key: 'company_name', sortable: true },
  { title: 'Vertical', key: 'vertical', sortable: true },
  { title: 'Plan', key: 'plan', sortable: true },
  { title: 'Licencia', key: 'license_key', sortable: false },
  { title: 'Estado', key: 'subscription_status', sortable: true },
  { title: 'Vencimiento', key: 'billing_date', sortable: true },
  { title: 'Acciones', key: 'actions', sortable: false, align: 'end' },
]

// Opciones dinámicas de planes comerciales activos (únicamente Esencial y Pro)
const planOptions = computed(() => {
  const byCode = new Map(
    saasPlans.value.map(p => [String(p.code || '').toLowerCase(), p]),
  )
  const basicPlan = byCode.get('basic')
  const proPlan = byCode.get('pro')

  return [
    {
      title: `Esencial ($${Number(basicPlan?.price_usd ?? 30).toFixed(2)} USD)`,
      value: 'basic',
      defaultPrice: Number(basicPlan?.price_usd ?? 30),
      maxBranches: Number(basicPlan?.max_branches || 1),
      maxUsers: Number(basicPlan?.max_users || 5),
    },
    {
      title: `Pro ($${Number(proPlan?.price_usd ?? 50).toFixed(2)} USD)`,
      value: 'pro',
      defaultPrice: Number(proPlan?.price_usd ?? 50),
      maxBranches: Number(proPlan?.max_branches || 5),
      maxUsers: Number(proPlan?.max_users || 20),
    },
  ]
})

const subscriptionStatusOptions = [
  { title: 'Al día', value: 'active' },
  { title: 'En prueba', value: 'trial' },
  { title: 'En gracia', value: 'grace' },
  { title: 'Vencida', value: 'past_due' },
  { title: 'Suspendida', value: 'suspended' },
  { title: 'Cancelada', value: 'cancelled' },
]

const statusFilterOptions = [
  { title: 'Todos los estados', value: 'all' },
  { title: 'Al día', value: 'active' },
  { title: 'En prueba', value: 'trial' },
  { title: 'En gracia', value: 'grace' },
  { title: 'Vencidas', value: 'past_due' },
  { title: 'Suspendidas', value: 'suspended' },
  { title: 'Sin vincular (BD)', value: 'orphan' },
]

const billingCycleOptions = [
  { title: 'Mensual', value: 'monthly' },
  { title: 'Trimestral', value: 'quarterly' },
  { title: 'Anual', value: 'annual' },
  { title: 'Vitalicia (Pago Único)', value: 'lifetime' },
]

const paymentMethodOptions = [
  { title: 'Transferencia Bancaria', value: 'transfer' },
  { title: 'Pago Móvil', value: 'pago_movil' },
  { title: 'Zelle (USD)', value: 'zelle' },
  { title: 'Binance Pay (USDT)', value: 'binance' },
  { title: 'Efectivo Divisas', value: 'cash_usd' },
]

// Filtrado computado de empresas
const filteredTenants = computed(() => {
  return tenants.value.filter((item) => {
    const isOrphan = Boolean(item.is_orphan ?? item.raw?.is_orphan)
    const status = item.subscription_status ?? item.raw?.subscription_status ?? 'active'
    const vert = item.vertical ?? item.raw?.vertical ?? 'pharmacy'
    const plan = String(item.plan ?? item.raw?.plan ?? 'basic').toLowerCase()
    const itemSellerId = item.seller_id ?? item.raw?.seller_id ?? null

    if (statusFilter.value === 'orphan' && !isOrphan) return false
    if (statusFilter.value !== 'all' && statusFilter.value !== 'orphan') {
      if (isOrphan || status !== statusFilter.value) return false
    }
    if (verticalFilter.value !== 'all' && vert !== verticalFilter.value) return false
    if (planFilter.value !== 'all') {
      if (isOrphan || plan !== String(planFilter.value).toLowerCase()) return false
    }
    if (sellerFilter.value === 'unassigned') {
      if (isOrphan || itemSellerId) return false
    } else if (sellerFilter.value !== 'all') {
      if (isOrphan || Number(itemSellerId) !== Number(sellerFilter.value)) return false
    }

    return true
  })
})

const nonOrphanTenants = computed(() =>
  tenants.value.filter(
    t => !(t.is_orphan ?? t.raw?.is_orphan) && !(t.is_master ?? t.raw?.is_master),
  ),
)

const clientTenantsCount = computed(() => nonOrphanTenants.value.length)

const visibleConsoleSections = computed(() => {
  const sections = []
  if (isMasterContext.value) {
    sections.push({
      key: 'executive',
      label: 'Resumen',
      icon: 'tabler-chart-pie',
      count: null,
      badge: null,
    })
  }
  sections.push({
    key: 'tenants',
    label: 'Clientes y Licencias',
    icon: 'tabler-building-store',
    count: clientTenantsCount.value,
    badge: null,
  })
  if (isMasterContext.value) {
    sections.push(
      {
        key: 'invoices',
        label: 'Facturación y Cobros',
        icon: 'tabler-file-invoice',
        count: portfolioMetrics.open_invoices_count || null,
        badge: metrics.pending_approvals_count > 0 ? metrics.pending_approvals_count : null,
      },
      {
        key: 'sellers',
        label: 'Equipo Comercial',
        icon: 'tabler-users',
        count: saasSellers.value.length,
        badge: null,
      },
    )
  } else {
    sections.push({
      key: 'payments',
      label: 'Facturación y Cobros',
      icon: 'tabler-receipt-2',
      count: null,
      badge: metrics.pending_approvals_count > 0 ? metrics.pending_approvals_count : null,
    })
  }
  sections.push({
    key: 'plans',
    label: 'Planes y Configuración SaaS',
    icon: 'tabler-tags',
    count: saasPlans.value.length,
    badge: null,
  })
  return sections
})

// Apertura de modales extraídos
const openPaymentDialog = (item = null) => {
  paymentInitialTenant.value = item
  isPaymentDialogOpen.value = true
}

const openEditPaymentDialog = (payment) => {
  editPaymentTarget.value = payment
  isEditPaymentDialogOpen.value = true
}

const openCreatePlanDialog = () => {
  editingPlanTarget.value = null
  isPlanDialogOpen.value = true
}

const openEditPlanDialog = (plan) => {
  editingPlanTarget.value = plan
  isPlanDialogOpen.value = true
}

const openBillingDialog = (item) => {
  billingTarget.value = item
  isBillingDialogOpen.value = true
}

const openSendBillingEmailDialog = (item) => {
  billingEmailTarget.value = item
  isSendBillingEmailDialogOpen.value = true
}

const openSendFounderEmailDialog = (item) => {
  founderEmailTarget.value = item
  isSendFounderEmailDialogOpen.value = true
}

const openLinkDialog = (item) => {
  tenantToLink.value = item
  isLinkDialogOpen.value = true
}

const confirmDeleteTenant = (tenant) => {
  tenantToDelete.value = tenant
  isDeleteDialogOpen.value = true
}

const openManageDomainsDialog = (tenant) => {
  tenantForDomains.value = tenant
  isManageDomainsDialogOpen.value = true
}

const handleDomainsUpdated = async (tenantId) => {
  await fetchTenants()
  const updated = tenants.value.find(t => (t.id ?? t.raw?.id) === tenantId)
  if (updated) {
    tenantForDomains.value = updated
  }
}

// Carga de métricas y datos SaaS
const fetchMetrics = async () => {
  isLoadingMetrics.value = true
  try {
    const queryParams = {
      from: executiveFilters.from || undefined,
      to: executiveFilters.to || undefined,
      seller_id: executiveFilters.seller_id || undefined,
    }
    const requests = [axios.get('/central/saas/metrics', { params: queryParams })]
    if (isMasterContext.value) {
      requests.push(
        axios.get('/central/saas/invoices/metrics', { params: queryParams }).catch(() => null),
      )
    }
    const [subRes, invRes] = await Promise.all(requests)
    if (subRes?.data?.data) {
      Object.assign(metrics, subRes.data.data)
    }
    if (invRes?.data?.data) {
      Object.assign(portfolioMetrics, invRes.data.data)
    }
    hasLoadedMetricsOnce.value = true
  } catch (error) {
    console.error('Error cargando métricas SaaS:', error)
  } finally {
    isLoadingMetrics.value = false
  }
}

const resetExecutiveFilters = () => {
  executiveFilters.from = defaultPeriodFrom
  executiveFilters.to = defaultPeriodTo
  executiveFilters.seller_id = null
  fetchMetrics()
}

const fetchPlans = async () => {
  isLoadingPlans.value = true
  try {
    const { data } = await axios.get('/central/saas/plans')
    saasPlans.value = Array.isArray(data?.data) ? data.data : []
  } catch (error) {
    console.error('Error cargando planes SaaS:', error)
  } finally {
    isLoadingPlans.value = false
  }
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

const fetchDirectPayments = async () => {
  if (isMasterContext.value) return
  isLoadingDirectPayments.value = true
  try {
    const { data } = await axios.get('/central/saas/payments', {
      params: {
        search: directPaymentFilters.search,
        status: directPaymentFilters.status,
        seller_id: directPaymentFilters.seller_id,
        per_page: 50,
      },
    })
    directPayments.value = Array.isArray(data?.data) ? data.data : []
  } catch (error) {
    console.error('Error cargando pagos SaaS:', error)
  } finally {
    isLoadingDirectPayments.value = false
  }
}

const handleDirectPaymentFilterChange = (filters) => {
  Object.assign(directPaymentFilters, filters)
  fetchDirectPayments()
}

const fetchTenants = async () => {
  isLoading.value = true
  try {
    const response = await axios.get('/central/tenants')
    const data = response.data?.data ?? response.data
    tenants.value = Array.isArray(data) ? data : []
  } catch (error) {
    console.error('Error al cargar empresas:', error)
    tenants.value = []
    toast.error(error.response?.data?.message || 'Error al conectar con el servidor central')
  } finally {
    isLoading.value = false
  }
}

const handleToggleSubscriptionStatus = async (item) => {
  const raw = item?.raw ?? item
  const currentStatus = raw.subscription_status || 'active'
  const nextStatus = currentStatus === 'suspended' ? 'active' : 'suspended'
  const actionLabel = nextStatus === 'suspended' ? 'Suspender acceso de' : 'Reactivar licencia de'

  const confirmed = await confirmDialog({
    title: `¿${actionLabel} "${raw.company_name}"?`,
    text: nextStatus === 'suspended'
      ? 'La empresa pasará a modo restringido (solo lectura y pantalla de pago pendiente) de inmediato.'
      : 'La empresa recuperará el acceso operativo completo inmediatamente.',
    icon: nextStatus === 'suspended' ? 'warning' : 'question',
    confirmButtonText: nextStatus === 'suspended' ? 'Sí, suspender licencia' : 'Sí, reactivar licencia',
    cancelButtonText: 'Cancelar',
  })
  if (!confirmed) return

  try {
    await axios.patch(`/central/tenants/${raw.id}/status`, { status: nextStatus })
    toast.success(nextStatus === 'suspended' ? 'Licencia suspendida' : 'Licencia reactivada exitosamente')
    await Promise.all([fetchTenants(), fetchMetrics()])
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error cambiando el estado de la licencia')
  }
}

const copyLicenseKey = async (key) => {
  if (!key) return
  try {
    await navigator.clipboard.writeText(key)
    toast.success('Llave de licencia copiada al portapapeles')
  } catch {
    toast.info(key)
  }
}

const handleRegenerateKey = async (item) => {
  const raw = item?.raw ?? item
  const confirmed = await confirmDialog({
    title: `¿Regenerar llave de licencia para "${raw.company_name}"?`,
    text: 'La llave anterior quedará revocada de inmediato.',
    icon: 'question',
    confirmButtonText: 'Sí, generar nueva llave',
    cancelButtonText: 'Cancelar',
  })
  if (!confirmed) return

  try {
    const { data } = await axios.post(`/central/tenants/${raw.id}/regenerate-key`)
    toast.success(data?.message || 'Nueva llave generada')
    await fetchTenants()
  } catch (error) {
    toast.error(error.response?.data?.message || 'No se pudo regenerar la llave')
  }
}

const handleProcessExpirations = async () => {
  isProcessingExpirations.value = true
  try {
    const { data } = await axios.post('/central/saas/process-expirations')
    toast.success(data?.message || 'Corte de vencimientos procesado')
    await Promise.all([fetchTenants(), fetchMetrics()])
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al procesar corte de vencimientos')
  } finally {
    isProcessingExpirations.value = false
  }
}

const isDemoTenantRow = (item) => {
  const row = item?.raw ?? item ?? {}
  const id = String(row.id ?? '').toLowerCase()
  const name = String(row.company_name ?? '').toLowerCase()
  const domains = Array.isArray(row.domains) ? row.domains : []
  const hasDemoDomain = domains.some((d) => String(d?.domain ?? d ?? '').toLowerCase().startsWith('demo.'))
  return id === 'demo' || name.includes('demo') || hasDemoDomain
}

const handleReplicateDemo = async (item) => {
  const row = item?.raw ?? item ?? {}
  const tenantId = row.id
  if (!tenantId || isReplicatingDemoId.value) return

  const confirmed = await confirmDialog({
    title: '¿Replicar BD completa desde Farmacia BS?',
    text: 'Se copiarán todos los datos de Farmacia BS hacia este entorno Demo (preservando sus usuarios actuales) y se actualizarán Proveedores, Productos del Master y Comparador.',
    icon: 'warning',
    confirmButtonText: 'Sí, replicar todo',
    cancelButtonText: 'Cancelar',
  })
  if (!confirmed) return

  isReplicatingDemoId.value = tenantId
  try {
    const { data } = await axios.post(`/central/tenants/${tenantId}/replicate-demo`, {
      source_tenant: 'farmaciabs',
      sync_catalog: true,
    })
    toast.success(data?.message || 'Entorno Demo replicado exitosamente.')
    await fetchTenants()
  } catch (error) {
    console.error('Error al replicar BD hacia Demo:', error)
    toast.error(error?.response?.data?.message || 'No se pudo replicar la BD hacia Demo.')
  } finally {
    isReplicatingDemoId.value = null
  }
}

const refreshAllSaasData = async () => {
  const jobs = [fetchTenants(), fetchMetrics(), fetchPlans(), fetchSellers()]
  if (!isMasterContext.value) {
    jobs.push(fetchDirectPayments())
  }
  await Promise.all(jobs)
  if (isMasterContext.value) {
    invoicesPanelRef.value?.reload?.()
  }
}

watch(isMasterContext, (val) => {
  if (val && !isRestrictedTenant.value) {
    if (activeTab.value === 'tenants') {
      activeTab.value = 'executive'
    }
    fetchMetrics()
  }
})

onMounted(() => {
  fetchVerticalPresets()
  if (!isRestrictedTenant.value) {
    refreshAllSaasData()
  }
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
      La consola de administración de suscripciones y licencias SaaS solo está habilitada desde el dominio principal del sistema.
    </VAlert>
  </div>

  <div v-else>
    <!-- Encabezado Principal -->
    <div class="d-flex flex-column flex-md-row align-md-center justify-space-between mb-5 ga-3">
      <div>
        <div class="d-flex align-center ga-2 mb-1">
          <h1 class="text-h5 font-weight-bold text-high-emphasis mb-0">
            Suscripciones y Licencias SaaS
          </h1>
          <VChip
            v-if="isMasterContext"
            size="x-small"
            color="primary"
            variant="tonal"
            class="font-weight-bold"
          >
            Consola Central
          </VChip>
        </div>
        <p class="text-body-2 text-medium-emphasis mb-0">
          Gestión unificada de empresas, facturación recurrente, planes comerciales y equipo de ventas.
        </p>
      </div>

      <div class="d-flex align-center flex-wrap ga-2">
        <VBtn
          color="primary"
          variant="outlined"
          prepend-icon="tabler-cash-banknote"
          @click="openPaymentDialog(null)"
        >
          Registrar Cobro
        </VBtn>

        <VBtn
          color="primary"
          variant="flat"
          prepend-icon="tabler-plus"
          class="font-weight-bold shadow-primary"
          @click="isCreateDialogOpen = true"
        >
          Nueva Empresa
        </VBtn>

        <VMenu location="bottom end">
          <template #activator="{ props: menuProps }">
            <VBtn
              v-bind="menuProps"
              color="secondary"
              variant="outlined"
              prepend-icon="tabler-dots-vertical"
              :loading="isProcessingExpirations"
            >
              Más acciones
            </VBtn>
          </template>

          <VList density="compact" min-width="230" class="py-1">
            <VListItem
              prepend-icon="tabler-clock-check"
              title="Procesar Corte Diario"
              subtitle="Evaluar vencimientos y gracia"
              :disabled="isProcessingExpirations"
              @click="handleProcessExpirations"
            />
            <VListItem
              prepend-icon="tabler-world-plus"
              title="Licencia Externa"
              subtitle="Registrar instancia en otro servidor"
              @click="isExternalDialogOpen = true"
            />
            <VDivider class="my-1" />
            <VListItem
              prepend-icon="tabler-refresh"
              title="Actualizar consola"
              :disabled="isLoading || isLoadingMetrics"
              @click="refreshAllSaasData"
            />
          </VList>
        </VMenu>
      </div>
    </div>

    <!-- Barra Compacta de Filtros Ejecutivos -->
    <VCard variant="outlined" class="pa-3 mb-4 rounded-lg">
      <VRow align="center" dense>
        <VCol cols="12" md="4">
          <div class="d-flex align-center ga-2">
            <VIcon icon="tabler-filter" size="18" color="primary" />
            <span class="text-body-2 font-weight-bold text-high-emphasis">
              Indicadores Ejecutivos
            </span>
            <span class="text-caption text-medium-emphasis">
              · Excluye instancia principal
            </span>
          </div>
        </VCol>

        <VCol cols="6" sm="3" md="2">
          <VTextField
            v-model="executiveFilters.from"
            type="date"
            label="Desde"
            density="compact"
            variant="outlined"
            hide-details
            @change="fetchMetrics"
          />
        </VCol>

        <VCol cols="6" sm="3" md="2">
          <VTextField
            v-model="executiveFilters.to"
            type="date"
            label="Hasta"
            density="compact"
            variant="outlined"
            hide-details
            @change="fetchMetrics"
          />
        </VCol>

        <VCol cols="12" sm="6" md="4">
          <div class="d-flex align-center ga-2">
            <VSelect
              v-model="executiveFilters.seller_id"
              :items="executiveSellerOptions"
              label="Filtrar por vendedor"
              placeholder="Todos los vendedores"
              density="compact"
              variant="outlined"
              clearable
              hide-details
              @update:model-value="fetchMetrics"
            />
            <VBtn
              color="primary"
              variant="tonal"
              icon="tabler-refresh"
              size="small"
              :loading="isLoadingMetrics"
              title="Actualizar indicadores"
              @click="fetchMetrics"
            />
            <VBtn
              color="secondary"
              variant="text"
              icon="tabler-filter-off"
              size="small"
              title="Restablecer mes actual"
              @click="resetExecutiveFilters"
            />
          </div>
        </VCol>
      </VRow>
    </VCard>

    <!-- Fila Superior de 4 KPIs Ejecutivos -->
    <VRow v-if="isLoadingMetrics && !hasLoadedMetricsOnce" class="mb-6">
      <VCol v-for="n in 4" :key="n" cols="12" sm="6" lg="3">
        <VSkeletonLoader type="card" />
      </VCol>
    </VRow>

    <VRow v-else class="mb-6">
      <VCol cols="12" sm="6" lg="3">
        <VCard variant="outlined" class="pa-4 rounded-lg h-100">
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
              MRR Operativo
            </span>
            <VAvatar color="primary" variant="tonal" size="34" rounded>
              <VIcon icon="tabler-chart-area-line" size="20" />
            </VAvatar>
          </div>
          <div class="text-h4 font-weight-black text-primary">
            {{ formatUsd(metrics.mrr_usd) }}
          </div>
          <div class="text-caption text-medium-emphasis mt-1">
            ARR proyectado: <strong class="text-high-emphasis">{{ formatUsd(metrics.arr_usd) }} / año</strong>
          </div>
        </VCard>
      </VCol>

      <VCol cols="12" sm="6" lg="3">
        <VCard variant="outlined" class="pa-4 rounded-lg h-100">
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
              Cobrado en Periodo
            </span>
            <VAvatar color="success" variant="tonal" size="34" rounded>
              <VIcon icon="tabler-cash" size="20" />
            </VAvatar>
          </div>
          <div class="text-h4 font-weight-black text-success">
            {{ formatUsd(metrics.collected_this_month_usd) }}
          </div>
          <div class="text-caption text-medium-emphasis mt-1">
            Por cobrar: <strong class="text-high-emphasis">{{ formatUsd(portfolioMetrics.accounts_receivable_usd) }}</strong>
            ·
            <strong :class="metrics.pending_approvals_count > 0 ? 'text-warning' : ''">
              {{ metrics.pending_approvals_count }} por aprobar
            </strong>
          </div>
        </VCard>
      </VCol>

      <VCol cols="12" sm="6" lg="3">
        <VCard variant="outlined" class="pa-4 rounded-lg h-100">
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
              Clientes al Día
            </span>
            <VAvatar color="info" variant="tonal" size="34" rounded>
              <VIcon icon="tabler-certificate" size="20" />
            </VAvatar>
          </div>
          <div class="text-h4 font-weight-black text-high-emphasis">
            {{ metrics.active_count }}
            <span class="text-body-1 text-medium-emphasis font-weight-medium">/ {{ metrics.total_subscriptions }}</span>
          </div>
          <div class="text-caption text-medium-emphasis mt-1">
            En prueba: <strong>{{ metrics.trial_count }}</strong>
            · Por vencer (7d): <strong :class="metrics.expiring_soon_count > 0 ? 'text-warning' : ''">{{ metrics.expiring_soon_count }}</strong>
          </div>
        </VCard>
      </VCol>

      <VCol cols="12" sm="6" lg="3">
        <VCard variant="outlined" class="pa-4 rounded-lg h-100">
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-caption font-weight-bold text-uppercase text-medium-emphasis">
              Riesgo y Mora
            </span>
            <VAvatar :color="atRiskSubscriptionsCount > 0 ? 'warning' : 'success'" variant="tonal" size="34" rounded>
              <VIcon :icon="atRiskSubscriptionsCount > 0 ? 'tabler-alert-triangle' : 'tabler-shield-check'" size="20" />
            </VAvatar>
          </div>
          <div class="d-flex align-baseline justify-space-between ga-2">
            <div class="text-h4 font-weight-black" :class="atRiskSubscriptionsCount > 0 ? 'text-warning' : 'text-success'">
              {{ atRiskSubscriptionsCount }}
              <span class="text-body-2 font-weight-medium text-medium-emphasis">en riesgo</span>
            </div>
            <div v-if="portfolioMetrics.overdue_usd > 0" class="text-body-2 font-weight-bold text-error">
              {{ formatUsd(portfolioMetrics.overdue_usd) }} vencido
            </div>
          </div>
          <div class="text-caption text-medium-emphasis mt-1 d-flex flex-wrap ga-2">
            <span>En gracia: <strong class="text-warning">{{ metrics.grace_count }}</strong></span>
            <span>· Vencidas: <strong class="text-error">{{ metrics.past_due_count }}</strong></span>
            <span>· Suspendidas: <strong class="text-error">{{ metrics.suspended_count }}</strong></span>
          </div>
        </VCard>
      </VCol>
    </VRow>

    <!-- Consola SaaS con Sub-Navegación Compacta -->
    <VCard class="rounded-lg border shadow-sm overflow-hidden">
      <div
        role="tablist"
        aria-label="Secciones de la consola SaaS"
        class="saas-subnav d-flex align-center ga-1 px-4 py-2 border-b overflow-x-auto"
      >
        <VBtn
          v-for="sec in visibleConsoleSections"
          :key="sec.key"
          role="tab"
          :aria-selected="activeTab === sec.key"
          :variant="activeTab === sec.key ? 'tonal' : 'text'"
          :color="activeTab === sec.key ? 'primary' : 'secondary'"
          size="small"
          rounded="lg"
          :prepend-icon="sec.icon"
          class="saas-subnav-btn text-none font-weight-bold flex-shrink-0"
          @click="activeTab = sec.key"
        >
          <span>{{ sec.label }}</span>
          <VChip
            v-if="sec.badge"
            size="x-small"
            color="warning"
            variant="flat"
            class="ms-2 font-weight-black"
          >
            {{ sec.badge }}
          </VChip>
          <span
            v-else-if="sec.count !== null && sec.count !== undefined"
            class="ms-1 text-caption opacity-80"
          >
            ({{ sec.count }})
          </span>
        </VBtn>
      </div>

      <VWindow v-model="activeTab" :touch="false">
        <!-- PESTAÑA: RESUMEN EJECUTIVO -->
        <VWindowItem v-if="isMasterContext" value="executive">
          <SaasExecutiveDashboard
            :subscription-metrics="metrics"
            :portfolio-metrics="portfolioMetrics"
            :filters="executiveFilters"
            :is-loading="isLoadingMetrics"
            @navigate-tab="(targetTab) => activeTab = targetTab"
            @register-payment="openPaymentDialog(null)"
          />
        </VWindowItem>

        <!-- PESTAÑA: VENDEDORES Y CARTERA -->
        <VWindowItem v-if="isMasterContext" value="sellers">
          <SaasSellersPanel
            :tenants="tenants"
            @sellers-loaded="(list) => saasSellers = list"
            @updated="handleSaasDataUpdated"
          />
        </VWindowItem>

        <!-- PESTAÑA: FACTURACIÓN Y COBROS UNIFICADA (SOLO MASTER) -->
        <VWindowItem v-if="isMasterContext" value="invoices">
          <SaasInvoicesPanel
            ref="invoicesPanelRef"
            :tenants="tenants"
            :sellers="saasSellers"
            @updated="handleSaasDataUpdated"
            @register-payment="openPaymentDialog(null)"
            @edit-payment="openEditPaymentDialog"
          />
        </VWindowItem>

        <!-- PESTAÑA: EMPRESAS Y LICENCIAS -->
        <VWindowItem value="tenants">
          <VCardText class="pa-4">
            <VRow align="center">
              <VCol cols="12" sm="6" md="3">
                <VTextField
                  v-model="searchQuery"
                  density="compact"
                  placeholder="Buscar por empresa, llave o dominio..."
                  prepend-inner-icon="tabler-search"
                  variant="outlined"
                  hide-details
                  clearable
                />
              </VCol>
              <VCol cols="12" sm="6" md="2">
                <VSelect
                  v-model="statusFilter"
                  :items="statusFilterOptions"
                  density="compact"
                  variant="outlined"
                  hide-details
                />
              </VCol>
              <VCol cols="12" sm="6" md="2">
                <VSelect
                  v-model="planFilter"
                  :items="[{ title: 'Todos los Planes', value: 'all' }, ...planOptions]"
                  item-title="title"
                  item-value="value"
                  density="compact"
                  variant="outlined"
                  hide-details
                />
              </VCol>
              <VCol cols="12" sm="6" md="2">
                <VSelect
                  v-model="sellerFilter"
                  :items="[
                    { title: 'Todos los Vendedores', value: 'all' },
                    { title: 'Sin asignar', value: 'unassigned' },
                    ...sellerSelectOptions,
                  ]"
                  item-title="title"
                  item-value="value"
                  density="compact"
                  variant="outlined"
                  hide-details
                />
              </VCol>
              <VCol cols="12" sm="6" md="2">
                <VSelect
                  v-model="verticalFilter"
                  :items="[{ title: 'Todas las Verticales', value: 'all' }, ...verticalOptions]"
                  item-title="title"
                  item-value="value"
                  density="compact"
                  variant="outlined"
                  hide-details
                />
              </VCol>
              <VCol cols="12" sm="6" md="1" class="d-flex justify-end align-center ga-2">
                <VBtn
                  variant="tonal"
                  color="primary"
                  size="small"
                  icon="tabler-refresh"
                  :loading="isLoading"
                  @click="refreshAllSaasData"
                />
              </VCol>
            </VRow>
          </VCardText>

          <VDivider />

          <VDataTable
            :headers="headers"
            :items="filteredTenants"
            :search="searchQuery"
            :loading="isLoading"
            loading-text="Cargando empresas y licencias..."
            no-data-text="No se encontraron empresas con los filtros seleccionados"
            hover
            class="elevation-0 text-no-wrap"
          >
            <template #item.company_name="{ item }">
              <div class="py-2">
                <div class="d-flex align-center ga-2">
                  <a
                    v-if="!(item.is_orphan ?? item.raw?.is_orphan)"
                    :href="getTenantUrl(item)"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="font-weight-bold text-primary text-decoration-none d-inline-flex align-center ga-1"
                  >
                    <span>{{ item.company_name ?? item.raw?.company_name }}</span>
                    <VIcon icon="tabler-external-link" size="14" />
                  </a>
                  <span v-else class="font-weight-bold text-high-emphasis">
                    {{ item.company_name ?? item.raw?.company_name }}
                  </span>
                  <VChip
                    v-if="isMasterRow(item)"
                    size="x-small"
                    color="primary"
                    variant="tonal"
                    prepend-icon="tabler-shield-check"
                    class="font-weight-bold"
                  >
                    Instancia Principal
                  </VChip>
                  <VChip
                    v-if="item.is_remote ?? item.raw?.is_remote"
                    size="x-small"
                    color="secondary"
                    variant="outlined"
                  >
                    Externa
                  </VChip>
                  <VChip
                    v-if="item.parent_tenant_id ?? item.raw?.parent_tenant_id"
                    size="x-small"
                    color="info"
                    variant="tonal"
                  >
                    Sucursal de: {{ item.parent_company_name ?? item.raw?.parent_company_name ?? item.parent_tenant_id ?? item.raw?.parent_tenant_id }}
                  </VChip>
                  <VChip
                    v-else-if="(item.branches_count ?? item.raw?.branches_count ?? 0) > 0 || (item.can_create_branches ?? item.raw?.can_create_branches)"
                    size="x-small"
                    color="primary"
                    variant="tonal"
                  >
                    Casa Matriz{{ (item.branches_count ?? item.raw?.branches_count ?? 0) > 0 ? ` (${item.branches_count ?? item.raw?.branches_count})` : '' }}
                  </VChip>
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ getTenantDomain(item) }}
                  <span v-if="item.seller_name ?? item.raw?.seller_name" class="ms-2 text-primary">
                    · Vend: {{ item.seller_name ?? item.raw?.seller_name }}
                  </span>
                </div>
              </div>
            </template>

            <template #item.vertical="{ item }">
              <VChip
                size="small"
                variant="tonal"
                :color="getVerticalBadge(item.vertical ?? item.raw?.vertical).color"
                class="font-weight-bold"
              >
                <VIcon start size="14" :icon="getVerticalBadge(item.vertical ?? item.raw?.vertical).icon" />
                {{ getVerticalBadge(item.vertical ?? item.raw?.vertical).label }}
              </VChip>
            </template>

            <template #item.plan="{ item }">
              <div v-if="isMasterRow(item)" class="text-caption text-medium-emphasis font-weight-medium">
                Corporativo (Sin cargo)
              </div>
              <div v-else-if="!(item.is_orphan ?? item.raw?.is_orphan)" class="d-flex align-center ga-2">
                <VChip
                  size="x-small"
                  variant="tonal"
                  :color="String(item.plan ?? item.raw?.plan ?? 'basic').toLowerCase() === 'pro' ? 'secondary' : 'primary'"
                  class="font-weight-bold"
                >
                  {{ item.plan_label ?? item.raw?.plan_label ?? formatPlanLabel(item.plan ?? item.raw?.plan) }}
                </VChip>
                <span class="font-weight-bold text-high-emphasis">
                  ${{ Number(item.monthly_price ?? item.raw?.monthly_price ?? 30).toFixed(2) }}
                </span>
              </div>
              <span v-else class="text-caption text-medium-emphasis">—</span>
            </template>

            <template #item.license_key="{ item }">
              <div v-if="(item.license_key ?? item.raw?.license_key)" class="d-flex align-center ga-1">
                <VBtn
                  icon="tabler-copy"
                  variant="text"
                  size="x-small"
                  color="primary"
                  title="Copiar llave de licencia"
                  @click="copyLicenseKey(item.license_key ?? item.raw?.license_key)"
                />
                <VBtn
                  icon="tabler-refresh"
                  variant="text"
                  size="x-small"
                  color="secondary"
                  title="Regenerar llave de licencia"
                  @click="handleRegenerateKey(item)"
                />
              </div>
              <span v-else class="text-caption text-medium-emphasis">—</span>
            </template>

            <template #item.subscription_status="{ item }">
              <VChip
                size="small"
                variant="tonal"
                :color="getSubscriptionStatusMeta(item).color"
                :prepend-icon="getSubscriptionStatusMeta(item).icon"
                class="font-weight-bold"
              >
                {{ getSubscriptionStatusMeta(item).label }}
              </VChip>
            </template>

            <template #item.billing_date="{ item }">
              <div v-if="isMasterRow(item)" class="text-caption text-medium-emphasis">
                Permanente
              </div>
              <div v-else-if="!(item.is_orphan ?? item.raw?.is_orphan)" class="d-flex flex-column">
                <span class="text-body-2 font-weight-medium">
                  {{ item.billing_date ?? item.raw?.billing_date ?? 'Sin definir' }}
                </span>
                <span
                  v-if="(item.days_remaining ?? item.raw?.days_remaining) !== null && (item.days_remaining ?? item.raw?.days_remaining) !== undefined"
                  class="text-caption font-weight-bold"
                  :class="(item.days_remaining ?? item.raw?.days_remaining) < 0 ? 'text-error' : ((item.days_remaining ?? item.raw?.days_remaining) <= 7 ? 'text-warning' : 'text-success')"
                >
                  {{ (item.days_remaining ?? item.raw?.days_remaining) < 0
                    ? `Vencida hace ${Math.abs(item.days_remaining ?? item.raw?.days_remaining)} día(s)`
                    : `${item.days_remaining ?? item.raw?.days_remaining} día(s) restantes`
                  }}
                </span>
              </div>
              <span v-else class="text-caption text-medium-emphasis">—</span>
            </template>

            <template #item.actions="{ item }">
              <div class="d-flex justify-end align-center ga-1">
                <VBtn
                  v-if="item.is_orphan ?? item.raw?.is_orphan"
                  variant="tonal"
                  color="success"
                  size="small"
                  prepend-icon="tabler-link"
                  @click="openLinkDialog(item)"
                >
                  Vincular
                </VBtn>

                <VMenu v-else location="bottom end">
                  <template #activator="{ props: menuProps }">
                    <VBtn
                      v-bind="menuProps"
                      icon="tabler-dots-vertical"
                      variant="text"
                      color="secondary"
                      size="small"
                      :loading="isReplicatingDemoId === (item.id ?? item.raw?.id)"
                      title="Acciones de la empresa"
                    />
                  </template>

                  <VList density="compact" min-width="240" class="py-1">
                    <VListItem
                      v-if="isMasterContext"
                      prepend-icon="tabler-license"
                      title="Ficha de licencia"
                      subtitle="Vigencia, límites y módulos"
                      @click="openLicenseDrawer(item)"
                    />

                    <template v-if="!isMasterRow(item)">
                      <VListItem
                        prepend-icon="tabler-cash-banknote"
                        title="Registrar cobro y renovar"
                        @click="openPaymentDialog(item)"
                      />
                      <VListItem
                        prepend-icon="tabler-credit-card"
                        title="Editar plan y vencimiento"
                        @click="openBillingDialog(item)"
                      />
                      <VListItem
                        prepend-icon="tabler-mail-forward"
                        title="Enviar correo de cobro"
                        @click="openSendBillingEmailDialog(item)"
                      />
                      <VListItem
                        prepend-icon="tabler-crown"
                        title="Enviar propuesta Plan Fundador"
                        @click="openSendFounderEmailDialog(item)"
                      />
                      <VListItem
                        :prepend-icon="(item.subscription_status ?? item.raw?.subscription_status) === 'suspended' ? 'tabler-lock-open' : 'tabler-lock'"
                        :title="(item.subscription_status ?? item.raw?.subscription_status) === 'suspended' ? 'Reactivar licencia' : 'Suspender licencia'"
                        @click="handleToggleSubscriptionStatus(item)"
                      />
                    </template>

                    <VListItem
                      prepend-icon="tabler-world"
                      title="Gestionar dominios"
                      @click="openManageDomainsDialog(item)"
                    />

                    <VListItem
                      v-if="isDemoTenantRow(item)"
                      prepend-icon="tabler-database-share"
                      title="Replicar BD Demo"
                      :disabled="Boolean(isReplicatingDemoId)"
                      @click="handleReplicateDemo(item)"
                    />

                    <template v-if="!isMasterRow(item)">
                      <VDivider class="my-1" />
                      <VListItem
                        prepend-icon="tabler-trash"
                        title="Eliminar empresa"
                        base-color="error"
                        @click="confirmDeleteTenant(item)"
                      />
                    </template>
                  </VList>
                </VMenu>
              </div>
            </template>

            <template #no-data>
              <div class="pa-8 text-center d-flex flex-column align-center">
                <VAvatar color="primary" variant="tonal" size="48" class="mb-3">
                  <VIcon icon="tabler-building-store" size="26" />
                </VAvatar>
                <div class="text-subtitle-2 font-weight-bold text-high-emphasis mb-1">
                  No se encontraron empresas
                </div>
                <p class="text-caption text-medium-emphasis mb-4">
                  Ajusta los filtros de búsqueda o aprovisiona una nueva empresa cliente.
                </p>
                <VBtn
                  color="primary"
                  variant="flat"
                  size="small"
                  prepend-icon="tabler-plus"
                  @click="isCreateDialogOpen = true"
                >
                  Nueva Empresa
                </VBtn>
              </div>
            </template>
          </VDataTable>
        </VWindowItem>

        <!-- PESTAÑA: CATÁLOGO DE PLANES Y CONFIGURACIÓN SAAS -->
        <VWindowItem value="plans">
          <VCardText class="pa-5">
            <div class="d-flex align-center justify-space-between mb-4">
              <div>
                <h3 class="text-h6 font-weight-bold">
                  Catálogo Comercial de Planes y Licencias
                </h3>
                <p class="text-caption text-medium-emphasis mb-0">
                  Define las tarifas recurrentes, días de gracia y beneficios por nivel de licencia (1 tenant = 1 sede).
                </p>
              </div>
              <VBtn
                color="primary"
                prepend-icon="tabler-plus"
                @click="openCreatePlanDialog"
              >
                Nuevo Plan SaaS
              </VBtn>
            </div>

            <VRow v-if="isLoadingPlans">
              <VCol v-for="n in 3" :key="n" cols="12" md="4">
                <VSkeletonLoader type="card, actions" />
              </VCol>
            </VRow>

            <VRow v-else>
              <VCol
                v-for="plan in saasPlans"
                :key="plan.id"
                cols="12"
                md="4"
              >
                <VCard variant="outlined" class="pa-5 rounded-lg h-100 d-flex flex-column justify-space-between">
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
                      @click="handleDeletePlan(plan)"
                    />
                  </div>
                </VCard>
              </VCol>
            </VRow>

            <VDivider class="my-6" />

            <SaasGlobalSettingsPanel v-if="isMasterContext" class="mb-6" />

            <SaasLicenseKeyVerifier />
          </VCardText>
        </VWindowItem>

        <!-- PESTAÑA: COBRANZA DIRECTA (NO MASTER) -->
        <VWindowItem v-if="!isMasterContext" value="payments">
          <SaasDirectPaymentsPanel
            :payments="directPayments"
            :is-loading="isLoadingDirectPayments"
            :seller-select-options="sellerSelectOptions"
            @filter-change="handleDirectPaymentFilterChange"
            @register-payment="openPaymentDialog(null)"
            @edit-payment="openEditPaymentDialog"
            @updated="handlePaymentDialogSaved"
          />
        </VWindowItem>
      </VWindow>
    </VCard>

    <!-- Modales extraídos -->
    <SaasRegisterPaymentDialog
      v-model="isPaymentDialogOpen"
      :tenants="nonOrphanTenants"
      :plan-options="planOptions"
      :payment-method-options="paymentMethodOptions"
      :initial-tenant="paymentInitialTenant"
      @saved="handlePaymentDialogSaved"
    />

    <SaasEditPaymentDialog
      v-model="isEditPaymentDialogOpen"
      :payment="editPaymentTarget"
      :payment-method-options="paymentMethodOptions"
      @saved="handlePaymentDialogSaved"
    />

    <SaasPlanFormDialog
      v-model="isPlanDialogOpen"
      :plan="editingPlanTarget"
      :billing-cycle-options="billingCycleOptions"
      @saved="fetchPlans"
    />

    <SaasBillingEditDialog
      v-model="isBillingDialogOpen"
      :tenant="billingTarget"
      :plan-options="planOptions"
      :subscription-status-options="subscriptionStatusOptions"
      :billing-cycle-options="billingCycleOptions"
      :seller-select-options="sellerSelectOptions"
      @saved="handleSaasDataUpdated"
    />

    <SaasTenantFormDialog
      v-model="isCreateDialogOpen"
      :vertical-options="verticalOptions"
      :plan-options="planOptions"
      :seller-select-options="sellerSelectOptions"
      @saved="handleSaasDataUpdated"
    />

    <SaasExternalLicenseDialog
      v-model="isExternalDialogOpen"
      :vertical-options="verticalOptions"
      :plan-options="planOptions"
      :seller-select-options="sellerSelectOptions"
      @saved="handleSaasDataUpdated"
    />

    <SaasTenantDomainsDialog
      v-model="isManageDomainsDialogOpen"
      :tenant="tenantForDomains"
      @updated="handleDomainsUpdated"
    />

    <SaasLinkOrphanDialog
      v-model="isLinkDialogOpen"
      :tenant="tenantToLink"
      @saved="handleSaasDataUpdated"
    />

    <SaasDeleteTenantDialog
      v-model="isDeleteDialogOpen"
      :tenant="tenantToDelete"
      @deleted="handleSaasDataUpdated"
    />

    <SaasBillingEmailDialog
      v-model="isSendBillingEmailDialogOpen"
      :tenant="billingEmailTarget"
      @sent="fetchTenants"
    />

    <SaasFounderEmailDialog
      v-model="isSendFounderEmailDialogOpen"
      :tenant="founderEmailTarget"
      :domain="founderEmailTarget ? getTenantDomain(founderEmailTarget) : ''"
      @sent="fetchTenants"
    />

    <!-- Drawer: Ficha de Licencia por Cliente -->
    <SaasLicenseDrawer
      v-model="isLicenseDrawerOpen"
      :tenant-id="licenseDrawerTenantId"
      :plans="saasPlans"
      :sellers="saasSellers"
      @saved="handleSaasDataUpdated"
    />
  </div>
</template>

<style scoped>
.shadow-primary {
  box-shadow: 0 4px 14px 0 rgba(var(--v-theme-primary), 0.35) !important;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), 0.1) !important;
}

.saas-subnav {
  scrollbar-width: none;
  -ms-overflow-style: none;
  -webkit-overflow-scrolling: touch;
}

.saas-subnav::-webkit-scrollbar {
  display: none;
}

.saas-subnav-btn {
  letter-spacing: 0.01em !important;
}
</style>
