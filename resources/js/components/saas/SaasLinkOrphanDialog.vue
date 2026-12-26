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
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-xl">
      <VCardTitle class="pa-5 d-flex align-center justify-space-between">
        <div>
          <div class="d-flex align-center ga-2">
            <VIcon icon="tabler-link" color="primary" />
            <span class="text-h6 font-weight-bold">Vincular Empresa a Base de Datos</span>
          </div>
          <div class="text-caption text-medium-emphasis">
            Activa la base de datos existente como un tenant oficial del SaaS
          </div>
        </div>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          :disabled="isLinking"
          @click="close"
        />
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

      <VCardActions class="pa-4 justify-end ga-2">
        <VBtn
          variant="text"
          :disabled="isLinking"
          @click="close"
        >
          Cancelar
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          :loading="isLinking"
          :disabled="isLinking || !form.tenant_id"
          @click="submit"
        >
          Vincular y Activar
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
