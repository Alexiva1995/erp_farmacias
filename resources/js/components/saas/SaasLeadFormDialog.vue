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
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isSaving = ref(false)
const errors = reactive({})

const form = reactive({
  pharmacy_name: '',
  owner_name: '',
  phone: '',
  channel: 'whatsapp',
  status: 'contacted',
  next_follow_up_at: '',
  demo_scheduled_at: '',
  notes: '',
  current_system: '',
  main_pain_point: '',
  main_objection: '',
})

const isEditMode = computed(() => Boolean(props.lead?.id))
const dialogTitle = computed(() => (isEditMode.value ? 'Editar potencial cliente' : 'Nuevo potencial cliente'))

const clearErrors = () => {
  Object.keys(errors).forEach(key => {
    delete errors[key]
  })
}

const resetForm = () => {
  clearErrors()
  if (props.lead) {
    form.pharmacy_name = props.lead.pharmacy_name || ''
    form.owner_name = props.lead.owner_name || ''
    form.phone = props.lead.phone || ''
    form.channel = props.lead.channel || 'whatsapp'
    form.status = props.lead.status || 'contacted'
    form.next_follow_up_at = props.lead.next_follow_up_at || ''
    form.demo_scheduled_at = props.lead.demo_scheduled_at || ''
    form.notes = props.lead.notes || ''
    form.current_system = props.lead.current_system || ''
    form.main_pain_point = props.lead.main_pain_point || ''
    form.main_objection = props.lead.main_objection || ''
  } else {
    form.pharmacy_name = ''
    form.owner_name = ''
    form.phone = ''
    form.channel = 'whatsapp'
    form.status = 'contacted'
    form.next_follow_up_at = ''
    form.demo_scheduled_at = ''
    form.notes = ''
    form.current_system = ''
    form.main_pain_point = ''
    form.main_objection = ''
  }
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

  const payload = {
    pharmacy_name: form.pharmacy_name || null,
    owner_name: form.owner_name || null,
    phone: form.phone || null,
    channel: form.channel,
    status: form.status,
    next_follow_up_at: form.next_follow_up_at || null,
    demo_scheduled_at: form.demo_scheduled_at || null,
    notes: form.notes || null,
    current_system: form.current_system || null,
    main_pain_point: form.main_pain_point || null,
    main_objection: form.main_objection || null,
  }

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
      toast.error(error?.response?.data?.message || 'No se pudo guardar el potencial cliente.')
    }
  } finally {
    isSaving.value = false
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="640"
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
            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.pharmacy_name"
                label="Farmacia"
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
                label="Dueño / Contacto"
                placeholder="Ej. Catherine Martinez"
                variant="outlined"
                density="compact"
                :error-messages="errors.owner_name"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.phone"
                label="Teléfono"
                placeholder="+58 414-0000000"
                variant="outlined"
                density="compact"
                prepend-inner-icon="tabler-phone"
                :error-messages="errors.phone"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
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

            <VCol
              cols="12"
              md="6"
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
              md="6"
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
