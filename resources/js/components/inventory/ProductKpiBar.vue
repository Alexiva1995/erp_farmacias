<script setup>
import { computed } from "vue";
import { useProductFormatting } from "@/composables/useProductFormatting";
import { useProductPermissions } from "@/composables/useProductPermissions";

const props = defineProps({
  kpis: {
    type: Object,
    default: () => ({
      active_skus: 0,
      out_of_stock: 0,
      expiring_soon: 0,
      low_reorder: 0,
      inventory_value: null,
    }),
  },
  loading: { type: Boolean, default: false },
  activeKey: { type: String, default: null },
});

const emit = defineEmits(["select"]);

const { showStock, showExpirations, formatPriceWithCurrency } = useProductFormatting();
const { canViewCost } = useProductPermissions();

const cards = computed(() => {
  const list = [
    {
      key: "active_skus",
      title: "SKUs Activos",
      value: props.kpis?.active_skus ?? 0,
      icon: "tabler-packages",
      color: "primary",
      clickable: true,
    },
    {
      key: "out_of_stock",
      title: "Agotados",
      value: props.kpis?.out_of_stock ?? 0,
      icon: "tabler-package-off",
      color: "error",
      clickable: true,
    },
  ];

  if (showExpirations.value) {
    list.push({
      key: "expiring_soon",
      title: "Por Vencer (<60d)",
      value: props.kpis?.expiring_soon ?? 0,
      icon: "tabler-calendar-exclamation",
      color: "warning",
      clickable: true,
    });
  }

  if (showStock.value) {
    list.push({
      key: "low_reorder",
      title: "Bajo Reorden",
      value: props.kpis?.low_reorder ?? 0,
      icon: "tabler-alert-circle",
      color: "info",
      clickable: true,
    });
  }

  if (canViewCost.value && props.kpis?.inventory_value !== null && props.kpis?.inventory_value !== undefined) {
    list.push({
      key: "inventory_value",
      title: "Valor Inventario",
      value: formatPriceWithCurrency(props.kpis.inventory_value),
      icon: "tabler-currency-dollar",
      color: "success",
      clickable: false,
    });
  }

  return list;
});
</script>

<template>
  <VRow dense class="mb-3">
    <VCol
      v-for="card in cards"
      :key="card.key"
      cols="6"
      sm="4"
      md
    >
      <VCard
        :variant="activeKey === card.key ? 'tonal' : 'flat'"
        :color="activeKey === card.key ? card.color : undefined"
        class="rounded-lg border shadow-sm pa-3 h-100 transition-all"
        :class="{ 'cursor-pointer': card.clickable }"
        @click="card.clickable && emit('select', card.key)"
      >
        <div class="d-flex align-center justify-space-between gap-2">
          <div class="d-flex flex-column">
            <span class="text-caption text-medium-emphasis font-weight-bold text-uppercase">
              {{ card.title }}
            </span>
            <VSkeletonLoader v-if="loading" type="text" width="60" class="mt-1" />
            <span v-else class="text-h6 font-weight-black text-high-emphasis mt-0.5">
              {{ card.value }}
            </span>
          </div>
          <VAvatar :color="card.color" variant="tonal" size="36" rounded="lg">
            <VIcon :icon="card.icon" size="20" />
          </VAvatar>
        </div>
      </VCard>
    </VCol>
  </VRow>
</template>
