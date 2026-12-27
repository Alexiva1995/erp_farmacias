<script setup>
import { ref, reactive, computed, watch } from 'vue'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'
import SaasCompensationRulesFields from '@/components/saas/SaasCompensationRulesFields.vue'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  seller: {
    type: Object,
    default: null,
  },
  globalCompensationRules: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isSaving = ref(false)
const isResettingPassword = ref(false)
const errors = ref({})

const commissionTypeOptions = [
  { title: 'Porcentaje sobre cobros (%)', value: 'percentage' },
  { title: 'Monto fijo por periodo (USD)', value: 'fixed' },
  { title: 'Alianza Comercial (Escalonado por Cartera)', value: 'tiered_portfolio' },
]

const defaultMilestoneSteps = () => ([
  { min_active_clients: 10, bonus_usd: 50 },
  { min_active_clients: 20, bonus_usd: 100 },
  { min_active_clients: 30, bonus_usd: 150 },
  { min_active_clients: 40, bonus_usd: 200 },
  { min_active_clients: 50, bonus_usd: 250 },
])

const defaultMonthlyCapTiers = () => ([
  { min_active_clients: 20, max_days_per_month: 6 },
  { min_active_clients: 30, max_days_per_month: 8 },
])

const cloneDefaultRules = (source = null) => {
  const base = source || props.globalCompensationRules || {
    closing: { enabled: true, type: 'percentage', value: 100 },
    recurring: { enabled: true, base_rate_percent: 15, tiers: [{ min_active_clients: 30, rate_percent: 20 }] },
    milestones: {
      enabled: true,
      every_n_active_clients: 10,
      bonus_usd: 50,
      bonus_mode: 'cumulative',
      max_milestones: 5,
      steps: defaultMilestoneSteps(),
    },
    per_diem: {
      enabled: true,
      daily_amount_usd: 15,
      min_validated_visits: 5,
      min_active_clients_to_activate: 0,
      base_monthly_days_cap: 4,
      monthly_cap_tiers: defaultMonthlyCapTiers(),
      activation_condition: 'Mínimo 5 farmacias visitadas en el mismo día, registradas con nombre, hora y foto/captura.',
    },
  }

  return {
    closing: { ...(base.closing || {}) },
    recurring: {
      ...(base.recurring || {}),
      tiers: Array.isArray(base.recurring?.tiers) ? base.recurring.tiers.map(t => ({ ...t })) : [],
    },
    milestones: {
      ...(base.milestones || {}),
      steps: Array.isArray(base.milestones?.steps) && base.milestones.steps.length
        ? base.milestones.steps.map(s => ({ ...s }))
        : defaultMilestoneSteps(),
    },
    per_diem: {
      ...(base.per_diem || {}),
      base_monthly_days_cap: base.per_diem?.base_monthly_days_cap ?? 4,
      monthly_cap_tiers: Array.isArray(base.per_diem?.monthly_cap_tiers) && base.per_diem.monthly_cap_tiers.length
        ? base.per_diem.monthly_cap_tiers.map(c => ({ ...c }))
        : defaultMonthlyCapTiers(),
    },
  }
}

const form = reactive({
  name: '',
  document_number: '',
  email: '',
  phone: '',
  commission_type: 'percentage',
  commission_value: 10,
  monthly_goal_usd: 0,
  is_active: true,
  notes: '',
  access_enabled: true,
  use_custom_compensation: false,
  compensation_rules: cloneDefaultRules(),
})

const isEditing = computed(() => Boolean(props.seller?.id))

const editingAccessUser = computed(() => props.seller?.access_user || null)

const commissionValueLabel = computed(() => {
  if (form.commission_type === 'fixed') return 'Monto fijo USD *'
  if (form.commission_type === 'tiered_portfolio') return 'Valor base (usa reglas)'
  return 'Porcentaje (%) *'
})

const compensationToggleHint = computed(() =>
  form.use_custom_compensation
    ? 'Activado: este asesor usará sus propias reglas de compensación.'
    : 'Si está desactivado, aplica las reglas globales de compensación.',
)

const headerTitle = computed(() =>
  isEditing.value ? 'Editar Vendedor SaaS' : 'Nuevo Vendedor SaaS',
)

const headerSubtitle = computed(() =>
  isEditing.value
    ? `Código: ${props.seller?.code || '—'} · Perfil comercial y acceso`
    : 'Registro de asesor comercial, acceso automático y reglas de compensación',
)

const resetFormFromProps = () => {
  errors.value = {}

  if (props.seller?.id) {
    Object.assign(form, {
      name: props.seller.name || '',
      document_number: props.seller.document_number || '',
      email: props.seller.email || '',
      phone: props.seller.phone || '',
      commission_type: props.seller.commission_type || 'percentage',
      commission_value: Number(props.seller.commission_value || 0),
      monthly_goal_usd: Number(props.seller.monthly_goal_usd || 0),
      is_active: Boolean(props.seller.is_active),
      notes: props.seller.notes || '',
      access_enabled: Boolean(props.seller.access_enabled),
      use_custom_compensation: Boolean(props.seller.has_custom_compensation),
      compensation_rules: cloneDefaultRules(props.seller.compensation_rules),
    })
  } else {
    Object.assign(form, {
      name: '',
      document_number: '',
      email: '',
      phone: '',
      commission_type: 'percentage',
      commission_value: 10,
      monthly_goal_usd: 0,
      is_active: true,
      notes: '',
      access_enabled: true,
      use_custom_compensation: false,
      compensation_rules: cloneDefaultRules(),
    })
  }
}

const close = () => {
  emit('update:modelValue', false)
}

const saveSeller = async () => {
  isSaving.value = true
  errors.value = {}
  try {
    const cleanDocument = String(form.document_number || '').trim()
    const payload = {
      name: form.name,
      document_number: cleanDocument || null,
      email: form.email || null,
      phone: form.phone || null,
      commission_type: form.commission_type,
      commission_value: form.commission_value,
      monthly_goal_usd: form.monthly_goal_usd,
      is_active: form.is_active,
      notes: form.notes || null,
      access_enabled: form.access_enabled,
      use_custom_compensation: form.use_custom_compensation,
      compensation_rules: form.use_custom_compensation ? form.compensation_rules : null,
    }

    if (!isEditing.value) {
      // Al crear, siempre se genera el usuario Asesor Comercial con correo y cédula
      payload.access_mode = 'create'
      payload.create_access_user = true
      payload.access_email = form.email
      payload.access_password = cleanDocument.replace(/\D+/g, '') || cleanDocument
      payload.generate_password = false
    }

    let responseData
    if (isEditing.value) {
      const { data } = await axios.put(`/central/saas/sellers/${props.seller.id}`, payload)
      responseData = data?.data
      toast.success('Vendedor actualizado exitosamente.')
    } else {
      const { data } = await axios.post('/central/saas/sellers', payload)
      responseData = data?.data
      toast.success('Vendedor creado exitosamente.')
    }

    close()
    emit('saved', {
      seller: responseData,
      fallbackName: form.name,
      fallbackEmail: form.email || '',
    })
  } catch (error) {
    if (error?.response?.status === 422 && error?.response?.data?.errors) {
      errors.value = error.response.data.errors
      const firstErr = Object.values(error.response.data.errors).flat()[0]
      toast.error(firstErr || error?.response?.data?.message || 'Revisa los campos marcados.')
    } else {
      toast.error(error?.response?.data?.message || 'No se pudo guardar el vendedor.')
    }
  } finally {
    isSaving.value = false
  }
}

const resetSellerPassword = async () => {
  if (!isEditing.value) return
  const confirmed = await confirmDialog({
    title: 'Restablecer contraseña',
    text: 'Se generará una nueva contraseña temporal para este vendedor. ¿Deseas continuar?',
    confirmButtonText: 'Sí, generar',
  })
  if (!confirmed) return

  isResettingPassword.value = true
  try {
    const { data } = await axios.post(`/central/saas/sellers/${props.seller.id}/reset-access-password`, {
      generate_password: true,
    })
    const info = data?.data || {}
    toast.success('Contraseña de acceso restablecida exitosamente.')
    if (info.generated_password) {
      emit('saved', {
        passwordOnly: true,
        credentials: {
          name: form.name,
          email: info.email || form.email || '',
          username: info.username || '',
          password: info.generated_password,
        },
      })
    }
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo restablecer la contraseña.')
  } finally {
    isResettingPassword.value = false
  }
}

watch(
  () => props.modelValue,
  (open) => {
    if (!open) return
    resetFormFromProps()
  },
)
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="820px"
    persistent
    scrollable
    content-class="d-flex"
    :fullscreen="$vuetify.display.xs"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard
      :class="[$vuetify.display.xs ? 'rounded-0 d-flex flex-column h-100' : 'detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column']"
      :style="$vuetify.display.xs ? undefined : 'max-block-size: 92vh;'"
    >
      <VCardTitle class="pa-0 flex-shrink-0">
        <div :class="[$vuetify.display.xs ? 'pa-2' : 'py-3 px-5', 'header-gradient d-flex align-center shadow-sm']">
          <VAvatar
            color="white"
            variant="flat"
            :size="$vuetify.display.xs ? 34 : 40"
            class="me-3 elevation-1 rounded-lg"
          >
            <VIcon
              :icon="isEditing ? 'tabler-user-edit' : 'tabler-user-plus'"
              :size="$vuetify.display.xs ? 20 : 24"
              class="modal-avatar-icon"
            />
          </VAvatar>
          <div class="d-flex flex-column leading-none">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
              {{ headerTitle }}
            </h2>
            <div class="d-flex align-center gap-2 mt-1">
              <span
                class="text-white opacity-75 uppercase font-weight-bold"
                style="font-size: 0.65rem; letter-spacing: 0.05em;"
              >
                {{ headerSubtitle }}
              </span>
            </div>
          </div>
          <VSpacer />
          <VBtn
            icon="tabler-x"
            variant="tonal"
            color="white"
            size="small"
            class="rounded-lg"
            :disabled="isSaving"
            @click="close"
          />
        </div>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-5 overflow-y-auto seller-dialog-body">
        <VForm @submit.prevent="saveSeller">
            <!-- Sección 1: Datos del vendedor -->
            <div class="text-subtitle-2 font-weight-bold text-primary mb-3">
              Datos Generales y Comisión Base
            </div>

            <VRow dense>
              <VCol cols="12" sm="8" class="mb-2">
                <VTextField
                  v-model="form.name"
                  label="Nombre completo *"
                  placeholder="Ej. María González"
                  variant="outlined"
                  density="comfortable"
                  :disabled="isSaving"
                  :error-messages="errors.name"
                  hide-details="auto"
                />
              </VCol>
              <VCol cols="12" sm="4" class="mb-2">
                <VTextField
                  v-model="form.document_number"
                  label="Cédula *"
                  placeholder="Ej. 12345678"
                  prepend-inner-icon="tabler-id"
                  variant="outlined"
                  density="comfortable"
                  :disabled="isSaving"
                  :error-messages="errors.document_number"
                  hint="Contraseña inicial de acceso."
                  persistent-hint
                />
              </VCol>
              <VCol cols="12" sm="6" class="mb-2">
                <VTextField
                  v-model="form.email"
                  label="Correo electrónico *"
                  placeholder="asesor@tovaerp.com"
                  type="email"
                  prepend-inner-icon="tabler-mail"
                  variant="outlined"
                  density="comfortable"
                  :disabled="isSaving"
                  :error-messages="errors.email"
                  hint="Será el usuario para iniciar sesión."
                  persistent-hint
                />
              </VCol>
              <VCol cols="12" sm="6" class="mb-2">
                <VTextField
                  v-model="form.phone"
                  label="Teléfono"
                  placeholder="+58 412 000 0000"
                  variant="outlined"
                  density="comfortable"
                  :disabled="isSaving"
                  :error-messages="errors.phone"
                  hide-details="auto"
                />
              </VCol>
              <VCol cols="12" sm="6" class="mb-2">
                <VSelect
                  v-model="form.commission_type"
                  :items="commissionTypeOptions"
                  label="Tipo de comisión *"
                  variant="outlined"
                  density="comfortable"
                  :disabled="isSaving"
                  :error-messages="errors.commission_type"
                  hide-details="auto"
                />
              </VCol>
              <VCol cols="12" sm="6" class="mb-2">
                <VTextField
                  v-model.number="form.commission_value"
                  :disabled="isSaving || form.commission_type === 'tiered_portfolio'"
                  :label="commissionValueLabel"
                  type="number"
                  min="0"
                  step="0.01"
                  variant="outlined"
                  density="comfortable"
                  :error-messages="errors.commission_value"
                  hide-details="auto"
                />
              </VCol>
              <VCol cols="12" sm="6" class="mb-2">
                <VTextField
                  v-model.number="form.monthly_goal_usd"
                  label="Meta mensual (USD)"
                  type="number"
                  min="0"
                  step="0.01"
                  prefix="$"
                  variant="outlined"
                  density="comfortable"
                  :disabled="isSaving"
                  :error-messages="errors.monthly_goal_usd"
                  hide-details="auto"
                />
              </VCol>
              <VCol cols="12" sm="6" class="d-flex align-center mb-2">
                <VSwitch
                  v-model="form.is_active"
                  color="success"
                  label="Vendedor activo"
                  :disabled="isSaving"
                  hide-details
                />
              </VCol>
            </VRow>

            <VDivider class="my-4" />

            <!-- Sección 2: Acceso de usuario (Asesor Comercial) -->
            <template v-if="isEditing">
              <div class="d-flex flex-wrap align-center justify-space-between ga-2 mb-3">
                <div class="text-subtitle-2 font-weight-bold text-primary">
                  Acceso de Usuario (Asesor Comercial)
                </div>
                <div class="d-flex align-center ga-3">
                  <VSwitch
                    v-model="form.access_enabled"
                    color="success"
                    density="compact"
                    label="Acceso habilitado"
                    :disabled="isSaving"
                    hide-details
                  />
                  <VBtn
                    v-if="editingAccessUser"
                    size="small"
                    variant="tonal"
                    color="warning"
                    prepend-icon="tabler-key"
                    :loading="isResettingPassword"
                    :disabled="isSaving || isResettingPassword"
                    @click="resetSellerPassword"
                  >
                    Restablecer contraseña
                  </VBtn>
                </div>
              </div>
              <VDivider class="my-4" />
            </template>

            <VAlert
              v-else
              type="info"
              variant="tonal"
              density="compact"
              class="mb-4"
            >
              Se creará automáticamente el usuario de acceso (rol <strong>Asesor Comercial</strong>) usando el correo electrónico como login y la cédula como contraseña inicial.
            </VAlert>

            <!-- Sección 3: Reglas de compensación personalizadas -->
            <div class="d-flex flex-wrap align-center justify-space-between ga-2 mb-3">
              <div>
                <div class="text-subtitle-2 font-weight-bold text-primary">
                  Reglas de Compensación Personalizadas
                </div>
                <div class="text-caption text-medium-emphasis mt-1">
                  {{ compensationToggleHint }}
                </div>
              </div>
              <VSwitch
                v-model="form.use_custom_compensation"
                color="primary"
                density="compact"
                label="Personalizar reglas"
                :disabled="isSaving"
                hide-details
              />
            </div>

            <div v-if="form.use_custom_compensation" class="mt-2">
              <SaasCompensationRulesFields
                v-model="form.compensation_rules"
                :disabled="isSaving"
              />
            </div>

            <VDivider class="my-4" />

            <!-- Sección 4: Notas -->
            <VRow dense>
              <VCol cols="12">
                <VTextarea
                  v-model="form.notes"
                  label="Notas internas"
                  rows="2"
                  variant="outlined"
                  density="comfortable"
                  :disabled="isSaving"
                  :error-messages="errors.notes"
                  hide-details="auto"
                />
              </VCol>
            </VRow>
        </VForm>
      </VCardText>

      <VDivider />

      <VCardActions :class="[$vuetify.display.xs ? 'pa-2' : 'py-3 px-5', 'bg-surface border-t flex-shrink-0']">
        <div class="d-flex w-100 gap-3 flex-row">
          <div style="flex: 1 1 0;">
            <VBtn
              color="secondary"
              variant="outlined"
              :height="44"
              block
              class="font-weight-black rounded-lg text-button uppercase"
              :disabled="isSaving"
              @click="close"
            >
              Cancelar
            </VBtn>
          </div>
          <div style="flex: 1 1 0;">
            <VBtn
              color="primary"
              variant="flat"
              :height="44"
              block
              class="font-weight-black rounded-lg shadow-primary text-button uppercase"
              prepend-icon="tabler-device-floppy"
              :loading="isSaving"
              :disabled="isSaving"
              @click="saveSeller"
            >
              {{ isEditing ? 'Guardar Cambios' : 'Crear Vendedor' }}
            </VBtn>
          </div>
        </div>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.header-gradient {
  background: linear-gradient(135deg, rgb(var(--v-theme-secondary)) 0%, rgb(var(--v-theme-primary)) 100%) !important;
}

.detail-dialog-card {
  border-radius: 12px !important;
}

.modal-avatar-icon {
  color: rgb(var(--v-theme-primary)) !important;
}

.shadow-primary {
  box-shadow: 0 4px 14px 0 rgba(var(--v-theme-primary), 0.39) !important;
}

.leading-none {
  line-height: 1 !important;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), 0.08) !important;
}

.text-button {
  font-size: 0.875rem !important;
  letter-spacing: 1px !important;
}

.uppercase {
  text-transform: uppercase;
}

.seller-dialog-body {
  max-block-size: 72vh;
}
</style>
