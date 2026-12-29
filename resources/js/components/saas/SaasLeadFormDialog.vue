<script setup>
import { ref, reactive, watch, computed } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'
import { VENEZUELA_STATES, resolveStateFromCity } from '@/constants/venezuelaGeo'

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
  sellerOptions: {
    type: Array,
    default: () => [],
  },
  isAdmin: {
    type: Boolean,
    default: false,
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
  chain: '',
  city: '',
  state_name: '',
  address: '',
  google_maps_url: '',
  channel: 'whatsapp',
  status: 'sin_contactar',
  priority: 'media',
  next_follow_up_at: '',
  seller_id: null,
  notes: '',
})

const form = reactive(emptyForm())

const isEditMode = computed(() => Boolean(props.lead?.id))
const dialogTitle = computed(() => (isEditMode.value ? 'Editar lead' : 'Nuevo lead'))
const dialogSubtitle = computed(() => (isEditMode.value ? 'Actualización de prospecto comercial' : 'Registro de prospecto comercial'))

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

// Autocompleta el estado de Venezuela cuando se escribe o selecciona una ciudad conocida
watch(
  () => form.city,
  newCity => {
    const resolved = resolveStateFromCity(newCity)
    if (resolved) {
      form.state_name = resolved
    }
  },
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
    <VCard class="detail-dialog-card overflow-hidden border-0 elevation-12">
      <VCardTitle class="pa-0">
        <div class="header-gradient pa-3 d-flex align-center">
          <VAvatar
            color="white"
            variant="flat"
            size="40"
            class="me-3 elevation-2"
          >
            <VIcon
              :icon="isEditMode ? 'tabler-edit' : 'tabler-user-plus'"
              color="primary"
              size="22"
            />
          </VAvatar>
          <div>
            <h2 class="text-subtitle-2 font-weight-black text-white mb-0">
              {{ dialogTitle }}
            </h2>
            <span class="text-super-xs text-white opacity-75 font-weight-bold text-uppercase">
              {{ dialogSubtitle }}
            </span>
          </div>
          <VSpacer />
          <VBtn
            icon="tabler-x"
            variant="tonal"
            color="white"
            size="x-small"
            :disabled="isSaving"
            @click="closeDialog"
          />
        </div>
      </VCardTitle>

      <VDivider />

      <VForm
        class="d-flex flex-column overflow-hidden"
        @submit.prevent="handleSubmit"
      >
        <VCardText class="pa-4">
          <VRow dense>
            <VCol
              cols="12"
              sm="6"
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
              sm="6"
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
              sm="4"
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
              sm="4"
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
              sm="4"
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
              md="4"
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
              md="3"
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
              md="5"
            >
              <VTextField
                v-model="form.chain"
                label="Grupo / Cadena"
                placeholder="Ej. Grupo Farmas..."
                variant="outlined"
                density="compact"
                :error-messages="errors.chain"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="6"
            >
              <VCombobox
                v-model="form.city"
                :items="cityOptions"
                label="Ciudad"
                name="lead_form_city"
                autocomplete="new-password"
                variant="outlined"
                density="compact"
                :error-messages="errors.city"
              />
            </VCol>

            <VCol
              cols="12"
              sm="6"
              md="6"
            >
              <VAutocomplete
                v-model="form.state_name"
                :items="VENEZUELA_STATES"
                label="Estado"
                name="lead_form_state"
                autocomplete="new-password"
                variant="outlined"
                density="compact"
                clearable
                :error-messages="errors.state_name"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.address"
                label="Dirección / zona"
                variant="outlined"
                density="compact"
                :error-messages="errors.address"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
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
              cols="6"
              md="3"
            >
              <VSelect
                v-model="form.status"
                :items="statusOptions"
                item-title="title"
                item-value="value"
                label="Estado comercial"
                variant="outlined"
                density="compact"
                :error-messages="errors.status"
              />
            </VCol>

            <VCol
              cols="6"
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
              cols="6"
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
              cols="6"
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

            <VCol
              v-if="isAdmin"
              cols="12"
              md="6"
            >
              <VAutocomplete
                v-model="form.seller_id"
                :items="sellerOptions"
                item-title="title"
                item-value="value"
                label="Vendedor asignado"
                placeholder="Sin asignar"
                variant="outlined"
                density="compact"
                clearable
                :error-messages="errors.seller_id"
              />
            </VCol>

            <VCol
              cols="12"
              :md="isAdmin ? 6 : 12"
            >
              <VTextarea
                v-model="form.notes"
                label="Notas"
                placeholder="Detalles de la conversación, requerimientos, ubicación..."
                variant="outlined"
                density="compact"
                rows="2"
                auto-grow
                hide-details="auto"
                :error-messages="errors.notes"
              />
            </VCol>
          </VRow>
        </VCardText>

        <VDivider />

        <VCardActions class="pa-3 border-t">
          <VRow
            dense
            class="w-100 ma-0"
          >
            <VCol
              cols="6"
              class="pa-1"
            >
              <VBtn
                color="secondary"
                variant="outlined"
                size="large"
                height="46"
                block
                class="font-weight-black rounded-lg text-button text-uppercase"
                :disabled="isSaving"
                @click="closeDialog"
              >
                Cancelar
              </VBtn>
            </VCol>
            <VCol
              cols="6"
              class="pa-1"
            >
              <VBtn
                color="primary"
                variant="flat"
                size="large"
                height="46"
                block
                class="font-weight-black rounded-lg shadow-primary text-button text-uppercase"
                type="submit"
                :loading="isSaving"
                :disabled="isSaving"
              >
                {{ isEditMode ? 'Guardar cambios' : 'Registrar' }}
              </VBtn>
            </VCol>
          </VRow>
        </VCardActions>
      </VForm>
    </VCard>
  </VDialog>
</template>

<style scoped>
.header-gradient {
  background: var(--brand-gradient) !important;
}

.detail-dialog-card {
  border-radius: 12px !important;
}

.shadow-primary {
  box-shadow: 0 4px 14px 0 rgba(var(--v-theme-primary), 0.39) !important;
}

.text-super-xs {
  font-size: 0.65rem !important;
  line-height: normal;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), 0.08) !important;
}
</style>
