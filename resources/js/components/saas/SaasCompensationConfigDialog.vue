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
    value: 100,
  },
  recurring: {
    enabled: true,
    base_rate_percent: 15,
    tiers: [{ min_active_clients: 30, rate_percent: 20 }],
  },
  milestones: {
    enabled: true,
    every_n_active_clients: 10,
    bonus_usd: 50,
    bonus_mode: 'cumulative',
    max_milestones: 5,
    steps: [
      { min_active_clients: 10, bonus_usd: 50 },
      { min_active_clients: 20, bonus_usd: 100 },
      { min_active_clients: 30, bonus_usd: 150 },
      { min_active_clients: 40, bonus_usd: 200 },
      { min_active_clients: 50, bonus_usd: 250 },
    ],
  },
  per_diem: {
    enabled: true,
    daily_amount_usd: 15,
    min_validated_visits: 5,
    min_active_clients_to_activate: 0,
    base_monthly_days_cap: 4,
    monthly_cap_tiers: [
      { min_active_clients: 20, max_days_per_month: 6 },
      { min_active_clients: 30, max_days_per_month: 8 },
    ],
    activation_condition: 'Mínimo 5 farmacias visitadas en el mismo día, registradas con nombre, hora y foto/captura.',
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
      rulesForm.milestones = {
        ...rulesForm.milestones,
        ...(remote.milestones || {}),
        steps: Array.isArray(remote.milestones?.steps) && remote.milestones.steps.length
          ? remote.milestones.steps.map(s => ({ ...s }))
          : rulesForm.milestones.steps,
      }
      rulesForm.per_diem = {
        ...rulesForm.per_diem,
        ...(remote.per_diem || {}),
        base_monthly_days_cap: remote.per_diem?.base_monthly_days_cap ?? rulesForm.per_diem.base_monthly_days_cap,
        monthly_cap_tiers: Array.isArray(remote.per_diem?.monthly_cap_tiers) && remote.per_diem.monthly_cap_tiers.length
          ? remote.per_diem.monthly_cap_tiers.map(c => ({ ...c }))
          : rulesForm.per_diem.monthly_cap_tiers,
      }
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
    max-width="780"
    persistent
    scrollable
    :fullscreen="$vuetify.display.xs"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-lg">
      <VCardTitle class="pa-4 d-flex align-center justify-space-between">
        <div>
          <div class="d-flex align-center ga-2">
            <VIcon icon="tabler-settings-dollar" color="primary" />
            <span class="text-h6 font-weight-bold">
              Configurador de Compensación Comercial
            </span>
          </div>
          <div class="text-caption text-medium-emphasis">
            Reglas globales por defecto para vendedores SaaS. Cada vendedor puede sobrescribirlas opcionalmente.
          </div>
        </div>
        <VBtn icon="tabler-x" variant="text" size="small" :disabled="isSaving" @click="emit('update:modelValue', false)" />
      </VCardTitle>
      <VDivider />
      <VCardText class="pa-5 compensation-dialog-body">
        <VSkeletonLoader v-if="isLoading" type="article, article" />
        <SaasCompensationRulesFields v-else v-model="rulesForm" :disabled="isSaving" />
      </VCardText>
      <VDivider />
      <VCardActions class="pa-4 justify-end ga-2">
        <VBtn variant="outlined" :disabled="isSaving" @click="emit('update:modelValue', false)">
          Cancelar
        </VBtn>
        <VBtn
          color="primary"
          variant="flat"
          prepend-icon="tabler-device-floppy"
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

<style scoped>
.compensation-dialog-body {
  max-block-size: 72vh;
}
</style>
