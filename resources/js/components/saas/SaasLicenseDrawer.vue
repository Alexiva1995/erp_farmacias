<script setup>
import { ref, reactive, computed, watch } from 'vue'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'
import { getVerticalBadge } from '@/composables/useSaasHelpers'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  tenantId: {
    type: String,
    default: '',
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

const emit = defineEmits(['update:modelValue', 'saved'])

const isOpen = computed({
  get: () => props.modelValue,
  set: (val) => emit('update:modelValue', val),
})

const isLoading = ref(false)
const isSaving = ref(false)
const isRegeneratingKey = ref(false)
const errors = ref({})
const subscription = ref(null)
const customModuleKey = ref('')

// Catálogo base de módulos SaaS activos (excluye módulos retirados como 'wholesale')
const knownModules = [
  { key: 'pharmacy', label: 'Farmacia' },
  { key: 'restaurant', label: 'Restaurante' },
  { key: 'minimarket', label: 'Minimarket' },
  { key: 'sports_rental', label: 'Alquiler Deportivo' },
  { key: 'inventory', label: 'Inventario' },
  { key: 'tpv', label: 'TPV / Caja' },
  { key: 'invoices', label: 'Facturación' },
  { key: 'crm', label: 'CRM' },
  { key: 'rrhh', label: 'RRHH' },
  { key: 'finances', label: 'Finanzas' },
  { key: 'bi', label: 'BI / Reportes' },
  { key: 'ecommerce', label: 'E-commerce' },
  { key: 'telegram', label: 'Telegram' },
  { key: 'ia_assistant', label: 'Asistente IA' },
  { key: 'reservations', label: 'Reservas' },
  { key: 'lottery', label: 'Lotería' },
]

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
  plan_code: 'basic',
  billing_cycle: 'monthly',
  status: 'active',
  price_agreed_usd: 0,
  created_at: '',
  starts_at: '',
  trial_ends_at: '',
  current_period_ends_at: '',
  grace_ends_at: '',
  max_users: 5,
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

// Contrato único para module_overrides: mapa asociativo { [moduleKey]: boolean }
// true = forzar habilitado, false = forzar deshabilitado, ausente = hereda del plan
const moduleOverrides = ref({})

const isMaster = computed(() => Boolean(subscription.value?.is_master))

const verticalMeta = computed(() =>
  getVerticalBadge(subscription.value?.vertical || 'pharmacy'),
)

const copyLicenseKey = async () => {
  const key = subscription.value?.license_key
  if (!key) return
  try {
    await navigator.clipboard.writeText(key)
    toast.success('Llave de licencia copiada al portapapeles')
  } catch {
    toast.info(key)
  }
}

const regenerateLicenseKey = async () => {
  if (!props.tenantId || isMaster.value || isRegeneratingKey.value) return
  const companyLabel = subscription.value?.company_name || props.tenantId
  const confirmed = await confirmDialog({
    title: `¿Regenerar llave de licencia para "${companyLabel}"?`,
    text: 'La llave anterior quedará revocada de inmediato.',
    icon: 'question',
    confirmButtonText: 'Sí, generar nueva llave',
    cancelButtonText: 'Cancelar',
  })
  if (!confirmed) return

  isRegeneratingKey.value = true
  try {
    const { data } = await axios.post(`/central/tenants/${props.tenantId}/regenerate-key`)
    if (data?.data) {
      subscription.value = {
        ...(subscription.value || {}),
        ...data.data,
      }
    }
    toast.success(data?.message || 'Nueva llave generada')
    emit('saved', subscription.value)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo regenerar la llave')
  } finally {
    isRegeneratingKey.value = false
  }
}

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

const allModuleKeys = computed(() => {
  const keys = knownModules.map(m => m.key)
  Object.keys(moduleOverrides.value).forEach((key) => {
    if (key && key !== 'wholesale' && !keys.includes(key)) {
      keys.push(key)
    }
  })
  return keys.map(key => {
    const found = knownModules.find(m => m.key === key)
    return { key, label: found ? found.label : key }
  })
})

/**
 * Normaliza formatos heredados de module_overrides al contrato único { [clave]: boolean }.
 */
const normalizeOverrides = (raw) => {
  const result = {}
  if (!raw) return result

  if (Array.isArray(raw)) {
    raw.forEach((mod) => {
      const k = String(mod || '').trim().toLowerCase()
      if (k && k !== 'wholesale') result[k] = true
    })
    return result
  }

  if (typeof raw === 'object') {
    if (Array.isArray(raw.enable) || Array.isArray(raw.disable)) {
      ;(raw.enable || []).forEach((mod) => {
        const k = String(mod || '').trim().toLowerCase()
        if (k && k !== 'wholesale') result[k] = true
      })
      ;(raw.disable || []).forEach((mod) => {
        const k = String(mod || '').trim().toLowerCase()
        if (k && k !== 'wholesale') result[k] = false
      })
      return result
    }

    Object.entries(raw).forEach(([key, val]) => {
      const k = String(key || '').trim().toLowerCase()
      if (k && k !== 'wholesale') {
        result[k] = Boolean(val)
      }
    })
  }

  return result
}

const getModuleState = (key) => {
  if (Object.prototype.hasOwnProperty.call(moduleOverrides.value, key)) {
    return moduleOverrides.value[key] ? 'enable' : 'disable'
  }
  return 'inherit'
}

const setModuleState = (key, state) => {
  if (isMaster.value) return
  const next = { ...moduleOverrides.value }
  if (state === 'inherit') {
    delete next[key]
  } else {
    next[key] = state === 'enable'
  }
  moduleOverrides.value = next
}

const addCustomModuleOverride = () => {
  const key = customModuleKey.value.trim().toLowerCase().replace(/[^a-z0-9_-]/g, '')
  if (!key) return
  if (key === 'wholesale') {
    toast.error('El módulo "wholesale" fue retirado y no puede habilitarse.')
    return
  }
  moduleOverrides.value = { ...moduleOverrides.value, [key]: true }
  customModuleKey.value = ''
}

const loadSubscription = async (id) => {
  if (!id) return
  isLoading.value = true
  errors.value = {}
  subscription.value = null
  try {
    const { data } = await axios.get(`/central/saas/subscriptions/${id}`)
    const sub = data?.data
    if (!sub) return
    subscription.value = sub
    Object.assign(form, {
      plan_code: sub.plan_code || 'basic',
      billing_cycle: sub.billing_cycle || 'monthly',
      status: sub.status || 'active',
      price_agreed_usd: Number(sub.price_agreed_usd ?? 0),
      created_at: sub.tenant_created_at || (sub.created_at ? String(sub.created_at).slice(0, 10) : ''),
      starts_at: sub.starts_at || '',
      trial_ends_at: sub.trial_ends_at || '',
      current_period_ends_at: sub.current_period_ends_at || '',
      grace_ends_at: sub.grace_ends_at || sub.grace_period_ends_at || '',
      max_users: sub.max_users ?? sub.effective_max_users ?? 5,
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
    moduleOverrides.value = normalizeOverrides(sub.module_overrides)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo cargar la ficha de licencia.')
    isOpen.value = false
  } finally {
    isLoading.value = false
  }
}

const saveSubscription = async () => {
  if (!props.tenantId) return
  isSaving.value = true
  errors.value = {}
  try {
    const overridesPayload = Object.keys(moduleOverrides.value).length > 0
      ? moduleOverrides.value
      : null

    const payload = {
      plan_code: form.plan_code,
      billing_cycle: form.billing_cycle,
      status: form.status,
      price_agreed_usd: Number(form.price_agreed_usd || 0),
      created_at: form.created_at || null,
      starts_at: form.starts_at || null,
      trial_ends_at: form.trial_ends_at || null,
      current_period_ends_at: form.current_period_ends_at || null,
      grace_ends_at: form.grace_ends_at || null,
      grace_period_ends_at: form.grace_ends_at || null,
      max_users: form.max_users ? Number(form.max_users) : null,
      max_branches: form.max_branches ? Number(form.max_branches) : null,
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
      module_overrides: overridesPayload,
      notes: form.notes || null,
    }

    const { data } = await axios.put(`/central/saas/subscriptions/${props.tenantId}`, payload)
    toast.success('Licencia actualizada exitosamente.')
    subscription.value = data?.data || subscription.value
    emit('saved', subscription.value)
    isOpen.value = false
  } catch (error) {
    if (error?.response?.status === 422 && error?.response?.data?.errors) {
      errors.value = error.response.data.errors
    }
    toast.error(error?.response?.data?.message || 'No se pudo actualizar la licencia.')
  } finally {
    isSaving.value = false
  }
}

watch(
  () => [props.modelValue, props.tenantId],
  ([open, id]) => {
    if (open && id) {
      loadSubscription(id)
    }
  },
)
</script>

<template>
  <VNavigationDrawer
    v-model="isOpen"
    location="end"
    temporary
    width="560"
    class="saas-license-drawer"
  >
    <div class="d-flex flex-column h-100">
      <!-- Cabecera -->
      <div class="pa-5 d-flex align-center justify-space-between border-b">
        <div>
          <div class="d-flex align-center ga-2">
            <VIcon icon="tabler-license" color="primary" />
            <h3 class="text-h6 font-weight-bold mb-0">
              Ficha de Licencia
            </h3>
            <VChip
              v-if="isMaster"
              size="x-small"
              color="primary"
              variant="flat"
              prepend-icon="tabler-shield-lock"
            >
              Instancia Principal
            </VChip>
          </div>
          <div class="d-flex align-center ga-2 text-caption text-medium-emphasis mt-1">
            <span>{{ subscription?.company_name || tenantId }} ({{ tenantId }})</span>
            <VChip
              v-if="subscription?.vertical"
              size="x-small"
              variant="tonal"
              :color="verticalMeta.color"
              :prepend-icon="verticalMeta.icon"
            >
              {{ verticalMeta.label }}
            </VChip>
          </div>
        </div>
        <VBtn icon="tabler-x" variant="text" size="small" @click="isOpen = false" />
      </div>

      <!-- Contenido -->
      <div class="flex-grow-1 overflow-y-auto pa-5">
        <div v-if="isLoading">
          <VSkeletonLoader type="article, list-item-two-line, list-item-two-line, actions" />
        </div>

        <template v-else-if="subscription">
          <!-- Protección visual para Instancia Principal -->
          <VAlert
            v-if="isMaster"
            type="info"
            variant="tonal"
            icon="tabler-shield-lock"
            class="mb-4"
          >
            <strong>Instancia principal protegida.</strong>
            No puede suspenderse, vencerse ni facturarse. Los parámetros de vigencia, estado y módulos están bloqueados por seguridad.
          </VAlert>

          <VAlert
            v-else-if="subscription.is_in_grace"
            type="warning"
            variant="tonal"
            class="mb-4"
          >
            En periodo de gracia. Días restantes de gracia: <strong>{{ subscription.grace_days_remaining ?? 0 }}</strong>.
          </VAlert>

          <!-- Bloque de llave de licencia (copiar y regenerar) -->
          <VSheet
            border
            rounded="lg"
            class="pa-3 mb-4 bg-surface"
          >
            <div class="d-flex flex-column flex-sm-row align-start align-sm-center justify-space-between ga-2">
              <div class="flex-grow-1 overflow-hidden">
                <div class="text-caption text-medium-emphasis d-flex align-center ga-1">
                  <VIcon icon="tabler-key" size="14" />
                  <span>Llave de licencia</span>
                </div>
                <div class="text-body-2 font-weight-medium text-high-emphasis text-truncate mt-1">
                  {{ subscription.license_key || 'Sin llave generada' }}
                </div>
              </div>
              <div class="d-flex align-center ga-1 flex-shrink-0">
                <VBtn
                  v-if="subscription.license_key"
                  variant="tonal"
                  color="primary"
                  size="small"
                  prepend-icon="tabler-copy"
                  class="text-none"
                  @click="copyLicenseKey"
                >
                  Copiar
                </VBtn>
                <VBtn
                  v-if="!isMaster"
                  variant="outlined"
                  color="secondary"
                  size="small"
                  prepend-icon="tabler-refresh"
                  class="text-none"
                  :loading="isRegeneratingKey"
                  :disabled="isRegeneratingKey"
                  @click="regenerateLicenseKey"
                >
                  Regenerar
                </VBtn>
              </div>
            </div>
          </VSheet>

          <VRow>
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
              <VSelect
                v-model="form.status"
                :items="statusOptions"
                label="Estado de licencia"
                variant="outlined"
                density="compact"
                :disabled="isMaster"
                :error-messages="errors.status"
              />
            </VCol>

            <VCol cols="12" sm="6">
              <VTextField
                v-model.number="form.price_agreed_usd"
                label="Tarifa acordada (USD)"
                type="number"
                min="0"
                step="0.01"
                variant="outlined"
                density="compact"
                :disabled="isMaster"
                :error-messages="errors.price_agreed_usd"
              />
            </VCol>

            <VCol cols="12" sm="6">
              <VTextField
                v-model="form.created_at"
                label="Fecha de ingreso"
                type="date"
                variant="outlined"
                density="compact"
                :disabled="isMaster"
                :error-messages="errors.created_at"
              />
            </VCol>

            <VCol cols="12" sm="6">
              <VTextField
                v-model="form.starts_at"
                label="Inicio de vigencia"
                type="date"
                variant="outlined"
                density="compact"
                :disabled="isMaster"
                :error-messages="errors.starts_at"
              />
            </VCol>

            <VCol cols="12" sm="6">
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

            <VCol cols="12" sm="6">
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

            <VCol cols="12" sm="6">
              <VTextField
                v-model.number="form.max_users"
                label="Límite de usuarios"
                type="number"
                min="1"
                variant="outlined"
                density="compact"
                :disabled="isMaster"
                :error-messages="errors.max_users"
              />
            </VCol>

            <VCol cols="12" sm="6">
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
                v-model="form.can_create_branches"
                label="Autorizar creación de sucursales (Multisede)"
                color="primary"
                density="compact"
                hide-details
                :disabled="isMaster"
              />
            </VCol>

            <VCol cols="12" sm="4">
              <VTextField
                v-model="form.contact_name"
                label="Nombre de contacto"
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
                placeholder="Ej. Reasignación comercial, renuncia, alta de cartera..."
                variant="outlined"
                density="compact"
                :error-messages="errors.seller_assignment_reason"
              />
            </VCol>

            <VCol cols="12" sm="6">
              <VSwitch
                v-model="form.auto_renew"
                label="Renovación automática"
                color="primary"
                density="compact"
                hide-details
                :disabled="isMaster"
              />
            </VCol>

            <VCol cols="12" sm="6">
              <VSwitch
                v-model="form.is_remote"
                label="Instancia remota / híbrida"
                color="info"
                density="compact"
                hide-details
                :disabled="isMaster"
              />
            </VCol>
          </VRow>

          <VDivider class="my-4" />

          <!-- Editor de módulos habilitados por licencia -->
          <div class="mb-2 d-flex align-center justify-space-between">
            <div>
              <div class="text-subtitle-2 font-weight-bold">
                Permisos de Módulos por Licencia
              </div>
              <div class="text-caption text-medium-emphasis">
                Activa o desactiva módulos específicos para esta empresa. La opción <strong>Plan</strong> mantiene la configuración base contratada.
              </div>
            </div>
          </div>

          <div class="d-flex ga-2 mb-3">
            <VTextField
              v-model="customModuleKey"
              label="Agregar clave de módulo personalizada"
              placeholder="ej. api_webhooks"
              density="compact"
              variant="outlined"
              hide-details
              :disabled="isMaster"
              @keyup.enter="addCustomModuleOverride"
            />
            <VBtn
              color="primary"
              variant="tonal"
              :disabled="isMaster || !customModuleKey.trim()"
              @click="addCustomModuleOverride"
            >
              Añadir
            </VBtn>
          </div>

          <VList density="compact" border class="rounded-lg mb-4">
            <VListItem v-for="mod in allModuleKeys" :key="mod.key">
              <VListItemTitle class="text-body-2 font-weight-medium">
                {{ mod.label }}
                <span class="text-caption text-medium-emphasis ms-1">({{ mod.key }})</span>
              </VListItemTitle>
              <template #append>
                <VBtnToggle
                  :model-value="getModuleState(mod.key)"
                  mandatory
                  density="compact"
                  variant="outlined"
                  divided
                  :disabled="isMaster"
                  @update:model-value="(val) => setModuleState(mod.key, val)"
                >
                  <VBtn value="inherit" size="x-small">Plan</VBtn>
                  <VBtn value="enable" size="x-small" color="success">On</VBtn>
                  <VBtn value="disable" size="x-small" color="error">Off</VBtn>
                </VBtnToggle>
              </template>
            </VListItem>
          </VList>

          <VTextarea
            v-model="form.notes"
            label="Notas internas de la licencia"
            rows="3"
            variant="outlined"
            density="compact"
            :error-messages="errors.notes"
          />
        </template>
      </div>

      <!-- Acciones inferiores -->
      <div class="pa-4 border-t d-flex justify-end ga-2">
        <VBtn variant="outlined" @click="isOpen = false">
          Cerrar
        </VBtn>
        <VBtn
          color="primary"
          :disabled="isMaster || isSaving || isLoading"
          :loading="isSaving"
          prepend-icon="tabler-device-floppy"
          @click="saveSubscription"
        >
          Guardar Ficha
        </VBtn>
      </div>
    </div>
  </VNavigationDrawer>
</template>
