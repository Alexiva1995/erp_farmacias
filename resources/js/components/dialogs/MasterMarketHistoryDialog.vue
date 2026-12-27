<script setup>
import { computed, ref, watch } from "vue";
import axios from "@/plugins/axios";
import { formatPrice, formatDateSimple } from "@/utils/formatters";
import VueApexCharts from "vue3-apexcharts";
import { useDisplay } from "vuetify";

const props = defineProps({
  modelValue: { type: Boolean, required: true },
  product: { type: Object, default: null },
});

const emit = defineEmits(["update:modelValue"]);

const { xs } = useDisplay();

const loading = ref(false);
const errorMessage = ref(null);
const historyData = ref(null);

const snapshots = computed(() =>
  Array.isArray(historyData.value?.snapshots) ? historyData.value.snapshots : [],
);

const offers = computed(() =>
  Array.isArray(historyData.value?.offers) ? historyData.value.offers : [],
);

const signals = computed(() =>
  Array.isArray(historyData.value?.signals) ? historyData.value.signals : [],
);

const latestSnapshot = computed(() =>
  snapshots.value.length > 0 ? snapshots.value[snapshots.value.length - 1] : null,
);

const variationPct = computed(() => {
  const val = historyData.value?.min_variation_pct;
  return val === null || val === undefined ? null : Number(val);
});

const variationLabel = computed(() => {
  if (variationPct.value === null) return "—";
  const sign = variationPct.value > 0 ? "+" : "";
  return `${sign}${variationPct.value}% vs sem. ant.`;
});

const variationColor = computed(() => {
  if (variationPct.value === null || variationPct.value === 0) return "secondary";
  return variationPct.value < 0 ? "success" : "error";
});

const chartSeries = computed(() => {
  if (snapshots.value.length < 2) return [];
  return [
    {
      name: "Mínimo Droguería (USD)",
      data: snapshots.value.map((r) => Number(r.min_usd)),
    },
    {
      name: "Promedio Droguería (USD)",
      data: snapshots.value.map((r) => Number(r.avg_usd)),
    },
  ];
});

const chartOptions = computed(() => ({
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
    categories: snapshots.value.map((r) => r.week_key),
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
    labels: { colors: "rgba(var(--v-theme-on-surface), 0.7)" },
  },
  grid: {
    borderColor: "rgba(var(--v-theme-on-surface), 0.08)",
    strokeDashArray: 4,
  },
  tooltip: {
    shared: true,
    intersect: false,
    y: {
      formatter: (val) => `${formatPrice(val, "USD")}`,
    },
  },
}));

const getSignalColor = (signal) => {
  if (signal === "P. Baja" || signal.startsWith("Mínimo")) return "success";
  if (signal === "P. Alza") return "error";
  if (signal === "Escasez") return "warning";
  return "secondary";
};

const fetchMarketHistory = async () => {
  const barcode = String(props.product?.barcode || "").trim();
  errorMessage.value = null;
  historyData.value = null;

  if (!barcode) {
    errorMessage.value = "Este producto maestro no tiene código de barra para consultar el histórico.";
    return;
  }

  loading.value = true;
  try {
    const { data } = await axios.get("/suppliers/market-history", {
      params: {
        barcode,
        raw_supplier_price: 1,
        max_weeks: 26,
        include_offers: 1,
      },
      headers: {
        "X-Master-Catalog-Context": "1",
      },
    });
    historyData.value = data?.data || null;
  } catch (error) {
    errorMessage.value =
      error?.response?.data?.message ||
      "No se pudo cargar el histórico semanal de precios de droguería.";
  } finally {
    loading.value = false;
  }
};

const closeDialog = () => {
  emit("update:modelValue", false);
};

watch(
  () => [props.modelValue, props.product?.id, props.product?.barcode],
  ([open]) => {
    if (open && props.product) {
      fetchMarketHistory();
    }
  },
);
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="960"
    :fullscreen="xs"
    scrollable
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-xl border-0 overflow-hidden bg-surface d-flex flex-column">
      <VCardTitle class="pa-0 flex-shrink-0">
        <div class="bg-primary px-5 py-3 d-flex align-center">
          <VAvatar color="white" variant="flat" size="40" class="me-3 rounded-lg">
            <VIcon icon="tabler-chart-line" color="primary" size="22" />
          </VAvatar>
          <div class="d-flex flex-column text-truncate">
            <h2 class="text-subtitle-1 font-weight-black text-white mb-0 text-uppercase text-truncate">
              {{ props.product?.name || "Producto Maestro" }}
            </h2>
            <span class="text-white text-caption opacity-85 font-weight-bold">
              Código: {{ props.product?.barcode || "Sin código" }} · Precios de droguería (sin descuentos por farmacia)
            </span>
          </div>
          <VSpacer />
          <VBtn
            icon="tabler-x"
            variant="tonal"
            color="white"
            size="small"
            class="rounded-lg"
            @click="closeDialog"
          />
        </div>
      </VCardTitle>

      <VCardText class="pa-4">
        <div v-if="loading" class="d-flex flex-column align-center justify-center py-10">
          <VProgressCircular indeterminate color="primary" size="40" class="mb-3" />
          <span class="text-caption text-medium-emphasis">
            Cargando histórico semanal de droguerías...
          </span>
        </div>

        <VAlert
          v-else-if="errorMessage"
          type="warning"
          variant="tonal"
          density="comfortable"
        >
          <div class="d-flex align-center justify-space-between ga-2 flex-wrap">
            <span>{{ errorMessage }}</span>
            <VBtn
              v-if="props.product?.barcode"
              size="small"
              variant="outlined"
              color="warning"
              @click="fetchMarketHistory"
            >
              Reintentar
            </VBtn>
          </div>
        </VAlert>

        <template v-else-if="historyData">
          <!-- KPIs de resumen -->
          <VRow dense class="mb-4">
            <VCol cols="6" sm="3">
              <VCard variant="outlined" class="pa-3 rounded-lg h-100">
                <div class="text-caption text-medium-emphasis font-weight-bold">
                  Mínimo Actual
                </div>
                <div class="text-h6 font-weight-black text-success">
                  {{ latestSnapshot ? formatPrice(latestSnapshot.min_usd, "USD") : "—" }}
                </div>
                <VChip
                  v-if="variationPct !== null"
                  :color="variationColor"
                  size="x-small"
                  variant="tonal"
                  class="mt-1 font-weight-bold"
                >
                  {{ variationLabel }}
                </VChip>
              </VCard>
            </VCol>
            <VCol cols="6" sm="3">
              <VCard variant="outlined" class="pa-3 rounded-lg h-100">
                <div class="text-caption text-medium-emphasis font-weight-bold">
                  Promedio Actual
                </div>
                <div class="text-h6 font-weight-black text-primary">
                  {{ latestSnapshot ? formatPrice(latestSnapshot.avg_usd, "USD") : "—" }}
                </div>
                <span class="text-caption text-medium-emphasis">
                  {{ latestSnapshot?.week_key || "Sin semana" }}
                </span>
              </VCard>
            </VCol>
            <VCol cols="6" sm="3">
              <VCard variant="outlined" class="pa-3 rounded-lg h-100">
                <div class="text-caption text-medium-emphasis font-weight-bold">
                  Droguerías
                </div>
                <div class="text-h6 font-weight-black text-high-emphasis">
                  {{ latestSnapshot?.suppliers_count ?? offers.length }}
                </div>
                <span class="text-caption text-medium-emphasis">En última semana</span>
              </VCard>
            </VCol>
            <VCol cols="6" sm="3">
              <VCard variant="outlined" class="pa-3 rounded-lg h-100">
                <div class="text-caption text-medium-emphasis font-weight-bold">
                  Stock Mercado
                </div>
                <div class="text-h6 font-weight-black text-high-emphasis">
                  {{ latestSnapshot?.total_supplier_stock ?? 0 }}
                </div>
                <span class="text-caption text-medium-emphasis">Unidades reportadas</span>
              </VCard>
            </VCol>
          </VRow>

          <div v-if="signals.length > 0" class="d-flex flex-wrap ga-2 mb-3">
            <VChip
              v-for="sig in signals"
              :key="sig"
              :color="getSignalColor(sig)"
              size="small"
              variant="tonal"
              class="font-weight-bold"
            >
              {{ sig }}
            </VChip>
          </div>

          <!-- Gráfica de tendencia semanal -->
          <VCard variant="outlined" class="rounded-lg mb-4 overflow-hidden">
            <div class="px-4 py-3 border-b d-flex align-center justify-space-between flex-wrap ga-2">
              <span class="text-caption font-weight-black text-uppercase text-medium-emphasis">
                Tendencia Semanal de Precios de Mercado
                <template v-if="snapshots.length > 0">
                  (Últimas {{ snapshots.length }} semanas)
                </template>
              </span>
              <div class="d-flex ga-2">
                <VChip size="x-small" color="info" variant="tonal" class="font-weight-bold">
                  Precio droguería sin descuento
                </VChip>
                <VChip size="x-small" color="secondary" variant="tonal" class="font-weight-bold">
                  Máx. 6 meses
                </VChip>
              </div>
            </div>

            <div v-if="snapshots.length >= 2" class="pa-3">
              <VueApexCharts
                :key="`master-mkt-hist-${props.product?.barcode}`"
                type="line"
                height="240"
                :options="chartOptions"
                :series="chartSeries"
              />
            </div>
            <div v-else-if="snapshots.length === 1" class="pa-4 text-caption text-medium-emphasis">
              Solo existe 1 semana registrada ({{ snapshots[0].week_key }}). La gráfica de tendencia aparecerá a partir de la segunda semana.
            </div>
            <div v-else class="pa-6 text-center text-caption text-medium-emphasis">
              No hay registros semanales de precios de droguería en los últimos 6 meses para este producto.
            </div>
          </VCard>

          <!-- Ofertas actuales de droguerías (sin descuentos por farmacia) -->
          <VCard variant="outlined" class="rounded-lg overflow-hidden">
            <div class="px-4 py-3 border-b d-flex align-center justify-space-between flex-wrap ga-2">
              <span class="text-caption font-weight-black text-uppercase text-medium-emphasis">
                Ofertas Activas de Droguerías (Últimos 60 días)
              </span>
              <VChip size="x-small" color="secondary" variant="tonal" class="font-weight-bold">
                {{ offers.length }} proveedor{{ offers.length === 1 ? "" : "es" }}
              </VChip>
            </div>

            <VTable v-if="offers.length > 0" density="compact">
              <thead>
                <tr>
                  <th>Droguería</th>
                  <th class="text-end">Precio Droguería (USD)</th>
                  <th class="text-end">Stock</th>
                  <th class="text-end">Fecha Conexión</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="offer in offers" :key="offer.supplier_id">
                  <td class="font-weight-medium">
                    {{ offer.supplier_name }}
                    <VChip
                      v-if="offer.is_best"
                      color="success"
                      size="x-small"
                      variant="tonal"
                      class="ms-2 font-weight-bold"
                    >
                      MEJOR
                    </VChip>
                  </td>
                  <td class="text-end font-weight-bold">
                    {{ formatPrice(offer.price_usd, "USD") }}
                  </td>
                  <td
                    class="text-end font-weight-bold"
                    :class="offer.stock > 0 ? 'text-high-emphasis' : 'text-error'"
                  >
                    {{ offer.stock }}
                  </td>
                  <td class="text-end text-caption text-medium-emphasis">
                    {{ offer.connection_date ? formatDateSimple(offer.connection_date) : "—" }}
                  </td>
                </tr>
              </tbody>
            </VTable>
            <div v-else class="pa-4 text-caption text-medium-emphasis">
              No hay ofertas activas de droguerías en los últimos 60 días para este producto.
            </div>
          </VCard>
        </template>
      </VCardText>

      <VCardActions class="px-4 py-3 border-t justify-end flex-shrink-0">
        <VBtn variant="outlined" color="secondary" @click="closeDialog">
          Cerrar
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
