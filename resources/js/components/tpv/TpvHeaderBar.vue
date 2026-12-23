<script setup>
import TpvRestaurantOrders from "@/components/tpv/TpvRestaurantOrders.vue";
import TpvSportsReservations from "@/components/tpv/TpvSportsReservations.vue";

defineProps({
  isCurrencyChanging: Boolean,
  isLoadingInitialOrder: Boolean,
  isRestaurant: Boolean,
  isSportsRental: Boolean,
  pedidosList: Array,
  showQuotationsBar: Boolean,
  openQuotationsCount: {
    type: Number,
    default: 0,
  },
  activeQuotationId: {
    type: [Number, String],
    default: null,
  },
});

defineEmits([
  "selectPedido",
  "selectReservation",
  "handleNoShow",
  "openQuotationsModal",
  "reopenActiveQuotation",
]);
</script>

<template>
  <div>
    <!-- Barra rápida de precotizaciones recientes (disponible en modo precotización, híbrido o cuando están habilitadas) -->
    <div
      v-if="!isLoadingInitialOrder && showQuotationsBar"
      class="d-flex flex-wrap justify-space-between align-center gap-2 mb-3 pa-2 px-3 rounded-lg border"
    >
      <div class="d-flex align-center gap-2 flex-wrap">
        <VBtn
          color="primary"
          variant="tonal"
          size="small"
          prepend-icon="tabler-file-invoice"
          @click="$emit('openQuotationsModal')"
        >
          Precotizaciones (48h)
          <VChip
            v-if="openQuotationsCount > 0"
            size="x-small"
            color="warning"
            variant="flat"
            class="ms-2 font-weight-bold"
          >
            {{ openQuotationsCount }}
          </VChip>
        </VBtn>

        <VBtn
          variant="outlined"
          color="secondary"
          size="small"
          prepend-icon="tabler-plus"
          to="/tpv/quotation"
        >
          Crear Precotización
        </VBtn>
      </div>

      <div v-if="activeQuotationId" class="d-flex align-center gap-2">
        <VChip color="info" variant="tonal" size="small" class="font-weight-bold">
          Precotización #{{ activeQuotationId }} en caja
        </VChip>
        <VBtn
          variant="outlined"
          color="warning"
          size="small"
          prepend-icon="tabler-arrow-back-up"
          @click="$emit('reopenActiveQuotation')"
        >
          Devolver a abiertas
        </VBtn>
      </div>
    </div>

    <!-- Barra Superior de Acceso Rápido a Pedidos (Solo Restaurante) -->
    <div v-if="!isLoadingInitialOrder && isRestaurant" class="d-flex justify-space-between align-center mb-4 pa-2 bg-grey-lighten-4 rounded-lg border">
      <div class="d-flex align-center gap-2">
        <VIcon icon="tabler-tools-kitchen-2" color="primary" />
        <span class="text-subtitle-2 font-weight-black text-uppercase text-medium-emphasis">Modo Restaurante</span>
      </div>
    </div>

    <!-- Barra Superior de Acceso Rápido a Reservas (Solo Alquiler Deportivo) -->
    <div v-if="isSportsRental" class="d-flex justify-space-between align-center mb-4 pa-2 bg-grey-lighten-4 rounded-lg border">
      <div class="d-flex align-center gap-2">
        <VIcon icon="tabler-ball-football" color="primary" />
        <span class="text-subtitle-2 font-weight-black text-uppercase text-medium-emphasis">Reservaciones del Día (Alquiler Deportivo)</span>
      </div>
    </div>

    <!-- Listado de Pedidos Activos / Mesas en la parte superior (Restaurante) -->
    <TpvRestaurantOrders
      v-if="!isLoadingInitialOrder && isRestaurant"
      :pedidos-list="pedidosList || []"
      @select-pedido="$emit('selectPedido', $event)"
    />

    <!-- Listado de Reservaciones en la parte superior (Alquiler Deportivo) -->
    <TpvSportsReservations
      v-if="isSportsRental"
      :pedidos-list="pedidosList || []"
      @select-reservation="$emit('selectReservation', $event)"
      @no-show="$emit('handleNoShow', $event)"
    />
  </div>
</template>
