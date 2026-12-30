<script setup>
import { computed } from "vue";
import AppKpiCard from "@/components/AppKpiCard.vue";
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
      title: "SKUs activos",
      value: props.kpis?.active_skus ?? 0,
      icon: "tabler-packages",
      accentColor: "",
      clickable: true,
    },
    {
      key: "out_of_stock",
      title: "Agotados",
      value: props.kpis?.out_of_stock ?? 0,
      icon: "tabler-package-off",
      accentColor: Number(props.kpis?.out_of_stock ?? 0) > 0 ? "error" : "",
      clickable: true,
    },
  ];

  if (showExpirations.value) {
    list.push({
      key: "expiring_soon",
      title: "Por vencer (<60d)",
      value: props.kpis?.expiring_soon ?? 0,
      icon: "tabler-calendar-exclamation",
      accentColor: Number(props.kpis?.expiring_soon ?? 0) > 0 ? "warning" : "",
      clickable: true,
    });
  }

  if (showStock.value) {
    list.push({
      key: "low_reorder",
      title: "Bajo reorden",
      value: props.kpis?.low_reorder ?? 0,
      icon: "tabler-alert-circle",
      accentColor: Number(props.kpis?.low_reorder ?? 0) > 0 ? "warning" : "",
      clickable: true,
    });
  }

  if (canViewCost.value && props.kpis?.inventory_value !== null && props.kpis?.inventory_value !== undefined) {
    list.push({
      key: "inventory_value",
      title: "Valor de inventario",
      value: formatPriceWithCurrency(props.kpis.inventory_value),
      icon: "tabler-currency-dollar",
      accentColor: "success",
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
      <AppKpiCard
        :label="card.title"
        :value="card.value"
        :icon="card.icon"
        :accent-color="card.accentColor"
        :loading="loading"
        :clickable="card.clickable"
        :active="activeKey === card.key"
        compact
        @click="card.clickable && emit('select', card.key)"
      />
    </VCol>
  </VRow>
</template>
