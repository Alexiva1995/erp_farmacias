<script setup>
import { computed } from 'vue'

const props = defineProps({
  modelValue: {
    type: Object,
    required: true,
  },
  disabled: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue'])

const closingTypeOptions = [
  { title: 'Porcentaje del 1.er mes cobrado (%)', value: 'percentage' },
  { title: 'Monto fijo por cliente cerrado (USD)', value: 'fixed' },
]

const totalMilestonesBonus = computed(() => {
  const steps = Array.isArray(props.modelValue.milestones?.steps)
    ? props.modelValue.milestones.steps
    : []
  return steps.reduce((acc, s) => acc + Number(s?.bonus_usd || 0), 0)
})

const formatUsd = (val) => {
  const num = Number(val || 0)
  return `$${num.toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 2 })}`
}

const addTier = () => {
  const tiers = Array.isArray(props.modelValue.recurring.tiers)
    ? [...props.modelValue.recurring.tiers]
    : []
  const lastMin = tiers.length ? Number(tiers[tiers.length - 1].min_active_clients || 0) : 20
  tiers.push({ min_active_clients: lastMin + 10, rate_percent: 20 })
  props.modelValue.recurring.tiers = tiers
  emit('update:modelValue', props.modelValue)
}

const removeTier = (index) => {
  props.modelValue.recurring.tiers.splice(index, 1)
  emit('update:modelValue', props.modelValue)
}

const addMilestoneStep = () => {
  const steps = Array.isArray(props.modelValue.milestones.steps)
    ? [...props.modelValue.milestones.steps]
    : []
  const lastMin = steps.length ? Number(steps[steps.length - 1].min_active_clients || 0) : 0
  const lastBonus = steps.length ? Number(steps[steps.length - 1].bonus_usd || 0) : 0
  steps.push({ min_active_clients: lastMin + 10, bonus_usd: lastBonus + 50 })
  props.modelValue.milestones.steps = steps
  emit('update:modelValue', props.modelValue)
}

const removeMilestoneStep = (index) => {
  props.modelValue.milestones.steps.splice(index, 1)
  emit('update:modelValue', props.modelValue)
}

const addCapTier = () => {
  const tiers = Array.isArray(props.modelValue.per_diem.monthly_cap_tiers)
    ? [...props.modelValue.per_diem.monthly_cap_tiers]
    : []
  const lastMin = tiers.length ? Number(tiers[tiers.length - 1].min_active_clients || 0) : 10
  const lastDays = tiers.length ? Number(tiers[tiers.length - 1].max_days_per_month || 4) : Number(props.modelValue.per_diem.base_monthly_days_cap || 4)
  tiers.push({ min_active_clients: lastMin + 10, max_days_per_month: lastDays + 2 })
  props.modelValue.per_diem.monthly_cap_tiers = tiers
  emit('update:modelValue', props.modelValue)
}

const removeCapTier = (index) => {
  props.modelValue.per_diem.monthly_cap_tiers.splice(index, 1)
  emit('update:modelValue', props.modelValue)
}
</script>

<template>
  <VRow dense>
    <!-- 1. Comisión por cierre inicial -->
    <VCol cols="12">
      <VCard variant="outlined" class="pa-3">
        <div class="d-flex align-center justify-space-between mb-2">
          <div class="text-subtitle-2 font-weight-bold">
            1. Comisión por cierre inicial
          </div>
          <VSwitch
            v-model="modelValue.closing.enabled"
            :disabled="disabled"
            color="primary"
            density="compact"
            hide-details
            label="Activa"
          />
        </div>
        <VRow v-if="modelValue.closing.enabled" dense>
          <VCol cols="12" sm="7">
            <VSelect
              v-model="modelValue.closing.type"
              :items="closingTypeOptions"
              :disabled="disabled"
              label="Esquema de cierre"
              variant="outlined"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol cols="12" sm="5">
            <VTextField
              v-model.number="modelValue.closing.value"
              :disabled="disabled"
              :label="modelValue.closing.type === 'fixed' ? 'Monto fijo (USD)' : 'Porcentaje (%)'"
              type="number"
              min="0"
              step="0.01"
              variant="outlined"
              density="compact"
              hide-details
            />
          </VCol>
        </VRow>
      </VCard>
    </VCol>

    <!-- 2. Comisión recurrente escalonada -->
    <VCol cols="12">
      <VCard variant="outlined" class="pa-3">
        <div class="d-flex align-center justify-space-between mb-2">
          <div class="text-subtitle-2 font-weight-bold">
            2. Comisión recurrente escalonada por cartera activa
          </div>
          <VSwitch
            v-model="modelValue.recurring.enabled"
            :disabled="disabled"
            color="primary"
            density="compact"
            hide-details
            label="Activa"
          />
        </div>
        <template v-if="modelValue.recurring.enabled">
          <VRow dense class="mb-2">
            <VCol cols="12" sm="6">
              <VTextField
                v-model.number="modelValue.recurring.base_rate_percent"
                :disabled="disabled"
                label="Tasa base (%)"
                type="number"
                min="0"
                max="100"
                step="0.01"
                variant="outlined"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol cols="12" sm="6" class="d-flex align-center justify-end">
              <VBtn
                size="small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-plus"
                :disabled="disabled"
                @click="addTier"
              >
                Agregar tramo
              </VBtn>
            </VCol>
          </VRow>

          <VRow
            v-for="(tier, idx) in modelValue.recurring.tiers"
            :key="idx"
            dense
            align="center"
            class="mb-1"
          >
            <VCol cols="5">
              <VTextField
                v-model.number="tier.min_active_clients"
                :disabled="disabled"
                label="Desde X clientes activos"
                type="number"
                min="1"
                variant="outlined"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol cols="5">
              <VTextField
                v-model.number="tier.rate_percent"
                :disabled="disabled"
                label="Comisión (%)"
                type="number"
                min="0"
                max="100"
                step="0.01"
                variant="outlined"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol cols="2" class="d-flex justify-end">
              <VBtn
                icon="tabler-trash"
                variant="text"
                size="small"
                color="error"
                :disabled="disabled"
                @click="removeTier(idx)"
              />
            </VCol>
          </VRow>
        </template>
      </VCard>
    </VCol>

    <!-- 3. Escalera de bonos por hitos de cartera -->
    <VCol cols="12">
      <VCard variant="outlined" class="pa-3">
        <div class="d-flex flex-wrap align-center justify-space-between ga-2 mb-2">
          <div>
            <div class="text-subtitle-2 font-weight-bold">
              3. Escalera de bonos por farmacias activas
            </div>
            <div v-if="modelValue.milestones.enabled" class="text-caption text-medium-emphasis">
              Total acumulado en bonos: <strong>{{ formatUsd(totalMilestonesBonus) }} USD</strong>
            </div>
          </div>
          <div class="d-flex align-center ga-2">
            <VBtn
              v-if="modelValue.milestones.enabled"
              size="small"
              variant="tonal"
              color="primary"
              prepend-icon="tabler-plus"
              :disabled="disabled"
              @click="addMilestoneStep"
            >
              Agregar escalón
            </VBtn>
            <VSwitch
              v-model="modelValue.milestones.enabled"
              :disabled="disabled"
              color="primary"
              density="compact"
              hide-details
              label="Activo"
            />
          </div>
        </div>

        <template v-if="modelValue.milestones.enabled">
          <VRow
            v-for="(step, idx) in modelValue.milestones.steps"
            :key="idx"
            dense
            align="center"
            class="mb-1"
          >
            <VCol cols="5">
              <VTextField
                v-model.number="step.min_active_clients"
                :disabled="disabled"
                label="Al llegar a X activas"
                type="number"
                min="1"
                variant="outlined"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol cols="5">
              <VTextField
                v-model.number="step.bonus_usd"
                :disabled="disabled"
                label="Bono (USD)"
                type="number"
                min="0"
                step="0.01"
                prefix="$"
                variant="outlined"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol cols="2" class="d-flex justify-end">
              <VBtn
                icon="tabler-trash"
                variant="text"
                size="small"
                color="error"
                :disabled="disabled"
                @click="removeMilestoneStep(idx)"
              />
            </VCol>
          </VRow>
        </template>
      </VCard>
    </VCol>

    <!-- 4. Viáticos por día de ruta validado -->
    <VCol cols="12">
      <VCard variant="outlined" class="pa-3">
        <div class="d-flex align-center justify-space-between mb-2">
          <div class="text-subtitle-2 font-weight-bold">
            4. Viáticos por día de ruta validado
          </div>
          <VSwitch
            v-model="modelValue.per_diem.enabled"
            :disabled="disabled"
            color="primary"
            density="compact"
            hide-details
            label="Activo"
          />
        </div>
        <template v-if="modelValue.per_diem.enabled">
          <VRow dense class="mb-2">
            <VCol cols="12" sm="3">
              <VTextField
                v-model.number="modelValue.per_diem.daily_amount_usd"
                :disabled="disabled"
                label="Monto diario (USD)"
                type="number"
                min="0"
                step="0.01"
                prefix="$"
                variant="outlined"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol cols="12" sm="3">
              <VTextField
                v-model.number="modelValue.per_diem.min_validated_visits"
                :disabled="disabled"
                label="Mín. visitas/día"
                type="number"
                min="0"
                variant="outlined"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol cols="12" sm="3">
              <VTextField
                v-model.number="modelValue.per_diem.base_monthly_days_cap"
                :disabled="disabled"
                label="Tope inicial días/mes"
                type="number"
                min="0"
                variant="outlined"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol cols="12" sm="3">
              <VTextField
                v-model.number="modelValue.per_diem.min_active_clients_to_activate"
                :disabled="disabled"
                label="Cartera mínima"
                type="number"
                min="0"
                variant="outlined"
                density="compact"
                hide-details
              />
            </VCol>
          </VRow>

          <div class="d-flex align-center justify-space-between mb-1">
            <span class="text-caption font-weight-bold text-medium-emphasis">
              Topes mensuales por etapa (días/mes) — Inicial: {{ formatUsd((modelValue.per_diem.base_monthly_days_cap || 0) * (modelValue.per_diem.daily_amount_usd || 0)) }}/mes
            </span>
            <VBtn
              size="x-small"
              variant="tonal"
              color="primary"
              prepend-icon="tabler-plus"
              :disabled="disabled"
              @click="addCapTier"
            >
              Agregar etapa
            </VBtn>
          </div>

          <VRow
            v-for="(capTier, idx) in modelValue.per_diem.monthly_cap_tiers"
            :key="idx"
            dense
            align="center"
            class="mb-1"
          >
            <VCol cols="5">
              <VTextField
                v-model.number="capTier.min_active_clients"
                :disabled="disabled"
                label="Desde X activas"
                type="number"
                min="1"
                variant="outlined"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol cols="5">
              <VTextField
                v-model.number="capTier.max_days_per_month"
                :disabled="disabled"
                :label="`Máx. días/mes (${formatUsd((capTier.max_days_per_month || 0) * (modelValue.per_diem.daily_amount_usd || 0))})`"
                type="number"
                min="0"
                variant="outlined"
                density="compact"
                hide-details
              />
            </VCol>
            <VCol cols="2" class="d-flex justify-end">
              <VBtn
                icon="tabler-trash"
                variant="text"
                size="small"
                color="error"
                :disabled="disabled"
                @click="removeCapTier(idx)"
              />
            </VCol>
          </VRow>

          <VRow dense class="mt-2">
            <VCol cols="12">
              <VTextField
                v-model="modelValue.per_diem.activation_condition"
                :disabled="disabled"
                label="Condición de activación"
                placeholder="Ej. Mínimo 5 farmacias visitadas en el mismo día, con nombre, hora y foto/captura."
                variant="outlined"
                density="compact"
                hide-details
              />
            </VCol>
          </VRow>
        </template>
      </VCard>
    </VCol>
  </VRow>
</template>
