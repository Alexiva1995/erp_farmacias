<script setup>
// Filtros de facturas de ingresos (Stock/Inventory)
import AppFilterBase from "@/components/AppFilterBase.vue";
import { computed } from "vue";

const props = defineProps({
  searchQuery: String,
  selectedSupplier: [Number, String, null],
  startDate: [String, null],
  endDate: [String, null],
  suppliers: { type: Array, default: () => [] },
  loading: { type: Boolean, default: false },
  showAdd: { type: Boolean, default: true },
  showBulkDelete: { type: Boolean, default: false },
  showBulkOrder: { type: Boolean, default: false },
  isOrderingAll: { type: Boolean, default: false },
  showSyncAll: { type: Boolean, default: true },
  isSyncingAll: { type: Boolean, default: false },
  showAiImport: { type: Boolean, default: false },
  // Props heredados para compatibilidad
  showSyncDronena: { type: Boolean, default: false },
  isSyncingDronena: { type: Boolean, default: false },
  showSyncMafarta: { type: Boolean, default: false },
  isSyncingMafarta: { type: Boolean, default: false },
  showSyncCristmedicals: { type: Boolean, default: false },
  isSyncingCristmedicals: { type: Boolean, default: false },
  showSyncDromega: { type: Boolean, default: false },
  isSyncingDromega: { type: Boolean, default: false },
  showSyncDrosymca: { type: Boolean, default: false },
  isSyncingDrosymca: { type: Boolean, default: false },
  isDemoTenant: { type: Boolean, default: false },
  isSyncingDemo: { type: Boolean, default: false },
});

const emit = defineEmits([
  "update:searchQuery",
  "update:selectedSupplier",
  "update:startDate",
  "update:endDate",
  "clear",
  "create-invoice",
  "bulk-delete",
  "bulk-order",
  "sync-all",
  "ai-import",
  "sync-dronena",
  "sync-mafarta",
  "sync-cristmedicals",
  "sync-dromega",
  "sync-drosymca",
  "sync-demo-pending",
]);

const hasAdvancedFilters = computed(
  () => !!(props.selectedSupplier || props.startDate || props.endDate),
);
</script>

<template>
  <AppFilterBase
    :search="props.searchQuery"
    :has-advanced-filters="hasAdvancedFilters"
    :show-add="props.showAdd"
    add-button-text="Registrar Factura"
    search-placeholder="Buscar N° Factura, Control..."
    class="py-1"
    @update:search="emit('update:searchQuery', $event)"
    @clear="emit('clear')"
    @add="emit('create-invoice')"
  >
    <template #prepend-actions>
      <!-- Botón Pasar todas a ordenadas -->
      <VBtn
        v-if="props.showBulkOrder"
        color="success"
        variant="tonal"
        class="text-none font-weight-medium"
        :loading="props.isOrderingAll"
        prepend-icon="tabler-checks"
        @click="emit('bulk-order')"
      >
        Pasar a ordenadas
        <VTooltip activator="parent" location="top">Pasar todas las facturas de esta sección a ordenadas</VTooltip>
      </VBtn>

      <!-- Botón Sincronizar Facturas Pendientes (Solo Demo) -->
      <VBtn
        v-if="props.isDemoTenant"
        icon
        color="primary"
        variant="tonal"
        size="38"
        rounded="circle"
        :loading="props.isSyncingDemo"
        :disabled="props.isSyncingDemo"
        @click="emit('sync-demo-pending')"
      >
        <VIcon icon="tabler-database-import" />
        <VTooltip activator="parent" location="top">Actualizar Facturas Pendientes desde Farmacia BS (Demo)</VTooltip>
      </VBtn>

      <!-- Botón Cargar desde PDF / Foto con IA -->
      <VBtn
        v-if="props.showAiImport"
        color="secondary"
        variant="outlined"
        class="text-none font-weight-medium"
        prepend-icon="tabler-sparkles"
        @click="emit('ai-import')"
      >
        Cargar desde PDF / Foto (IA)
        <VTooltip activator="parent" location="top">Extraer encabezado y renglones automáticamente con IA</VTooltip>
      </VBtn>

      <!-- Botón Único Unificado para Todos los Bots / Scrapers -->
      <VBtn
        v-if="props.showSyncAll"
        icon
        color="primary"
        variant="tonal"
        size="38"
        rounded="circle"
        :loading="props.isSyncingAll"
        @click="emit('sync-all')"
      >
        <VIcon icon="tabler-robot" />
        <VTooltip activator="parent" location="top">Sincronizar Todos los Bots de Proveedores</VTooltip>
      </VBtn>

      <!-- Botones individuales (si se activan explícitamente) -->
      <VBtn
        v-if="props.showSyncDronena"
        icon
        color="info"
        variant="tonal"
        size="38"
        rounded="circle"
        :loading="props.isSyncingDronena"
        @click="emit('sync-dronena')"
      >
        <VIcon icon="tabler-refresh" />
        <VTooltip activator="parent" location="top">Sincronizar Dronena</VTooltip>
      </VBtn>

      <VBtn
        v-if="props.showSyncMafarta"
        icon
        color="warning"
        variant="tonal"
        size="38"
        rounded="circle"
        :loading="props.isSyncingMafarta"
        @click="emit('sync-mafarta')"
      >
        <VIcon icon="tabler-arrows-down-up" />
        <VTooltip activator="parent" location="top">Sincronizar Mafarta / Cobeca (SIC)</VTooltip>
      </VBtn>

      <VBtn
        v-if="props.showSyncCristmedicals"
        icon
        color="success"
        variant="tonal"
        size="38"
        rounded="circle"
        :loading="props.isSyncingCristmedicals"
        @click="emit('sync-cristmedicals')"
      >
        <VIcon icon="tabler-building-hospital" />
        <VTooltip activator="parent" location="top">Sincronizar Cristmedicals</VTooltip>
      </VBtn>

      <VBtn
        v-if="props.showSyncDromega"
        icon
        color="info"
        variant="tonal"
        size="38"
        rounded="circle"
        :loading="props.isSyncingDromega"
        @click="emit('sync-dromega')"
      >
        <VIcon icon="tabler-pill" />
        <VTooltip activator="parent" location="top">Sincronizar Droguería Mega (Dromega)</VTooltip>
      </VBtn>

      <VBtn
        v-if="props.showSyncDrosymca"
        icon
        color="primary"
        variant="tonal"
        size="38"
        rounded="circle"
        :loading="props.isSyncingDrosymca"
        @click="emit('sync-drosymca')"
      >
        <VIcon icon="tabler-building-store" />
        <VTooltip activator="parent" location="top">Sincronizar Drosymca</VTooltip>
      </VBtn>

      <VBtn
        v-if="props.showBulkDelete"
        icon
        color="error"
        variant="tonal"
        size="38"
        rounded="circle"
        @click="emit('bulk-delete')"
      >
        <VIcon icon="tabler-trash-x" />
        <VTooltip activator="parent" location="top">Eliminación Masiva por Fecha</VTooltip>
      </VBtn>
    </template>
    <template #advanced-filters>
      <!-- Proveedor -->
      <VCol cols="12" sm="4">
        <VAutocomplete
          :model-value="props.selectedSupplier"
          :items="props.suppliers"
          :loading="props.loading"
          placeholder="Proveedor"
          item-title="name"
          item-value="id"
          clearable
          variant="outlined"
          density="compact"
          @update:model-value="emit('update:selectedSupplier', $event)"
        />
      </VCol>

      <!-- Rango de Fechas -->
      <VCol cols="12" sm="4">
        <VTextField
          :model-value="props.startDate"
          label="Fecha Inicio"
          type="date"
          clearable
          variant="outlined"
          density="compact"
          @update:model-value="emit('update:startDate', $event)"
        />
      </VCol>
      <VCol cols="12" sm="4">
        <VTextField
          :model-value="props.endDate"
          label="Fecha Fin"
          type="date"
          clearable
          variant="outlined"
          density="compact"
          @update:model-value="emit('update:endDate', $event)"
        />
      </VCol>
    </template>
  </AppFilterBase>
</template>
