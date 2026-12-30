<script setup>
import TpvHeaderBar from "@/components/tpv/TpvHeaderBar.vue";
import TpvOpenQuotationsDrawer from "@/components/tpv/TpvOpenQuotationsDrawer.vue";
import TpvOrderMainSection from "@/components/tpv/TpvOrderMainSection.vue";
import TpvCatalogSection from "@/components/tpv/TpvCatalogSection.vue";
import TpvZoomSection from "@/components/tpv/TpvZoomSection.vue";
import TpvDialogsContainer from "@/components/tpv/TpvDialogsContainer.vue";
import TpvRestaurantWorkspace from "@/components/tpv/restaurant/TpvRestaurantWorkspace.vue";
import DishModifiersSelectDialog from "@/components/dialogs/DishModifiersSelectDialog.vue";
import TpvVariantSelectorDialog from "@/components/tpv/TpvVariantSelectorDialog.vue";
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { useAuthStore } from "@/stores/auth";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { roundUpToNearestHundred } from "@/utils/roundUpToNearesHundred.js";
import { useTpvRates } from "@/composables/useTpvRates";
import { useTpvBarcode } from "@/composables/useTpvBarcode";
import { useTpvPromotions } from "@/composables/useTpvPromotions";
import { formatOrderItemForFrontend, getItemPriceByCurrency } from "@/composables/useTpvItemFormatter";
import { useTpvClientManager } from "@/composables/useTpvClientManager";
import { useTpvCalculations } from "@/composables/useTpvCalculations";
import { useTpvOrderManager } from "@/composables/useTpvOrderManager";
import { useTpvCatalog } from "@/composables/useTpvCatalog";
import { useTpvDishes } from "@/composables/useTpvDishes";
import { useTpvPacks } from "@/composables/useTpvPacks";
import { useTpvRestaurantOrders } from "@/composables/useTpvRestaurantOrders";
import { useTpvCart } from "@/composables/useTpvCart";
import { useTpvPrintManager } from "@/composables/useTpvPrintManager";
import { useTpvQuotations } from "@/composables/useTpvQuotations";
import { useTpvState } from "@/composables/useTpvState";
import { useTpvInit } from "@/composables/useTpvInit";
import { useTpvKeyboardShortcuts } from "@/composables/useTpvKeyboardShortcuts";
import { computed, onMounted, ref, watch } from "vue";

// ─── Stores ───────────────────────────────────────────────────────────────────
const brandingStore = useBrandingStore();
const authStore = useAuthStore();
const currentUser = computed(() => authStore.user);

// ─── Modificadores de platos en TPV ──────────────────────────────────────────
const showDishModifiersModal = ref(false);
const selectedDishForModifiers = ref(null);
const selectedDishQtyForModifiers = ref(1);
const selectedDishInitialModifiers = ref([]);
const selectedDishInitialNotes = ref("");
const selectedDishOrderDetailId = ref(null);

const onAddDishRequested = ({ dish, quantity = 1, modifiers = [], notes = null, orderDetailId = null }) => {
  if (
    modifiers.length === 0 &&
    !orderDetailId &&
    Array.isArray(dish?.modifier_groups) &&
    dish.modifier_groups.length > 0
  ) {
    selectedDishForModifiers.value = dish;
    selectedDishQtyForModifiers.value = Math.max(1, Number(quantity) || 1);
    selectedDishInitialModifiers.value = [];
    selectedDishInitialNotes.value = "";
    selectedDishOrderDetailId.value = null;
    showDishModifiersModal.value = true;
    return;
  }

  handleAddDishToOrder({ dish, quantity, modifiers, notes, orderDetailId });
};

const onEditDishModifiersRequested = async (orderItem) => {
  if (!orderItem?.dish_id) return;
  let dish = (dishes.value || []).find((d) => d.id === orderItem.dish_id);
  if (!dish) {
    try {
      const { data } = await axios.get(`/dishes/${orderItem.dish_id}`);
      dish = data.data || data;
    } catch {
      return;
    }
  }
  selectedDishForModifiers.value = dish;
  selectedDishQtyForModifiers.value = Math.max(1, Number(orderItem.selectedQuantity) || 1);
  selectedDishInitialModifiers.value = orderItem.modifiers || [];
  selectedDishInitialNotes.value = orderItem.notes || "";
  selectedDishOrderDetailId.value = orderItem.order_detail_id || null;
  showDishModifiersModal.value = true;
};

// ─── Configuración del TPV (platos, restaurante, deportes) ───────────────────
const {
  enableDishes,
  enableZoom,
  isRestaurant,
  isSportsRental,
  isSpecialTaxpayer,
  allForeignSalesSpe,
  fiscalMode,
  dishes,
  dishesLoading,
  dishFilterQuery,
  selectedDishCategory,
  dishCategories,
  filteredDishes,
  fetchGeneralSettings: fetchGeneralSettingsComposable,
  fetchDishes,
} = useTpvDishes();

// activeTab controla qué sección está visible para fetchGeneralSettings
const activeTab = ref(0);
const fetchGeneralSettings = () => fetchGeneralSettingsComposable(activeTab);

watch(
  isRestaurant,
  (active) => {
    if (active) {
      fetchDishes();
    }
  },
  { immediate: true }
);

// ─── Estado centralizado del TPV ──────────────────────────────────────────────
const {
  isSimpleTpv,
  defaultCurrency,
  selectedDisplayCurrency,
  foreignOrdersCount,
  isFinishingOrder,
  isCurrencyChanging,
  activeReservationId,
  showRegisterClientModal,
  selectedClient,
  isLoadingInitialOrder,
  showBuysModal,
  hasOpenOrder,
  openOrderData,
  orderData,
  reservedOrderData,
  pendingOpenOrder,
  pendingQuotationProducts,
  orderItems,
  page,
  itemsPerPage,
  sortBy,
  orderBy,
  filterSearchQuery,
  selectedLaboratory,
  selectedOrigin,
  stockStatusFilter,
  isStrictSearch,
  discount,
  discountMinProducts,
  discountMaxProducts,
  selectedCategory,
  currentGroupId,
  tableOptions,
} = useTpvState({ brandingStore, isRestaurant, isSportsRental });

// ─── Tasas de cambio ──────────────────────────────────────────────────────────
const { exchangeRates, getEffectiveRate, fetchExchangeRates } = useTpvRates(
  brandingStore,
  isRestaurant,
  isSportsRental,
);

// ─── Descuentos y promociones ─────────────────────────────────────────────────
const {
  activeDoctorOffers,
  loadingDoctorOffers,
  activePrescriptionOffers,
  loadingPrescriptionOffers,
  activeCompanyOffers,
  loadingCompanyOffers,
  selectedDoctorOffer,
  prescriptionFile,
  selectedCompany,
  selectedCompanyId,
  selectedDiscountType,
  currentPrescriptionDiscountPercentage,
  currentGlobalDiscountDetails,
  fetchDoctorOffers,
  fetchPrescriptionOffers,
  fetchCompanyOffers,
  validateAndApplyDoctorDiscount,
  validateAndApplyPrescriptionDiscount,
  validateAndApplyCompanyDiscount,
  handlePrescriptionFileSelected,
  handleDoctorDiscountSelected,
  handleCompanyDiscountSelected,
} = useTpvPromotions({ orderItems, selectedClient });

// ─── Cálculos de totales ──────────────────────────────────────────────────────
const {
  totalEligibleAmount,
  totalCompanyDiscountAmount,
  totalDoctorDiscountAmount,
  totalRecipeDiscountAmount,
  totalExpirationDiscountAmount,
  totalProductsAmount,
  totalIVAAmount,
  totalOrderAmount,
  appliesSpecialTax,
  specialTaxAmount,
  totalOrderAmountWithspecialTaxAmount,
  totalOrderCost,
  totalOrderAmountSinDiscount,
  totalSPESavings,
  totalAmountBs,
  totalAmountUsd,
  totalAmountCop,
  updateOrderTotalsInBackend,
} = useTpvCalculations({
  orderItems,
  selectedDisplayCurrency,
  selectedClient,
  isSpecialTaxpayer,
  fiscalMode,
  selectedDiscountType,
  selectedCompanyId,
  activeCompanyOffers,
  selectedDoctorOffer,
  currentPrescriptionDiscountPercentage,
  getItemPriceByCurrency,
  openOrderData,
  hasOpenOrder,
  isFinishingOrder,
});

// ─── Catálogo de productos ────────────────────────────────────────────────────
const {
  products,
  totalProduct,
  loading,
  laboratories,
  origins,
  categories,
  isLoadingFilters,
  fetchProducts,
  fetchSelectOptions,
  handleClearFilters,
  handleClearSortOrder,
  updateTableOptions,
  handleSort,
  fetchGroupProducts,
  fetchFailuresProducts,
  handleBackFromGroupView,
  handleExternalSort,
} = useTpvCatalog({
  filterSearchQuery,
  selectedLaboratory,
  selectedOrigin,
  selectedCategory,
  stockStatusFilter,
  isStrictSearch,
  sortBy,
  orderBy,
  page,
  itemsPerPage,
  currentGroupId,
  tableOptions,
});

// ─── Carrito / items ──────────────────────────────────────────────────────────
const {
  updateOrderItemQuantity,
  handleSaveOrderItemNote,
  addProductToOrder,
  addDishToOrder,
  handleAddDishToOrder,
} = useTpvCart({
  hasOpenOrder,
  openOrderData,
  orderItems,
  selectedDisplayCurrency,
  brandingStore,
  addOrden: (...args) => addOrden(...args),
  fetchOpenOrder: (...args) => fetchOpenOrder(...args),
  getItemPriceByCurrency,
  formatOrderItemForFrontend,
  selectedDiscountType,
  selectedDoctorOffer,
  prescriptionFile,
  activePrescriptionOffers,
  validateAndApplyDoctorDiscount,
  validateAndApplyPrescriptionDiscount,
});

// ─── Pedidos restaurante / reservaciones ──────────────────────────────────────
const {
  pedidosList,
  loadingPedidos,
  showPedidosModal,
  fetchPedidosList,
  openPedidosModal,
  selectPedido,
  selectReservation,
  handleNoShow,
} = useTpvRestaurantOrders({
  isLoadingInitialOrder,
  hasOpenOrder,
  openOrderData,
  reservedOrderData,
  selectedClient,
  selectedDisplayCurrency,
  defaultCurrency,
  orderItems,
  isSportsRental,
  fetchOpenOrder: (...args) => fetchOpenOrder(...args),
  formatOrderItemForFrontend,
  getEffectiveRate,
});

// ─── Gestión de la orden ──────────────────────────────────────────────────────
const {
  addOrden,
  fetchOpenOrder,
  reservedOrderCliente,
  handleCurrencyChanged,
  cancelarOrder,
  reserverOrder,
  removeOrderItem,
  handleBuysCompletion,
  addReserverOrder,
  finalizeAndCheckPending,
} = useTpvOrderManager({
  hasOpenOrder,
  openOrderData,
  reservedOrderData,
  selectedClient,
  selectedDisplayCurrency,
  defaultCurrency,
  orderItems,
  isFinishingOrder,
  isCurrencyChanging,
  showBuysModal,
  totalOrderAmountWithspecialTaxAmount,
  totalOrderAmount,
  appliesSpecialTax,
  specialTaxAmount,
  currentUser,
  isRestaurant,
  isSportsRental,
  fetchPedidosList: () => fetchPedidosList(),
  updateOrderTotalsInBackend: () => updateOrderTotalsInBackend(),
  getItemPriceByCurrency,
  roundUpToNearestHundred,
  selectedDiscountType,
  selectedCompanyId,
  activeCompanyOffers,
  selectedDoctorOffer,
  prescriptionFile,
  activePrescriptionOffers,
  currentPrescriptionDiscountPercentage,
  isLoadingInitialOrder,
  foreignOrdersCount,
  getEffectiveRate,
  formatOrderItemForFrontend,
});

// ─── Cotizaciones ─────────────────────────────────────────────────────────────
const showQuotationsModal = ref(false);
const openQuotationsCount = ref(0);
const quotationsDrawerRef = ref(null);

const showQuotationsBar = computed(() => {
  const flow = String(brandingStore.settings?.tpv_sales_flow || "classic");
  const enabled = brandingStore.settings?.enable_quotations !== false;
  return enabled || flow === "pre_quotation" || flow === "hybrid";
});

const fetchOpenQuotationsCount = async () => {
  if (!showQuotationsBar.value) return;
  try {
    const response = await axios.get("/tpv/quotations/today", {
      params: { status: "open", itemsPerPage: 1 },
    });
    openQuotationsCount.value = Number(response.data?.counts?.open || 0);
  } catch {
    // Silencioso en carga de contador
  }
};

const handleCountsUpdated = (newCounts) => {
  openQuotationsCount.value = Number(newCounts?.open || 0);
};

const handleCheckoutFromDrawer = async (quotationId) => {
  const loaded = await handleLoadQuotation(quotationId);
  if (loaded) {
    showQuotationsModal.value = false;
  }
};

onMounted(() => {
  fetchOpenQuotationsCount();
});

const {
  handleLoadQuotation,
  handleReopenActiveQuotation,
  handleIdentifyAndStart,
  handleAddQuotationProducts,
} = useTpvQuotations({
  addOrden,
  selectedClient,
  selectedDisplayCurrency,
  openOrderData,
  hasOpenOrder,
  orderItems,
  pendingQuotationProducts,
  verifyClient: (val) => verifyClient(val),
  addProductToOrder,
  fetchProducts,
  fetchOpenOrder: () => fetchOpenOrder(),
  onQuotationsChanged: () => {
    fetchOpenQuotationsCount();
    quotationsDrawerRef.value?.fetchQuotations?.(true);
  },
});

// ─── Gestión de clientes ──────────────────────────────────────────────────────
const {
  clientIdentification,
  companies,
  newClientFormData,
  newClientFormErrors,
  consultAllcomapanies,
  clearFormErrors,
  handleCloseRegisterModal,
  handleSaveNewClient,
  handleEditCliente,
  verifyClient,
} = useTpvClientManager({
  selectedClient,
  showRegisterClientModal,
  hasOpenOrder,
  openOrderData,
  selectedDisplayCurrency,
  addOrden,
  handleAddQuotationProducts,
  pendingQuotationProducts,
});

// ─── Packs de productos ───────────────────────────────────────────────────────
const {
  showPackDetailsModal,
  selectedPack,
  handleViewPackDetails,
  handleAddPackToOrder,
} = useTpvPacks({
  orderItems,
  loading,
  updateOrderItemQuantity,
  addProductToOrder,
  fetchOpenOrder,
});

// ─── Código de barras ─────────────────────────────────────────────────────────
const barcodeVariantSelector = ref({
  show: false,
  product: null,
});

const { barcodeSearchQuery, barcodeInputTimer } = useTpvBarcode({
  addProductToOrder,
  onSelectVariantRequired: (product) => {
    barcodeVariantSelector.value = { show: true, product };
  },
});

// ─── Impresión de tickets ─────────────────────────────────────────────────────
const {
  isPrinting,
  itemsToPrint,
  TotalToPrint,
  speSurchargeAmountPrint,
  paymentsForPrint,
  changeAmountForPrint,
  changeAmountOriginForPrint,
  creditAmountForPrint,
  creditForPrint,
  recipeDiscountForPrint,
  doctorDiscountForPrint,
  companyDiscountForPrint,
  discountTypeForPrint,
  expirationDiscountForPrint,
  speSurchargeAmount,
  itemsForTicket,
  printTickeCompletion,
  printFiscalPNP,
} = useTpvPrintManager({
  orderData,
  isSpecialTaxpayer,
  currentGlobalDiscountDetails,
  selectedDisplayCurrency,
  finalizeAndCheckPending,
  brandingStore,
  getEffectiveRate,
});

// Mantener los ítems para el ticket térmico siempre sincronizados con la orden activa
watch(
  orderItems,
  (newItems) => {
    if (Array.isArray(newItems)) {
      itemsToPrint.value = newItems;
    }
  },
  { immediate: true, deep: true }
);

// ─── Control del modal de cobro ───────────────────────────────────────────────
const skipFiscalForCheckout = ref(false);
const openBuysModal = (options = null) => {
  skipFiscalForCheckout.value = Boolean(options?.skipFiscal);
  showBuysModal.value = true;
};
const closeBuysModal = () => {
  showBuysModal.value = false;
  skipFiscalForCheckout.value = false;
};
const isFlashSubmitting = ref(false);
const handleFlashCheckout = async ({ method = null, currency = null } = {}) => {
  if (isFlashSubmitting.value || isFinishingOrder.value) return;
  if (!openOrderData.value?.id || !orderItems.value?.length) {
    toast.error('Agrega al menos un producto o plato antes de cobrar.');
    return;
  }

  isFlashSubmitting.value = true;
  isFinishingOrder.value = true;
  try {
    const rawCurrency = String(currency || selectedDisplayCurrency.value || 'USD').toUpperCase();
    const targetCurrency = rawCurrency === 'VES' ? 'BS' : rawCurrency;
    // Normalizar método específico de efectivo por moneda para cuadrar el cierre de caja
    const resolvedMethod = (!method || method === 'cash')
      ? (targetCurrency === 'BS' ? 'cash_bs' : targetCurrency === 'USD' ? 'cash_usd' : 'cash_cop')
      : method;
    // Si el comercio NO es Contribuyente Especial, IGTF es false y 0.
    const foreignTaxApplies = Boolean(
      (isSpecialTaxpayer.value || allForeignSalesSpe.value) &&
      fiscalMode.value === 'activa'
    );
    const appliesSpe = foreignTaxApplies && (targetCurrency === 'USD' || targetCurrency === 'COP');

    let flashTotal = 0;
    if (targetCurrency === 'COP') {
      flashTotal = Number(totalAmountCop.value || 0);
      if (flashTotal <= 0) {
        const rateCop = getEffectiveRate('USD', 'COP') || 4000;
        flashTotal = roundUpToNearestHundred(Number(totalAmountUsd.value || 0) * rateCop);
      }
    } else if (targetCurrency === 'BS') {
      flashTotal = Number(totalAmountBs.value || 0);
    } else {
      flashTotal = Number(totalAmountUsd.value || 0);
    }

    if (flashTotal <= 0 || isNaN(flashTotal)) {
      toast.error('El monto total calculado para cobro Flash es inválido.');
      return;
    }

    let speAmount = 0;
    if (appliesSpe) {
      if (selectedDisplayCurrency.value === targetCurrency && Number(specialTaxAmount.value) > 0) {
        speAmount = Number(specialTaxAmount.value);
      } else {
        const baseWithoutIgtf = flashTotal / 1.03;
        speAmount = targetCurrency === 'COP'
          ? roundUpToNearestHundred(baseWithoutIgtf * 0.03)
          : parseFloat((baseWithoutIgtf * 0.03).toFixed(2));
      }
    }

    const mappedItems = (orderItems.value || []).map((item) => {
      const isCop = targetCurrency === 'COP';
      const isBs = targetCurrency === 'BS';
      const itemPriceInCurrency = isCop
        ? (item.price_cop ?? item.price)
        : isBs
          ? (item.price_bs ?? item.price)
          : item.price;
      const itemBeforeDiscountInCurrency = isCop
        ? (item.original_price_cop ?? item.base_price_cop ?? item.price_cop ?? item.price_before_discount ?? item.price)
        : isBs
          ? (item.original_price_bs ?? item.base_price_bs ?? item.price_bs ?? item.price_before_discount ?? item.price)
          : (item.price_before_discount || item.basePrice || item.price);

      return {
        order_detail_id: item.order_detail_id || item.id,
        product_id: item.product_id || null,
        dish_id: item.dish_id || null,
        quantity: item.selectedQuantity || item.quantity,
        price: itemPriceInCurrency,
        price_before_discount: itemBeforeDiscountInCurrency,
        price_bs: item.price_bs,
        price_before_discount_bs: item.price_before_discount_bs || item.base_price_bs,
        discount_percentage: item.discount_percentage,
        discount_type: item.discount_type,
        discount_source_id: item.discount_source_id,
      };
    });

    const validPayments = [
      {
        method: resolvedMethod,
        amount: flashTotal,
        reference: null,
        currency: targetCurrency,
      },
    ];

    const payload = {
      order_id: openOrderData.value.id,
      client_id: selectedClient.value?.id ?? openOrderData.value?.client_id ?? null,
      payments: validPayments,
      items: mappedItems,
      total_amount: flashTotal,
      changeAmount: 0,
      changeAmountInCop: 0,
      changeAmountUSD: 0,
      change_currency_mode: targetCurrency,
      change_delivered_usd: 0,
      change_delivered_cop: 0,
      currency: targetCurrency,
      applies_spe_tax: appliesSpe,
      spe_tax_amount: speAmount,
      skip_fiscal: false,
    };

    const completedOrderId = openOrderData.value.id;
    const response = await axios.post(`/tpv/orders/${completedOrderId}/complete`, payload);
    const isSuccess = response.data?.status === 'success' || response.data?.success === true || response.status === 200;

    if (isSuccess) {
      const resData = response.data?.data || response.data;
      const completedOrder = resData.orderCompletada || resData.order || openOrderData.value;

      // Preparar datos del ticket y cerrar la comanda de inmediato sin depender de pop-ups de impresión
      TotalToPrint.value = flashTotal;
      paymentsForPrint.value = validPayments;
      changeAmountForPrint.value = 0;
      changeAmountOriginForPrint.value = 0;
      creditForPrint.value = false;
      creditAmountForPrint.value = 0;

      finalizeAndCheckPending();
      toast.success(`Cobro rápido (${targetCurrency}) completado. Orden #${completedOrderId} cerrada.`);

      // Imprimir en segundo plano sin bloquear ni revertir el cierre si el navegador bloquea el pop-up
      printTickeCompletion(completedOrder).catch((err) => {
        console.warn('[TPV] Impresión omitida en cobro rápido:', err);
      });
    } else {
      toast.error(response.data?.message || 'Error al procesar el cobro Flash.');
    }
  } catch (error) {
    console.error('[TPV] Error en cobro Flash:', error);
    toast.error(error.response?.data?.message || error.response?.data?.error || 'Error al procesar el cobro Flash.');
  } finally {
    isFlashSubmitting.value = false;
    isFinishingOrder.value = false;
  }
};

// ─── Control de Pestaña Principal (Catálogo vs Zoom) ─────────────────────────
const isZoomActive = computed(() => Boolean(enableZoom.value || brandingStore.settings?.enable_zoom));
const currentTpvTab = ref("catalog");

watch(isZoomActive, (active) => {
  if (!active && currentTpvTab.value === 'zoom') {
    currentTpvTab.value = 'catalog';
  }
});

const handleZoomItemAdded = async (zoomData = null) => {
  const targetCurrency = zoomData?.selected_currency || zoomData?.order?.currency;
  if (targetCurrency) {
    selectedDisplayCurrency.value = String(targetCurrency).toUpperCase();
  }
  await fetchOpenOrder();
  if (targetCurrency) {
    selectedDisplayCurrency.value = String(targetCurrency).toUpperCase();
  }
};

// ─── Atajos de teclado (F12 = cobrar, Esc = cerrar modal, Alt + letra) ────────
useTpvKeyboardShortcuts({
  openBuysModal,
  closeBuysModal,
  showBuysModal,
  hasOpenOrder,
  showRegisterClientModal,
  cancelarOrder,
  selectedDisplayCurrency,
  handleCurrencyChanged: (currency) => handleCurrencyChanged(currency, isCurrencyChanging),
  isCurrencyChanging,
  onSelectPaymentMethod: (method, currency) => {
    if (showBuysModal.value) {
      // Disparado directamente a la reactividad de Vue
      const eventBus = document.querySelector('.buys-modal-dialog')
      if (eventBus) {
        const btn = eventBus.querySelector(`button[data-shortcut="${method}"]`)
        if (btn) btn.click()
      }
    }
  },
  onCompletePurchase: () => {
    const checkoutBtn = document.querySelector('.checkout-btn')
    if (checkoutBtn && !checkoutBtn.disabled) checkoutBtn.click()
  },
});


// ─── Inicialización ───────────────────────────────────────────────────────────
useTpvInit({
  authStore,
  brandingStore,
  fetchGeneralSettings,
  fetchExchangeRates,
  sortBy,
  orderBy,
  tableOptions,
  selectedDisplayCurrency,
  defaultCurrency,
  fetchOpenOrder,
  hasOpenOrder,
  addOrden,
  selectedClient,
  fetchCompanyOffers,
  selectedDiscountType,
  selectedCompany,
  isLoadingInitialOrder,
  fetchSelectOptions,
  fetchProducts,
  consultAllcomapanies,
  fetchDoctorOffers,
  fetchPrescriptionOffers,
  barcodeInputTimer,
});
</script>

<template>
  <div>
    <TpvHeaderBar
      :is-currency-changing="isCurrencyChanging"
      :is-loading-initial-order="isLoadingInitialOrder"
      :is-restaurant="isRestaurant"
      :is-sports-rental="isSportsRental"
      :pedidos-list="pedidosList || []"
      :show-quotations-bar="showQuotationsBar"
      :open-quotations-count="openQuotationsCount"
      :active-quotation-id="openOrderData?.quotation_id || null"
      @select-pedido="selectPedido"
      @select-reservation="selectReservation"
      @handle-no-show="handleNoShow"
      @open-quotations-modal="showQuotationsModal = true"
      @reopen-active-quotation="handleReopenActiveQuotation"
    />

    <!-- Workspace Dedicado para Modo Restaurante -->
    <TpvRestaurantWorkspace
      v-if="isRestaurant"
      :dishes="dishes || []"
      :dishes-loading="dishesLoading"
      :dish-categories="dishCategories || []"
      :products="products || []"
      :products-loading="loading"
      :is-loading-initial-order="isLoadingInitialOrder"
      :has-open-order="hasOpenOrder"
      :open-order-data="openOrderData"
      :order-items="orderItems || []"
      :selected-client="selectedClient"
      :selected-display-currency="selectedDisplayCurrency || 'USD'"
      :exchange-rates="exchangeRates"
      :total-products-amount="totalProductsAmount || 0"
      :total-iva-amount="totalIVAAmount || 0"
      :total-order-amount="totalOrderAmount || 0"
      :is-flash-submitting="isFlashSubmitting"
      @add-dish="onAddDishRequested"
      @add-product="addProductToOrder"
      @search-products="(q) => { filterSearchQuery = q; page = 1; }"
      @currency-changed="(c) => handleCurrencyChanged(c, isCurrencyChanging)"
      @update-quantity="updateOrderItemQuantity"
      @remove-item="(item) => removeOrderItem(item.product_id, item.order_detail_id)"
      @edit-dish-modifiers="onEditDishModifiersRequested"
      @open-buys-modal="openBuysModal"
      @flash-checkout="handleFlashCheckout"
      @reserver-order="reserverOrder"
      @cancelar-order="cancelarOrder"
      @open-pedidos-modal="openPedidosModal"
      @start-quick-order="() => handleIdentifyAndStart('99999999')"
      @edit-client="handleEditCliente"
      @assign-client="verifyClient"
      @refresh-order="fetchOpenOrder"
    />

    <!-- Workspace Farmacia / Retail / Deportes (Intacto) -->
    <template v-else>
      <TpvOrderMainSection
      :is-loading-initial-order="isLoadingInitialOrder"
      :has-open-order="hasOpenOrder"
      :is-simple-tpv="isSimpleTpv"
      v-model:barcode-search-query="barcodeSearchQuery"
      :order-items="orderItems || []"
      :open-order-data="openOrderData"
      :reserved-order-data="reservedOrderData"
      :total-products-amount="totalProductsAmount || 0"
      :total-iva-amount="totalIVAAmount || 0"
      :total-order-amount="totalOrderAmount || 0"
      :total-company-discount-amount="totalCompanyDiscountAmount || 0"
      :total-doctor-discount-amount="totalDoctorDiscountAmount || 0"
      :total-recipe-discount-amount="totalRecipeDiscountAmount || 0"
      :total-expiration-discount-amount="totalExpirationDiscountAmount || 0"
      :selected-client="selectedClient"
      :exchange-rates="exchangeRates"
      :selected-display-currency="selectedDisplayCurrency || 'USD'"
      v-model:selected-discount-type="selectedDiscountType"
      :active-doctor-offers="activeDoctorOffers || []"
      :current-prescription-discount-percentage="currentPrescriptionDiscountPercentage || 0"
      :active-company-offers="activeCompanyOffers || []"
      :current-global-discount-details="currentGlobalDiscountDetails"
      :is-special-taxpayer="isSpecialTaxpayer || false"
      :is-restaurant="isRestaurant"
      :is-sports-rental="isSportsRental"
      :is-flash-submitting="isFlashSubmitting"
      v-model:client-identification="clientIdentification"
      @handle-currency-changed="handleCurrencyChanged"
      @update-order-item-quantity="updateOrderItemQuantity"
      @remove-order-item="removeOrderItem"
      @cancelar-order="cancelarOrder"
      @reserver-order="reserverOrder"
      @open-buys-modal="openBuysModal"
      @handle-add-quotation-products="handleAddQuotationProducts"
      @add-reserver-order="addReserverOrder"
      @handle-doctor-discount-selected="handleDoctorDiscountSelected"
      @handle-prescription-file-selected="handlePrescriptionFileSelected"
      @handle-company-discount-selected="handleCompanyDiscountSelected"
      @handle-add-pack-to-order="handleAddPackToOrder"
      @handle-edit-cliente="handleEditCliente"
      @assign-client="verifyClient"
      @handle-save-order-item-note="handleSaveOrderItemNote"
      @handle-flash-checkout="handleFlashCheckout"
      @verify-client="verifyClient"
      @handle-identify-and-start="handleIdentifyAndStart"
      @open-pedidos-modal="openPedidosModal"
      @handle-load-quotation="handleLoadQuotation"
    />

    <!-- Selector de Sección Inferior: Catálogo vs Zoom (Visible solo si Zoom está activo en configuración) -->
    <div v-if="isZoomActive" class="d-flex align-center justify-space-between mb-4 border-b pb-2 flex-wrap gap-2">
      <VTabs
        v-model="currentTpvTab"
        color="primary"
        density="compact"
        class="rounded-lg"
      >
        <VTab value="catalog" class="font-weight-bold text-uppercase">
          <VIcon start icon="tabler-building-store" size="18" />
          Catálogo de Productos
        </VTab>
        <VTab value="zoom" class="font-weight-bold text-uppercase">
          <VIcon start icon="tabler-truck-delivery" size="18" />
          Zoom
        </VTab>
      </VTabs>
    </div>

    <!-- Sección de Envíos Zoom -->
    <TpvZoomSection
      v-if="isZoomActive && currentTpvTab === 'zoom'"
      :exchange-rates="exchangeRates"
      :selected-display-currency="selectedDisplayCurrency"
      :has-open-order="hasOpenOrder"
      :selected-client="selectedClient"
      @zoom-item-added="handleZoomItemAdded"
      @open-buys-modal="openBuysModal"
    />

    <!-- Sección de Catálogo de Productos -->
    <TpvCatalogSection
      v-show="!isZoomActive || currentTpvTab === 'catalog'"
      v-model:filter-search-query="filterSearchQuery"
      v-model:selected-laboratory="selectedLaboratory"
      v-model:selected-origin="selectedOrigin"
      v-model:selected-category="selectedCategory"
      v-model:stock-status-filter="stockStatusFilter"
      v-model:is-strict-search="isStrictSearch"
      :laboratories="laboratories || []"
      :origins="origins || []"
      :categories="categories || []"
      :is-restaurant="isRestaurant || false"
      :is-loading-filters="isLoadingFilters || false"
      :sort-by="sortBy"
      :order-by="orderBy"
      @handle-clear-filters="handleClearFilters"
      @handle-clear-sort-order="handleClearSortOrder"
      @handle-external-sort="handleExternalSort"
      @handle-back-from-group-view="handleBackFromGroupView"
      :products="products || []"
      :loading="loading"
      :total-product="totalProduct || 0"
      v-model:items-per-page="itemsPerPage"
      v-model:page="page"
      :discount-min-products="discountMinProducts || 0"
      :discount-max-products="discountMaxProducts || 0"
      :discount="discount || 0"
      :order-items="orderItems || []"
      :table-options="tableOptions"
      :exchange-rates="exchangeRates"
      :selected-display-currency="selectedDisplayCurrency"
      @update-table-options="updateTableOptions"
      @add-product-to-order="addProductToOrder"
      @handle-add-dish-to-order="onAddDishRequested"
      @fetch-group-products="fetchGroupProducts"
      @fetch-failures-products="fetchFailuresProducts"
      @handle-view-pack-details="handleViewPackDetails"
      @handle-add-pack-to-order="handleAddPackToOrder"
    />
    </template>

    <TpvDialogsContainer
      v-model:showPackDetailsModal="showPackDetailsModal"
      :selectedPack="selectedPack"
      :companies="companies"
      v-model:showRegisterClientModal="showRegisterClientModal"
      :newClientFormData="newClientFormData"
      :newClientFormErrors="newClientFormErrors"
      @handleCloseRegisterModal="handleCloseRegisterModal"
      @handleSaveNewClient="handleSaveNewClient"
      @clearFormErrors="clearFormErrors"
      v-model:showBuysModal="showBuysModal"
      :skip-fiscal="skipFiscalForCheckout"
      :orderItems="orderItems"
      :openOrderData="openOrderData"
      :isFinishingOrder="isFinishingOrder"
      :totalOrderAmount="totalOrderAmount"
      :totalAmountUsd="totalAmountUsd"
      :totalAmountBs="totalAmountBs"
      :totalAmountCop="totalAmountCop"
      :selectedDisplayCurrency="selectedDisplayCurrency"
      @closeBuysModal="closeBuysModal"
      @handleBuysCompletion="handleBuysCompletion"
      :totalCompanyDiscountAmount="totalCompanyDiscountAmount"
      :selectedDiscountType="selectedDiscountType"
      :totalDoctorDiscountAmount="totalDoctorDiscountAmount"
      :totalRecipeDiscountAmount="totalRecipeDiscountAmount"
      :totalExpirationDiscountAmount="totalExpirationDiscountAmount"
      :activeDoctorOffers="activeDoctorOffers"
      :currentPrescriptionDiscountPercentage="currentPrescriptionDiscountPercentage"
      :activeCompanyOffers="activeCompanyOffers"
      :currentGlobalDiscountDetails="currentGlobalDiscountDetails"
      :isSpecialTaxpayer="isSpecialTaxpayer"
      :allForeignSalesSpe="allForeignSalesSpe"
      :foreignOrdersCount="foreignOrdersCount"
      @printTickeCompletion="(order) => printTickeCompletion(order)"
      @printFiscalPNP="printFiscalPNP"
      @finalizeAndCheckPending="finalizeAndCheckPending"
      :isPrinting="isPrinting"
      :orderData="orderData"
      :itemsForTicket="itemsForTicket"
      :TotalToPrint="TotalToPrint"
      :paymentsForPrint="paymentsForPrint"
      :changeAmountForPrint="changeAmountForPrint"
      :changeAmountOriginForPrint="changeAmountOriginForPrint"
      :creditAmountForPrint="creditAmountForPrint"
      :creditForPrint="creditForPrint"
      :companyDiscountForPrint="companyDiscountForPrint"
      :discountTypeForPrint="discountTypeForPrint"
      :doctorDiscountForPrint="doctorDiscountForPrint"
      :recipeDiscountForPrint="recipeDiscountForPrint"
      :speSurchargeAmountPrint="speSurchargeAmountPrint"
      v-model:showPedidosModal="showPedidosModal"
      :pedidosList="pedidosList"
      :loadingPedidos="loadingPedidos"
      @selectPedido="selectPedido"
    />

    <DishModifiersSelectDialog
      v-model="showDishModifiersModal"
      :dish="selectedDishForModifiers"
      :initial-quantity="selectedDishQtyForModifiers"
      :initial-modifiers="selectedDishInitialModifiers"
      :initial-notes="selectedDishInitialNotes"
      :order-detail-id="selectedDishOrderDetailId"
      :selected-display-currency="selectedDisplayCurrency || 'USD'"
      :exchange-rates="exchangeRates"
      @confirm="handleAddDishToOrder"
    />

    <TpvVariantSelectorDialog
      v-model="barcodeVariantSelector.show"
      :product="barcodeVariantSelector.product"
      :currency="selectedDisplayCurrency || 'USD'"
      :exchange-rates="exchangeRates"
      :initial-quantity="1"
      @confirm="addProductToOrder"
    />

    <TpvOpenQuotationsDrawer
      ref="quotationsDrawerRef"
      v-model="showQuotationsModal"
      :current-user-id="currentUser?.id || null"
      :is-processing="isFinishingOrder"
      @checkout-quotation="handleCheckoutFromDrawer"
      @counts-updated="handleCountsUpdated"
    />
  </div>
</template>

<style scoped>
/* Tarjetas de platos en el menú del restaurante */
.dish-card {
  transition: transform 0.18s ease, box-shadow 0.18s ease;
  cursor: pointer;
}
.dish-card:hover {
  transform: translateY(-3px);
  box-shadow: 0 6px 20px rgba(0, 0, 0, 0.15) !important;
}
.dish-card--inactive {
  opacity: 0.55;
  filter: grayscale(40%);
}
</style>
