<script setup>
import { ref, watch } from 'vue'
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

const emit = defineEmits(['update:modelValue', 'saved', 'duplicated'])

const isSaving = ref(false)
const isDuplicating = ref(false)
const selections = ref({})
const duplicateUserId = ref(null)
const duplicateTitle = ref('')

const getRoleLabel = roleId => {
  const numeric = Number(roleId)
  if (numeric === 1 || numeric === 4) return 'Admin'
  if (numeric === 6) return 'Asesor comercial'

  return 'Usuario'
}

const initSelections = () => {
  const map = {}
  const assigned = props.roadmap?.assigned_users || []

  props.assignableUsers.forEach(user => {
    const match = assigned.find(a => Number(a.id) === Number(user.id))
    map[user.id] = {
      selected: Boolean(match),
      can_edit_tasks: match ? Boolean(match.can_edit_tasks) : true,
    }
  })

  selections.value = map
  duplicateUserId.value = null
  duplicateTitle.value = props.roadmap ? `${props.roadmap.title} (Copia)` : ''
}

watch(
  () => [props.modelValue, props.roadmap, props.assignableUsers],
  ([isOpen]) => {
    if (isOpen) {
      initSelections()
    }
  },
  { immediate: true },
)

const closeDialog = () => {
  emit('update:modelValue', false)
}

const handleSaveAssignments = async () => {
  if (!props.roadmap?.id) return

  isSaving.value = true
  const assignments = Object.entries(selections.value)
    .filter(([, cfg]) => cfg.selected)
    .map(([userId, cfg]) => ({
      user_id: Number(userId),
      can_edit_tasks: Boolean(cfg.can_edit_tasks),
    }))

  try {
    const response = await axios.put(`/central/saas/roadmaps/${props.roadmap.id}/users`, {
      assignments,
    })

    toast.success(response.data?.message || 'Visibilidad actualizada.')
    emit('saved', response.data?.data)
    closeDialog()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudieron actualizar los permisos.')
  } finally {
    isSaving.value = false
  }
}

const handleDuplicate = async () => {
  if (!props.roadmap?.id || !duplicateUserId.value) {
    toast.error('Selecciona el usuario destino para duplicar.')

    return
  }

  isDuplicating.value = true
  try {
    const response = await axios.post(`/central/saas/roadmaps/${props.roadmap.id}/duplicate`, {
      target_user_id: duplicateUserId.value,
      title: duplicateTitle.value || null,
    })

    toast.success(response.data?.message || 'Hoja de ruta duplicada.')
    emit('duplicated', response.data?.data)
    closeDialog()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo duplicar la hoja de ruta.')
  } finally {
    isDuplicating.value = false
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="720"
    persistent
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard>
      <VCardTitle class="d-flex align-center justify-space-between pa-4">
        <div>
          <div class="text-h6">
            Asignar visibilidad
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ roadmap?.title }}
          </div>
        </div>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          :disabled="isSaving || isDuplicating"
          @click="closeDialog"
        />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4">
        <p class="text-body-2 text-medium-emphasis mb-3">
          Selecciona qué usuarios pueden ver esta hoja de ruta y si pueden marcar/comentar tareas.
        </p>

        <VTable
          density="compact"
          class="mb-6"
        >
          <thead>
            <tr>
              <th>Visible</th>
              <th>Usuario</th>
              <th>Rol</th>
              <th class="text-center">
                Puede marcar tareas
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="user in assignableUsers"
              :key="user.id"
            >
              <td>
                <VCheckbox
                  v-if="selections[user.id]"
                  v-model="selections[user.id].selected"
                  hide-details
                  density="compact"
                />
              </td>
              <td>
                <div class="font-weight-medium">
                  {{ user.name }}
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ user.email }}
                </div>
              </td>
              <td>
                <VChip
                  size="x-small"
                  variant="tonal"
                  :color="Number(user.role_id) === 6 ? 'info' : 'primary'"
                >
                  {{ getRoleLabel(user.role_id) }}
                </VChip>
              </td>
              <td class="text-center">
                <VSwitch
                  v-if="selections[user.id]"
                  v-model="selections[user.id].can_edit_tasks"
                  :disabled="!selections[user.id].selected"
                  color="success"
                  density="compact"
                  hide-details
                  class="d-inline-flex"
                />
              </td>
            </tr>
          </tbody>
        </VTable>

        <VCard
          variant="outlined"
          class="pa-3"
        >
          <div class="text-subtitle-2 mb-2">
            O duplicar como copia independiente para un usuario
          </div>
          <p class="text-caption text-medium-emphasis mb-3">
            Crea una nueva hoja de ruta con las mismas fases y tareas reiniciadas (pendientes) para que ese usuario lleve su propio avance sin alterar la original.
          </p>
          <VRow class="align-center">
            <VCol
              cols="12"
              md="5"
            >
              <VSelect
                v-model="duplicateUserId"
                :items="assignableUsers"
                item-title="name"
                item-value="id"
                label="Usuario destino"
                variant="outlined"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol
              cols="12"
              md="4"
            >
              <VTextField
                v-model="duplicateTitle"
                label="Título de la copia"
                variant="outlined"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol
              cols="12"
              md="3"
            >
              <VBtn
                variant="outlined"
                color="info"
                block
                prepend-icon="tabler-copy"
                :loading="isDuplicating"
                :disabled="isDuplicating || !duplicateUserId"
                @click="handleDuplicate"
              >
                Duplicar
              </VBtn>
            </VCol>
          </VRow>
        </VCard>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 justify-end ga-2">
        <VBtn
          variant="outlined"
          :disabled="isSaving || isDuplicating"
          @click="closeDialog"
        >
          Cancelar
        </VBtn>
        <VBtn
          color="primary"
          :loading="isSaving"
          :disabled="isSaving || isDuplicating"
          @click="handleSaveAssignments"
        >
          Guardar visibilidad
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
