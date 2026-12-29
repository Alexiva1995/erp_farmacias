<script setup>
import { ref, reactive, watch, computed } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  lead: {
    type: Object,
    default: null,
  },
  channelOptions: {
    type: Array,
    default: () => [],
  },
  statusOptions: {
    type: Array,
    default: () => [],
  },
  priorityOptions: {
    type: Array,
    default: () => [
      { title: 'Alta', value: 'alta' },
      { title: 'Media', value: 'media' },
      { title: 'Baja', value: 'baja' },
    ],
  },
  cityOptions: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isSaving = ref(false)
const errors = reactive({})

const emptyForm = () => ({
  pharmacy_name: '',
  owner_name: '',
  phone: '',
  phone_secondary: '',
  whatsapp: '',
  email: '',
  rif: '',
  city: '',
  state_name: '',
  address: '',
  google_maps_url: '',
  channel: 'whatsapp',
  status: 'sin_contactar',
  priority: 'media',
  next_follow_up_at: '',
  demo_scheduled_at: '',
  notes: '',
  current_system: '',
  main_pain_point: '',
  main_objection: '',
})

const form = reactive(emptyForm())

const isEditMode = computed(() => Boolean(props.lead?.id))
const dialogTitle = computed(() => (isEditMode.value ? 'Editar lead' : 'Nuevo lead'))

const clearErrors = () => {
  Object.keys(errors).forEach(key => {
    delete errors[key]
  })
}

const resetForm = () => {
  clearErrors()
  const base = emptyForm()
  Object.keys(base).forEach(key => {
    form[key] = props.lead ? (props.lead[key] ?? base[key]) : base[key]
  })
}

watch(
  () => [props.modelValue, props.lead],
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

  const payload = {}
  Object.keys(form).forEach(key => {
    payload[key] = form[key] === '' ? null : form[key]
  })
  payload.channel = form.channel
  payload.status = form.status
  payload.priority = form.priority

  try {
    const response = isEditMode.value
      ? await axios.put(`/central/saas/leads/${props.lead.id}`, payload)
      : await axios.post('/central/saas/leads', payload)

    toast.success(response.data?.message || 'Guardado correctamente.')
    emit('saved', response.data?.data)
    closeDialog()
  } catch (error) {
    const status = error?.response?.status
    if (status === 422 && error?.response?.data?.errors) {
      const serverErrors = error.response.data.errors
      Object.keys(serverErrors).forEach(key => {
        errors[key] = serverErrors[key][0]
      })
      toast.error('Revisa los campos marcados.')
    } else {
      toast.error(error?.response?.data?.message || 'No se pudo guardar el lead.')
    }
  } finally {
    isSaving.value = false
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="760"
    persistent
    scrollable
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

      <VForm
        class="d-flex flex-column overflow-hidden"
        @submit.prevent="handleSubmit"
      >
        <VCardText class="pa-4">
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.pharmacy_name"
                label="Negocio"
                placeholder="Ej. Farmacia Santa Teresa"
                variant="outlined"
                density="compact"
                :error-messages="errors.pharmacy_name"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.owner_name"
                label="Persona de contacto"
                variant="outlined"
                density="compact"
                :error-messages="errors.owner_name"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="4"
            >
              <VTextField
                v-model="form.phone"
                label="Teléfono"
                placeholder="0414-0000000"
                variant="outlined"
                density="compact"
                prepend-inner-icon="tabler-phone"
                :error-messages="errors.phone"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="4"
            >
              <VTextField
                v-model="form.phone_secondary"
                label="Teléfono secundario"
                variant="outlined"
                density="compact"
                :error-messages="errors.phone_secondary"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="4"
            >
              <VTextField
                v-model="form.whatsapp"
                label="WhatsApp (con 58)"
                placeholder="584140000000"
                variant="outlined"
                density="compact"
                prepend-inner-icon="tabler-brand-whatsapp"
                :error-messages="errors.whatsapp"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="6"
            >
              <VTextField
                v-model="form.email"
                label="Correo"
                type="email"
                variant="outlined"
                density="compact"
                :error-messages="errors.email"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="6"
            >
              <VTextField
                v-model="form.rif"
                label="RIF"
                variant="outlined"
                density="compact"
                :error-messages="errors.rif"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <VCombobox
                v-model="form.city"
                :items="cityOptions"
                label="Ciudad"
                variant="outlined"
                density="compact"
                :error-messages="errors.city"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
            >
              <VTextField
                v-model="form.state_name"
                label="Estado (geográfico)"
                variant="outlined"
                density="compact"
                :error-messages="errors.state_name"
              />
            </VCol>

            <VCol cols="12">
              <VTextField
                v-model="form.address"
                label="Dirección / zona"
                variant="outlined"
                density="compact"
                :error-messages="errors.address"
              />
            </VCol>

            <VCol cols="12">
              <VTextField
                v-model="form.google_maps_url"
                label="Link de Google Maps"
                placeholder="https://www.google.com/maps/place/..."
                type="url"
                variant="outlined"
                density="compact"
                prepend-inner-icon="tabler-map-pin"
                :error-messages="errors.google_maps_url"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="3"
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
              sm="6"
              md="3"
            >
              <VSelect
                v-model="form.priority"
                :items="priorityOptions"
                item-title="title"
                item-value="value"
                label="Prioridad"
                variant="outlined"
                density="compact"
                :error-messages="errors.priority"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="3"
            >
              <VSelect
                v-model="form.channel"
                :items="channelOptions"
                item-title="title"
                item-value="value"
                label="Canal"
                variant="outlined"
                density="compact"
                :error-messages="errors.channel"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="3"
            >
              <VTextField
                v-model="form.next_follow_up_at"
                label="Próximo seguimiento"
                type="date"
                variant="outlined"
                density="compact"
                :error-messages="errors.next_follow_up_at"
              />
            </VCol>

            <VCol cols="12">
              <VTextarea
                v-model="form.notes"
                label="Notas"
                placeholder="Detalles de la conversación, requerimientos, ubicación..."
                variant="outlined"
                density="compact"
                rows="3"
                auto-grow
                :error-messages="errors.notes"
              />
            </VCol>

            <VCol cols="12">
              <VDivider class="mb-2" />
              <div class="text-caption font-weight-semibold text-medium-emphasis mb-2">
                Brief para Demo (traspaso de 3 líneas) y objeciones
              </div>
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.current_system"
                label="Sistema actual"
                placeholder="Excel, cuaderno, otro ERP..."
                variant="outlined"
                density="compact"
                :error-messages="errors.current_system"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.demo_scheduled_at"
                label="Fecha y hora de Demo"
                type="datetime-local"
                variant="outlined"
                density="compact"
                :error-messages="errors.demo_scheduled_at"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.main_pain_point"
                label="Dolor principal"
                placeholder="Comprar caro, vencimientos, descuadre de caja..."
                variant="outlined"
                density="compact"
                :error-messages="errors.main_pain_point"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.main_objection"
                label="Objeción principal (para reunión de viernes)"
                placeholder="Precio, falta de tiempo, migración..."
                variant="outlined"
                density="compact"
                :error-messages="errors.main_objection"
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
            {{ isEditMode ? 'Guardar cambios' : 'Registrar' }}
          </VBtn>
        </VCardActions>
      </VForm>
    </VCard>
  </VDialog>
</template>
