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

// Etiquetas legibles de respaldo para evitar valores crudos como "sin_contactar"
const statusLabelMap = {
  sin_contactar: 'Sin contactar',
  contactado: 'Contactado',
  en_seguimiento: 'En seguimiento',
  demo_agendada: 'Demo agendada',
  cliente: 'Cliente',
  descartado: 'Descartado',
}

const normalizedStatusOptions = computed(() => {
  if (props.statusOptions.length > 0) {
    return props.statusOptions.map(item => {
      if (typeof item === 'string') {
        return { title: statusLabelMap[item] || item, value: item }
      }

      return {
        title: statusLabelMap[item.value] || item.title || item.value,
        value: item.value,
      }
    })
  }

  return Object.entries(statusLabelMap).map(([value, title]) => ({ title, value }))
})

const normalizedChannelOptions = computed(() => {
  if (props.channelOptions.length > 0) return props.channelOptions

  return [
    { title: 'Referido', value: 'referred' },
    { title: 'WhatsApp', value: 'whatsapp' },
    { title: 'Ads', value: 'ads' },
    { title: 'Visita', value: 'visit' },
  ]
})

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
const drawerTitle = computed(() => (isEditMode.value ? 'Editar lead' : 'Nuevo lead'))
const drawerSubtitle = computed(() => (
  isEditMode.value
    ? 'Actualiza los datos de contacto y seguimiento comercial.'
    : 'Registra un nuevo prospecto comercial.'
))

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

const closeDrawer = () => {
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
    closeDrawer()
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
  <VNavigationDrawer
    :model-value="modelValue"
    location="end"
    temporary
    :width="740"
    :scrim="true"
    class="bg-surface"
    :style="{ zIndex: 2400, maxWidth: '100vw' }"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div class="d-flex flex-column h-100 bg-surface">
      <!-- Cabecera neutra sticky -->
      <div class="lead-drawer-header d-flex align-center justify-space-between gap-3 px-5 py-4 bg-surface">
        <div class="d-flex align-center gap-3 min-width-0">
          <VAvatar
            variant="tonal"
            color="primary"
            size="36"
            rounded="lg"
            class="flex-shrink-0"
          >
            <VIcon
              :icon="isEditMode ? 'tabler-edit' : 'tabler-user-plus'"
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
        <!-- Sección: Datos del negocio -->
        <div class="mb-5">
          <h3 class="text-body-2 font-weight-semibold text-high-emphasis mb-3">
            Datos del negocio
          </h3>
          <VRow dense>
            <VCol
              cols="12"
              md="6"
              class="mb-2"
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
              class="mb-2"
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
              md="6"
              class="mb-2"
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
              md="6"
              class="mb-2"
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
              md="6"
              class="mb-2"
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
              md="6"
              class="mb-2"
            >
              <VTextField
                v-model="form.email"
                label="Correo electrónico"
                type="email"
                variant="outlined"
                density="compact"
                :error-messages="errors.email"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
              class="mb-2"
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
              md="6"
              class="mb-2"
            >
              <VTextField
                v-model="form.chain"
                label="Grupo o cadena"
                placeholder="Ej. Grupo Farmas..."
                variant="outlined"
                density="compact"
                :error-messages="errors.chain"
              />
            </VCol>
          </VRow>
        </div>

        <VDivider class="mb-5" />

        <!-- Sección: Ubicación -->
        <div class="mb-5">
          <h3 class="text-body-2 font-weight-semibold text-high-emphasis mb-3">
            Ubicación
          </h3>
          <VRow dense>
            <VCol
              cols="12"
              md="6"
              class="mb-2"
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
              md="6"
              class="mb-2"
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
              class="mb-2"
            >
              <VTextField
                v-model="form.address"
                label="Dirección o zona"
                variant="outlined"
                density="compact"
                :error-messages="errors.address"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
              class="mb-2"
            >
              <VTextField
                v-model="form.google_maps_url"
                label="Enlace de Google Maps"
                placeholder="https://www.google.com/maps/place/..."
                type="url"
                variant="outlined"
                density="compact"
                prepend-inner-icon="tabler-map-pin"
                :error-messages="errors.google_maps_url"
              />
            </VCol>
          </VRow>
        </div>

        <VDivider class="mb-5" />

        <!-- Sección: Seguimiento comercial -->
        <div>
          <h3 class="text-body-2 font-weight-semibold text-high-emphasis mb-3">
            Seguimiento comercial
          </h3>
          <VRow dense>
            <VCol
              cols="12"
              md="6"
              class="mb-2"
            >
              <VSelect
                v-model="form.status"
                :items="normalizedStatusOptions"
                item-title="title"
                item-value="value"
                label="Estado comercial"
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
              md="6"
              class="mb-2"
            >
              <VSelect
                v-model="form.channel"
                :items="normalizedChannelOptions"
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
              class="mb-2"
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
              class="mb-2"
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

            <VCol cols="12">
              <VTextarea
                v-model="form.notes"
                label="Notas"
                placeholder="Detalles de la conversación, requerimientos, ubicación..."
                variant="outlined"
                density="compact"
                rows="3"
                auto-grow
                hide-details="auto"
                :error-messages="errors.notes"
              />
            </VCol>
          </VRow>
        </div>
      </VForm>

      <!-- Footer sticky -->
      <div class="lead-drawer-footer d-flex align-center justify-end gap-2 px-5 py-3 bg-surface">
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
          {{ isEditMode ? 'Guardar cambios' : 'Registrar lead' }}
        </VBtn>
      </div>
    </div>
  </VNavigationDrawer>
</template>

<style scoped>
.lead-drawer-header {
  position: sticky;
  inset-block-start: 0;
  z-index: 2;
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.lead-drawer-footer {
  position: sticky;
  inset-block-end: 0;
  z-index: 2;
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
</style>
