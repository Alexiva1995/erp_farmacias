<script setup>
import { ref, reactive, computed, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'
import RoadmapConfirmDialog from './RoadmapConfirmDialog.vue'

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
const isDeleteConfirmOpen = ref(false)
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
const drawerTitle = computed(() => (isCreateMode.value ? 'Nueva tarea' : 'Editar tarea'))
const drawerSubtitle = computed(() => (
  isCreateMode.value
    ? 'Agrega una nueva acción a esta fase de la hoja de ruta.'
    : 'Actualiza el estado, fechas y notas de seguimiento.'
))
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
      isDeleteConfirmOpen.value = false
    }
  },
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

const confirmDelete = async () => {
  if (!props.task?.id) return

  isSaving.value = true
  try {
    await axios.delete(`/central/saas/roadmaps/tasks/${props.task.id}`)
    toast.success('Tarea eliminada.')
    isDeleteConfirmOpen.value = false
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
    :width="560"
    :scrim="true"
    class="roadmap-drawer bg-surface"
    :style="{ zIndex: 2400, maxWidth: '100vw' }"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div class="d-flex flex-column h-100 bg-surface">
      <!-- Cabecera neutra sticky -->
      <div class="roadmap-drawer-header d-flex align-center justify-space-between gap-3 px-5 py-4 bg-surface">
        <div class="d-flex align-center gap-3 min-width-0">
          <VAvatar
            variant="tonal"
            color="primary"
            size="36"
            rounded="lg"
            class="flex-shrink-0"
          >
            <VIcon
              :icon="isCreateMode ? 'tabler-plus' : 'tabler-checklist'"
              size="18"
            />
          </VAvatar>
          <div class="min-width-0">
            <h2 class="text-subtitle-1 font-weight-semibold text-high-emphasis text-truncate mb-0">
              {{ drawerTitle }}
            </h2>
            <p class="text-caption text-medium-emphasis text-truncate mb-0">
              {{ drawerSubtitle }}
            </p>
          </div>
        </div>

        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          color="default"
          class="text-medium-emphasis flex-shrink-0"
          :disabled="isSaving"
          aria-label="Cerrar panel"
          @click="closeDrawer"
        />
      </div>

      <!-- Cuerpo desplazable -->
      <div class="flex-grow-1 overflow-y-auto px-5 py-4">
        <VForm @submit.prevent="handleSave">
          <VRow dense>
            <VCol
              cols="12"
              class="mb-2"
            >
              <VTextField
                v-model="form.title"
                label="Tarea"
                placeholder="Ej. Llamar a 5 farmacias referidas"
                variant="outlined"
                density="compact"
                :disabled="fieldsDisabled"
                :error-messages="errors.title"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
              class="mb-2"
            >
              <VTextField
                v-model="form.day_label"
                label="Día o etiqueta"
                placeholder="Ej. Viernes 2 ene"
                variant="outlined"
                density="compact"
                :disabled="fieldsDisabled"
                :error-messages="errors.day_label"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
              class="mb-2"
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

            <VCol
              cols="12"
              md="6"
              class="mb-2"
            >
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

            <VCol
              cols="12"
              class="mb-2"
            >
              <VTextarea
                v-model="form.details"
                label="Detalles, sub-ítems o guion"
                variant="outlined"
                density="compact"
                rows="3"
                auto-grow
                :disabled="fieldsDisabled"
                :error-messages="errors.details"
              />
            </VCol>

            <VCol
              cols="12"
              class="mb-2"
            >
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
                Completada {{ task.completed_by_name ? `por ${task.completed_by_name}` : '' }} el {{ new Date(task.completed_at).toLocaleString('es-VE') }}
              </VAlert>
            </VCol>
          </VRow>
        </VForm>
      </div>

      <!-- Footer sticky -->
      <div class="roadmap-drawer-footer d-flex align-center justify-space-between gap-2 px-5 py-3 bg-surface">
        <div>
          <VBtn
            v-if="isAdmin && !isCreateMode"
            variant="text"
            color="error"
            height="38"
            class="text-none text-body-2 font-weight-medium"
            prepend-icon="tabler-trash"
            :disabled="isSaving"
            @click="isDeleteConfirmOpen = true"
          >
            Eliminar
          </VBtn>
        </div>

        <div class="d-flex align-center gap-2">
          <VBtn
            variant="outlined"
            color="default"
            height="38"
            class="text-none text-body-2 font-weight-medium"
            :disabled="isSaving"
            @click="closeDrawer"
          >
            Cancelar
          </VBtn>
          <VBtn
            v-if="canEditTasks || isAdmin"
            color="primary"
            variant="flat"
            height="38"
            class="text-none text-body-2 font-weight-medium"
            :loading="isSaving"
            :disabled="isSaving"
            @click="handleSave"
          >
            Guardar tarea
          </VBtn>
        </div>
      </div>
    </div>
  </VNavigationDrawer>

  <RoadmapConfirmDialog
    v-model="isDeleteConfirmOpen"
    title="Eliminar tarea"
    message="¿Seguro que deseas eliminar esta tarea de la hoja de ruta? Esta acción no se puede deshacer."
    confirm-text="Eliminar tarea"
    :loading="isSaving"
    @confirm="confirmDelete"
  />
</template>

<style scoped>
.roadmap-drawer-header {
  position: sticky;
  inset-block-start: 0;
  z-index: 2;
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.roadmap-drawer-footer {
  position: sticky;
  inset-block-end: 0;
  z-index: 2;
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
</style>
