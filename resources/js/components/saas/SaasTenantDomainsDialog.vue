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
    max-width="560"
    transition="dialog-bottom-transition"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="detail-dialog-card overflow-hidden border-0 elevation-12 rounded-xl">
      <VCardTitle class="pa-0">
        <div class="header-gradient pa-4 d-flex align-center shadow-sm">
          <VAvatar color="white" variant="flat" size="40" class="me-3 elevation-2">
            <VIcon icon="tabler-world" color="primary" size="24" />
          </VAvatar>
          <div class="d-flex flex-column">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0">
              Gestionar Dominios
            </h2>
            <span class="text-caption text-white opacity-80">
              {{ tenant?.company_name ?? tenant?.raw?.company_name ?? tenant?.id }}
            </span>
          </div>
          <VSpacer />
          <VBtn
            icon="tabler-x"
            variant="text"
            color="white"
            size="small"
            class="rounded-lg"
            @click="close"
          />
        </div>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4 pa-sm-6">
        <div class="mb-4">
          <h4 class="text-subtitle-2 font-weight-bold text-high-emphasis mb-2">
            Dominios y subdominios activos:
          </h4>
          <div v-if="(tenant?.domains ?? tenant?.raw?.domains)?.length > 0" class="d-flex flex-column ga-2">
            <div
              v-for="d in (tenant?.domains ?? tenant?.raw?.domains)"
              :key="d.id || d.domain"
              class="d-flex align-center justify-space-between pa-3 border rounded-lg bg-light-surface"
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

      <VCardActions class="pa-4 bg-light-surface border-t">
        <VSpacer />
        <VBtn
          variant="outlined"
          color="secondary"
          class="rounded-lg font-weight-bold"
          @click="close"
        >
          Cerrar
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          class="rounded-lg font-weight-bold"
          :loading="isAdding"
          :disabled="isAdding || !newDomainInput.trim()"
          @click="handleAddDomain"
        >
          <VIcon icon="tabler-plus" size="16" class="me-1" />
          Agregar Dominio
        </VBtn>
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
</style>
