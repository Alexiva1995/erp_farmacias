<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const isLoading = ref(false)
const isSaving = ref(false)
const lastUpdatedAt = ref(null)

const form = reactive({
  enforce_suspensions: false,
  default_grace_days: 5,
  past_due_days_before_suspension: 7,
  default_cop_rate: 3400,
  admin_notify_email: '',
  binance_email: '',
  bs_banco: '',
  bs_cuenta: '',
  bs_titular: '',
  bs_cedula: '',
  cop_cuenta: '',
  cop_titular: '',
  cop_cc: '',
})

const errors = reactive({
  default_grace_days: '',
  past_due_days_before_suspension: '',
  default_cop_rate: '',
  admin_notify_email: '',
  binance_email: '',
  bs_banco: '',
  bs_cuenta: '',
  bs_titular: '',
  bs_cedula: '',
  cop_cuenta: '',
  cop_titular: '',
  cop_cc: '',
})

const impactPreview = reactive({
  would_move_to_grace: 0,
  would_move_to_past_due: 0,
  would_move_to_suspended: 0,
  total_affected: 0,
  excluded_master_count: 0,
})

const clearErrors = () => {
  Object.keys(errors).forEach((key) => {
    errors[key] = ''
  })
}

const applyResponseData = (data) => {
  if (!data) return
  form.enforce_suspensions = Boolean(data.enforce_suspensions)
  form.default_grace_days = Number(data.default_grace_days ?? 5)
  form.past_due_days_before_suspension = Number(data.past_due_days_before_suspension ?? 7)
  form.default_cop_rate = Number(data.default_cop_rate ?? 3400)
  form.admin_notify_email = data.admin_notify_email || ''
  form.binance_email = data.binance_email || ''
  form.bs_banco = data.bs_banco || ''
  form.bs_cuenta = data.bs_cuenta || ''
  form.bs_titular = data.bs_titular || ''
  form.bs_cedula = data.bs_cedula || ''
  form.cop_cuenta = data.cop_cuenta || ''
  form.cop_titular = data.cop_titular || ''
  form.cop_cc = data.cop_cc || ''
  lastUpdatedAt.value = data.updated_at || null

  const preview = data.impact_preview || {}
  impactPreview.would_move_to_grace = Number(preview.would_move_to_grace ?? 0)
  impactPreview.would_move_to_past_due = Number(preview.would_move_to_past_due ?? 0)
  impactPreview.would_move_to_suspended = Number(preview.would_move_to_suspended ?? 0)
  impactPreview.total_affected = Number(preview.total_affected ?? 0)
  impactPreview.excluded_master_count = Number(preview.excluded_master_count ?? 0)
}

const fetchSettings = async () => {
  isLoading.value = true
  try {
    const { data } = await axios.get('/central/saas/settings')
    applyResponseData(data?.data)
  } catch (error) {
    toast.error(error.response?.data?.message || 'No se pudo cargar la configuración global SaaS')
  } finally {
    isLoading.value = false
  }
}

const saveSettings = async () => {
  isSaving.value = true
  clearErrors()
  try {
    const { data } = await axios.put('/central/saas/settings', {
      enforce_suspensions: form.enforce_suspensions,
      default_grace_days: Number(form.default_grace_days),
      past_due_days_before_suspension: Number(form.past_due_days_before_suspension),
      default_cop_rate: Number(form.default_cop_rate),
      admin_notify_email: form.admin_notify_email || null,
      binance_email: form.binance_email || null,
      bs_banco: form.bs_banco || null,
      bs_cuenta: form.bs_cuenta || null,
      bs_titular: form.bs_titular || null,
      bs_cedula: form.bs_cedula || null,
      cop_cuenta: form.cop_cuenta || null,
      cop_titular: form.cop_titular || null,
      cop_cc: form.cop_cc || null,
    })
    applyResponseData(data?.data)
    toast.success(data?.message || 'Configuración global SaaS guardada')
  } catch (error) {
    if (error.response?.status === 422 && error.response?.data?.errors) {
      const serverErrors = error.response.data.errors
      Object.keys(serverErrors).forEach((key) => {
        if (key in errors) {
          errors[key] = Array.isArray(serverErrors[key]) ? serverErrors[key][0] : String(serverErrors[key])
        }
      })
    }
    toast.error(error.response?.data?.message || 'Error al guardar la configuración global SaaS')
  } finally {
    isSaving.value = false
  }
}

const formattedUpdatedAt = computed(() => {
  if (!lastUpdatedAt.value) return 'Valores por defecto (config/saas.php)'
  try {
    return new Date(lastUpdatedAt.value).toLocaleString('es-VE')
  } catch {
    return lastUpdatedAt.value
  }
})

const suspensionAlertType = computed(() => (form.enforce_suspensions ? 'warning' : 'info'))
const suspensionAlertTitle = computed(() =>
  form.enforce_suspensions
    ? 'Suspensiones automáticas ACTIVAS'
    : 'Modo seguro: suspensiones automáticas DESACTIVADAS',
)

onMounted(() => {
  fetchSettings()
})
</script>

<template>
  <VCard variant="outlined" class="rounded-lg">
    <VCardText class="pa-5">
      <div class="d-flex flex-wrap align-center justify-space-between ga-3 mb-4">
        <div>
          <h3 class="text-subtitle-1 font-weight-bold mb-1">
            Configuración Global SaaS
          </h3>
          <p class="text-body-2 text-medium-emphasis mb-0">
            Cuentas receptoras, notificaciones de cobro, días de gracia/mora y control de suspensiones automáticas.
          </p>
        </div>

        <div class="d-flex align-center ga-2">
          <VChip size="x-small" variant="tonal" color="secondary">
            Última actualización: {{ formattedUpdatedAt }}
          </VChip>
          <VBtn
            variant="outlined"
            color="secondary"
            size="small"
            icon="tabler-refresh"
            :loading="isLoading"
            @click="fetchSettings"
          />
        </div>
      </div>

      <VSkeletonLoader v-if="isLoading" type="article, article" />

      <VForm v-else @submit.prevent="saveSettings">
        <!-- Bloque de Suspensiones y Previsualización de Impacto -->
        <VAlert
          :type="suspensionAlertType"
          variant="tonal"
          class="mb-5"
        >
          <div class="d-flex flex-wrap align-center justify-space-between ga-4">
            <div class="flex-grow-1">
              <div class="text-subtitle-2 font-weight-bold mb-1">
                {{ suspensionAlertTitle }}
              </div>
              <div class="text-body-2">
                Con los parámetros actuales, una ejecución del corte automático afectaría a
                <strong>{{ impactPreview.total_affected }}</strong> suscripciones comerciales:
                <strong>{{ impactPreview.would_move_to_grace }}</strong> pasarían a gracia,
                <strong>{{ impactPreview.would_move_to_past_due }}</strong> a vencida y
                <strong>{{ impactPreview.would_move_to_suspended }}</strong> a suspendida.
                <span v-if="impactPreview.excluded_master_count > 0">
                  (Se excluyen {{ impactPreview.excluded_master_count }} instancia(s) maestra(s) protegida(s).)
                </span>
              </div>
            </div>

            <VSwitch
              v-model="form.enforce_suspensions"
              color="warning"
              inset
              hide-details
              label="Activar suspensiones"
            />
          </div>
        </VAlert>

        <VRow>
          <!-- Ciclo de Mora y Tasa COP -->
          <VCol cols="12">
            <div class="text-subtitle-2 font-weight-bold text-primary mb-1">
              Reglas de Mora y Moneda
            </div>
          </VCol>

          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="form.default_grace_days"
              label="Días de gracia por defecto"
              type="number"
              min="0"
              max="90"
              variant="outlined"
              density="compact"
              prepend-inner-icon="tabler-clock-pause"
              :error-messages="errors.default_grace_days"
            />
          </VCol>

          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="form.past_due_days_before_suspension"
              label="Días en mora antes de suspender"
              type="number"
              min="0"
              max="180"
              variant="outlined"
              density="compact"
              prepend-inner-icon="tabler-alert-triangle"
              :error-messages="errors.past_due_days_before_suspension"
            />
          </VCol>

          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="form.default_cop_rate"
              label="Tasa COP por defecto (por 1 USD)"
              type="number"
              min="1"
              step="0.01"
              variant="outlined"
              density="compact"
              prepend-inner-icon="tabler-currency-dollar"
              :error-messages="errors.default_cop_rate"
            />
          </VCol>

          <!-- Correos de Notificación y Binance -->
          <VCol cols="12" class="pt-2">
            <VDivider class="mb-3" />
            <div class="text-subtitle-2 font-weight-bold text-primary mb-1">
              Notificaciones y Binance Pay
            </div>
          </VCol>

          <VCol cols="12" md="6">
            <VTextField
              v-model="form.admin_notify_email"
              label="Correo administrativo de notificaciones"
              type="email"
              variant="outlined"
              density="compact"
              prepend-inner-icon="tabler-mail"
              :error-messages="errors.admin_notify_email"
            />
          </VCol>

          <VCol cols="12" md="6">
            <VTextField
              v-model="form.binance_email"
              label="Correo Binance Pay"
              type="email"
              variant="outlined"
              density="compact"
              prepend-inner-icon="tabler-wallet"
              :error-messages="errors.binance_email"
            />
          </VCol>

          <!-- Cuenta Bolívares -->
          <VCol cols="12" class="pt-2">
            <VDivider class="mb-3" />
            <div class="text-subtitle-2 font-weight-bold text-primary mb-1">
              Cuenta Receptora — Bolívares (Bs)
            </div>
          </VCol>

          <VCol cols="12" sm="6" md="3">
            <VTextField
              v-model="form.bs_banco"
              label="Banco"
              variant="outlined"
              density="compact"
              :error-messages="errors.bs_banco"
            />
          </VCol>
          <VCol cols="12" sm="6" md="3">
            <VTextField
              v-model="form.bs_cuenta"
              label="Número de cuenta / Pago Móvil"
              variant="outlined"
              density="compact"
              :error-messages="errors.bs_cuenta"
            />
          </VCol>
          <VCol cols="12" sm="6" md="3">
            <VTextField
              v-model="form.bs_titular"
              label="Titular"
              variant="outlined"
              density="compact"
              :error-messages="errors.bs_titular"
            />
          </VCol>
          <VCol cols="12" sm="6" md="3">
            <VTextField
              v-model="form.bs_cedula"
              label="Cédula / RIF"
              variant="outlined"
              density="compact"
              :error-messages="errors.bs_cedula"
            />
          </VCol>

          <!-- Cuenta COP -->
          <VCol cols="12" class="pt-2">
            <VDivider class="mb-3" />
            <div class="text-subtitle-2 font-weight-bold text-primary mb-1">
              Cuenta Receptora — Pesos Colombianos (COP)
            </div>
          </VCol>

          <VCol cols="12" md="4">
            <VTextField
              v-model="form.cop_cuenta"
              label="Cuenta / Llave COP"
              variant="outlined"
              density="compact"
              :error-messages="errors.cop_cuenta"
            />
          </VCol>
          <VCol cols="12" md="4">
            <VTextField
              v-model="form.cop_titular"
              label="Titular COP"
              variant="outlined"
              density="compact"
              :error-messages="errors.cop_titular"
            />
          </VCol>
          <VCol cols="12" md="4">
            <VTextField
              v-model="form.cop_cc"
              label="Cédula / NIT COP"
              variant="outlined"
              density="compact"
              :error-messages="errors.cop_cc"
            />
          </VCol>
        </VRow>

        <div class="d-flex justify-end ga-2 mt-4">
          <VBtn
            variant="outlined"
            color="secondary"
            :disabled="isSaving"
            @click="fetchSettings"
          >
            Restablecer
          </VBtn>
          <VBtn
            type="submit"
            color="primary"
            :loading="isSaving"
            :disabled="isSaving"
            prepend-icon="tabler-device-floppy"
          >
            Guardar Configuración SaaS
          </VBtn>
        </div>
      </VForm>
    </VCardText>
  </VCard>
</template>
