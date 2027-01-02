<script setup>
import { ref, reactive, computed, onMounted, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'
import { useAuthStore } from '@/stores/auth'
import { useBrandingStore } from '@/stores/useBrandingStore'
import AppKpiCard from '@/components/AppKpiCard.vue'
import SaasLeadFormDialog from '@/components/saas/SaasLeadFormDialog.vue'
import RoadmapFormDialog from '@/components/saas/roadmap/RoadmapFormDialog.vue'
import RoadmapAssignUsersDialog from '@/components/saas/roadmap/RoadmapAssignUsersDialog.vue'
import RoadmapPhaseDialog from '@/components/saas/roadmap/RoadmapPhaseDialog.vue'
import RoadmapTaskDrawer from '@/components/saas/roadmap/RoadmapTaskDrawer.vue'
import RoadmapKanbanBoard from '@/components/saas/roadmap/RoadmapKanbanBoard.vue'
import RoadmapConfirmDialog from '@/components/saas/roadmap/RoadmapConfirmDialog.vue'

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
  { title: 'Sin contactar', value: 'sin_contactar' },
  { title: 'Contactado', value: 'contactado' },
  { title: 'En seguimiento', value: 'en_seguimiento' },
  { title: 'Demo agendada', value: 'demo_agendada' },
  { title: 'Cliente', value: 'cliente' },
  { title: 'Descartado', value: 'descartado' },
]

const viewMode = ref('timeline')
const statusFilter = ref('all')
const searchQuery = ref('')
const hideCompleted = ref(false)
const userFilterId = ref(null)

const isLoadingList = ref(false)
const isLoadingDetail = ref(false)
const isDeletingConfirm = ref(false)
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

// Todos los modales y drawers inician cerrados por defecto
const isRoadmapDialogOpen = ref(false)
const editingRoadmap = ref(null)
const isAssignDialogOpen = ref(false)
const isPhaseDialogOpen = ref(false)
const editingPhase = ref(null)
const isTaskDrawerOpen = ref(false)
const activeTask = ref(null)
const activeTaskPhaseId = ref(null)
const isLeadDialogOpen = ref(false)

// Estado del modal de confirmación destructiva unificado
const confirmState = reactive({
  open: false,
  type: null,
  target: null,
  title: '',
  message: '',
  confirmText: 'Eliminar',
})

const filterChips = [
  { label: 'Todas', value: 'all' },
  { label: 'Pendientes', value: 'pending' },
  { label: 'En curso', value: 'in_progress' },
  { label: 'Hechas', value: 'done' },
  { label: 'Hoy / vencidas', value: 'due' },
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
  if (hideCompleted.value && task.status === 'done') return false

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

const allPhasesCollapsed = computed(() => {
  const phases = currentRoadmap.value?.phases || []
  if (phases.length === 0) return false

  return phases.every(phase => Boolean(collapsedPhases[phase.id]))
})

const toggleAllPhases = () => {
  const phases = currentRoadmap.value?.phases || []
  const shouldCollapse = !allPhasesCollapsed.value
  phases.forEach(phase => {
    collapsedPhases[phase.id] = shouldCollapse
  })
}

const flatFilteredTasks = computed(() => {
  const result = []
  filteredPhases.value.forEach(phase => {
    phase.filtered_tasks.forEach(task => {
      result.push({
        ...task,
        phase_title: phase.title,
      })
    })
  })

  return result
})

const activePhase = computed(() => {
  const phases = currentRoadmap.value?.phases || []
  if (!summary.active_phase_title) return null

  return phases.find(
    p => String(p.title).trim() === String(summary.active_phase_title).trim(),
  ) || null
})

const activePhaseDateSubtitle = computed(() => {
  const phase = activePhase.value
  if (phase?.date_range_label) return phase.date_range_label
  if (phase?.start_date && phase?.end_date) return `${phase.start_date} al ${phase.end_date}`
  if (currentRoadmap.value?.start_date && currentRoadmap.value?.end_date) {
    return `${currentRoadmap.value.start_date} al ${currentRoadmap.value.end_date}`
  }

  return 'Sin rango definido'
})

const planKpiCards = computed(() => [
  {
    key: 'progress',
    label: 'Progreso global',
    value: `${summary.progress}%`,
    subtitle: `${summary.done_tasks}/${summary.total_tasks} tareas`,
    icon: 'tabler-chart-pie',
    accentColor: '',
    isText: false,
  },
  {
    key: 'due',
    label: 'Hoy / vencidas',
    value: summary.due_tasks,
    subtitle: `${summary.in_progress_tasks} en curso`,
    icon: 'tabler-calendar-exclamation',
    accentColor: summary.due_tasks > 0 ? 'error' : '',
    isText: false,
  },
  {
    key: 'phase',
    label: 'Fase actual',
    value: summary.active_phase_title || 'Sin fase',
    subtitle: activePhaseDateSubtitle.value,
    icon: 'tabler-flag',
    accentColor: '',
    isText: true,
  },
  {
    key: 'goal',
    label: 'Meta global',
    value: currentRoadmap.value?.global_goal || 'Sin meta',
    subtitle: currentRoadmap.value?.owner?.name ? `Resp.: ${currentRoadmap.value.owner.name}` : 'Sin responsable',
    icon: 'tabler-target',
    accentColor: '',
    isText: true,
  },
])

const funnelSteps = computed(() => [
  { label: 'Leads', value: leadMetrics.total, alert: false },
  { label: 'Contactados', value: leadMetrics.contacted, alert: false },
  { label: 'En demo', value: leadMetrics.demo, alert: false },
  { label: 'Instalados', value: leadMetrics.installed, alert: false },
  { label: 'Pagando', value: leadMetrics.paying, positive: leadMetrics.paying > 0 },
  { label: 'Seg. vencido', value: leadMetrics.follow_up_due, alert: leadMetrics.follow_up_due > 0 },
])

// Oculta la franja del embudo cuando todas las métricas están en cero para reducir ruido visual
const hasFunnelActivity = computed(() => (
  leadMetrics.total > 0
  || leadMetrics.contacted > 0
  || leadMetrics.demo > 0
  || leadMetrics.installed > 0
  || leadMetrics.paying > 0
  || leadMetrics.follow_up_due > 0
  || weeklySync.validated_visits_week > 0
  || weeklySync.upcoming_demos_week > 0
  || weeklySync.top_objections.length > 0
))

// Determina el estado visual semántico sobrio de cada fase (sin arcoíris)
const getPhaseVisualState = phase => {
  if (Number(phase.progress) === 100 && Number(phase.total_tasks) > 0) return 'completed'

  if (
    summary.active_phase_title
    && String(phase.title).trim() === String(summary.active_phase_title).trim()
  ) {
    return 'active'
  }

  return 'pending'
}

const getPhaseDotColor = phase => {
  const state = getPhaseVisualState(phase)
  if (state === 'completed') return 'success'
  if (state === 'active') return 'primary'

  return 'grey-400'
}

const getPhaseProgressColor = phase => {
  const state = getPhaseVisualState(phase)
  if (state === 'completed') return 'success'
  if (state === 'active') return 'primary'

  return undefined
}

const getTaskStatusMeta = task => {
  const map = {
    pending: { label: 'Pendiente', tonal: false, color: undefined },
    in_progress: { label: 'En curso', tonal: false, color: undefined },
    done: { label: 'Hecho', tonal: true, color: 'success' },
    skipped: { label: 'Omitida', tonal: true, color: 'warning' },
  }

  return map[task.status] || { label: task.status_label || 'Pendiente', tonal: false, color: undefined }
}

const getTaskPreviewLine = task => {
  const source = task.notes || task.details || ''
  if (!source) return ''

  return String(source).split('\n').map(l => l.trim()).find(Boolean) || ''
}

const isAdminRole = roleId => {
  const numeric = Number(roleId)

  return numeric === 1 || numeric === 4
}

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

const requestDeleteRoadmap = () => {
  if (!currentRoadmap.value?.id) return
  Object.assign(confirmState, {
    open: true,
    type: 'roadmap',
    target: currentRoadmap.value,
    title: 'Eliminar hoja de ruta',
    message: `¿Seguro que deseas eliminar "${currentRoadmap.value.title}" y todas sus fases y tareas? Esta acción no se puede deshacer.`,
    confirmText: 'Eliminar hoja',
  })
}

const openCreatePhase = () => {
  editingPhase.value = null
  isPhaseDialogOpen.value = true
}

const openEditPhase = phase => {
  editingPhase.value = phase
  isPhaseDialogOpen.value = true
}

const requestDeletePhase = phase => {
  Object.assign(confirmState, {
    open: true,
    type: 'phase',
    target: phase,
    title: 'Eliminar fase',
    message: `¿Seguro que deseas eliminar "${phase.title}" y todas sus tareas asociadas? Esta acción no se puede deshacer.`,
    confirmText: 'Eliminar fase',
  })
}

const executeConfirmedDelete = async () => {
  if (!confirmState.target || !confirmState.type) return
  isDeletingConfirm.value = true

  try {
    if (confirmState.type === 'roadmap') {
      await axios.delete(`/central/saas/roadmaps/${confirmState.target.id}`)
      toast.success('Hoja de ruta eliminada.')
      confirmState.open = false
      await fetchRoadmaps()
    } else if (confirmState.type === 'phase') {
      await axios.delete(`/central/saas/roadmaps/phases/${confirmState.target.id}`)
      toast.success('Fase eliminada.')
      confirmState.open = false
      await fetchRoadmapDetail(selectedRoadmapId.value)
    }
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo completar la eliminación.')
  } finally {
    isDeletingConfirm.value = false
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

onMounted(async () => {
  await fetchAssignableUsers()
  await fetchRoadmaps()
})
</script>

<template>
  <div class="roadmap-page">
    <!-- Cabecera unificada limpia -->
    <div class="roadmap-topbar bg-surface rounded-lg px-4 py-3 mb-3">
      <div class="d-flex align-center justify-space-between flex-wrap gap-3">
        <!-- Izquierda: título + selectores compactos -->
        <div class="d-flex align-center flex-wrap gap-3 flex-grow-1 min-width-0">
          <div class="d-flex align-center gap-2 flex-shrink-0">
            <h1 class="text-h6 font-weight-semibold text-high-emphasis mb-0 text-no-wrap">
              Hoja de ruta
            </h1>
            <VProgressCircular
              v-if="isLoadingDetail"
              indeterminate
              size="15"
              width="2"
              color="primary"
            />
          </div>

          <VSelect
            v-model="selectedRoadmapId"
            :items="roadmapSelectItems"
            item-title="title"
            item-value="value"
            placeholder="Seleccionar hoja de ruta"
            variant="outlined"
            density="compact"
            hide-details
            :loading="isLoadingList"
            no-data-text="Sin hojas asignadas"
            class="roadmap-selector"
          />

          <VSelect
            v-if="isAdmin"
            v-model="userFilterId"
            :items="userFilterItems"
            item-title="title"
            item-value="value"
            placeholder="Todos los usuarios"
            variant="outlined"
            density="compact"
            hide-details
            class="roadmap-user-selector"
          />
        </div>

        <!-- Derecha: selector segmentado + acciones -->
        <div class="d-flex align-center flex-wrap gap-2">
          <VBtnToggle
            v-model="viewMode"
            mandatory
            density="compact"
            variant="outlined"
            color="primary"
            class="roadmap-view-toggle"
          >
            <VBtn
              value="timeline"
              size="small"
              class="text-none font-weight-medium px-3"
              prepend-icon="tabler-timeline"
            >
              Línea de tiempo
            </VBtn>
            <VBtn
              value="kanban"
              size="small"
              class="text-none font-weight-medium px-3"
              prepend-icon="tabler-layout-kanban"
            >
              Kanban
            </VBtn>
          </VBtnToggle>

          <VBtn
            variant="outlined"
            color="default"
            size="small"
            height="36"
            class="quiet-toolbar-btn text-none"
            prepend-icon="tabler-user-plus"
            @click="isLeadDialogOpen = true"
          >
            Nuevo lead
          </VBtn>

          <VBtn
            v-if="isAdmin"
            color="primary"
            variant="flat"
            size="small"
            height="36"
            class="text-none font-weight-semibold px-4"
            prepend-icon="tabler-plus"
            @click="openCreateRoadmap"
          >
            Nueva hoja
          </VBtn>

          <VMenu
            v-if="currentRoadmap"
            location="bottom end"
          >
            <template #activator="{ props: menuProps }">
              <VBtn
                v-bind="menuProps"
                icon="tabler-dots-vertical"
                variant="outlined"
                color="default"
                size="small"
                height="36"
                width="36"
                class="quiet-toolbar-btn"
                aria-label="Más acciones de la hoja de ruta"
              />
            </template>
            <VList
              density="compact"
              min-width="210"
            >
              <template v-if="isAdmin">
                <VListItem
                  prepend-icon="tabler-flag-plus"
                  title="Nueva fase"
                  @click="openCreatePhase"
                />
                <VListItem
                  prepend-icon="tabler-users"
                  title="Asignar usuarios"
                  @click="isAssignDialogOpen = true"
                />
                <VListItem
                  prepend-icon="tabler-edit"
                  title="Editar hoja de ruta"
                  @click="openEditRoadmap"
                />
                <VDivider class="my-1" />
              </template>
              <VListItem
                prepend-icon="tabler-address-book"
                title="Ver leads"
                to="/saas/leads"
              />
              <template v-if="isAdmin">
                <VDivider class="my-1" />
                <VListItem
                  prepend-icon="tabler-trash"
                  title="Eliminar hoja"
                  base-color="error"
                  @click="requestDeleteRoadmap"
                />
              </template>
            </VList>
          </VMenu>
        </div>
      </div>

      <!-- Contexto compacto: descripción + visibilidad -->
      <div
        v-if="currentRoadmap && (currentRoadmap.description || (isAdmin && currentRoadmap.assigned_users?.length))"
        class="roadmap-context d-flex align-center justify-space-between flex-wrap gap-2 mt-2 pt-2"
      >
        <p
          v-if="currentRoadmap.description"
          class="text-caption text-medium-emphasis mb-0 text-truncate roadmap-description"
          :title="currentRoadmap.description"
        >
          {{ currentRoadmap.description }}
        </p>

        <div
          v-if="isAdmin && currentRoadmap.assigned_users?.length"
          class="d-flex align-center flex-wrap gap-1 ms-auto"
        >
          <span class="text-caption text-medium-emphasis me-1">Visible para:</span>
          <span
            v-for="user in currentRoadmap.assigned_users"
            :key="user.id"
            class="access-pill"
            :class="isAdminRole(user.role_id) ? 'access-pill--primary' : 'access-pill--slate'"
          >
            {{ user.name }}
          </span>
        </div>
      </div>
    </div>

    <VAlert
      v-if="!isMasterContext"
      type="warning"
      variant="tonal"
      density="compact"
      class="mb-3"
    >
      Esta sección está disponible únicamente en el contexto Master / Control SaaS.
    </VAlert>

    <VSkeletonLoader
      v-if="isLoadingList && !currentRoadmap"
      type="card, card"
      class="mb-3"
    />

    <VCard
      v-else-if="!currentRoadmap"
      variant="flat"
      elevation="0"
      class="roadmap-empty bg-surface rounded-lg pa-8 text-center"
    >
      <VIcon
        icon="tabler-route-off"
        size="40"
        class="text-medium-emphasis mb-2"
      />
      <h2 class="text-subtitle-1 font-weight-semibold text-high-emphasis mb-1">
        No tienes hojas de ruta asignadas todavía
      </h2>
      <p class="text-body-2 text-medium-emphasis mb-4">
        {{ isAdmin
          ? 'Crea la primera hoja de ruta para organizar tus fases y asignarlas a tu equipo comercial.'
          : 'Cuando un administrador te asigne una hoja de ruta, aparecerá aquí para llevar tu seguimiento.' }}
      </p>
      <VBtn
        v-if="isAdmin"
        color="primary"
        variant="flat"
        size="small"
        height="36"
        class="text-none font-weight-semibold px-4"
        prepend-icon="tabler-plus"
        @click="openCreateRoadmap"
      >
        Crear hoja de ruta
      </VBtn>
    </VCard>

    <template v-else>
      <!-- 4 KPIs unificados usando AppKpiCard -->
      <VRow
        dense
        class="mb-3"
      >
        <VCol
          v-for="card in planKpiCards"
          :key="card.key"
          cols="6"
          md="3"
        >
          <AppKpiCard
            v-if="!card.isText"
            :label="card.label"
            :value="card.value"
            :subtitle="card.subtitle"
            :icon="card.icon"
            :accent-color="card.accentColor"
            :loading="isLoadingDetail && !currentRoadmap"
            compact
          />
          <div
            v-else
            class="roadmap-kpi-text bg-surface rounded-lg pa-3 h-100 d-flex align-start justify-space-between ga-2"
            :title="card.value"
          >
            <div class="d-flex flex-column min-width-0 flex-grow-1 overflow-hidden">
              <span class="text-caption text-medium-emphasis font-weight-medium text-truncate">
                {{ card.label }}
              </span>
              <span class="roadmap-kpi-text-value text-body-2 font-weight-bold text-high-emphasis mt-1">
                {{ card.value }}
              </span>
              <span
                v-if="card.subtitle"
                class="text-caption text-medium-emphasis text-truncate mt-1"
              >
                {{ card.subtitle }}
              </span>
            </div>
            <VAvatar
              size="30"
              rounded="lg"
              class="flex-shrink-0 roadmap-kpi-text-icon"
            >
              <VIcon
                :icon="card.icon"
                size="16"
                class="text-medium-emphasis"
              />
            </VAvatar>
          </div>
        </VCol>
      </VRow>

      <!-- Franja horizontal compacta: Embudo de leads + métricas semanales (solo si hay datos) -->
      <div
        v-if="hasFunnelActivity"
        class="roadmap-funnel-strip bg-surface rounded-lg px-4 py-3 mb-3"
      >
        <div class="d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="d-flex align-center flex-wrap ga-2">
            <span class="text-caption font-weight-semibold text-medium-emphasis me-1 text-no-wrap">
              Embudo del período
            </span>
            <div class="d-flex align-center flex-wrap ga-2">
              <template
                v-for="(step, idx) in funnelSteps"
                :key="step.label"
              >
                <div class="funnel-step d-inline-flex align-center px-2 py-1 rounded">
                  <span
                    class="text-body-2 font-weight-semibold tabular-nums"
                    :class="{
                      'text-error': step.alert,
                      'text-success': step.positive,
                      'text-high-emphasis': !step.alert && !step.positive,
                    }"
                  >
                    {{ step.value }}
                  </span>
                  <span class="text-caption text-medium-emphasis text-no-wrap">
                    {{ step.label }}
                  </span>
                </div>
                <VIcon
                  v-if="idx < funnelSteps.length - 1"
                  icon="tabler-chevron-right"
                  size="13"
                  class="text-medium-emphasis opacity-50"
                />
              </template>
            </div>
          </div>

          <div class="roadmap-funnel-sync d-flex align-center flex-wrap ga-3">
            <div class="d-inline-flex align-center ga-1 text-caption text-no-wrap">
              <span class="text-medium-emphasis">Visitas validadas:</span>
              <span class="font-weight-semibold text-high-emphasis tabular-nums">{{ weeklySync.validated_visits_week }}</span>
            </div>
            <div class="d-inline-flex align-center ga-1 text-caption text-no-wrap">
              <span class="text-medium-emphasis">Demos próximas:</span>
              <span class="font-weight-semibold text-high-emphasis tabular-nums">{{ weeklySync.upcoming_demos_week }}</span>
            </div>
            <div class="d-inline-flex align-center ga-1 text-caption">
              <span class="text-medium-emphasis text-no-wrap">Objeciones:</span>
              <template v-if="weeklySync.top_objections.length > 0">
                <VChip
                  v-for="obj in weeklySync.top_objections.slice(0, 2)"
                  :key="obj.objection"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                  class="tabular-nums"
                >
                  {{ obj.objection }} ({{ obj.count }})
                </VChip>
              </template>
              <span
                v-else
                class="text-medium-emphasis tabular-nums"
              >
                0
              </span>
            </div>
          </div>
        </div>
      </div>

      <!-- Barra de filtros estilo /inventory/products -->
      <div class="roadmap-filter-bar bg-surface rounded-lg pa-3 mb-3">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="d-flex align-center flex-wrap ga-3 flex-grow-1">
            <VTextField
              v-model="searchQuery"
              placeholder="Buscar tarea, día o nota..."
              prepend-inner-icon="tabler-search"
              variant="outlined"
              density="compact"
              clearable
              hide-details
              class="roadmap-search"
            />

            <div class="d-flex align-center flex-wrap ga-2">
              <button
                v-for="chip in filterChips"
                :key="chip.value"
                type="button"
                class="filter-pill"
                :class="{ 'filter-pill--active': statusFilter === chip.value }"
                @click="statusFilter = chip.value"
              >
                {{ chip.label }}
              </button>
            </div>
          </div>

          <div class="d-flex align-center ga-2">
            <VBtn
              variant="text"
              size="small"
              :color="hideCompleted ? 'primary' : 'default'"
              class="text-none text-caption font-weight-medium"
              :class="{ 'text-medium-emphasis': !hideCompleted }"
              :prepend-icon="hideCompleted ? 'tabler-eye-off' : 'tabler-eye'"
              @click="hideCompleted = !hideCompleted"
            >
              Ocultar completadas
            </VBtn>

            <VBtn
              v-if="viewMode === 'timeline' && filteredPhases.length > 0"
              variant="text"
              size="small"
              color="default"
              class="text-none text-caption font-weight-medium text-medium-emphasis"
              :prepend-icon="allPhasesCollapsed ? 'tabler-arrows-maximize' : 'tabler-arrows-minimize'"
              @click="toggleAllPhases"
            >
              {{ allPhasesCollapsed ? 'Expandir fases' : 'Colapsar fases' }}
            </VBtn>
          </div>
        </div>
      </div>

      <!-- Vista Kanban -->
      <RoadmapKanbanBoard
        v-if="viewMode === 'kanban'"
        :tasks="flatFilteredTasks"
        :can-edit-tasks="canEditCurrentTasks"
        :updating-task-id="updatingTaskId"
        @move-task="moveTaskStatus"
        @select-task="openTaskDrawer"
      />

      <!-- Vista Línea de tiempo (disciplina cromática) -->
      <VTimeline
        v-else
        side="end"
        align="start"
        line-inset="12"
        line-thickness="1"
        density="compact"
        class="roadmap-timeline"
      >
        <VTimelineItem
          v-for="phase in filteredPhases"
          :key="phase.id"
          :dot-color="getPhaseDotColor(phase)"
          size="x-small"
          class="w-100"
        >
          <div class="phase-card bg-surface rounded-lg overflow-hidden mb-3">
            <!-- Cabecera de fase limpia -->
            <div class="px-4 py-3">
              <div class="d-flex align-center justify-space-between flex-wrap gap-2">
                <div class="d-flex align-center gap-2 min-width-0">
                  <VBtn
                    :icon="collapsedPhases[phase.id] ? 'tabler-chevron-right' : 'tabler-chevron-down'"
                    variant="text"
                    size="x-small"
                    color="default"
                    class="text-medium-emphasis"
                    :aria-label="collapsedPhases[phase.id] ? 'Expandir fase' : 'Colapsar fase'"
                    @click="togglePhaseCollapse(phase.id)"
                  />

                  <div class="min-width-0">
                    <div class="d-flex align-center flex-wrap gap-2">
                      <span class="text-body-1 font-weight-semibold text-high-emphasis">
                        {{ phase.title }}
                      </span>
                      <span
                        v-if="phase.date_range_label"
                        class="text-caption text-medium-emphasis tabular-nums text-no-wrap"
                      >
                        {{ phase.date_range_label }}
                      </span>
                    </div>
                    <div
                      v-if="phase.goal"
                      class="text-caption text-medium-emphasis text-truncate"
                    >
                      Meta: {{ phase.goal }}
                    </div>
                  </div>
                </div>

                <div class="d-flex align-center gap-2">
                  <span class="text-caption font-weight-semibold text-medium-emphasis tabular-nums text-no-wrap">
                    {{ phase.done_tasks }}/{{ phase.total_tasks }} ({{ phase.progress }}%)
                  </span>

                  <template v-if="isAdmin">
                    <VBtn
                      icon="tabler-plus"
                      variant="text"
                      size="x-small"
                      color="default"
                      class="text-medium-emphasis"
                      title="Agregar tarea"
                      @click="openCreateTask(phase)"
                    />

                    <VMenu location="bottom end">
                      <template #activator="{ props: menuProps }">
                        <VBtn
                          v-bind="menuProps"
                          icon="tabler-dots-vertical"
                          variant="text"
                          size="x-small"
                          color="default"
                          class="text-medium-emphasis"
                          aria-label="Opciones de fase"
                        />
                      </template>
                      <VList
                        density="compact"
                        min-width="160"
                      >
                        <VListItem
                          prepend-icon="tabler-edit"
                          title="Editar fase"
                          @click="openEditPhase(phase)"
                        />
                        <VListItem
                          prepend-icon="tabler-trash"
                          title="Eliminar fase"
                          base-color="error"
                          @click="requestDeletePhase(phase)"
                        />
                      </VList>
                    </VMenu>
                  </template>
                </div>
              </div>

              <VProgressLinear
                :model-value="phase.progress"
                :color="getPhaseProgressColor(phase)"
                height="4"
                rounded
                class="mt-3"
                :class="{ 'phase-progress--neutral': !getPhaseProgressColor(phase) }"
              />
            </div>

            <!-- Lista de tareas escaneable -->
            <template v-if="!collapsedPhases[phase.id]">
              <div class="phase-tasks-list">
                <template v-if="phase.filtered_tasks.length > 0">
                  <div
                    v-for="task in phase.filtered_tasks"
                    :key="task.id"
                    class="task-row d-flex align-center justify-space-between ga-3 px-4 py-3"
                    :class="{
                      'task-row--done': task.status === 'done',
                      'task-row--skipped': task.status === 'skipped',
                    }"
                    @click="openTaskDrawer(task)"
                  >
                    <div class="d-flex align-center gap-2 min-width-0 flex-grow-1">
                      <VCheckboxBtn
                        :model-value="task.status === 'done'"
                        :color="task.status === 'done' ? 'success' : 'primary'"
                        :disabled="!canEditCurrentTasks || updatingTaskId === task.id"
                        class="flex-shrink-0"
                        @click.stop
                        @update:model-value="val => handleToggleTaskDone(task, val)"
                      />

                      <div class="min-width-0 flex-grow-1">
                        <div
                          class="text-body-2 font-weight-medium text-high-emphasis text-truncate"
                          :class="{ 'text-decoration-line-through text-medium-emphasis': task.status === 'done' }"
                        >
                          {{ task.title }}
                        </div>
                        <div
                          v-if="getTaskPreviewLine(task)"
                          class="text-caption text-medium-emphasis text-truncate"
                        >
                          {{ getTaskPreviewLine(task) }}
                        </div>
                      </div>
                    </div>

                    <div class="d-flex align-center gap-3 flex-shrink-0">
                      <span
                        v-if="task.day_label || task.scheduled_date"
                        class="text-caption tabular-nums text-no-wrap"
                        :class="task.is_due && task.status !== 'done' ? 'text-error font-weight-medium' : 'text-medium-emphasis'"
                      >
                        {{ task.day_label || task.scheduled_date }}
                      </span>

                      <VChip
                        v-if="getTaskStatusMeta(task).tonal"
                        size="x-small"
                        :color="getTaskStatusMeta(task).color"
                        variant="tonal"
                        class="text-no-wrap"
                      >
                        {{ getTaskStatusMeta(task).label }}
                      </VChip>
                      <span
                        v-else
                        class="task-status-neutral text-no-wrap"
                      >
                        {{ getTaskStatusMeta(task).label }}
                      </span>

                      <VIcon
                        icon="tabler-chevron-right"
                        size="16"
                        class="text-medium-emphasis opacity-70"
                      />
                    </div>
                  </div>
                </template>

                <div
                  v-else
                  class="px-4 py-5 text-center text-caption text-medium-emphasis"
                >
                  No hay tareas que coincidan con los filtros en esta fase.
                </div>
              </div>
            </template>
          </div>
        </VTimelineItem>
      </VTimeline>

      <div
        v-if="isAdmin && filteredPhases.length === 0"
        class="roadmap-empty bg-surface rounded-lg pa-6 text-center mt-3"
      >
        <p class="text-body-2 text-medium-emphasis mb-3">
          Esta hoja de ruta aún no tiene fases creadas.
        </p>
        <VBtn
          color="primary"
          variant="flat"
          size="small"
          height="36"
          class="text-none font-weight-semibold px-4"
          prepend-icon="tabler-plus"
          @click="openCreatePhase"
        >
          Agregar primera fase
        </VBtn>
      </div>
    </template>

    <!-- Drawers y modales unificados (inician cerrados y por encima de HelpChatWidget) -->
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

    <RoadmapConfirmDialog
      v-model="confirmState.open"
      :title="confirmState.title"
      :message="confirmState.message"
      :confirm-text="confirmState.confirmText"
      :loading="isDeletingConfirm"
      @confirm="executeConfirmedDelete"
    />
  </div>
</template>

<style scoped>
.roadmap-topbar,
.roadmap-kpi-text,
.roadmap-funnel-strip,
.roadmap-filter-bar,
.roadmap-empty,
.phase-card {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.roadmap-kpi-text {
  border-radius: 12px !important;
}

.roadmap-kpi-text-value {
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
  line-height: 1.3;
  word-break: break-word;
}

.roadmap-kpi-text-icon {
  background-color: rgba(var(--v-border-color), 0.06);
}

.roadmap-selector {
  min-inline-size: 220px;
  max-inline-size: 320px;
}

.roadmap-user-selector {
  min-inline-size: 170px;
  max-inline-size: 220px;
}

.roadmap-search {
  min-inline-size: 220px;
  max-inline-size: 320px;
}

.quiet-toolbar-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)) !important;
  font-weight: 500;
}

.roadmap-view-toggle {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  block-size: 36px !important;
}

.roadmap-context {
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.roadmap-description {
  max-inline-size: 640px;
}

.access-pill {
  display: inline-flex;
  align-items: center;
  padding-inline: 8px;
  padding-block: 2px;
  border-radius: 6px;
  font-size: 0.7rem;
  font-weight: 600;
  white-space: nowrap;
}

.access-pill--primary {
  background-color: rgba(var(--v-theme-primary), 0.1);
  color: rgb(var(--v-theme-primary));
}

.access-pill--slate {
  background-color: rgba(var(--v-theme-on-surface), 0.08);
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
}

.funnel-step {
  background-color: rgba(var(--v-theme-on-surface), 0.03);
  gap: 6px;
}

.roadmap-funnel-sync {
  border-inline-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  padding-inline-start: 12px;
}

@media (max-width: 1100px) {
  .roadmap-funnel-sync {
    border-inline-start: none;
    padding-inline-start: 0;
  }
}

.filter-pill {
  padding-inline: 12px;
  padding-block: 6px;
  border-radius: 999px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background-color: transparent;
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
  font-size: 0.78rem;
  font-weight: 500;
  line-height: 1.4;
  cursor: pointer;
  white-space: nowrap;
  transition: all 0.15s ease;
}

.filter-pill:hover {
  border-color: rgba(var(--v-theme-on-surface), 0.28);
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
}

.filter-pill--active {
  background-color: rgba(var(--v-theme-primary), 0.1);
  border-color: rgba(var(--v-theme-primary), 0.4);
  color: rgb(var(--v-theme-primary));
  font-weight: 600;
}

.phase-tasks-list {
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.task-row {
  cursor: pointer;
  transition: background-color 0.14s ease, opacity 0.14s ease;
}

.task-row + .task-row {
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.task-row:hover {
  background-color: rgba(var(--v-theme-on-surface), 0.03);
}

.task-row--done {
  opacity: 0.68;
}

.task-row--skipped {
  opacity: 0.6;
}

.task-status-neutral {
  display: inline-flex;
  align-items: center;
  padding-inline: 8px;
  padding-block: 2px;
  border-radius: 6px;
  font-size: 0.7rem;
  font-weight: 500;
  background-color: rgba(var(--v-theme-on-surface), 0.06);
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.phase-progress--neutral :deep(.v-progress-linear__determinate) {
  background-color: rgba(var(--v-theme-on-surface), 0.35);
}

.roadmap-timeline :deep(.v-timeline-item__body) {
  inline-size: 100%;
  padding-block-end: 0 !important;
}

.roadmap-timeline :deep(.v-timeline-divider__before),
.roadmap-timeline :deep(.v-timeline-divider__after) {
  background-color: rgba(var(--v-border-color), var(--v-border-opacity));
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}
</style>
