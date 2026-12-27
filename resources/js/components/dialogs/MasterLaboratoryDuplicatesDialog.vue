<script setup>
import { computed, ref, watch } from 'vue'
import axios from '@/plugins/axios'
import AppEmptyState from '@/components/AppEmptyState.vue'
import { toast } from '@/plugins/sweetalert'
import Swal from 'sweetalert2'

const props = defineProps({
  modelValue: {
    type: Boolean,
    required: true,
  },
})

const emit = defineEmits(['update:modelValue', 'changed'])

const activeTab = ref('exact')
const loading = ref(false)
const mergingKey = ref(null)
const rejectingKey = ref(null)
const purging = ref(false)
const hasPendingRefresh = ref(false)
const analysis = ref(null)
const aiUsed = ref(false)
const aiAvailable = ref(true)

const dialogVisible = computed({
  get: () => props.modelValue,
  set: val => emit('update:modelValue', val),
})

const mergeGroups = computed(() => analysis.value?.merge_groups || [])
const fuzzyCandidates = computed(() => analysis.value?.fuzzy_candidates || [])
const aiCandidates = computed(() => analysis.value?.ai_candidates || [])
const emptyLabs = computed(() => analysis.value?.empty_labs || [])
const protectedEmptyLabs = computed(() => analysis.value?.protected_empty_labs || [])
const renames = computed(() => analysis.value?.renames || [])
const totalLabs = computed(() => Number(analysis.value?.total_laboratories || 0))

const runAnalysis = async (includeAi = false) => {
  loading.value = true
  try {
    const { data } = await axios.post('/master-catalog/laboratories/duplicates/analyze', {
      include_ai: includeAi,
      protect_generales: true,
    })
    const payload = data?.data || null
    analysis.value = payload
    aiAvailable.value = Boolean(payload?.ai_available)
    aiUsed.value = Boolean(payload?.ai_used)

    if (includeAi && !payload?.ai_available) {
      toast.warning('No hay clave GEMINI_API_KEY configurada; se ejecutó solo el análisis local.')
    }
  } catch (error) {
    console.error('Error analizando laboratorios duplicados:', error)
    toast.error(error.response?.data?.message || 'Error al analizar laboratorios duplicados.')
  } finally {
    loading.value = false
  }
}

// Actualiza localmente el estado de auditoría tras fusionar sin reanalizar todo el catálogo
const applyLocalMerge = ({ targetId, sourceIds, movedProducts = 0 }) => {
  if (!analysis.value) return

  const target = Number(targetId)
  const removedSet = new Set(sourceIds.map(Number))
  const addedProducts = Number(movedProducts || 0)

  const current = analysis.value
  const nextTotal = Math.max(0, Number(current.total_laboratories || 0) - removedSet.size)

  const nextMergeGroups = (current.merge_groups || [])
    .map(group => {
      if (removedSet.has(Number(group.winner_id))) return null
      const remainingLosers = (group.losers || []).filter(l => !removedSet.has(Number(l.id)))
      if (!remainingLosers.length) return null

      return {
        ...group,
        winner_products: Number(group.winner_id) === target
          ? Number(group.winner_products || 0) + addedProducts
          : Number(group.winner_products || 0),
        losers: remainingLosers,
        total_products_moved: remainingLosers.reduce((acc, l) => acc + Number(l.products_count || 0), 0),
      }
    })
    .filter(Boolean)

  const nextFuzzyCandidates = (current.fuzzy_candidates || [])
    .filter(cand => !removedSet.has(Number(cand.a_id)) && !removedSet.has(Number(cand.b_id)))
    .map(cand => {
      if (Number(cand.a_id) === target) {
        return { ...cand, a_products: Number(cand.a_products || 0) + addedProducts }
      }
      if (Number(cand.b_id) === target) {
        return { ...cand, b_products: Number(cand.b_products || 0) + addedProducts }
      }
      return cand
    })

  const nextAiCandidates = (current.ai_candidates || [])
    .map(group => {
      if (removedSet.has(Number(group.winner_id))) return null
      const remainingLosers = (group.losers || []).filter(l => !removedSet.has(Number(l.id)))
      if (!remainingLosers.length) return null

      return {
        ...group,
        winner_products: Number(group.winner_id) === target
          ? Number(group.winner_products || 0) + addedProducts
          : Number(group.winner_products || 0),
        losers: remainingLosers,
        total_products_moved: remainingLosers.reduce((acc, l) => acc + Number(l.products_count || 0), 0),
      }
    })
    .filter(Boolean)

  const nextEmptyLabs = (current.empty_labs || []).filter(lab => {
    const id = Number(lab.id)
    if (removedSet.has(id)) return false
    if (addedProducts > 0 && id === target) return false
    return true
  })

  const nextRenames = (current.renames || []).filter(r => !removedSet.has(Number(r.id)))

  analysis.value = {
    ...current,
    total_laboratories: nextTotal,
    merge_groups: nextMergeGroups,
    fuzzy_candidates: nextFuzzyCandidates,
    ai_candidates: nextAiCandidates,
    empty_labs: nextEmptyLabs,
    renames: nextRenames,
  }
}

// Remueve únicamente la fila rechazada del estado local sin recargar toda la auditoría
const applyLocalRejection = ({ source, labAId, labBIds }) => {
  if (!analysis.value) return

  const aId = Number(labAId)
  const bSet = new Set(labBIds.map(Number))
  const current = analysis.value

  if (source === 'fuzzy') {
    analysis.value = {
      ...current,
      fuzzy_candidates: (current.fuzzy_candidates || []).filter(cand => {
        const isMatch = (Number(cand.a_id) === aId && bSet.has(Number(cand.b_id)))
          || (Number(cand.b_id) === aId && bSet.has(Number(cand.a_id)))
        return !isMatch
      }),
    }
    return
  }

  if (source === 'exact') {
    analysis.value = {
      ...current,
      merge_groups: (current.merge_groups || [])
        .map(group => {
          if (Number(group.winner_id) !== aId) return group
          const remainingLosers = (group.losers || []).filter(l => !bSet.has(Number(l.id)))
          if (!remainingLosers.length) return null
          return { ...group, losers: remainingLosers }
        })
        .filter(Boolean),
    }
    return
  }

  if (source === 'ai') {
    analysis.value = {
      ...current,
      ai_candidates: (current.ai_candidates || [])
        .map(group => {
          if (Number(group.winner_id) !== aId) return group
          const remainingLosers = (group.losers || []).filter(l => !bSet.has(Number(l.id)))
          if (!remainingLosers.length) return null
          return { ...group, losers: remainingLosers }
        })
        .filter(Boolean),
    }
  }
}

const mergePair = async ({ targetId, targetName, sourceIds, sourceLabel, rowKey, movedProducts = 0 }) => {
  const result = await Swal.fire({
    title: '¿Confirmar fusión global?',
    text: `Se fusionará ${sourceLabel} dentro de #${targetId} (${targetName}) en tovaerp_master, la base central y todos los tenants.`,
    icon: 'warning',
    showCancelButton: true,
    confirmButtonText: 'Sí, fusionar',
    cancelButtonText: 'Cancelar',
    reverseButtons: true,
  })

  if (!result.isConfirmed) return

  mergingKey.value = rowKey
  try {
    const { data } = await axios.post('/master-catalog/laboratories/merge', {
      target_laboratory_id: targetId,
      source_laboratory_ids: sourceIds,
    })
    toast.success(data?.message || 'Fusión completada correctamente.')
    applyLocalMerge({ targetId, sourceIds, movedProducts })
    hasPendingRefresh.value = true
  } catch (error) {
    console.error('Error fusionando laboratorios:', error)
    toast.error(error.response?.data?.message || 'No se pudo completar la fusión.')
  } finally {
    mergingKey.value = null
  }
}

const rejectPair = async ({ labAId, labBIds, source, rowKey }) => {
  rejectingKey.value = rowKey
  try {
    const { data } = await axios.post('/master-catalog/laboratories/duplicates/reject', {
      laboratory_a_id: labAId,
      laboratory_b_ids: labBIds,
      source,
    })
    applyLocalRejection({ source, labAId, labBIds })
    toast.success(data?.message || 'Coincidencia rechazada. No volverá a mostrarse.')
  } catch (error) {
    console.error('Error rechazando coincidencia de laboratorios:', error)
    toast.error(error.response?.data?.message || 'No se pudo rechazar la coincidencia.')
  } finally {
    rejectingKey.value = null
  }
}

const purgeEmptyLabs = async () => {
  if (!emptyLabs.value.length) return

  const result = await Swal.fire({
    title: `¿Eliminar ${emptyLabs.value.length} laboratorios vacíos?`,
    text: 'Se eliminarán únicamente laboratorios con 0 productos en el Catálogo Maestro. GENERALES/GENERAL permanecen protegidos.',
    icon: 'warning',
    showCancelButton: true,
    confirmButtonText: 'Sí, limpiar',
    cancelButtonText: 'Cancelar',
    reverseButtons: true,
  })

  if (!result.isConfirmed) return

  purging.value = true
  try {
    const { data } = await axios.post('/master-catalog/laboratories/purge-empty', {
      protect_generales: true,
    })
    toast.success(data?.message || 'Laboratorios vacíos eliminados.')
    emit('changed')
    await runAnalysis(false)
  } catch (error) {
    console.error('Error limpiando laboratorios vacíos:', error)
    toast.error(error.response?.data?.message || 'Error al eliminar laboratorios vacíos.')
  } finally {
    purging.value = false
  }
}

watch(
  () => props.modelValue,
  val => {
    if (val) {
      activeTab.value = 'exact'
      hasPendingRefresh.value = false
      runAnalysis(false)
    } else if (hasPendingRefresh.value) {
      hasPendingRefresh.value = false
      emit('changed')
    }
  },
)
</script>

<template>
  <VDialog
    v-model="dialogVisible"
    max-width="1040"
    scrollable
  >
    <VCard class="rounded-lg">
      <VCardTitle class="d-flex align-center justify-space-between pa-4 flex-wrap ga-2">
        <div class="d-flex align-center ga-3">
          <VAvatar
            color="warning"
            variant="tonal"
            size="40"
          >
            <VIcon
              icon="tabler-git-merge"
              size="22"
            />
          </VAvatar>
          <div>
            <div class="text-h6 font-weight-bold">
              Auditoría de Duplicados y Parecidos
            </div>
            <div class="text-caption text-medium-emphasis">
              Detecta duplicados exactos, similitudes ortográficas (fuzzy), sugerencias IA y laboratorios sin productos
            </div>
          </div>
        </div>
        <div class="d-flex align-center ga-2">
          <VBtn
            variant="outlined"
            color="primary"
            size="small"
            prepend-icon="tabler-refresh"
            :loading="loading"
            @click="runAnalysis(false)"
          >
            Reanalizar
          </VBtn>
          <VBtn
            variant="tonal"
            color="secondary"
            size="small"
            prepend-icon="tabler-sparkles"
            :loading="loading"
            :disabled="!aiAvailable"
            @click="runAnalysis(true)"
          >
            Analizar con IA
          </VBtn>
          <VBtn
            icon="tabler-x"
            variant="text"
            size="small"
            @click="dialogVisible = false"
          />
        </div>
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4">
        <VRow class="mb-3">
          <VCol
            cols="6"
            sm="3"
          >
            <VCard
              variant="tonal"
              color="primary"
              class="pa-3"
            >
              <div class="text-caption text-uppercase">
                Total Master
              </div>
              <div class="text-h5 font-weight-bold">
                {{ totalLabs }}
              </div>
            </VCard>
          </VCol>
          <VCol
            cols="6"
            sm="3"
          >
            <VCard
              variant="tonal"
              color="error"
              class="pa-3"
            >
              <div class="text-caption text-uppercase">
                Duplicados Exactos
              </div>
              <div class="text-h5 font-weight-bold">
                {{ mergeGroups.length }}
              </div>
            </VCard>
          </VCol>
          <VCol
            cols="6"
            sm="3"
          >
            <VCard
              variant="tonal"
              color="warning"
              class="pa-3"
            >
              <div class="text-caption text-uppercase">
                Parecidos (Fuzzy)
              </div>
              <div class="text-h5 font-weight-bold">
                {{ fuzzyCandidates.length }}
              </div>
            </VCard>
          </VCol>
          <VCol
            cols="6"
            sm="3"
          >
            <VCard
              variant="tonal"
              color="secondary"
              class="pa-3"
            >
              <div class="text-caption text-uppercase">
                En 0 Productos
              </div>
              <div class="text-h5 font-weight-bold">
                {{ emptyLabs.length }}
              </div>
            </VCard>
          </VCol>
        </VRow>

        <VTabs
          v-model="activeTab"
          color="primary"
          class="mb-4"
        >
          <VTab value="exact">
            Exactos ({{ mergeGroups.length }})
          </VTab>
          <VTab value="fuzzy">
            Parecidos ({{ fuzzyCandidates.length }})
          </VTab>
          <VTab value="ai">
            IA ({{ aiCandidates.length }})
          </VTab>
          <VTab value="empty">
            Sin productos ({{ emptyLabs.length }})
          </VTab>
          <VTab value="renames">
            Formato ({{ renames.length }})
          </VTab>
        </VTabs>

        <div v-if="loading">
          <VProgressLinear
            indeterminate
            color="primary"
            class="mb-3"
          />
          <VSkeletonLoader
            v-for="i in 4"
            :key="i"
            type="list-item-two-line"
            class="mb-2"
          />
        </div>

        <VWindow
          v-else
          v-model="activeTab"
        >
          <!-- Exactos -->
          <VWindowItem value="exact">
            <div v-if="mergeGroups.length">
              <VCard
                v-for="group in mergeGroups"
                :key="`exact-${group.winner_id}-${group.canonical_key}`"
                variant="outlined"
                class="mb-3 pa-3"
              >
                <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                  <div>
                    <div class="d-flex align-center ga-2 flex-wrap mb-1">
                      <VChip
                        color="success"
                        size="x-small"
                        variant="flat"
                      >
                        PRINCIPAL
                      </VChip>
                      <span class="font-weight-bold text-uppercase">
                        #{{ group.winner_id }} {{ group.canonical_name }}
                      </span>
                      <VChip
                        size="x-small"
                        color="primary"
                        variant="tonal"
                      >
                        {{ group.winner_products }} prod.
                      </VChip>
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      Se absorberán:
                      <strong
                        v-for="(loser, lIdx) in group.losers"
                        :key="loser.id"
                        class="text-error"
                      >
                        #{{ loser.id }} {{ loser.name }} ({{ loser.products_count }} prod.){{ lIdx < group.losers.length - 1 ? ', ' : '' }}
                      </strong>
                    </div>
                  </div>
                  <div class="d-flex align-center ga-2 flex-wrap">
                    <VBtn
                      color="primary"
                      size="small"
                      prepend-icon="tabler-arrows-join-2"
                      :loading="mergingKey === `exact-${group.winner_id}`"
                      :disabled="rejectingKey === `exact-reject-${group.winner_id}`"
                      @click="mergePair({
                        targetId: group.winner_id,
                        targetName: group.canonical_name,
                        sourceIds: group.losers.map(l => l.id),
                        sourceLabel: group.losers.map(l => `#${l.id} ${l.name}`).join(', '),
                        rowKey: `exact-${group.winner_id}`,
                        movedProducts: group.total_products_moved || group.losers.reduce((acc, l) => acc + Number(l.products_count || 0), 0),
                      })"
                    >
                      Fusionar ahora
                    </VBtn>
                    <VBtn
                      color="error"
                      variant="outlined"
                      size="small"
                      prepend-icon="tabler-x"
                      :loading="rejectingKey === `exact-reject-${group.winner_id}`"
                      :disabled="mergingKey === `exact-${group.winner_id}`"
                      @click="rejectPair({
                        labAId: group.winner_id,
                        labBIds: group.losers.map(l => l.id),
                        source: 'exact',
                        rowKey: `exact-reject-${group.winner_id}`,
                      })"
                    >
                      Rechazar
                    </VBtn>
                  </div>
                </div>
              </VCard>
            </div>
            <AppEmptyState
              v-else
              title="Sin duplicados exactos"
              message="No se detectaron laboratorios duplicados tras normalizar nombres y alias conocidos."
              icon="tabler-circle-check"
            />
          </VWindowItem>

          <!-- Fuzzy -->
          <VWindowItem value="fuzzy">
            <div v-if="fuzzyCandidates.length">
              <VAlert
                type="info"
                variant="tonal"
                density="compact"
                class="mb-3"
              >
                Revisa cada par antes de fusionar: la similitud ortográfica puede coincidir en laboratorios distintos.
              </VAlert>
              <VCard
                v-for="cand in fuzzyCandidates"
                :key="`${cand.a_id}-${cand.b_id}`"
                variant="outlined"
                class="mb-3 pa-3"
              >
                <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                  <div>
                    <div class="d-flex align-center ga-2 flex-wrap">
                      <VChip
                        size="x-small"
                        color="primary"
                        variant="tonal"
                      >
                        #{{ cand.a_id }} {{ cand.a_name }} ({{ cand.a_products }})
                      </VChip>
                      <VIcon
                        icon="tabler-arrows-left-right"
                        size="16"
                      />
                      <VChip
                        size="x-small"
                        color="warning"
                        variant="tonal"
                      >
                        #{{ cand.b_id }} {{ cand.b_name }} ({{ cand.b_products }})
                      </VChip>
                    </div>
                    <div class="text-caption text-medium-emphasis mt-1">
                      {{ cand.reason }}
                    </div>
                  </div>
                  <div class="d-flex ga-2 flex-wrap">
                    <VBtn
                      size="x-small"
                      variant="outlined"
                      color="success"
                      :loading="mergingKey === `fuzzy-a-${cand.a_id}-${cand.b_id}`"
                      :disabled="mergingKey === `fuzzy-b-${cand.a_id}-${cand.b_id}` || rejectingKey === `fuzzy-reject-${cand.a_id}-${cand.b_id}`"
                      @click="mergePair({
                        targetId: cand.a_id,
                        targetName: cand.a_name,
                        sourceIds: [cand.b_id],
                        sourceLabel: `#${cand.b_id} ${cand.b_name}`,
                        rowKey: `fuzzy-a-${cand.a_id}-${cand.b_id}`,
                        movedProducts: cand.b_products,
                      })"
                    >
                      Conservar #{{ cand.a_id }}
                    </VBtn>
                    <VBtn
                      size="x-small"
                      variant="outlined"
                      color="warning"
                      :loading="mergingKey === `fuzzy-b-${cand.a_id}-${cand.b_id}`"
                      :disabled="mergingKey === `fuzzy-a-${cand.a_id}-${cand.b_id}` || rejectingKey === `fuzzy-reject-${cand.a_id}-${cand.b_id}`"
                      @click="mergePair({
                        targetId: cand.b_id,
                        targetName: cand.b_name,
                        sourceIds: [cand.a_id],
                        sourceLabel: `#${cand.a_id} ${cand.a_name}`,
                        rowKey: `fuzzy-b-${cand.a_id}-${cand.b_id}`,
                        movedProducts: cand.a_products,
                      })"
                    >
                      Conservar #{{ cand.b_id }}
                    </VBtn>
                    <VBtn
                      size="x-small"
                      variant="outlined"
                      color="error"
                      prepend-icon="tabler-x"
                      :loading="rejectingKey === `fuzzy-reject-${cand.a_id}-${cand.b_id}`"
                      :disabled="mergingKey === `fuzzy-a-${cand.a_id}-${cand.b_id}` || mergingKey === `fuzzy-b-${cand.a_id}-${cand.b_id}`"
                      @click="rejectPair({
                        labAId: cand.a_id,
                        labBIds: [cand.b_id],
                        source: 'fuzzy',
                        rowKey: `fuzzy-reject-${cand.a_id}-${cand.b_id}`,
                      })"
                    >
                      Rechazar
                    </VBtn>
                  </div>
                </div>
              </VCard>
            </div>
            <AppEmptyState
              v-else
              title="Sin candidatos parecidos"
              message="No se encontraron pares de laboratorios con alta similitud ortográfica."
              icon="tabler-circle-check"
            />
          </VWindowItem>

          <!-- IA -->
          <VWindowItem value="ai">
            <div v-if="aiCandidates.length">
              <VCard
                v-for="group in aiCandidates"
                :key="`ai-${group.winner_id}-${group.losers.map(l => l.id).join('-')}`"
                variant="outlined"
                class="mb-3 pa-3"
              >
                <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                  <div>
                    <div class="d-flex align-center ga-2 flex-wrap mb-1">
                      <VChip
                        :color="group.confidence === 'high' ? 'success' : 'warning'"
                        size="x-small"
                        variant="flat"
                      >
                        {{ group.confidence.toUpperCase() }}
                      </VChip>
                      <span class="font-weight-bold text-uppercase">
                        #{{ group.winner_id }} {{ group.canonical_name }}
                      </span>
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      Sugeridos para absorber:
                      <strong
                        v-for="(loser, lIdx) in group.losers"
                        :key="loser.id"
                        class="text-error"
                      >
                        #{{ loser.id }} {{ loser.name }} ({{ loser.products_count }} prod.){{ lIdx < group.losers.length - 1 ? ', ' : '' }}
                      </strong>
                    </div>
                  </div>
                  <div class="d-flex align-center ga-2 flex-wrap">
                    <VBtn
                      color="primary"
                      size="small"
                      prepend-icon="tabler-arrows-join-2"
                      :loading="mergingKey === `ai-${group.winner_id}`"
                      :disabled="rejectingKey === `ai-reject-${group.winner_id}`"
                      @click="mergePair({
                        targetId: group.winner_id,
                        targetName: group.canonical_name,
                        sourceIds: group.losers.map(l => l.id),
                        sourceLabel: group.losers.map(l => `#${l.id} ${l.name}`).join(', '),
                        rowKey: `ai-${group.winner_id}`,
                        movedProducts: group.total_products_moved || group.losers.reduce((acc, l) => acc + Number(l.products_count || 0), 0),
                      })"
                    >
                      Fusionar
                    </VBtn>
                    <VBtn
                      color="error"
                      variant="outlined"
                      size="small"
                      prepend-icon="tabler-x"
                      :loading="rejectingKey === `ai-reject-${group.winner_id}`"
                      :disabled="mergingKey === `ai-${group.winner_id}`"
                      @click="rejectPair({
                        labAId: group.winner_id,
                        labBIds: group.losers.map(l => l.id),
                        source: 'ai',
                        rowKey: `ai-reject-${group.winner_id}`,
                      })"
                    >
                      Rechazar
                    </VBtn>
                  </div>
                </div>
              </VCard>
            </div>
            <AppEmptyState
              v-else
              :title="aiUsed ? 'Sin equivalencias detectadas por IA' : 'Análisis IA no ejecutado'"
              :message="aiUsed
                ? 'La IA no encontró duplicados adicionales en el catálogo maestro.'
                : 'Pulsa «Analizar con IA» para buscar abreviaturas o variantes comerciales no evidentes por texto.'"
              icon="tabler-sparkles"
            />
          </VWindowItem>

          <!-- Vacíos -->
          <VWindowItem value="empty">
            <div v-if="emptyLabs.length">
              <div class="d-flex align-center justify-space-between mb-3 flex-wrap ga-2">
                <span class="text-body-2">
                  {{ emptyLabs.length }} laboratorio(s) sin productos en el Catálogo Maestro.
                  <template v-if="protectedEmptyLabs.length">
                    Protegidos: {{ protectedEmptyLabs.map(l => l.name).join(', ') }}.
                  </template>
                </span>
                <VBtn
                  color="error"
                  variant="tonal"
                  size="small"
                  prepend-icon="tabler-trash"
                  :loading="purging"
                  @click="purgeEmptyLabs"
                >
                  Limpiar vacíos
                </VBtn>
              </div>
              <div class="d-flex flex-wrap ga-2">
                <VChip
                  v-for="lab in emptyLabs"
                  :key="lab.id"
                  size="small"
                  variant="outlined"
                >
                  #{{ lab.id }} {{ lab.name }}
                </VChip>
              </div>
            </div>
            <AppEmptyState
              v-else
              title="Sin laboratorios vacíos"
              message="Todos los laboratorios del catálogo maestro tienen productos asociados (o están protegidos)."
              icon="tabler-circle-check"
            />
          </VWindowItem>

          <!-- Renombres -->
          <VWindowItem value="renames">
            <VTable
              v-if="renames.length"
              density="compact"
            >
              <thead>
                <tr>
                  <th>ID</th>
                  <th>Nombre actual</th>
                  <th>Nombre sugerido</th>
                  <th class="text-center">
                    Productos
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="r in renames"
                  :key="r.id"
                >
                  <td class="font-weight-bold text-primary">
                    #{{ r.id }}
                  </td>
                  <td>{{ r.from }}</td>
                  <td class="font-weight-medium">
                    {{ r.to }}
                  </td>
                  <td class="text-center">
                    {{ r.products_count }}
                  </td>
                </tr>
              </tbody>
            </VTable>
            <AppEmptyState
              v-else
              title="Sin sugerencias de formato"
              message="Los nombres de laboratorios ya siguen el formato canónico."
              icon="tabler-circle-check"
            />
          </VWindowItem>
        </VWindow>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 d-flex justify-end">
        <VBtn
          variant="outlined"
          color="secondary"
          @click="dialogVisible = false"
        >
          Cerrar
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
