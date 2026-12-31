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
  { key: 'pending', title: 'Pendiente', icon: 'tabler-clock' },
  { key: 'in_progress', title: 'En curso', icon: 'tabler-loader-2' },
  { key: 'done', title: 'Hecho', icon: 'tabler-circle-check' },
  { key: 'skipped', title: 'Omitida', icon: 'tabler-ban' },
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
  <VRow dense>
    <VCol
      v-for="col in columns"
      :key="col.key"
      cols="12"
      sm="6"
      lg="3"
    >
      <div
        class="kanban-column bg-surface rounded-lg d-flex flex-column"
        :class="{ 'kanban-column--drag-over': dragOverColumn === col.key }"
        @dragover="event => onDragOver(event, col.key)"
        @dragleave="onDragLeave(col.key)"
        @drop="event => onDrop(event, col.key)"
      >
        <!-- Encabezado neutro con contador tabular-nums -->
        <div class="kanban-column-header d-flex align-center justify-space-between px-3 py-2.5">
          <div class="d-flex align-center gap-2 min-width-0">
            <VIcon
              :icon="col.icon"
              size="16"
              class="text-medium-emphasis flex-shrink-0"
            />
            <span class="text-body-2 font-weight-semibold text-high-emphasis text-truncate">
              {{ col.title }}
            </span>
          </div>

          <span class="kanban-count tabular-nums">
            {{ groupedTasks[col.key].length }}
          </span>
        </div>

        <!-- Cuerpo con scroll interno en desktop -->
        <div class="kanban-column-body d-flex flex-column gap-2 pa-2.5">
          <div
            v-if="groupedTasks[col.key].length === 0"
            class="text-caption text-medium-emphasis text-center py-6"
          >
            Sin tareas
          </div>

          <div
            v-for="task in groupedTasks[col.key]"
            :key="task.id"
            class="kanban-card rounded-lg pa-3"
            :class="{
              'kanban-card--loading': updatingTaskId === task.id,
              'kanban-card--done': task.status === 'done',
              'kanban-card--skipped': task.status === 'skipped',
            }"
            :draggable="canEditTasks"
            @dragstart="event => onDragStart(event, task)"
            @click="emit('selectTask', task)"
          >
            <div class="d-flex align-center justify-space-between gap-2 mb-1.5">
              <span class="kanban-phase-pill text-truncate">
                {{ task.phase_title }}
              </span>

              <div class="d-flex align-center gap-1 flex-shrink-0">
                <VIcon
                  v-if="task.notes"
                  icon="tabler-note"
                  size="14"
                  class="text-medium-emphasis"
                  title="Con notas de seguimiento"
                />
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
                      color="default"
                      class="text-medium-emphasis"
                      aria-label="Mover tarea"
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
            </div>

            <div
              class="kanban-card-title text-body-2 font-weight-medium text-high-emphasis mb-2"
              :class="{ 'text-decoration-line-through text-medium-emphasis': task.status === 'done' }"
            >
              {{ task.title }}
            </div>

            <div
              v-if="task.day_label || task.scheduled_date"
              class="d-flex align-center gap-1 text-caption tabular-nums text-no-wrap"
              :class="task.is_due && task.status !== 'done' ? 'text-error font-weight-medium' : 'text-medium-emphasis'"
            >
              <VIcon
                icon="tabler-calendar"
                size="13"
              />
              <span>{{ task.day_label || task.scheduled_date }}</span>
            </div>
          </div>
        </div>
      </div>
    </VCol>
  </VRow>
</template>

<style scoped>
.kanban-column {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  transition: border-color 0.16s ease;
}

.kanban-column--drag-over {
  border-color: rgb(var(--v-theme-primary));
  box-shadow: inset 0 0 0 1px rgba(var(--v-theme-primary), 0.35);
}

.kanban-column-header {
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.kanban-column-body {
  background-color: rgba(var(--v-theme-on-surface), 0.02);
}

@media (min-width: 1280px) {
  .kanban-column-body {
    max-block-size: calc(100vh - 340px);
    overflow-y: auto;
  }
}

.kanban-count {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-inline-size: 22px;
  padding-inline: 6px;
  block-size: 20px;
  border-radius: 6px;
  font-size: 0.72rem;
  font-weight: 600;
  background-color: rgba(var(--v-theme-on-surface), 0.06);
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.kanban-card {
  background-color: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  cursor: pointer;
  transition: border-color 0.15s ease, opacity 0.15s ease;
}

.kanban-card:hover {
  border-color: rgba(var(--v-theme-primary), 0.45);
}

.kanban-card--loading {
  opacity: 0.55;
  pointer-events: none;
}

.kanban-card--done {
  opacity: 0.72;
}

.kanban-card--skipped {
  opacity: 0.65;
}

.kanban-phase-pill {
  display: inline-block;
  max-inline-size: 165px;
  padding-inline: 7px;
  padding-block: 2px;
  border-radius: 6px;
  font-size: 0.68rem;
  font-weight: 500;
  background-color: rgba(var(--v-theme-on-surface), 0.06);
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.kanban-card-title {
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
  line-height: 1.35;
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}
</style>
