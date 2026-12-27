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
    max-width="820px"
    persistent
    scrollable
    content-class="d-flex"
    :fullscreen="$vuetify.display.xs"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard
      :class="[$vuetify.display.xs ? 'rounded-0 d-flex flex-column h-100' : 'detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface d-flex flex-column']"
      :style="$vuetify.display.xs ? undefined : 'max-block-size: 92vh;'"
    >
      <VCardTitle class="pa-0 flex-shrink-0">
        <div :class="[$vuetify.display.xs ? 'pa-2' : 'py-3 px-5', 'header-gradient d-flex align-center shadow-sm']">
          <VAvatar
            color="white"
            variant="flat"
            :size="$vuetify.display.xs ? 34 : 40"
            class="me-3 elevation-1 rounded-lg"
          >
            <VIcon
              icon="tabler-settings-dollar"
              :size="$vuetify.display.xs ? 20 : 24"
              class="modal-avatar-icon"
            />
          </VAvatar>
          <div class="d-flex flex-column leading-none">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0 uppercase">
              Configurador de Compensación Comercial
            </h2>
            <div class="d-flex align-center gap-2 mt-1">
              <span
                class="text-white opacity-75 uppercase font-weight-bold"
                style="font-size: 0.65rem; letter-spacing: 0.05em;"
              >
                Reglas globales por defecto para vendedores SaaS. Cada vendedor puede sobrescribirlas opcionalmente.
              </span>
            </div>
          </div>
          <VSpacer />
          <VBtn
            icon="tabler-x"
            variant="tonal"
            color="white"
            size="small"
            class="rounded-lg"
            :disabled="isSaving"
            @click="emit('update:modelValue', false)"
          />
        </div>
      </VCardTitle>
      <VDivider />
      <VCardText class="pa-5 compensation-dialog-body">
        <VSkeletonLoader v-if="isLoading" type="article, article" />
        <SaasCompensationRulesFields v-else v-model="rulesForm" :disabled="isSaving" />
      </VCardText>
      <VDivider />
      <VCardActions :class="[$vuetify.display.xs ? 'pa-2' : 'py-3 px-5', 'bg-surface border-t flex-shrink-0']">
        <div class="d-flex w-100 gap-3 flex-row">
          <div style="flex: 1 1 0;">
            <VBtn
              color="secondary"
              variant="outlined"
              :height="44"
              block
              class="font-weight-black rounded-lg text-button uppercase"
              :disabled="isSaving"
              @click="emit('update:modelValue', false)"
            >
              Cancelar
            </VBtn>
          </div>
          <div style="flex: 1 1 0;">
            <VBtn
              color="primary"
              variant="flat"
              :height="44"
              block
              class="font-weight-black rounded-lg shadow-primary text-button uppercase"
              prepend-icon="tabler-device-floppy"
              :loading="isSaving"
              :disabled="isSaving || isLoading"
              @click="saveRules"
            >
              Guardar Reglas Globales
            </VBtn>
          </div>
        </div>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.header-gradient {
  background: linear-gradient(135deg, rgb(var(--v-theme-secondary)) 0%, rgb(var(--v-theme-primary)) 100%) !important;
}

.detail-dialog-card {
  border-radius: 12px !important;
}

.modal-avatar-icon {
  color: rgb(var(--v-theme-primary)) !important;
}

.shadow-primary {
  box-shadow: 0 4px 14px 0 rgba(var(--v-theme-primary), 0.39) !important;
}

.leading-none {
  line-height: 1 !important;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), 0.08) !important;
}

.text-button {
  font-size: 0.875rem !important;
  letter-spacing: 1px !important;
}

.uppercase {
  text-transform: uppercase;
}

.compensation-dialog-body {
  max-block-size: 72vh;
}
</style>
