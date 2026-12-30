<script setup>
import { computed, ref, watch } from "vue";
import { storeToRefs } from "pinia";
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { formatPrice, formatDateSimple, parseLocalDate } from "@/utils/formatters";
import VueApexCharts from "vue3-apexcharts";
import { useDisplay, useTheme } from "vuetify";
import AppKpiCard from "@/components/AppKpiCard.vue";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductFormatting } from "@/composables/useProductFormatting";
import { useProductPermissions } from "@/composables/useProductPermissions";

const props = defineProps({
  modelValue: { type: Boolean, required: true },
  product: { type: Object, default: null },
  isMaster: { type: Boolean, default: false },
  hasPrev: { type: Boolean, default: false },
  hasNext: { type: Boolean, default: false },
});

const requestConfig = computed(() =>
  props.isMaster ? { headers: { "X-Master-Catalog-Context": "1" } } : {},
);

const emit = defineEmits([
  "update:modelValue",
  "prev-product",
  "next-product",
  "edit-product",
  "create-order-offer",
]);

const { xs, smAndDown, lgAndUp } = useDisplay();
const theme = useTheme();
const themeColors = computed(() => theme.current.value.colors);

// Ancho adaptativo del Side-Drawer según Framework 5-5-5 (75%-85% desktop, 100% móvil)
const drawerWidth = computed(() => {
  if (smAndDown.value) return "100vw";
  if (lgAndUp.value) return "80vw";
  return "85vw";
});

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

// Opciones compartidas de gráficos (Quiet UI: toolbar visible solo en hover)
const baseAxesConfig = computed(() => ({
  xaxis: {
    categories: stats.value?.trend_chart?.labels || [],
    axisBorder: { show: false },
    axisTicks: { show: false },
    labels: {
      style: {
        colors: "rgba(var(--v-theme-on-surface), 0.55)",
        fontSize: "11px",
        fontWeight: 500,
      },
    },
  },
  yaxis: {
    labels: {
      style: {
        colors: "rgba(var(--v-theme-on-surface), 0.55)",
        fontSize: "11px",
        fontWeight: 500,
      },
    },
  },
  grid: {
    borderColor: "rgba(var(--v-border-color), 0.1)",
    strokeDashArray: 4,
  },
  tooltip: {
    theme: theme.current.value.dark ? "dark" : "light",
    shared: true,
    intersect: false,
  },
}));

// Barras verticales limpias para conteos discretos (Resumen y ventas)
const barChartOptions = computed(() => ({
  chart: {
    type: "bar",
    toolbar: { show: true },
    zoom: { enabled: false },
    animations: { enabled: true, speed: 450 },
  },
  plotOptions: {
    bar: {
      borderRadius: 4,
      columnWidth: "56%",
    },
  },
  dataLabels: { enabled: false },
  ...baseAxesConfig.value,
  colors: [themeColors.value.primary],
  legend: { show: false },
}));

// Paleta sobria diferenciada por serie (sin repetir colores en Competencia)
const COMPETITOR_PALETTE = [
  "#2563EB", // Azul
  "#059669", // Verde esmeralda
  "#D97706", // Ámbar
  "#7C3AED", // Violeta
  "#0E7490", // Cian oscuro
];
const OTHERS_SERIES_COLOR = "#64748B"; // Gris pizarra

const isOthersSeries = (name) => /otros\s+competidores/i.test(String(name || ""));

const getSeriesColor = (s, index) => {
  if (s?.is_main) return themeColors.value.primary;
  if (isOthersSeries(s?.name)) return OTHERS_SERIES_COLOR;
  return COMPETITOR_PALETTE[index % COMPETITOR_PALETTE.length];
};

const orderedChartSeries = computed(() => {
  const list = [...series.value];
  const colorCursor = { i: 0 };
  const decorated = list.map((s) => {
    const color = s.is_main
      ? themeColors.value.primary
      : isOthersSeries(s.name)
        ? OTHERS_SERIES_COLOR
        : COMPETITOR_PALETTE[colorCursor.i++ % COMPETITOR_PALETTE.length];
    const rawData = Array.isArray(s.data) ? s.data : [];
    const data12m = rawData.slice(-12);
    return {
      ...s,
      data: data12m,
      _color: color,
    };
  });
  return decorated;
});

const showAllCompetitors = ref(false);

const competitorLabels12m = computed(() => {
  const labelsList = stats.value?.trend_chart?.labels;
  if (!Array.isArray(labelsList)) return [];
  return labelsList.slice(-12);
});

const competitorPeriodLabel = computed(() => {
  const list = competitorLabels12m.value;
  if (list.length === 0) return "Últimos 12 meses";
  const count = list.length;
  const first = list[0];
  const last = list[count - 1];
  return `Últimos ${count} ${count === 1 ? "mes" : "meses"} (${first} – ${last})`;
});

// Líneas rectas limpias sin leyenda duplicada ni toolbar (la tabla inferior funciona como leyenda visual)
const chartOptions = computed(() => ({
  chart: {
    type: "line",
    toolbar: { show: false },
    zoom: { enabled: false },
    animations: { enabled: true, speed: 450 },
  },
  dataLabels: { enabled: false },
  stroke: {
    curve: "straight",
    width: orderedChartSeries.value.map((s) => (s.is_main ? 3 : 1.75)),
  },
  markers: {
    size: orderedChartSeries.value.map((s) => (s.is_main ? 4 : 2.5)),
    hover: { size: 5 },
  },
  ...baseAxesConfig.value,
  xaxis: {
    ...baseAxesConfig.value.xaxis,
    categories: competitorLabels12m.value,
  },
  legend: { show: false },
  colors: orderedChartSeries.value.map((s) => s._color),
}));

// Etiqueta explícita del rango de fechas analizado en los gráficos
const trendPeriodLabel = computed(() => {
  const labelsList = stats.value?.trend_chart?.labels;
  if (!Array.isArray(labelsList) || labelsList.length === 0) return "Últimos meses";
  const count = labelsList.length;
  const first = labelsList[0];
  const last = labelsList[count - 1];
  return `Últimos ${count} ${count === 1 ? "mes" : "meses"} (${first} – ${last})`;
});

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
  const mapped = orderedChartSeries.value.map((s) => {
    // s.data ya viene recortado a los últimos 12 meses
    const data = Array.isArray(s.data) ? s.data : [];
    const total = data.reduce((acc, v) => acc + (Number(v) || 0), 0);
    const monthsCount = Math.max(1, data.length);
    const avg = Math.round((total / monthsCount) * 100) / 100;

    // Separar nombre del producto y laboratorio desde el formato "NOMBRE (LABORATORIO)"
    const rawName = String(s.name || "");
    const match = rawName.match(/^(.*)\s+\(([^()]+)\)$/);
    const displayName = match ? match[1].trim() : rawName;
    const laboratory = match ? match[2].trim() : "";

    return {
      id: s.id ?? (s.is_main ? props.product?.id ?? null : null),
      name: rawName,
      displayName,
      laboratory,
      isMain: Boolean(s.is_main),
      isOthers: isOthersSeries(rawName),
      color: s._color,
      total: Math.round(total * 100) / 100,
      avg,
      sharePct: 0,
    };
  });

  const groupTotal = mapped.reduce((acc, r) => acc + r.total, 0);
  mapped.forEach((r) => {
    r.sharePct = groupTotal > 0 ? Math.round((r.total / groupTotal) * 100) : 0;
  });

  // Ordenar por volumen descendente dejando "Otros competidores" al final
  mapped.sort((a, b) => {
    if (a.isOthers !== b.isOthers) return a.isOthers ? 1 : -1;
    if (b.total !== a.total) return b.total - a.total;
    return a.isMain ? -1 : 1;
  });

  return mapped;
});

const visibleCompetitorRows = computed(() => {
  const rows = competitorRows.value;
  if (showAllCompetitors.value || rows.length <= 3) return rows;

  const top3 = rows.slice(0, 3);
  if (top3.some((r) => r.isMain)) {
    return top3;
  }

  const mainRow = rows.find((r) => r.isMain);
  return mainRow ? [...rows.slice(0, 2), mainRow] : top3;
});

const groupTotalUnits = computed(() =>
  Math.round(competitorRows.value.reduce((acc, r) => acc + r.total, 0) * 100) / 100,
);

const mainCompetitorRank = computed(() => {
  const realRows = competitorRows.value.filter((r) => !r.isOthers);
  const idx = realRows.findIndex((r) => r.isMain);
  return idx >= 0 ? { rank: idx + 1, total: realRows.length } : null;
});

const mainCompetitorSharePct = computed(() => {
  const mainRow = competitorRows.value.find((r) => r.isMain);
  return mainRow ? mainRow.sharePct : 0;
});

const formatUnitsNumber = (val) => {
  const num = Number(val || 0);
  return num.toLocaleString("es-VE", {
    maximumFractionDigits: num % 1 === 0 ? 0 : 2,
  });
};

const showCompetitorsTab = computed(() => {
  return showCompetitors.value && Boolean(props.product?.group_id || series.value.length > 1);
});

const showLotsRulesTab = computed(() => {
  return !props.isMaster && (showStock.value || showLots.value || isPharmacy.value);
});

const formatHistoryCost = (val) => {
  return props.isMaster ? formatPrice(val, "USD") : formatPriceWithCurrency(val);
};

const showPriceHistoryTab = computed(() => {
  return props.isMaster || canViewCost.value || canViewPrice.value;
});

const showPharmacyProfitability = computed(() => {
  return (props.isMaster || isPharmacy.value) && canViewCost.value;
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
    const response = await axios.get(`/products/${props.product.id}/stats`, requestConfig.value);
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
    const { data } = await axios.get(`/products/${productId}/price-history`, requestConfig.value);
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
    const { data } = await axios.get(`/products/${productId}/profitability`, requestConfig.value);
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
  if (!productId || props.isMaster || !isPharmacy.value) return;
  if (loadedRegulatoryForId.value === productId) return;

  loadingRegulatory.value = true;
  regulatoryError.value = null;
  try {
    const { data } = await axios.get(`/products/${productId}/regulatory-summary`, requestConfig.value);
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
      showAllCompetitors.value = false;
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
  if (tab === "lotes" && props.modelValue && !props.isMaster && isPharmacy.value) {
    fetchRegulatorySummary();
  }
});

const currentStock = computed(() => {
  if (props.isMaster && stats.value?.available_stock !== undefined && stats.value?.available_stock !== null) {
    return Number(stats.value.available_stock);
  }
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
const formatQuantityByUnit = (qty, item, defaultUnitLabel = "uds.") => {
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
    return `${stock.toString().replace(".", ",")} uds.`;
  }
  return `${stock.toString().replace(".", ",")} ${defaultUnitLabel}`;
};

const formatIngredientStock = (item) => {
  if (!item) return "0 uds.";
  return formatQuantityByUnit(item.stock_calculado ?? item.stock ?? 0, item, "uds.");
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
  if (rawDate === "EXPIRADO") return "text-error font-weight-semibold";
  const exp = parseLocalDate(rawDate);
  if (!exp) return "text-medium-emphasis";
  const today = new Date();
  today.setHours(0, 0, 0, 0);
  const diffDays = Math.round((exp.getTime() - today.getTime()) / (1000 * 60 * 60 * 24));
  // Semáforo Quiet UI: fechas lejanas (>90d) permanecen neutras
  if (diffDays <= 30) return "text-error font-weight-semibold";
  if (diffDays <= 90) return "text-warning font-weight-medium";
  return "text-medium-emphasis";
};

const nextExpirationFormatted = computed(() => formatIngredientExp(props.product));

const formatIngredientStockQuantity = (qty) => {
  return formatQuantityByUnit(qty, props.product, "uds.");
};

// Micro-Insight de 1 línea calculado con datos ya disponibles
const microInsight = computed(() => {
  if (!props.product) return null;
  const alerts = [];
  let severity = "warning";
  let icon = "tabler-sparkles";

  if (showStock.value && currentStock.value <= 0) {
    alerts.push("Producto agotado");
    severity = "error";
    icon = "tabler-package-off";
  } else if (showStock.value && isLowReorder.value) {
    alerts.push(`Stock bajo punto de reorden (${formatIngredientStock(props.product)})`);
    severity = "warning";
    icon = "tabler-alert-triangle";
  }

  const mc = marketComparison.value;
  if (canViewCost.value && mc && mc.best_supplier_price_usd !== null && mc.best_supplier_price_usd !== undefined) {
    const gap = Number(mc.cost_gap_pct);
    if (!props.isMaster && Number.isFinite(gap) && gap < 0 && mc.suggested_supplier_name) {
      alerts.push(
        `Mejor opción en ${mc.suggested_supplier_name}: ${formatPrice(mc.best_supplier_price_usd, "USD")} (${gap}% vs costo actual)`,
      );
      if (severity !== "error" && alerts.length === 1) {
        severity = "success";
        icon = "tabler-trending-down";
      }
    }
  }

  if (alerts.length === 0) return null;
  return {
    text: alerts.join(" · "),
    color: severity,
    icon,
    showOfferCta: Boolean(mc?.suggested_supplier_name && Number(mc?.cost_gap_pct) < 0),
  };
});

// Verifica si las 3 reglas de stock están sin configurar
const allRulesEmpty = computed(() => {
  const p = props.product;
  if (!p) return false;
  return (
    (p.min_stock === null || p.min_stock === undefined || p.min_stock === "") &&
    (p.reorder_point === null || p.reorder_point === undefined || p.reorder_point === "") &&
    (p.max_stock === null || p.max_stock === undefined || p.max_stock === "")
  );
});

const copiedBarcodeKey = ref(null);
let barcodeCopyTimer = null;

const copyBarcodeValue = async (value, key) => {
  if (!value) return;
  try {
    if (typeof navigator !== "undefined" && navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(String(value));
    }
    copiedBarcodeKey.value = key;
    clearTimeout(barcodeCopyTimer);
    barcodeCopyTimer = setTimeout(() => {
      copiedBarcodeKey.value = null;
    }, 1500);
  } catch (e) {
    toast.error("No se pudo copiar el código.");
  }
};

const handleEditFromStats = () => {
  if (!props.product) return;
  emit("edit-product", props.product);
};

const handleCreateOrderOffer = (offer) => {
  if (!props.product) return;
  emit("create-order-offer", { product: props.product, offer });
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
  if (lastCostVariationPct.value === null || lastCostVariationPct.value === 0) return "neutral";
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
    scrollable
    content-class="tova-side-drawer-content"
    :width="drawerWidth"
    max-width="100vw"
    transition="slide-x-reverse-transition"
    @update:model-value="(val) => { if (!val) closeDialog() }"
  >
    <VCard
      v-if="props.product"
      class="d-flex flex-column h-100 rounded-0 bg-surface"
      elevation="0"
    >
      <!-- Cabecera neutra fija (sticky) + franja de Micro-Insight de ancho completo -->
      <div class="drawer-sticky-header bg-surface flex-shrink-0">
        <!-- Línea 1: #ID · Nombre · Laboratorio | Navegación < > × -->
        <div
          class="px-4 px-sm-6 py-2.5 d-flex align-center gap-2 min-width-0"
          :class="{ 'border-b': !microInsight }"
        >
          <VAvatar
            color="primary"
            variant="tonal"
            :size="xs ? 28 : 30"
            rounded="lg"
            class="flex-shrink-0"
          >
            <VIcon
              icon="tabler-chart-histogram"
              :size="xs ? 15 : 17"
            />
          </VAvatar>

          <div class="d-flex align-center flex-wrap gap-2 min-width-0 flex-grow-1">
            <span class="barcode-mono text-caption text-medium-emphasis flex-shrink-0">
              #{{ props.product.id }}
            </span>
            <span class="text-medium-emphasis opacity-50 flex-shrink-0">·</span>
            <h2 class="text-subtitle-1 font-weight-semibold text-high-emphasis mb-0 text-truncate" style="max-inline-size: 100%;">
              {{ props.product.name }}
            </h2>
            <VChip
              v-if="props.product.laboratory?.name || props.product.laboratory_name"
              size="x-small"
              variant="flat"
              class="header-lab-chip font-weight-medium flex-shrink-0"
            >
              {{ props.product.laboratory?.name || props.product.laboratory_name }}
            </VChip>
            <VChip
              v-if="props.isMaster"
              size="x-small"
              color="primary"
              variant="tonal"
              class="font-weight-medium flex-shrink-0"
            >
              Global{{ stats?.tenants_count !== undefined ? ` · ${stats.tenants_count} ${stats.tenants_count === 1 ? 'farmacia' : 'farmacias'}` : '' }}
            </VChip>
          </div>

          <!-- Navegación continua anterior / siguiente -->
          <div v-if="hasPrev || hasNext" class="d-none d-sm-flex align-center gap-1 flex-shrink-0">
            <VBtn
              icon="tabler-chevron-left"
              variant="outlined"
              color="default"
              size="x-small"
              class="quiet-icon-btn"
              :disabled="!hasPrev"
              title="Producto anterior"
              @click="emit('prev-product')"
            />
            <VBtn
              icon="tabler-chevron-right"
              variant="outlined"
              color="default"
              size="x-small"
              class="quiet-icon-btn"
              :disabled="!hasNext"
              title="Producto siguiente"
              @click="emit('next-product')"
            />
          </div>

          <VBtn
            icon="tabler-x"
            variant="text"
            color="default"
            size="small"
            class="text-medium-emphasis flex-shrink-0"
            @click="closeDialog"
          />
        </div>

        <!-- Franja de Micro-Insight de ancho completo -->
        <div
          v-if="microInsight"
          class="micro-insight-strip d-flex align-center justify-space-between flex-wrap gap-2"
          :class="`micro-insight-strip--${microInsight.color || 'neutral'}`"
        >
          <div class="d-flex align-center gap-2 min-width-0">
            <VIcon :icon="microInsight.icon" :color="microInsight.color" size="15" class="flex-shrink-0" />
            <span class="text-caption font-weight-medium text-high-emphasis">
              {{ microInsight.text }}
            </span>
          </div>
          <VBtn
            v-if="microInsight.showOfferCta && showPriceHistoryTab && activeTab !== 'precios'"
            variant="text"
            color="primary"
            size="x-small"
            class="text-none font-weight-semibold px-1.5"
            height="24"
            append-icon="tabler-arrow-right"
            @click="activeTab = 'precios'"
          >
            Ver comparativo
          </VBtn>
        </div>
      </div>

      <!-- Barra de pestañas fija (sticky) -->
      <VTabs
        v-model="activeTab"
        color="primary"
        bg-color="surface"
        class="border-b flex-shrink-0 px-2 px-sm-4"
        density="compact"
        show-arrows
      >
        <VTab value="resumen" class="font-weight-medium text-none">
          <VIcon icon="tabler-chart-bar" size="17" class="me-1.5" />
          Resumen y ventas
        </VTab>
        <VTab v-if="showCompetitorsTab" value="competencia" class="font-weight-medium text-none">
          <VIcon icon="tabler-users-group" size="17" class="me-1.5" />
          Competencia (Grupo)
        </VTab>
        <VTab v-if="showLotsRulesTab" value="lotes" class="font-weight-medium text-none">
          <VIcon icon="tabler-packages" size="17" class="me-1.5" />
          {{ showLots ? 'Lotes, reglas y códigos' : 'Reglas y códigos' }}
        </VTab>
        <VTab v-if="showPriceHistoryTab" value="precios" class="font-weight-medium text-none">
          <VIcon icon="tabler-history" size="17" class="me-1.5" />
          Historial de precios
        </VTab>
        <VTab v-if="showDishesTab" value="platos" class="font-weight-medium text-none">
          <VIcon icon="tabler-chef-hat" size="17" class="me-1.5" />
          Recetas / platos
          <VChip
            v-if="usedInDishes.length > 0"
            size="x-small"
            color="primary"
            variant="tonal"
            class="ms-1.5 font-weight-semibold tabular-cell"
          >
            {{ usedInDishes.length }}
          </VChip>
        </VTab>
      </VTabs>

      <!-- Cuerpo scrollable -->
      <div class="pa-3 pa-sm-4 bg-light overflow-y-auto flex-grow-1">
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
                  <VCard variant="flat" class="pa-3 rounded-lg border shadow-sm bg-surface flex-grow-1 d-flex flex-column align-center justify-center">
                    <template v-if="showCompetitors && props.product?.group_id">
                      <div class="section-title mb-1">Preferencia de compra</div>
                      <VueApexCharts
                        :key="`mkt-${props.product?.id}`"
                        type="radialBar"
                        height="170"
                        :options="marketShareOptions"
                        :series="marketShareSeries"
                      />
                      <div class="text-super-xs font-weight-bold text-center text-medium-emphasis px-2">
                        Participación dentro de su grupo competitivo.
                      </div>
                    </template>
                    <template v-else>
                      <div class="section-title mb-2">
                        {{ isIngredient ? 'Estado del ingrediente' : `Estado del ${labels.productSingular.toLowerCase()}` }}
                      </div>
                      <VChip
                        :color="ingredientStatusColor"
                        size="default"
                        label
                        variant="tonal"
                        class="font-weight-black text-subtitle-2 px-4 py-2"
                      >
                        <VIcon start icon="tabler-info-circle" size="18" />
                        {{ ingredientStatusLabel }}
                      </VChip>
                    </template>

                    <div v-if="showStock || showExpirations" class="text-caption font-weight-medium text-medium-emphasis mt-2 text-center leading-relaxed w-100 border-t pt-2">
                      <div v-if="showStock" class="d-flex justify-space-between align-center">
                        <span>Stock actual</span>
                        <span class="tabular-cell" :class="isLowReorder ? 'text-warning font-weight-semibold' : 'text-high-emphasis font-weight-semibold'">
                          {{ props.isMaster ? `${stats.available_stock ?? 0} uds.` : formatIngredientStock(props.product) }}
                        </span>
                      </div>
                      <div v-if="!props.isMaster && showStock && (blockedStock > 0 || props.product?.blocked_stock !== undefined)" class="d-flex justify-space-between align-center mt-1">
                        <span>Stock bloqueado</span>
                        <span class="tabular-cell" :class="blockedStock > 0 ? 'text-error font-weight-semibold' : 'text-medium-emphasis'">
                          {{ formatIngredientStockQuantity(blockedStock) }}
                        </span>
                      </div>
                      <div v-if="!props.isMaster && showExpirations" class="d-flex justify-space-between align-center mt-1">
                        <span>Próx. vencimiento</span>
                        <span class="tabular-cell" :class="getExpirationColorClass(nextExpirationFormatted)">
                          {{ nextExpirationFormatted }}
                        </span>
                      </div>
                    </div>
                  </VCard>

                  <div class="d-flex gap-2">
                    <div class="flex-grow-1" style="flex: 1 1 0;">
                      <AppKpiCard
                        :label="isIngredient ? 'Gastado' : 'Total vendido'"
                        :value="isIngredient ? formatIngredientStockQuantity(stats.total_units_sold) : stats.total_units_sold"
                        :unit="!isIngredient && showStock ? 'uds.' : ''"
                        subtitle="Total histórico"
                        compact
                      />
                    </div>
                    <div class="flex-grow-1" style="flex: 1 1 0;">
                      <AppKpiCard
                        label="Promedio mensual"
                        :value="isIngredient ? formatIngredientStockQuantity(stats.monthly_average) : stats.monthly_average"
                        :unit="!isIngredient && showStock ? 'uds./mes' : '/mes'"
                        subtitle="Ritmo activo"
                        compact
                      />
                    </div>
                  </div>
                </VCol>

                <VCol cols="12" md="8">
                  <VCard variant="flat" class="pa-3 rounded-lg border bg-surface h-100 d-flex flex-column quiet-panel">
                    <div class="d-flex align-start justify-space-between flex-wrap gap-2 mb-1">
                      <div class="d-flex flex-column">
                        <span class="text-subtitle-2 font-weight-semibold text-high-emphasis">
                          {{ isIngredient ? 'Consumo mensual' : 'Ventas mensuales' }}
                        </span>
                        <span class="text-caption text-medium-emphasis">
                          {{ trendPeriodLabel }} · Unidades discretas por mes
                        </span>
                      </div>
                    </div>

                    <div v-if="Number(stats.total_units_sold) === 0" class="flex-grow-1 d-flex flex-column align-center justify-center py-6 text-center">
                      <VIcon icon="tabler-chart-bar-off" size="36" color="disabled" class="mb-2" />
                      <div class="text-body-2 font-weight-medium text-medium-emphasis">
                        {{ isIngredient ? 'Sin consumos registrados' : 'Sin ventas registradas' }}
                      </div>
                      <div class="text-caption text-disabled mt-1">
                        {{ isIngredient ? 'Este ingrediente aún no registra salidas en el período.' : 'Este producto aún no registra ventas completadas en el período.' }}
                      </div>
                    </div>

                    <div v-else class="mx-n2 chart-hover-toolbar">
                      <VueApexCharts
                        :key="`main-${props.product?.id}`"
                        type="bar"
                        height="225"
                        :options="barChartOptions"
                        :series="mainOnlySeries"
                      />
                    </div>
                  </VCard>
                </VCol>

                <VCol cols="12">
                  <VRow dense>
                    <VCol cols="12" sm="4">
                      <AppKpiCard
                        :label="isIngredient ? 'Consumo últimos 30 días' : 'Ventas últimos 30 días'"
                        :value="isIngredient ? formatIngredientStockQuantity(stats.sales_last_30d ?? 0) : (stats.sales_last_30d ?? 0)"
                        :unit="!isIngredient && showStock ? 'uds.' : ''"
                        compact
                      />
                    </VCol>
                    <VCol cols="12" sm="4">
                      <AppKpiCard
                        label="Cobertura (DOH)"
                        :value="stats.days_of_inventory !== null && stats.days_of_inventory !== undefined ? `${stats.days_of_inventory} ${stats.days_of_inventory === 1 ? 'día' : 'días'}` : '—'"
                        compact
                      />
                    </VCol>
                    <VCol cols="12" sm="4">
                      <AppKpiCard
                        label="Agotamiento estimado"
                        :value="stats.estimated_stockout_date ? formatDateSimple(stats.estimated_stockout_date) : '—'"
                        :accent-color="stats.estimated_stockout_date && stats.days_of_inventory !== null && stats.days_of_inventory <= 15 ? 'warning' : ''"
                        compact
                      />
                    </VCol>
                  </VRow>
                </VCol>

                <VCol cols="12">
                  <VCard variant="flat" class="px-3 py-2 rounded-lg border bg-surface d-flex align-center justify-space-between flex-wrap gap-2 quiet-panel">
                    <div class="d-flex align-center gap-2">
                      <VIcon icon="tabler-history" size="17" class="text-medium-emphasis" />
                      <span class="text-caption font-weight-medium text-medium-emphasis">
                        {{ isIngredient ? 'Último consumo registrado' : 'Última venta registrada' }}
                      </span>
                    </div>
                    <template v-if="stats.last_sale">
                      <div class="d-flex align-center gap-5">
                        <div class="d-flex flex-column align-end">
                          <span class="text-super-xs text-medium-emphasis">Fecha</span>
                          <span class="text-caption font-weight-semibold text-high-emphasis tabular-cell">{{ formatDateSimple(stats.last_sale.date) }}</span>
                        </div>
                        <div v-if="!props.isMaster && !isIngredient && canViewPrice" class="d-flex flex-column align-end">
                          <span class="text-super-xs text-medium-emphasis">Precio</span>
                          <span class="text-caption font-weight-semibold text-high-emphasis tabular-cell">{{ formatPrice(stats.last_sale.price, stats.last_sale.currency) }}</span>
                        </div>
                        <div class="d-flex flex-column align-end">
                          <span class="text-super-xs text-medium-emphasis">Cantidad</span>
                          <span class="text-caption font-weight-semibold text-high-emphasis tabular-cell">{{ (!showStock || isSaasAdmin) ? stats.last_sale.quantity : formatIngredientStockQuantity(stats.last_sale.quantity) }}</span>
                        </div>
                      </div>
                    </template>
                    <span v-else class="text-caption text-medium-emphasis">
                      {{ isIngredient ? 'Sin consumos previos' : 'Sin ventas previas' }}
                    </span>
                  </VCard>
                </VCol>

                <!-- Desglose de Venta Fraccionada (Cajas vs. Blísteres/Fracciones) -->
                <VCol v-if="isPharmacy && props.product.allow_fractional_sale && fractionalBreakdown" cols="12">
                  <VCard variant="flat" class="pa-3 rounded-lg border shadow-sm bg-surface">
                    <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-2">
                      <div class="d-flex align-center gap-2">
                        <VIcon icon="tabler-cut" size="17" class="text-medium-emphasis" />
                        <span class="section-title">
                          Desglose de venta: cajas vs. {{ fractionalBreakdown.fraction_unit_name }}
                        </span>
                      </div>
                      <VChip size="x-small" variant="outlined" class="font-weight-medium text-medium-emphasis tabular-cell">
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
            <div class="d-flex flex-column gap-2.5">
              <!-- Bloque 1: Franja compacta de 3 mini-KPIs del grupo -->
              <VRow dense>
                <VCol cols="12" sm="4">
                  <AppKpiCard
                    label="Posición en el grupo"
                    :value="mainCompetitorRank ? `#${mainCompetitorRank.rank} de ${mainCompetitorRank.total}` : '—'"
                    compact
                  />
                </VCol>
                <VCol cols="12" sm="4">
                  <AppKpiCard
                    label="Total del grupo (12m)"
                    :value="formatUnitsNumber(groupTotalUnits)"
                    unit="uds."
                    compact
                  />
                </VCol>
                <VCol cols="12" sm="4">
                  <AppKpiCard
                    label="Participación actual"
                    :value="`${mainCompetitorSharePct}%`"
                    compact
                  />
                </VCol>
              </VRow>

              <!-- Bloque 2: Gráfico a 100% de ancho -->
              <VCard variant="flat" class="rounded-lg border bg-surface d-flex flex-column quiet-panel overflow-hidden">
                <div class="px-4 py-2 border-b d-flex align-center justify-space-between gap-2">
                  <span class="comp-card-title text-high-emphasis text-truncate">
                    Comparativo de ventas vs competidores del grupo
                  </span>
                  <span class="comp-card-subtitle text-medium-emphasis text-no-wrap flex-shrink-0">
                    {{ competitorPeriodLabel }}
                  </span>
                </div>
                <div class="px-3 py-1">
                  <VueApexCharts
                    v-if="stats"
                    :key="`comp-${props.product?.id}`"
                    type="line"
                    height="205"
                    :options="chartOptions"
                    :series="orderedChartSeries"
                  />
                </div>
              </VCard>

              <!-- Bloque 3: Tabla Ranking del grupo (Top 3 + Ver todos) -->
              <VCard variant="flat" class="rounded-lg border bg-surface overflow-hidden d-flex flex-column quiet-panel">
                <div class="px-4 py-2 border-b d-flex align-center justify-space-between gap-2">
                  <span class="comp-card-title text-high-emphasis">Ranking del grupo</span>
                  <span class="comp-card-subtitle text-medium-emphasis text-no-wrap">
                    {{ competitorRows.length }} {{ competitorRows.length === 1 ? 'producto' : 'productos' }}
                  </span>
                </div>
                <VTable density="compact" class="ranking-compact-table">
                  <thead>
                    <tr>
                      <th class="text-caption font-weight-semibold">Producto</th>
                      <th class="text-caption font-weight-semibold text-end text-no-wrap">Total período</th>
                      <th class="text-caption font-weight-semibold text-end text-no-wrap">Promedio mensual</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="row in visibleCompetitorRows" :key="row.name" :class="{ 'bg-primary-lighten-5': row.isMain }">
                      <td class="py-1.5">
                        <div class="d-flex align-center min-width-0" style="gap: 8px;">
                          <span
                            class="series-dot flex-shrink-0"
                            :style="{ backgroundColor: row.color }"
                          />
                          <template v-if="row.id">
                            <span
                              v-if="props.isMaster"
                              class="barcode-mono text-medium-emphasis flex-shrink-0"
                              style="font-size: 11px;"
                            >
                              {{ row.id }}
                            </span>
                            <a
                              v-else
                              :href="`/inventory/traceability?q=${row.id}`"
                              target="_blank"
                              rel="noopener noreferrer"
                              class="barcode-mono text-medium-emphasis id-trace-link text-decoration-none flex-shrink-0"
                              style="font-size: 11px;"
                              title="Ver trazabilidad del producto"
                              @click.stop
                            >
                              {{ row.id }}
                            </a>
                          </template>
                          <span
                            class="text-body-2 text-high-emphasis text-truncate"
                            :class="row.isMain ? 'font-weight-semibold' : 'font-weight-medium'"
                          >
                            {{ row.displayName }}
                          </span>
                          <span v-if="row.laboratory" class="text-caption text-medium-emphasis text-truncate flex-shrink-0 d-none d-sm-inline">
                            {{ row.laboratory }}
                          </span>
                          <VChip
                            v-if="row.isMain"
                            size="x-small"
                            color="primary"
                            variant="tonal"
                            class="font-weight-semibold flex-shrink-0"
                          >
                            Actual
                          </VChip>
                        </div>
                      </td>
                      <td class="text-end py-1.5">
                        <div class="d-inline-flex align-center justify-end gap-2">
                          <span class="font-weight-semibold text-high-emphasis tabular-cell text-no-wrap">
                            {{ formatUnitsNumber(row.total) }} uds.
                          </span>
                          <div class="comp-share-track flex-shrink-0">
                            <div
                              class="comp-share-fill"
                              :style="{ width: `${row.sharePct}%`, backgroundColor: row.color }"
                            />
                          </div>
                          <span class="text-caption text-medium-emphasis tabular-cell text-no-wrap" style="min-inline-size: 32px;">
                            {{ row.sharePct }}%
                          </span>
                        </div>
                      </td>
                      <td class="text-end py-1.5 text-medium-emphasis tabular-cell text-no-wrap" style="font-size: 12.5px; font-weight: 400;">
                        {{ formatUnitsNumber(row.avg) }} uds./mes
                      </td>
                    </tr>
                  </tbody>
                </VTable>
                <div
                  v-if="competitorRows.length > 3"
                  class="py-1 border-t d-flex justify-center"
                >
                  <VBtn
                    variant="text"
                    color="primary"
                    size="small"
                    class="text-none font-weight-semibold"
                    @click="showAllCompetitors = !showAllCompetitors"
                  >
                    {{ showAllCompetitors ? 'Mostrar menos' : `Ver todos (${competitorRows.length} productos)` }}
                  </VBtn>
                </div>
              </VCard>
            </div>
          </VWindowItem>

          <!-- PESTAÑA 3: LOTES, REGLAS Y CÓDIGOS -->
          <VWindowItem v-if="showLotsRulesTab" value="lotes">
            <VRow dense>
              <!-- Umbrales, Reglas y Fraccionamiento -->
              <VCol cols="12">
                <VCard variant="flat" class="pa-4 rounded-lg border shadow-sm bg-surface mb-3">
                  <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-3">
                    <div class="d-flex align-center gap-2">
                      <span class="section-title">
                        Reglas operativas y códigos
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
                    <VChip v-if="isPharmacy && props.product.psychotropic" color="warning" size="small" variant="tonal" class="font-weight-medium">
                      <VIcon icon="tabler-pill" size="14" class="me-1" /> Psicotrópico
                    </VChip>
                    <VChip v-if="props.product.requires_cold_chain" size="small" variant="outlined" class="font-weight-medium text-medium-emphasis">
                      <VIcon icon="tabler-snowflake" size="14" class="me-1" /> {{ isMiniMarket ? 'Refrigerado / nevera' : 'Cadena de frío' }}
                    </VChip>
                    <VChip v-if="isPharmacy && props.product.is_chronic" size="small" variant="outlined" class="font-weight-medium text-medium-emphasis">
                      <VIcon icon="tabler-calendar-time" size="14" class="me-1" /> Crónico ({{ props.product.treatment_duration_days || 30 }}d)
                    </VChip>
                    <VChip v-if="isPharmacy && props.product.exclude_from_promotions" color="error" size="small" variant="tonal" class="font-weight-medium">
                      <VIcon icon="tabler-discount-off" size="14" class="me-1" /> Excluido de promos
                    </VChip>
                    <VChip v-if="isPharmacy && props.product.allow_fractional_sale" size="small" variant="outlined" class="font-weight-medium text-medium-emphasis">
                      <VIcon icon="tabler-cut" size="14" class="me-1" />
                      {{ props.product.fraction_unit_name || 'Fracción' }} (x{{ props.product.fractions_per_box }})
                      <span v-if="canViewPrice && props.product.fraction_sale_price" class="ms-1 tabular-cell">
                        — {{ formatPriceWithCurrency(props.product.fraction_sale_price) }}
                      </span>
                    </VChip>
                  </div>

                  <!-- Umbrales de stock compactos (con CTA inline si están vacíos) -->
                  <div v-if="showStock" class="mb-3">
                    <div
                      v-if="allRulesEmpty"
                      class="d-flex align-center justify-space-between flex-wrap gap-2 pa-3 rounded-lg border quiet-empty-inline"
                    >
                      <span class="text-caption text-medium-emphasis">
                        Sin reglas de stock configuradas (mínimo, punto de reorden y máximo).
                      </span>
                      <VBtn
                        variant="text"
                        color="primary"
                        size="small"
                        class="text-none font-weight-semibold px-2"
                        append-icon="tabler-arrow-right"
                        @click="handleEditFromStats"
                      >
                        Configurar reglas
                      </VBtn>
                    </div>
                    <VRow v-else dense>
                      <VCol cols="4">
                        <AppKpiCard
                          label="Stock mínimo"
                          :value="props.product.min_stock ?? '—'"
                          :unit="props.product.min_stock !== null && props.product.min_stock !== undefined ? 'uds.' : ''"
                          compact
                        />
                      </VCol>
                      <VCol cols="4">
                        <AppKpiCard
                          label="Punto de reorden"
                          :value="props.product.reorder_point ?? '—'"
                          :unit="props.product.reorder_point !== null && props.product.reorder_point !== undefined ? 'uds.' : ''"
                          :accent-color="isLowReorder ? 'warning' : ''"
                          compact
                        />
                      </VCol>
                      <VCol cols="4">
                        <AppKpiCard
                          label="Stock máximo"
                          :value="props.product.max_stock ?? '—'"
                          :unit="props.product.max_stock !== null && props.product.max_stock !== undefined ? 'uds.' : ''"
                          compact
                        />
                      </VCol>
                    </VRow>
                  </div>

                  <!-- Códigos de barra (monospace neutro con copiar) -->
                  <div class="d-flex flex-wrap align-center gap-2 mt-2">
                    <span class="text-caption font-weight-medium text-medium-emphasis">Códigos de barra:</span>
                    <VChip
                      v-if="props.product.barcode"
                      size="small"
                      variant="outlined"
                      class="barcode-mono text-high-emphasis cursor-pointer"
                      @click="copyBarcodeValue(props.product.barcode, 'main')"
                    >
                      <span>{{ props.product.barcode }}</span>
                      <span class="text-medium-emphasis ms-1 font-weight-regular">(principal)</span>
                      <VIcon
                        :icon="copiedBarcodeKey === 'main' ? 'tabler-check' : 'tabler-copy'"
                        :color="copiedBarcodeKey === 'main' ? 'success' : undefined"
                        size="13"
                        class="ms-1.5"
                      />
                    </VChip>
                    <VChip
                      v-for="alt in (props.product.alternate_barcodes || [])"
                      :key="alt.barcode"
                      size="small"
                      variant="outlined"
                      class="barcode-mono text-medium-emphasis cursor-pointer"
                      @click="copyBarcodeValue(alt.barcode, alt.barcode)"
                    >
                      <span>{{ alt.barcode }}</span>
                      <span v-if="alt.label" class="ms-1">({{ alt.label }})</span>
                      <VIcon
                        :icon="copiedBarcodeKey === alt.barcode ? 'tabler-check' : 'tabler-copy'"
                        :color="copiedBarcodeKey === alt.barcode ? 'success' : undefined"
                        size="13"
                        class="ms-1.5"
                      />
                    </VChip>
                    <span v-if="!props.product.barcode && !(props.product.alternate_barcodes?.length)" class="text-caption text-medium-emphasis">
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
                      <span class="section-title">
                        Resumen regulatorio (farmacia)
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
                    <VRow dense class="mb-3">
                      <VCol v-if="props.product.psychotropic && regulatorySummary?.psychotropic" cols="12" sm="6" md="4">
                        <AppKpiCard
                          label="Saldo en psicotrópicos"
                          :value="regulatorySummary.psychotropic.balance"
                          unit="uds."
                          accent-color="warning"
                          compact
                        />
                      </VCol>

                      <VCol v-if="props.product.is_chronic" cols="12" sm="6" md="4">
                        <AppKpiCard
                          label="Clientes crónicos activos"
                          :value="regulatorySummary?.chronic_clients_count ?? 0"
                          :unit="(regulatorySummary?.chronic_clients_count ?? 0) === 1 ? 'paciente' : 'pacientes'"
                          compact
                        />
                      </VCol>
                    </VRow>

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
                    <span class="text-subtitle-2 font-weight-semibold text-high-emphasis">Lotes activos</span>
                    <div class="d-flex align-center gap-2">
                      <VChip
                        v-if="isPharmacy && canViewCost && regulatorySummary?.total_capital_at_risk !== null && regulatorySummary?.total_capital_at_risk !== undefined"
                        size="x-small"
                        color="error"
                        variant="tonal"
                        class="font-weight-semibold tabular-cell"
                      >
                        Capital en riesgo: {{ formatPriceWithCurrency(regulatorySummary.total_capital_at_risk) }}
                      </VChip>
                      <VChip size="x-small" variant="outlined" class="font-weight-medium text-medium-emphasis tabular-cell">
                        {{ mergedLots.length }} {{ mergedLots.length === 1 ? 'lote' : 'lotes' }}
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
                <span class="section-title">Comparativo de droguerías y mercado</span>
                <div class="d-flex align-center gap-2">
                  <VChip
                    v-if="marketComparison?.active_suppliers_count"
                    size="x-small"
                    variant="outlined"
                    class="font-weight-medium text-medium-emphasis tabular-cell"
                  >
                    {{ marketComparison.active_suppliers_count }} {{ marketComparison.active_suppliers_count === 1 ? 'droguería' : 'droguerías' }}
                  </VChip>
                  <VChip size="x-small" variant="outlined" class="font-weight-medium text-medium-emphasis">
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
                <!-- Resumen unificado de 3 KPIs (Quiet UI) -->
                <VRow dense class="pa-3">
                  <VCol cols="12" sm="4">
                    <AppKpiCard
                      v-if="props.isMaster"
                      label="Mínimo / promedio mercado"
                      :value="`${marketComparison.market_min_usd !== null && marketComparison.market_min_usd !== undefined ? formatPrice(marketComparison.market_min_usd, 'USD') : '—'} / ${marketComparison.market_avg_usd !== null && marketComparison.market_avg_usd !== undefined ? formatPrice(marketComparison.market_avg_usd, 'USD') : '—'}`"
                      subtitle="Sin descuentos por farmacia"
                      compact
                    />
                    <AppKpiCard
                      v-else
                      label="Costo actual / PVP"
                      :value="`${formatPrice(marketComparison.current_unit_cost_usd ?? 0, 'USD')} / ${formatPrice(marketComparison.current_sale_price_usd ?? 0, 'USD')}`"
                      :trend-label="marketComparison.current_margin_pct !== null && marketComparison.current_margin_pct !== undefined ? `Margen ${marketComparison.current_margin_pct}%` : ''"
                      :trend-color="marketComparison.current_margin_pct >= 0 ? 'success' : 'error'"
                      compact
                    />
                  </VCol>

                  <VCol cols="12" sm="4">
                    <AppKpiCard
                      :label="marketComparison.best_available_only ? 'Mejor droguería (con stock)' : 'Mejor droguería'"
                      :value="marketComparison.best_supplier_price_usd !== null && marketComparison.best_supplier_price_usd !== undefined ? formatPrice(marketComparison.best_supplier_price_usd, 'USD') : '—'"
                      :subtitle="marketComparison.suggested_supplier_name ? `${marketComparison.suggested_supplier_name}${marketComparison.suggested_supplier_stock !== null && marketComparison.suggested_supplier_stock !== undefined ? ` · ${marketComparison.suggested_supplier_stock} uds.` : ''}` : 'Sin oferta activa'"
                      :trend-label="!props.isMaster && marketComparison.cost_gap_pct !== null && marketComparison.cost_gap_pct !== undefined ? costGapLabel : ''"
                      :trend-color="costGapColor"
                      :accent-color="costGapColor === 'success' ? 'success' : ''"
                      compact
                    />
                  </VCol>

                  <VCol cols="12" sm="4">
                    <AppKpiCard
                      label="Variación semanal"
                      :value="marketComparison.market_avg_usd !== null && marketComparison.market_avg_usd !== undefined ? `Prom. ${formatPrice(marketComparison.market_avg_usd, 'USD')}` : '—'"
                      :subtitle="marketComparison.market_week_key ? `Semana ${marketComparison.market_week_key} · ${marketComparison.market_suppliers_count ?? 0} prov.` : 'Sin snapshot semanal'"
                      :trend-label="marketVariationPct !== null ? marketVariationLabel : ''"
                      :trend-color="marketVariationColor"
                      compact
                    />
                  </VCol>
                </VRow>

                <!-- Tabla comparativa de todas las droguerías activas -->
                <div class="border-t">
                  <div class="px-3 py-2 d-flex align-center justify-space-between">
                    <span class="text-caption font-weight-semibold text-medium-emphasis">
                      Precios actuales por droguería
                    </span>
                  </div>
                  <VTable v-if="supplierOffers.length > 0" density="compact">
                    <thead>
                      <tr>
                        <th class="text-caption font-weight-semibold">Droguería</th>
                        <th class="text-caption font-weight-semibold text-end">Precio USD</th>
                        <th v-if="!props.isMaster" class="text-caption font-weight-semibold text-end">vs costo</th>
                        <th class="text-caption font-weight-semibold text-end">Stock</th>
                        <th class="text-caption font-weight-semibold text-end">Actualización</th>
                        <th class="text-caption font-weight-semibold text-end">Acción</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="offer in supplierOffers" :key="offer.supplier_id">
                        <td class="text-caption font-weight-medium">
                          <div class="d-flex align-center gap-1.5">
                            <span>{{ offer.supplier_name }}</span>
                            <VChip
                              v-if="offer.is_best"
                              size="x-small"
                              color="success"
                              variant="tonal"
                              class="font-weight-semibold"
                            >
                              Mejor
                            </VChip>
                          </div>
                        </td>
                        <td class="text-end text-caption tabular-cell">
                          <strong class="text-high-emphasis">{{ formatPrice(offer.price_usd, 'USD') }}</strong>
                          <span v-if="offer.has_discount" class="ms-1 text-super-xs text-medium-emphasis text-decoration-line-through">
                            {{ formatPrice(offer.base_price_usd, 'USD') }}
                          </span>
                        </td>
                        <td v-if="!props.isMaster" class="text-end tabular-cell">
                          <VChip
                            v-if="offer.cost_gap_pct !== null && offer.cost_gap_pct !== undefined"
                            size="x-small"
                            :color="getSupplierGapColor(offer.cost_gap_pct)"
                            variant="tonal"
                            class="font-weight-semibold tabular-cell"
                          >
                            {{ formatGapLabel(offer.cost_gap_pct) }}
                          </VChip>
                          <span v-else class="text-caption text-medium-emphasis">—</span>
                        </td>
                        <td class="text-end text-caption font-weight-medium tabular-cell" :class="offer.stock > 0 ? 'text-high-emphasis' : 'text-error'">
                          {{ offer.stock }} uds.
                        </td>
                        <td class="text-end text-caption text-medium-emphasis tabular-cell">
                          {{ offer.connection_date ? formatDateSimple(offer.connection_date) : '—' }}
                        </td>
                        <td class="text-end">
                          <VBtn
                            v-if="offer.is_best && offer.stock > 0"
                            variant="tonal"
                            color="primary"
                            size="x-small"
                            class="text-none font-weight-semibold"
                            prepend-icon="tabler-shopping-cart-plus"
                            @click="handleCreateOrderOffer(offer)"
                          >
                            Pedir
                          </VBtn>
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
                    <span class="section-title">
                      Tendencia semanal de precios de mercado ({{ marketHistory.length }} semanas)
                    </span>
                    <VChip size="x-small" variant="outlined" class="font-weight-medium text-medium-emphasis">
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
                <span class="section-title">Últimos cambios de costo</span>
                <VChip size="x-small" variant="outlined" class="font-weight-medium text-medium-emphasis">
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
                <!-- Colapsar 3 KPIs redundantes en 1 sola línea cuando hay menos de 2 registros -->
                <div
                  v-if="canViewCost && priceHistorySummary && priceHistory.length < 2"
                  class="px-3 py-2.5 border-b d-flex align-center justify-space-between flex-wrap gap-2 text-caption"
                >
                  <span class="text-medium-emphasis">
                    Solo existe 1 registro de costo en el historial:
                    <strong class="text-high-emphasis tabular-cell ms-1">
                      {{ priceHistory[0].new_unit_cost !== null ? formatHistoryCost(priceHistory[0].new_unit_cost) : '—' }}
                    </strong>
                    <span v-if="priceHistory[0].supplier_name" class="ms-1">({{ priceHistory[0].supplier_name }})</span>
                  </span>
                  <VChip
                    v-if="lastCostVariationPct !== null"
                    size="x-small"
                    variant="tonal"
                    :color="lastCostVariationColor"
                    class="font-weight-semibold tabular-cell"
                  >
                    {{ lastCostVariationLabel }}
                  </VChip>
                </div>

                <VRow
                  v-else-if="canViewCost && priceHistorySummary"
                  dense
                  class="pa-3 pb-2 border-b bg-surface"
                >
                  <VCol cols="12" sm="4">
                    <AppKpiCard
                      label="Costo más bajo"
                      :value="priceHistorySummary.lowest_cost ? formatHistoryCost(priceHistorySummary.lowest_cost.cost) : '—'"
                      :subtitle="priceHistorySummary.lowest_cost?.supplier_name || ''"
                      accent-color="success"
                      compact
                    />
                  </VCol>

                  <VCol cols="12" sm="4">
                    <AppKpiCard
                      label="Costo más alto"
                      :value="priceHistorySummary.highest_cost ? formatHistoryCost(priceHistorySummary.highest_cost.cost) : '—'"
                      :subtitle="priceHistorySummary.highest_cost?.supplier_name || ''"
                      accent-color="error"
                      compact
                    />
                  </VCol>

                  <VCol cols="12" sm="4">
                    <AppKpiCard
                      label="Última variación"
                      :value="lastCostVariationLabel"
                      :trend-label="lastCostVariationPct !== null ? (lastCostVariationPct < 0 ? 'Baja' : (lastCostVariationPct > 0 ? 'Alza' : 'Sin cambio')) : ''"
                      :trend-color="lastCostVariationColor"
                      compact
                    />
                  </VCol>
                </VRow>

                <VTable density="compact">
                  <thead>
                    <tr>
                      <th class="text-uppercase text-caption font-weight-black text-no-wrap">Fecha</th>
                      <th class="text-uppercase text-caption font-weight-black">Proveedor</th>
                      <th
                        v-if="canViewCost"
                        class="text-uppercase text-caption font-weight-black text-end text-no-wrap"
                        style="min-inline-size: 220px;"
                      >
                        Costo (Ant → Nvo)
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="entry in priceHistory" :key="entry.id">
                      <td class="text-caption text-no-wrap tabular-cell">{{ formatDateSimple(entry.created_at) }}</td>
                      <td class="text-caption font-weight-bold">{{ entry.supplier_name || '—' }}</td>
                      <td
                        v-if="canViewCost"
                        class="text-end text-caption text-no-wrap tabular-cell"
                        style="min-inline-size: 220px;"
                      >
                        <span>{{ entry.old_unit_cost !== null ? formatHistoryCost(entry.old_unit_cost) : '—' }} → </span>
                        <strong class="text-high-emphasis">{{ entry.new_unit_cost !== null ? formatHistoryCost(entry.new_unit_cost) : '—' }}</strong>
                        <span
                          v-if="entry.cost_diff_pct !== null && entry.cost_diff_pct !== undefined"
                          class="ms-1 text-super-xs font-weight-bold"
                          :class="entry.cost_diff_pct > 0 ? 'text-error' : (entry.cost_diff_pct < 0 ? 'text-success' : 'text-disabled')"
                        >
                          ({{ entry.cost_diff_pct > 0 ? '+' : '' }}{{ entry.cost_diff_pct }}%)
                        </span>
                      </td>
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
                <span class="section-title">Recetas y platos asociados</span>
                <VChip size="x-small" variant="outlined" class="font-weight-medium text-medium-emphasis tabular-cell">
                  {{ usedInDishes.length }} {{ usedInDishes.length === 1 ? 'receta' : 'recetas' }}
                </VChip>
              </div>

              <div v-if="loading" class="pa-4">
                <VSkeletonLoader type="table-row-divider@4" />
              </div>

              <VTable v-else-if="usedInDishes.length > 0" density="compact">
                <thead>
                  <tr>
                    <th class="text-caption font-weight-semibold">Plato / receta</th>
                    <th class="text-caption font-weight-semibold">Tipo</th>
                    <th class="text-caption font-weight-semibold text-end">Cantidad en receta</th>
                    <th class="text-caption font-weight-semibold text-end">Rentabilidad</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="dish in usedInDishes" :key="dish.dish_id">
                    <td class="font-weight-medium">{{ dish.dish_name }}</td>
                    <td>
                      <VChip
                        size="x-small"
                        variant="outlined"
                        class="font-weight-medium text-medium-emphasis"
                      >
                        {{ dish.is_sub_recipe ? 'Sub-receta' : 'Plato' }}
                      </VChip>
                    </td>
                    <td class="text-end font-weight-medium tabular-cell">
                      {{ dish.quantity }} {{ dish.unit_of_measure || dish.unit || props.product?.unit_of_measure || 'uds.' }}
                    </td>
                    <td class="text-end">
                      <VChip
                        v-if="dish.profitability_alert"
                        size="x-small"
                        color="warning"
                        variant="tonal"
                        class="font-weight-semibold"
                      >
                        <VIcon icon="tabler-alert-triangle" size="13" class="me-1" />
                        Revisar costo
                      </VChip>
                      <VChip
                        v-else
                        size="x-small"
                        color="success"
                        variant="tonal"
                        class="font-weight-semibold"
                      >
                        Rentable
                      </VChip>
                    </td>
                  </tr>
                </tbody>
              </VTable>

              <div v-else class="pa-8 text-center">
                <VIcon icon="tabler-chef-hat-off" size="36" color="disabled" class="mb-2" />
                <div class="text-body-2 font-weight-medium text-medium-emphasis">
                  Este producto aún no forma parte de ninguna receta o plato.
                </div>
                <div class="text-caption text-disabled mt-1">
                  Los productos de reventa directa o insumos sin asignar aparecerán aquí cuando se agreguen a una receta.
                </div>
              </div>
            </VCard>
          </VWindowItem>
        </VWindow>
      </div>
    </VCard>
  </VDialog>
</template>

<style scoped>
.drawer-sticky-header {
  position: sticky;
  top: 0;
  z-index: 2;
}

.quiet-panel {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  border-radius: 12px !important;
}

.quiet-icon-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.quiet-empty-inline {
  background-color: rgba(var(--v-border-color), 0.04);
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.micro-insight-strip {
  padding: 6px 24px;
  min-height: 36px;
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background-color: rgba(var(--v-theme-on-surface), 0.03);
}

.micro-insight-strip--error {
  background-color: rgba(var(--v-theme-error), 0.05);
}

.micro-insight-strip--success {
  background-color: rgba(var(--v-theme-success), 0.05);
}

.micro-insight-strip--warning {
  background-color: rgba(var(--v-theme-warning), 0.06);
}

:global(.v-theme--dark) .micro-insight-strip--error {
  background-color: rgba(var(--v-theme-error), 0.12);
}

:global(.v-theme--dark) .micro-insight-strip--success {
  background-color: rgba(var(--v-theme-success), 0.12);
}

:global(.v-theme--dark) .micro-insight-strip--warning {
  background-color: rgba(var(--v-theme-warning), 0.12);
}

.header-lab-chip {
  background-color: rgba(var(--v-theme-on-surface), 0.07);
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.comp-card-title {
  font-size: 14px;
  font-weight: 600;
  line-height: 1.35;
}

.comp-card-subtitle {
  font-size: 12px;
  line-height: 1.35;
}

.series-dot {
  inline-size: 9px;
  block-size: 9px;
  border-radius: 9999px;
  display: inline-block;
}

.comp-share-track {
  inline-size: 48px;
  block-size: 4px;
  border-radius: 9999px;
  background-color: rgba(var(--v-theme-on-surface), 0.1);
  overflow: hidden;
}

.ranking-compact-table :deep(tbody tr) {
  block-size: 40px;
}

.id-trace-link:hover {
  color: rgb(var(--v-theme-primary)) !important;
  text-decoration: underline !important;
}

.comp-share-fill {
  block-size: 100%;
  border-radius: 9999px;
  transition: width 0.25s ease;
}

.tabular-cell {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.barcode-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

/* Toolbar de ApexCharts oculta salvo en hover */
.chart-hover-toolbar :deep(.apexcharts-toolbar) {
  opacity: 0;
  transition: opacity 0.2s ease;
}

.chart-hover-toolbar:hover :deep(.apexcharts-toolbar) {
  opacity: 1;
}

.bg-light {
  background-color: rgb(var(--v-theme-background)) !important;
}

.bg-primary-lighten-5 {
  background-color: rgba(var(--v-theme-primary), 0.06) !important;
}

.section-title {
  font-size: 0.9rem;
  font-weight: 600;
  line-height: 1.35;
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
}

.letter-spacing-1 { letter-spacing: 0.05em; }
.text-super-xs { font-size: 0.7rem; }

:deep(.apexcharts-tooltip) {
  background: rgb(var(--v-theme-surface)) !important;
  color: rgb(var(--v-theme-on-surface)) !important;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  box-shadow: 0 10px 15px -3px rgba(var(--v-shadow-key-umbra-opacity), 0.2) !important;
}
:deep(.apexcharts-tooltip-title) {
  background: rgb(var(--v-theme-background)) !important;
  color: rgb(var(--v-theme-on-surface)) !important;
  font-weight: 600 !important;
}
:deep(.apexcharts-tooltip-text) {
  color: rgb(var(--v-theme-on-surface)) !important;
  font-weight: 500 !important;
}
:deep(.apexcharts-tooltip-series-group) {
  background: rgb(var(--v-theme-surface)) !important;
  color: rgb(var(--v-theme-on-surface)) !important;
}
:deep(.apexcharts-tooltip-y-value) {
  color: rgb(var(--v-theme-on-surface)) !important;
}
</style>

<style>
.v-overlay__content.tova-side-drawer-content {
  position: fixed !important;
  inset-block: 0 !important;
  inset-inline-end: 0 !important;
  inset-inline-start: auto !important;
  margin: 0 !important;
  max-height: 100dvh !important;
  height: 100dvh !important;
  border-radius: 0 !important;
  box-shadow: -8px 0 32px rgba(var(--v-shadow-key-umbra-color), 0.14) !important;
}
</style>
