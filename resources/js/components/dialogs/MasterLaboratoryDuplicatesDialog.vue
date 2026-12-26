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
const purging = ref(false)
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

const mergePair = async ({ targetId, targetName, sourceIds, sourceLabel, rowKey }) => {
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
    emit('changed')
    await runAnalysis(false)
  } catch (error) {
    console.error('Error fusionando laboratorios:', error)
    toast.error(error.response?.data?.message || 'No se pudo completar la fusión.')
  } finally {
    mergingKey.value = null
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
      runAnalysis(false)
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
                v-for="(group, idx) in mergeGroups"
                :key="group.canonical_key + '-' + idx"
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
                  <VBtn
                    color="primary"
                    size="small"
                    prepend-icon="tabler-arrows-join-2"
                    :loading="mergingKey === `exact-${idx}`"
                    @click="mergePair({
                      targetId: group.winner_id,
                      targetName: group.canonical_name,
                      sourceIds: group.losers.map(l => l.id),
                      sourceLabel: group.losers.map(l => `#${l.id} ${l.name}`).join(', '),
                      rowKey: `exact-${idx}`,
                    })"
                  >
                    Fusionar ahora
                  </VBtn>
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
                v-for="(cand, idx) in fuzzyCandidates"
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
                      :loading="mergingKey === `fuzzy-a-${idx}`"
                      @click="mergePair({
                        targetId: cand.a_id,
                        targetName: cand.a_name,
                        sourceIds: [cand.b_id],
                        sourceLabel: `#${cand.b_id} ${cand.b_name}`,
                        rowKey: `fuzzy-a-${idx}`,
                      })"
                    >
                      Conservar #{{ cand.a_id }}
                    </VBtn>
                    <VBtn
                      size="x-small"
                      variant="outlined"
                      color="warning"
                      :loading="mergingKey === `fuzzy-b-${idx}`"
                      @click="mergePair({
                        targetId: cand.b_id,
                        targetName: cand.b_name,
                        sourceIds: [cand.a_id],
                        sourceLabel: `#${cand.a_id} ${cand.a_name}`,
                        rowKey: `fuzzy-b-${idx}`,
                      })"
                    >
                      Conservar #{{ cand.b_id }}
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
                v-for="(group, idx) in aiCandidates"
                :key="'ai-' + idx"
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
                  <VBtn
                    color="primary"
                    size="small"
                    prepend-icon="tabler-arrows-join-2"
                    :loading="mergingKey === `ai-${idx}`"
                    @click="mergePair({
                      targetId: group.winner_id,
                      targetName: group.canonical_name,
                      sourceIds: group.losers.map(l => l.id),
                      sourceLabel: group.losers.map(l => `#${l.id} ${l.name}`).join(', '),
                      rowKey: `ai-${idx}`,
                    })"
                  >
                    Fusionar
                  </VBtn>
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
