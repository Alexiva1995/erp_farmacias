<script setup>
// Filtros de Proveedores
import AppFilterBase from "@/components/AppFilterBase.vue";
import { computed } from "vue";
import { useBrandingStore } from "@/stores/useBrandingStore";

const brandingStore = useBrandingStore();

const props = defineProps({
  searchQuery: { type: String, default: "" },
  debtFilter: { type: [String, null], default: null },
  minScore: { type: [Number, String, null], default: null },
  type: { type: [String, null], default: null },
  businessType: { type: [String, null], default: "all" },
  loading: { type: Boolean, default: false },
  isMaster: { type: Boolean, default: false },
  isSyncingMaster: { type: Boolean, default: false },
  pendingStructureRequests: { type: Number, default: 0 },
  isDemoTenant: { type: Boolean, default: false },
  isSyncingDemo: { type: Boolean, default: false },
});

const emit = defineEmits([
  "update:searchQuery",
  "update:debtFilter",
  "update:minScore",
  "update:type",
  "update:businessType",
  "clear",
  "sort",
  "add-supplier",
  "open-master-catalog",
  "sync-tenants-to-master",
  "open-propagate-merge",
  "open-structure-requests",
  "sync-demo-master",
]);

const sortOptions = [
  { title: "Deuda mayor", icon: "tabler-arrow-up", key: "debt", order: "desc" },
  {
    title: "Deuda menor",
    icon: "tabler-arrow-down",
    key: "debt",
    order: "asc",
  },
  {
    title: "Más Calificación",
    icon: "tabler-plus",
    key: "latestScore.score",
    order: "desc",
  },
  {
    title: "Menos Calificación",
    icon: "tabler-minus",
    key: "latestScore.score",
    order: "asc",
  },
];

const debtOptions = [
  { title: "Todos", value: null },
  { title: "Con Deuda", value: "with_debt" },
  { title: "Sin Deuda", value: "no_debt" },
];

const scoreOptions = [
  { title: "Todas", value: null },
  { title: "4.0+ Estrellas", value: 80 },
  { title: "3.0+ Estrellas", value: 60 },
  { title: "2.0+ Estrellas", value: 40 },
];


const businessTypeOptions = [
  { title: "Todos los Negocios", value: "all" },
  { title: "Farmacias", value: "pharmacy" },
  { title: "Restaurantes", value: "restaurant" },
  { title: "Bodegones / Minimarkets", value: "minimarket" },
  { title: "Comida Rápida / Cafeterías", value: "fast_food" },
];

const isRestaurant = computed(() => brandingStore.isRestaurant);

const typeOptions = computed(() => [
  { title: "Todos los Proveedores", value: null },
  { title: isRestaurant.value ? "Insumos y Mercancía" : "Droguerías / Mercancía", value: "drogueria" },
  { title: "Gastos y Servicios", value: "externo" },
]);

const hasAdvancedFilters = computed(
  () => !!(props.debtFilter || props.minScore || props.type),
);
</script>

<template>
  <AppFilterBase
    :search="props.searchQuery"
    :has-advanced-filters="props.isMaster ? false : hasAdvancedFilters"
    :show-advanced="!props.isMaster"
    :show-sort="true"
    :sort-options="sortOptions"
    :show-add="true"
    :add-button-text="props.isMaster ? 'Añadir Droguería Master' : 'Añadir Proveedor'"
    search-placeholder="Buscar por ID, Nombre o RIF..."
    @update:search="emit('update:searchQuery', $event)"
    @clear="emit('clear')"
    @sort="(sortFilter) => emit('sort', sortFilter)"
    @add="emit('add-supplier', props.type || 'drogueria')"
    class="py-1"
  >
    <template #prepend-actions v-if="props.isDemoTenant && !props.isMaster">
      <VBtn
        icon
        color="primary"
        variant="tonal"
        size="38"
        rounded="circle"
        :loading="props.isSyncingDemo"
        :disabled="props.isSyncingDemo"
        @click="emit('sync-demo-master')"
      >
        <VIcon icon="tabler-database-import" />
        <VTooltip activator="parent" location="top">Actualizar Proveedores desde Master (Demo)</VTooltip>
      </VBtn>
    </template>

    <template #actions-extra v-if="props.isMaster">
      <!-- Filtro por Tipo de Negocio (exclusivo Modo Master) -->
      <div style="min-width: 200px;">
        <VSelect
          :model-value="props.businessType || 'all'"
          :items="businessTypeOptions"
          density="compact"
          hide-details
          variant="outlined"
          color="primary"
          prepend-inner-icon="tabler-building-store"
          @update:model-value="emit('update:businessType', $event)"
        />
      </div>

      <!-- Botón para sincronizar tenants al master (visible en modo Master) -->
      <VBtn
        icon
        color="primary"
        variant="elevated"
        size="38"
        class="rounded-circle shadow-sm"
        :loading="props.isSyncingMaster"
        :disabled="props.isSyncingMaster"
        @click="emit('sync-tenants-to-master')"
      >
        <VIcon icon="tabler-refresh" />
        <VTooltip activator="parent" location="top">Sincronizar Todos los Tenants al Master</VTooltip>
      </VBtn>

      <!-- Botón para reparar fusiones pendientes en tenants (visible en modo Master) -->
      <VBtn
        icon
        color="warning"
        variant="tonal"
        size="38"
        class="rounded-circle shadow-sm"
        @click="emit('open-propagate-merge')"
      >
        <VIcon icon="tabler-arrows-join-2" />
        <VTooltip activator="parent" location="top">Reparar Fusión de ID en Tenants</VTooltip>
      </VBtn>

      <!-- Botón para revisar solicitudes de actualización de plantillas Excel desde Tenants -->
      <VBadge
        :model-value="props.pendingStructureRequests > 0"
        :content="props.pendingStructureRequests"
        color="error"
        overlap
      >
        <VBtn
          icon
          color="info"
          variant="tonal"
          size="38"
          class="rounded-circle shadow-sm"
          @click="emit('open-structure-requests')"
        >
          <VIcon icon="tabler-git-pull-request" />
          <VTooltip activator="parent" location="top">Solicitudes de Plantilla Excel</VTooltip>
        </VBtn>
      </VBadge>
    </template>

    <template #advanced-filters v-if="!props.isMaster">
      <!-- Filtro de Tipo de Proveedor (Droguerías / Gastos) -->
      <VCol cols="12" sm="6" md="4">
        <VSelect
          :model-value="props.type"
          :items="typeOptions"
          placeholder="Tipo de Proveedor"
          density="compact"
          hide-details
          clearable
          prepend-inner-icon="tabler-building-warehouse"
          @update:model-value="emit('update:type', $event)"
        />
      </VCol>

      <!-- Filtro de Deuda -->
      <VCol cols="12" sm="6" md="4">
        <VSelect
          :model-value="props.debtFilter"
          :items="debtOptions"
          placeholder="Estado de Deuda"
          density="compact"
          hide-details
          clearable
          prepend-inner-icon="tabler-coin"
          @update:model-value="emit('update:debtFilter', $event)"
        />
      </VCol>

      <!-- Filtro de Calificación -->
      <VCol cols="12" sm="6" md="4">
        <VSelect
          :model-value="props.minScore"
          :items="scoreOptions"
          placeholder="Calificación Mínima"
          density="compact"
          hide-details
          clearable
          prepend-inner-icon="tabler-star"
          @update:model-value="emit('update:minScore', $event)"
        />
      </VCol>
    </template>
  </AppFilterBase>
</template>
