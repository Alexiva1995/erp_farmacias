<script setup>
import { ref, reactive, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  tenant: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isLinking = ref(false)

const form = reactive({
  company_name: '',
  tenant_id: '',
  database: '',
  domain: '',
  vertical: 'pharmacy',
})

watch(() => props.modelValue, (open) => {
  if (!open || !props.tenant) return
  const rawId = props.tenant.id ?? props.tenant.raw?.id ?? ''
  const rawDb = props.tenant.database ?? props.tenant.raw?.database ?? ''
  form.company_name = (props.tenant.company_name ?? props.tenant.raw?.company_name ?? rawId).replace(/^(BD Huérfana|Base sin vincular) \((.*?)\)$/, '$2')
  form.tenant_id = rawId
  form.database = rawDb
  form.domain = rawId ? `${rawId}.tovaerp.com` : ''
  form.vertical = 'pharmacy'
})

const close = () => {
  emit('update:modelValue', false)
}

const submit = async () => {
  if (!form.tenant_id || !form.database) return
  isLinking.value = true
  try {
    const response = await axios.post('/central/tenants/link', form)
    toast.success(response.data.message || 'Empresa vinculada exitosamente')
    close()
    emit('saved')
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al vincular la empresa')
  } finally {
    isLinking.value = false
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="560"
    persistent
    transition="dialog-bottom-transition"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="detail-dialog-card overflow-hidden border-0 elevation-12 rounded-xl">
      <VCardTitle class="pa-0">
        <div class="header-gradient pa-4 d-flex align-center shadow-sm">
          <VAvatar color="white" variant="flat" size="40" class="me-3 elevation-2">
            <VIcon icon="tabler-link" color="primary" size="24" />
          </VAvatar>
          <div class="d-flex flex-column">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0">
              Vincular Empresa a Base de Datos
            </h2>
            <span class="text-caption text-white opacity-80">
              Activa la base de datos existente como un tenant oficial del SaaS
            </span>
          </div>
          <VSpacer />
          <VBtn
            icon="tabler-x"
            variant="text"
            color="white"
            size="small"
            class="rounded-lg"
            :disabled="isLinking"
            @click="close"
          />
        </div>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4 pa-sm-6">
        <VRow dense>
          <VCol cols="12" class="mb-2">
            <VTextField
              v-model="form.company_name"
              label="Nombre Comercial de la Empresa"
              placeholder="Ej. Farmacia Zorca Salud"
              variant="outlined"
              density="comfortable"
              prepend-inner-icon="tabler-building"
            />
          </VCol>

          <VCol cols="12" sm="6" class="mb-2">
            <VTextField
              v-model="form.tenant_id"
              label="Identificador (ID)"
              placeholder="Ej. zorca"
              variant="outlined"
              density="comfortable"
              prepend-inner-icon="tabler-id"
            />
          </VCol>

          <VCol cols="12" sm="6" class="mb-2">
            <VTextField
              v-model="form.database"
              label="Base de Datos Física (MySQL)"
              readonly
              disabled
              variant="outlined"
              density="comfortable"
              prepend-inner-icon="tabler-database"
            />
          </VCol>

          <VCol cols="12" class="mb-2">
            <VTextField
              v-model="form.domain"
              label="Dominio o Subdominio de Acceso"
              placeholder="zorca.tovaerp.com"
              variant="outlined"
              density="comfortable"
              prepend-inner-icon="tabler-world"
            />
          </VCol>
        </VRow>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 bg-light-surface border-t">
        <VRow no-gutters>
          <VCol cols="12" sm="6" class="pa-1">
            <VBtn
              variant="outlined"
              color="secondary"
              size="large"
              block
              height="48"
              class="font-weight-black rounded-lg text-button uppercase"
              :disabled="isLinking"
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
              class="font-weight-black rounded-lg text-button uppercase"
              :loading="isLinking"
              :disabled="isLinking || !form.tenant_id"
              @click="submit"
            >
              Vincular y Activar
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

.bg-light-surface {
  background-color: rgba(var(--v-theme-on-surface), 0.03) !important;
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
</style>
