<script setup>
import { ref, reactive, watch } from 'vue'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'updated'])

const isLoading = ref(false)
const isSaving = ref(false)
const scripts = ref([])
const editingId = ref(null)

const stageOptions = [
  { title: 'Contacto inicial', value: 'first_contact' },
  { title: 'Seguimiento', value: 'follow_up' },
  { title: 'Traspaso a Demo', value: 'demo_handoff' },
  { title: 'Cierre', value: 'closing' },
  { title: 'Otro', value: 'other' },
]

const form = reactive({
  title: '',
  stage: 'first_contact',
  body: '',
  media_url: '',
  is_active: true,
})

const resetForm = () => {
  editingId.value = null
  form.title = ''
  form.stage = 'first_contact'
  form.body = ''
  form.media_url = ''
  form.is_active = true
}

const fetchScripts = async () => {
  isLoading.value = true
  try {
    const response = await axios.get('/central/saas/sales-scripts')
    scripts.value = response.data?.data || []
  } catch {
    toast.error('No se pudieron cargar las plantillas.')
  } finally {
    isLoading.value = false
  }
}

watch(
  () => props.modelValue,
  isOpen => {
    if (isOpen) {
      resetForm()
      fetchScripts()
    }
  },
)

const editScript = script => {
  editingId.value = script.id
  form.title = script.title
  form.stage = script.stage
  form.body = script.body
  form.media_url = script.media_url || ''
  form.is_active = Boolean(script.is_active)
}

const handleSave = async () => {
  isSaving.value = true
  const payload = {
    title: form.title,
    stage: form.stage,
    body: form.body,
    media_url: form.media_url || null,
    is_active: form.is_active,
  }

  try {
    const response = editingId.value
      ? await axios.put(`/central/saas/sales-scripts/${editingId.value}`, payload)
      : await axios.post('/central/saas/sales-scripts', payload)
    toast.success(response.data?.message || 'Plantilla guardada.')
    resetForm()
    await fetchScripts()
    emit('updated')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo guardar la plantilla.')
  } finally {
    isSaving.value = false
  }
}

const handleDelete = async script => {
  const confirmed = await confirmDialog({
    title: 'Eliminar plantilla',
    text: `¿Eliminar "${script.title}"?`,
    confirmButtonText: 'Eliminar',
  })
  if (!confirmed) return

  try {
    await axios.delete(`/central/saas/sales-scripts/${script.id}`)
    toast.success('Plantilla eliminada.')
    await fetchScripts()
    emit('updated')
  } catch {
    toast.error('No se pudo eliminar la plantilla.')
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="820"
    scrollable
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard>
      <VCardTitle class="d-flex align-center justify-space-between pa-4">
        <span class="text-h6">Guiones de WhatsApp y Video Ganador</span>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          @click="emit('update:modelValue', false)"
        />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4">
        <VForm
          class="mb-4"
          @submit.prevent="handleSave"
        >
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.title"
                label="Título de plantilla"
                variant="outlined"
                density="compact"
              />
            </VCol>
            <VCol
              cols="12"
              md="3"
            >
              <VSelect
                v-model="form.stage"
                :items="stageOptions"
                item-title="title"
                item-value="value"
                label="Etapa"
                variant="outlined"
                density="compact"
              />
            </VCol>
            <VCol
              cols="12"
              md="3"
              class="d-flex align-center"
            >
              <VSwitch
                v-model="form.is_active"
                label="Activa"
                color="success"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol cols="12">
              <VTextField
                v-model="form.media_url"
                label="URL del video ganador / recurso (opcional)"
                placeholder="https://..."
                variant="outlined"
                density="compact"
                prepend-inner-icon="tabler-video"
              />
            </VCol>
            <VCol cols="12">
              <VTextarea
                v-model="form.body"
                label="Texto del mensaje (usa [Nombre] y [Farmacia])"
                rows="3"
                auto-grow
                variant="outlined"
                density="compact"
              />
            </VCol>
            <VCol
              cols="12"
              class="d-flex justify-end ga-2"
            >
              <VBtn
                v-if="editingId"
                variant="outlined"
                @click="resetForm"
              >
                Cancelar edición
              </VBtn>
              <VBtn
                color="primary"
                type="submit"
                :loading="isSaving"
                :disabled="isSaving || !form.title || !form.body"
              >
                {{ editingId ? 'Actualizar plantilla' : 'Crear plantilla' }}
              </VBtn>
            </VCol>
          </VRow>
        </VForm>

        <VDivider class="mb-4" />

        <VSkeletonLoader
          v-if="isLoading"
          type="list-item-two-line, list-item-two-line"
        />

        <VList
          v-else
          lines="two"
          density="compact"
        >
          <VListItem
            v-for="script in scripts"
            :key="script.id"
          >
            <VListItemTitle class="font-weight-medium">
              {{ script.title }}
              <VChip
                size="x-small"
                :color="script.is_active ? 'success' : 'secondary'"
                variant="tonal"
                class="ms-2"
              >
                {{ script.is_active ? 'Activa' : 'Inactiva' }}
              </VChip>
            </VListItemTitle>
            <VListItemSubtitle class="text-wrap">
              {{ script.body }}
            </VListItemSubtitle>
            <template #append>
              <VBtn
                icon="tabler-edit"
                variant="text"
                size="small"
                @click="editScript(script)"
              />
              <VBtn
                icon="tabler-trash"
                variant="text"
                size="small"
                color="error"
                @click="handleDelete(script)"
              />
            </template>
          </VListItem>
        </VList>
      </VCardText>
    </VCard>
  </VDialog>
</template>
