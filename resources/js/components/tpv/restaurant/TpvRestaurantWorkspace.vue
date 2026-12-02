<script setup>
import { computed, ref } from 'vue'
import { useDisplay } from 'vuetify'
import axios from '@/plugins/axios'
import { toast } from '@/plugins/sweetalert'
import { formatCurrency } from '@/utils/currencyFormatter'
import RestaurantMenuGrid from './RestaurantMenuGrid.vue'
import RestaurantTicketPanel from './RestaurantTicketPanel.vue'
import RestaurantFloorQuickDialog from './RestaurantFloorQuickDialog.vue'

const { smAndDown } = useDisplay()
const showMobileTicketDialog = ref(false)

const props = defineProps({
  dishes: { type: Array, default: () => [] },
  dishesLoading: { type: Boolean, default: false },
  dishCategories: { type: Array, default: () => [] },
  products: { type: Array, default: () => [] },
  productsLoading: { type: Boolean, default: false },
  isLoadingInitialOrder: { type: Boolean, default: false },
  hasOpenOrder: { type: Boolean, default: false },
  openOrderData: { type: Object, default: null },
  orderItems: { type: Array, default: () => [] },
  selectedClient: { type: Object, default: null },
  selectedDisplayCurrency: { type: String, default: 'USD' },
  exchangeRates: { type: Object, default: () => ({}) },
  totalProductsAmount: { type: Number, default: 0 },
  totalIvaAmount: { type: Number, default: 0 },
  totalOrderAmount: { type: Number, default: 0 },
  isFlashSubmitting: { type: Boolean, default: false },
})

const emit = defineEmits([
  'add-dish',
  'add-product',
  'search-products',
  'currency-changed',
  'update-quantity',
  'remove-item',
  'edit-dish-modifiers',
  'open-buys-modal',
  'flash-checkout',
  'reserver-order',
  'cancelar-order',
  'open-pedidos-modal',
  'start-quick-order',
  'edit-client',
  'assign-client',
  'refresh-order',
])

const showFloorModal = ref(false)
const kdsLoading = ref(false)
const preBillLoading = ref(false)
const splitLoading = ref(false)

const handleSendToKds = async () => {
  if (!props.openOrderData?.id) return
  kdsLoading.value = true
  try {
    await axios.post(`/kds/orders/${props.openOrderData.id}/send`)
    await emit('refresh-order')
    toast.success('Comanda enviada a cocina (KDS).')
  } catch (error) {
    toast.error(error.response?.data?.message || 'No se pudo enviar a cocina.')
  } finally {
    kdsLoading.value = false
  }
}

const handleGeneratePreBill = async () => {
  if (!props.openOrderData?.id) return
  preBillLoading.value = true
  try {
    await axios.post(`/orders/${props.openOrderData.id}/pre-bill`, { service_percentage: 0 })
    await emit('refresh-order')
    toast.success('Pre-cuenta generada exitosamente.')
  } catch (error) {
    toast.error(error.response?.data?.message || 'No se pudo generar la pre-cuenta.')
  } finally {
    preBillLoading.value = false
  }
}

const totalItemsCount = computed(() => {
  return (props.orderItems || []).reduce((acc, item) => acc + (Number(item.selectedQuantity) || 0), 0)
})

const handleSplitCheck = async (parts) => {
  if (!props.openOrderData?.id) return
  splitLoading.value = true
  try {
    const { data } = await axios.post(`/orders/${props.openOrderData.id}/split`, {
      type: 'equal',
      parts,
    })
    await emit('refresh-order')
    toast.success(data.message || 'Cuenta dividida exitosamente.')
  } catch (error) {
    toast.error(error.response?.data?.message || 'No se pudo dividir la cuenta.')
  } finally {
    splitLoading.value = false
  }
}
</script>

<template>
  <div :class="{ 'pb-16': smAndDown }">
    <VRow>
      <VCol cols="12" md="7" lg="8">
        <RestaurantMenuGrid
          :dishes="dishes"
          :dishes-loading="dishesLoading"
          :dish-categories="dishCategories"
          :products="products"
          :products-loading="productsLoading"
          :selected-display-currency="selectedDisplayCurrency"
          :exchange-rates="exchangeRates"
          :order-items="orderItems"
          :is-mobile="smAndDown"
          @add-dish="(payload) => emit('add-dish', payload)"
          @add-product="(payload) => emit('add-product', payload)"
          @search-products="(q) => emit('search-products', q)"
        />
      </VCol>

      <VCol v-if="!smAndDown" cols="12" md="5" lg="4">
        <RestaurantTicketPanel
          :is-loading-initial-order="isLoadingInitialOrder"
          :has-open-order="hasOpenOrder"
          :open-order-data="openOrderData"
          :order-items="orderItems"
          :selected-client="selectedClient"
          :selected-display-currency="selectedDisplayCurrency"
          :total-products-amount="totalProductsAmount"
          :total-iva-amount="totalIvaAmount"
          :total-order-amount="totalOrderAmount"
          :kds-loading="kdsLoading"
          :pre-bill-loading="preBillLoading"
          :split-loading="splitLoading"
          :is-flash-submitting="isFlashSubmitting"
          @currency-changed="(c) => emit('currency-changed', c)"
          @update-quantity="(p) => emit('update-quantity', p)"
          @remove-item="(item) => emit('remove-item', item)"
          @edit-dish-modifiers="(item) => emit('edit-dish-modifiers', item)"
          @open-buys-modal="emit('open-buys-modal')"
          @flash-checkout="(payload) => emit('flash-checkout', payload)"
          @reserver-order="emit('reserver-order')"
          @cancelar-order="emit('cancelar-order')"
          @open-pedidos-modal="emit('open-pedidos-modal')"
          @open-floor-modal="showFloorModal = true"
          @start-quick-order="emit('start-quick-order')"
          @edit-client="(c) => emit('edit-client', c)"
          @assign-client="(id) => emit('assign-client', id)"
          @send-to-kds="handleSendToKds"
          @generate-pre-bill="handleGeneratePreBill"
          @split-check="handleSplitCheck"
        />
      </VCol>
    </VRow>

    <!-- Barra inferior fija en móvil para abrir la comanda o cobrar directo -->
    <VSheet
      v-if="smAndDown"
      elevation="8"
      border="t"
      class="position-fixed bottom-0 left-0 right-0 pa-2 bg-surface d-flex align-center gap-2"
      style="z-index: 1005;"
    >
      <VBtn
        color="primary"
        variant="flat"
        height="46"
        class="flex-grow-1 font-weight-bold justify-space-between px-3"
        @click="showMobileTicketDialog = true"
      >
        <div class="d-flex align-center gap-2">
          <VIcon icon="tabler-receipt" size="20" />
          <span>Comanda ({{ totalItemsCount }})</span>
        </div>
        <span class="font-weight-black">
          {{ formatCurrency(totalOrderAmount, selectedDisplayCurrency) }}
        </span>
      </VBtn>

      <VBtn
        v-if="hasOpenOrder && totalItemsCount > 0"
        color="success"
        variant="flat"
        height="46"
        prepend-icon="tabler-cash"
        class="font-weight-bold px-4"
        :disabled="isFlashSubmitting"
        @click="emit('open-buys-modal')"
      >
        Cobrar
      </VBtn>
    </VSheet>

    <!-- Comanda en pantalla completa para móvil -->
    <VDialog
      v-if="smAndDown"
      v-model="showMobileTicketDialog"
      fullscreen
      transition="dialog-bottom-transition"
    >
      <RestaurantTicketPanel
        :is-loading-initial-order="isLoadingInitialOrder"
        :has-open-order="hasOpenOrder"
        :open-order-data="openOrderData"
        :order-items="orderItems"
        :selected-client="selectedClient"
        :selected-display-currency="selectedDisplayCurrency"
        :total-products-amount="totalProductsAmount"
        :total-iva-amount="totalIvaAmount"
        :total-order-amount="totalOrderAmount"
        :kds-loading="kdsLoading"
        :pre-bill-loading="preBillLoading"
        :split-loading="splitLoading"
        :is-flash-submitting="isFlashSubmitting"
        :is-mobile="true"
        :show-close-button="true"
        @close="showMobileTicketDialog = false"
        @currency-changed="(c) => emit('currency-changed', c)"
        @update-quantity="(p) => emit('update-quantity', p)"
        @remove-item="(item) => emit('remove-item', item)"
        @edit-dish-modifiers="(item) => emit('edit-dish-modifiers', item)"
        @open-buys-modal="showMobileTicketDialog = false; emit('open-buys-modal')"
        @flash-checkout="(payload) => { showMobileTicketDialog = false; emit('flash-checkout', payload); }"
        @reserver-order="showMobileTicketDialog = false; emit('reserver-order')"
        @cancelar-order="showMobileTicketDialog = false; emit('cancelar-order')"
        @open-pedidos-modal="showMobileTicketDialog = false; emit('open-pedidos-modal')"
        @open-floor-modal="showMobileTicketDialog = false; showFloorModal = true"
        @start-quick-order="emit('start-quick-order')"
        @edit-client="(c) => emit('edit-client', c)"
        @assign-client="(id) => emit('assign-client', id)"
        @send-to-kds="handleSendToKds"
        @generate-pre-bill="handleGeneratePreBill"
        @split-check="handleSplitCheck"
      />
    </VDialog>

    <RestaurantFloorQuickDialog
      v-model="showFloorModal"
      @order-selected="emit('refresh-order')"
    />
  </div>
</template>
