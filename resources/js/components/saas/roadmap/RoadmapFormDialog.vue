<script setup>
import { ref, reactive, computed, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  roadmap: {
    type: Object,
    default: null,
  },
  assignableUsers: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isSaving = ref(false)
const errors = reactive({})

const statusOptions = [
  { title: 'Activa', value: 'active' },
  { title: 'Completada', value: 'completed' },
  { title: 'Archivada', value: 'archived' },
]

const form = reactive({
  title: '',
  description: '',
  start_date: '',
  end_date: '',
  global_goal: '',
  status: 'active',
  owner_user_id: null,
  assigned_user_ids: [],
})

const isEditMode = computed(() => Boolean(props.roadmap?.id))
const dialogTitle = computed(() => (isEditMode.value ? 'Editar hoja de ruta' : 'Nueva hoja de ruta'))

const clearErrors = () => {
  Object.keys(errors).forEach(key => {
    delete errors[key]
  })
}

const resetForm = () => {
  clearErrors()
  if (props.roadmap) {
    form.title = props.roadmap.title || ''
    form.description = props.roadmap.description || ''
    form.start_date = props.roadmap.start_date || ''
    form.end_date = props.roadmap.end_date || ''
    form.global_goal = props.roadmap.global_goal || ''
    form.status = props.roadmap.status || 'active'
    form.owner_user_id = props.roadmap.owner_user_id || null
    form.assigned_user_ids = (props.roadmap.assigned_users || []).map(u => u.id)
  } else {
    form.title = ''
    form.description = ''
    form.start_date = ''
    form.end_date = ''
    form.global_goal = ''
    form.status = 'active'
    form.owner_user_id = null
    form.assigned_user_ids = []
  }
}

watch(
  () => [props.modelValue, props.roadmap],
  ([isOpen]) => {
    if (isOpen) {
      resetForm()
    }
  },
  { immediate: true },
)

const closeDialog = () => {
  emit('update:modelValue', false)
}

const handleSubmit = async () => {
  clearErrors()
  isSaving.value = true

  const payload = {
    title: form.title,
    description: form.description || null,
    start_date: form.start_date || null,
    end_date: form.end_date || null,
    global_goal: form.global_goal || null,
    status: form.status,
    owner_user_id: form.owner_user_id || null,
  }

  if (!isEditMode.value) {
    payload.assigned_user_ids = form.assigned_user_ids
  }

  try {
    const response = isEditMode.value
      ? await axios.put(`/central/saas/roadmaps/${props.roadmap.id}`, payload)
      : await axios.post('/central/saas/roadmaps', payload)

    toast.success(response.data?.message || 'Guardado correctamente.')
    emit('saved', response.data?.data)
    closeDialog()
  } catch (error) {
    if (error?.response?.status === 422 && error?.response?.data?.errors) {
      const serverErrors = error.response.data.errors
      Object.keys(serverErrors).forEach(key => {
        errors[key] = serverErrors[key][0]
      })
      toast.error('Revisa los campos marcados.')
    } else {
      toast.error(error?.response?.data?.message || 'No se pudo guardar la hoja de ruta.')
    }
  } finally {
    isSaving.value = false
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="680"
    persistent
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard>
      <VCardTitle class="d-flex align-center justify-space-between pa-4">
        <span class="text-h6">{{ dialogTitle }}</span>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          :disabled="isSaving"
          @click="closeDialog"
        />
      </VCardTitle>

      <VDivider />

      <VForm @submit.prevent="handleSubmit">
        <VCardText class="pa-4">
          <VRow>
            <VCol cols="12">
              <VTextField
                v-model="form.title"
                label="Título de la hoja de ruta"
                placeholder="Ej. Plan Comercial Febrero 2027"
                variant="outlined"
                density="compact"
                :error-messages="errors.title"
              />
            </VCol>

            <VCol cols="12">
              <VTextarea
                v-model="form.description"
                label="Descripción / contexto"
                variant="outlined"
                density="compact"
                rows="2"
                auto-grow
                :error-messages="errors.description"
              />
            </VCol>

            <VCol
              cols="12"
              md="4"
            >
              <VTextField
                v-model="form.start_date"
                label="Fecha inicio"
                type="date"
                variant="outlined"
                density="compact"
                :error-messages="errors.start_date"
              />
            </VCol>

            <VCol
              cols="12"
              md="4"
            >
              <VTextField
                v-model="form.end_date"
                label="Fecha fin"
                type="date"
                variant="outlined"
                density="compact"
                :error-messages="errors.end_date"
              />
            </VCol>

            <VCol
              cols="12"
              md="4"
            >
              <VSelect
                v-model="form.status"
                :items="statusOptions"
                item-title="title"
                item-value="value"
                label="Estado"
                variant="outlined"
                density="compact"
                :error-messages="errors.status"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.global_goal"
                label="Meta global"
                placeholder="Ej. 6 a 10 farmacias nuevas activas"
                variant="outlined"
                density="compact"
                :error-messages="errors.global_goal"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VSelect
                v-model="form.owner_user_id"
                :items="assignableUsers"
                item-title="name"
                item-value="id"
                label="Usuario propietario"
                variant="outlined"
                density="compact"
                clearable
                :error-messages="errors.owner_user_id"
              />
            </VCol>

            <VCol
              v-if="!isEditMode"
              cols="12"
            >
              <VSelect
                v-model="form.assigned_user_ids"
                :items="assignableUsers"
                item-title="name"
                item-value="id"
                label="Usuarios que podrán ver esta hoja de ruta"
                variant="outlined"
                density="compact"
                multiple
                chips
                closable-chips
              />
            </VCol>
          </VRow>
        </VCardText>

        <VDivider />

        <VCardActions class="pa-4 justify-end ga-2">
          <VBtn
            variant="outlined"
            :disabled="isSaving"
            @click="closeDialog"
          >
            Cancelar
          </VBtn>
          <VBtn
            color="primary"
            type="submit"
            :loading="isSaving"
            :disabled="isSaving"
          >
            {{ isEditMode ? 'Guardar cambios' : 'Crear hoja de ruta' }}
          </VBtn>
        </VCardActions>
      </VForm>
    </VCard>
  </VDialog>
</template>
