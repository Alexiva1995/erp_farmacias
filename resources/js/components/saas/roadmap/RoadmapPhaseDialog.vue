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
  { title: 'Primario', value: 'primary' },
  { title: 'Info', value: 'info' },
  { title: 'Advertencia', value: 'warning' },
  { title: 'Secundario', value: 'secondary' },
  { title: 'Éxito', value: 'success' },
  { title: 'Error', value: 'error' },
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
const dialogTitle = computed(() => (isEditMode.value ? 'Editar fase' : 'Nueva fase'))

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
  { immediate: true },
)

const closeDialog = () => {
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
    closeDialog()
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
  <VDialog
    :model-value="modelValue"
    max-width="580"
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
                label="Nombre de la fase"
                placeholder="Ej. Fase 1: Lanzamiento y Tracción"
                variant="outlined"
                density="compact"
                :error-messages="errors.title"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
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
            >
              <VSelect
                v-model="form.color"
                :items="colorOptions"
                item-title="title"
                item-value="value"
                label="Color"
                variant="outlined"
                density="compact"
                :error-messages="errors.color"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.start_date"
                label="Inicio"
                type="date"
                variant="outlined"
                density="compact"
                :error-messages="errors.start_date"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.end_date"
                label="Fin"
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
                placeholder="Ej. 10 visitas físicas, 4–6 demos, 2 farmacias instaladas."
                variant="outlined"
                density="compact"
                :error-messages="errors.goal"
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
            {{ isEditMode ? 'Guardar cambios' : 'Crear fase' }}
          </VBtn>
        </VCardActions>
      </VForm>
    </VCard>
  </VDialog>
</template>
