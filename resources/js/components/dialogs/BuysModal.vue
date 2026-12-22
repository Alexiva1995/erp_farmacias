<script setup>
import { ref, computed, watch } from "vue";
import { useBrandingStore } from "@/stores/useBrandingStore";
import CheckoutPaymentMethods from "@/components/dialogs/checkout/CheckoutPaymentMethods.vue";
import CheckoutReceipt from "@/components/dialogs/checkout/CheckoutReceipt.vue";
import CheckoutSummary from "@/components/dialogs/checkout/CheckoutSummary.vue";

import { useTpvCheckoutCalculations } from "@/composables/useTpvCheckoutCalculations";
import { useTpvCheckoutManager } from "@/composables/useTpvCheckoutManager";
import { useTpvCheckoutUI } from "@/composables/useTpvCheckoutUI";

const brandingStore = useBrandingStore();

const props = defineProps({
  isDialogVisible: { type: Boolean, required: true },
  orderData: { type: Object, default: () => ({}) },
  totalAmount: { type: Number, default: 0 },
  selectedCurrency: { type: String, default: "COP" },
  orderProducts: { type: Array, default: () => [] },
  selectedDisplayCurrency: { type: String, default: "COP" },
  companyDiscountTotal: { type: Number, default: 0 },
  selectedDiscountType: { type: String, default: null },
  doctorDiscountTotal: { type: Number, default: 0 },
  recipeDiscountTotal: { type: Number, default: 0 },
  expirationDiscountTotal: { type: Number, default: 0 },
  activeDoctorOffers: { type: Array, default: () => [] },
  prescriptionDiscountPercentage: { type: Number, default: 0 },
  activeCompanyOffers: { type: Array, default: () => [] },
  globalDiscount: { type: Object, default: () => null },
  isSpecialTaxpayer: { type: Boolean, default: false },
  isExternalLoading: { type: Boolean, default: false },
  foreignOrdersCount: { type: Number, default: 0 },
  allForeignSalesSpe: { type: Boolean, default: false },
  isOffline: { type: Boolean, default: false },
  skipFiscal: { type: Boolean, default: false },
});

const emit = defineEmits([
  "update:isDialogVisible",
  "purchase-completed",
  "modal-closed",
  "printTicke-completed",
  "print-fiscal",
  "finish-and-reload",
]);

const dialogVisible = computed({
  get: () => props.isDialogVisible,
  set: (val) => emit("update:isDialogVisible", val),
});

const currentProgress = ref(0);
const selectedCurrencyTab = ref(props.selectedCurrency || "COP");
const payments = ref([]);

watch(
  () => props.isDialogVisible,
  (isVisible) => {
    if (isVisible) {
      currentProgress.value = 0;
      selectedCurrencyTab.value = props.selectedCurrency || "COP";
      payments.value = [
        {
          method: null,
          amount: null,
          reference: null,
          currency: props.selectedCurrency || "COP",
          debounceTimeout: null,
          inputAmount: null,
          _isEditing: false,
          _isInputActive: false,
          _isReferenceActive: false,
          _referenceError: false,
          _amountConfirmed: false,
          _amountError: false,
        },
      ];
    }
  },
  { immediate: true }
);

watch(
  payments,
  (newPayments) => {
    newPayments.forEach((p) => {
      if (
        p.reference &&
        p.currency === "BS" &&
        ["debit_card", "credit_card", "card"].includes(p.method)
      ) {
        const cleanRef = p.reference.toString().trim();
        if (cleanRef) {
          localStorage.setItem("tpv_last_card_reference_bs", cleanRef);
        }
      }
    });
  },
  { deep: true },
);

// 1. Módulo de Cálculos
const {
  exchangeRates,
  ratesLoaded,
  isCredit,
  isCashMethod,
  requiresReference,
  appliesSpecialTax,
  specialTaxAmount,
  getEffectiveRate,
  roundedTotalAmountToPay,
  remainingAmount,
  getConvertedRemainingAmount,
  changeAmount,
  changeAmountInCop,
  changeAmountInUsd,
  changeAmountInBs,
  showChangeAmount,
  changeCurrencyMode,
  mixedChangeTargetCurrency,
  customChangeUsdDelivered,
  effectiveChangeDeliveredUsd,
  effectiveChangeDeliveredBs,
  effectiveChangeDeliveredCop,
  setChangeCurrencyMode,
  setMixedChangeTargetCurrency,
  setCustomChangeUsdDelivered,
  manualChangeUsd,
  manualChangeCop,
  manualChangeBs,
  manualChangeTotalInUsd,
  manualChangeSurplusUsd,
  manualChangeExceedsTotal,
  setManualChangeUsd,
  setManualChangeCop,
  setManualChangeBs,
  fillManualChangeRemaining,
} = useTpvCheckoutCalculations(props, payments, brandingStore);

// 2. Módulo UI
const {
  currencies,
  paymentMethodsByCurrency,
  continueButtonText,
  getPaymentMethodLabel,
  getPaymentMethodIcon,
  isPaymentMethodActive,
  isPaymentMethodAdded,
  isLastPaymentAdded,
  getAvailableMethodsForCurrency,
  hasMissingReferences,
} = useTpvCheckoutUI({
  props,
  payments,
  brandingStore,
  selectedCurrencyTab,
  currentProgress,
  requiresReference,
});

// 3. Módulo Gestor de Proceso y Finalización
const {
  issubmitting,
  receiptOrderData,
  receiptOrderProducts,
  receiptPayments,
  getProductPrice,
  selectPaymentMethod,
  selectQuickCash,
  confirmPaymentComplete,
  handleCompletePurchase,
} = useTpvCheckoutManager({
  props,
  emit,
  payments,
  remainingAmount,
  getConvertedRemainingAmount,
  getEffectiveRate,
  isCashMethod,
  requiresReference,
  hasMissingReferences,
  appliesSpecialTax,
  specialTaxAmount,
  roundedTotalAmountToPay,
  changeAmount,
  changeAmountInCop,
  changeAmountInUsd,
  changeAmountInBs,
  exchangeRates,
  currentProgress,
  brandingStore,
  changeCurrencyMode,
  mixedChangeTargetCurrency,
  effectiveChangeDeliveredUsd,
  effectiveChangeDeliveredBs,
  effectiveChangeDeliveredCop,
  manualChangeUsd,
  manualChangeCop,
  manualChangeBs,
  manualChangeSurplusUsd,
  manualChangeExceedsTotal,
});

const closeModal = () => {
  dialogVisible.value = false;
  emit("modal-closed");
};

const handleCancelAfterTicket = () => {
  closeModal();
  emit("finish-and-reload");
};

const handlePrintTicket = () => {
  emit("printTicke-completed", receiptOrderData.value || props.orderData);
};

const editPaymentAmount = (payment) => {
  payment._isInputActive = true;
  payment.inputAmount = payment.amount ? payment.amount.toString() : "";
  payment._previousAmount = payment.amount;
  payment._amountConfirmed = false;
  payment._isReferenceActive = requiresReference(payment.method, payment.currency);
  payment._referenceError = false;
  payment._amountError = false;

  nextTick(() => {
    const paymentIndex = payments.value.indexOf(payment);
    const input = document.querySelector(`.payment-input[data-payment-index="${paymentIndex}"]`);
    if (input) {
      input.focus();
      input.select();
    }
  });
};

const removePaymentFromSummary = (paymentIndex) => {
  if (paymentIndex < 0 || paymentIndex >= payments.value.length) return;
  const payment = payments.value[paymentIndex];
  if (!payment) return;
  if (payment.debounceTimeout) clearTimeout(payment.debounceTimeout);
  payments.value.splice(paymentIndex, 1);
};

const handlePaymentEnter = (event, payment) => {
  event.preventDefault();
  confirmPaymentComplete(payment);
};

const hasCreditPayment = computed(() => {
  return Array.isArray(payments.value) && payments.value.some((p) => isCredit(p.method));
});

const totalSPESavings = computed(() => {
  return (props.prescriptionDiscountPercentage || 0) * props.totalAmount;
});

const activeDiscountDisplay = computed(() => {
  const type = props.selectedDiscountType;
  const currency = props.selectedCurrency;
  const config = {
    Empresa: {
      label: "Descuento Empresa",
      amount: props.companyDiscountTotal,
      formatted: formatCurrency(props.companyDiscountTotal, currency),
    },
    Medico: {
      label: "Descuento Médico",
      amount: props.doctorDiscountTotal,
      formatted: formatCurrency(props.doctorDiscountTotal, currency),
    },
    Recipe: {
      label: "Descuento Recipe",
      amount: props.recipeDiscountTotal,
      formatted: formatCurrency(props.recipeDiscountTotal, currency),
    },
  };
  const current = config[type];
  return current && current.amount > 0 ? current : null;
});
</script>

<template>
  <VDialog
    v-model="dialogVisible"
    :fullscreen="$vuetify.display.xs"
    max-width="1050"
    transition="dialog-bottom-transition"
    class="buys-modal-dialog"
    scrollable
    :z-index="20000"
    style="z-index: 20000 !important;"
  >
    <VCard class="rounded-xl glass-card elevation-4 max-h-90vh overflow-hidden d-flex flex-column">
      <VCardTitle class="d-flex align-center pa-4 border-b bg-surface">
        <div class="d-flex align-center">
          <VIcon icon="tabler-shopping-cart-check" color="primary" class="me-2" size="24" />
          <span class="text-h6 font-weight-bold letter-spacing-1 text-high-emphasis">Finalizar Compra</span>
        </div>
        <VSpacer />
        <VBtn
          icon
          variant="text"
          @click="currentProgress === 0 ? closeModal() : handleCancelAfterTicket()"
        >
          <VIcon>tabler-x</VIcon>
        </VBtn>
      </VCardTitle>
      <VDivider />
      <VCardText v-if="currentProgress === 0" class="pa-0 bg-light-grey">
        <div v-if="!ratesLoaded" class="pa-10 text-center">
          <VProgressCircular indeterminate color="primary" size="48" />
          <div class="mt-3 text-subtitle-2 font-weight-bold uppercase letter-spacing-1">Cargando Tasas...</div>
        </div>
        
        <VRow v-else no-gutters class="modal-content-row">
          <!-- Columna Izquierda: Métodos de Pago (60%) -->
          <VCol cols="12" md="7" lg="7" class="pa-4 border-e overflow-y-auto modal-scroll-col">
            <div class="pe-md-2">
              <CheckoutPaymentMethods 
                v-model:selectedCurrencyTab="selectedCurrencyTab"
                :currencies="['USD', 'COP', 'BS']"
                :payment-methods-by-currency="paymentMethodsByCurrency"
                :remaining-amount="remainingAmount"
                :get-converted-remaining-amount="getConvertedRemainingAmount"
                :is-payment-method-active="isPaymentMethodActive"
                :is-payment-method-added="isPaymentMethodAdded"
                :get-payment-method-icon="getPaymentMethodIcon"
                :get-available-methods-for-currency="getAvailableMethodsForCurrency"
                @select-payment-method="selectPaymentMethod"
                @select-quick-cash="selectQuickCash"
              />
            </div>
          </VCol>

          <!-- Columna Derecha: Resumen de Cobro y Devolución (40%) -->
          <VCol cols="12" md="5" lg="5" class="pa-4 bg-surface overflow-y-auto modal-scroll-col d-flex flex-column">
            <div class="ps-md-2">
              <CheckoutSummary 
                :selected-currency="selectedCurrency"
                :selected-currency-tab="selectedCurrencyTab"
                :active-discount-display="activeDiscountDisplay"
                :expiration-discount-total="expirationDiscountTotal"
                :applies-special-tax="appliesSpecialTax"
                :special-tax-amount="specialTaxAmount"
                :rounded-total-amount-to-pay="roundedTotalAmountToPay"
                :payments="payments"
                :remaining-amount="remainingAmount"
                :show-change-amount="showChangeAmount"
                :change-amount="changeAmount"
                :change-amount-in-cop="changeAmountInCop"
                :change-amount-in-usd="changeAmountInUsd"
                :change-amount-in-bs="changeAmountInBs"
                :enable-custom-change-currency="brandingStore?.settings?.enable_custom_change_currency"
                :enable-manual-change-entry="brandingStore?.settings?.enable_manual_change_entry"
                :manual-change-usd="manualChangeUsd"
                :manual-change-cop="manualChangeCop"
                :manual-change-bs="manualChangeBs"
                :manual-change-total-in-usd="manualChangeTotalInUsd"
                :manual-change-surplus-usd="manualChangeSurplusUsd"
                :manual-change-exceeds-total="manualChangeExceedsTotal"
                :change-currency-mode="changeCurrencyMode"
                :mixed-change-target-currency="mixedChangeTargetCurrency"
                :custom-change-usd-delivered="customChangeUsdDelivered"
                :effective-change-delivered-usd="effectiveChangeDeliveredUsd"
                :effective-change-delivered-bs="effectiveChangeDeliveredBs"
                :effective-change-delivered-cop="effectiveChangeDeliveredCop"
                :get-converted-remaining-amount="getConvertedRemainingAmount"
                :get-payment-method-label="getPaymentMethodLabel"
                :edit-payment-amount="editPaymentAmount"
                :remove-payment-from-summary="removePaymentFromSummary"
                :is-last-payment-added="isLastPaymentAdded"
                :handle-payment-enter="handlePaymentEnter"
                :confirm-payment-complete="confirmPaymentComplete"
                :continue-button-text="continueButtonText"
                :issubmitting="issubmitting"
                :is-external-loading="isExternalLoading"
                :has-missing-references="hasMissingReferences"
                :order-data="orderData"
                @complete-purchase="handleCompletePurchase"
                @close-modal="closeModal"
                @confirm-payment="confirmPaymentComplete"
                @handle-payment-enter="handlePaymentEnter"
                @remove-payment="removePaymentFromSummary"
                @update:change-currency-mode="setChangeCurrencyMode"
                @update:mixed-change-target-currency="setMixedChangeTargetCurrency"
                @update:custom-change-usd-delivered="setCustomChangeUsdDelivered"
                @update:manual-change-usd="setManualChangeUsd"
                @update:manual-change-cop="setManualChangeCop"
                @update:manual-change-bs="setManualChangeBs"
                @fill-manual-change-remaining="fillManualChangeRemaining"
              />
            </div>
          </VCol>
        </VRow>
      </VCardText>

      <!-- Ticket Final -->
      <VCardText v-else class="pa-0">
        <CheckoutReceipt 
          :exchange-rates="exchangeRates"
          :order-data="receiptOrderData || orderData"
          :order-products="receiptOrderProducts.length > 0 ? receiptOrderProducts : orderProducts"
          :selected-currency="selectedCurrency"
          :get-payment-method-label="getPaymentMethodLabel"
          :payments="receiptPayments.length > 0 ? receiptPayments : payments"
          :get-product-price="getProductPrice"
          :active-discount-display="activeDiscountDisplay"
          :expiration-discount-total="expirationDiscountTotal"
          :applies-special-tax="appliesSpecialTax"
          :special-tax-amount="specialTaxAmount"
          :rounded-total-amount-to-pay="roundedTotalAmountToPay"
          :total-s-p-e-savings="totalSPESavings"
          :has-credit-payment="hasCreditPayment"
          :show-change-amount="showChangeAmount"
          :change-amount="changeAmount"
          :change-amount-in-cop="changeAmountInCop"
          @print="handlePrintTicket"
          @print-fiscal="(order) => emit('print-fiscal', order || orderData)"
          @cancel="handleCancelAfterTicket"
        />
      </VCardText>
    </VCard>
  </VDialog>
</template>

<style scoped>
.glass-card {
  backdrop-filter: blur(10px);
  background: rgba(var(--v-theme-surface), 0.8) !important;
}

.letter-spacing-1 {
  letter-spacing: 1px !important;
}

.uppercase {
  text-transform: uppercase;
}

.max-h-90vh {
  max-height: 90vh !important;
}

.modal-content-row {
  max-height: calc(90vh - 70px);
}

.modal-scroll-col {
  max-height: calc(90vh - 70px);
}
</style>
