<script setup>
import { ref, reactive, computed, onMounted, watch } from 'vue'
import axios from '@axios'
import { toast, confirmDialog } from '@/plugins/sweetalert'
import { useAuthStore } from '@/stores/auth'
import { useBrandingStore } from '@/stores/useBrandingStore'
import SaasLeadFormDialog from '@/components/saas/SaasLeadFormDialog.vue'
import RoadmapFormDialog from '@/components/saas/roadmap/RoadmapFormDialog.vue'
import RoadmapAssignUsersDialog from '@/components/saas/roadmap/RoadmapAssignUsersDialog.vue'
import RoadmapPhaseDialog from '@/components/saas/roadmap/RoadmapPhaseDialog.vue'
import RoadmapTaskDrawer from '@/components/saas/roadmap/RoadmapTaskDrawer.vue'
import RoadmapKanbanBoard from '@/components/saas/roadmap/RoadmapKanbanBoard.vue'

definePage({
  meta: {
    requiresAuth: true,
  },
})

const authStore = useAuthStore()
const brandingStore = useBrandingStore()

const isMasterContext = computed(() => Boolean(brandingStore.isMaster))
const isAdmin = computed(() => Boolean(authStore.isAdmin))

const channelOptions = [
  { title: 'Referido', value: 'referred' },
  { title: 'WhatsApp', value: 'whatsapp' },
  { title: 'Ads', value: 'ads' },
  { title: 'Visita', value: 'visit' },
]

const leadStatusOptions = [
  { title: 'Contactado', value: 'contacted' },
  { title: 'Demo', value: 'demo' },
  { title: 'Instalado', value: 'installed' },
  { title: 'Pagando', value: 'paying' },
]

const viewMode = ref('timeline')
const statusFilter = ref('all')
const searchQuery = ref('')
const userFilterId = ref(null)

const isLoadingList = ref(false)
const isLoadingDetail = ref(false)
const updatingTaskId = ref(null)

const roadmaps = ref([])
const assignableUsers = ref([])
const selectedRoadmapId = ref(null)
const currentRoadmap = ref(null)
const collapsedPhases = reactive({})

const summary = reactive({
  total_tasks: 0,
  done_tasks: 0,
  in_progress_tasks: 0,
  pending_tasks: 0,
  skipped_tasks: 0,
  due_tasks: 0,
  progress: 0,
  active_phase_title: '',
})

const leadMetrics = reactive({
  total: 0,
  contacted: 0,
  demo: 0,
  installed: 0,
  paying: 0,
  follow_up_due: 0,
})

const weeklySync = reactive({
  validated_visits_week: 0,
  upcoming_demos_week: 0,
  top_objections: [],
})

const isRoadmapDialogOpen = ref(false)
const editingRoadmap = ref(null)
const isAssignDialogOpen = ref(false)
const isPhaseDialogOpen = ref(false)
const editingPhase = ref(null)
const isTaskDrawerOpen = ref(false)
const activeTask = ref(null)
const activeTaskPhaseId = ref(null)
const isLeadDialogOpen = ref(false)

const filterChips = [
  { label: 'Todas', value: 'all' },
  { label: 'Pendientes', value: 'pending' },
  { label: 'En curso', value: 'in_progress' },
  { label: 'Hechas', value: 'done' },
  { label: 'Hoy / Vencidas', value: 'due' },
]

const canEditCurrentTasks = computed(() => {
  if (isAdmin.value) return true
  if (!currentRoadmap.value) return false
  if (Number(currentRoadmap.value.owner_user_id) === Number(authStore.user?.id)) return true

  const match = (currentRoadmap.value.assigned_users || []).find(
    u => Number(u.id) === Number(authStore.user?.id),
  )

  return Boolean(match?.can_edit_tasks)
})

const roadmapSelectItems = computed(() =>
  roadmaps.value.map(r => ({
    title: r.title,
    value: r.id,
  })),
)

const userFilterItems = computed(() => [
  { title: 'Todos los usuarios', value: null },
  ...assignableUsers.value.map(u => ({
    title: u.name,
    value: u.id,
  })),
])

const matchesFilters = task => {
  if (statusFilter.value === 'due') {
    if (!task.is_due) return false
  } else if (statusFilter.value !== 'all' && task.status !== statusFilter.value) {
    return false
  }

  const term = searchQuery.value.trim().toLowerCase()
  if (term !== '') {
    const haystack = `${task.title || ''} ${task.details || ''} ${task.day_label || ''} ${task.notes || ''}`.toLowerCase()
    if (!haystack.includes(term)) return false
  }

  return true
}

const filteredPhases = computed(() => {
  if (!currentRoadmap.value?.phases) return []

  return currentRoadmap.value.phases.map(phase => ({
    ...phase,
    filtered_tasks: (phase.tasks || []).filter(matchesFilters),
  }))
})

const flatFilteredTasks = computed(() => {
  const result = []
  filteredPhases.value.forEach(phase => {
    phase.filtered_tasks.forEach(task => {
      result.push({
        ...task,
        phase_title: phase.title,
        phase_color: phase.color,
      })
    })
  })

  return result
})

const planKpiCards = computed(() => [
  {
    label: 'Progreso global',
    value: `${summary.progress}%`,
    sub: `${summary.done_tasks}/${summary.total_tasks} tareas`,
    icon: 'tabler-chart-pie',
    color: 'primary',
  },
  {
    label: 'Hoy / vencidas',
    value: summary.due_tasks,
    sub: `${summary.in_progress_tasks} en curso`,
    icon: 'tabler-calendar-exclamation',
    color: summary.due_tasks > 0 ? 'error' : 'success',
  },
  {
    label: 'Fase activa',
    value: summary.active_phase_title || '—',
    sub: currentRoadmap.value?.start_date && currentRoadmap.value?.end_date
      ? `${currentRoadmap.value.start_date} al ${currentRoadmap.value.end_date}`
      : 'Sin rango',
    icon: 'tabler-flag',
    color: 'info',
  },
  {
    label: 'Meta global',
    value: currentRoadmap.value?.global_goal || 'Sin meta',
    sub: currentRoadmap.value?.owner?.name ? `Resp.: ${currentRoadmap.value.owner.name}` : '',
    icon: 'tabler-target',
    color: 'success',
  },
])

const leadKpiCards = computed(() => [
  { label: 'Leads', value: leadMetrics.total, icon: 'tabler-users', color: 'primary' },
  { label: 'Contactados', value: leadMetrics.contacted, icon: 'tabler-message-circle', color: 'secondary' },
  { label: 'En demo', value: leadMetrics.demo, icon: 'tabler-presentation', color: 'info' },
  { label: 'Instalados', value: leadMetrics.installed, icon: 'tabler-building-store', color: 'warning' },
  { label: 'Pagando', value: leadMetrics.paying, icon: 'tabler-circle-check', color: 'success' },
  { label: 'Seg. vencido', value: leadMetrics.follow_up_due, icon: 'tabler-bell-ringing', color: 'error' },
])

const fetchAssignableUsers = async () => {
  if (!isAdmin.value) return
  try {
    const response = await axios.get('/central/saas/roadmaps/assignable-users')
    assignableUsers.value = response.data?.data || []
  } catch {
    assignableUsers.value = []
  }
}

const fetchRoadmaps = async (preferId = null) => {
  isLoadingList.value = true
  try {
    const params = {}
    if (isAdmin.value && userFilterId.value) {
      params.user_id = userFilterId.value
    }

    const response = await axios.get('/central/saas/roadmaps', { params })
    roadmaps.value = response.data?.data || []

    if (roadmaps.value.length === 0) {
      selectedRoadmapId.value = null
      currentRoadmap.value = null
      return
    }

    const targetId = preferId || selectedRoadmapId.value
    const exists = roadmaps.value.some(r => Number(r.id) === Number(targetId))
    selectedRoadmapId.value = exists ? Number(targetId) : Number(roadmaps.value[0].id)
    await fetchRoadmapDetail(selectedRoadmapId.value)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar las hojas de ruta.')
  } finally {
    isLoadingList.value = false
  }
}

const fetchRoadmapDetail = async id => {
  if (!id) return
  isLoadingDetail.value = true
  try {
    const response = await axios.get(`/central/saas/roadmaps/${id}`)
    currentRoadmap.value = response.data?.data || null

    const s = response.data?.summary || {}
    Object.assign(summary, {
      total_tasks: Number(s.total_tasks || 0),
      done_tasks: Number(s.done_tasks || 0),
      in_progress_tasks: Number(s.in_progress_tasks || 0),
      pending_tasks: Number(s.pending_tasks || 0),
      skipped_tasks: Number(s.skipped_tasks || 0),
      due_tasks: Number(s.due_tasks || 0),
      progress: Number(s.progress || 0),
      active_phase_title: s.active_phase_title || '',
    })

    const m = response.data?.lead_metrics || {}
    Object.assign(leadMetrics, {
      total: Number(m.total || 0),
      contacted: Number(m.contacted || 0),
      demo: Number(m.demo || 0),
      installed: Number(m.installed || 0),
      paying: Number(m.paying || 0),
      follow_up_due: Number(m.follow_up_due || 0),
    })

    const w = response.data?.weekly_sync || {}
    Object.assign(weeklySync, {
      validated_visits_week: Number(w.validated_visits_week || 0),
      upcoming_demos_week: Number(w.upcoming_demos_week || 0),
      top_objections: Array.isArray(w.top_objections) ? w.top_objections : [],
    })
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo cargar el detalle de la hoja de ruta.')
  } finally {
    isLoadingDetail.value = false
  }
}

watch(selectedRoadmapId, (newId, oldId) => {
  if (newId && newId !== oldId) {
    fetchRoadmapDetail(newId)
  }
})

watch(userFilterId, () => {
  fetchRoadmaps()
})

const togglePhaseCollapse = phaseId => {
  collapsedPhases[phaseId] = !collapsedPhases[phaseId]
}

const handleToggleTaskDone = async (task, checked) => {
  if (!canEditCurrentTasks.value) return
  const nextStatus = checked ? 'done' : 'pending'
  await moveTaskStatus({ task, status: nextStatus })
}

const moveTaskStatus = async ({ task, status }) => {
  updatingTaskId.value = task.id
  try {
    await axios.patch(`/central/saas/roadmaps/tasks/${task.id}/move`, { status })
    await fetchRoadmapDetail(selectedRoadmapId.value)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo actualizar el estado de la tarea.')
  } finally {
    updatingTaskId.value = null
  }
}

const openCreateRoadmap = () => {
  editingRoadmap.value = null
  isRoadmapDialogOpen.value = true
}

const openEditRoadmap = () => {
  editingRoadmap.value = currentRoadmap.value
  isRoadmapDialogOpen.value = true
}

const handleDeleteRoadmap = async () => {
  if (!currentRoadmap.value?.id) return
  const confirmed = await confirmDialog({
    title: 'Eliminar hoja de ruta',
    text: `¿Seguro que deseas eliminar "${currentRoadmap.value.title}"?`,
    confirmButtonText: 'Eliminar',
  })
  if (!confirmed) return

  try {
    await axios.delete(`/central/saas/roadmaps/${currentRoadmap.value.id}`)
    toast.success('Hoja de ruta eliminada.')
    await fetchRoadmaps()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo eliminar la hoja de ruta.')
  }
}

const openCreatePhase = () => {
  editingPhase.value = null
  isPhaseDialogOpen.value = true
}

const openEditPhase = phase => {
  editingPhase.value = phase
  isPhaseDialogOpen.value = true
}

const handleDeletePhase = async phase => {
  const confirmed = await confirmDialog({
    title: 'Eliminar fase',
    text: `¿Seguro que deseas eliminar "${phase.title}" y sus tareas?`,
    confirmButtonText: 'Eliminar',
  })
  if (!confirmed) return

  try {
    await axios.delete(`/central/saas/roadmaps/phases/${phase.id}`)
    toast.success('Fase eliminada.')
    await fetchRoadmapDetail(selectedRoadmapId.value)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo eliminar la fase.')
  }
}

const openCreateTask = phase => {
  activeTask.value = null
  activeTaskPhaseId.value = phase.id
  isTaskDrawerOpen.value = true
}

const openTaskDrawer = task => {
  activeTask.value = task
  activeTaskPhaseId.value = task.phase_id
  isTaskDrawerOpen.value = true
}

const handleRoadmapSaved = async roadmap => {
  await fetchRoadmaps(roadmap?.id)
}

const handleLeadSaved = async () => {
  if (selectedRoadmapId.value) {
    await fetchRoadmapDetail(selectedRoadmapId.value)
  }
}

const formatDetailsLines = details => {
  if (!details) return []

  return String(details)
    .split('\n')
    .map(line => line.trim())
    .filter(Boolean)
}

onMounted(async () => {
  await fetchAssignableUsers()
  await fetchRoadmaps()
})
</script>

<template>
  <div>
    <VRow class="mb-4 align-center">
      <VCol
        cols="12"
        md="5"
      >
        <h1 class="text-h4 font-weight-medium">
          Hoja de Ruta
        </h1>
        <p class="text-body-2 text-medium-emphasis mb-0">
          Plan de ejecución comercial por fases, seguimiento de tareas y embudo de leads en vivo.
        </p>
      </VCol>

      <VCol
        cols="12"
        md="7"
        class="d-flex justify-md-end flex-wrap ga-2 align-center"
      >
        <VBtnToggle
          v-model="viewMode"
          mandatory
          density="compact"
          variant="outlined"
          color="primary"
        >
          <VBtn
            value="timeline"
            prepend-icon="tabler-timeline"
          >
            Línea de tiempo
          </VBtn>
          <VBtn
            value="kanban"
            prepend-icon="tabler-layout-kanban"
          >
            Kanban
          </VBtn>
        </VBtnToggle>

        <VBtn
          color="success"
          variant="outlined"
          prepend-icon="tabler-user-plus"
          @click="isLeadDialogOpen = true"
        >
          Nuevo lead
        </VBtn>

        <VBtn
          v-if="isAdmin"
          color="primary"
          prepend-icon="tabler-plus"
          @click="openCreateRoadmap"
        >
          Nueva hoja
        </VBtn>
      </VCol>
    </VRow>

    <VAlert
      v-if="!isMasterContext"
      type="warning"
      variant="tonal"
      class="mb-4"
    >
      Esta sección está disponible únicamente en el contexto Master / Control SaaS.
    </VAlert>

    <VCard class="mb-4">
      <VCardText class="pa-4">
        <VRow class="align-center">
          <VCol
            cols="12"
            :md="isAdmin ? 4 : 6"
          >
            <VSelect
              v-model="selectedRoadmapId"
              :items="roadmapSelectItems"
              item-title="title"
              item-value="value"
              label="Hoja de ruta activa"
              variant="outlined"
              density="compact"
              hide-details
              :loading="isLoadingList"
              no-data-text="Sin hojas de ruta asignadas"
            />
          </VCol>

          <VCol
            v-if="isAdmin"
            cols="12"
            md="3"
          >
            <VSelect
              v-model="userFilterId"
              :items="userFilterItems"
              item-title="title"
              item-value="value"
              label="Filtrar por usuario"
              variant="outlined"
              density="compact"
              hide-details
            />
          </VCol>

          <VCol
            cols="12"
            :md="isAdmin ? 5 : 6"
            class="d-flex justify-md-end flex-wrap ga-2"
          >
            <template v-if="isAdmin && currentRoadmap">
              <VBtn
                variant="outlined"
                size="small"
                prepend-icon="tabler-users"
                @click="isAssignDialogOpen = true"
              >
                Asignar usuarios
              </VBtn>
              <VBtn
                variant="outlined"
                size="small"
                prepend-icon="tabler-plus"
                @click="openCreatePhase"
              >
                Nueva fase
              </VBtn>
              <VBtn
                variant="text"
                size="small"
                icon="tabler-edit"
                title="Editar hoja de ruta"
                @click="openEditRoadmap"
              />
              <VBtn
                variant="text"
                size="small"
                color="error"
                icon="tabler-trash"
                title="Eliminar hoja de ruta"
                @click="handleDeleteRoadmap"
              />
            </template>

            <VBtn
              v-if="currentRoadmap"
              variant="text"
              size="small"
              prepend-icon="tabler-address-book"
              to="/saas/leads"
            >
              Ver leads
            </VBtn>
          </VCol>
        </VRow>

        <div
          v-if="currentRoadmap?.description"
          class="text-body-2 text-medium-emphasis mt-3"
        >
          {{ currentRoadmap.description }}
        </div>

        <div
          v-if="isAdmin && currentRoadmap?.assigned_users?.length"
          class="d-flex align-center flex-wrap ga-1 mt-3"
        >
          <span class="text-caption text-medium-emphasis me-1">Visible para:</span>
          <VChip
            v-for="user in currentRoadmap.assigned_users"
            :key="user.id"
            size="x-small"
            variant="tonal"
            :color="Number(user.role_id) === 6 ? 'info' : 'primary'"
          >
            {{ user.name }}
          </VChip>
        </div>
      </VCardText>
    </VCard>

    <VSkeletonLoader
      v-if="isLoadingList && !currentRoadmap"
      type="card, card"
      class="mb-4"
    />

    <VCard
      v-else-if="!currentRoadmap"
      class="pa-10 text-center"
    >
      <VIcon
        icon="tabler-route-off"
        size="48"
        class="text-medium-emphasis mb-3"
      />
      <h2 class="text-h6 mb-1">
        No tienes hojas de ruta asignadas todavía
      </h2>
      <p class="text-body-2 text-medium-emphasis mb-4">
        {{ isAdmin
          ? 'Crea la primera hoja de ruta para empezar a organizar tus fases y asignarlas a tu equipo comercial.'
          : 'Cuando un administrador te asigne una hoja de ruta, aparecerá aquí para que lleves tu seguimiento.' }}
      </p>
      <VBtn
        v-if="isAdmin"
        color="primary"
        prepend-icon="tabler-plus"
        @click="openCreateRoadmap"
      >
        Crear hoja de ruta
      </VBtn>
    </VCard>

    <template v-else>
      <VRow class="mb-3">
        <VCol
          v-for="card in planKpiCards"
          :key="card.label"
          cols="12"
          sm="6"
          lg="3"
        >
          <VCard variant="outlined">
            <VCardText class="d-flex align-center justify-space-between pa-3">
              <div class="overflow-hidden">
                <div class="text-caption text-medium-emphasis">
                  {{ card.label }}
                </div>
                <div class="text-h6 font-weight-semibold text-truncate">
                  {{ card.value }}
                </div>
                <div
                  v-if="card.sub"
                  class="text-caption text-medium-emphasis text-truncate"
                >
                  {{ card.sub }}
                </div>
              </div>
              <VAvatar
                :color="card.color"
                variant="tonal"
                size="40"
              >
                <VIcon :icon="card.icon" />
              </VAvatar>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>

      <VCard
        variant="outlined"
        class="mb-4"
      >
        <VCardText class="pa-3">
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-caption font-weight-medium text-medium-emphasis">
              Embudo de Leads en el período de esta hoja de ruta
            </span>
            <VProgressCircular
              v-if="isLoadingDetail"
              indeterminate
              size="16"
              width="2"
              color="primary"
            />
          </div>
          <VRow>
            <VCol
              v-for="card in leadKpiCards"
              :key="card.label"
              cols="6"
              sm="4"
              lg="2"
            >
              <div class="d-flex align-center ga-2">
                <VAvatar
                  :color="card.color"
                  variant="tonal"
                  size="32"
                >
                  <VIcon
                    :icon="card.icon"
                    size="18"
                  />
                </VAvatar>
                <div>
                  <div class="text-subtitle-1 font-weight-semibold">
                    {{ card.value }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ card.label }}
                  </div>
                </div>
              </div>
            </VCol>
          </VRow>
        </VCardText>
      </VCard>

      <VCard
        variant="outlined"
        class="mb-4"
      >
        <VCardText class="pa-3">
          <VRow class="align-center">
            <VCol
              cols="12"
              md="3"
            >
              <div class="text-caption font-weight-medium text-medium-emphasis">
                Sincronización semanal (Viernes)
              </div>
              <div class="text-caption text-medium-emphasis">
                Resumen automático de la semana
              </div>
            </VCol>
            <VCol
              cols="6"
              md="2"
            >
              <div class="text-subtitle-1 font-weight-semibold text-success">
                {{ weeklySync.validated_visits_week }}
              </div>
              <div class="text-caption text-medium-emphasis">
                Visitas validadas
              </div>
            </VCol>
            <VCol
              cols="6"
              md="2"
            >
              <div class="text-subtitle-1 font-weight-semibold text-info">
                {{ weeklySync.upcoming_demos_week }}
              </div>
              <div class="text-caption text-medium-emphasis">
                Demos próximas
              </div>
            </VCol>
            <VCol
              cols="12"
              md="5"
            >
              <div class="text-caption text-medium-emphasis mb-1">
                Objeciones más repetidas:
              </div>
              <div
                v-if="weeklySync.top_objections.length > 0"
                class="d-flex flex-wrap ga-1"
              >
                <VChip
                  v-for="obj in weeklySync.top_objections"
                  :key="obj.objection"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                >
                  {{ obj.objection }} ({{ obj.count }})
                </VChip>
              </div>
              <div
                v-else
                class="text-caption text-medium-emphasis"
              >
                Sin objeciones registradas aún
              </div>
            </VCol>
          </VRow>
        </VCardText>
      </VCard>

      <VCard class="mb-4">
        <VCardText class="pa-3">
          <VRow class="align-center">
            <VCol
              cols="12"
              md="5"
            >
              <VTextField
                v-model="searchQuery"
                label="Buscar tarea, día o nota"
                prepend-inner-icon="tabler-search"
                variant="outlined"
                density="compact"
                clearable
                hide-details
              />
            </VCol>

            <VCol
              cols="12"
              md="7"
              class="d-flex flex-wrap ga-2 justify-md-end"
            >
              <VChip
                v-for="chip in filterChips"
                :key="chip.value"
                :color="statusFilter === chip.value ? 'primary' : 'default'"
                :variant="statusFilter === chip.value ? 'elevated' : 'tonal'"
                size="small"
                @click="statusFilter = chip.value"
              >
                {{ chip.label }}
              </VChip>
            </VCol>
          </VRow>
        </VCardText>
      </VCard>

      <RoadmapKanbanBoard
        v-if="viewMode === 'kanban'"
        :tasks="flatFilteredTasks"
        :can-edit-tasks="canEditCurrentTasks"
        :updating-task-id="updatingTaskId"
        @move-task="moveTaskStatus"
        @select-task="openTaskDrawer"
      />

      <VTimeline
        v-else
        side="end"
        align="start"
        line-inset="16"
        density="compact"
      >
        <VTimelineItem
          v-for="phase in filteredPhases"
          :key="phase.id"
          :dot-color="phase.color || 'primary'"
          size="small"
        >
          <VCard class="mb-4">
            <VCardItem>
              <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                <div class="d-flex align-center ga-2">
                  <VBtn
                    :icon="collapsedPhases[phase.id] ? 'tabler-chevron-right' : 'tabler-chevron-down'"
                    variant="text"
                    size="small"
                    @click="togglePhaseCollapse(phase.id)"
                  />
                  <div>
                    <div class="text-h6 font-weight-medium">
                      {{ phase.title }}
                    </div>
                    <div class="d-flex align-center flex-wrap ga-2">
                      <VChip
                        v-if="phase.date_range_label"
                        size="x-small"
                        :color="phase.color || 'primary'"
                        variant="tonal"
                      >
                        {{ phase.date_range_label }}
                      </VChip>
                      <span
                        v-if="phase.goal"
                        class="text-caption text-medium-emphasis"
                      >
                        Meta: {{ phase.goal }}
                      </span>
                    </div>
                  </div>
                </div>

                <div class="d-flex align-center ga-2">
                  <VChip
                    size="small"
                    :color="phase.progress === 100 ? 'success' : (phase.color || 'primary')"
                    variant="tonal"
                  >
                    {{ phase.done_tasks }}/{{ phase.total_tasks }} ({{ phase.progress }}%)
                  </VChip>

                  <template v-if="isAdmin">
                    <VBtn
                      icon="tabler-plus"
                      variant="text"
                      size="small"
                      title="Agregar tarea"
                      @click="openCreateTask(phase)"
                    />
                    <VBtn
                      icon="tabler-edit"
                      variant="text"
                      size="small"
                      title="Editar fase"
                      @click="openEditPhase(phase)"
                    />
                    <VBtn
                      icon="tabler-trash"
                      variant="text"
                      size="small"
                      color="error"
                      title="Eliminar fase"
                      @click="handleDeletePhase(phase)"
                    />
                  </template>
                </div>
              </div>

              <VProgressLinear
                :model-value="phase.progress"
                :color="phase.progress === 100 ? 'success' : (phase.color || 'primary')"
                height="6"
                rounded
                class="mt-3"
              />
            </VCardItem>

            <template v-if="!collapsedPhases[phase.id]">
              <VDivider />

              <VList
                v-if="phase.filtered_tasks.length > 0"
                lines="two"
                density="comfortable"
              >
                <VListItem
                  v-for="task in phase.filtered_tasks"
                  :key="task.id"
                  :class="{ 'opacity-70': task.status === 'skipped' }"
                  @click="openTaskDrawer(task)"
                >
                  <template #prepend>
                    <VCheckboxBtn
                      :model-value="task.status === 'done'"
                      :color="task.status === 'done' ? 'success' : 'primary'"
                      :disabled="!canEditCurrentTasks || updatingTaskId === task.id"
                      @click.stop
                      @update:model-value="val => handleToggleTaskDone(task, val)"
                    />
                  </template>

                  <VListItemTitle
                    class="text-wrap"
                    :class="{ 'text-decoration-line-through text-medium-emphasis': task.status === 'done' }"
                  >
                    {{ task.title }}
                  </VListItemTitle>

                  <VListItemSubtitle class="mt-1">
                    <div class="d-flex align-center flex-wrap ga-2 mb-1">
                      <VChip
                        v-if="task.day_label || task.scheduled_date"
                        size="x-small"
                        :color="task.is_due ? 'error' : 'secondary'"
                        variant="tonal"
                        prepend-icon="tabler-calendar"
                      >
                        {{ task.day_label || task.scheduled_date }}
                      </VChip>

                      <VChip
                        size="x-small"
                        :color="task.status_color"
                        variant="tonal"
                      >
                        {{ task.status_label }}
                      </VChip>

                      <VChip
                        v-if="task.notes"
                        size="x-small"
                        color="info"
                        variant="outlined"
                        prepend-icon="tabler-note"
                      >
                        Con notas
                      </VChip>
                    </div>

                    <div
                      v-if="task.details"
                      class="text-caption text-medium-emphasis"
                    >
                      <div
                        v-for="(line, idx) in formatDetailsLines(task.details)"
                        :key="idx"
                      >
                        {{ line }}
                      </div>
                    </div>
                  </VListItemSubtitle>

                  <template #append>
                    <VBtn
                      icon="tabler-chevron-right"
                      variant="text"
                      size="small"
                      @click.stop="openTaskDrawer(task)"
                    />
                  </template>
                </VListItem>
              </VList>

              <div
                v-else
                class="pa-6 text-center text-body-2 text-medium-emphasis"
              >
                No hay tareas que coincidan con los filtros en esta fase.
              </div>
            </template>
          </VCard>
        </VTimelineItem>
      </VTimeline>

      <VCard
        v-if="isAdmin && filteredPhases.length === 0"
        class="pa-8 text-center mt-4"
      >
        <p class="text-body-1 mb-3">
          Esta hoja de ruta aún no tiene fases creadas.
        </p>
        <VBtn
          color="primary"
          prepend-icon="tabler-plus"
          @click="openCreatePhase"
        >
          Agregar primera fase
        </VBtn>
      </VCard>
    </template>

    <RoadmapFormDialog
      v-model="isRoadmapDialogOpen"
      :roadmap="editingRoadmap"
      :assignable-users="assignableUsers"
      @saved="handleRoadmapSaved"
    />

    <RoadmapAssignUsersDialog
      v-model="isAssignDialogOpen"
      :roadmap="currentRoadmap"
      :assignable-users="assignableUsers"
      @saved="handleRoadmapSaved"
      @duplicated="handleRoadmapSaved"
    />

    <RoadmapPhaseDialog
      v-model="isPhaseDialogOpen"
      :roadmap-id="selectedRoadmapId"
      :phase="editingPhase"
      @saved="() => fetchRoadmapDetail(selectedRoadmapId)"
    />

    <RoadmapTaskDrawer
      v-model="isTaskDrawerOpen"
      :task="activeTask"
      :phase-id="activeTaskPhaseId"
      :is-admin="isAdmin"
      :can-edit-tasks="canEditCurrentTasks"
      @saved="() => fetchRoadmapDetail(selectedRoadmapId)"
      @deleted="() => fetchRoadmapDetail(selectedRoadmapId)"
    />

    <SaasLeadFormDialog
      v-model="isLeadDialogOpen"
      :channel-options="channelOptions"
      :status-options="leadStatusOptions"
      @saved="handleLeadSaved"
    />
  </div>
</template>
