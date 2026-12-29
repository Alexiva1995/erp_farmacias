<script setup>
import { ref, computed } from 'vue'

const props = defineProps({
  tasks: {
    type: Array,
    default: () => [],
  },
  canEditTasks: {
    type: Boolean,
    default: true,
  },
  updatingTaskId: {
    type: Number,
    default: null,
  },
})

const emit = defineEmits(['moveTask', 'selectTask'])

const columns = [
  { key: 'pending', title: 'Pendiente', color: 'secondary', icon: 'tabler-clock' },
  { key: 'in_progress', title: 'En curso', color: 'info', icon: 'tabler-loader-2' },
  { key: 'done', title: 'Hecho', color: 'success', icon: 'tabler-circle-check' },
  { key: 'skipped', title: 'Omitido', color: 'warning', icon: 'tabler-ban' },
]

const draggingTaskId = ref(null)
const dragOverColumn = ref(null)

const groupedTasks = computed(() => {
  const groups = {
    pending: [],
    in_progress: [],
    done: [],
    skipped: [],
  }

  props.tasks.forEach(task => {
    const key = groups[task.status] ? task.status : 'pending'
    groups[key].push(task)
  })

  return groups
})

const onDragStart = (event, task) => {
  if (!props.canEditTasks) return
  draggingTaskId.value = task.id
  event.dataTransfer.effectAllowed = 'move'
  event.dataTransfer.setData('text/plain', String(task.id))
}

const onDragOver = (event, columnKey) => {
  if (!props.canEditTasks) return
  event.preventDefault()
  dragOverColumn.value = columnKey
}

const onDragLeave = columnKey => {
  if (dragOverColumn.value === columnKey) {
    dragOverColumn.value = null
  }
}

const onDrop = (event, targetStatus) => {
  event.preventDefault()
  dragOverColumn.value = null
  if (!props.canEditTasks) return

  const taskId = Number(event.dataTransfer.getData('text/plain') || draggingTaskId.value)
  draggingTaskId.value = null

  if (!taskId) return
  const task = props.tasks.find(t => Number(t.id) === taskId)
  if (!task || task.status === targetStatus) return

  emit('moveTask', { task, status: targetStatus })
}
</script>

<template>
  <VRow>
    <VCol
      v-for="col in columns"
      :key="col.key"
      cols="12"
      sm="6"
      lg="3"
    >
      <VCard
        variant="outlined"
        class="h-100"
        :color="dragOverColumn === col.key ? col.color : undefined"
        @dragover="event => onDragOver(event, col.key)"
        @dragleave="onDragLeave(col.key)"
        @drop="event => onDrop(event, col.key)"
      >
        <VCardItem class="pb-2">
          <div class="d-flex align-center justify-space-between">
            <div class="d-flex align-center ga-2">
              <VIcon
                :icon="col.icon"
                :color="col.color"
                size="20"
              />
              <span class="text-subtitle-1 font-weight-medium">{{ col.title }}</span>
            </div>
            <VChip
              size="x-small"
              :color="col.color"
              variant="tonal"
            >
              {{ groupedTasks[col.key].length }}
            </VChip>
          </div>
        </VCardItem>

        <VDivider />

        <VCardText class="pa-3 d-flex flex-column ga-3">
          <div
            v-if="groupedTasks[col.key].length === 0"
            class="text-caption text-medium-emphasis text-center py-6"
          >
            Sin tareas en esta columna
          </div>

          <VCard
            v-for="task in groupedTasks[col.key]"
            :key="task.id"
            variant="elevated"
            :draggable="canEditTasks"
            :class="{ 'opacity-60': updatingTaskId === task.id }"
            @dragstart="event => onDragStart(event, task)"
            @click="emit('selectTask', task)"
          >
            <VCardText class="pa-3">
              <div class="d-flex align-center justify-space-between ga-1 mb-1">
                <VChip
                  size="x-small"
                  :color="task.phase_color || 'primary'"
                  variant="tonal"
                >
                  {{ task.phase_title }}
                </VChip>
                <VIcon
                  v-if="task.notes"
                  icon="tabler-note"
                  size="15"
                  color="info"
                  title="Tiene notas de seguimiento"
                />
              </div>

              <div class="text-body-2 font-weight-medium mb-2">
                {{ task.title }}
              </div>

              <div class="d-flex align-center justify-space-between flex-wrap ga-1">
                <VChip
                  v-if="task.day_label || task.scheduled_date"
                  size="x-small"
                  :color="task.is_due ? 'error' : 'secondary'"
                  variant="tonal"
                  prepend-icon="tabler-calendar"
                >
                  {{ task.day_label || task.scheduled_date }}
                </VChip>

                <VMenu
                  v-if="canEditTasks"
                  location="bottom end"
                >
                  <template #activator="{ props: menuProps }">
                    <VBtn
                      v-bind="menuProps"
                      icon="tabler-dots-vertical"
                      variant="text"
                      size="x-small"
                      @click.stop
                    />
                  </template>
                  <VList density="compact">
                    <VListItem
                      v-for="target in columns"
                      :key="target.key"
                      :title="`Mover a ${target.title}`"
                      :disabled="task.status === target.key"
                      @click.stop="emit('moveTask', { task, status: target.key })"
                    />
                  </VList>
                </VMenu>
              </div>
            </VCardText>
          </VCard>
        </VCardText>
      </VCard>
    </VCol>
  </VRow>
</template>
