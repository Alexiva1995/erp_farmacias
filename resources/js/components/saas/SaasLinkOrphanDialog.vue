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
    max-width="600px"
    persistent
    content-class="d-flex"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column">
      <VCardTitle class="pa-0 flex-shrink-0">
        <div class="py-3 px-5 header-gradient d-flex align-center shadow-sm">
          <VAvatar
            color="white"
            variant="flat"
            size="40"
            class="me-3 elevation-1 rounded-lg"
          >
            <VIcon
              icon="tabler-link"
              size="24"
              class="modal-avatar-icon"
            />
          </VAvatar>
          <div class="d-flex flex-column leading-none">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
              Vincular Empresa a Base de Datos
            </h2>
            <div class="d-flex align-center gap-2 mt-1">
              <span
                class="text-white opacity-75 uppercase font-weight-bold"
                style="font-size: 0.65rem; letter-spacing: 0.05em;"
              >
                Activa la base de datos existente como un tenant oficial del SaaS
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
            :disabled="isLinking"
            @click="close"
          />
        </div>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-5">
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

      <VCardActions class="py-3 px-5 bg-surface border-t flex-shrink-0">
        <div class="d-flex w-100 gap-3 flex-row">
          <div style="flex: 1 1 0;">
            <VBtn
              color="secondary"
              variant="outlined"
              :height="44"
              block
              class="font-weight-black rounded-lg text-button uppercase"
              :disabled="isLinking"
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
              prepend-icon="tabler-link"
              :loading="isLinking"
              :disabled="isLinking || !form.tenant_id"
              @click="submit"
            >
              Vincular y Activar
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
</style>
