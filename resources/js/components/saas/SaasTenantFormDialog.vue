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
})

const slugify = (text) =>
  text
    .toString()
    .toLowerCase()
    .trim()
    .replace(/\s+/g, '-')
    .replace(/[^\w\-]+/g, '')
    .replace(/\-\-+/g, '-')

const resetForm = () => {
  form.company_name = ''
  form.tenant_id = ''
  form.vertical = 'pharmacy'
  form.plan = 'basic'
  form.monthly_price = 30
  form.starts_at = new Date().toISOString().slice(0, 10)
  form.seller_id = null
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

const handleCreateTenant = async (overwrite = false) => {
  Object.keys(errors).forEach((key) => { errors[key] = '' })
  isSubmitting.value = true
  try {
    const response = await axios.post('/central/tenants', {
      company_name: form.company_name,
      tenant_id: form.tenant_id,
      domain: form.tenant_id,
      admin_name: 'Administrador',
      admin_email: 'Admin@tovaerp.com',
      password: '12345678',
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
    transition="dialog-bottom-transition"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="detail-dialog-card overflow-hidden border-0 elevation-12 rounded-xl">
      <VCardTitle class="pa-0">
        <div class="header-gradient pa-4 d-flex align-center shadow-sm">
          <VAvatar color="white" variant="flat" size="40" class="me-3 elevation-2">
            <VIcon icon="tabler-building-store" color="primary" size="24" />
          </VAvatar>
          <div class="d-flex flex-column">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0">
              Aprovisionar Nueva Empresa y Emitir Licencia
            </h2>
            <span class="text-super-xs text-white opacity-90 uppercase font-weight-bold letter-spacing-1">
              Creación de instancia aislada, plan comercial y llave de licencia
            </span>
          </div>
          <VSpacer />
          <VBtn
            icon="tabler-x"
            variant="tonal"
            color="white"
            size="small"
            class="rounded-lg"
            :disabled="isSubmitting"
            @click="close"
          />
        </div>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4 pa-sm-6 bg-light-surface overflow-y-auto create-tenant-body">
        <VForm @submit.prevent="handleCreateTenant(false)">
          <VCard variant="outlined" class="pa-4 pa-sm-5 bg-surface rounded-lg">
            <div class="d-flex align-center ga-2 mb-3">
              <div class="header-indicator primary" />
              <span class="text-xs font-weight-black text-primary uppercase letter-spacing-1">
                Vertical y Plan de Suscripción
              </span>
            </div>

            <VRow dense>
              <VCol cols="12" class="mb-3">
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

            <div class="d-flex align-center ga-2 mb-3">
              <div class="header-indicator primary" />
              <span class="text-xs font-weight-black text-primary uppercase letter-spacing-1">
                Datos de la Empresa y Dominio
              </span>
            </div>

            <VRow dense>
              <VCol cols="12" sm="8" class="mb-3">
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

              <VCol cols="12" sm="4" class="mb-3">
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

            <div class="d-flex align-center ga-2 text-caption text-medium-emphasis">
              <VIcon icon="tabler-shield-lock" size="16" color="secondary" />
              <span>
                Acceso inicial automático: <strong>Admin@tovaerp.com</strong> / <strong>12345678</strong> (rol Administrador).
              </span>
            </div>
          </VCard>
        </VForm>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 bg-light-surface border-t">
        <VRow dense class="w-100 ma-0">
          <VCol cols="12" sm="6" class="pa-1">
            <VBtn
              color="secondary"
              variant="outlined"
              size="large"
              block
              height="48"
              class="font-weight-black rounded-lg text-button uppercase"
              :disabled="isSubmitting"
              @click="close"
            >
              Cancelar
            </VBtn>
          </VCol>
          <VCol cols="12" sm="6" class="pa-1">
            <VBtn
              color="primary"
              variant="flat"
              size="large"
              block
              height="48"
              class="font-weight-black rounded-lg shadow-primary text-button uppercase"
              :loading="isSubmitting"
              :disabled="isSubmitting"
              @click="handleCreateTenant(false)"
            >
              <VIcon icon="tabler-device-floppy" size="18" class="me-2" />
              {{ isSubmitting ? 'Aprovisionando...' : 'Crear y Emitir Licencia' }}
            </VBtn>
          </VCol>
        </VRow>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- Modal de Confirmación de Sobrescritura -->
  <VDialog
    v-model="isOverwriteDialogOpen"
    max-width="520"
    persistent
    transition="dialog-bottom-transition"
  >
    <VCard class="detail-dialog-card overflow-hidden border-0 elevation-12 rounded-xl">
      <VCardTitle class="pa-0">
        <div class="header-gradient pa-4 d-flex align-center shadow-sm">
          <VAvatar color="white" variant="flat" size="40" class="me-3 elevation-2">
            <VIcon icon="tabler-alert-triangle" color="warning" size="24" />
          </VAvatar>
          <div class="d-flex flex-column">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0">
              ¿Sobrescribir Empresa Existente?
            </h2>
            <span class="text-super-xs text-white opacity-90 uppercase font-weight-bold letter-spacing-1">
              Se eliminará la instancia previa y se creará desde cero
            </span>
          </div>
          <VSpacer />
          <VBtn
            icon="tabler-x"
            variant="tonal"
            color="white"
            size="small"
            class="rounded-lg"
            :disabled="isSubmitting"
            @click="isOverwriteDialogOpen = false"
          />
        </div>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4 pa-sm-6 bg-light-surface">
        <VCard variant="outlined" class="pa-4 bg-surface rounded-lg">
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
        </VCard>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 bg-light-surface border-t">
        <VRow dense class="w-100 ma-0">
          <VCol cols="12" sm="6" class="pa-1">
            <VBtn
              color="secondary"
              variant="outlined"
              size="large"
              block
              height="48"
              class="font-weight-black rounded-lg text-button uppercase"
              :disabled="isSubmitting"
              @click="isOverwriteDialogOpen = false"
            >
              Cancelar
            </VBtn>
          </VCol>
          <VCol cols="12" sm="6" class="pa-1">
            <VBtn
              color="warning"
              variant="flat"
              size="large"
              block
              height="48"
              class="font-weight-black rounded-lg text-button uppercase"
              :loading="isSubmitting"
              :disabled="isSubmitting"
              @click="confirmOverwrite"
            >
              <VIcon icon="tabler-refresh" size="18" class="me-2" />
              {{ isSubmitting ? 'Recreando...' : 'Sí, Sobrescribir' }}
            </VBtn>
          </VCol>
        </VRow>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.header-gradient {
  background: var(--brand-gradient) !important;
}

.detail-dialog-card {
  border-radius: 14px !important;
}

.header-indicator {
  inline-size: 4px;
  block-size: 16px;
  border-radius: 10px;
}

.header-indicator.primary {
  background-color: rgb(var(--v-theme-primary));
}

.shadow-primary {
  box-shadow: 0 4px 14px 0 rgba(var(--v-theme-primary), 0.35) !important;
}

.bg-light-surface {
  background-color: rgba(var(--v-theme-on-surface), 0.03) !important;
}

.text-super-xs {
  font-size: 0.65rem !important;
  line-height: normal;
}

.letter-spacing-1 {
  letter-spacing: 0.06em !important;
}

.leading-tight {
  line-height: 1.25 !important;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), 0.1) !important;
}

.text-button {
  font-size: 0.85rem !important;
  letter-spacing: 0.05em !important;
}

.create-tenant-body {
  max-block-size: 75vh;
}
</style>
