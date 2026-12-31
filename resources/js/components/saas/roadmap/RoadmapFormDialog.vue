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
const drawerTitle = computed(() => (isEditMode.value ? 'Editar hoja de ruta' : 'Nueva hoja de ruta'))
const drawerSubtitle = computed(() => (
  isEditMode.value
    ? 'Actualiza el contexto, fechas, meta global y propietario.'
    : 'Configura un nuevo plan de ejecución comercial por fases.'
))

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
)

const closeDrawer = () => {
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
    closeDrawer()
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
  <VNavigationDrawer
    :model-value="modelValue"
    location="end"
    temporary
    :width="700"
    :scrim="true"
    class="bg-surface"
    :style="{ zIndex: 2400, maxWidth: '100vw' }"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div class="d-flex flex-column h-100 bg-surface">
      <!-- Cabecera neutra sticky -->
      <div class="roadmap-form-header d-flex align-center justify-space-between gap-3 px-5 py-4 bg-surface">
        <div class="d-flex align-center gap-3 min-width-0">
          <VAvatar
            variant="tonal"
            color="primary"
            size="36"
            rounded="lg"
            class="flex-shrink-0"
          >
            <VIcon
              :icon="isEditMode ? 'tabler-edit' : 'tabler-route'"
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
        id="roadmap-form"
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
              label="Título de la hoja de ruta"
              placeholder="Ej. Plan comercial febrero 2027"
              variant="outlined"
              density="compact"
              :error-messages="errors.title"
            />
          </VCol>

          <VCol
            cols="12"
            class="mb-2"
          >
            <VTextarea
              v-model="form.description"
              label="Descripción y contexto"
              placeholder="Resume el enfoque, público objetivo y entregables principales..."
              variant="outlined"
              density="compact"
              rows="2"
              auto-grow
              :error-messages="errors.description"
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
              :error-messages="errors.status"
            />
          </VCol>

          <VCol
            cols="12"
            md="6"
            class="mb-2"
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
            cols="12"
            class="mb-2"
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
            v-if="!isEditMode"
            cols="12"
          >
            <VSelect
              v-model="form.assigned_user_ids"
              :items="assignableUsers"
              item-title="name"
              item-value="id"
              label="Usuarios con acceso a esta hoja de ruta"
              variant="outlined"
              density="compact"
              multiple
              chips
              closable-chips
            />
          </VCol>
        </VRow>
      </VForm>

      <!-- Footer sticky -->
      <div class="roadmap-form-footer d-flex align-center justify-end gap-2 px-5 py-3 bg-surface">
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
          color="primary"
          variant="flat"
          height="38"
          class="text-none text-body-2 font-weight-medium"
          :loading="isSaving"
          :disabled="isSaving"
          @click="handleSubmit"
        >
          {{ isEditMode ? 'Guardar cambios' : 'Crear hoja de ruta' }}
        </VBtn>
      </div>
    </div>
  </VNavigationDrawer>
</template>

<style scoped>
.roadmap-form-header {
  position: sticky;
  inset-block-start: 0;
  z-index: 2;
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.roadmap-form-footer {
  position: sticky;
  inset-block-end: 0;
  z-index: 2;
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
</style>
