<script setup>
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

const bonusModeOptions = [
  { title: 'Fijo por cada hito alcanzado', value: 'per_milestone' },
  { title: 'Acumulativo progresivo', value: 'cumulative' },
]

const addTier = () => {
  const tiers = Array.isArray(props.modelValue.recurring.tiers)
    ? [...props.modelValue.recurring.tiers]
    : []
  const lastMin = tiers.length ? Number(tiers[tiers.length - 1].min_active_clients || 0) : 10
  tiers.push({ min_active_clients: lastMin + 10, rate_percent: 20 })
  props.modelValue.recurring.tiers = tiers
  emit('update:modelValue', props.modelValue)
}

const removeTier = (index) => {
  props.modelValue.recurring.tiers.splice(index, 1)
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

    <!-- 3. Bonos escalonados por hitos -->
    <VCol cols="12">
      <VCard variant="outlined" class="pa-3">
        <div class="d-flex align-center justify-space-between mb-2">
          <div class="text-subtitle-2 font-weight-bold">
            3. Bonos escalonados por hitos de cartera
          </div>
          <VSwitch
            v-model="modelValue.milestones.enabled"
            :disabled="disabled"
            color="primary"
            density="compact"
            hide-details
            label="Activo"
          />
        </div>
        <VRow v-if="modelValue.milestones.enabled" dense>
          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="modelValue.milestones.every_n_active_clients"
              :disabled="disabled"
              label="Cada X clientes activos"
              type="number"
              min="1"
              variant="outlined"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="modelValue.milestones.bonus_usd"
              :disabled="disabled"
              label="Bono por hito (USD)"
              type="number"
              min="0"
              step="0.01"
              variant="outlined"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VSelect
              v-model="modelValue.milestones.bonus_mode"
              :items="bonusModeOptions"
              :disabled="disabled"
              label="Modalidad"
              variant="outlined"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VTextField
              v-model.number="modelValue.milestones.max_milestones"
              :disabled="disabled"
              label="Tope de hitos (opcional)"
              type="number"
              min="1"
              variant="outlined"
              density="compact"
              hide-details
              clearable
            />
          </VCol>
        </VRow>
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
        <VRow v-if="modelValue.per_diem.enabled" dense>
          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="modelValue.per_diem.daily_amount_usd"
              :disabled="disabled"
              label="Monto diario (USD)"
              type="number"
              min="0"
              step="0.01"
              variant="outlined"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="modelValue.per_diem.min_validated_visits"
              :disabled="disabled"
              label="Mínimo visitas/día"
              type="number"
              min="0"
              variant="outlined"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="modelValue.per_diem.min_active_clients_to_activate"
              :disabled="disabled"
              label="Cartera activa mínima"
              type="number"
              min="0"
              variant="outlined"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol cols="12">
            <VTextField
              v-model="modelValue.per_diem.activation_condition"
              :disabled="disabled"
              label="Condición de activación"
              placeholder="Ej. Visitas validadas con geolocalización y reporte del día"
              variant="outlined"
              density="compact"
              hide-details
            />
          </VCol>
        </VRow>
      </VCard>
    </VCol>
  </VRow>
</template>
