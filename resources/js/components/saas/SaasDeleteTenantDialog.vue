<script setup>
import { ref } from 'vue'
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

const emit = defineEmits(['update:modelValue', 'deleted'])

const isDeleting = ref(false)

const close = () => {
  emit('update:modelValue', false)
}

const submit = async () => {
  if (!props.tenant) return
  const id = props.tenant.id ?? props.tenant.raw?.id
  const database = props.tenant.database ?? props.tenant.raw?.database
  isDeleting.value = true
  try {
    const response = await axios.delete(`/central/tenants/${id}`, {
      params: { database },
    })
    toast.success(response.data.message || 'Empresa y base de datos eliminadas exitosamente')
    close()
    emit('deleted')
  } catch (error) {
    toast.error(error.response?.data?.message || 'Error al eliminar la empresa')
  } finally {
    isDeleting.value = false
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="500"
    persistent
    transition="dialog-bottom-transition"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="detail-dialog-card overflow-hidden border-0 elevation-12 rounded-xl">
      <VCardTitle class="pa-0">
        <div class="header-gradient pa-4 d-flex align-center shadow-sm">
          <VAvatar color="white" variant="flat" size="40" class="me-3 elevation-2">
            <VIcon icon="tabler-alert-triangle" color="error" size="24" />
          </VAvatar>
          <div class="d-flex flex-column">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0">
              ¿Eliminar Empresa?
            </h2>
            <span class="text-super-xs text-white opacity-90 uppercase font-weight-bold letter-spacing-1">
              Destrucción permanente de instancia y base de datos
            </span>
          </div>
          <VSpacer />
          <VBtn
            icon="tabler-x"
            variant="tonal"
            color="white"
            size="small"
            class="rounded-lg"
            :disabled="isDeleting"
            @click="close"
          />
        </div>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4 pa-sm-6 bg-light-surface">
        <VCard variant="outlined" class="pa-4 bg-surface rounded-lg">
          <p class="text-body-1 text-high-emphasis mb-2">
            ¿Estás seguro de que deseas eliminar permanentemente a
            <strong class="text-error">{{ tenant?.company_name ?? tenant?.raw?.company_name ?? tenant?.id ?? tenant?.raw?.id }}</strong>?
          </p>
          <p v-if="tenant?.database ?? tenant?.raw?.database" class="text-caption font-weight-bold text-error mb-2">
            Base de datos que se destruirá en MySQL: {{ tenant?.database ?? tenant?.raw?.database }}
          </p>
          <p class="text-caption text-medium-emphasis mb-0">
            Esta acción eliminará el subdominio, revocará su licencia y destruirá su base de datos física en MySQL.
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
              :disabled="isDeleting"
              @click="close"
            >
              Cancelar
            </VBtn>
          </VCol>
          <VCol cols="12" sm="6" class="pa-1">
            <VBtn
              color="error"
              variant="flat"
              size="large"
              block
              height="48"
              class="font-weight-black rounded-lg text-button uppercase"
              :loading="isDeleting"
              :disabled="isDeleting"
              @click="submit"
            >
              <VIcon icon="tabler-trash" size="18" class="me-2" />
              {{ isDeleting ? 'Eliminando...' : 'Eliminar Empresa' }}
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
</style>
