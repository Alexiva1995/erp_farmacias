<script setup>
import { ref, watch } from 'vue'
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

const emit = defineEmits(['update:modelValue', 'updated'])

const isAdding = ref(false)
const isDeleting = ref(false)
const newDomainInput = ref('')
const domainError = ref('')

watch(() => props.modelValue, (open) => {
  if (open) {
    newDomainInput.value = ''
    domainError.value = ''
  }
})

const close = () => {
  emit('update:modelValue', false)
}

const handleAddDomain = async () => {
  const domain = newDomainInput.value.trim().toLowerCase()
  if (!domain) {
    domainError.value = 'Ingresa un dominio o subdominio válido'
    return
  }

  const tenantId = props.tenant?.id ?? props.tenant?.raw?.id
  if (!tenantId) return

  isAdding.value = true
  domainError.value = ''
  try {
    const response = await axios.post(`/central/tenants/${tenantId}/domains`, { domain })
    toast.success(response.data.message || 'Dominio agregado exitosamente')
    newDomainInput.value = ''
    emit('updated', tenantId)
  } catch (error) {
    domainError.value = error.response?.data?.errors?.domain?.[0] || error.response?.data?.message || 'Error al agregar el dominio'
    toast.error(domainError.value)
  } finally {
    isAdding.value = false
  }
}

const handleRemoveDomain = async (domainItem) => {
  const tenantId = props.tenant?.id ?? props.tenant?.raw?.id
  const domainId = domainItem.id || domainItem.domain
  if (!tenantId || !domainId) return

  isDeleting.value = true
  try {
    const response = await axios.delete(`/central/tenants/${tenantId}/domains/${domainId}`)
    toast.success(response.data.message || 'Dominio eliminado exitosamente')
    emit('updated', tenantId)
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al eliminar el dominio')
  } finally {
    isDeleting.value = false
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="600px"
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
              icon="tabler-world"
              size="24"
              class="modal-avatar-icon"
            />
          </VAvatar>
          <div class="d-flex flex-column leading-none">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
              Gestionar Dominios
            </h2>
            <div class="d-flex align-center gap-2 mt-1">
              <span
                class="text-white opacity-75 uppercase font-weight-bold"
                style="font-size: 0.65rem; letter-spacing: 0.05em;"
              >
                {{ tenant?.company_name ?? tenant?.raw?.company_name ?? tenant?.id }}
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
            @click="close"
          />
        </div>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-5">
        <div class="mb-4">
          <h4 class="text-subtitle-2 font-weight-bold text-high-emphasis mb-2">
            Dominios y subdominios activos:
          </h4>
          <div v-if="(tenant?.domains ?? tenant?.raw?.domains)?.length > 0" class="d-flex flex-column ga-2">
            <div
              v-for="d in (tenant?.domains ?? tenant?.raw?.domains)"
              :key="d.id || d.domain"
              class="d-flex align-center justify-space-between pa-3 border rounded-lg"
            >
              <div class="d-flex align-center ga-2">
                <VIcon icon="tabler-world" size="18" color="primary" />
                <a
                  :href="'https://' + d.domain"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="text-decoration-none text-primary font-weight-bold text-body-2"
                >
                  {{ d.domain }}
                </a>
              </div>
              <VBtn
                v-if="(tenant?.domains ?? tenant?.raw?.domains)?.length > 1"
                icon="tabler-trash"
                size="x-small"
                variant="text"
                color="error"
                :disabled="isDeleting"
                @click="handleRemoveDomain(d)"
              />
            </div>
          </div>
          <div v-else class="text-caption text-medium-emphasis">
            Responde por defecto a {{ tenant?.id }}.tovaerp.com.
          </div>
        </div>

        <VDivider class="my-4" />

        <div>
          <h4 class="text-subtitle-2 font-weight-bold text-high-emphasis mb-2">
            Agregar nuevo dominio personalizado:
          </h4>
          <VTextField
            v-model="newDomainInput"
            label="Nuevo Dominio o Subdominio"
            placeholder="mifarmacia.com"
            variant="outlined"
            density="comfortable"
            prepend-inner-icon="tabler-plus"
            :error-messages="domainError"
            @keyup.enter="handleAddDomain"
          />
        </div>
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
              @click="close"
            >
              Cerrar
            </VBtn>
          </div>
          <div style="flex: 1 1 0;">
            <VBtn
              color="primary"
              variant="flat"
              :height="44"
              block
              class="font-weight-black rounded-lg shadow-primary text-button uppercase"
              prepend-icon="tabler-plus"
              :loading="isAdding"
              :disabled="isAdding || !newDomainInput.trim()"
              @click="handleAddDomain"
            >
              Agregar Dominio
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
