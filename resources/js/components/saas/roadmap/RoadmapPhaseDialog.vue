<script setup>
import { ref, reactive, computed, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  roadmapId: {
    type: Number,
    default: null,
  },
  phase: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isSaving = ref(false)
const errors = reactive({})

const colorOptions = [
  { title: 'Primario (Tova)', value: 'primary' },
  { title: 'Éxito (Completada)', value: 'success' },
  { title: 'Advertencia', value: 'warning' },
  { title: 'Error', value: 'error' },
  { title: 'Neutro', value: 'secondary' },
]

const form = reactive({
  title: '',
  date_range_label: '',
  goal: '',
  start_date: '',
  end_date: '',
  color: 'primary',
})

const isEditMode = computed(() => Boolean(props.phase?.id))
const drawerTitle = computed(() => (isEditMode.value ? 'Editar fase' : 'Nueva fase'))
const drawerSubtitle = computed(() => (
  isEditMode.value
    ? 'Actualiza el nombre, rango de fechas y meta de esta fase.'
    : 'Define una etapa para agrupar tareas dentro de la hoja de ruta.'
))

const resetForm = () => {
  Object.keys(errors).forEach(key => {
    delete errors[key]
  })

  if (props.phase) {
    form.title = props.phase.title || ''
    form.date_range_label = props.phase.date_range_label || ''
    form.goal = props.phase.goal || ''
    form.start_date = props.phase.start_date || ''
    form.end_date = props.phase.end_date || ''
    form.color = props.phase.color || 'primary'
  } else {
    form.title = ''
    form.date_range_label = ''
    form.goal = ''
    form.start_date = ''
    form.end_date = ''
    form.color = 'primary'
  }
}

watch(
  () => [props.modelValue, props.phase],
  ([isOpen]) => {
    if (isOpen) {
      resetForm()
    }
  },
)

const closeDrawer = () => {
  emit('update:modelValue', false)
}

const handleSubmit = async () => {
  Object.keys(errors).forEach(key => {
    delete errors[key]
  })
  isSaving.value = true

  const payload = {
    title: form.title,
    date_range_label: form.date_range_label || null,
    goal: form.goal || null,
    start_date: form.start_date || null,
    end_date: form.end_date || null,
    color: form.color,
  }

  try {
    const response = isEditMode.value
      ? await axios.put(`/central/saas/roadmaps/phases/${props.phase.id}`, payload)
      : await axios.post(`/central/saas/roadmaps/${props.roadmapId}/phases`, payload)

    toast.success(response.data?.message || 'Fase guardada.')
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
      toast.error(error?.response?.data?.message || 'No se pudo guardar la fase.')
    }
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
    class="bg-surface"
    :style="{ zIndex: 2400, maxWidth: '100vw' }"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div class="d-flex flex-column h-100 bg-surface">
      <!-- Cabecera neutra sticky -->
      <div class="roadmap-phase-header d-flex align-center justify-space-between ga-3 px-5 py-4 bg-surface">
        <div class="d-flex align-center ga-3 min-width-0">
          <VAvatar
            variant="tonal"
            color="primary"
            size="36"
            rounded="lg"
            class="flex-shrink-0"
          >
            <VIcon
              :icon="isEditMode ? 'tabler-edit' : 'tabler-flag-plus'"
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
      <VForm
        class="flex-grow-1 overflow-y-auto px-5 py-4"
        @submit.prevent="handleSubmit"
      >
        <VRow dense>
          <VCol
            cols="12"
            class="mb-2"
          >
            <VTextField
              v-model="form.title"
              label="Nombre de la fase"
              placeholder="Ej. Fase 1: Lanzamiento y tracción"
              variant="outlined"
              density="compact"
              :error-messages="errors.title"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
            class="mb-2"
          >
            <VTextField
              v-model="form.date_range_label"
              label="Etiqueta de fechas"
              placeholder="Ej. 2 al 8 de enero"
              variant="outlined"
              density="compact"
              :error-messages="errors.date_range_label"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
            class="mb-2"
          >
            <VSelect
              v-model="form.color"
              :items="colorOptions"
              item-title="title"
              item-value="value"
              label="Referencia semántica"
              variant="outlined"
              density="compact"
              :error-messages="errors.color"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
            class="mb-2"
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
            md="6"
            class="mb-2"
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

          <VCol cols="12">
            <VTextField
              v-model="form.goal"
              label="Meta de la fase"
              placeholder="Ej. 10 visitas físicas, 4 a 6 demos, 2 farmacias instaladas"
              variant="outlined"
              density="compact"
              :error-messages="errors.goal"
            />
          </VCol>
        </VRow>
      </VForm>

      <!-- Footer sticky -->
      <div class="roadmap-phase-footer d-flex align-center justify-end ga-2 px-5 py-3 bg-surface">
        <VBtn
          variant="outlined"
          color="default"
          height="38"
          class="text-none font-weight-medium"
          :disabled="isSaving"
          @click="closeDrawer"
        >
          Cancelar
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          height="38"
          class="text-none font-weight-medium"
          :loading="isSaving"
          :disabled="isSaving"
          @click="handleSubmit"
        >
          {{ isEditMode ? 'Guardar cambios' : 'Crear fase' }}
        </VBtn>
      </div>
    </div>
  </VNavigationDrawer>
</template>

<style scoped>
.roadmap-phase-header {
  position: sticky;
  inset-block-start: 0;
  z-index: 2;
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.roadmap-phase-footer {
  position: sticky;
  inset-block-end: 0;
  z-index: 2;
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
</style>
