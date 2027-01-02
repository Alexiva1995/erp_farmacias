<script setup>
import { formatCurrency } from "@/utils/currencyFormatter";

import { computed } from 'vue';

const calculateInstallmentDates = (installmentsCount = 3) => {
  const dates = [];
  const now = new Date();
  for (let i = 1; i <= installmentsCount; i++) {
    const d = new Date(now);
    d.setDate(d.getDate() + (i * 14));
    const day = String(d.getDate()).padStart(2, '0');
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const year = d.getFullYear();
    dates.push(`${day}/${month}/${year}`);
  }
  return dates;
};

const setCasheaPresetPercentage = (payment, pct) => {
  const totalBs = props.getConvertedRemainingAmount ? props.getConvertedRemainingAmount('BS') : (payment.amount || 0);
  const currentTotal = totalBs + (parseFloat(payment.amount) || 0);
  const baseTotal = currentTotal > 0 ? currentTotal : (payment.amount || 0);
  
  const initialFraction = pct / 100;
  const initialAmount = Math.round(baseTotal * initialFraction * 100) / 100;
  const financedAmount = Math.max(0, Math.round((baseTotal - initialAmount) * 100) / 100);

  payment.initial_percentage = pct;
  payment.initial_amount_bs = initialAmount;
  payment.inputAmount = financedAmount.toString();
  payment.amount = financedAmount;
};



const props = defineProps({
  selectedCurrency: String,
  selectedCurrencyTab: String,
  activeDiscountDisplay: Object,
  expirationDiscountTotal: Number,
  appliesSpecialTax: Boolean,
  specialTaxAmount: Number,
  roundedTotalAmountToPay: Number,
  payments: Array,
  remainingAmount: Number,
  showChangeAmount: Boolean,
  changeAmount: Number,
  changeAmountInCop: Number,
  changeAmountInUsd: { type: Number, default: 0 },
  changeAmountInBs: { type: Number, default: 0 },
  enableCustomChangeCurrency: { type: Boolean, default: false },
  enableManualChangeEntry: { type: Boolean, default: false },
  manualChangeUsd: { type: [Number, String], default: 0 },
  manualChangeCop: { type: [Number, String], default: 0 },
  manualChangeBs: { type: [Number, String], default: 0 },
  manualChangeTotalInUsd: { type: Number, default: 0 },
  manualChangeSurplusUsd: { type: Number, default: 0 },
  manualChangeExceedsTotal: { type: Boolean, default: false },
  changeCurrencyMode: { type: String, default: 'COP' },
  mixedChangeTargetCurrency: { type: String, default: 'COP' },
  customChangeUsdDelivered: { type: [Number, String], default: 0 },
  effectiveChangeDeliveredUsd: { type: Number, default: 0 },
  effectiveChangeDeliveredBs: { type: Number, default: 0 },
  effectiveChangeDeliveredCop: { type: Number, default: 0 },
  getConvertedRemainingAmount: Function,
  getPaymentMethodLabel: Function,
  editPaymentAmount: Function,
  removePaymentFromSummary: Function,
  isLastPaymentAdded: Function,
  handlePaymentEnter: Function,
  confirmPaymentComplete: Function,
  continueButtonText: String,
  issubmitting: Boolean,
  isExternalLoading: Boolean,
  hasMissingReferences: Function,
  orderData: Object,
  allowPartialPayment: { type: Boolean, default: false },
});

const hasAnyValidPayment = computed(() => {
  return (props.payments || []).some((p) => p.method && Number(p.amount) > 0);
});

const summaryClientLabel = computed(() => {
  const client = props.orderData?.client;
  if (!client) return null;
  const fullName = `${client.name || ""} ${client.last_name || ""}`.trim();
  const doc = [client.identification_type, client.identification].filter(Boolean).join("");
  if (!fullName && !doc) return null;
  return doc ? `${fullName} (${doc})` : fullName;
});

const emit = defineEmits([
  "complete-purchase",
  "close-modal",
  "confirm-payment",
  "handle-payment-enter",
  "remove-payment",
  "update:change-currency-mode",
  "update:mixed-change-target-currency",
  "update:custom-change-usd-delivered",
  "update:manual-change-usd",
  "update:manual-change-cop",
  "update:manual-change-bs",
  "fill-manual-change-remaining",
]);
</script>

<template>
  <div class="sticky-summary">
    <VCard variant="flat" border class="rounded-xl glass-card highlight-border mb-3">
      <VCardText class="pa-4 d-flex flex-column gap-3">

        <!-- BLOQUE 1: Detalle del Cobro -->
        <div class="summary-section">
          <div class="text-caption font-weight-bold uppercase letter-spacing-1 text-primary mb-3 d-flex align-center gap-1">
            <VIcon icon="tabler-receipt" size="16" />
            <span>Detalle del Cobro</span>
          </div>

          <div
            v-if="summaryClientLabel"
            class="d-flex align-center gap-2 px-3 py-2 mb-3 rounded-lg bg-primary-lighten-5 border text-caption font-weight-bold text-high-emphasis"
          >
            <VIcon icon="tabler-user-check" size="16" color="primary" />
            <span class="text-truncate">{{ summaryClientLabel }}</span>
          </div>

          <!-- Descuentos y metadatos secundarios -->
          <div v-if="activeDiscountDisplay" class="d-flex justify-space-between align-center mb-1.5">
            <span class="text-caption text-medium-emphasis">{{ activeDiscountDisplay.label }}:</span>
            <span class="text-caption font-weight-bold text-error">- {{ activeDiscountDisplay.formatted }}</span>
          </div>

          <div v-if="expirationDiscountTotal > 0" class="d-flex justify-space-between align-center mb-1.5">
            <span class="text-caption text-medium-emphasis">Desc. Vencimiento (Incluido):</span>
            <span class="text-caption font-weight-bold text-error">- {{ formatCurrency(expirationDiscountTotal, selectedCurrency) }}</span>
          </div>

          <div v-if="appliesSpecialTax" class="d-flex justify-space-between align-center mb-1.5">
            <span class="text-caption text-medium-emphasis">Recargo SPE (3%):</span>
            <span class="text-caption font-weight-bold">{{ formatCurrency(specialTaxAmount, selectedCurrency) }}</span>
          </div>

          <!-- Total Compra -->
          <div class="d-flex justify-space-between align-center py-2 px-3 rounded-lg bg-grey-lighten-4 mb-3 border">
            <span class="text-body-1 font-weight-bold text-high-emphasis">Total Compra:</span>
            <span class="text-h6 font-weight-bold text-primary">{{ formatCurrency(roundedTotalAmountToPay, selectedCurrency) }}</span>
          </div>

          <!-- Lista de Pagos Agregados -->
          <div v-if="payments.filter(p => p.method).length > 0" class="added-payments-list d-flex flex-column gap-2 mb-2">
            <div
              v-for="(payment, idx) in payments.filter(p => p.method)"
              :key="idx"
              class="pa-1 rounded-lg border bg-surface d-flex flex-column payment-card-item"
            >
              <!-- Fila principal: ícono + nombre + referencia inline + monto + acciones -->
              <div class="d-flex justify-space-between align-center">

                <!-- Izquierda: ícono billetera (me-2) + nombre + ref inline debajo -->
                <div class="d-flex align-center overflow-hidden">
                  <VIcon icon="tabler-wallet" size="16" class="text-primary shrink-0 me-2" />
                  <div class="d-flex flex-column overflow-hidden">
                    <span class="text-caption font-weight-bold text-high-emphasis uppercase text-truncate">
                      {{ getPaymentMethodLabel(payment.method, payment.currency) }}
                    </span>
                    <!-- Referencia inline (solo número, sin fila extra) -->
                    <span v-if="!payment._isInputActive && payment.reference" class="payment-ref-inline">
                      # {{ payment.reference }}
                    </span>
                  </div>
                </div>

                <!-- Derecha: monto + editar (warning/amarillo) + borrar (error/rojo) perfectamente alineados -->
                <div v-if="!payment._isInputActive" class="d-flex align-center gap-1 shrink-0 ms-2">
                  <span
                    class="text-caption font-weight-bold text-error cursor-pointer px-1 rounded hover-editable-amount"
                    title="Clic para editar monto"
                    @click="props.editPaymentAmount(payment)"
                  >
                    -{{ formatCurrency(payment.amount || 0, payment.currency) }}
                  </span>

                  <!-- Editar: amarillo/warning -->
                  <button
                    type="button"
                    class="action-icon-btn action-icon-btn--warning"
                    title="Editar monto"
                    @click="props.editPaymentAmount(payment)"
                  >
                    <VIcon size="15">tabler-pencil</VIcon>
                  </button>

                  <!-- Borrar: rojo/error -->
                  <button
                    type="button"
                    class="action-icon-btn action-icon-btn--error"
                    title="Eliminar método"
                    @click="props.removePaymentFromSummary(payments.indexOf(payment))"
                  >
                    <VIcon size="15">tabler-trash</VIcon>
                  </button>
                </div>
              </div>

              <!-- Formulario especial CASHEA (BNPL) -->
              <div v-if="payment._isInputActive && payment.method === 'cashea'" class="d-flex flex-column gap-2.5 pt-2 mt-1 border-t bg-pink-lighten-5 pa-2 rounded-lg border">
                <div class="d-flex align-center justify-space-between mb-1">
                  <span class="text-caption font-weight-bold text-primary d-flex align-center gap-1">
                    <VIcon icon="tabler-building-bank" size="15" />
                    <span>Configuración de Inicial y Cuotas</span>
                  </span>
                  <VBtn
                    icon="tabler-trash"
                    size="24"
                    color="error"
                    variant="text"
                    class="rounded"
                    @click="emit('remove-payment', payments.indexOf(payment))"
                  />
                </div>

                <!-- Botones rápidos de inicial -->
                <div class="d-flex align-center gap-1.5 flex-wrap">
                  <span class="text-tiny text-medium-emphasis font-weight-bold me-1">Inicial:</span>
                  <VBtn
                    size="x-small"
                    :variant="payment.initial_percentage === 40 ? 'flat' : 'outlined'"
                    color="primary"
                    class="text-none rounded-pill font-weight-bold"
                    @click="setCasheaPresetPercentage(payment, 40)"
                  >
                    40%
                  </VBtn>
                  <VBtn
                    size="x-small"
                    :variant="payment.initial_percentage === 50 ? 'flat' : 'outlined'"
                    color="primary"
                    class="text-none rounded-pill font-weight-bold"
                    @click="setCasheaPresetPercentage(payment, 50)"
                  >
                    50%
                  </VBtn>
                  <VBtn
                    size="x-small"
                    :variant="payment.initial_percentage === 60 ? 'flat' : 'outlined'"
                    color="primary"
                    class="text-none rounded-pill font-weight-bold"
                    @click="setCasheaPresetPercentage(payment, 60)"
                  >
                    60%
                  </VBtn>
                  <VBtn
                    size="x-small"
                    :variant="payment.initial_percentage === 0 ? 'flat' : 'outlined'"
                    color="secondary"
                    class="text-none rounded-pill font-weight-bold ms-auto"
                    title="Todo el restante a Cashea"
                    @click="setCasheaPresetPercentage(payment, 0)"
                  >
                    100% Saldo
                  </VBtn>
                </div>

                <!-- Monto financiado (Crédito) -->
                <div class="d-flex align-center justify-space-between gap-2 pt-1 border-t border-dashed">
                  <div class="d-flex flex-column">
                    <span class="text-caption font-weight-bold text-high-emphasis">Monto Financiado (Crédito):</span>
                    <span class="text-tiny text-medium-emphasis">Irá a Créditos > Cashea</span>
                  </div>
                  <div class="d-flex align-center gap-1" style="max-inline-size: 140px;">
                    <span class="text-caption font-weight-bold text-primary">BS</span>
                    <input
                      v-model="payment.inputAmount"
                      type="number"
                      step="any"
                      class="payment-input-box text-right border rounded font-weight-bold w-100"
                      placeholder="0.00"
                      @input="payment.amount = parseFloat(payment.inputAmount) || 0"
                    />
                  </div>
                </div>

                <!-- Cantidad de cuotas -->
                <div class="d-flex align-center justify-space-between gap-2">
                  <span class="text-caption font-weight-bold text-high-emphasis">Cantidad de Cuotas:</span>
                  <div class="d-flex align-center gap-1">
                    <VBtn
                      v-for="c in [1, 2, 3, 4, 6]"
                      :key="c"
                      size="x-small"
                      :variant="(payment.installments_count || 3) === c ? 'flat' : 'tonal'"
                      :color="(payment.installments_count || 3) === c ? 'primary' : 'secondary'"
                      class="font-weight-bold rounded"
                      style="min-inline-size: 24px; padding: 0 6px;"
                      @click="payment.installments_count = c"
                    >
                      {{ c }}
                    </VBtn>
                  </div>
                </div>

                <!-- Cronograma orientativo de fechas -->
                <div class="bg-surface pa-2 rounded border">
                  <div class="text-tiny font-weight-bold text-medium-emphasis mb-1 uppercase letter-spacing-1 d-flex align-center justify-space-between">
                    <span>Fechas de Pago (+14 días):</span>
                    <span class="text-primary font-weight-bold">
                      {{ payment.installments_count || 3 }} cuotas de {{ formatCurrency(((payment.amount || 0) / (payment.installments_count || 3)), 'BS') }}
                    </span>
                  </div>
                  <div class="d-flex flex-column gap-1">
                    <div
                      v-for="(fDate, fIdx) in calculateInstallmentDates(payment.installments_count || 3)"
                      :key="fIdx"
                      class="d-flex justify-space-between align-center text-tiny"
                    >
                      <span class="text-medium-emphasis">Cuota #{{ fIdx + 1 }} ({{ fDate }}):</span>
                      <strong class="text-high-emphasis">
                        {{ formatCurrency(((payment.amount || 0) / (payment.installments_count || 3)), 'BS') }}
                      </strong>
                    </div>
                  </div>
                </div>

                <!-- Referencia opcional y confirmación -->
                <div class="d-flex align-center gap-2 pt-1">
                  <input
                    v-model="payment.reference"
                    class="payment-input-box border rounded font-weight-medium flex-grow-1"
                    placeholder="Ref. / Orden Cashea (Opcional)"
                    @keydown.enter="emit('confirm-payment', payment)"
                  />
                  <VBtn
                    color="success"
                    size="small"
                    variant="flat"
                    prepend-icon="tabler-check"
                    class="font-weight-bold text-none"
                    :disabled="!(parseFloat(payment.inputAmount) > 0)"
                    @click="emit('confirm-payment', payment)"
                  >
                    Confirmar
                  </VBtn>
                </div>
              </div>

              <!-- Formulario de edición: monto + referencia (Para metodos normales) -->
              <div v-else-if="payment._isInputActive" class="d-flex flex-column gap-2.5 pt-2 mt-1 border-t">
                <!-- Campo de monto -->
                <div class="d-flex align-center gap-2">
                  <span class="text-caption font-weight-bold text-primary uppercase shrink-0" style="min-inline-size: 36px;">{{ payment.currency }}</span>
                  <input
                    v-model="payment.inputAmount"
                    class="payment-input-box text-right border rounded-lg font-weight-bold flex-grow-1"
                    placeholder="0.00"
                    @keydown.enter="emit('handle-payment-enter', $event, payment)"
                  />
                  <VBtn
                    v-if="!payment._isReferenceActive"
                    icon="tabler-check"
                    size="26"
                    :color="(parseFloat(payment.inputAmount) > 0) ? 'success' : 'secondary'"
                    variant="tonal"
                    class="rounded-lg shrink-0"
                    :disabled="!(parseFloat(payment.inputAmount) > 0)"
                    @click="emit('confirm-payment', payment)"
                  />
                  <VBtn
                    icon="tabler-trash"
                    size="26"
                    color="error"
                    variant="tonal"
                    class="rounded-lg shrink-0"
                    @click="emit('remove-payment', payments.indexOf(payment))"
                  />
                </div>

                <!-- Campo de referencia -->
                <div v-if="payment._isReferenceActive" class="d-flex align-center gap-2">
                  <span class="text-caption font-weight-bold text-medium-emphasis shrink-0" style="min-inline-size: 36px;">Ref:</span>
                  <div class="position-relative flex-grow-1 d-flex align-center">
                    <input
                      v-model="payment.reference"
                      class="payment-input-box border rounded-lg flex-grow-1 font-weight-medium"
                      style="padding: 6px 28px 6px 10px;"
                      placeholder="N° referencia (mín. 4 dígitos)"
                      @keydown.enter="emit('confirm-payment', payment)"
                    />
                    <VIcon
                      v-if="payment.reference"
                      icon="tabler-x"
                      size="14"
                      class="cursor-pointer text-disabled position-absolute"
                      style="right: 8px;"
                      @click="payment.reference = ''"
                    />
                  </div>
                  <VBtn
                    icon="tabler-check"
                    size="26"
                    :color="(payment.reference && payment.reference.trim().length >= 4) ? 'success' : 'secondary'"
                    variant="tonal"
                    class="rounded-lg shrink-0"
                    :disabled="!payment.reference || payment.reference.trim().length < 4"
                    @click="emit('confirm-payment', payment)"
                  />
                </div>
              </div>
            </div>
          </div>
        </div>

        <VDivider class="my-1" />

        <!-- BLOQUE 2: Tarjeta unificada de estado + Acciones -->
        <div class="d-flex flex-column gap-3">

          <!-- Fila: Restante a Pagar -->
          <div
            class="d-flex justify-space-between align-center px-3 py-2 rounded-lg border"
            :class="remainingAmount <= 0.01 ? 'bg-success-lighten-5 border-success' : 'bg-grey-lighten-4'"
          >
            <span class="text-caption font-weight-bold" :class="remainingAmount <= 0.01 ? 'text-success-darken-3' : 'text-high-emphasis'">
              Restante a Pagar:
            </span>
            <span class="text-caption font-weight-bold" :class="remainingAmount <= 0.01 ? 'text-success-darken-3' : 'text-error'">
              {{ formatCurrency(getConvertedRemainingAmount(selectedCurrencyTab), selectedCurrencyTab) }}
            </span>
          </div>

          <!-- Tarjeta VUELTO (verde) — cuando se pagó de más -->
          <div v-if="showChangeAmount" class="change-card change-card--success">
            <div class="d-flex align-center justify-space-between mb-2">
              <div class="d-flex align-center gap-1">
                <VIcon icon="tabler-coins" size="14" class="change-card__icon" />
                <span class="change-card__label">CAMBIO / VUELTO</span>
              </div>
              <span v-if="!enableCustomChangeCurrency" class="text-caption font-weight-bold text-success-darken-2">
                COP
              </span>
            </div>

            <!-- MODO MANUAL COMBINADO (cuando enableManualChangeEntry está activado) -->
            <template v-if="enableManualChangeEntry">
              <div class="change-card__secondary mb-2">
                <span>Vuelto sugerido:</span>
                <strong>{{ formatCurrency(changeAmountInUsd, 'USD') }}</strong>
              </div>

              <div class="d-flex flex-column gap-2">
                <!-- USD -->
                <div class="bg-surface pa-2 rounded-lg border">
                  <div class="d-flex align-center justify-space-between mb-1">
                    <span class="text-caption font-weight-bold text-high-emphasis">Vuelto en USD</span>
                    <VBtn
                      size="x-small"
                      variant="text"
                      color="primary"
                      class="text-none px-1"
                      @click="emit('fill-manual-change-remaining', 'USD')"
                    >
                      Resto
                    </VBtn>
                  </div>
                  <VTextField
                    :model-value="manualChangeUsd"
                    type="number"
                    min="0"
                    step="0.01"
                    density="compact"
                    variant="outlined"
                    hide-details
                    prefix="$"
                    suffix="USD"
                    @update:model-value="val => emit('update:manual-change-usd', val)"
                  />
                </div>

                <!-- COP -->
                <div class="bg-surface pa-2 rounded-lg border">
                  <div class="d-flex align-center justify-space-between mb-1">
                    <span class="text-caption font-weight-bold text-high-emphasis">Vuelto en COP</span>
                    <VBtn
                      size="x-small"
                      variant="text"
                      color="primary"
                      class="text-none px-1"
                      @click="emit('fill-manual-change-remaining', 'COP')"
                    >
                      Resto
                    </VBtn>
                  </div>
                  <VTextField
                    :model-value="manualChangeCop"
                    type="number"
                    min="0"
                    step="100"
                    density="compact"
                    variant="outlined"
                    hide-details
                    suffix="COP"
                    @update:model-value="val => emit('update:manual-change-cop', val)"
                  />
                </div>

                <!-- BS -->
                <div class="bg-surface pa-2 rounded-lg border">
                  <div class="d-flex align-center justify-space-between mb-1">
                    <span class="text-caption font-weight-bold text-high-emphasis">Vuelto en BS</span>
                    <VBtn
                      size="x-small"
                      variant="text"
                      color="primary"
                      class="text-none px-1"
                      @click="emit('fill-manual-change-remaining', 'BS')"
                    >
                      Resto
                    </VBtn>
                  </div>
                  <VTextField
                    :model-value="manualChangeBs"
                    type="number"
                    min="0"
                    step="0.01"
                    density="compact"
                    variant="outlined"
                    hide-details
                    suffix="BS"
                    @update:model-value="val => emit('update:manual-change-bs', val)"
                  />
                </div>
              </div>

              <div class="d-flex flex-column gap-1 pt-2 mt-2 border-t border-success border-opacity-25">
                <div class="d-flex justify-space-between align-center">
                  <span class="text-caption font-weight-bold text-high-emphasis">Total entregado (equiv. USD):</span>
                  <span class="text-subtitle-2 font-weight-bold" :class="manualChangeExceedsTotal ? 'text-error' : 'text-success'">
                    {{ formatCurrency(manualChangeTotalInUsd, 'USD') }}
                  </span>
                </div>
                <div v-if="manualChangeExceedsTotal" class="text-caption text-error font-weight-bold">
                  El vuelto ingresado supera el vuelto sugerido.
                </div>
                <div v-else-if="manualChangeSurplusUsd > 0" class="text-caption text-medium-emphasis">
                  Diferencia por sencillo (queda en caja): <strong>{{ formatCurrency(manualChangeSurplusUsd, 'USD') }}</strong>
                </div>
              </div>
            </template>

            <!-- MODO ESTÁNDAR (cuando enableCustomChangeCurrency está desactivado) -->
            <template v-else-if="!enableCustomChangeCurrency">
              <div class="change-card__amount">
                {{
                  changeAmountInCop > 0
                    ? formatCurrency(changeAmountInCop, 'COP')
                    : formatCurrency(changeAmount, selectedCurrency)
                }}
              </div>
              <div v-if="changeAmountInCop > 0 && selectedCurrency !== 'COP'" class="change-card__secondary">
                <span>Equivalente en {{ selectedCurrency }}:</span>
                <strong>{{ formatCurrency(changeAmount, selectedCurrency) }}</strong>
              </div>
            </template>

            <!-- MODO MULTIMONEDA (cuando enableCustomChangeCurrency está activado) -->
            <template v-else>
              <!-- Selector de Moneda de Vuelto -->
              <div class="mb-2">
                <VBtnToggle
                  :model-value="changeCurrencyMode"
                  mandatory
                  density="compact"
                  color="success"
                  class="w-100 rounded-lg border bg-surface"
                  @update:model-value="val => emit('update:change-currency-mode', val)"
                >
                  <VBtn value="COP" size="small" class="flex-grow-1 text-none font-weight-bold" variant="text">
                    <VIcon icon="tabler-coin" size="14" class="me-1" />
                    COP
                  </VBtn>
                  <VBtn value="BS" size="small" class="flex-grow-1 text-none font-weight-bold" variant="text">
                    <VIcon icon="tabler-cash" size="14" class="me-1" />
                    BS
                  </VBtn>
                  <VBtn value="USD" size="small" class="flex-grow-1 text-none font-weight-bold" variant="text">
                    <VIcon icon="tabler-currency-dollar" size="14" class="me-1" />
                    USD
                  </VBtn>
                  <VBtn value="MIXED" size="small" class="flex-grow-1 text-none font-weight-bold" variant="text">
                    <VIcon icon="tabler-arrows-exchange" size="14" class="me-1" />
                    Mixto
                  </VBtn>
                </VBtnToggle>
              </div>

              <!-- CASO 1: Vuelto en COP -->
              <div v-if="changeCurrencyMode === 'COP'">
                <div class="change-card__amount">
                  {{ formatCurrency(changeAmountInCop, 'COP') }}
                </div>
                <div class="change-card__secondary">
                  <span>Equivalente en USD:</span>
                  <strong>{{ formatCurrency(changeAmountInUsd, 'USD') }}</strong>
                </div>
              </div>

              <!-- CASO 1B: Vuelto en BS en efectivo -->
              <div v-else-if="changeCurrencyMode === 'BS'">
                <div class="change-card__amount">
                  {{ formatCurrency(effectiveChangeDeliveredBs || changeAmountInBs, 'BS') }}
                </div>
                <div class="change-card__secondary">
                  <span>Equivalente en USD:</span>
                  <strong>{{ formatCurrency(changeAmountInUsd, 'USD') }}</strong>
                </div>
                <div class="text-caption text-medium-emphasis mt-1">
                  100% en Bolívares en efectivo
                </div>
              </div>

              <!-- CASO 2: Vuelto en USD -->
              <div v-else-if="changeCurrencyMode === 'USD'">
                <div class="change-card__amount">
                  {{ formatCurrency(effectiveChangeDeliveredUsd, 'USD') }}
                </div>
                <div v-if="effectiveChangeDeliveredCop > 0" class="change-card__secondary">
                  <span class="text-error font-weight-bold">Restante en COP:</span>
                  <strong>{{ formatCurrency(effectiveChangeDeliveredCop, 'COP') }}</strong>
                </div>
                <div v-else class="text-caption text-medium-emphasis mt-1">
                  100% en Dólares en efectivo
                </div>
              </div>

              <!-- CASO 3: Vuelto MIXTO (USD + COP o BS) -->
              <div v-else-if="changeCurrencyMode === 'MIXED'">
                <div class="mb-2">
                  <div class="text-caption font-weight-bold text-medium-emphasis mb-1">
                    Restante en:
                  </div>
                  <VBtnToggle
                    :model-value="mixedChangeTargetCurrency"
                    mandatory
                    density="compact"
                    color="primary"
                    class="w-100 rounded-lg border bg-surface"
                    @update:model-value="val => emit('update:mixed-change-target-currency', val)"
                  >
                    <VBtn value="COP" size="x-small" class="flex-grow-1 text-none font-weight-bold" variant="text">
                      USD + COP
                    </VBtn>
                    <VBtn value="BS" size="x-small" class="flex-grow-1 text-none font-weight-bold" variant="text">
                      USD + BS (Efectivo)
                    </VBtn>
                  </VBtnToggle>
                </div>

                <div class="bg-surface pa-2 rounded-lg border mb-2">
                  <div class="d-flex align-center justify-space-between mb-1">
                    <span class="text-caption font-weight-bold text-high-emphasis">USD a entregar:</span>
                    <span class="text-tiny text-medium-emphasis">Vuelto total: {{ formatCurrency(changeAmountInUsd, 'USD') }}</span>
                  </div>
                  <div class="d-flex align-center gap-1">
                    <span class="text-caption font-weight-bold text-primary">$</span>
                    <input
                      :value="customChangeUsdDelivered"
                      type="number"
                      step="any"
                      min="0"
                      :max="changeAmountInUsd"
                      class="payment-input-box font-weight-bold flex-grow-1 text-right"
                      placeholder="0.00"
                      @input="e => emit('update:custom-change-usd-delivered', e.target.value)"
                    />
                    <span class="text-caption text-medium-emphasis ms-1">USD</span>
                  </div>
                </div>

                <div class="d-flex flex-column gap-1 pt-1 border-t border-success border-opacity-25">
                  <div class="d-flex justify-space-between align-center">
                    <span class="text-caption font-weight-bold text-high-emphasis">Entrega en USD:</span>
                    <span class="text-subtitle-2 font-weight-bold text-success-darken-3">
                      {{ formatCurrency(effectiveChangeDeliveredUsd, 'USD') }}
                    </span>
                  </div>
                  <div class="d-flex justify-space-between align-center">
                    <span class="text-caption font-weight-bold text-high-emphasis">
                      {{ mixedChangeTargetCurrency === 'BS' ? 'Restante en BS (Efectivo):' : 'Restante en COP:' }}
                    </span>
                    <span class="text-subtitle-2 font-weight-bold text-primary">
                      {{
                        mixedChangeTargetCurrency === 'BS'
                          ? formatCurrency(effectiveChangeDeliveredBs, 'BS')
                          : formatCurrency(effectiveChangeDeliveredCop, 'COP')
                      }}
                    </span>
                  </div>
                </div>
              </div>
            </template>
          </div>

          <!-- Tarjeta PENDIENTE (rojo) — cuando aún falta cobrar -->
          <div v-else-if="remainingAmount > 0.01" class="change-card change-card--pending">
            <div class="d-flex align-center gap-1 mb-2">
              <VIcon icon="tabler-clock-exclamation" size="14" class="change-card__icon--pending" />
              <span class="change-card__label--pending">PENDIENTE</span>
            </div>
            <div class="change-card__amount--pending">
              {{ formatCurrency(getConvertedRemainingAmount(selectedCurrencyTab), selectedCurrencyTab) }}
            </div>
          </div>

          <!-- Botones de acción -->
          <VCardActions class="pa-0 d-flex flex-column gap-2">
            <!-- Cobrar: verde sólido cuando saldado, magenta primario mientras falta -->
            <VBtn
              variant="flat"
              block
              size="large"
              class="rounded-lg font-weight-bold py-3 checkout-btn text-none elevation-2 cta-continue-btn"
              :color="(!allowPartialPayment ? remainingAmount <= 0.01 : hasAnyValidPayment) && !hasMissingReferences() ? 'success' : 'primary'"
              :style="(!allowPartialPayment ? remainingAmount <= 0.01 : hasAnyValidPayment) && !hasMissingReferences() ? 'background: linear-gradient(135deg, #28C76F, #129e51); color: white;' : ''"
              :disabled="issubmitting || isExternalLoading || hasMissingReferences() || (enableManualChangeEntry && manualChangeExceedsTotal) || (allowPartialPayment ? !hasAnyValidPayment : remainingAmount > 0.01)"
              @click="emit('complete-purchase')"
            >
              <VIcon icon="tabler-circle-check" class="me-2" size="20" />
              <span>{{ continueButtonText }}</span>
            </VBtn>

            <!-- Regresar al pedido -->
            <VBtn
              color="secondary"
              variant="outlined"
              block
              size="small"
              height="38"
              class="rounded-lg font-weight-medium text-none btn-outline-back"
              @click="emit('close-modal')"
            >
              <VIcon icon="tabler-arrow-left" class="me-1.5" size="16" />
              <span>Regresar al pedido</span>
            </VBtn>
          </VCardActions>
        </div>

      </VCardText>
    </VCard>

    <!-- Información SPE -->
    <div v-if="orderData?.client?.is_spe" class="bg-success-lighten-5 pa-3 rounded-xl border border-success border-opacity-10">
      <div class="d-flex align-center mb-1 text-success-darken-2">
        <VIcon icon="tabler-discount-check" class="me-1" size="16" />
        <span class="font-weight-black uppercase text-tiny">Beneficio SPE</span>
      </div>
      <div class="text-tiny text-success-darken-1">
        IVA al 25% para <strong>{{ orderData.client.name }}</strong>.
      </div>
    </div>
  </div>
</template>

<style scoped>
.text-tiny {
  font-size: 0.75rem;
}

.text-super-xs {
  font-size: 0.7rem;
}

/* Referencia inline debajo del nombre del método */
.payment-ref-inline {
  font-size: 0.7rem;
  font-weight: 600;
  color: #6b7280;
  line-height: 1.2;
  margin-top: 1px;
}

.payment-card-item {
  transition: all 0.15s ease;
}

.payment-card-item:hover {
  border-color: rgba(var(--v-theme-primary), 0.3) !important;
}

.hover-editable-amount {
  transition: background-color 0.15s ease;
}

.hover-editable-amount:hover {
  background-color: rgba(var(--v-theme-error), 0.08);
}

/* Botones de acción alineados y centrados */
.action-icon-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 24px;
  height: 24px;
  border-radius: 50%;
  border: none;
  background: transparent;
  cursor: pointer;
  padding: 0;
  transition: background-color 0.15s ease, transform 0.1s ease;
  line-height: 1;
}

.action-icon-btn--warning {
  color: rgb(var(--v-theme-warning));
}

.action-icon-btn--warning:hover {
  background-color: rgba(var(--v-theme-warning), 0.12);
}

.action-icon-btn--error {
  color: rgb(var(--v-theme-error));
}

.action-icon-btn--error:hover:not(:disabled) {
  background-color: rgba(var(--v-theme-error), 0.12);
}

.action-icon-btn:disabled {
  opacity: 0.35;
  cursor: not-allowed;
}

.payment-input-box {
  font-size: 0.85rem;
  outline: none;
  background-color: #fafafa;
  padding: 6px 10px;
}

.payment-input-box:focus {
  border-color: rgb(var(--v-theme-primary)) !important;
  background-color: #ffffff;
}

.added-payments-list {
  /* Sin scroll interno: la lista crece y empuja el contenido hacia abajo */
}

.cta-continue-btn {
  font-size: 1rem !important; /* 16px */
  font-weight: 700 !important;
}

.btn-outline-back {
  font-size: 0.875rem !important; /* 14px */
  border-color: rgba(var(--v-theme-on-surface), 0.2) !important;
  color: #4b5563 !important;
}

.btn-outline-back:hover {
  background-color: rgba(var(--v-theme-on-surface), 0.04) !important;
  border-color: rgba(var(--v-theme-on-surface), 0.35) !important;
  color: #1f2937 !important;
}

/* ── Tarjeta de estado unificada (Verde = Vuelto / Rojo = Pendiente) ── */
.change-card {
  border-radius: 12px;
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
  gap: 4px;
}

/* Variante: VUELTO (verde pastel) */
.change-card--success {
  background-color: #f0fdf4;
  border: 1.5px solid #bbf7d0;
}

.change-card__label {
  font-size: 0.75rem !important;   /* 12px */
  font-weight: 700 !important;
  letter-spacing: 0.8px;
  color: #15803d;
  text-transform: uppercase;
}

.change-card__icon {
  color: #15803d !important;
}

.change-card__amount {
  font-size: 1.5rem !important;    /* 24px */
  font-weight: 900 !important;
  color: #15803d !important;
  line-height: 1.1;
  letter-spacing: -0.5px;
}

.change-card__secondary {
  display: flex;
  align-items: center;
  gap: 4px;
  font-size: 0.75rem;
  color: #4b7a5c;
  margin-top: 4px;
  padding-top: 6px;
  border-top: 1px dashed #bbf7d0;
  width: 100%;
  justify-content: center;
}

.change-card__secondary strong {
  font-weight: 700;
  color: #15803d;
}

/* Variante: PENDIENTE (rojo pastel) */
.change-card--pending {
  background-color: #fff1f2;
  border: 1.5px solid #fecdd3;
}

.change-card__label--pending {
  font-size: 0.75rem !important;   /* 12px */
  font-weight: 700 !important;
  letter-spacing: 0.8px;
  color: #b91c1c;
  text-transform: uppercase;
}

.change-card__icon--pending {
  color: #b91c1c !important;
}

.change-card__amount--pending {
  font-size: 1.5rem !important;    /* 24px */
  font-weight: 900 !important;
  color: #dc2626 !important;
  line-height: 1.1;
  letter-spacing: -0.5px;
}
</style>
