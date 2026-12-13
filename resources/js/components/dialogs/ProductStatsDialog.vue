<script setup>
import { computed, ref, watch } from "vue";
import { storeToRefs } from "pinia";
import axios from "@/plugins/axios";
import { formatPrice, formatDateSimple } from "@/utils/formatters";
import VueApexCharts from "vue3-apexcharts";
import { useDisplay } from "vuetify";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductFormatting } from "@/composables/useProductFormatting";
import { useProductPermissions } from "@/composables/useProductPermissions";

const props = defineProps({
  modelValue: { type: Boolean, required: true },
  product: { type: Object, default: null },
});

const emit = defineEmits(["update:modelValue"]);

const { xs } = useDisplay();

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
  getMergedLots,
} = useProductFormatting();

const { canViewPrice, canViewCost } = useProductPermissions();

const activeTab = ref("resumen");
const loading = ref(false);
const stats = ref(null);

// Estado para carga bajo demanda de Historial de Precios (cacheado por product.id mientras el modal esté abierto)
const priceHistory = ref([]);
const priceHistorySummary = ref(null);
const loadingPriceHistory = ref(false);
const loadedPriceHistoryForId = ref(null);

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
  colors: ["#E20074", "#28c76f", "#ea5455", "#ff9f43", "#00cfe8", "#4b4b4b"],
  tooltip: {
    theme: "dark",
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
  colors: ["#E20074"],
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
  }));
});

const mainOnlySeries = computed(() => {
  const main = series.value.filter((s) => s.is_main === true);
  return main.length > 0 ? main : series.value.slice(0, 1);
});

const competitorRows = computed(() => {
  return series.value.map((s) => {
    const total = (s.data || []).reduce((acc, v) => acc + (Number(v) || 0), 0);
    const months = (s.data || []).length || 1;
    return {
      name: s.name,
      isMain: Boolean(s.is_main),
      total: Math.round(total * 100) / 100,
      avg: Math.round((total / months) * 100) / 100,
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

const showDishesTab = computed(() => {
  return isRestaurant.value;
});

const usedInDishes = computed(() => {
  return Array.isArray(stats.value?.used_in_dishes) ? stats.value.used_in_dishes : [];
});

const marketShareSeries = computed(() => [stats.value?.market_share || 0]);

const fetchStats = async () => {
  if (!props.product?.id) return;
  loading.value = true;
  try {
    const response = await axios.get(`/products/${props.product.id}/stats`);
    stats.value = response.data.data;
  } catch (error) {
    console.error("Error al cargar estadísticas:", error);
  } finally {
    loading.value = false;
  }
};

const fetchPriceHistory = async () => {
  const productId = props.product?.id;
  if (!productId || !showPriceHistoryTab.value) return;
  if (loadedPriceHistoryForId.value === productId) return;

  loadingPriceHistory.value = true;
  try {
    const { data } = await axios.get(`/products/${productId}/price-history`);
    priceHistory.value = Array.isArray(data?.data) ? data.data : [];
    priceHistorySummary.value = data?.summary ?? null;
    loadedPriceHistoryForId.value = productId;
  } catch (error) {
    console.error("Error al cargar historial de precios:", error);
    priceHistory.value = [];
    priceHistorySummary.value = null;
  } finally {
    loadingPriceHistory.value = false;
  }
};

watch(
  () => props.modelValue,
  (val) => {
    stats.value = null;
    activeTab.value = "resumen";
    priceHistory.value = [];
    priceHistorySummary.value = null;
    loadedPriceHistoryForId.value = null;
    if (val) {
      fetchStats();
    }
  }
);

watch(
  () => props.product?.id,
  () => {
    priceHistory.value = [];
    priceHistorySummary.value = null;
    loadedPriceHistoryForId.value = null;
    if (props.modelValue && activeTab.value === "precios") {
      fetchPriceHistory();
    }
  }
);

watch(activeTab, (tab) => {
  if (tab === "precios" && props.modelValue) {
    fetchPriceHistory();
  }
});

const currentStock = computed(() => {
  return Number(props.product?.stock_calculado ?? props.product?.stock ?? 0);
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
      const expirationDate = new Date(lot.expiration_date);
      return !isNaN(expirationDate.getTime()) && expirationDate >= today;
    });
    if (validLots.length === 0) {
      rawDate = item.ultima_fecha_vencimiento || item.next_expiration || "EXPIRADO";
    } else {
      validLots.sort((a, b) => new Date(a.expiration_date) - new Date(b.expiration_date));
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
  const exp = new Date(rawDate);
  if (Number.isNaN(exp.getTime())) return "text-medium-emphasis";
  const diffDays = Math.ceil((exp.getTime() - Date.now()) / (1000 * 60 * 60 * 24));
  if (diffDays <= 60) return "text-error font-weight-black";
  if (diffDays <= 180) return "text-warning font-weight-bold";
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

const formatDateTime = (iso) => {
  if (!iso) return "—";
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  return d.toLocaleString("es-VE", {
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
          Lotes, Reglas y Códigos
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

            <template v-if="stats">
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
                  <VCard variant="flat" class="pa-4 rounded-lg border shadow-sm bg-surface h-100">
                    <div class="d-flex align-center justify-space-between mb-3">
                      <div class="d-flex align-center gap-2">
                        <div class="header-indicator primary" />
                        <span class="text-xs font-weight-black text-high-emphasis uppercase letter-spacing-1">
                          {{ isIngredient ? 'Tendencia Histórica de Consumo' : 'Tendencia Histórica de Ventas' }}
                        </span>
                      </div>
                    </div>

                    <div class="mx-n2">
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
                          <span class="text-xs font-weight-black text-info">{{ formatIngredientStockQuantity(stats.last_sale.quantity) }}</span>
                        </div>
                      </div>
                    </template>
                    <span v-else class="text-xs font-weight-bold text-disabled italic">
                      {{ isIngredient ? 'No hay consumos previos' : 'No hay ventas previas' }}
                    </span>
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

                  <!-- Chips de reglas farmacéuticas -->
                  <div v-if="isPharmacy" class="d-flex flex-wrap gap-2 mb-3">
                    <VChip v-if="props.product.psychotropic" color="warning" size="small" variant="tonal" class="font-weight-bold">
                      <VIcon icon="tabler-pill" size="14" class="me-1" /> Psicotrópico
                    </VChip>
                    <VChip v-if="props.product.requires_cold_chain" color="info" size="small" variant="tonal" class="font-weight-bold">
                      <VIcon icon="tabler-snowflake" size="14" class="me-1" /> Cadena de Frío
                    </VChip>
                    <VChip v-if="props.product.is_chronic" color="purple" size="small" variant="tonal" class="font-weight-bold">
                      <VIcon icon="tabler-calendar-time" size="14" class="me-1" /> Crónico ({{ props.product.treatment_duration_days || 30 }}d)
                    </VChip>
                    <VChip v-if="props.product.exclude_from_promotions" color="error" size="small" variant="tonal" class="font-weight-bold">
                      <VIcon icon="tabler-discount-off" size="14" class="me-1" /> Excluido de Promos
                    </VChip>
                    <VChip v-if="props.product.allow_fractional_sale" color="secondary" size="small" variant="tonal" class="font-weight-bold">
                      <VIcon icon="tabler-cut" size="14" class="me-1" />
                      {{ props.product.fraction_unit_name || 'Fracción' }} (x{{ props.product.fractions_per_box }})
                      <span v-if="canViewPrice && props.product.fraction_sale_price" class="ms-1">
                        — ${{ Number(props.product.fraction_sale_price).toFixed(2) }}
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

              <!-- Tabla de lotes activos -->
              <VCol v-if="showLots" cols="12">
                <VCard variant="flat" class="rounded-lg border shadow-sm bg-surface overflow-hidden">
                  <div class="pa-3 border-b d-flex align-center justify-space-between">
                    <span class="text-xs font-weight-black uppercase">Lotes Activos</span>
                    <VChip size="x-small" color="primary" variant="tonal" class="font-weight-black">
                      {{ mergedLots.length }} LOTES
                    </VChip>
                  </div>
                  <VTable v-if="mergedLots.length > 0" density="compact">
                    <thead>
                      <tr>
                        <th class="text-uppercase text-caption font-weight-black">N° Lote</th>
                        <th class="text-uppercase text-caption font-weight-black text-end">Cantidad</th>
                        <th v-if="showLocations" class="text-uppercase text-caption font-weight-black">Ubicación</th>
                        <th v-if="showExpirations" class="text-uppercase text-caption font-weight-black">Vencimiento</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="lot in mergedLots" :key="`${lot.lot_number}-${lot.expiration_date}-${lot.location}`">
                        <td class="font-weight-bold">{{ lot.lot_number }}</td>
                        <td class="text-end font-weight-black">{{ formatPrimaryStock(props.product, lot.quantity) }}</td>
                        <td v-if="showLocations" class="text-medium-emphasis">{{ lot.location || '—' }}</td>
                        <td v-if="showExpirations" :class="getExpirationColorClass(lot.expiration_date)">
                          {{ formatDateSimple(lot.expiration_date) }}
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
                        {{ priceHistorySummary.lowest_cost ? formatPrice(priceHistorySummary.lowest_cost.cost) : '—' }}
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
                        {{ priceHistorySummary.highest_cost ? formatPrice(priceHistorySummary.highest_cost.cost) : '—' }}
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
                      <th class="text-uppercase text-caption font-weight-black">Usuario</th>
                      <th class="text-uppercase text-caption font-weight-black">Proveedor</th>
                      <th class="text-uppercase text-caption font-weight-black">Origen</th>
                      <th v-if="canViewCost" class="text-uppercase text-caption font-weight-black text-end">Costo (Ant → Nvo)</th>
                      <th v-if="canViewPrice" class="text-uppercase text-caption font-weight-black text-end">P.V.P (Ant → Nvo)</th>
                      <th v-if="canViewCost && canViewPrice" class="text-uppercase text-caption font-weight-black text-end">Margen</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="entry in priceHistory" :key="entry.id">
                      <td class="text-caption">{{ formatDateTime(entry.created_at) }}</td>
                      <td class="text-caption font-weight-bold">{{ entry.user?.name || 'Sistema' }}</td>
                      <td class="text-caption">{{ entry.supplier_name || '—' }}</td>
                      <td>
                        <div class="d-flex align-center flex-wrap ga-1">
                          <VChip
                            size="x-small"
                            variant="tonal"
                            :color="entry.source === 'purchase' ? 'primary' : 'secondary'"
                            class="font-weight-bold"
                          >
                            {{ sourceLabels[entry.source] || entry.source }}
                          </VChip>
                          <span
                            v-if="entry.source === 'purchase' && entry.reference"
                            class="text-caption text-medium-emphasis font-weight-medium"
                          >
                            #{{ entry.reference }}
                          </span>
                        </div>
                      </td>
                      <td v-if="canViewCost" class="text-end text-caption">
                        <span>${{ Number(entry.old_unit_cost ?? 0).toFixed(2) }} → </span>
                        <strong class="text-high-emphasis">${{ Number(entry.new_unit_cost ?? 0).toFixed(2) }}</strong>
                        <span
                          v-if="entry.cost_diff_pct !== null"
                          class="ms-1 text-super-xs font-weight-bold"
                          :class="entry.cost_diff_pct > 0 ? 'text-error' : (entry.cost_diff_pct < 0 ? 'text-success' : 'text-disabled')"
                        >
                          ({{ entry.cost_diff_pct > 0 ? '+' : '' }}{{ entry.cost_diff_pct }}%)
                        </span>
                      </td>
                      <td v-if="canViewPrice" class="text-end text-caption">
                        <span>${{ Number(entry.old_sale_price ?? 0).toFixed(2) }} → </span>
                        <strong class="text-primary">${{ Number(entry.new_sale_price ?? 0).toFixed(2) }}</strong>
                        <span
                          v-if="entry.price_diff_pct !== null"
                          class="ms-1 text-super-xs font-weight-bold"
                          :class="entry.price_diff_pct > 0 ? 'text-success' : (entry.price_diff_pct < 0 ? 'text-error' : 'text-disabled')"
                        >
                          ({{ entry.price_diff_pct > 0 ? '+' : '' }}{{ entry.price_diff_pct }}%)
                        </span>
                      </td>
                      <td v-if="canViewCost && canViewPrice" class="text-end text-caption font-weight-bold">
                        <span v-if="entry.margin_before !== null && entry.margin_after !== null">
                          {{ entry.margin_before }}% → {{ entry.margin_after }}%
                        </span>
                        <span v-else class="text-disabled">—</span>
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
  background: linear-gradient(135deg, #7A0099 0%, #E20074 100%);
}

.modal-avatar-icon {
  color: #7A0099 !important;
}

.bg-light {
  background-color: #f8f9fa !important;
}

.header-indicator {
  inline-size: 4px;
  block-size: 20px;
  border-radius: 4px;
}

.header-indicator.primary {
  background-color: #E20074;
}

.uppercase { text-transform: uppercase; }
.letter-spacing-1 { letter-spacing: 0.05em; }
.tracking-wide { letter-spacing: 0.1em; }
.tracking-tighter { letter-spacing: -0.02em; }
.text-super-xs { font-size: 0.7rem; }

:deep(.apexcharts-tooltip) {
  background: #1e1e1e !important;
  color: #ffffff !important;
  border: 1px solid rgba(255, 255, 255, 0.1) !important;
  box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.5) !important;
}
:deep(.apexcharts-tooltip-title) {
  background: #2a2a2a !important;
  color: #ffffff !important;
  font-weight: bold !important;
}
:deep(.apexcharts-tooltip-text) {
  color: #ffffff !important;
  font-weight: 600 !important;
}
:deep(.apexcharts-tooltip-series-group) {
  background: #1e1e1e !important;
  color: #ffffff !important;
}
:deep(.apexcharts-tooltip-y-value) {
  color: #ffffff !important;
}
</style>
