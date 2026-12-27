<script setup>
import { computed, ref, watch } from "vue";
import { storeToRefs } from "pinia";
import axios from "@/plugins/axios";
import { formatPrice, formatDateSimple, parseLocalDate } from "@/utils/formatters";
import VueApexCharts from "vue3-apexcharts";
import { useDisplay, useTheme } from "vuetify";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductFormatting } from "@/composables/useProductFormatting";
import { useProductPermissions } from "@/composables/useProductPermissions";

const props = defineProps({
  modelValue: { type: Boolean, required: true },
  product: { type: Object, default: null },
});

const emit = defineEmits(["update:modelValue"]);

const { xs } = useDisplay();
const theme = useTheme();
const themeColors = computed(() => theme.current.value.colors);

const brandingStore = useBrandingStore();
const {
  isPharmacy,
  isRestaurant,
  isMiniMarket,
  isSportsRental,
  isSaasAdmin,
  labels,
} = storeToRefs(brandingStore);

const {
  showStock,
  showExpirations,
  showLots,
  showLocations,
  formatPrimaryStock,
  formatPriceWithCurrency,
  getMergedLots,
} = useProductFormatting();

const { canViewPrice, canViewCost } = useProductPermissions();

const activeTab = ref("resumen");
const loading = ref(false);
const stats = ref(null);
const statsError = ref(null);

// Estado para carga bajo demanda de Historial de Precios (cacheado por product.id mientras el modal esté abierto)
const priceHistory = ref([]);
const priceHistorySummary = ref(null);
const loadingPriceHistory = ref(false);
const priceHistoryError = ref(null);
const loadedPriceHistoryForId = ref(null);

// Estado para carga bajo demanda del Resumen Regulatorio (solo farmacia, pestaña 3)
const regulatorySummary = ref(null);
const loadingRegulatory = ref(false);
const regulatoryError = ref(null);
const loadedRegulatoryForId = ref(null);

// Estado para carga bajo demanda de Rentabilidad y Comparativo de Droguerías (solo farmacia + canViewCost)
const profitabilityData = ref(null);
const loadingProfitability = ref(false);
const profitabilityError = ref(null);
const loadedProfitabilityForId = ref(null);

const chartOptions = computed(() => ({
  chart: {
    type: "area",
    toolbar: { show: true },
    zoom: { enabled: true },
    animations: {
      enabled: true,
      easing: "easeinout",
      speed: 600,
    },
  },
  dataLabels: { enabled: false },
  stroke: { curve: "smooth", width: 2 },
  markers: {
    size: 4,
    hover: { size: 6 },
  },
  fill: {
    type: "gradient",
    gradient: {
      shadeIntensity: 1,
      opacityFrom: 0.45,
      opacityTo: 0.05,
      stops: [0, 90, 100],
    },
  },
  xaxis: {
    categories: stats.value?.trend_chart?.labels || [],
    axisBorder: { show: false },
    axisTicks: { show: false },
    labels: {
      style: {
        colors: "rgba(var(--v-theme-on-surface), 0.45)",
        fontSize: "10px",
        fontWeight: 600,
      },
    },
  },
  yaxis: {
    labels: {
      style: {
        colors: "rgba(var(--v-theme-on-surface), 0.45)",
        fontSize: "10px",
        fontWeight: 600,
      },
    },
  },
  legend: {
    position: "top",
    horizontalAlign: "left",
    fontSize: "11px",
    fontWeight: 600,
    labels: {
      colors: "rgba(var(--v-theme-on-surface), 0.8)",
    },
    markers: { radius: 12 },
  },
  grid: {
    borderColor: "rgba(var(--v-border-color), 0.1)",
    strokeDashArray: 5,
  },
  colors: [
    themeColors.value.primary,
    themeColors.value.success,
    themeColors.value.error,
    themeColors.value.warning,
    themeColors.value.info,
    themeColors.value.secondary,
  ],
  tooltip: {
    theme: theme.current.value.dark ? "dark" : "light",
    shared: true,
    intersect: false,
  },
}));

const marketShareOptions = computed(() => ({
  chart: { type: "radialBar" },
  plotOptions: {
    radialBar: {
      startAngle: -135,
      endAngle: 135,
      hollow: { size: "70%" },
      dataLabels: {
        name: {
          fontSize: "13px",
          color: "rgba(var(--v-theme-on-surface), 0.6)",
          offsetY: -10,
          fontWeight: 600,
        },
        value: {
          offsetY: 5,
          fontSize: "22px",
          color: "rgba(var(--v-theme-on-surface), 0.87)",
          fontWeight: 800,
          formatter: (val) => `${val}%`,
        },
      },
    },
  },
  fill: {
    type: "gradient",
    gradient: {
      shade: "dark",
      shadeIntensity: 0.15,
      inverseColors: false,
      opacityFrom: 1,
      opacityTo: 1,
      stops: [0, 50, 65, 91],
    },
  },
  stroke: { dashArray: 4 },
  labels: ["Mkt Share"],
  colors: [themeColors.value.primary],
}));

const isIngredient = computed(() => {
  if (isMiniMarket.value) return false;
  if (typeof stats.value?.is_ingredient === "boolean") {
    return stats.value.is_ingredient;
  }
  return Boolean(props.product?.no_pvp === true || props.product?.no_pvp === 1 || props.product?.no_pvp === "1");
});

const showCompetitors = computed(() => {
  return !isMiniMarket.value && !isSaasAdmin.value && !isSportsRental.value && !isIngredient.value;
});

const series = computed(() => {
  let rawSeries = stats.value?.trend_chart?.series || [];

  if (isMiniMarket.value || isSaasAdmin.value || isSportsRental.value) {
    rawSeries = rawSeries.filter((s) => s.is_main === true);
  }

  if (!isIngredient.value) return rawSeries;

  const unit = props.product?.unit_of_measure;
  const requiresConversion = unit === "g" || unit === "ml";
  const factor = requiresConversion ? (Number(props.product?.presentation) || 1) : 1;
  if (factor === 1) return rawSeries;

  return rawSeries.map((s) => ({
    ...s,
    data: s.data.map((val) => Math.round(val * factor)),
    monthly_average:
      s.monthly_average !== null && s.monthly_average !== undefined
        ? Math.round(Number(s.monthly_average) * factor * 100) / 100
        : s.monthly_average,
  }));
});

const mainOnlySeries = computed(() => {
  const main = series.value.filter((s) => s.is_main === true);
  return main.length > 0 ? main : series.value.slice(0, 1);
});

const competitorRows = computed(() => {
  return series.value.map((s) => {
    const data = Array.isArray(s.data) ? s.data : [];
    const total = data.reduce((acc, v) => acc + (Number(v) || 0), 0);

    let avg;
    if (s.monthly_average !== null && s.monthly_average !== undefined) {
      avg = Math.round(Number(s.monthly_average) * 100) / 100;
    } else {
      // Fallback sobre meses activos (tope 12) si la serie no trae monthly_average precalculado
      const last12 = data.slice(-12);
      const firstActiveIdx = last12.findIndex((v) => Number(v) > 0);
      const activeMonths = firstActiveIdx === -1 ? 1 : Math.max(1, last12.length - firstActiveIdx);
      const sumLast12 = last12.reduce((acc, v) => acc + (Number(v) || 0), 0);
      avg = Math.round((sumLast12 / activeMonths) * 100) / 100;
    }

    return {
      name: s.name,
      isMain: Boolean(s.is_main),
      total: Math.round(total * 100) / 100,
      avg,
    };
  });
});

const showCompetitorsTab = computed(() => {
  return showCompetitors.value && Boolean(props.product?.group_id || series.value.length > 1);
});

const showLotsRulesTab = computed(() => {
  return showStock.value || showLots.value || isPharmacy.value;
});

const showPriceHistoryTab = computed(() => {
  return canViewCost.value || canViewPrice.value;
});

const showPharmacyProfitability = computed(() => {
  return isPharmacy.value && canViewCost.value;
});

const profitabilityMetrics = computed(() => profitabilityData.value?.profitability ?? null);
const marketComparison = computed(() => profitabilityData.value?.market_comparison ?? null);
const supplierOffers = computed(() => {
  return Array.isArray(marketComparison.value?.suppliers) ? marketComparison.value.suppliers : [];
});
const marketHistory = computed(() => {
  return Array.isArray(marketComparison.value?.market_history) ? marketComparison.value.market_history : [];
});

const marketVariationPct = computed(() => {
  const val = marketComparison.value?.market_min_variation_pct;
  return val !== null && val !== undefined ? Number(val) : null;
});

const marketVariationColor = computed(() => {
  if (marketVariationPct.value === null || marketVariationPct.value === 0) return "secondary";
  return marketVariationPct.value < 0 ? "success" : "error";
});

const marketVariationLabel = computed(() => {
  if (marketVariationPct.value === null) return "Sin histórico";
  const sign = marketVariationPct.value > 0 ? "+" : "";
  return `${sign}${marketVariationPct.value}% vs sem. ant.`;
});

const getSupplierGapColor = (gap) => {
  if (gap === null || gap === undefined) return "secondary";
  if (gap < 0) return "success";
  if (gap > 0) return "error";
  return "secondary";
};

const formatGapLabel = (gap) => {
  if (gap === null || gap === undefined) return "—";
  const sign = gap > 0 ? "+" : "";
  return `${sign}${gap}%`;
};

const marketTrendSeries = computed(() => {
  const rows = marketHistory.value;
  if (rows.length < 2) return [];

  return [
    {
      name: "Mínimo Mercado (USD)",
      data: rows.map((r) => Number(r.min_usd)),
    },
    {
      name: "Promedio Mercado (USD)",
      data: rows.map((r) => Number(r.avg_usd)),
    },
  ];
});

const marketTrendOptions = computed(() => ({
  chart: {
    type: "line",
    toolbar: { show: false },
    zoom: { enabled: false },
  },
  stroke: {
    curve: "smooth",
    width: [3, 2],
    dashArray: [0, 5],
  },
  markers: {
    size: 4,
    hover: { size: 6 },
  },
  xaxis: {
    categories: marketHistory.value.map((r) => r.week_key),
    labels: {
      rotate: -35,
      rotateAlways: false,
      hideOverlappingLabels: true,
      style: {
        colors: "rgba(var(--v-theme-on-surface), 0.55)",
        fontSize: "10px",
        fontWeight: 600,
      },
    },
  },
  yaxis: {
    labels: {
      style: {
        colors: "rgba(var(--v-theme-on-surface), 0.55)",
        fontSize: "10px",
        fontWeight: 600,
      },
      formatter: (val) => `${Number(val).toFixed(2)}`,
    },
  },
  legend: {
    position: "top",
    horizontalAlign: "left",
    fontSize: "11px",
    fontWeight: 600,
    labels: { colors: "rgba(var(--v-theme-on-surface), 0.8)" },
  },
  grid: {
    borderColor: "rgba(var(--v-border-color), 0.12)",
    strokeDashArray: 4,
  },
  colors: [themeColors.value.success, themeColors.value.primary],
  tooltip: {
    theme: theme.current.value.dark ? "dark" : "light",
    shared: true,
    intersect: false,
    y: {
      formatter: (val) => formatPrice(val, "USD"),
    },
  },
}));

const costGapColor = computed(() => {
  const gap = marketComparison.value?.cost_gap_pct;
  if (gap === null || gap === undefined) return "secondary";
  if (gap < 0) return "success";
  if (gap > 0) return "error";
  return "secondary";
});

const costGapLabel = computed(() => {
  const gap = marketComparison.value?.cost_gap_pct;
  if (gap === null || gap === undefined) return "Sin referencia";
  const sign = gap > 0 ? "+" : "";
  return `${sign}${gap}% vs costo`;
});

const showDishesTab = computed(() => {
  return isRestaurant.value;
});

const usedInDishes = computed(() => {
  return Array.isArray(stats.value?.used_in_dishes) ? stats.value.used_in_dishes : [];
});

const fractionalBreakdown = computed(() => {
  return stats.value?.fractional_breakdown ?? null;
});

const marketShareSeries = computed(() => [stats.value?.market_share || 0]);

const fetchStats = async () => {
  if (!props.product?.id) return;
  loading.value = true;
  statsError.value = null;
  try {
    const response = await axios.get(`/products/${props.product.id}/stats`);
    stats.value = response.data.data;
  } catch (error) {
    console.error("Error al cargar estadísticas:", error);
    statsError.value = error?.response?.data?.message || "No se pudieron cargar las estadísticas del producto.";
  } finally {
    loading.value = false;
  }
};

const fetchPriceHistory = async () => {
  const productId = props.product?.id;
  if (!productId || !showPriceHistoryTab.value) return;
  if (loadedPriceHistoryForId.value === productId) return;

  loadingPriceHistory.value = true;
  priceHistoryError.value = null;
  try {
    const { data } = await axios.get(`/products/${productId}/price-history`);
    priceHistory.value = Array.isArray(data?.data) ? data.data : [];
    priceHistorySummary.value = data?.summary ?? null;
    loadedPriceHistoryForId.value = productId;
  } catch (error) {
    console.error("Error al cargar historial de precios:", error);
    priceHistory.value = [];
    priceHistorySummary.value = null;
    priceHistoryError.value = error?.response?.data?.message || "No se pudo cargar el historial de precios.";
  } finally {
    loadingPriceHistory.value = false;
  }
};

const fetchProfitability = async () => {
  const productId = props.product?.id;
  if (!productId || !showPharmacyProfitability.value) return;
  if (loadedProfitabilityForId.value === productId) return;

  loadingProfitability.value = true;
  profitabilityError.value = null;
  try {
    const { data } = await axios.get(`/products/${productId}/profitability`);
    profitabilityData.value = data?.data?.enabled ? data.data : null;
    loadedProfitabilityForId.value = productId;
  } catch (error) {
    console.error("Error al cargar rentabilidad y droguerías:", error);
    profitabilityData.value = null;
    profitabilityError.value = error?.response?.data?.message || "No se pudo cargar la rentabilidad y comparativo de droguerías.";
  } finally {
    loadingProfitability.value = false;
  }
};

const fetchRegulatorySummary = async () => {
  const productId = props.product?.id;
  if (!productId || !isPharmacy.value) return;
  if (loadedRegulatoryForId.value === productId) return;

  loadingRegulatory.value = true;
  regulatoryError.value = null;
  try {
    const { data } = await axios.get(`/products/${productId}/regulatory-summary`);
    regulatorySummary.value = data?.data ?? null;
    loadedRegulatoryForId.value = productId;
  } catch (error) {
    console.error("Error al cargar resumen regulatorio:", error);
    regulatorySummary.value = null;
    regulatoryError.value = error?.response?.data?.message || "No se pudo cargar el resumen regulatorio.";
  } finally {
    loadingRegulatory.value = false;
  }
};

const resetDialogState = (resetTab = false) => {
  stats.value = null;
  statsError.value = null;
  if (resetTab) {
    activeTab.value = "resumen";
  }
  priceHistory.value = [];
  priceHistorySummary.value = null;
  priceHistoryError.value = null;
  loadedPriceHistoryForId.value = null;
  profitabilityData.value = null;
  profitabilityError.value = null;
  loadedProfitabilityForId.value = null;
  regulatorySummary.value = null;
  regulatoryError.value = null;
  loadedRegulatoryForId.value = null;
};

// Consolida apertura y cambio de producto para evitar doble petición a GET /products/{id}/stats
watch(
  [() => props.modelValue, () => props.product?.id],
  ([isOpen, productId], [prevOpen, prevProductId] = []) => {
    const justOpened = isOpen && !prevOpen;
    const productChanged = productId !== prevProductId;

    if (!isOpen) {
      resetDialogState(true);
      return;
    }

    if (!productId) {
      resetDialogState(justOpened);
      return;
    }

    if (justOpened || productChanged) {
      resetDialogState(justOpened);
      fetchStats();
      if (activeTab.value === "resumen" || activeTab.value === "precios") {
        fetchProfitability();
      }
      if (activeTab.value === "precios") {
        fetchPriceHistory();
      }
      if (activeTab.value === "lotes" && isPharmacy.value) {
        fetchRegulatorySummary();
      }
    }
  }
);

watch(activeTab, (tab) => {
  if (tab === "resumen" && props.modelValue) {
    fetchProfitability();
  }
  if (tab === "precios" && props.modelValue) {
    fetchPriceHistory();
    fetchProfitability();
  }
  if (tab === "lotes" && props.modelValue && isPharmacy.value) {
    fetchRegulatorySummary();
  }
});

const currentStock = computed(() => {
  return Number(props.product?.stock_calculado ?? props.product?.stock ?? 0);
});

const blockedStock = computed(() => {
  return Number(props.product?.blocked_stock ?? 0);
});

const isLowReorder = computed(() => {
  const rp = Number(props.product?.reorder_point);
  return Number.isFinite(rp) && rp > 0 && currentStock.value <= rp;
});

const ingredientStatusLabel = computed(() => {
  if (!props.product) return "Inactivo";
  if (!showStock.value) {
    return props.product.is_active !== false && props.product.is_active !== 0 ? "Activo" : "Inactivo";
  }
  if (currentStock.value <= 0) return "Agotado";
  if (isLowReorder.value) return "Bajo Reorden";
  return "En Stock / Activo";
});

const ingredientStatusColor = computed(() => {
  if (!props.product) return "grey";
  if (!showStock.value) {
    return props.product.is_active !== false && props.product.is_active !== 0 ? "success" : "error";
  }
  if (currentStock.value <= 0) return "error";
  if (isLowReorder.value) return "warning";
  return "success";
});

// Formatea cantidades escalando por presentation cuando la unidad es g o ml
const formatQuantityByUnit = (qty, item, defaultUnitLabel = "UNDS") => {
  const stock = Number(qty || 0);
  if (!item || !item.unit_of_measure) {
    return `${stock.toString().replace(".", ",")} ${defaultUnitLabel}`;
  }
  const presentation = Number(item.presentation) || 1;
  if (item.unit_of_measure === "g") {
    return `${Math.round(stock * presentation)} g`;
  }
  if (item.unit_of_measure === "ml") {
    return `${Math.round(stock * presentation)} ml`;
  }
  if (item.unit_of_measure === "und") {
    return `${stock.toString().replace(".", ",")} unidades`;
  }
  return `${stock.toString().replace(".", ",")} ${defaultUnitLabel}`;
};

const formatIngredientStock = (item) => {
  if (!item) return "0 UNDS";
  return formatQuantityByUnit(item.stock_calculado ?? item.stock ?? 0, item, "UNDS");
};

const formatIngredientExp = (item) => {
  if (!item) return "N/A";
  let rawDate = "N/A";
  if (!item.lots || !Array.isArray(item.lots) || item.lots.length === 0) {
    rawDate = item.ultima_fecha_vencimiento || item.next_expiration || "N/A";
  } else {
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const validLots = item.lots.filter((lot) => {
      if (!lot.expiration_date) return false;
      if ((lot.status || "available") !== "available") return false;
      const expirationDate = parseLocalDate(lot.expiration_date);
      return expirationDate !== null && expirationDate >= today;
    });
    if (validLots.length === 0) {
      rawDate = item.ultima_fecha_vencimiento || item.next_expiration || "EXPIRADO";
    } else {
      validLots.sort((a, b) => parseLocalDate(a.expiration_date) - parseLocalDate(b.expiration_date));
      rawDate = validLots[0].expiration_date;
    }
  }

  if (rawDate && rawDate !== "N/A" && rawDate !== "EXPIRADO") {
    if (rawDate.includes("T")) return rawDate.split("T")[0];
    if (rawDate.includes(" ")) return rawDate.split(" ")[0];
  }
  return rawDate;
};

const getExpirationColorClass = (rawDate) => {
  if (!rawDate || rawDate === "N/A") return "text-medium-emphasis";
  if (rawDate === "EXPIRADO") return "text-error font-weight-black";
  const exp = parseLocalDate(rawDate);
  if (!exp) return "text-medium-emphasis";
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  const diffDays = Math.round((exp.getTime() - today.getTime()) / (1000 * 60 * 60 * 24));
  // Semáforo farmacéutico: <=30d crítico, <=60d alto, <=90d alerta, <=180d preventivo
  if (diffDays <= 30) return "text-error font-weight-black";
  if (diffDays <= 60) return "text-deep-orange font-weight-black";
  if (diffDays <= 90) return "text-warning font-weight-bold";
  if (diffDays <= 180) return "text-info font-weight-medium";
  return "text-success font-weight-medium";
};

const nextExpirationFormatted = computed(() => formatIngredientExp(props.product));

const formatIngredientStockQuantity = (qty) => {
  return formatQuantityByUnit(qty, props.product, "Unds");
};

const mergedLots = computed(() => {
  if (!props.product?.lots || !Array.isArray(props.product.lots)) return [];
  return getMergedLots(props.product.lots);
});

const getLotEnrichment = (lot) => {
  const list = regulatorySummary.value?.lots_enrichment;
  if (!Array.isArray(list) || list.length === 0) return null;

  const lotNum = String(lot.lot_number || "").trim();
  const expDate = String(lot.expiration_date || "").split("T")[0].trim();
  const loc = String(lot.location || "").trim();
  const status = String(lot.status || "available").trim().toLowerCase();

  const matches = list.filter((item) => {
    if (lot.id && item.lot_id === lot.id) return true;
    return (
      String(item.lot_number || "").trim() === lotNum &&
      String(item.expiration_date || "").split("T")[0].trim() === expDate &&
      String(item.location || "").trim() === loc &&
      String(item.status || "available").trim().toLowerCase() === status
    );
  });

  if (matches.length === 0) return null;

  const activeOfferMatch = matches.find((m) => m.has_active_offer);
  const totalCapital = canViewCost.value
    ? matches.reduce((sum, m) => sum + (Number(m.capital_at_risk) || 0), 0)
    : null;

  return {
    is_at_risk: matches.some((m) => Boolean(m.is_at_risk)),
    has_active_offer: Boolean(activeOfferMatch),
    offer_discount_percentage: activeOfferMatch?.offer_discount_percentage ?? null,
    capital_at_risk: totalCapital !== null ? Math.round(totalCapital * 100) / 100 : null,
  };
};

const lotStatusMeta = (status) => {
  const normalized = String(status || "available").toLowerCase();
  const map = {
    available: { label: "Disponible", color: "success" },
    quarantine: { label: "Cuarentena", color: "warning" },
    blocked: { label: "Bloqueado", color: "error" },
    expired: { label: "Vencido", color: "error" },
    recalled: { label: "Retirado", color: "error" },
  };
  return map[normalized] || { label: status || "Disponible", color: "secondary" };
};

const formatDateTime = (iso) => {
  if (!iso) return "—";
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  return d.toLocaleString(undefined, {
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
    hour: "2-digit",
    minute: "2-digit",
  });
};

const sourceLabels = {
  manual: "Manual",
  purchase: "Compra",
  invoice: "Factura",
  bulk: "Masivo",
  import: "Importación",
};

const lastCostVariationPct = computed(() => {
  const val = priceHistorySummary.value?.last_cost_variation_pct;
  return val !== null && val !== undefined ? Number(val) : null;
});

const lastCostVariationColor = computed(() => {
  if (lastCostVariationPct.value === null || lastCostVariationPct.value === 0) return "secondary";
  return lastCostVariationPct.value < 0 ? "success" : "error";
});

const lastCostVariationLabel = computed(() => {
  if (lastCostVariationPct.value === null) return "—";
  const prefix = lastCostVariationPct.value > 0 ? "+" : "";
  return `${prefix}${lastCostVariationPct.value}%`;
});

const closeDialog = () => {
  emit("update:modelValue", false);
};
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="960px"
    persistent
    :fullscreen="xs"
    scrollable
    @update:model-value="closeDialog"
  >
    <VCard v-if="props.product" class="stats-dialog-card rounded-xl border-0 overflow-hidden bg-surface d-flex flex-column">
      <!-- Cabecera Premium -->
      <div class="header-gradient px-5 py-3 d-flex align-center shadow-sm flex-shrink-0">
        <VAvatar
          color="white"
          variant="flat"
          :size="xs ? 34 : 38"
          class="me-3 elevation-1 rounded-lg"
        >
          <VIcon
            icon="tabler-chart-histogram"
            :size="xs ? 20 : 22"
            class="modal-avatar-icon"
          />
        </VAvatar>
        <div class="d-flex flex-column min-width-0">
          <h2 class="text-subtitle-1 font-weight-black text-white leading-tight mb-0 uppercase tracking-wide">
            Analítica de {{ labels.productSingular }}
          </h2>
          <span class="text-white opacity-75 font-weight-bold text-super-xs uppercase tracking-tighter text-truncate" style="max-inline-size: 620px;">
            #{{ props.product.id }} — {{ props.product.name }}
            {{ (props.product.laboratory?.name || props.product.laboratory_name) ? `(${props.product.laboratory?.name || props.product.laboratory_name})` : '' }}
          </span>
        </div>
        <VSpacer />
        <VBtn
          icon="tabler-x"
          variant="tonal"
          color="white"
          size="x-small"
          class="rounded-lg"
          @click="closeDialog"
        />
      </div>

      <!-- Pestañas de Navegación -->
      <VTabs
        v-model="activeTab"
        color="primary"
        bg-color="surface"
        class="border-b flex-shrink-0"
        show-arrows
      >
        <VTab value="resumen" class="font-weight-bold">
          <VIcon icon="tabler-chart-area-line" size="18" class="me-1.5" />
          Resumen y Ventas
        </VTab>
        <VTab v-if="showCompetitorsTab" value="competencia" class="font-weight-bold">
          <VIcon icon="tabler-users-group" size="18" class="me-1.5" />
          Competencia (Grupo)
        </VTab>
        <VTab v-if="showLotsRulesTab" value="lotes" class="font-weight-bold">
          <VIcon icon="tabler-packages" size="18" class="me-1.5" />
          {{ showLots ? 'Lotes, Reglas y Códigos' : 'Reglas y Códigos' }}
        </VTab>
        <VTab v-if="showPriceHistoryTab" value="precios" class="font-weight-bold">
          <VIcon icon="tabler-history" size="18" class="me-1.5" />
          Historial de Precios
        </VTab>
        <VTab v-if="showDishesTab" value="platos" class="font-weight-bold">
          <VIcon icon="tabler-chef-hat" size="18" class="me-1.5" />
          Recetas / Platos
          <VChip
            v-if="usedInDishes.length > 0"
            size="x-small"
            color="primary"
            variant="tonal"
            class="ms-1.5 font-weight-black"
          >
            {{ usedInDishes.length }}
          </VChip>
        </VTab>
      </VTabs>

      <VCardText class="pa-4 bg-light overflow-y-auto flex-grow-1">
        <VWindow v-model="activeTab">
          <!-- PESTAÑA 1: RESUMEN Y VENTAS -->
          <VWindowItem value="resumen">
            <VProgressLinear v-if="loading" indeterminate color="primary" class="mb-4 rounded" height="4" />

            <VAlert
              v-if="statsError && !loading"
              type="error"
              variant="tonal"
              class="mb-4 rounded-lg"
            >
              <div class="d-flex align-center justify-space-between flex-wrap gap-2">
                <span>{{ statsError }}</span>
                <VBtn
                  color="error"
                  variant="flat"
                  size="small"
                  prepend-icon="tabler-refresh"
                  @click="fetchStats"
                >
                  Reintentar
                </VBtn>
              </div>
            </VAlert>

            <template v-else-if="stats">
              <VRow dense>
                <VCol cols="12" md="4" class="d-flex flex-column gap-2">
                  <VCard variant="flat" class="pa-4 rounded-lg border shadow-sm bg-surface flex-grow-1 d-flex flex-column align-center justify-center">
                    <template v-if="showCompetitors && props.product?.group_id">
                      <div class="text-xs font-weight-black text-disabled uppercase mb-2">Preferencia de Compra</div>
                      <VueApexCharts
                        :key="`mkt-${props.product?.id}`"
                        type="radialBar"
                        height="200"
                        :options="marketShareOptions"
                        :series="marketShareSeries"
                      />
                      <div class="text-super-xs font-weight-bold text-center text-medium-emphasis px-2">
                        Participación dentro de su grupo competitivo.
                      </div>
                    </template>
                    <template v-else>
                      <div class="text-xs font-weight-black text-disabled uppercase mb-3">
                        {{ isIngredient ? 'Estado del Ingrediente' : `Estado del ${labels.productSingular}` }}
                      </div>
                      <VChip
                        :color="ingredientStatusColor"
                        size="large"
                        label
                        variant="tonal"
                        class="font-weight-black text-subtitle-2 px-4 py-2"
                      >
                        <VIcon start icon="tabler-info-circle" size="18" />
                        {{ ingredientStatusLabel }}
                      </VChip>
                    </template>

                    <div v-if="showStock || showExpirations" class="text-xs font-weight-bold text-medium-emphasis mt-3 text-center leading-relaxed w-100 border-t pt-3">
                      <div v-if="showStock" class="d-flex justify-space-between align-center">
                        <span>Stock Actual:</span>
                        <span :class="isLowReorder ? 'text-warning font-weight-black' : 'text-high-emphasis font-weight-black'">
                          {{ formatIngredientStock(props.product) }}
                        </span>
                      </div>
                      <div v-if="showStock && (blockedStock > 0 || props.product?.blocked_stock !== undefined)" class="d-flex justify-space-between align-center mt-1">
                        <span>Stock Bloqueado:</span>
                        <span :class="blockedStock > 0 ? 'text-error font-weight-black' : 'text-medium-emphasis font-weight-bold'">
                          {{ formatIngredientStockQuantity(blockedStock) }}
                        </span>
                      </div>
                      <div v-if="showExpirations" class="d-flex justify-space-between align-center mt-1">
                        <span>Próx. Vencimiento:</span>
                        <span :class="getExpirationColorClass(nextExpirationFormatted)">
                          {{ nextExpirationFormatted }}
                        </span>
                      </div>
                    </div>
                  </VCard>

                  <div class="d-flex gap-2">
                    <VCard variant="flat" class="pa-3 rounded-lg border shadow-sm bg-surface flex-grow-1">
                      <span class="text-super-xs font-weight-black text-disabled uppercase d-block mb-1">{{ isIngredient ? 'Gastado' : 'Total Vendido' }}</span>
                      <div class="d-flex align-center gap-1">
                        <span class="text-h6 font-weight-black text-primary">
                          {{ isIngredient ? formatIngredientStockQuantity(stats.total_units_sold) : stats.total_units_sold }}
                        </span>
                        <span v-if="!isIngredient && showStock" class="text-super-xs font-weight-bold text-disabled pt-1">UNDS</span>
                      </div>
                    </VCard>
                    <VCard variant="flat" class="pa-3 rounded-lg border shadow-sm bg-surface flex-grow-1">
                      <span class="text-super-xs font-weight-black text-disabled uppercase d-block mb-1">Promedio Mes</span>
                      <div class="d-flex align-center gap-1">
                        <span class="text-h6 font-weight-black text-success">
                          {{ isIngredient ? formatIngredientStockQuantity(stats.monthly_average) : stats.monthly_average }}
                        </span>
                        <span class="text-super-xs font-weight-bold text-disabled pt-1">/MES</span>
                      </div>
                    </VCard>
                  </div>
                </VCol>

                <VCol cols="12" md="8">
                  <VCard variant="flat" class="pa-4 rounded-lg border shadow-sm bg-surface h-100 d-flex flex-column">
                    <div class="d-flex align-center justify-space-between mb-3">
                      <div class="d-flex align-center gap-2">
                        <div class="header-indicator primary" />
                        <span class="text-xs font-weight-black text-high-emphasis uppercase letter-spacing-1">
                          {{ isIngredient ? 'Tendencia Histórica de Consumo' : 'Tendencia Histórica de Ventas' }}
                        </span>
                      </div>
                    </div>

                    <div v-if="Number(stats.total_units_sold) === 0" class="flex-grow-1 d-flex flex-column align-center justify-center py-8 text-center">
                      <VIcon icon="tabler-chart-area-line-off" size="40" color="disabled" class="mb-2" />
                      <div class="text-body-2 font-weight-bold text-medium-emphasis">
                        {{ isIngredient ? 'Sin consumos registrados' : 'Sin ventas registradas' }}
                      </div>
                      <div class="text-caption text-disabled mt-1">
                        {{ isIngredient ? 'Este ingrediente aún no registra salidas en el período.' : 'Este producto aún no registra ventas completadas en el período.' }}
                      </div>
                    </div>

                    <div v-else class="mx-n2">
                      <VueApexCharts
                        :key="`main-${props.product?.id}`"
                        type="area"
                        height="290"
                        :options="chartOptions"
                        :series="mainOnlySeries"
                      />
                    </div>
                  </VCard>
                </VCol>

                <VCol cols="12">
                  <VRow dense>
                    <VCol cols="12" sm="4">
                      <VCard variant="flat" class="pa-3 rounded-lg border shadow-sm bg-surface">
                        <span class="text-super-xs font-weight-black text-disabled uppercase d-block mb-1">
                          {{ isIngredient ? 'Consumo Últimos 30d' : 'Ventas Últimos 30d' }}
                        </span>
                        <div class="d-flex align-center gap-1">
                          <span class="text-subtitle-1 font-weight-black text-info">
                            {{ isIngredient ? formatIngredientStockQuantity(stats.sales_last_30d ?? 0) : (stats.sales_last_30d ?? 0) }}
                          </span>
                          <span v-if="!isIngredient && showStock" class="text-super-xs font-weight-bold text-disabled">UNDS</span>
                        </div>
                      </VCard>
                    </VCol>
                    <VCol cols="12" sm="4">
                      <VCard variant="flat" class="pa-3 rounded-lg border shadow-sm bg-surface">
                        <span class="text-super-xs font-weight-black text-disabled uppercase d-block mb-1">Cobertura (DOH)</span>
                        <div class="d-flex align-center gap-1">
                          <span class="text-subtitle-1 font-weight-black text-high-emphasis">
                            {{ stats.days_of_inventory !== null && stats.days_of_inventory !== undefined ? `${stats.days_of_inventory} días` : '—' }}
                          </span>
                        </div>
                      </VCard>
                    </VCol>
                    <VCol cols="12" sm="4">
                      <VCard variant="flat" class="pa-3 rounded-lg border shadow-sm bg-surface">
                        <span class="text-super-xs font-weight-black text-disabled uppercase d-block mb-1">Agotamiento Est.</span>
                        <div class="d-flex align-center gap-1">
                          <span class="text-subtitle-1 font-weight-black text-warning">
                            {{ stats.estimated_stockout_date ? formatDateSimple(stats.estimated_stockout_date) : '—' }}
                          </span>
                        </div>
                      </VCard>
                    </VCol>
                  </VRow>
                </VCol>

                <!-- Rentabilidad de Ventas (reubicada desde Historial de Precios, solo farmacia + canViewCost) -->
                <VCol v-if="showPharmacyProfitability" cols="12">
                  <VCard variant="flat" class="pa-3 rounded-lg border shadow-sm bg-surface">
                    <div class="d-flex align-center justify-space-between mb-2">
                      <span class="text-super-xs font-weight-black text-disabled uppercase">Rentabilidad de Ventas (USD)</span>
                      <VChip size="x-small" color="primary" variant="tonal" class="font-weight-bold">
                        USD
                      </VChip>
                    </div>

                    <VSkeletonLoader v-if="loadingProfitability" type="text@2" />

                    <VAlert
                      v-else-if="profitabilityError"
                      type="error"
                      variant="tonal"
                      density="compact"
                      class="rounded-lg"
                    >
                      <div class="d-flex align-center justify-space-between flex-wrap gap-2">
                        <span>{{ profitabilityError }}</span>
                        <VBtn
                          color="error"
                          variant="flat"
                          size="x-small"
                          prepend-icon="tabler-refresh"
                          @click="fetchProfitability"
                        >
                          Reintentar
                        </VBtn>
                      </div>
                    </VAlert>

                    <VRow v-else-if="profitabilityMetrics" dense>
                      <VCol cols="12" sm="6">
                        <VCard variant="tonal" color="primary" class="pa-2 rounded-lg h-100">
                          <div class="text-caption font-weight-bold text-uppercase">Ingresos / Utilidad Histórica</div>
                          <div class="text-subtitle-2 font-weight-black">
                            {{ formatPrice(profitabilityMetrics.total_revenue_usd ?? 0, 'USD') }}
                          </div>
                          <div class="text-caption">
                            Utilidad: <strong>{{ formatPrice(profitabilityMetrics.total_gross_profit_usd ?? 0, 'USD') }}</strong>
                            ({{ profitabilityMetrics.total_margin_pct ?? 0 }}%)
                          </div>
                        </VCard>
                      </VCol>
                      <VCol cols="12" sm="6">
                        <VCard variant="tonal" color="info" class="pa-2 rounded-lg h-100">
                          <div class="text-caption font-weight-bold text-uppercase">Utilidad 30d / 90d</div>
                          <div class="text-subtitle-2 font-weight-black">
                            {{ formatPrice(profitabilityMetrics.gross_profit_30d_usd ?? 0, 'USD') }}
                            <span class="text-caption font-weight-medium">/ {{ formatPrice(profitabilityMetrics.gross_profit_90d_usd ?? 0, 'USD') }}</span>
                          </div>
                          <div class="text-caption">
                            Vol. con descuento: <strong>{{ profitabilityMetrics.discount_volume_pct ?? 0 }}%</strong>
                          </div>
                        </VCard>
                      </VCol>
                    </VRow>
                  </VCard>
                </VCol>

                <VCol cols="12">
                  <VCard variant="flat" class="pa-3 rounded-lg border shadow-sm bg-surface d-flex align-center justify-space-between flex-wrap gap-2">
                    <div class="d-flex align-center gap-2">
                      <VIcon icon="tabler-history" size="18" color="info" />
                      <span class="text-xs font-weight-bold text-medium-emphasis">
                        {{ isIngredient ? 'Detalle del último consumo registrado:' : 'Detalle de la última venta registrada:' }}
                      </span>
                    </div>
                    <template v-if="stats.last_sale">
                      <div class="d-flex align-center gap-4">
                        <div class="d-flex flex-column align-end">
                          <span class="text-super-xs text-disabled uppercase font-weight-black">Fecha</span>
                          <span class="text-xs font-weight-black text-high-emphasis">{{ formatDateSimple(stats.last_sale.date) }}</span>
                        </div>
                        <div v-if="!isIngredient && canViewPrice" class="d-flex flex-column align-end">
                          <span class="text-super-xs text-disabled uppercase font-weight-black">Precio</span>
                          <span class="text-xs font-weight-black text-primary">{{ formatPrice(stats.last_sale.price, stats.last_sale.currency) }}</span>
                        </div>
                        <div class="d-flex flex-column align-end">
                          <span class="text-super-xs text-disabled uppercase font-weight-black">Cantidad</span>
                          <span class="text-xs font-weight-black text-info">{{ (!showStock || isSaasAdmin) ? stats.last_sale.quantity : formatIngredientStockQuantity(stats.last_sale.quantity) }}</span>
                        </div>
                      </div>
                    </template>
                    <span v-else class="text-xs font-weight-bold text-disabled italic">
                      {{ isIngredient ? 'No hay consumos previos' : 'No hay ventas previas' }}
                    </span>
                  </VCard>
                </VCol>

                <!-- Desglose de Venta Fraccionada (Cajas vs. Blísteres/Fracciones) -->
                <VCol v-if="isPharmacy && props.product.allow_fractional_sale && fractionalBreakdown" cols="12">
                  <VCard variant="flat" class="pa-3 rounded-lg border shadow-sm bg-surface">
                    <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-2">
                      <div class="d-flex align-center gap-2">
                        <VIcon icon="tabler-cut" size="18" color="secondary" />
                        <span class="text-xs font-weight-black text-high-emphasis uppercase letter-spacing-1">
                          Desglose de Venta: Cajas vs. {{ fractionalBreakdown.fraction_unit_name }}
                        </span>
                      </div>
                      <VChip size="x-small" color="secondary" variant="tonal" class="font-weight-bold">
                        Total eq.: {{ fractionalBreakdown.total_box_equivalent }} cajas
                      </VChip>
                    </div>
                    <VRow v-if="Number(fractionalBreakdown.total_box_equivalent) > 0" dense class="align-center">
                      <VCol cols="12" sm="5">
                        <div class="d-flex justify-space-between text-caption mb-1">
                          <span class="font-weight-bold">Cajas completas</span>
                          <span class="font-weight-black text-primary">
                            {{ fractionalBreakdown.boxes_sold }} ({{ fractionalBreakdown.boxes_share_pct }}%)
                          </span>
                        </div>
                        <VProgressLinear
                          :model-value="fractionalBreakdown.boxes_share_pct"
                          color="primary"
                          height="8"
                          rounded
                        />
                      </VCol>
                      <VCol cols="12" sm="2" class="text-center text-caption text-disabled font-weight-bold d-none d-sm-block">
                        VS
                      </VCol>
                      <VCol cols="12" sm="5">
                        <div class="d-flex justify-space-between text-caption mb-1">
                          <span class="font-weight-bold">{{ fractionalBreakdown.fraction_unit_name }}</span>
                          <span class="font-weight-black text-secondary">
                            {{ fractionalBreakdown.fractions_sold }} uds ({{ fractionalBreakdown.fractions_share_pct }}%)
                          </span>
                        </div>
                        <VProgressLinear
                          :model-value="fractionalBreakdown.fractions_share_pct"
                          color="secondary"
                          height="8"
                          rounded
                        />
                      </VCol>
                    </VRow>
                    <div v-else class="text-caption text-medium-emphasis py-2 text-center">
                      Aún no se registran ventas en cajas completas ni en {{ fractionalBreakdown.fraction_unit_name }} para este producto.
                    </div>
                  </VCard>
                </VCol>
              </VRow>
            </template>

            <VRow v-else dense>
              <VCol v-for="i in 3" :key="i" cols="12" sm="4">
                <VSkeletonLoader type="list-item-two-line" class="rounded-lg border" />
              </VCol>
              <VCol cols="12">
                <VSkeletonLoader type="image" class="rounded-lg border" height="200" />
              </VCol>
            </VRow>
          </VWindowItem>

          <!-- PESTAÑA 2: COMPETENCIA (GRUPO) -->
          <VWindowItem v-if="showCompetitorsTab" value="competencia">
            <VRow dense>
              <VCol cols="12">
                <VCard variant="flat" class="pa-4 rounded-lg border shadow-sm bg-surface mb-3">
                  <div class="d-flex align-center gap-2 mb-3">
                    <div class="header-indicator primary" />
                    <span class="text-xs font-weight-black text-high-emphasis uppercase letter-spacing-1">
                      Tendencia Histórica vs Competidores del Grupo
                    </span>
                  </div>
                  <VueApexCharts
                    v-if="stats"
                    :key="`comp-${props.product?.id}`"
                    type="area"
                    height="280"
                    :options="chartOptions"
                    :series="series"
                  />
                </VCard>
              </VCol>
              <VCol cols="12">
                <VCard variant="flat" class="rounded-lg border shadow-sm bg-surface overflow-hidden">
                  <VTable density="compact">
                    <thead>
                      <tr>
                        <th class="text-uppercase text-caption font-weight-black">Producto</th>
                        <th class="text-uppercase text-caption font-weight-black text-end">Total Periodo</th>
                        <th class="text-uppercase text-caption font-weight-black text-end">Promedio Mensual</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="row in competitorRows" :key="row.name" :class="{ 'bg-primary-lighten-5': row.isMain }">
                        <td class="font-weight-bold">
                          {{ row.name }}
                          <VChip v-if="row.isMain" size="x-small" color="primary" variant="tonal" class="ms-2 font-weight-black">
                            Actual
                          </VChip>
                        </td>
                        <td class="text-end font-weight-bold">{{ row.total }}</td>
                        <td class="text-end text-medium-emphasis">{{ row.avg }}</td>
                      </tr>
                    </tbody>
                  </VTable>
                </VCard>
              </VCol>
            </VRow>
          </VWindowItem>

          <!-- PESTAÑA 3: LOTES, REGLAS Y CÓDIGOS -->
          <VWindowItem v-if="showLotsRulesTab" value="lotes">
            <VRow dense>
              <!-- Umbrales, Reglas y Fraccionamiento -->
              <VCol cols="12">
                <VCard variant="flat" class="pa-4 rounded-lg border shadow-sm bg-surface mb-3">
                  <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-3">
                    <div class="d-flex align-center gap-2">
                      <div class="header-indicator primary" />
                      <span class="text-xs font-weight-black text-high-emphasis uppercase letter-spacing-1">
                        Reglas Operativas y Códigos
                      </span>
                    </div>
                    <VBtn
                      :href="`/inventory/traceability?q=${props.product.id}`"
                      target="_blank"
                      color="primary"
                      variant="tonal"
                      size="small"
                      prepend-icon="tabler-route"
                      class="font-weight-bold"
                    >
                      Ver Trazabilidad
                    </VBtn>
                  </div>

                  <!-- Chips de reglas farmacéuticas / retail -->
                  <div v-if="isPharmacy || isMiniMarket" class="d-flex flex-wrap gap-2 mb-3">
                    <VChip v-if="isPharmacy && props.product.psychotropic" color="warning" size="small" variant="tonal" class="font-weight-bold">
                      <VIcon icon="tabler-pill" size="14" class="me-1" /> Psicotrópico
                    </VChip>
                    <VChip v-if="props.product.requires_cold_chain" color="info" size="small" variant="tonal" class="font-weight-bold">
                      <VIcon icon="tabler-snowflake" size="14" class="me-1" /> {{ isMiniMarket ? 'Refrigerado / Nevera' : 'Cadena de Frío' }}
                    </VChip>
                    <VChip v-if="isPharmacy && props.product.is_chronic" color="purple" size="small" variant="tonal" class="font-weight-bold">
                      <VIcon icon="tabler-calendar-time" size="14" class="me-1" /> Crónico ({{ props.product.treatment_duration_days || 30 }}d)
                    </VChip>
                    <VChip v-if="isPharmacy && props.product.exclude_from_promotions" color="error" size="small" variant="tonal" class="font-weight-bold">
                      <VIcon icon="tabler-discount-off" size="14" class="me-1" /> Excluido de Promos
                    </VChip>
                    <VChip v-if="isPharmacy && props.product.allow_fractional_sale" color="secondary" size="small" variant="tonal" class="font-weight-bold">
                      <VIcon icon="tabler-cut" size="14" class="me-1" />
                      {{ props.product.fraction_unit_name || 'Fracción' }} (x{{ props.product.fractions_per_box }})
                      <span v-if="canViewPrice && props.product.fraction_sale_price" class="ms-1">
                        — {{ formatPriceWithCurrency(props.product.fraction_sale_price) }}
                      </span>
                    </VChip>
                  </div>

                  <!-- Umbrales de stock -->
                  <VRow v-if="showStock" dense class="mb-2">
                    <VCol cols="4">
                      <div class="pa-2 rounded border bg-light text-center">
                        <div class="text-super-xs text-disabled uppercase font-weight-bold">Stock Mínimo</div>
                        <div class="text-subtitle-2 font-weight-black">{{ props.product.min_stock ?? '—' }}</div>
                      </div>
                    </VCol>
                    <VCol cols="4">
                      <div class="pa-2 rounded border bg-light text-center">
                        <div class="text-super-xs text-disabled uppercase font-weight-bold">Punto Reorden</div>
                        <div class="text-subtitle-2 font-weight-black" :class="{ 'text-warning': isLowReorder }">
                          {{ props.product.reorder_point ?? '—' }}
                        </div>
                      </div>
                    </VCol>
                    <VCol cols="4">
                      <div class="pa-2 rounded border bg-light text-center">
                        <div class="text-super-xs text-disabled uppercase font-weight-bold">Stock Máximo</div>
                        <div class="text-subtitle-2 font-weight-black">{{ props.product.max_stock ?? '—' }}</div>
                      </div>
                    </VCol>
                  </VRow>

                  <!-- Códigos de barra -->
                  <div class="d-flex flex-wrap align-center gap-2 mt-2">
                    <span class="text-caption font-weight-bold text-medium-emphasis">Códigos de barra:</span>
                    <VChip v-if="props.product.barcode" size="small" color="primary" variant="flat" class="font-weight-bold">
                      {{ props.product.barcode }} (Principal)
                    </VChip>
                    <VChip
                      v-for="alt in (props.product.alternate_barcodes || [])"
                      :key="alt.barcode"
                      size="small"
                      color="secondary"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ alt.barcode }}<span v-if="alt.label" class="ms-1">({{ alt.label }})</span>
                    </VChip>
                    <span v-if="!props.product.barcode && !(props.product.alternate_barcodes?.length)" class="text-caption text-disabled">
                      Sin códigos registrados
                    </span>
                  </div>
                </VCard>
              </VCol>

              <!-- Resumen Regulatorio (solo Farmacia: Psicotrópicos y Crónicos) -->
              <VCol v-if="isPharmacy && (props.product.psychotropic || props.product.is_chronic)" cols="12">
                <VCard variant="flat" class="pa-4 rounded-lg border shadow-sm bg-surface mb-3">
                  <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-3">
                    <div class="d-flex align-center gap-2">
                      <div class="header-indicator primary" />
                      <span class="text-xs font-weight-black text-high-emphasis uppercase letter-spacing-1">
                        Resumen Regulatorio (Farmacia)
                      </span>
                    </div>
                    <VBtn
                      v-if="props.product.psychotropic"
                      :href="regulatorySummary?.psychotropic?.book_url || '/inventory/psychotropics'"
                      target="_blank"
                      color="warning"
                      variant="tonal"
                      size="small"
                      prepend-icon="tabler-book-2"
                      class="font-weight-bold"
                    >
                      Libro de Psicotrópicos
                    </VBtn>
                  </div>

                  <VSkeletonLoader v-if="loadingRegulatory" type="list-item-two-line@2" />

                  <VAlert
                    v-else-if="regulatoryError"
                    type="error"
                    variant="tonal"
                    class="rounded-lg"
                  >
                    <div class="d-flex align-center justify-space-between flex-wrap gap-2">
                      <span>{{ regulatoryError }}</span>
                      <VBtn
                        color="error"
                        variant="flat"
                        size="small"
                        prepend-icon="tabler-refresh"
                        @click="fetchRegulatorySummary"
                      >
                        Reintentar
                      </VBtn>
                    </div>
                  </VAlert>

                  <template v-else>
                    <div class="d-flex flex-wrap gap-3 mb-3">
                      <VCard
                        v-if="props.product.psychotropic && regulatorySummary?.psychotropic"
                        variant="tonal"
                        color="warning"
                        class="px-3 py-2 rounded-lg"
                      >
                        <div class="text-super-xs font-weight-bold text-uppercase">Saldo en Psicotrópicos</div>
                        <div class="text-subtitle-1 font-weight-black">
                          {{ regulatorySummary.psychotropic.balance }} uds
                        </div>
                      </VCard>

                      <VCard
                        v-if="props.product.is_chronic"
                        variant="tonal"
                        color="purple"
                        class="px-3 py-2 rounded-lg"
                      >
                        <div class="text-super-xs font-weight-bold text-uppercase">Clientes Crónicos Activos</div>
                        <div class="text-subtitle-1 font-weight-black">
                          {{ regulatorySummary?.chronic_clients_count ?? 0 }} pacientes
                        </div>
                      </VCard>
                    </div>

                    <template v-if="props.product.psychotropic && regulatorySummary?.psychotropic">
                      <div class="text-caption font-weight-bold text-medium-emphasis mb-1">
                        Últimos movimientos registrados en libro de psicotrópicos:
                      </div>
                      <VTable v-if="regulatorySummary.psychotropic.movements.length > 0" density="compact" class="border rounded">
                        <thead>
                          <tr>
                            <th class="text-uppercase text-caption font-weight-black">Fecha</th>
                            <th class="text-uppercase text-caption font-weight-black">Tipo</th>
                            <th class="text-uppercase text-caption font-weight-black text-end">Cantidad</th>
                            <th class="text-uppercase text-caption font-weight-black">Origen / Responsable</th>
                          </tr>
                        </thead>
                        <tbody>
                          <tr v-for="mov in regulatorySummary.psychotropic.movements" :key="mov.id">
                            <td class="text-caption">{{ formatDateSimple(mov.movement_date) }}</td>
                            <td>
                              <VChip
                                size="x-small"
                                :color="mov.movement_type === 'purchase' ? 'success' : 'info'"
                                variant="tonal"
                                class="font-weight-bold"
                              >
                                {{ mov.movement_type === 'purchase' ? 'Entrada' : 'Salida' }}
                              </VChip>
                            </td>
                            <td class="text-end font-weight-black">{{ mov.quantity }}</td>
                            <td class="text-caption text-medium-emphasis">
                              {{ mov.supplier_name || mov.user_name || '—' }}
                            </td>
                          </tr>
                        </tbody>
                      </VTable>
                      <div v-else class="text-caption text-disabled py-2">
                        Sin movimientos registrados en control de psicotrópicos.
                      </div>
                    </template>
                  </template>
                </VCard>
              </VCol>

              <!-- Tabla de lotes activos -->
              <VCol v-if="showLots" cols="12">
                <VCard variant="flat" class="rounded-lg border shadow-sm bg-surface overflow-hidden">
                  <div class="pa-3 border-b d-flex align-center justify-space-between flex-wrap gap-2">
                    <span class="text-xs font-weight-black uppercase">Lotes Activos</span>
                    <div class="d-flex align-center gap-2">
                      <VChip
                        v-if="isPharmacy && canViewCost && regulatorySummary?.total_capital_at_risk !== null && regulatorySummary?.total_capital_at_risk !== undefined"
                        size="x-small"
                        color="error"
                        variant="tonal"
                        class="font-weight-black"
                      >
                        Capital en Riesgo: {{ formatPriceWithCurrency(regulatorySummary.total_capital_at_risk) }}
                      </VChip>
                      <VChip size="x-small" color="primary" variant="tonal" class="font-weight-black">
                        {{ mergedLots.length }} LOTES
                      </VChip>
                    </div>
                  </div>
                  <VAlert
                    v-if="isPharmacy && !(props.product.psychotropic || props.product.is_chronic) && regulatoryError && !loadingRegulatory"
                    type="error"
                    variant="tonal"
                    class="ma-3 rounded-lg"
                  >
                    <div class="d-flex align-center justify-space-between flex-wrap gap-2">
                      <span>{{ regulatoryError }}</span>
                      <VBtn
                        color="error"
                        variant="flat"
                        size="small"
                        prepend-icon="tabler-refresh"
                        @click="fetchRegulatorySummary"
                      >
                        Reintentar
                      </VBtn>
                    </div>
                  </VAlert>
                  <VTable v-if="mergedLots.length > 0" density="compact">
                    <thead>
                      <tr>
                        <th class="text-uppercase text-caption font-weight-black">N° Lote</th>
                        <th class="text-uppercase text-caption font-weight-black">Estado</th>
                        <th class="text-uppercase text-caption font-weight-black text-end">Cantidad</th>
                        <th v-if="showLocations" class="text-uppercase text-caption font-weight-black">Ubicación</th>
                        <th v-if="showExpirations" class="text-uppercase text-caption font-weight-black">Vencimiento</th>
                        <th v-if="isPharmacy && canViewCost" class="text-uppercase text-caption font-weight-black text-end">Capital en Riesgo</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr
                        v-for="lot in mergedLots"
                        :key="`${lot.lot_number}-${lot.expiration_date}-${lot.location}-${lot.status}`"
                        :class="{ 'bg-warning-lighten-5': isPharmacy && getLotEnrichment(lot)?.has_active_offer }"
                      >
                        <td class="font-weight-bold">
                          <div class="d-flex align-center flex-wrap gap-1">
                            <span>{{ lot.lot_number }}</span>
                            <VChip
                              v-if="isPharmacy && getLotEnrichment(lot)?.has_active_offer"
                              size="x-small"
                              color="warning"
                              variant="tonal"
                              class="font-weight-black"
                            >
                              <VIcon icon="tabler-discount-2" size="12" class="me-1" />
                              Oferta Venc.
                              <span v-if="getLotEnrichment(lot)?.offer_discount_percentage">
                                (-{{ getLotEnrichment(lot).offer_discount_percentage }}%)
                              </span>
                            </VChip>
                          </div>
                        </td>
                        <td>
                          <VChip
                            size="x-small"
                            :color="lotStatusMeta(lot.status).color"
                            variant="tonal"
                            class="font-weight-bold"
                          >
                            {{ lotStatusMeta(lot.status).label }}
                          </VChip>
                          <div v-if="lot.status_reason" class="text-super-xs text-medium-emphasis mt-1">
                            {{ lot.status_reason }}
                          </div>
                        </td>
                        <td class="text-end font-weight-black">{{ formatPrimaryStock(props.product, lot.quantity) }}</td>
                        <td v-if="showLocations" class="text-medium-emphasis">{{ lot.location || '—' }}</td>
                        <td v-if="showExpirations" :class="getExpirationColorClass(lot.expiration_date)">
                          {{ formatDateSimple(lot.expiration_date) }}
                        </td>
                        <td v-if="isPharmacy && canViewCost" class="text-end font-weight-bold">
                          <span v-if="loadingRegulatory">...</span>
                          <span v-else-if="getLotEnrichment(lot)?.is_at_risk && Number(getLotEnrichment(lot)?.capital_at_risk) > 0">
                            {{ formatPriceWithCurrency(getLotEnrichment(lot).capital_at_risk) }}
                          </span>
                          <span v-else>—</span>
                        </td>
                      </tr>
                    </tbody>
                  </VTable>
                  <div v-else class="pa-6 text-center text-caption text-medium-emphasis">
                    No hay lotes registrados para este producto.
                  </div>
                </VCard>
              </VCol>
            </VRow>
          </VWindowItem>

          <!-- PESTAÑA 4: HISTORIAL DE PRECIOS -->
          <VWindowItem v-if="showPriceHistoryTab" value="precios">
            <!-- Comparativo de Droguerías y Tendencia de Mercado (solo farmacia + canViewCost) -->
            <VCard
              v-if="showPharmacyProfitability"
              variant="flat"
              class="rounded-lg border shadow-sm bg-surface overflow-hidden mb-3"
            >
              <div class="pa-3 border-b d-flex align-center justify-space-between flex-wrap gap-2">
                <span class="text-xs font-weight-black uppercase">Comparativo de Droguerías y Mercado</span>
                <div class="d-flex align-center gap-2">
                  <VChip
                    v-if="marketComparison?.active_suppliers_count"
                    size="x-small"
                    color="secondary"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    {{ marketComparison.active_suppliers_count }} {{ marketComparison.active_suppliers_count === 1 ? 'droguería' : 'droguerías' }}
                  </VChip>
                  <VChip size="x-small" color="primary" variant="tonal" class="font-weight-bold">
                    USD
                  </VChip>
                </div>
              </div>

              <div v-if="loadingProfitability" class="pa-3">
                <VSkeletonLoader type="text@3" />
              </div>

              <VAlert
                v-else-if="profitabilityError"
                type="error"
                variant="tonal"
                class="ma-3 rounded-lg"
              >
                <div class="d-flex align-center justify-space-between flex-wrap gap-2">
                  <span>{{ profitabilityError }}</span>
                  <VBtn
                    color="error"
                    variant="flat"
                    size="small"
                    prepend-icon="tabler-refresh"
                    @click="fetchProfitability"
                  >
                    Reintentar
                  </VBtn>
                </div>
              </VAlert>

              <template v-else-if="marketComparison">
                <!-- Resumen compacto de 3 indicadores -->
                <VRow dense class="pa-3">
                  <VCol cols="12" sm="4">
                    <VCard variant="tonal" color="primary" class="pa-2 rounded-lg h-100">
                      <div class="text-caption font-weight-bold text-uppercase">Costo Actual / PVP</div>
                      <div class="text-subtitle-2 font-weight-black">
                        {{ formatPrice(marketComparison.current_unit_cost_usd ?? 0, 'USD') }}
                        <span class="text-caption font-weight-medium">
                          / {{ formatPrice(marketComparison.current_sale_price_usd ?? 0, 'USD') }}
                        </span>
                      </div>
                      <VChip
                        v-if="marketComparison.current_margin_pct !== null && marketComparison.current_margin_pct !== undefined"
                        size="x-small"
                        variant="flat"
                        :color="marketComparison.current_margin_pct >= 0 ? 'primary' : 'error'"
                        class="font-weight-bold mt-1"
                      >
                        Margen {{ marketComparison.current_margin_pct }}%
                      </VChip>
                    </VCard>
                  </VCol>

                  <VCol cols="12" sm="4">
                    <VCard variant="tonal" :color="costGapColor" class="pa-2 rounded-lg h-100">
                      <div class="text-caption font-weight-bold text-uppercase">
                        {{ marketComparison.best_available_only ? 'Mejor Droguería (Con Stock)' : 'Mejor Droguería' }}
                      </div>
                      <div class="text-subtitle-2 font-weight-black">
                        {{ marketComparison.best_supplier_price_usd !== null && marketComparison.best_supplier_price_usd !== undefined ? formatPrice(marketComparison.best_supplier_price_usd, 'USD') : '—' }}
                      </div>
                      <div class="text-caption text-truncate">
                        {{ marketComparison.suggested_supplier_name || 'Sin oferta activa' }}
                        <span v-if="marketComparison.suggested_supplier_stock !== null && marketComparison.suggested_supplier_stock !== undefined">
                          · {{ marketComparison.suggested_supplier_stock }} und
                        </span>
                      </div>
                      <VChip
                        v-if="marketComparison.cost_gap_pct !== null && marketComparison.cost_gap_pct !== undefined"
                        size="x-small"
                        variant="flat"
                        :color="costGapColor"
                        class="font-weight-bold mt-1"
                      >
                        {{ costGapLabel }}
                      </VChip>
                    </VCard>
                  </VCol>

                  <VCol cols="12" sm="4">
                    <VCard variant="tonal" :color="marketVariationColor" class="pa-2 rounded-lg h-100">
                      <div class="text-caption font-weight-bold text-uppercase">Variación Semanal</div>
                      <div class="text-subtitle-2 font-weight-black">
                        <template v-if="marketComparison.market_avg_usd !== null && marketComparison.market_avg_usd !== undefined">
                          Prom {{ formatPrice(marketComparison.market_avg_usd, 'USD') }}
                        </template>
                        <template v-else>
                          —
                        </template>
                      </div>
                      <div class="text-caption">
                        <template v-if="marketComparison.market_week_key">
                          Semana {{ marketComparison.market_week_key }} · {{ marketComparison.market_suppliers_count ?? 0 }} prov.
                        </template>
                        <template v-else>
                          Sin snapshot semanal
                        </template>
                      </div>
                      <VChip
                        v-if="marketVariationPct !== null"
                        size="x-small"
                        variant="flat"
                        :color="marketVariationColor"
                        class="font-weight-bold mt-1"
                      >
                        {{ marketVariationLabel }}
                      </VChip>
                    </VCard>
                  </VCol>
                </VRow>

                <!-- Tabla comparativa de todas las droguerías activas -->
                <div class="border-t">
                  <div class="px-3 py-2 d-flex align-center justify-space-between">
                    <span class="text-super-xs font-weight-black uppercase text-medium-emphasis">
                      Precios Actuales por Droguería
                    </span>
                  </div>
                  <VTable v-if="supplierOffers.length > 0" density="compact">
                    <thead>
                      <tr>
                        <th class="text-uppercase text-caption font-weight-black">Droguería</th>
                        <th class="text-uppercase text-caption font-weight-black text-end">Precio USD</th>
                        <th class="text-uppercase text-caption font-weight-black text-end">vs Costo</th>
                        <th class="text-uppercase text-caption font-weight-black text-end">Stock</th>
                        <th class="text-uppercase text-caption font-weight-black text-end">Actualización</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="offer in supplierOffers" :key="offer.supplier_id">
                        <td class="text-caption font-weight-bold">
                          <div class="d-flex align-center gap-1">
                            <span>{{ offer.supplier_name }}</span>
                            <VChip
                              v-if="offer.is_best"
                              size="x-small"
                              color="success"
                              variant="tonal"
                              class="font-weight-black"
                            >
                              Mejor
                            </VChip>
                          </div>
                        </td>
                        <td class="text-end text-caption">
                          <strong class="text-high-emphasis">{{ formatPrice(offer.price_usd, 'USD') }}</strong>
                          <span v-if="offer.has_discount" class="ms-1 text-super-xs text-disabled text-decoration-line-through">
                            {{ formatPrice(offer.base_price_usd, 'USD') }}
                          </span>
                        </td>
                        <td class="text-end">
                          <VChip
                            v-if="offer.cost_gap_pct !== null && offer.cost_gap_pct !== undefined"
                            size="x-small"
                            :color="getSupplierGapColor(offer.cost_gap_pct)"
                            variant="tonal"
                            class="font-weight-bold"
                          >
                            {{ formatGapLabel(offer.cost_gap_pct) }}
                          </VChip>
                          <span v-else class="text-caption text-disabled">—</span>
                        </td>
                        <td class="text-end text-caption font-weight-bold" :class="offer.stock > 0 ? 'text-high-emphasis' : 'text-error'">
                          {{ offer.stock }}
                        </td>
                        <td class="text-end text-caption text-medium-emphasis">
                          {{ offer.connection_date ? formatDateSimple(offer.connection_date) : '—' }}
                        </td>
                      </tr>
                    </tbody>
                  </VTable>
                  <div v-else class="px-3 pb-3 text-caption text-medium-emphasis">
                    No hay ofertas activas de droguerías en los últimos 60 días para este producto.
                  </div>
                </div>

                <!-- Tendencia semanal de mercado -->
                <div v-if="marketHistory.length >= 2" class="border-t pa-3">
                  <div class="d-flex align-center justify-space-between mb-2">
                    <span class="text-super-xs font-weight-black uppercase text-medium-emphasis">
                      Tendencia Semanal de Precios de Mercado (Últimas {{ marketHistory.length }} semanas)
                    </span>
                    <VChip size="x-small" color="secondary" variant="tonal" class="font-weight-bold">
                      Máx. 6 meses
                    </VChip>
                  </div>
                  <VueApexCharts
                    :key="`mkt-hist-${props.product?.id}`"
                    type="line"
                    height="220"
                    :options="marketTrendOptions"
                    :series="marketTrendSeries"
                  />
                </div>
                <div v-else-if="marketHistory.length === 1" class="border-t px-3 py-2 text-caption text-medium-emphasis">
                  Solo existe 1 snapshot semanal registrado ({{ marketHistory[0].week_key }}). La gráfica de tendencia aparecerá a partir de la segunda semana.
                </div>
              </template>

              <div v-else class="pa-4 text-center text-caption text-medium-emphasis">
                No hay datos de droguerías o mercado para este producto.
              </div>
            </VCard>

            <VCard variant="flat" class="rounded-lg border shadow-sm bg-surface overflow-hidden">
              <div class="pa-3 border-b d-flex align-center justify-space-between">
                <span class="text-xs font-weight-black uppercase">Últimos Cambios de Costo y P.V.P</span>
                <VChip size="x-small" color="secondary" variant="tonal" class="font-weight-bold">
                  Máx. 50 registros
                </VChip>
              </div>

              <div v-if="loadingPriceHistory" class="pa-4">
                <VSkeletonLoader type="table-row-divider@4" />
              </div>

              <VAlert
                v-else-if="priceHistoryError"
                type="error"
                variant="tonal"
                class="ma-3 rounded-lg"
              >
                <div class="d-flex align-center justify-space-between flex-wrap gap-2">
                  <span>{{ priceHistoryError }}</span>
                  <VBtn
                    color="error"
                    variant="flat"
                    size="small"
                    prepend-icon="tabler-refresh"
                    @click="fetchPriceHistory"
                  >
                    Reintentar
                  </VBtn>
                </div>
              </VAlert>

              <template v-else-if="priceHistory.length > 0">
                <VRow
                  v-if="canViewCost && priceHistorySummary"
                  dense
                  class="pa-3 pb-2 border-b bg-surface"
                >
                  <VCol cols="12" sm="4">
                    <VCard variant="tonal" color="success" class="pa-2 rounded-lg">
                      <div class="text-caption font-weight-bold text-uppercase">Costo más bajo</div>
                      <div class="text-subtitle-2 font-weight-black">
                        {{ priceHistorySummary.lowest_cost ? formatPriceWithCurrency(priceHistorySummary.lowest_cost.cost) : '—' }}
                      </div>
                      <div
                        v-if="priceHistorySummary.lowest_cost?.supplier_name"
                        class="text-caption text-truncate"
                      >
                        {{ priceHistorySummary.lowest_cost.supplier_name }}
                      </div>
                    </VCard>
                  </VCol>

                  <VCol cols="12" sm="4">
                    <VCard variant="tonal" color="error" class="pa-2 rounded-lg">
                      <div class="text-caption font-weight-bold text-uppercase">Costo más alto</div>
                      <div class="text-subtitle-2 font-weight-black">
                        {{ priceHistorySummary.highest_cost ? formatPriceWithCurrency(priceHistorySummary.highest_cost.cost) : '—' }}
                      </div>
                      <div
                        v-if="priceHistorySummary.highest_cost?.supplier_name"
                        class="text-caption text-truncate"
                      >
                        {{ priceHistorySummary.highest_cost.supplier_name }}
                      </div>
                    </VCard>
                  </VCol>

                  <VCol cols="12" sm="4">
                    <VCard variant="tonal" :color="lastCostVariationColor" class="pa-2 rounded-lg">
                      <div class="text-caption font-weight-bold text-uppercase">Última variación</div>
                      <div class="d-flex align-center mt-1">
                        <VChip
                          size="small"
                          variant="flat"
                          :color="lastCostVariationColor"
                          class="font-weight-black"
                        >
                          {{ lastCostVariationLabel }}
                        </VChip>
                      </div>
                    </VCard>
                  </VCol>
                </VRow>

                <VTable density="compact">
                  <thead>
                    <tr>
                      <th class="text-uppercase text-caption font-weight-black">Fecha</th>
                      <th class="text-uppercase text-caption font-weight-black">Proveedor</th>
                      <th v-if="canViewCost" class="text-uppercase text-caption font-weight-black text-end">Costo (Ant → Nvo)</th>
                      <th v-if="canViewPrice" class="text-uppercase text-caption font-weight-black text-end">PVP (Ant → Nvo)</th>
                      <th v-if="canViewCost && canViewPrice" class="text-uppercase text-caption font-weight-black text-end">Margen</th>
                      <th class="text-uppercase text-caption font-weight-black">Origen</th>
                      <th class="text-uppercase text-caption font-weight-black">Usuario</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="entry in priceHistory" :key="entry.id">
                      <td class="text-caption">{{ formatDateTime(entry.created_at) }}</td>
                      <td class="text-caption font-weight-bold">{{ entry.supplier_name || '—' }}</td>
                      <td v-if="canViewCost" class="text-end text-caption">
                        <span>{{ entry.old_unit_cost !== null ? formatPriceWithCurrency(entry.old_unit_cost) : '—' }} → </span>
                        <strong class="text-high-emphasis">{{ entry.new_unit_cost !== null ? formatPriceWithCurrency(entry.new_unit_cost) : '—' }}</strong>
                        <span
                          v-if="entry.cost_diff_pct !== null && entry.cost_diff_pct !== undefined"
                          class="ms-1 text-super-xs font-weight-bold"
                          :class="entry.cost_diff_pct > 0 ? 'text-error' : (entry.cost_diff_pct < 0 ? 'text-success' : 'text-disabled')"
                        >
                          ({{ entry.cost_diff_pct > 0 ? '+' : '' }}{{ entry.cost_diff_pct }}%)
                        </span>
                      </td>
                      <td v-if="canViewPrice" class="text-end text-caption">
                        <span>{{ entry.old_sale_price !== null ? formatPriceWithCurrency(entry.old_sale_price) : '—' }} → </span>
                        <strong class="text-high-emphasis">{{ entry.new_sale_price !== null ? formatPriceWithCurrency(entry.new_sale_price) : '—' }}</strong>
                        <span
                          v-if="entry.price_diff_pct !== null && entry.price_diff_pct !== undefined"
                          class="ms-1 text-super-xs font-weight-bold"
                          :class="entry.price_diff_pct > 0 ? 'text-primary' : (entry.price_diff_pct < 0 ? 'text-warning' : 'text-disabled')"
                        >
                          ({{ entry.price_diff_pct > 0 ? '+' : '' }}{{ entry.price_diff_pct }}%)
                        </span>
                      </td>
                      <td v-if="canViewCost && canViewPrice" class="text-end text-caption">
                        <span>{{ entry.margin_before !== null && entry.margin_before !== undefined ? `${entry.margin_before}%` : '—' }} → </span>
                        <strong class="text-high-emphasis">{{ entry.margin_after !== null && entry.margin_after !== undefined ? `${entry.margin_after}%` : '—' }}</strong>
                      </td>
                      <td class="text-caption">
                        <VChip size="x-small" color="secondary" variant="tonal" class="font-weight-bold">
                          {{ sourceLabels[entry.source] || entry.source || 'Manual' }}
                        </VChip>
                      </td>
                      <td class="text-caption text-medium-emphasis">{{ entry.user?.name || '—' }}</td>
                    </tr>
                  </tbody>
                </VTable>
              </template>

              <div v-else class="pa-8 text-center text-caption text-medium-emphasis">
                Aún no se han registrado cambios de costo o precio para este producto.
              </div>
            </VCard>
          </VWindowItem>

          <!-- PESTAÑA 5: RECETAS / PLATOS (SOLO RESTAURANTE) -->
          <VWindowItem v-if="showDishesTab" value="platos">
            <VCard variant="flat" class="rounded-lg border shadow-sm bg-surface overflow-hidden">
              <div class="pa-3 border-b d-flex align-center justify-space-between">
                <span class="text-xs font-weight-black uppercase">Recetas y Platos Asociados</span>
                <VChip size="x-small" color="primary" variant="tonal" class="font-weight-black">
                  {{ usedInDishes.length }} {{ usedInDishes.length === 1 ? 'RECETA' : 'RECETAS' }}
                </VChip>
              </div>

              <div v-if="loading" class="pa-4">
                <VSkeletonLoader type="table-row-divider@4" />
              </div>

              <VTable v-else-if="usedInDishes.length > 0" density="compact">
                <thead>
                  <tr>
                    <th class="text-uppercase text-caption font-weight-black">Plato / Receta</th>
                    <th class="text-uppercase text-caption font-weight-black">Tipo</th>
                    <th class="text-uppercase text-caption font-weight-black text-end">Cantidad en Receta</th>
                    <th class="text-uppercase text-caption font-weight-black text-end">Rentabilidad</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="dish in usedInDishes" :key="dish.dish_id">
                    <td class="font-weight-bold">{{ dish.dish_name }}</td>
                    <td>
                      <VChip
                        size="x-small"
                        :color="dish.is_sub_recipe ? 'info' : 'secondary'"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        {{ dish.is_sub_recipe ? 'Sub-receta' : 'Plato' }}
                      </VChip>
                    </td>
                    <td class="text-end font-weight-black">
                      {{ dish.quantity }} {{ dish.unit_of_measure || dish.unit || props.product?.unit_of_measure || 'und' }}
                    </td>
                    <td class="text-end">
                      <VChip
                        v-if="dish.profitability_alert"
                        size="x-small"
                        color="warning"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        <VIcon icon="tabler-alert-triangle" size="13" class="me-1" />
                        Revisar costo
                      </VChip>
                      <VChip
                        v-else
                        size="x-small"
                        color="success"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        Rentable
                      </VChip>
                    </td>
                  </tr>
                </tbody>
              </VTable>

              <div v-else class="pa-8 text-center">
                <VIcon icon="tabler-chef-hat-off" size="36" color="disabled" class="mb-2" />
                <div class="text-body-2 font-weight-bold text-medium-emphasis">
                  Este producto aún no forma parte de ninguna receta o plato.
                </div>
                <div class="text-caption text-disabled mt-1">
                  Los productos de reventa directa o insumos sin asignar aparecerán aquí cuando se agreguen a una receta.
                </div>
              </div>
            </VCard>
          </VWindowItem>
        </VWindow>
      </VCardText>
    </VCard>
  </VDialog>
</template>

<style scoped>
.stats-dialog-card {
  box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25) !important;
}

.header-gradient {
  background: linear-gradient(135deg, rgb(var(--v-theme-secondary)) 0%, rgb(var(--v-theme-primary)) 100%);
}

.modal-avatar-icon {
  color: rgb(var(--v-theme-secondary)) !important;
}

.bg-light {
  background-color: rgb(var(--v-theme-background)) !important;
}

.header-indicator {
  inline-size: 4px;
  block-size: 20px;
  border-radius: 4px;
}

.header-indicator.primary {
  background-color: rgb(var(--v-theme-primary));
}

.uppercase { text-transform: uppercase; }
.letter-spacing-1 { letter-spacing: 0.05em; }
.tracking-wide { letter-spacing: 0.1em; }
.tracking-tighter { letter-spacing: -0.02em; }
.text-super-xs { font-size: 0.7rem; }

:deep(.apexcharts-tooltip) {
  background: rgb(var(--v-theme-surface)) !important;
  color: rgb(var(--v-theme-on-surface)) !important;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  box-shadow: 0 10px 15px -3px rgba(var(--v-shadow-key-umbra-opacity), 0.3) !important;
}
:deep(.apexcharts-tooltip-title) {
  background: rgb(var(--v-theme-background)) !important;
  color: rgb(var(--v-theme-on-surface)) !important;
  font-weight: bold !important;
}
:deep(.apexcharts-tooltip-text) {
  color: rgb(var(--v-theme-on-surface)) !important;
  font-weight: 600 !important;
}
:deep(.apexcharts-tooltip-series-group) {
  background: rgb(var(--v-theme-surface)) !important;
  color: rgb(var(--v-theme-on-surface)) !important;
}
:deep(.apexcharts-tooltip-y-value) {
  color: rgb(var(--v-theme-on-surface)) !important;
}
</style>
