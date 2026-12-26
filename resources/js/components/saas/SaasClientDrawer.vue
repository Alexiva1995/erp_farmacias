<script setup>
import { ref, reactive, computed, watch } from 'vue'
import { useRouter } from 'vue-router'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'
import { getVerticalBadge, isDemoTenantRow } from '@/composables/useSaasHelpers'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  tenantId: {
    type: String,
    default: '',
  },
  tenantRow: {
    type: Object,
    default: null,
  },
  plans: {
    type: Array,
    default: () => [],
  },
  sellers: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['update:modelValue', 'saved', 'request-delete'])

const router = useRouter()

const isOpen = computed({
  get: () => props.modelValue,
  set: (val) => emit('update:modelValue', val),
})

const activeTab = ref('general')
const isLoading = ref(false)
const isSaving = ref(false)
const isUploadingLogo = ref(false)
const isDeletingLogo = ref(false)
const isSendingEmail = ref(false)
const isLoadingRate = ref(false)
const isAddingDomain = ref(false)
const isDeletingDomain = ref(false)
const isTogglingStatus = ref(false)
const isReplicatingDemo = ref(false)

const errors = ref({})
const subscription = ref(null)
const logoInputRef = ref(null)

// Estado de pestaña Dominios
const newDomainInput = ref('')
const domainError = ref('')

// Estado de pestaña Cobro
const billingEmailForm = reactive({
  email: '',
  rate: null,
})

const statusOptions = [
  { title: 'En prueba', value: 'trial' },
  { title: 'Al día', value: 'active' },
  { title: 'En gracia', value: 'grace' },
  { title: 'Vencida', value: 'past_due' },
  { title: 'Suspendida', value: 'suspended' },
  { title: 'Cancelada', value: 'cancelled' },
]

const billingCycleOptions = [
  { title: 'Mensual', value: 'monthly' },
  { title: 'Trimestral', value: 'quarterly' },
  { title: 'Semestral', value: 'semiannual' },
  { title: 'Anual', value: 'annual' },
  { title: 'Vitalicia', value: 'lifetime' },
]

const form = reactive({
  company_name: '',
  plan_code: 'basic',
  billing_cycle: 'monthly',
  status: 'active',
  price_agreed_usd: 0,
  created_at: '',
  starts_at: '',
  trial_ends_at: '',
  current_period_ends_at: '',
  grace_ends_at: '',
  max_branches: 1,
  can_create_branches: false,
  contact_name: '',
  contact_email: '',
  contact_phone: '',
  seller_id: null,
  seller_assignment_reason: '',
  auto_renew: true,
  is_remote: false,
  notes: '',
})

const originalSellerId = ref(null)

const hasSellerChanged = computed(() =>
  (form.seller_id ?? null) !== (originalSellerId.value ?? null),
)

const isMaster = computed(() => Boolean(subscription.value?.is_master))

const isDemo = computed(() =>
  isDemoTenantRow({
    id: props.tenantId,
    company_name: subscription.value?.company_name ?? props.tenantRow?.company_name,
    domain: subscription.value?.domain ?? props.tenantRow?.domain,
    domains: subscription.value?.domains ?? props.tenantRow?.domains,
  }),
)

const verticalMeta = computed(() =>
  getVerticalBadge(subscription.value?.vertical || 'pharmacy'),
)

const companyInitials = computed(() => {
  const name = String(subscription.value?.company_name || props.tenantId || '').trim()
  if (!name) return 'CL'
  const parts = name.split(/\s+/).filter(Boolean)
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase()
  return `${parts[0][0]}${parts[1][0]}`.toUpperCase()
})

const primaryUrl = computed(() => {
  const domains = subscription.value?.domains
  if (Array.isArray(domains) && domains.length > 0 && domains[0]?.domain) {
    return `https://${domains[0].domain}`
  }
  const fallback = subscription.value?.domain || `${props.tenantId}.tovaerp.com`
  return fallback.startsWith('http') ? fallback : `https://${fallback}`
})

const activeDomains = computed(() =>
  Array.isArray(subscription.value?.domains) ? subscription.value.domains : [],
)

const openInvoicesCount = computed(() =>
  Number(props.tenantRow?.open_invoices_count ?? props.tenantRow?.raw?.open_invoices_count ?? 0),
)

const overdueInvoicesCount = computed(() =>
  Number(props.tenantRow?.overdue_invoices_count ?? props.tenantRow?.raw?.overdue_invoices_count ?? 0),
)

const statusBadgeMeta = computed(() => {
  const status = String(subscription.value?.status || form.status || 'active').toLowerCase()
  const map = {
    active: { label: 'Al día', color: 'success' },
    trial: { label: 'En prueba', color: 'info' },
    grace: { label: 'En gracia', color: 'warning' },
    past_due: { label: 'Vencida', color: 'error' },
    suspended: { label: 'Suspendida', color: 'error' },
    cancelled: { label: 'Cancelada', color: 'secondary' },
  }
  return map[status] || { label: status, color: 'secondary' }
})

const planOptions = computed(() => {
  const byCode = new Map(
    props.plans.map(p => [String(p.code || '').toLowerCase(), p]),
  )

  return [
    {
      title: 'Esencial',
      value: 'basic',
      price: byCode.get('basic')?.price_usd ?? 30,
    },
    {
      title: 'Pro',
      value: 'pro',
      price: byCode.get('pro')?.price_usd ?? 50,
    },
  ]
})

const sellerOptions = computed(() =>
  props.sellers.map(s => ({
    title: `${s.name} (${s.code})`,
    value: s.id,
  })),
)

const isSuspended = computed(() =>
  String(subscription.value?.status || form.status || 'active').toLowerCase() === 'suspended',
)

const loadDefaultCopRate = async () => {
  isLoadingRate.value = true
  try {
    const { data } = await axios.get('/central/saas/settings')
    const configuredRate = Number(data?.data?.default_cop_rate)
    billingEmailForm.rate = Number.isFinite(configuredRate) && configuredRate > 0 ? configuredRate : null
  } catch {
    billingEmailForm.rate = null
  } finally {
    isLoadingRate.value = false
  }
}

const loadClient = async (id) => {
  if (!id) return
  isLoading.value = true
  errors.value = {}
  newDomainInput.value = ''
  domainError.value = ''
  subscription.value = null
  try {
    const { data } = await axios.get(`/central/saas/subscriptions/${id}`)
    const sub = data?.data
    if (!sub) return
    subscription.value = sub
    Object.assign(form, {
      company_name: sub.company_name || id,
      plan_code: sub.plan_code || 'basic',
      billing_cycle: sub.billing_cycle || 'monthly',
      status: sub.status || 'active',
      price_agreed_usd: Number(sub.price_agreed_usd ?? 0),
      created_at: sub.tenant_created_at || (sub.created_at ? String(sub.created_at).slice(0, 10) : ''),
      starts_at: sub.starts_at || '',
      trial_ends_at: sub.trial_ends_at || '',
      current_period_ends_at: sub.current_period_ends_at || '',
      grace_ends_at: sub.grace_ends_at || sub.grace_period_ends_at || '',
      max_branches: sub.max_branches ?? sub.effective_max_branches ?? 1,
      can_create_branches: Boolean(sub.can_create_branches),
      contact_name: sub.contact_name || '',
      contact_email: sub.contact_email || '',
      contact_phone: sub.contact_phone || '',
      seller_id: sub.seller_id ?? null,
      seller_assignment_reason: '',
      auto_renew: Boolean(sub.auto_renew),
      is_remote: Boolean(sub.is_remote),
      notes: sub.notes || '',
    })
    originalSellerId.value = sub.seller_id ?? null
    billingEmailForm.email = sub.contact_email || ''
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo cargar la ficha del cliente.')
    isOpen.value = false
  } finally {
    isLoading.value = false
  }
}

const saveGeneral = async () => {
  if (!props.tenantId || isMaster.value) return
  isSaving.value = true
  errors.value = {}
  try {
    const payload = {
      company_name: form.company_name?.trim() || undefined,
      plan_code: form.plan_code,
      billing_cycle: form.billing_cycle,
      status: form.status,
      price_agreed_usd: Number(form.price_agreed_usd || 0),
      created_at: form.created_at || null,
      starts_at: form.starts_at || form.created_at || null,
      trial_ends_at: form.status === 'trial' ? (form.trial_ends_at || null) : null,
      current_period_ends_at: form.current_period_ends_at || null,
      grace_ends_at: form.status === 'grace' ? (form.grace_ends_at || null) : null,
      grace_period_ends_at: form.status === 'grace' ? (form.grace_ends_at || null) : null,
      max_branches: form.can_create_branches ? Number(form.max_branches || 1) : 1,
      can_create_branches: Boolean(form.can_create_branches),
      contact_name: form.contact_name || null,
      contact_email: form.contact_email || null,
      contact_phone: form.contact_phone || null,
      seller_id: form.seller_id || null,
      seller_name: form.seller_id ? undefined : null,
      seller_assignment_reason: hasSellerChanged.value && form.seller_assignment_reason
        ? form.seller_assignment_reason
        : undefined,
      auto_renew: Boolean(form.auto_renew),
      is_remote: Boolean(form.is_remote),
      notes: form.notes || null,
    }

    const { data } = await axios.put(`/central/saas/subscriptions/${props.tenantId}`, payload)
    toast.success('Ficha del cliente actualizada exitosamente.')
    subscription.value = data?.data || subscription.value
    originalSellerId.value = subscription.value?.seller_id ?? null
    form.seller_assignment_reason = ''
    billingEmailForm.email = form.contact_email || billingEmailForm.email
    emit('saved', subscription.value)
  } catch (error) {
    if (error?.response?.status === 422 && error?.response?.data?.errors) {
      errors.value = error.response.data.errors
    }
    toast.error(error?.response?.data?.message || 'No se pudo actualizar la ficha del cliente.')
  } finally {
    isSaving.value = false
  }
}

// Gestión de logo exclusivo de consola SaaS
const triggerLogoPicker = () => {
  if (isMaster.value || isUploadingLogo.value) return
  logoInputRef.value?.click()
}

const handleLogoSelected = async (event) => {
  const file = event?.target?.files?.[0]
  if (!file || !props.tenantId) return

  const formData = new FormData()
  formData.append('logo', file)

  isUploadingLogo.value = true
  try {
    const { data } = await axios.post(`/central/tenants/${props.tenantId}/logo`, formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })
    const updatedLogoUrl = data?.data?.logo_url ?? null
    if (subscription.value) {
      subscription.value = { ...subscription.value, logo_url: updatedLogoUrl }
    }
    toast.success(data?.message || 'Logo actualizado exitosamente.')
    emit('saved', subscription.value)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo subir el logo.')
  } finally {
    isUploadingLogo.value = false
    if (logoInputRef.value) logoInputRef.value.value = ''
  }
}

const handleDeleteLogo = async () => {
  if (!props.tenantId || !subscription.value?.logo_url || isDeletingLogo.value) return
  const confirmed = await confirmDialog({
    title: '¿Eliminar logo del cliente?',
    text: 'Se quitará únicamente de la consola SaaS.',
    icon: 'question',
    confirmButtonText: 'Sí, eliminar',
    cancelButtonText: 'Cancelar',
  })
  if (!confirmed) return

  isDeletingLogo.value = true
  try {
    const { data } = await axios.delete(`/central/tenants/${props.tenantId}/logo`)
    if (subscription.value) {
      subscription.value = { ...subscription.value, logo_url: null }
    }
    toast.success(data?.message || 'Logo eliminado exitosamente.')
    emit('saved', subscription.value)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo eliminar el logo.')
  } finally {
    isDeletingLogo.value = false
  }
}

// Pestaña Cobro y Facturación
const openTenantInvoices = () => {
  if (!props.tenantId) return
  isOpen.value = false
  router.push({
    name: 'saas-invoices',
    query: { tenant_id: props.tenantId },
  })
}

const sendBillingEmail = async () => {
  if (!props.tenantId) return
  if (!billingEmailForm.email?.trim()) {
    toast.error('Ingresa el correo electrónico de destino.')
    return
  }
  const numericRate = billingEmailForm.rate !== null && billingEmailForm.rate !== ''
    ? Number(billingEmailForm.rate)
    : null
  if (numericRate !== null && (!Number.isFinite(numericRate) || numericRate < 1)) {
    toast.error('Ingresa una tasa de cambio COP válida.')
    return
  }

  isSendingEmail.value = true
  try {
    const payload = {
      email: billingEmailForm.email.trim(),
      ...(numericRate !== null ? { rate: numericRate } : {}),
    }
    const { data } = await axios.post(`/central/tenants/${props.tenantId}/send-billing-email`, payload)
    toast.success(data?.message || 'Correo de cobro enviado exitosamente.')
    form.contact_email = billingEmailForm.email.trim()
    emit('saved', subscription.value)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al enviar el correo de cobro.')
  } finally {
    isSendingEmail.value = false
  }
}

// Pestaña Dominios
const handleAddDomain = async () => {
  const domain = newDomainInput.value.trim().toLowerCase()
  if (!domain) {
    domainError.value = 'Ingresa un dominio o subdominio válido.'
    return
  }
  if (!props.tenantId) return

  isAddingDomain.value = true
  domainError.value = ''
  try {
    const { data } = await axios.post(`/central/tenants/${props.tenantId}/domains`, { domain })
    toast.success(data?.message || 'Dominio agregado exitosamente.')
    newDomainInput.value = ''
    await loadClient(props.tenantId)
    emit('saved', subscription.value)
  } catch (error) {
    domainError.value = error?.response?.data?.errors?.domain?.[0]
      || error?.response?.data?.message
      || 'Error al agregar el dominio.'
    toast.error(domainError.value)
  } finally {
    isAddingDomain.value = false
  }
}

const handleRemoveDomain = async (domainItem) => {
  const domainId = domainItem?.id || domainItem?.domain
  if (!props.tenantId || !domainId) return

  isDeletingDomain.value = true
  try {
    const { data } = await axios.delete(`/central/tenants/${props.tenantId}/domains/${domainId}`)
    toast.success(data?.message || 'Dominio eliminado exitosamente.')
    await loadClient(props.tenantId)
    emit('saved', subscription.value)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al eliminar el dominio.')
  } finally {
    isDeletingDomain.value = false
  }
}

// Pestaña Acciones y Control
const handleToggleStatus = async () => {
  if (!props.tenantId || isMaster.value || isTogglingStatus.value) return
  const nextStatus = isSuspended.value ? 'active' : 'suspended'
  const actionLabel = nextStatus === 'suspended' ? 'Suspender acceso de' : 'Reactivar acceso de'

  const confirmed = await confirmDialog({
    title: `¿${actionLabel} "${subscription.value?.company_name || props.tenantId}"?`,
    text: nextStatus === 'suspended'
      ? 'La empresa pasará a modo restringido (solo lectura y pantalla de pago pendiente) de inmediato.'
      : 'La empresa recuperará el acceso operativo completo inmediatamente.',
    icon: nextStatus === 'suspended' ? 'warning' : 'question',
    confirmButtonText: nextStatus === 'suspended' ? 'Sí, suspender' : 'Sí, reactivar',
    cancelButtonText: 'Cancelar',
  })
  if (!confirmed) return

  isTogglingStatus.value = true
  try {
    const { data } = await axios.patch(`/central/tenants/${props.tenantId}/status`, { status: nextStatus })
    if (data?.data) {
      subscription.value = { ...subscription.value, ...data.data }
      form.status = data.data.status || nextStatus
    } else {
      form.status = nextStatus
    }
    toast.success(nextStatus === 'suspended' ? 'Acceso suspendido.' : 'Acceso reactivado exitosamente.')
    emit('saved', subscription.value)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error cambiando el estado del cliente.')
  } finally {
    isTogglingStatus.value = false
  }
}

const handleReplicateDemo = async () => {
  if (!props.tenantId || isReplicatingDemo.value) return
  const confirmed = await confirmDialog({
    title: '¿Replicar BD completa desde Farmacia BS?',
    text: 'Se copiarán todos los datos de Farmacia BS hacia este entorno Demo (preservando sus usuarios actuales).',
    icon: 'warning',
    confirmButtonText: 'Sí, replicar todo',
    cancelButtonText: 'Cancelar',
  })
  if (!confirmed) return

  isReplicatingDemo.value = true
  try {
    const { data } = await axios.post(`/central/tenants/${props.tenantId}/replicate-demo`, {
      source_tenant: 'farmaciabs',
      sync_catalog: true,
    })
    toast.success(data?.message || 'Entorno Demo replicado exitosamente.')
    emit('saved', subscription.value)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo replicar la BD hacia Demo.')
  } finally {
    isReplicatingDemo.value = false
  }
}

const requestDelete = () => {
  if (isMaster.value) return
  const target = props.tenantRow || {
    id: props.tenantId,
    company_name: subscription.value?.company_name || props.tenantId,
    database: props.tenantRow?.database,
    is_remote: Boolean(subscription.value?.is_remote),
  }
  isOpen.value = false
  emit('request-delete', target)
}

watch(
  () => [props.modelValue, props.tenantId],
  ([open, id]) => {
    if (open && id) {
      activeTab.value = 'general'
      loadClient(id)
    }
  },
)

watch(activeTab, (tab) => {
  if (tab === 'billing' && billingEmailForm.rate === null && !isLoadingRate.value) {
    loadDefaultCopRate()
  }
})
</script>

<template>
  <VNavigationDrawer
    v-model="isOpen"
    location="end"
    temporary
    width="640"
    class="saas-client-drawer"
  >
    <div class="d-flex flex-column h-100">
      <!-- Cabecera fija -->
      <div class="pa-5 border-b">
        <div class="d-flex align-start justify-space-between ga-3">
          <div class="d-flex align-center ga-3 overflow-hidden">
            <VAvatar
              size="48"
              rounded="lg"
              color="primary"
              variant="tonal"
              class="flex-shrink-0"
            >
              <VImg
                v-if="subscription?.logo_url"
                :src="subscription.logo_url"
                :alt="subscription?.company_name || tenantId"
                cover
              />
              <span v-else class="text-subtitle-1 font-weight-bold">
                {{ companyInitials }}
              </span>
            </VAvatar>

            <div class="overflow-hidden">
              <div class="d-flex align-center ga-2 flex-wrap">
                <h3 class="text-h6 font-weight-bold mb-0 text-truncate">
                  {{ subscription?.company_name || tenantId }}
                </h3>
                <VChip
                  size="x-small"
                  :color="isMaster ? 'primary' : statusBadgeMeta.color"
                  variant="tonal"
                  class="font-weight-medium"
                >
                  {{ isMaster ? 'Instancia Principal' : statusBadgeMeta.label }}
                </VChip>
              </div>
              <div class="d-flex align-center ga-2 text-caption text-medium-emphasis mt-1 flex-wrap">
                <span>{{ tenantId }}</span>
                <VChip
                  v-if="subscription?.vertical"
                  size="x-small"
                  variant="tonal"
                  :color="verticalMeta.color"
                  :prepend-icon="verticalMeta.icon"
                >
                  {{ verticalMeta.label }}
                </VChip>
                <a
                  v-if="subscription"
                  :href="primaryUrl"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="text-primary text-decoration-none d-inline-flex align-center ga-1"
                >
                  <span>Abrir sitio</span>
                  <VIcon icon="tabler-external-link" size="12" />
                </a>
              </div>
            </div>
          </div>

          <VBtn
            icon="tabler-x"
            variant="text"
            size="small"
            aria-label="Cerrar ficha de cliente"
            @click="isOpen = false"
          />
        </div>
      </div>

      <!-- Pestañas -->
      <VTabs
        v-model="activeTab"
        density="compact"
        color="primary"
        class="border-b px-3 flex-shrink-0"
      >
        <VTab value="general" prepend-icon="tabler-settings" class="text-none">
          General
        </VTab>
        <VTab
          v-if="!isMaster"
          value="billing"
          prepend-icon="tabler-file-invoice"
          class="text-none"
        >
          Cobro
        </VTab>
        <VTab value="domains" prepend-icon="tabler-world" class="text-none">
          Dominios
        </VTab>
        <VTab
          v-if="!isMaster"
          value="actions"
          prepend-icon="tabler-shield-cog"
          class="text-none"
        >
          Control
        </VTab>
      </VTabs>

      <!-- Cuerpo -->
      <div class="flex-grow-1 overflow-y-auto pa-5">
        <div v-if="isLoading">
          <VSkeletonLoader type="article, list-item-two-line, list-item-two-line, actions" />
        </div>

        <VWindow v-else-if="subscription" v-model="activeTab">
          <!-- Pestaña 1: General -->
          <VWindowItem value="general">
            <VAlert
              v-if="isMaster"
              type="info"
              variant="tonal"
              icon="tabler-shield-lock"
              class="mb-4"
            >
              <strong>Instancia principal protegida.</strong>
              Sus parámetros comerciales no pueden suspenderse ni vencerse.
            </VAlert>

            <!-- Logo exclusivo consola SaaS -->
            <VSheet border rounded="lg" class="pa-3 mb-4">
              <div class="d-flex align-center justify-space-between ga-3 flex-wrap">
                <div class="d-flex align-center ga-3">
                  <VAvatar size="56" rounded="lg" color="primary" variant="tonal">
                    <VImg
                      v-if="subscription.logo_url"
                      :src="subscription.logo_url"
                      :alt="form.company_name || tenantId"
                      cover
                    />
                    <span v-else class="text-h6 font-weight-bold">
                      {{ companyInitials }}
                    </span>
                  </VAvatar>
                  <div>
                    <div class="text-subtitle-2 font-weight-bold">
                      Logo del cliente
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      PNG, JPG o WEBP (máx. 2 MB). Solo visible en consola SaaS.
                    </div>
                  </div>
                </div>

                <div class="d-flex align-center ga-2">
                  <input
                    ref="logoInputRef"
                    type="file"
                    accept="image/png,image/jpeg,image/webp"
                    class="d-none"
                    @change="handleLogoSelected"
                  >
                  <VBtn
                    variant="outlined"
                    color="primary"
                    size="small"
                    prepend-icon="tabler-upload"
                    class="text-none"
                    :loading="isUploadingLogo"
                    :disabled="isMaster || isUploadingLogo"
                    @click="triggerLogoPicker"
                  >
                    {{ subscription.logo_url ? 'Cambiar' : 'Subir logo' }}
                  </VBtn>
                  <VBtn
                    v-if="subscription.logo_url"
                    variant="text"
                    color="error"
                    size="small"
                    icon="tabler-trash"
                    aria-label="Eliminar logo"
                    :loading="isDeletingLogo"
                    :disabled="isMaster || isDeletingLogo"
                    @click="handleDeleteLogo"
                  />
                </div>
              </div>
            </VSheet>

            <VRow>
              <VCol cols="12">
                <VTextField
                  v-model="form.company_name"
                  label="Nombre de la empresa"
                  variant="outlined"
                  density="compact"
                  :disabled="isMaster"
                  :error-messages="errors.company_name"
                />
              </VCol>

              <VCol cols="12" sm="6">
                <VSelect
                  v-model="form.plan_code"
                  :items="planOptions"
                  label="Plan"
                  variant="outlined"
                  density="compact"
                  :disabled="isMaster"
                  :error-messages="errors.plan_code"
                />
              </VCol>

              <VCol cols="12" sm="6">
                <VSelect
                  v-model="form.billing_cycle"
                  :items="billingCycleOptions"
                  label="Ciclo de facturación"
                  variant="outlined"
                  density="compact"
                  :disabled="isMaster"
                  :error-messages="errors.billing_cycle"
                />
              </VCol>

              <VCol cols="12" sm="6">
                <VTextField
                  v-model.number="form.price_agreed_usd"
                  label="Precio acordado (USD)"
                  type="number"
                  min="0"
                  step="0.01"
                  prefix="$"
                  variant="outlined"
                  density="compact"
                  :disabled="isMaster"
                  :error-messages="errors.price_agreed_usd"
                />
              </VCol>

              <VCol cols="12" sm="6">
                <VSelect
                  v-model="form.status"
                  :items="statusOptions"
                  label="Estado"
                  variant="outlined"
                  density="compact"
                  :disabled="isMaster"
                  :error-messages="errors.status"
                />
              </VCol>

              <VCol cols="12" sm="6">
                <VTextField
                  v-model="form.created_at"
                  label="Fecha de inicio / ingreso"
                  type="date"
                  variant="outlined"
                  density="compact"
                  :disabled="isMaster"
                  :error-messages="errors.created_at"
                />
              </VCol>

              <VCol cols="12" sm="6">
                <VTextField
                  v-model="form.current_period_ends_at"
                  label="Vencimiento actual"
                  type="date"
                  variant="outlined"
                  density="compact"
                  :disabled="isMaster"
                  :error-messages="errors.current_period_ends_at"
                />
              </VCol>

              <VCol v-if="form.status === 'trial'" cols="12" sm="6">
                <VTextField
                  v-model="form.trial_ends_at"
                  label="Fin del periodo de prueba"
                  type="date"
                  variant="outlined"
                  density="compact"
                  :disabled="isMaster"
                  :error-messages="errors.trial_ends_at"
                />
              </VCol>

              <VCol v-if="form.status === 'grace'" cols="12" sm="6">
                <VTextField
                  v-model="form.grace_ends_at"
                  label="Fin del periodo de gracia"
                  type="date"
                  variant="outlined"
                  density="compact"
                  :disabled="isMaster"
                  :error-messages="errors.grace_ends_at || errors.grace_period_ends_at"
                />
              </VCol>

              <VCol cols="12">
                <VDivider class="my-1" />
              </VCol>

              <VCol cols="12" sm="4">
                <VTextField
                  v-model="form.contact_name"
                  label="Contacto"
                  variant="outlined"
                  density="compact"
                  :disabled="isMaster"
                  :error-messages="errors.contact_name"
                />
              </VCol>

              <VCol cols="12" sm="4">
                <VTextField
                  v-model="form.contact_email"
                  label="Correo de cobro"
                  type="email"
                  placeholder="cliente@empresa.com"
                  variant="outlined"
                  density="compact"
                  :disabled="isMaster"
                  :error-messages="errors.contact_email"
                />
              </VCol>

              <VCol cols="12" sm="4">
                <VTextField
                  v-model="form.contact_phone"
                  label="Teléfono / WhatsApp"
                  variant="outlined"
                  density="compact"
                  :disabled="isMaster"
                  :error-messages="errors.contact_phone"
                />
              </VCol>

              <VCol cols="12">
                <VSelect
                  v-model="form.seller_id"
                  :items="sellerOptions"
                  label="Vendedor asignado"
                  placeholder="Sin asignar"
                  variant="outlined"
                  density="compact"
                  clearable
                  :disabled="isMaster"
                  :error-messages="errors.seller_id"
                />
              </VCol>

              <VCol v-if="hasSellerChanged && !isMaster" cols="12">
                <VTextField
                  v-model="form.seller_assignment_reason"
                  label="Motivo del cambio de vendedor"
                  placeholder="Ej. Reasignación comercial, alta de cartera..."
                  variant="outlined"
                  density="compact"
                  :error-messages="errors.seller_assignment_reason"
                />
              </VCol>

              <VCol cols="12" sm="6">
                <VSwitch
                  v-model="form.can_create_branches"
                  label="Autorizar sucursales (Multisede)"
                  color="primary"
                  density="compact"
                  hide-details
                  :disabled="isMaster"
                />
              </VCol>

              <VCol v-if="form.can_create_branches" cols="12" sm="6">
                <VTextField
                  v-model.number="form.max_branches"
                  label="Límite de sucursales"
                  type="number"
                  min="1"
                  variant="outlined"
                  density="compact"
                  :disabled="isMaster"
                  :error-messages="errors.max_branches"
                />
              </VCol>

              <VCol cols="12">
                <VSwitch
                  v-model="form.auto_renew"
                  label="Renovación automática"
                  color="primary"
                  density="compact"
                  hide-details
                  :disabled="isMaster"
                />
              </VCol>

              <VCol cols="12">
                <VTextarea
                  v-model="form.notes"
                  label="Notas internas del cliente"
                  rows="3"
                  variant="outlined"
                  density="compact"
                  :error-messages="errors.notes"
                />
              </VCol>
            </VRow>
          </VWindowItem>

          <!-- Pestaña 2: Cobro y Facturación -->
          <VWindowItem value="billing">
            <VSheet border rounded="lg" class="pa-4 mb-4">
              <div class="d-flex flex-column flex-sm-row align-start align-sm-center justify-space-between ga-3">
                <div>
                  <div class="text-subtitle-2 font-weight-bold">
                    Estado de facturación
                  </div>
                  <div class="text-body-2 text-medium-emphasis mt-1">
                    Abiertas: <strong>{{ openInvoicesCount }}</strong> ·
                    Vencidas: <strong :class="overdueInvoicesCount > 0 ? 'text-error' : ''">{{ overdueInvoicesCount }}</strong>
                  </div>
                </div>
                <VBtn
                  color="primary"
                  variant="tonal"
                  prepend-icon="tabler-file-invoice"
                  class="text-none"
                  @click="openTenantInvoices"
                >
                  Ver facturas
                </VBtn>
              </div>
            </VSheet>

            <VSheet border rounded="lg" class="pa-4">
              <div class="d-flex align-center ga-2 mb-3">
                <VIcon icon="tabler-mail-forward" color="info" />
                <span class="text-subtitle-2 font-weight-bold">Enviar correo de cobro</span>
              </div>

              <VAlert type="info" variant="tonal" density="compact" class="mb-4">
                Plan: <strong>{{ subscription.plan_name || form.plan_code }}</strong> ·
                <strong>${{ Number(form.price_agreed_usd || 0).toFixed(2) }} USD</strong> ·
                Vence: <strong>{{ form.current_period_ends_at || 'Sin definir' }}</strong>
              </VAlert>

              <VRow>
                <VCol cols="12">
                  <VTextField
                    v-model="billingEmailForm.email"
                    label="Correo electrónico de destino *"
                    type="email"
                    placeholder="cliente@empresa.com"
                    prepend-inner-icon="tabler-mail"
                    variant="outlined"
                    density="compact"
                    hint="Si lo modificas, quedará guardado como correo de cobro del cliente."
                    persistent-hint
                  />
                </VCol>
                <VCol cols="12">
                  <VTextField
                    v-model.number="billingEmailForm.rate"
                    label="Tasa de cambio (COP)"
                    type="number"
                    min="1"
                    step="0.01"
                    prepend-inner-icon="tabler-currency-dollar"
                    variant="outlined"
                    density="compact"
                    :loading="isLoadingRate"
                    :disabled="isLoadingRate || isSendingEmail"
                    hint="Precargada desde Configuración Global SaaS."
                    persistent-hint
                  />
                </VCol>
              </VRow>

              <div class="d-flex justify-end mt-4">
                <VBtn
                  color="info"
                  variant="flat"
                  prepend-icon="tabler-send"
                  class="text-none"
                  :loading="isSendingEmail"
                  :disabled="isSendingEmail || isLoadingRate"
                  @click="sendBillingEmail"
                >
                  Enviar correo
                </VBtn>
              </div>
            </VSheet>
          </VWindowItem>

          <!-- Pestaña 3: Dominios -->
          <VWindowItem value="domains">
            <div class="mb-4">
              <div class="text-subtitle-2 font-weight-bold mb-2">
                Dominios y subdominios activos
              </div>
              <div v-if="activeDomains.length > 0" class="d-flex flex-column ga-2">
                <div
                  v-for="d in activeDomains"
                  :key="d.id || d.domain"
                  class="d-flex align-center justify-space-between pa-3 border rounded-lg"
                >
                  <div class="d-flex align-center ga-2 overflow-hidden">
                    <VIcon icon="tabler-world" size="18" color="primary" />
                    <a
                      :href="'https://' + d.domain"
                      target="_blank"
                      rel="noopener noreferrer"
                      class="text-decoration-none text-primary font-weight-bold text-body-2 text-truncate"
                    >
                      {{ d.domain }}
                    </a>
                  </div>
                  <VBtn
                    v-if="activeDomains.length > 1"
                    icon="tabler-trash"
                    size="x-small"
                    variant="text"
                    color="error"
                    aria-label="Eliminar dominio"
                    :disabled="isDeletingDomain"
                    @click="handleRemoveDomain(d)"
                  />
                </div>
              </div>
              <div v-else class="text-caption text-medium-emphasis">
                Responde por defecto a {{ tenantId }}.tovaerp.com.
              </div>
            </div>

            <VDivider class="my-4" />

            <div>
              <div class="text-subtitle-2 font-weight-bold mb-2">
                Agregar dominio personalizado
              </div>
              <div class="d-flex flex-column flex-sm-row ga-2 align-stretch align-sm-start">
                <VTextField
                  v-model="newDomainInput"
                  label="Nuevo dominio o subdominio"
                  placeholder="mifarmacia.com"
                  variant="outlined"
                  density="compact"
                  prepend-inner-icon="tabler-plus"
                  class="flex-grow-1"
                  :error-messages="domainError"
                  @keyup.enter="handleAddDomain"
                />
                <VBtn
                  color="primary"
                  variant="flat"
                  prepend-icon="tabler-plus"
                  class="text-none"
                  :loading="isAddingDomain"
                  :disabled="isAddingDomain || !newDomainInput.trim()"
                  @click="handleAddDomain"
                >
                  Agregar
                </VBtn>
              </div>
            </div>
          </VWindowItem>

          <!-- Pestaña 4: Acciones y Control -->
          <VWindowItem value="actions">
            <div class="d-flex flex-column ga-4">
              <VSheet border rounded="lg" class="pa-4">
                <div class="d-flex flex-column flex-sm-row align-start align-sm-center justify-space-between ga-3">
                  <div>
                    <div class="text-subtitle-2 font-weight-bold">
                      Estado de acceso
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      {{ isSuspended
                        ? 'La empresa tiene el acceso restringido actualmente.'
                        : 'La empresa opera con normalidad.'
                      }}
                    </div>
                  </div>
                  <VBtn
                    :color="isSuspended ? 'success' : 'warning'"
                    variant="tonal"
                    :prepend-icon="isSuspended ? 'tabler-lock-open' : 'tabler-lock'"
                    class="text-none"
                    :loading="isTogglingStatus"
                    :disabled="isTogglingStatus"
                    @click="handleToggleStatus"
                  >
                    {{ isSuspended ? 'Reactivar acceso' : 'Suspender acceso' }}
                  </VBtn>
                </div>
              </VSheet>

              <VSheet border rounded="lg" class="pa-4">
                <VSwitch
                  v-model="form.is_remote"
                  label="Instancia remota / híbrida"
                  color="info"
                  density="compact"
                  hide-details
                  :disabled="isMaster"
                />
                <div class="text-caption text-medium-emphasis mt-1">
                  Marca si este cliente opera fuera del servidor principal. Guarda los cambios en la pestaña General para aplicar.
                </div>
              </VSheet>

              <VSheet v-if="isDemo" border rounded="lg" class="pa-4">
                <div class="d-flex flex-column flex-sm-row align-start align-sm-center justify-space-between ga-3">
                  <div>
                    <div class="text-subtitle-2 font-weight-bold">
                      Entorno Demo
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      Replica datos desde Farmacia BS preservando los usuarios del entorno Demo.
                    </div>
                  </div>
                  <VBtn
                    color="info"
                    variant="outlined"
                    prepend-icon="tabler-database-share"
                    class="text-none"
                    :loading="isReplicatingDemo"
                    :disabled="isReplicatingDemo"
                    @click="handleReplicateDemo"
                  >
                    Replicar BD Demo
                  </VBtn>
                </div>
              </VSheet>

              <VSheet border rounded="lg" class="pa-4 border-error">
                <div class="d-flex flex-column flex-sm-row align-start align-sm-center justify-space-between ga-3">
                  <div>
                    <div class="text-subtitle-2 font-weight-bold text-error">
                      Zona de peligro
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      Elimina la empresa, sus dominios y su base de datos previa doble confirmación.
                    </div>
                  </div>
                  <VBtn
                    color="error"
                    variant="outlined"
                    prepend-icon="tabler-trash"
                    class="text-none"
                    @click="requestDelete"
                  >
                    Eliminar empresa
                  </VBtn>
                </div>
              </VSheet>
            </div>
          </VWindowItem>
        </VWindow>
      </div>

      <!-- Pie -->
      <div class="pa-4 border-t d-flex justify-end ga-2 flex-shrink-0">
        <VBtn variant="outlined" class="text-none" @click="isOpen = false">
          Cerrar
        </VBtn>
        <VBtn
          v-if="activeTab === 'general' && !isMaster"
          color="primary"
          class="text-none"
          :disabled="isSaving || isLoading"
          :loading="isSaving"
          prepend-icon="tabler-device-floppy"
          @click="saveGeneral"
        >
          Guardar cambios
        </VBtn>
      </div>
    </div>
  </VNavigationDrawer>
</template>

<style scoped>
.border-b {
  border-block-end: 1px solid rgba(var(--v-border-color), 0.12);
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), 0.12);
}

.border-error {
  border-color: rgba(var(--v-theme-error), 0.5) !important;
}
</style>
