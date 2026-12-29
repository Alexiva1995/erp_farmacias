<script setup>
import { ref, reactive, watch } from 'vue'
import axios from '@/plugins/axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  defaultDate: {
    type: String,
    default: '',
  },
  defaultZone: {
    type: String,
    default: '',
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isSaving = ref(false)
const errors = reactive({})

const form = reactive({
  route_date: new Date().toISOString().slice(0, 10),
  zone: '',
  pharmacy_name: '',
  visited_at: new Date().toTimeString().slice(0, 5),
  notes: '',
  photo: null,
  create_lead: true,
  owner_name: '',
  phone: '',
})

const clearErrors = () => {
  Object.keys(errors).forEach(key => {
    delete errors[key]
  })
}

watch(
  () => props.modelValue,
  isOpen => {
    if (!isOpen) return
    clearErrors()
    form.route_date = props.defaultDate || new Date().toISOString().slice(0, 10)
    form.zone = props.defaultZone || ''
    form.pharmacy_name = ''
    form.visited_at = new Date().toTimeString().slice(0, 5)
    form.notes = ''
    form.photo = null
    form.create_lead = true
    form.owner_name = ''
    form.phone = ''
  },
)

const closeDialog = () => {
  emit('update:modelValue', false)
}

const handleFileChange = files => {
  if (Array.isArray(files)) {
    form.photo = files[0] || null
  } else {
    form.photo = files || null
  }
}

const handleSubmit = async () => {
  clearErrors()
  if (!form.photo) {
    errors.photo = 'Adjunta una foto de la fachada o visita.'

    return
  }

  isSaving.value = true
  const body = new FormData()
  body.append('route_date', form.route_date)
  body.append('zone', form.zone || '')
  body.append('pharmacy_name', form.pharmacy_name)
  body.append('visited_at', form.visited_at || '')
  body.append('notes', form.notes || '')
  body.append('photo', form.photo)
  body.append('create_lead', form.create_lead ? '1' : '0')
  if (form.create_lead) {
    body.append('owner_name', form.owner_name || '')
    body.append('phone', form.phone || '')
  }

  try {
    const response = await axios.post('/central/saas/sellers/me/route-logs/visits', body, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })

    toast.success(response.data?.message || 'Visita registrada.')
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
      toast.error(error?.response?.data?.message || 'No se pudo registrar la visita.')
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
        <span class="text-h6">Registrar Visita con Evidencia</span>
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
            <VCol
              cols="12"
              sm="6"
            >
              <VTextField
                v-model="form.route_date"
                label="Fecha de jornada"
                type="date"
                variant="outlined"
                density="compact"
                :error-messages="errors.route_date"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <VTextField
                v-model="form.visited_at"
                label="Hora de visita"
                type="time"
                variant="outlined"
                density="compact"
                :error-messages="errors.visited_at"
              />
            </VCol>

            <VCol
              cols="12"
              sm="7"
            >
              <VTextField
                v-model="form.pharmacy_name"
                label="Nombre de la farmacia"
                placeholder="Ej. Farmacia Los Andes"
                variant="outlined"
                density="compact"
                :error-messages="errors.pharmacy_name"
              />
            </VCol>

            <VCol
              cols="12"
              sm="5"
            >
              <VTextField
                v-model="form.zone"
                label="Zona"
                placeholder="Ej. Mérida centro"
                variant="outlined"
                density="compact"
                :error-messages="errors.zone"
              />
            </VCol>

            <VCol cols="12">
              <VFileInput
                label="Foto de fachada / visita (obligatoria)"
                accept="image/*"
                capture="environment"
                prepend-icon=""
                prepend-inner-icon="tabler-camera"
                variant="outlined"
                density="compact"
                :error-messages="errors.photo"
                @update:model-value="handleFileChange"
              />
            </VCol>

            <VCol cols="12">
              <VSwitch
                v-model="form.create_lead"
                label="Registrar también en Potenciales Clientes (evita doble carga)"
                color="primary"
                density="compact"
                hide-details
              />
            </VCol>

            <template v-if="form.create_lead">
              <VCol
                cols="12"
                sm="6"
              >
                <VTextField
                  v-model="form.owner_name"
                  label="Dueño / Encargado"
                  variant="outlined"
                  density="compact"
                />
              </VCol>

              <VCol
                cols="12"
                sm="6"
              >
                <VTextField
                  v-model="form.phone"
                  label="WhatsApp"
                  placeholder="+58 414-0000000"
                  variant="outlined"
                  density="compact"
                />
              </VCol>
            </template>

            <VCol cols="12">
              <VTextarea
                v-model="form.notes"
                label="Notas rápidas"
                rows="2"
                auto-grow
                variant="outlined"
                density="compact"
                :error-messages="errors.notes"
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
            Guardar visita
          </VBtn>
        </VCardActions>
      </VForm>
    </VCard>
  </VDialog>
</template>
