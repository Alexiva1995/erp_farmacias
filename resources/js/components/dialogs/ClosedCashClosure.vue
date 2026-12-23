<script setup>
import { formatCurrency } from "@/utils/currencyFormatter";
import { computed, ref, watch } from "vue";
import { useDisplay } from "vuetify";
import Swal from "sweetalert2";

const { mobile } = useDisplay();

const props = defineProps({
  isDialogVisible: { type: Boolean, required: true },
  cashClosureData: { type: Object, default: () => null },
});

const emit = defineEmits(["update:isDialogVisible", "complete-cash-closure"]);

const dialogVisible = computed({
  get: () => props.isDialogVisible,
  set: (val) => emit("update:isDialogVisible", val),
});

const sobranteCop = ref(0);

const declaredCop = ref("");
const declaredCopTransfer = ref("");
const declaredUsd = ref("");
const declaredCredit = ref("");
const declaredBsMobile = ref("");
const declaredBsCard = ref("");

const isBlind = computed(() => !!props.cashClosureData?.blind_cash_closure);

// Precargar únicamente métodos electrónicos (transferencias, pago móvil y tarjetas) al abrir el cierre ciego;
// los efectivos (COP y USD) permanecen en blanco para conteo manual del cajero.
const preloadElectronicAmounts = () => {
  if (!isBlind.value || !props.cashClosureData) return;

  const data = props.cashClosureData;
  const copTransfer = parseFloat(data.cop_transfer || 0);
  const bsMobileTransfer = parseFloat(data.bs_transfer || 0) + parseFloat(data.bs_mobile || 0);
  const bsCard = parseFloat(data.bs_card_debito || 0) + parseFloat(data.bs_card_credit || 0);

  declaredCop.value = "";
  declaredUsd.value = "";
  declaredCredit.value = "";
  declaredCopTransfer.value = copTransfer > 0 ? copTransfer.toFixed(2) : "";
  declaredBsMobile.value = bsMobileTransfer > 0 ? bsMobileTransfer.toFixed(2) : "";
  declaredBsCard.value = bsCard > 0 ? bsCard.toFixed(2) : "";
};

watch(
  () => props.isDialogVisible,
  (visible) => {
    if (visible) {
      preloadElectronicAmounts();
    }
  },
  { immediate: true }
);

// Variables computadas que determinan si el método de pago tuvo movimiento real en el sistema
const hasCopCash = computed(() => {
  const delivered = parseFloat(props.cashClosureData?.cop_delivered || 0);
  const cash = parseFloat(props.cashClosureData?.cop_cash || 0);
  const abono = parseFloat(props.cashClosureData?.cop_cash_payment_credit || 0);
  return delivered > 0 || (cash + abono) > 0;
});

const hasCopTransfer = computed(() => {
  const trans = parseFloat(props.cashClosureData?.cop_transfer || 0);
  const abono = parseFloat(props.cashClosureData?.cop_transfer_payment_credit || 0);
  return (trans + abono) > 0;
});

const hasUsd = computed(() => {
  const delivered = parseFloat(props.cashClosureData?.usd_delivered || 0);
  const cash = parseFloat(props.cashClosureData?.usd_cash || 0);
  const abonoCash = parseFloat(props.cashClosureData?.usd_cash_payment_credit || 0);
  
  return delivered > 0 || (cash + abonoCash) > 0;
});

const hasCredit = computed(() => {
  const credit = parseFloat(props.cashClosureData?.usd_credit || 0);
  return credit > 0;
});

const hasBsMobile = computed(() => {
  const trans = parseFloat(props.cashClosureData?.bs_transfer || 0);
  const mobile = parseFloat(props.cashClosureData?.bs_mobile || 0);
  const abonoMobile = parseFloat(props.cashClosureData?.bs_mobile_payment_credit || 0);
  const abonoTrans = parseFloat(props.cashClosureData?.bs_transfer_payment_credit || 0);
  return (trans + mobile + abonoMobile + abonoTrans) > 0;
});

const hasBsCard = computed(() => {
  const deb = parseFloat(props.cashClosureData?.bs_card_debito || 0);
  const cred = parseFloat(props.cashClosureData?.bs_card_credit || 0);
  const abono = parseFloat(props.cashClosureData?.bs_card_payment_credit || 0);
  return (deb + cred + abono) > 0;
});

// Totales calculados
const totalCopConSobrante = computed(() => {
  const totalOriginal = parseFloat(props.cashClosureData?.total_cop) || 0;
  const sobrante = parseFloat(sobranteCop.value) || 0;
  return totalOriginal + sobrante;
});

const totalEfectivoCopConSobrante = computed(() => {
  const totalDeliveryCop = parseFloat(props.cashClosureData?.cop_delivered) || 0;
  const sobrantecOP = parseFloat(sobranteCop.value) || 0;
  return totalDeliveryCop + sobrantecOP;
});

const totalUsd = computed(() => parseFloat(props.cashClosureData?.total_usd) || 0);
const totalBs  = computed(() => parseFloat(props.cashClosureData?.total_bs)  || 0);
const totalCredits = computed(() => parseFloat(props.cashClosureData?.usd_credit) || 0);

const thirdPartyUsd = computed(() => parseFloat(props.cashClosureData?.usd_third_party_cash) || 0);
const thirdPartyCop = computed(() => parseFloat(props.cashClosureData?.cop_third_party_cash) || 0);
const thirdPartyBs = computed(() => parseFloat(props.cashClosureData?.bs_third_party_cash) || 0);
const hasThirdParty = computed(() => thirdPartyUsd.value > 0 || thirdPartyCop.value > 0 || thirdPartyBs.value > 0);
const usdDeliveredTotal = computed(() => parseFloat(props.cashClosureData?.usd_delivered) || 0);
const bsDeliveredTotal = computed(() => parseFloat(props.cashClosureData?.bs_delivered) || 0);

// Total de abonos recibidos (pagos a crédito)
const totalGlobalDebt = computed(() => parseFloat(props.cashClosureData?.total_global_debt) || 0);

const totalAbonos = computed(() => {
  return [
    'usd_cash_payment_credit', 'usd_binance_payment_credit', 'usd_paypal_payment_credit',
    'bs_cash_payment_credit', 'bs_mobile_payment_credit', 'bs_biopago_payment_credit', 'bs_transfer_payment_credit', 'bs_card_payment_credit',
    'cop_cash_payment_credit', 'cop_transfer_payment_credit'
  ].reduce((sum, key) => sum + (parseFloat(props.cashClosureData?.[key]) || 0), 0);
});

// Helper para mostrar solo campos > 0
const show = (val) => parseFloat(val) > 0;

// Bloques de desglose por sección
const usdFields = computed(() => [
  { label: 'Binance',            val: props.cashClosureData?.usd_binance },
  { label: 'Paypal',             val: props.cashClosureData?.usd_paypal },
  { label: 'Efectivo en USD',    val: props.cashClosureData?.usd_cash },
  { label: 'Diferencia cambio',  val: props.cashClosureData?.usd_conversion },
  { label: 'Saldo del cliente',  val: props.cashClosureData?.usd_balance },
].filter(f => show(f.val)));

const bsFields = computed(() => [
  { label: 'Efectivo',       val: props.cashClosureData?.bs_cash },
  { label: 'Pago Móvil',    val: props.cashClosureData?.bs_mobile },
  { label: 'BIOPAGO',       val: props.cashClosureData?.bs_biopago },
  { label: 'Transferencia', val: props.cashClosureData?.bs_transfer },
  { label: 'T. Débito',     val: props.cashClosureData?.bs_card_debito },
  { label: 'T. Crédito',    val: props.cashClosureData?.bs_card_credit },
].filter(f => show(f.val)));

const copFields = computed(() => [
  { label: 'Efectivo COP',       val: props.cashClosureData?.cop_cash },
  { label: 'Transferencia',     val: props.cashClosureData?.cop_transfer },
  { label: 'Diferencia cambio', val: props.cashClosureData?.cop_conversion },
].filter(f => show(f.val)));

const creditFields = computed(() => [
  { label: 'Deuda Generada',     val: props.cashClosureData?.usd_credit },
  { label: 'Efectivo USD (Abono)', val: props.cashClosureData?.usd_cash_payment_credit },
  { label: 'Binance (Abono)',    val: props.cashClosureData?.usd_binance_payment_credit },
  { label: 'Paypal (Abono)',     val: props.cashClosureData?.usd_paypal_payment_credit },
  { label: 'Efectivo BS (Abono)', val: props.cashClosureData?.bs_cash_payment_credit },
  { label: 'Pago Móvil BS',     val: props.cashClosureData?.bs_mobile_payment_credit },
  { label: 'Transferencia BS',  val: props.cashClosureData?.bs_transfer_payment_credit },
  { label: 'Tarjetas BS',       val: props.cashClosureData?.bs_card_payment_credit },
  { label: 'Efectivo COP (Abono)', val: props.cashClosureData?.cop_cash_payment_credit },
  { label: 'Transferencia COP', val: props.cashClosureData?.cop_transfer_payment_credit },
].filter(f => show(f.val)));

const closeModal = () => emit("update:isDialogVisible", false);

const completeClosure = async () => {
  if (isBlind.value) {
    // Validar de forma estricta que los métodos con ventas registradas tengan un monto declarado (> 0)
    const missingFields = [];

    if (hasCopCash.value && (declaredCop.value === "" || parseFloat(declaredCop.value) <= 0)) {
      missingFields.push("Efectivo (COP)");
    }
    if (hasCopTransfer.value && (declaredCopTransfer.value === "" || parseFloat(declaredCopTransfer.value) <= 0)) {
      missingFields.push("Transferencia (COP)");
    }
    if (hasUsd.value && (declaredUsd.value === "" || parseFloat(declaredUsd.value) <= 0)) {
      missingFields.push("Efectivo (USD)");
    }
    if (hasCredit.value && (declaredCredit.value === "" || parseFloat(declaredCredit.value) <= 0)) {
      missingFields.push("Crédito (USD)");
    }
    if (hasBsMobile.value && (declaredBsMobile.value === "" || parseFloat(declaredBsMobile.value) <= 0)) {
      missingFields.push("Pago Móvil / Transferencia (Bs.)");
    }
    if (hasBsCard.value && (declaredBsCard.value === "" || parseFloat(declaredBsCard.value) <= 0)) {
      missingFields.push("Tarjeta Débito / Crédito (Bs.)");
    }

    if (missingFields.length > 0) {
      await Swal.fire({
        title: "Monto requerido",
        text: `Tuviste ventas en: ${missingFields.join(", ")}. Debes ingresar el monto contado para poder cerrar la caja.`,
        icon: "error",
        confirmButtonColor: "var(--v-theme-primary)",
        confirmButtonText: "Entendido"
      });
      return;
    }

    const copDelivered = parseFloat(props.cashClosureData?.cop_delivered) || 0;
    const decCop = parseFloat(declaredCop.value) || 0;
    
    // El sobrante de COP se calcula automáticamente si la declaración física del cajero es mayor a lo vendido
    const calcSobrante = Math.max(0, decCop - copDelivered);
    const origTotalCop = parseFloat(props.cashClosureData?.total_cop) || 0;

    const closureData = {
      cierre_id: props.cashClosureData.id,
      total_cop: origTotalCop + calcSobrante,
      sobrante_en_peso: calcSobrante,
      entregar_efectivo_cop: copDelivered + calcSobrante,
      is_blind: true,
      declared_cop: decCop,
      declared_cop_transfer: parseFloat(declaredCopTransfer.value) || 0,
      declared_usd: parseFloat(declaredUsd.value) || 0,
      declared_credit: parseFloat(declaredCredit.value) || 0,
      declared_bs_mobile: parseFloat(declaredBsMobile.value) || 0,
      declared_bs_card: parseFloat(declaredBsCard.value) || 0,
    };
    emit("complete-cash-closure", [closureData, props.cashClosureData]);
    closeModal();
    return;
  }

  const closureData = {
    cierre_id: props.cashClosureData.id,
    total_cop: totalCopConSobrante.value,
    sobrante_en_peso: sobranteCop.value,
    entregar_efectivo_cop: totalEfectivoCopConSobrante.value,
  };
  emit("complete-cash-closure", [closureData, props.cashClosureData]);
  closeModal();
};
</script>

<template>
  <VDialog
    v-model="dialogVisible"
    max-width="740px"
    scrollable
    persistent
    :fullscreen="mobile"
    :transition="mobile ? 'dialog-bottom-transition' : 'scale-transition'"
  >
    <VCard class="rounded-xl border-0 shadow-xl overflow-hidden bg-surface">
      <!-- Header Premium con Degradado -->
      <VCardTitle class="pa-0">
        <div class="header-gradient pa-4 d-flex align-center shadow-sm">
          <VAvatar
            size="40"
            color="white"
            variant="flat"
            class="me-3 shadow-sm rounded-lg elevation-1"
          >
            <VIcon icon="tabler-cash-register" color="primary" size="22" />
          </VAvatar>
          <div class="d-flex flex-column leading-none">
            <h3 class="text-h6 font-weight-black text-white leading-tight mb-0">
              Cierre de Caja
            </h3>
            <div class="d-flex align-center gap-2 mt-1">
              <span
                class="text-white opacity-75 uppercase font-weight-bold"
                style="font-size: 0.65rem; letter-spacing: 0.05em;"
              >
                {{ isBlind ? "Ingresa los valores contados de tu turno" : "Revisa los totales antes de finalizar" }}
              </span>
            </div>
          </div>
          <VSpacer />
          <IconBtn
            variant="tonal"
            color="white"
            size="small"
            class="rounded-lg"
            @click="closeModal"
          >
            <VIcon icon="tabler-x" size="20" />
            <VTooltip activator="parent" location="top">Cerrar</VTooltip>
          </IconBtn>
        </div>
      </VCardTitle>

      <VCardText class="pa-6 bg-light">

        <template v-if="isBlind">
          <div class="text-subtitle-2 font-weight-black mb-4 text-primary uppercase letter-spacing-1">
            Declaración de Valores del Turno
          </div>
          <VRow dense>
            <!-- Efectivo COP -->
            <VCol cols="12" sm="6">
              <VCard variant="outlined" class="pa-3 mb-3 bg-white rounded-lg" :class="{ 'opacity-60 bg-disabled': !hasCopCash }">
                <div class="d-flex justify-space-between align-center mb-1">
                  <span class="text-caption font-weight-bold text-high-emphasis">Efectivo (COP)</span>
                  <VChip v-if="!hasCopCash" size="x-small" color="secondary" variant="tonal">Sin ventas</VChip>
                  <VChip v-else size="x-small" color="success" variant="tonal">Con ventas</VChip>
                </div>
                <VTextField
                  v-model="declaredCop"
                  placeholder="0"
                  type="number"
                  density="compact"
                  variant="outlined"
                  hide-details
                  prefix="$"
                  :disabled="!hasCopCash"
                />
              </VCard>
            </VCol>

            <!-- Transferencia COP -->
            <VCol cols="12" sm="6">
              <VCard variant="outlined" class="pa-3 mb-3 bg-white rounded-lg" :class="{ 'opacity-60 bg-disabled': !hasCopTransfer }">
                <div class="d-flex justify-space-between align-center mb-1">
                  <span class="text-caption font-weight-bold text-high-emphasis">Transferencia (COP)</span>
                  <VChip v-if="!hasCopTransfer" size="x-small" color="secondary" variant="tonal">Sin ventas</VChip>
                  <VChip v-else size="x-small" color="success" variant="tonal">Con ventas</VChip>
                </div>
                <VTextField
                  v-model="declaredCopTransfer"
                  placeholder="0"
                  type="number"
                  density="compact"
                  variant="outlined"
                  hide-details
                  prefix="$"
                  :disabled="!hasCopTransfer"
                />
              </VCard>
            </VCol>

            <!-- Efectivo USD -->
            <VCol cols="12" sm="6">
              <VCard variant="outlined" class="pa-3 mb-3 bg-white rounded-lg" :class="{ 'opacity-60 bg-disabled': !hasUsd }">
                <div class="d-flex justify-space-between align-center mb-1">
                  <span class="text-caption font-weight-bold text-high-emphasis">Efectivo (USD)</span>
                  <VChip v-if="!hasUsd" size="x-small" color="secondary" variant="tonal">Sin ventas</VChip>
                  <VChip v-else size="x-small" color="success" variant="tonal">Con ventas</VChip>
                </div>
                <VTextField
                  v-model="declaredUsd"
                  placeholder="0"
                  type="number"
                  density="compact"
                  variant="outlined"
                  hide-details
                  prefix="$"
                  :disabled="!hasUsd"
                />
              </VCard>
            </VCol>

            <!-- Crédito USD -->
            <VCol cols="12" sm="6">
              <VCard variant="outlined" class="pa-3 mb-3 bg-white rounded-lg" :class="{ 'opacity-60 bg-disabled': !hasCredit }">
                <div class="d-flex justify-space-between align-center mb-1">
                  <span class="text-caption font-weight-bold text-high-emphasis">Crédito (USD)</span>
                  <VChip v-if="!hasCredit" size="x-small" color="secondary" variant="tonal">Sin ventas</VChip>
                  <VChip v-else size="x-small" color="success" variant="tonal">Con ventas</VChip>
                </div>
                <VTextField
                  v-model="declaredCredit"
                  placeholder="0"
                  type="number"
                  density="compact"
                  variant="outlined"
                  hide-details
                  prefix="$"
                  :disabled="!hasCredit"
                />
              </VCard>
            </VCol>

            <!-- Pago Móvil / Transferencia Bs -->
            <VCol cols="12" sm="6">
              <VCard variant="outlined" class="pa-3 mb-3 bg-white rounded-lg" :class="{ 'opacity-60 bg-disabled': !hasBsMobile }">
                <div class="d-flex justify-space-between align-center mb-1">
                  <span class="text-caption font-weight-bold text-high-emphasis">Pago Móvil / Transferencia (Bs.)</span>
                  <VChip v-if="!hasBsMobile" size="x-small" color="secondary" variant="tonal">Sin ventas</VChip>
                  <VChip v-else size="x-small" color="success" variant="tonal">Con ventas</VChip>
                </div>
                <VTextField
                  v-model="declaredBsMobile"
                  placeholder="0"
                  type="number"
                  density="compact"
                  variant="outlined"
                  hide-details
                  prefix="Bs"
                  :disabled="!hasBsMobile"
                />
              </VCard>
            </VCol>

            <!-- Tarjeta Bs -->
            <VCol cols="12" sm="6">
              <VCard variant="outlined" class="pa-3 mb-3 bg-white rounded-lg" :class="{ 'opacity-60 bg-disabled': !hasBsCard }">
                <div class="d-flex justify-space-between align-center mb-1">
                  <span class="text-caption font-weight-bold text-high-emphasis">Tarjeta Débito / Crédito (Bs.)</span>
                  <VChip v-if="!hasBsCard" size="x-small" color="secondary" variant="tonal">Sin ventas</VChip>
                  <VChip v-else size="x-small" color="success" variant="tonal">Con ventas</VChip>
                </div>
                <VTextField
                  v-model="declaredBsCard"
                  placeholder="0"
                  type="number"
                  density="compact"
                  variant="outlined"
                  hide-details
                  prefix="Bs"
                  :disabled="!hasBsCard"
                />
              </VCard>
            </VCol>
          </VRow>

          <!-- Resumen de confirmación propia del cajero antes de enviar -->
          <VCard variant="tonal" color="primary" class="mt-3 rounded-lg pa-4 border">
            <div class="text-caption font-weight-black uppercase mb-2">Tu resumen ingresado para entregar:</div>
            <div class="d-flex flex-wrap gap-4 text-caption font-weight-black">
              <span v-if="parseFloat(declaredCop) > 0">COP Efectivo: {{ formatCurrency(parseFloat(declaredCop) || 0, 'COP') }}</span>
              <span v-if="parseFloat(declaredCopTransfer) > 0">COP Transf: {{ formatCurrency(parseFloat(declaredCopTransfer) || 0, 'COP') }}</span>
              <span v-if="parseFloat(declaredUsd) > 0">USD Efectivo: {{ formatCurrency(parseFloat(declaredUsd) || 0, 'USD') }}</span>
              <span v-if="parseFloat(declaredCredit) > 0">USD Crédito: {{ formatCurrency(parseFloat(declaredCredit) || 0, 'USD') }}</span>
              <span v-if="parseFloat(declaredBsMobile) > 0">Bs. Pago Móvil: {{ formatCurrency(parseFloat(declaredBsMobile) || 0, 'BS') }}</span>
              <span v-if="parseFloat(declaredBsCard) > 0">Bs. Tarjeta: {{ formatCurrency(parseFloat(declaredBsCard) || 0, 'BS') }}</span>
            </div>
          </VCard>
        </template>
        <template v-else>
          <!-- Sección USD -->
          <VCard v-if="totalUsd > 0" variant="outlined" class="mb-4 rounded-lg">
            <VCardItem class="pa-4 pb-2">
              <template #prepend>
                <VAvatar color="success" variant="tonal" size="32" rounded>
                  <VIcon icon="tabler-currency-dollar" size="16" />
                </VAvatar>
              </template>
              <VCardTitle class="text-body-1 font-weight-bold">Total USD</VCardTitle>
              <template #append>
                <VChip color="success" size="small" variant="flat" class="font-weight-bold">
                  {{ formatCurrency(totalUsd, 'USD') }}
                </VChip>
              </template>
            </VCardItem>
            <VCardText class="pa-0 px-4 pb-3" v-if="usdFields.length">
              <VRow dense>
                <VCol v-for="f in usdFields" :key="f.label" cols="6" sm="4">
                  <div class="d-flex flex-column py-1">
                    <span class="text-caption text-medium-emphasis">{{ f.label }}</span>
                    <span class="text-body-2 font-weight-medium">{{ f.val }}</span>
                  </div>
                </VCol>
              </VRow>
            </VCardText>
          </VCard>

          <!-- Sección BS -->
          <VCard v-if="totalBs > 0" variant="outlined" class="mb-4 rounded-lg">
            <VCardItem class="pa-4 pb-2">
              <template #prepend>
                <VAvatar color="warning" variant="tonal" size="32" rounded>
                  <VIcon icon="tabler-cash" size="16" />
                </VAvatar>
              </template>
              <VCardTitle class="text-body-1 font-weight-bold">Total Bs</VCardTitle>
              <template #append>
                <VChip color="warning" size="small" variant="flat" class="font-weight-bold">
                  {{ formatCurrency(totalBs, 'BS') }}
                </VChip>
              </template>
            </VCardItem>
            <VCardText class="pa-0 px-4 pb-3" v-if="bsFields.length">
              <VRow dense>
                <VCol v-for="f in bsFields" :key="f.label" cols="6" sm="4">
                  <div class="d-flex flex-column py-1">
                    <span class="text-caption text-medium-emphasis">{{ f.label }}</span>
                    <span class="text-body-2 font-weight-medium">{{ f.val }}</span>
                  </div>
                </VCol>
              </VRow>
            </VCardText>
          </VCard>

          <!-- Sección COP -->
          <VCard variant="outlined" class="mb-4 rounded-lg">
            <VCardItem class="pa-4 pb-2">
              <template #prepend>
                <VAvatar color="info" variant="tonal" size="32" rounded>
                  <VIcon icon="tabler-coin" size="16" />
                </VAvatar>
              </template>
              <VCardTitle class="text-body-1 font-weight-bold">Total COP</VCardTitle>
              <template #append>
                <VChip color="info" size="small" variant="flat" class="font-weight-bold">
                  {{ formatCurrency(totalCopConSobrante, 'COP') }}
                </VChip>
              </template>
            </VCardItem>
            <VCardText class="pa-0 px-4 pb-3">
              <VRow dense>
                <VCol v-for="f in copFields" :key="f.label" cols="6" sm="4">
                  <div class="d-flex flex-column py-1">
                    <span class="text-caption text-medium-emphasis">{{ f.label }}</span>
                    <span class="text-body-2 font-weight-medium">{{ f.val }}</span>
                  </div>
                </VCol>
              </VRow>
              <!-- Sobrante en Peso -->
              <VRow dense class="mt-1">
                <VCol cols="12" sm="6">
                  <VCard variant="tonal" color="warning" class="pa-3 rounded-lg">
                    <div class="d-flex align-center gap-2 mb-2">
                      <VIcon icon="tabler-alert-triangle" size="16" color="warning" />
                      <span class="text-caption font-weight-bold text-warning">Sobrante en Peso (COP)</span>
                    </div>
                    <VTextField
                      v-model="sobranteCop"
                      placeholder="0"
                      type="number"
                      density="compact"
                      variant="solo"
                      bg-color="white"
                      hide-details
                      prefix="$"
                    />
                  </VCard>
                </VCol>
                <VCol cols="12" sm="6">
                  <div class="d-flex flex-column pa-3 h-100 justify-center">
                    <span class="text-caption text-medium-emphasis mb-1">Efectivo Físico (COP)</span>
                    <span class="text-h6 font-weight-bold text-info">
                      {{ formatCurrency(totalEfectivoCopConSobrante, 'COP') }}
                    </span>
                  </div>
                </VCol>
              </VRow>
            </VCardText>
          </VCard>

          <!-- Sección Créditos (solo si hay deuda generada o abonos) -->
          <VCard v-if="totalCredits > 0 || totalAbonos > 0" variant="outlined" class="mb-4 rounded-lg">
            <VCardItem class="pa-4 pb-2">
              <template #prepend>
                <VAvatar color="secondary" variant="tonal" size="32" rounded>
                  <VIcon icon="tabler-credit-card" size="16" />
                </VAvatar>
              </template>
              <VCardTitle class="text-body-1 font-weight-bold">Créditos y Abonos</VCardTitle>
              <template #append>
                <VChip color="secondary" size="small" variant="flat" class="font-weight-bold">
                  {{ formatCurrency(totalCredits, 'USD') }}
                </VChip>
              </template>
            </VCardItem>
            <VCardText class="pa-0 px-4 pb-3" v-if="creditFields.length">
              <VRow dense>
                <VCol v-for="f in creditFields" :key="f.label" cols="6" sm="4">
                  <div class="d-flex flex-column py-1">
                    <span class="text-caption text-medium-emphasis">{{ f.label }}</span>
                    <span class="text-body-2 font-weight-medium">{{ f.val }}</span>
                  </div>
                </VCol>
              </VRow>
            </VCardText>
          </VCard>

          <!-- Sección Recaudos Terceros (No suma a ventas) -->
          <VCard v-if="hasThirdParty" variant="outlined" class="mb-4 rounded-lg">
            <VCardItem class="pa-4 pb-2">
              <template #prepend>
                <VAvatar color="primary" variant="tonal" size="32" rounded>
                  <VIcon icon="tabler-package-import" size="16" />
                </VAvatar>
              </template>
              <VCardTitle class="text-body-1 font-weight-bold">Recaudos de Terceros (En gaveta)</VCardTitle>
              <template #append>
                <VChip color="primary" size="x-small" variant="tonal" class="font-weight-bold">
                  No suma a ventas
                </VChip>
              </template>
            </VCardItem>
            <VCardText class="pa-0 px-4 pb-3">
              <VRow dense>
                <VCol v-if="thirdPartyUsd > 0" cols="6" sm="4">
                  <div class="d-flex flex-column py-1">
                    <span class="text-caption text-medium-emphasis">Efectivo USD</span>
                    <span class="text-body-2 font-weight-medium">{{ formatCurrency(thirdPartyUsd, 'USD') }}</span>
                  </div>
                </VCol>
                <VCol v-if="thirdPartyCop > 0" cols="6" sm="4">
                  <div class="d-flex flex-column py-1">
                    <span class="text-caption text-medium-emphasis">Efectivo COP</span>
                    <span class="text-body-2 font-weight-medium">{{ formatCurrency(thirdPartyCop, 'COP') }}</span>
                  </div>
                </VCol>
                <VCol v-if="thirdPartyBs > 0" cols="6" sm="4">
                  <div class="d-flex flex-column py-1">
                    <span class="text-caption text-medium-emphasis">Efectivo Bs</span>
                    <span class="text-body-2 font-weight-medium">{{ formatCurrency(thirdPartyBs, 'BS') }}</span>
                  </div>
                </VCol>
              </VRow>
            </VCardText>
          </VCard>

          <!-- Resumen final a entregar -->
          <VCard variant="flat" color="primary" class="rounded-lg">
            <VCardText class="pa-4">
              <div class="d-flex align-center gap-2 mb-3">
                <VIcon icon="tabler-report-money" color="white" size="20" />
                <span class="text-body-2 font-weight-bold text-white">RESUMEN A ENTREGAR</span>
              </div>
              <VRow dense>
                <VCol cols="12" sm="4" v-if="totalUsd > 0 || usdDeliveredTotal > 0">
                  <div class="d-flex flex-column">
                    <span class="text-caption text-white opacity-70">Efectivo USD</span>
                    <span class="text-h6 font-weight-bold text-white">{{ formatCurrency(usdDeliveredTotal, 'USD') }}</span>
                  </div>
                </VCol>
                <VCol cols="12" sm="4">
                  <div class="d-flex flex-column">
                    <span class="text-caption text-white opacity-70">Efectivo COP</span>
                    <span class="text-h6 font-weight-bold text-white">{{ formatCurrency(totalEfectivoCopConSobrante, 'COP') }}</span>
                  </div>
                </VCol>
                <VCol cols="12" sm="4" v-if="bsDeliveredTotal > 0">
                  <div class="d-flex flex-column">
                    <span class="text-caption text-white opacity-70">Efectivo Bs</span>
                    <span class="text-h6 font-weight-bold text-white">{{ formatCurrency(bsDeliveredTotal, 'BS') }}</span>
                  </div>
                </VCol>
                <VCol cols="12" sm="4" v-if="totalCredits > 0">
                  <div class="d-flex flex-column">
                    <span class="text-caption text-white opacity-70">Créditos</span>
                    <span class="text-h6 font-weight-bold text-white">{{ formatCurrency(totalCredits, 'USD') }}</span>
                  </div>
                </VCol>
              </VRow>
            </VCardText>
          </VCard>
        </template>

      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 d-flex gap-3">
        <VBtn color="secondary" variant="outlined" @click="closeModal" class="flex-grow-1" size="large">
          Cancelar
        </VBtn>
        <VBtn color="error" variant="flat" @click="completeClosure" class="flex-grow-1" size="large"
          prepend-icon="tabler-lock">
          Cerrar Caja
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.header-gradient {
  background: linear-gradient(135deg, rgb(var(--v-theme-primary)) 0%, rgba(var(--v-theme-primary), 0.82) 100%);
}

.bg-light {
  background-color: #f8fafc;
}

.bg-disabled {
  background-color: #f1f5f9 !important;
}

.letter-spacing-1 {
  letter-spacing: 0.05em;
}
</style>
