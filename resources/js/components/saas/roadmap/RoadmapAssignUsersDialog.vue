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

const isAdminRole = roleId => {
  const numeric = Number(roleId)

  return numeric === 1 || numeric === 4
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
)

const closeDrawer = () => {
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
    closeDrawer()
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
    closeDrawer()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo duplicar la hoja de ruta.')
  } finally {
    isDuplicating.value = false
  }
}
</script>

<template>
  <VNavigationDrawer
    :model-value="modelValue"
    location="end"
    temporary
    :width="680"
    :scrim="true"
    class="bg-surface"
    :style="{ zIndex: 2400, maxWidth: '100vw' }"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div class="d-flex flex-column h-100 bg-surface">
      <!-- Cabecera neutra sticky -->
      <div class="roadmap-assign-header d-flex align-center justify-space-between gap-3 px-5 py-4 bg-surface">
        <div class="d-flex align-center gap-3 min-width-0">
          <VAvatar
            variant="tonal"
            color="primary"
            size="36"
            rounded="lg"
            class="flex-shrink-0"
          >
            <VIcon
              icon="tabler-users"
              size="18"
            />
          </VAvatar>
          <div class="min-width-0">
            <h2 class="text-subtitle-1 font-weight-semibold text-high-emphasis text-truncate mb-0">
              Asignar visibilidad
            </h2>
            <p class="text-caption text-medium-emphasis text-truncate mb-0">
              {{ roadmap?.title || 'Control de acceso por usuario' }}
            </p>
          </div>
        </div>

        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          color="default"
          class="text-medium-emphasis flex-shrink-0"
          :disabled="isSaving || isDuplicating"
          aria-label="Cerrar panel"
          @click="closeDrawer"
        />
      </div>

      <!-- Cuerpo desplazable -->
      <div class="flex-grow-1 overflow-y-auto px-5 py-4">
        <p class="text-body-2 text-medium-emphasis mb-3">
          Selecciona qué usuarios pueden ver esta hoja de ruta y si pueden marcar o comentar tareas.
        </p>

        <div class="roadmap-table-wrap rounded-lg overflow-hidden mb-5">
          <VTable density="compact">
            <thead>
              <tr>
                <th class="text-body-2 font-weight-semibold text-medium-emphasis">
                  Visible
                </th>
                <th class="text-body-2 font-weight-semibold text-medium-emphasis">
                  Usuario
                </th>
                <th class="text-body-2 font-weight-semibold text-medium-emphasis">
                  Rol
                </th>
                <th class="text-body-2 font-weight-semibold text-medium-emphasis text-center">
                  Puede marcar tareas
                </th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="user in assignableUsers"
                :key="user.id"
              >
                <td style="inline-size: 64px;">
                  <VCheckbox
                    v-if="selections[user.id]"
                    v-model="selections[user.id].selected"
                    color="primary"
                    hide-details
                    density="compact"
                  />
                </td>
                <td>
                  <div class="text-body-2 font-weight-medium text-high-emphasis">
                    {{ user.name }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ user.email }}
                  </div>
                </td>
                <td>
                  <span
                    class="role-pill"
                    :class="isAdminRole(user.role_id) ? 'role-pill--primary' : 'role-pill--slate'"
                  >
                    {{ getRoleLabel(user.role_id) }}
                  </span>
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
              <tr v-if="assignableUsers.length === 0">
                <td
                  colspan="4"
                  class="text-center text-body-2 text-medium-emphasis py-6"
                >
                  No hay usuarios disponibles para asignar.
                </td>
              </tr>
            </tbody>
          </VTable>
        </div>

        <!-- Bloque de duplicación independiente -->
        <div class="roadmap-duplicate-box rounded-lg pa-4">
          <div class="text-subtitle-2 font-weight-semibold text-high-emphasis mb-1">
            Duplicar como copia independiente
          </div>
          <p class="text-caption text-medium-emphasis mb-3">
            Crea una nueva hoja de ruta con las mismas fases y tareas reiniciadas en pendiente para que otro usuario lleve su propio avance.
          </p>
          <VRow
            dense
            class="align-center"
          >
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
                color="default"
                height="38"
                block
                class="text-none text-body-2 font-weight-medium"
                prepend-icon="tabler-copy"
                :loading="isDuplicating"
                :disabled="isDuplicating || !duplicateUserId"
                @click="handleDuplicate"
              >
                Duplicar
              </VBtn>
            </VCol>
          </VRow>
        </div>
      </div>

      <!-- Footer sticky -->
      <div class="roadmap-assign-footer d-flex align-center justify-end gap-2 px-5 py-3 bg-surface">
        <VBtn
          variant="outlined"
          color="default"
          height="38"
          class="text-none text-body-2 font-weight-medium"
          :disabled="isSaving || isDuplicating"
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
          :disabled="isSaving || isDuplicating"
          @click="handleSaveAssignments"
        >
          Guardar visibilidad
        </VBtn>
      </div>
    </div>
  </VNavigationDrawer>
</template>

<style scoped>
.roadmap-assign-header {
  position: sticky;
  inset-block-start: 0;
  z-index: 2;
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.roadmap-assign-footer {
  position: sticky;
  inset-block-end: 0;
  z-index: 2;
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.roadmap-table-wrap,
.roadmap-duplicate-box {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.role-pill {
  display: inline-flex;
  align-items: center;
  padding-inline: 8px;
  padding-block: 2px;
  border-radius: 6px;
  font-size: 0.72rem;
  font-weight: 600;
  white-space: nowrap;
}

.role-pill--primary {
  background-color: rgba(var(--v-theme-primary), 0.1);
  color: rgb(var(--v-theme-primary));
}

.role-pill--slate {
  background-color: rgba(var(--v-theme-on-surface), 0.08);
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
}
</style>
