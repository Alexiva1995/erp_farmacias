<script setup>
import { ref, reactive, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'
import SaasCompensationRulesFields from '@/components/saas/SaasCompensationRulesFields.vue'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isLoading = ref(false)
const isSaving = ref(false)

const rulesForm = reactive({
  closing: {
    enabled: true,
    type: 'percentage',
    value: 50,
  },
  recurring: {
    enabled: true,
    base_rate_percent: 15,
    tiers: [{ min_active_clients: 20, rate_percent: 20 }],
  },
  milestones: {
    enabled: true,
    every_n_active_clients: 10,
    bonus_usd: 100,
    bonus_mode: 'per_milestone',
    max_milestones: null,
  },
  per_diem: {
    enabled: false,
    daily_amount_usd: 0,
    min_validated_visits: 5,
    min_active_clients_to_activate: 0,
    activation_condition: '',
  },
})

const loadRules = async () => {
  isLoading.value = true
  try {
    const { data } = await axios.get('/central/saas/sellers/compensation-rules')
    const remote = data?.data
    if (remote) {
      rulesForm.closing = { ...rulesForm.closing, ...(remote.closing || {}) }
      rulesForm.recurring = {
        ...rulesForm.recurring,
        ...(remote.recurring || {}),
        tiers: Array.isArray(remote.recurring?.tiers) ? remote.recurring.tiers.map(t => ({ ...t })) : [],
      }
      rulesForm.milestones = { ...rulesForm.milestones, ...(remote.milestones || {}) }
      rulesForm.per_diem = { ...rulesForm.per_diem, ...(remote.per_diem || {}) }
    }
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar las reglas globales de compensación.')
  } finally {
    isLoading.value = false
  }
}

const saveRules = async () => {
  isSaving.value = true
  try {
    const { data } = await axios.put('/central/saas/sellers/compensation-rules', rulesForm)
    toast.success(data?.message || 'Reglas globales de compensación actualizadas.')
    emit('saved', data?.data)
    emit('update:modelValue', false)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudieron guardar las reglas de compensación.')
  } finally {
    isSaving.value = false
  }
}

watch(
  () => props.modelValue,
  (isOpen) => {
    if (isOpen) loadRules()
  },
)
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="760"
    persistent
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-lg">
      <VCardTitle class="pa-5 d-flex align-center justify-space-between">
        <div>
          <div class="text-h6 font-weight-bold">
            Configurador de Compensación Comercial
          </div>
          <div class="text-caption text-medium-emphasis">
            Reglas globales por defecto para vendedores SaaS. Cada vendedor puede sobrescribirlas opcionalmente.
          </div>
        </div>
        <VBtn icon="tabler-x" variant="text" size="small" @click="emit('update:modelValue', false)" />
      </VCardTitle>
      <VDivider />
      <VCardText class="pa-5">
        <VSkeletonLoader v-if="isLoading" type="article, article" />
        <SaasCompensationRulesFields v-else v-model="rulesForm" :disabled="isSaving" />
      </VCardText>
      <VDivider />
      <VCardActions class="pa-4 justify-end ga-2">
        <VBtn variant="outlined" @click="emit('update:modelValue', false)">
          Cancelar
        </VBtn>
        <VBtn
          color="primary"
          :loading="isSaving"
          :disabled="isSaving || isLoading"
          @click="saveRules"
        >
          Guardar Reglas Globales
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
