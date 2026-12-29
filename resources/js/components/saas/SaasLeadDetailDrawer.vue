<script setup>
import { ref, computed, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'
import { getLeadPhoneEntries, getLeadPrimaryWhatsAppUrl } from '@/constants/leadWhatsappTemplates'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  lead: {
    type: Object,
    default: null,
  },
  statusOptions: {
    type: Array,
    default: () => [],
  },
  priorityOptions: {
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

const emit = defineEmits(['update:modelValue', 'edit', 'updated'])

const newNote = ref('')
const isSavingNote = ref(false)
const isUpdating = ref(false)
const noteError = ref('')

watch(
  () => [props.modelValue, props.lead?.id],
  () => {
    newNote.value = ''
    noteError.value = ''
  },
)

// Convierte el texto de notas "[fecha] autor: texto" en entradas de línea de tiempo
const timeline = computed(() => {
  const raw = String(props.lead?.notes || '').trim()
  if (!raw) return []

  return raw
    .split('\n')
    .map(line => line.trim())
    .filter(Boolean)
    .map(line => {
      const match = line.match(/^\[(.+?)\]\s*(.*)$/)

      return match ? { date: match[1], text: match[2] } : { date: null, text: line }
    })
    .reverse()
})

const whatsappUrl = computed(() => getLeadPrimaryWhatsAppUrl(props.lead))
const callUrl = computed(() => (props.lead?.phone ? `tel:${props.lead.phone}` : null))
const googleMapsUrl = computed(() => props.lead?.google_maps_url || null)
const phoneEntries = computed(() => getLeadPhoneEntries(props.lead))

const detailRows = computed(() => {
  const l = props.lead || {}

  return [
    { icon: 'tabler-user', label: 'Contacto', value: l.owner_name },
    { icon: 'tabler-user-shield', label: 'Representante legal', value: l.legal_representative },
    { icon: 'tabler-mail', label: 'Correo', value: l.email },
    { icon: 'tabler-id', label: 'RIF', value: l.rif },
    { icon: 'tabler-building-community', label: 'Grupo / Cadena', value: l.chain },
    { icon: 'tabler-map-pin', label: 'Ubicación', value: [l.city, l.state_name].filter(Boolean).join(', ') },
    { icon: 'tabler-map-2', label: 'Dirección', value: l.address },
    { icon: 'tabler-building-store', label: 'Rubro', value: l.business_type },
    { icon: 'tabler-calendar-event', label: 'Próximo seguimiento', value: l.next_follow_up_at },
  ].filter(row => row.value)
})

const formatDateTime = value => {
  if (!value) return 'Nunca'

  return new Date(value).toLocaleString('es-VE', { dateStyle: 'medium', timeStyle: 'short' })
}

const quickUpdate = async (field, value) => {
  if (!props.lead) return
  isUpdating.value = true
  try {
    const response = await axios.patch(`/central/saas/leads/${props.lead.id}/quick-update`, { [field]: value })
    emit('updated', response.data?.data)
    toast.success('Actualizado.')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo actualizar el lead.')
  } finally {
    isUpdating.value = false
  }
}

const addNote = async () => {
  noteError.value = ''
  if (newNote.value.trim().length < 2) {
    noteError.value = 'Escribe la nota de seguimiento.'

    return
  }

  isSavingNote.value = true
  try {
    const response = await axios.post(`/central/saas/leads/${props.lead.id}/notes`, { body: newNote.value })
    newNote.value = ''
    emit('updated', response.data?.data)
    toast.success('Nota registrada.')
  } catch (error) {
    noteError.value = error?.response?.data?.errors?.body?.[0] || ''
    toast.error(error?.response?.data?.message || 'No se pudo registrar la nota.')
  } finally {
    isSavingNote.value = false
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
    <template v-if="lead">
      <div class="pa-4 d-flex align-start justify-space-between ga-2">
        <div>
          <div class="text-h6">
            {{ lead.pharmacy_name || lead.owner_name || lead.phone || `Lead #${lead.id}` }}
          </div>
          <div class="text-caption text-medium-emphasis">
            Último contacto: {{ formatDateTime(lead.last_contact_at) }}
          </div>
        </div>
        <div class="d-flex ga-1">
          <VBtn
            icon="tabler-edit"
            variant="text"
            size="small"
            title="Editar"
            @click="emit('edit', lead)"
          />
          <VBtn
            icon="tabler-x"
            variant="text"
            size="small"
            @click="emit('update:modelValue', false)"
          />
        </div>
      </div>

      <VDivider />

      <div class="pa-4 d-flex flex-wrap ga-2">
        <VBtn
          v-if="whatsappUrl"
          color="success"
          prepend-icon="tabler-brand-whatsapp"
          :href="whatsappUrl"
          target="_blank"
          rel="noopener"
        >
          WhatsApp
        </VBtn>
        <VBtn
          v-if="callUrl"
          variant="outlined"
          prepend-icon="tabler-phone"
          :href="callUrl"
        >
          Llamar
        </VBtn>
        <VBtn
          v-if="googleMapsUrl"
          variant="outlined"
          color="primary"
          prepend-icon="tabler-map-pin"
          :href="googleMapsUrl"
          target="_blank"
          rel="noopener"
        >
          Mapa
        </VBtn>
      </div>

      <div class="px-4 pb-2">
        <VRow dense>
          <VCol cols="6">
            <VSelect
              :model-value="lead.status"
              :items="statusOptions"
              item-title="title"
              item-value="value"
              label="Estado"
              variant="outlined"
              density="compact"
              hide-details
              :loading="isUpdating"
              :disabled="isUpdating"
              @update:model-value="val => quickUpdate('status', val)"
            />
          </VCol>
          <VCol cols="6">
            <VSelect
              :model-value="lead.priority"
              :items="priorityOptions"
              item-title="title"
              item-value="value"
              label="Prioridad"
              variant="outlined"
              density="compact"
              hide-details
              :loading="isUpdating"
              :disabled="isUpdating"
              @update:model-value="val => quickUpdate('priority', val)"
            />
          </VCol>
          <VCol
            v-if="isAdmin"
            cols="12"
          >
            <VAutocomplete
              :model-value="lead.seller_id"
              :items="sellerOptions"
              item-title="title"
              item-value="value"
              label="Vendedor asignado"
              placeholder="Sin asignar"
              variant="outlined"
              density="compact"
              clearable
              hide-details
              :loading="isUpdating"
              :disabled="isUpdating"
              @update:model-value="val => quickUpdate('seller_id', val)"
            />
          </VCol>
        </VRow>
      </div>

      <VList
        density="compact"
        lines="two"
      >
        <VListItem
          v-for="entry in phoneEntries"
          :key="entry.phone"
          prepend-icon="tabler-phone"
          :title="entry.phone"
          :subtitle="entry.label"
        >
          <template #append>
            <div class="d-flex ga-1">
              <VBtn
                icon="tabler-phone"
                size="x-small"
                variant="text"
                color="secondary"
                :href="entry.telUrl"
                title="Llamar"
              />
              <VBtn
                v-if="entry.waUrl"
                icon="tabler-brand-whatsapp"
                size="x-small"
                variant="tonal"
                color="success"
                :href="entry.waUrl"
                target="_blank"
                rel="noopener"
                title="Enviar Mensaje 1 por WhatsApp"
              />
            </div>
          </template>
        </VListItem>

        <VListItem
          v-for="row in detailRows"
          :key="row.label"
          :prepend-icon="row.icon"
          :title="row.value"
          :subtitle="row.label"
        />
      </VList>

      <VDivider />

      <div class="pa-4">
        <div class="text-subtitle-2 mb-2">
          Seguimiento
        </div>

        <VTextarea
          v-model="newNote"
          label="Nueva nota"
          placeholder="Ej. Llamé, quedó en revisar la propuesta el jueves"
          variant="outlined"
          density="compact"
          rows="2"
          auto-grow
          :error-messages="noteError"
          :disabled="isSavingNote"
        />
        <div class="d-flex justify-end mb-4">
          <VBtn
            color="primary"
            size="small"
            prepend-icon="tabler-plus"
            :loading="isSavingNote"
            :disabled="isSavingNote"
            @click="addNote"
          >
            Agregar nota
          </VBtn>
        </div>

        <VTimeline
          v-if="timeline.length"
          density="compact"
          side="end"
          align="start"
        >
          <VTimelineItem
            v-for="(entry, idx) in timeline"
            :key="idx"
            size="x-small"
            dot-color="primary"
          >
            <div class="text-caption text-medium-emphasis">
              {{ entry.date || 'Nota' }}
            </div>
            <div class="text-body-2">
              {{ entry.text }}
            </div>
          </VTimelineItem>
        </VTimeline>
        <p
          v-else
          class="text-body-2 text-medium-emphasis mb-0"
        >
          Aún no hay notas de seguimiento.
        </p>
      </div>
    </template>
  </VNavigationDrawer>
</template>
