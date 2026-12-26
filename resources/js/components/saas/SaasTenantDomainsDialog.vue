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
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-xl">
      <VCardTitle class="pa-5 d-flex align-center justify-space-between">
        <div>
          <div class="d-flex align-center ga-2">
            <VIcon icon="tabler-world" color="primary" />
            <span class="text-h6 font-weight-bold">Gestionar Dominios</span>
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ tenant?.company_name ?? tenant?.raw?.company_name ?? tenant?.id }}
          </div>
        </div>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          @click="close"
        />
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

      <VCardActions class="pa-4 justify-end ga-2">
        <VBtn
          variant="text"
          @click="close"
        >
          Cerrar
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          prepend-icon="tabler-plus"
          :loading="isAdding"
          :disabled="isAdding || !newDomainInput.trim()"
          @click="handleAddDomain"
        >
          Agregar Dominio
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
