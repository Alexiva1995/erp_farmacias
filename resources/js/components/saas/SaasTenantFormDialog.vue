<script setup>
import { ref, reactive, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  verticalOptions: {
    type: Array,
    default: () => [],
  },
  planOptions: {
    type: Array,
    default: () => [],
  },
  sellerSelectOptions: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isSubmitting = ref(false)
const showPassword = ref(false)
const isOverwriteDialogOpen = ref(false)
const existingTenantToOverwrite = ref(null)

const form = reactive({
  company_name: '',
  tenant_id: '',
  vertical: 'pharmacy',
  plan: 'basic',
  monthly_price: 30,
  starts_at: new Date().toISOString().slice(0, 10),
  seller_id: null,
  admin_name: '',
  admin_email: '',
  password: '',
})

const errors = reactive({
  company_name: '',
  tenant_id: '',
  vertical: '',
  plan: '',
  monthly_price: '',
  starts_at: '',
  billing_date: '',
  seller_id: '',
  admin_name: '',
  admin_email: '',
  password: '',
})

const slugify = (text) =>
  text
    .toString()
    .toLowerCase()
    .trim()
    .replace(/\s+/g, '-')
    .replace(/[^\w\-]+/g, '')
    .replace(/\-\-+/g, '-')

// Genera una contraseña temporal aleatoria sin usar valores fijos
const generateSecurePassword = () => {
  const charset = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%'
  const bytes = new Uint32Array(12)
  window.crypto.getRandomValues(bytes)
  form.password = Array.from(bytes, (b) => charset[b % charset.length]).join('')
  showPassword.value = true
  errors.password = ''
}

const resetForm = () => {
  form.company_name = ''
  form.tenant_id = ''
  form.vertical = 'pharmacy'
  form.plan = 'basic'
  form.monthly_price = 30
  form.starts_at = new Date().toISOString().slice(0, 10)
  form.seller_id = null
  form.admin_name = ''
  form.admin_email = ''
  form.password = ''
  showPassword.value = false
  Object.keys(errors).forEach((key) => { errors[key] = '' })
}

watch(() => props.modelValue, (open) => {
  if (open) resetForm()
})

const handleCompanyNameInput = () => {
  if (!form.tenant_id || form.tenant_id === slugify(form.company_name.slice(0, -1))) {
    form.tenant_id = slugify(form.company_name)
  }
}

const onPlanChange = (planValue) => {
  const found = props.planOptions.find(p => p.value === planValue)
  if (found) {
    form.monthly_price = found.defaultPrice
  }
}

const close = () => {
  emit('update:modelValue', false)
  resetForm()
}

const validateAdminCredentials = () => {
  let valid = true
  if (!form.admin_name.trim()) {
    errors.admin_name = 'Ingresa el nombre del administrador inicial'
    valid = false
  }
  if (!form.admin_email.trim()) {
    errors.admin_email = 'Ingresa el correo del administrador inicial'
    valid = false
  }
  if (!form.password || form.password.length < 6) {
    errors.password = 'La contraseña inicial debe tener al menos 6 caracteres'
    valid = false
  }
  return valid
}

const handleCreateTenant = async (overwrite = false) => {
  Object.keys(errors).forEach((key) => { errors[key] = '' })

  if (!validateAdminCredentials()) {
    toast.error('Define las credenciales explícitas del administrador inicial')
    return
  }

  isSubmitting.value = true
  try {
    const response = await axios.post('/central/tenants', {
      company_name: form.company_name,
      tenant_id: form.tenant_id,
      domain: form.tenant_id,
      admin_name: form.admin_name.trim(),
      admin_email: form.admin_email.trim(),
      password: form.password,
      vertical: form.vertical,
      plan: form.plan,
      monthly_price: form.monthly_price,
      starts_at: form.starts_at || null,
      seller_id: form.seller_id || null,
      overwrite: Boolean(overwrite),
    })

    toast.success(response.data.message || 'Empresa creada, aprovisionada y licenciada exitosamente')
    isOverwriteDialogOpen.value = false
    existingTenantToOverwrite.value = null
    close()
    emit('saved')
  } catch (error) {
    if (error.response?.status === 422 && error.response?.data?.can_overwrite && !overwrite) {
      existingTenantToOverwrite.value = error.response.data.existing_tenant || {
        id: form.tenant_id,
        company_name: form.company_name,
      }
      isOverwriteDialogOpen.value = true
      return
    }
    if (error.response?.status === 422 && error.response?.data?.errors) {
      const serverErrors = error.response.data.errors
      Object.keys(serverErrors).forEach((field) => {
        if (field in errors) {
          errors[field] = Array.isArray(serverErrors[field]) ? serverErrors[field][0] : serverErrors[field]
        }
      })
      const firstErr = Object.values(serverErrors).flat()[0]
      toast.error(firstErr || error.response?.data?.message || 'Revisa los campos del formulario')
    } else {
      toast.error(error.response?.data?.message || 'Ocurrió un error al aprovisionar la empresa')
    }
  } finally {
    isSubmitting.value = false
  }
}

const confirmOverwrite = async () => {
  isOverwriteDialogOpen.value = false
  await handleCreateTenant(true)
}
</script>

<template>
  <!-- Modal de Creación / Aprovisionamiento de Empresa -->
  <VDialog
    :model-value="modelValue"
    max-width="720"
    persistent
    scrollable
    :fullscreen="$vuetify.display.xs"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-xl">
      <VCardTitle class="pa-5 d-flex align-center justify-space-between">
        <div>
          <div class="d-flex align-center ga-2">
            <VIcon icon="tabler-building-store" color="primary" />
            <span class="text-h6 font-weight-bold">Aprovisionar Nueva Empresa y Emitir Licencia</span>
          </div>
          <div class="text-caption text-medium-emphasis">
            Creación de instancia aislada, plan comercial y credenciales del administrador inicial
          </div>
        </div>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          :disabled="isSubmitting"
          @click="close"
        />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-5 overflow-y-auto create-tenant-body">
        <VForm @submit.prevent="handleCreateTenant(false)">
          <div class="text-subtitle-2 font-weight-bold text-primary mb-3">
            Vertical y Plan de Suscripción
          </div>

          <VRow dense>
            <VCol cols="12" class="mb-2">
              <VSelect
                v-model="form.vertical"
                :items="verticalOptions"
                item-title="title"
                item-value="value"
                label="Vertical y Tipo de Negocio *"
                variant="outlined"
                density="comfortable"
                :error-messages="errors.vertical"
                :disabled="isSubmitting"
                hide-details="auto"
              />
            </VCol>

            <VCol cols="12" sm="4" class="mb-2">
              <VSelect
                v-model="form.plan"
                :items="planOptions"
                item-title="title"
                item-value="value"
                label="Plan Contratado *"
                variant="outlined"
                density="comfortable"
                :error-messages="errors.plan"
                hide-details="auto"
                @update:model-value="onPlanChange"
              />
            </VCol>

            <VCol cols="12" sm="4" class="mb-2">
              <VTextField
                v-model.number="form.monthly_price"
                type="number"
                step="0.01"
                prefix="$"
                label="Tarifa Acordada (USD)"
                variant="outlined"
                density="comfortable"
                :error-messages="errors.monthly_price"
                hide-details="auto"
              />
            </VCol>

            <VCol cols="12" sm="4" class="mb-2">
              <VTextField
                v-model="form.starts_at"
                type="date"
                label="Fecha de Inicio"
                variant="outlined"
                density="comfortable"
                :error-messages="errors.starts_at || errors.billing_date"
                hint="El próximo corte se calculará a 1 mes."
                persistent-hint
              />
            </VCol>
          </VRow>

          <VDivider class="my-4" />

          <div class="text-subtitle-2 font-weight-bold text-primary mb-3">
            Datos de la Empresa y Dominio
          </div>

          <VRow dense>
            <VCol cols="12" sm="8" class="mb-2">
              <VTextField
                v-model="form.company_name"
                label="Nombre de la Empresa / Razón Social *"
                placeholder="Ej: Farmacia Central C.A."
                prepend-inner-icon="tabler-building"
                variant="outlined"
                density="comfortable"
                :error-messages="errors.company_name"
                :disabled="isSubmitting"
                hide-details="auto"
                @input="handleCompanyNameInput"
              />
            </VCol>

            <VCol cols="12" sm="4" class="mb-2">
              <VSelect
                v-model="form.seller_id"
                :items="sellerSelectOptions"
                label="Vendedor / Asesor (opcional)"
                placeholder="Sin asignar (venta directa)"
                prepend-inner-icon="tabler-user-check"
                variant="outlined"
                density="comfortable"
                clearable
                :error-messages="errors.seller_id"
                :disabled="isSubmitting"
                hide-details="auto"
              />
            </VCol>

            <VCol cols="12">
              <VTextField
                v-model="form.tenant_id"
                label="Identificador de Subdominio *"
                placeholder="farmacia-central"
                suffix=".tovaerp.com"
                prepend-inner-icon="tabler-world"
                variant="outlined"
                density="comfortable"
                :error-messages="errors.tenant_id"
                :disabled="isSubmitting"
                hint="Solo letras minúsculas, números y guiones. Será la URL de acceso del negocio."
                persistent-hint
              />
            </VCol>
          </VRow>

          <VDivider class="my-4" />

          <div class="d-flex align-center justify-space-between mb-3">
            <div class="text-subtitle-2 font-weight-bold text-primary">
              Credenciales del Administrador Inicial
            </div>
            <VBtn
              size="x-small"
              variant="tonal"
              color="primary"
              prepend-icon="tabler-wand"
              :disabled="isSubmitting"
              @click="generateSecurePassword"
            >
              Generar contraseña
            </VBtn>
          </div>

          <VRow dense>
            <VCol cols="12" sm="4" class="mb-2">
              <VTextField
                v-model="form.admin_name"
                label="Usuario Administrador *"
                placeholder="Ej: AdminFarmacia"
                prepend-inner-icon="tabler-user"
                variant="outlined"
                density="comfortable"
                :error-messages="errors.admin_name"
                :disabled="isSubmitting"
                hide-details="auto"
              />
            </VCol>

            <VCol cols="12" sm="4" class="mb-2">
              <VTextField
                v-model="form.admin_email"
                label="Correo Administrador *"
                type="email"
                placeholder="admin@empresa.com"
                prepend-inner-icon="tabler-mail"
                variant="outlined"
                density="comfortable"
                :error-messages="errors.admin_email"
                :disabled="isSubmitting"
                hide-details="auto"
              />
            </VCol>

            <VCol cols="12" sm="4" class="mb-2">
              <VTextField
                v-model="form.password"
                label="Contraseña Inicial *"
                :type="showPassword ? 'text' : 'password'"
                placeholder="Mínimo 6 caracteres"
                prepend-inner-icon="tabler-lock"
                :append-inner-icon="showPassword ? 'tabler-eye-off' : 'tabler-eye'"
                variant="outlined"
                density="comfortable"
                autocomplete="new-password"
                :error-messages="errors.password"
                :disabled="isSubmitting"
                hide-details="auto"
                @click:append-inner="showPassword = !showPassword"
              />
            </VCol>
          </VRow>
        </VForm>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 justify-end ga-2">
        <VBtn
          variant="text"
          :disabled="isSubmitting"
          @click="close"
        >
          Cancelar
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          prepend-icon="tabler-device-floppy"
          :loading="isSubmitting"
          :disabled="isSubmitting"
          @click="handleCreateTenant(false)"
        >
          {{ isSubmitting ? 'Aprovisionando...' : 'Crear y Emitir Licencia' }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- Modal de Confirmación de Sobrescritura -->
  <VDialog
    v-model="isOverwriteDialogOpen"
    max-width="520"
    persistent
  >
    <VCard class="rounded-xl">
      <VCardTitle class="pa-5 d-flex align-center justify-space-between">
        <div>
          <div class="d-flex align-center ga-2">
            <VIcon icon="tabler-alert-triangle" color="warning" />
            <span class="text-h6 font-weight-bold">¿Sobrescribir Empresa Existente?</span>
          </div>
          <div class="text-caption text-medium-emphasis">
            Se eliminará la instancia previa y se creará desde cero
          </div>
        </div>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          :disabled="isSubmitting"
          @click="isOverwriteDialogOpen = false"
        />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-5">
        <p class="text-body-1 text-high-emphasis mb-2">
          Ya existe un registro con el subdominio
          <strong class="text-warning">{{ existingTenantToOverwrite?.id || form.tenant_id }}.tovaerp.com</strong>
          <span v-if="existingTenantToOverwrite?.company_name">
            ({{ existingTenantToOverwrite.company_name }})
          </span>.
        </p>
        <p class="text-caption text-medium-emphasis mb-0">
          Si continúas, se eliminarán permanentemente el registro anterior, sus dominios, su suscripción previa y su base de datos física para aprovisionar todo nuevo desde cero.
        </p>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 justify-end ga-2">
        <VBtn
          variant="text"
          :disabled="isSubmitting"
          @click="isOverwriteDialogOpen = false"
        >
          Cancelar
        </VBtn>
        <VBtn
          color="warning"
          variant="flat"
          prepend-icon="tabler-refresh"
          :loading="isSubmitting"
          :disabled="isSubmitting"
          @click="confirmOverwrite"
        >
          {{ isSubmitting ? 'Recreando...' : 'Sí, Sobrescribir' }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.create-tenant-body {
  max-block-size: 75vh;
}
</style>
