<script setup>
import { ref, reactive, computed, watch } from 'vue'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  task: {
    type: Object,
    default: null,
  },
  phaseId: {
    type: Number,
    default: null,
  },
  isAdmin: {
    type: Boolean,
    default: false,
  },
  canEditTasks: {
    type: Boolean,
    default: true,
  },
})

const emit = defineEmits(['update:modelValue', 'saved', 'deleted'])

const isSaving = ref(false)
const errors = reactive({})

const statusOptions = [
  { title: 'Pendiente', value: 'pending' },
  { title: 'En curso', value: 'in_progress' },
  { title: 'Hecho', value: 'done' },
  { title: 'Omitido', value: 'skipped' },
]

const form = reactive({
  title: '',
  details: '',
  day_label: '',
  scheduled_date: '',
  status: 'pending',
  notes: '',
})

const isCreateMode = computed(() => !props.task?.id)
const drawerTitle = computed(() => (isCreateMode.value ? 'Nueva tarea' : 'Seguimiento de tarea'))
const fieldsDisabled = computed(() => !props.isAdmin && !isCreateMode.value)

const resetForm = () => {
  Object.keys(errors).forEach(key => {
    delete errors[key]
  })

  if (props.task) {
    form.title = props.task.title || ''
    form.details = props.task.details || ''
    form.day_label = props.task.day_label || ''
    form.scheduled_date = props.task.scheduled_date || ''
    form.status = props.task.status || 'pending'
    form.notes = props.task.notes || ''
  } else {
    form.title = ''
    form.details = ''
    form.day_label = ''
    form.scheduled_date = ''
    form.status = 'pending'
    form.notes = ''
  }
}

watch(
  () => [props.modelValue, props.task],
  ([isOpen]) => {
    if (isOpen) {
      resetForm()
    }
  },
  { immediate: true },
)

const closeDrawer = () => {
  emit('update:modelValue', false)
}

const handleSave = async () => {
  Object.keys(errors).forEach(key => {
    delete errors[key]
  })
  isSaving.value = true

  try {
    let response
    if (isCreateMode.value) {
      response = await axios.post(`/central/saas/roadmaps/phases/${props.phaseId}/tasks`, {
        title: form.title,
        details: form.details || null,
        day_label: form.day_label || null,
        scheduled_date: form.scheduled_date || null,
        status: form.status,
        notes: form.notes || null,
      })
    } else {
      const payload = {
        status: form.status,
        notes: form.notes || null,
      }
      if (props.isAdmin) {
        payload.title = form.title
        payload.details = form.details || null
        payload.day_label = form.day_label || null
        payload.scheduled_date = form.scheduled_date || null
      }
      response = await axios.put(`/central/saas/roadmaps/tasks/${props.task.id}`, payload)
    }

    toast.success(response.data?.message || 'Tarea guardada.')
    emit('saved', response.data?.data)
    closeDrawer()
  } catch (error) {
    if (error?.response?.status === 422 && error?.response?.data?.errors) {
      const serverErrors = error.response.data.errors
      Object.keys(serverErrors).forEach(key => {
        errors[key] = serverErrors[key][0]
      })
      toast.error('Revisa los campos marcados.')
    } else {
      toast.error(error?.response?.data?.message || 'No se pudo guardar la tarea.')
    }
  } finally {
    isSaving.value = false
  }
}

const handleDelete = async () => {
  if (!props.task?.id) return

  const confirmed = await confirmDialog({
    title: 'Eliminar tarea',
    text: '¿Seguro que deseas eliminar esta tarea de la hoja de ruta?',
    confirmButtonText: 'Eliminar',
  })

  if (!confirmed) return

  isSaving.value = true
  try {
    await axios.delete(`/central/saas/roadmaps/tasks/${props.task.id}`)
    toast.success('Tarea eliminada.')
    emit('deleted', props.task.id)
    closeDrawer()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo eliminar la tarea.')
  } finally {
    isSaving.value = false
  }
}
</script>

<template>
  <VNavigationDrawer
    :model-value="modelValue"
    location="end"
    temporary
    width="440"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div class="d-flex flex-column h-100">
      <div class="d-flex align-center justify-space-between pa-4">
        <span class="text-h6">{{ drawerTitle }}</span>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          :disabled="isSaving"
          @click="closeDrawer"
        />
      </div>

      <VDivider />

      <div class="pa-4 flex-grow-1 overflow-y-auto">
        <VForm @submit.prevent="handleSave">
          <VRow>
            <VCol cols="12">
              <VTextField
                v-model="form.title"
                label="Tarea"
                variant="outlined"
                density="compact"
                :disabled="fieldsDisabled"
                :error-messages="errors.title"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.day_label"
                label="Día / etiqueta"
                placeholder="Ej. Viernes 2 Ene"
                variant="outlined"
                density="compact"
                :disabled="fieldsDisabled"
                :error-messages="errors.day_label"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.scheduled_date"
                label="Fecha objetivo"
                type="date"
                variant="outlined"
                density="compact"
                :disabled="fieldsDisabled"
                :error-messages="errors.scheduled_date"
              />
            </VCol>

            <VCol cols="12">
              <VSelect
                v-model="form.status"
                :items="statusOptions"
                item-title="title"
                item-value="value"
                label="Estado"
                variant="outlined"
                density="compact"
                :disabled="!canEditTasks && !isAdmin"
                :error-messages="errors.status"
              />
            </VCol>

            <VCol cols="12">
              <VTextarea
                v-model="form.details"
                label="Detalles / sub-ítems / guion"
                variant="outlined"
                density="compact"
                rows="3"
                auto-grow
                :disabled="fieldsDisabled"
                :error-messages="errors.details"
              />
            </VCol>

            <VCol cols="12">
              <VTextarea
                v-model="form.notes"
                label="Notas de seguimiento"
                placeholder="Registra avances, resultados, objeciones o enlaces..."
                variant="outlined"
                density="compact"
                rows="4"
                auto-grow
                :disabled="!canEditTasks && !isAdmin"
                :error-messages="errors.notes"
              />
            </VCol>

            <VCol
              v-if="task?.completed_at"
              cols="12"
            >
              <VAlert
                type="success"
                variant="tonal"
                density="compact"
              >
                Completada {{ task.completed_by_name ? `por ${task.completed_by_name}` : '' }} el {{ new Date(task.completed_at).toLocaleString() }}
              </VAlert>
            </VCol>
          </VRow>
        </VForm>
      </div>

      <VDivider />

      <div class="pa-4 d-flex align-center justify-space-between ga-2">
        <VBtn
          v-if="isAdmin && !isCreateMode"
          variant="text"
          color="error"
          prepend-icon="tabler-trash"
          :disabled="isSaving"
          @click="handleDelete"
        >
          Eliminar
        </VBtn>
        <div v-else />

        <div class="d-flex ga-2">
          <VBtn
            variant="outlined"
            :disabled="isSaving"
            @click="closeDrawer"
          >
            Cancelar
          </VBtn>
          <VBtn
            v-if="canEditTasks || isAdmin"
            color="primary"
            :loading="isSaving"
            :disabled="isSaving"
            @click="handleSave"
          >
            Guardar
          </VBtn>
        </div>
      </div>
    </div>
  </VNavigationDrawer>
</template>
