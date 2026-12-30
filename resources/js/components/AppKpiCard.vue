<script setup>
import { computed } from 'vue'

const props = defineProps({
  label: {
    type: String,
    required: true,
  },
  value: {
    type: [String, Number],
    default: '—',
  },
  subtitle: {
    type: String,
    default: '',
  },
  unit: {
    type: String,
    default: '',
  },
  icon: {
    type: String,
    default: '',
  },
  accentColor: {
    type: String,
    default: '',
  },
  trendLabel: {
    type: String,
    default: '',
  },
  trendColor: {
    type: String,
    default: 'secondary',
  },
  loading: {
    type: Boolean,
    default: false,
  },
  clickable: {
    type: Boolean,
    default: false,
  },
  active: {
    type: Boolean,
    default: false,
  },
  compact: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['click'])

// Clases semánticas discretas para el acento del borde activo
const cardClasses = computed(() => [
  'app-kpi-card',
  'bg-surface',
  'rounded-lg',
  'h-100',
  props.compact ? 'pa-3' : 'pa-3 pa-sm-4',
  {
    'app-kpi-card--clickable': props.clickable,
    'app-kpi-card--active': props.active,
  },
])

const activeBorderStyle = computed(() => {
  if (!props.active) return undefined
  const colorToken = props.accentColor || 'primary'

  return {
    borderColor: `rgb(var(--v-theme-${colorToken}))`,
    boxShadow: `inset 0 0 0 1px rgba(var(--v-theme-${colorToken}), 0.35)`,
  }
})

const iconColor = computed(() => props.accentColor || 'primary')

const hasAccentIcon = computed(() => Boolean(props.icon && props.accentColor))
</script>

<template>
  <VCard
    variant="flat"
    elevation="0"
    :class="cardClasses"
    :style="activeBorderStyle"
    @click="clickable && emit('click')"
  >
    <div class="d-flex align-start justify-space-between gap-2 h-100">
      <div class="d-flex flex-column min-width-0 flex-grow-1">
        <span class="text-caption text-medium-emphasis font-weight-medium text-truncate">
          {{ label }}
        </span>

        <VSkeletonLoader
          v-if="loading"
          type="text"
          width="72"
          class="mt-1"
        />

        <div
          v-else
          class="d-flex align-baseline flex-wrap gap-1 mt-1"
        >
          <span
            class="app-kpi-value font-weight-bold text-high-emphasis"
            :class="compact ? 'text-subtitle-1' : 'text-h6'"
          >
            {{ value }}
          </span>
          <span
            v-if="unit"
            class="text-caption text-medium-emphasis app-kpi-unit"
          >
            {{ unit }}
          </span>
        </div>

        <div
          v-if="!loading && (subtitle || trendLabel || $slots.footer)"
          class="d-flex align-center flex-wrap gap-1 mt-1"
        >
          <VChip
            v-if="trendLabel"
            size="x-small"
            :variant="trendColor === 'neutral' ? 'flat' : 'tonal'"
            :color="trendColor === 'neutral' ? undefined : trendColor"
            class="font-weight-semibold px-1.5 app-kpi-trend"
            :class="{ 'app-kpi-trend--neutral': trendColor === 'neutral' }"
          >
            {{ trendLabel }}
          </VChip>
          <span
            v-if="subtitle"
            class="text-caption text-medium-emphasis text-truncate"
          >
            {{ subtitle }}
          </span>
          <slot name="footer" />
        </div>
      </div>

      <VAvatar
        v-if="icon"
        :color="hasAccentIcon ? iconColor : undefined"
        :variant="hasAccentIcon ? 'tonal' : 'flat'"
        :size="compact ? 30 : 34"
        rounded="lg"
        class="flex-shrink-0 app-kpi-icon"
      >
        <VIcon
          :icon="icon"
          :size="compact ? 16 : 18"
          :class="{ 'text-medium-emphasis': !hasAccentIcon }"
        />
      </VAvatar>
    </div>
  </VCard>
</template>

<style scoped>
.app-kpi-card {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 12px !important;
  transition: border-color 0.16s ease, background-color 0.16s ease;
}

.app-kpi-card--clickable {
  cursor: pointer;
}

.app-kpi-card--clickable:hover {
  border-color: rgba(var(--v-theme-primary), 0.45);
}

.app-kpi-value {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
  line-height: 1.25;
}

.app-kpi-unit {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.app-kpi-trend {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.app-kpi-trend--neutral {
  background-color: rgba(var(--v-theme-on-surface), 0.08);
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.app-kpi-icon {
  background-color: rgba(var(--v-border-color), 0.06);
}
</style>
