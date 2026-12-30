<script setup>
import { formatCurrency } from "@/utils/currencyFormatter";
import { roundUpToNearestHundred } from "@/utils/roundUpToNearesHundred.js";
import axios from "@/plugins/axios";
import { computed, ref, watch, onMounted } from "vue";
import { useBrandingStore } from "@/stores/useBrandingStore";
import TpvVariantSelectorDialog from "@/components/tpv/TpvVariantSelectorDialog.vue";

const brandingStore = useBrandingStore();
const showProductPhotos = computed(() => Boolean(brandingStore.settings?.show_product_photos));

const variantSelector = ref({
  show: false,
  product: null,
  initialQuantity: 1,
});

const getActiveVariants = (item) => {
  if (!item || !Array.isArray(item.variants)) return [];
  return item.variants.filter((v) => v && v.is_active !== false);
};

const hasActiveVariants = (item) => getActiveVariants(item).length > 0;

const handleVariantConfirm = (payload) => {
  emit("add-product", payload);
  inputQuantities.value.set(payload.productId, 1);
};

const previewPhoto = ref({
  show: false,
  url: '',
  name: '',
});

const openPhotoPreview = (item) => {
  if (!item?.photo_url) return;
  previewPhoto.value = {
    show: true,
    url: item.photo_url,
    name: item.name || 'Producto',
  };
};
const isSportsRental = computed(() => false);

const props = defineProps({
  products: { type: Array, required: true },
  loading: { type: Boolean, default: false },
  totalProduct: { type: Number, required: true },
  itemsPerPage: { type: Number, required: true },
  page: { type: Number, required: true },
  discountMinProducts: { type: Number, default: 0 },
  discountMaxProducts: { type: Number, default: 0 },
  currentDiscount: { type: Number, default: 0 },
  orderItems: { type: Array, default: () => [] },
  exchangeRates: { type: Object, default: () => ({}) },
  currency: { type: String, default: "USD" },
});

const internalAssignedLaboratoryIds = ref([]);
const internalAssignedProductIds = ref([]);

onMounted(() => {
  options.value.page = props.page;
  options.value.itemsPerPage = props.itemsPerPage;
  
  Promise.allSettled([
    axios.get('/my-assigned-labs').then(response => {
      if (response.data && Array.isArray(response.data)) {
        internalAssignedLaboratoryIds.value = response.data.map(lab => Number(lab.id));
      }
    }),
    axios.get('/my-assigned-products').then(response => {
      if (response.data && Array.isArray(response.data)) {
        internalAssignedProductIds.value = response.data.map(id => Number(id));
      }
    })
  ]).catch(error => {
    console.error("Error cargando asignaciones de usuario:", error);
  });
});

const inputQuantities = ref(new Map());
const emit = defineEmits([
  "update:options",
  "update:page",
  "update:itemsPerPage",
  "sort",
  "add-product",
  "view-group-products",
  "failures-products",
  "view-pack-details",
  "add-pack",
  "add-dish",
]);

const isInitialLoad = ref(true);

const options = ref({
  page: 1,
  itemsPerPage: 10,
  sortBy: [],
});

const getEffectiveRate = (fromCurrency, toCurrency) => {
  if (fromCurrency === toCurrency) return 1;

  const rates = props.exchangeRates?.[fromCurrency];
  if (!rates) return 0;

  return rates[toCurrency] || 0;
};

const getDynamicPrice = (item, basePrice, targetCurrency) => {
  return parseFloat(basePrice) || 0;
};

const headers = [
  { title: "ID", key: "id", sortable: true, width: "70px" },
  { title: "Stock", key: "valid_stock_sum", sortable: true, width: "80px", align: "center" },
  { title: "Producto", key: "name", sortable: true },
  { title: "USD", key: "sale_price", sortable: true, align: "end" },
  { title: "Bs", key: "price_bs", sortable: true, align: "end" },
  { title: "COP", key: "price_cop", sortable: true, align: "end" },
  { title: "Añadir", key: "add_action_with_quantity", sortable: false, width: "140px", align: "center" },
  { title: "Acción", key: "actions", sortable: false, width: "100px", align: "center" },
];

const totalProductsInCart = computed(() => {
  let total = 0;
  total += props.orderItems.reduce((sum, item) => sum + (item.selectedQuantity || 0), 0);
  return total;
});

const shouldApplyDiscount = computed(() => {
  if (props.currentDiscount <= 0) return false;
  if (props.discountMinProducts === 0 && props.discountMaxProducts === 0) return true;
  return totalProductsInCart.value >= props.discountMinProducts && totalProductsInCart.value <= props.discountMaxProducts;
});

const isCeActiveInProduction = computed(() => {
  return Boolean(
    brandingStore.settings?.enable_ce &&
    brandingStore.settings?.fiscal_mode === 'activa'
  );
});

const calculatePriceWithDiscount = (basePrice, product = null, currency = 'USD') => {
  const price = parseFloat(basePrice) || 0;
  // Si el backend ya descontó el precio (promoción general/precio fijo), evitar doble descuento
  if (product && (product.discount_type === 'general' || product.discount_type === 'fixed_price')) {
    const prodPct = parseFloat(product.discount_percentage || 0);
    const globalPct = shouldApplyDiscount.value && props.currentDiscount > 0 ? parseFloat(props.currentDiscount) : 0;
    if (globalPct > prodPct) {
      const origPrice = currency === 'BS'
        ? (product.original_price_bs ?? price)
        : currency === 'COP'
          ? (product.original_price_cop ?? price)
          : (product.original_price ?? price);
      return (parseFloat(origPrice) || price) * (1 - globalPct / 100);
    }
    return price;
  }
  const discountPcts = [];
  const prodPct = parseFloat(product?.discount_percentage || product?.discount_percentage_expiration || 0);
  if (prodPct > 0) {
    discountPcts.push(prodPct);
  }
  if (shouldApplyDiscount.value && props.currentDiscount > 0) {
    discountPcts.push(parseFloat(props.currentDiscount));
  }
  const bestPct = discountPcts.length > 0 ? Math.max(...discountPcts) : 0;
  return bestPct > 0 ? price * (1 - bestPct / 100) : price;
};

const calculatePriceWithIVAAndDiscount = (basePrice, product, currency = 'USD') => {
  let effectivePrice = calculatePriceWithDiscount(basePrice, product, currency);
  let taxRate = product.iva == 1 ? 0.16 : 0;
  let priceWithTax = taxRate > 0 ? effectivePrice * (1 + taxRate) : effectivePrice;
  if (isCeActiveInProduction.value && (currency === 'USD' || currency === 'COP')) {
    priceWithTax *= 1.03;
  }
  return priceWithTax;
};

const calculatePriceWithIVA = (basePrice, product, currency = 'USD') => {
  const price = parseFloat(basePrice) || 0;
  let taxRate = product.iva == 1 ? 0.16 : 0;
  let priceWithTax = taxRate > 0 ? price * (1 + taxRate) : price;
  if (isCeActiveInProduction.value && (currency === 'USD' || currency === 'COP')) {
    priceWithTax *= 1.03;
  }
  return priceWithTax;
};

const calculateAndFormatCopPriceWithIVAAndDiscount = (basePrice, product) => {
  const priceWithIVA = calculatePriceWithIVAAndDiscount(basePrice, product, 'COP');
  const designatedCop = Number(product?.designated_price_cop || 0);
  if (designatedCop > 0 && Math.abs(priceWithIVA - designatedCop) < 0.01) {
    return formatCurrency(Math.round(priceWithIVA), "COP");
  }
  return formatCurrency(roundUpToNearestHundred(priceWithIVA), "COP");
};

const calculateAndFormatCopPriceWithIVA = (basePrice, product) => {
  const priceWithIVA = calculatePriceWithIVA(basePrice, product, 'COP');
  const designatedCop = Number(product?.designated_price_cop || 0);
  if (designatedCop > 0 && Math.abs(priceWithIVA - designatedCop) < 0.01) {
    return formatCurrency(Math.round(priceWithIVA), "COP");
  }
  return formatCurrency(roundUpToNearestHundred(priceWithIVA), "COP");
};

const handleAddProduct = (productId) => {
  const quantityToAdd = inputQuantities.value.get(productId);
  if (quantityToAdd === null || quantityToAdd === undefined || quantityToAdd <= 0) return;
  // Se pasa el objeto completo del producto para evitar un GET extra al agregar
  const productData = props.products.find((p) => p.id === productId) || null;
  if (Number(productData?.valid_stock_sum ?? 0) <= 0) {
    inputQuantities.value.set(productId, 0);
    return;
  }
  if (hasActiveVariants(productData)) {
    variantSelector.value = {
      show: true,
      product: productData,
      initialQuantity: quantityToAdd,
    };
    return;
  }
  emit("add-product", { productId, quantity: quantityToAdd, productData });
  inputQuantities.value.set(productId, 1);
};

const handleAddPack = (packId) => {
  const quantityToAdd = inputQuantities.value.get(packId);
  if (quantityToAdd === null || quantityToAdd === undefined || quantityToAdd <= 0) return;
  const pack = props.products.find((p) => p.id === packId);
  if (pack) emit("add-pack", { pack, quantity: quantityToAdd });
  inputQuantities.value.set(packId, 1);
};

const handleAddDish = (dishId) => {
  const quantityToAdd = inputQuantities.value.get(dishId);
  if (quantityToAdd === null || quantityToAdd === undefined || quantityToAdd <= 0) return;
  const dish = props.products.find((p) => p.id === dishId);
  if (dish) emit("add-dish", { dish, quantity: quantityToAdd });
  inputQuantities.value.set(dishId, 1);
};

watch(() => props.products, (newProducts) => {
  const newOrderMap = new Map();
  newProducts.forEach((product) => {
    const validStock = Number(product.valid_stock_sum ?? 0);
    let currentQty = validStock <= 0 ? 0 : (inputQuantities.value.get(product.id) || 1);
    if (currentQty > validStock && validStock > 0) currentQty = validStock;
    newOrderMap.set(product.id, currentQty);
  });
  inputQuantities.value = newOrderMap;
}, { immediate: true });

const handleInputOrderChange = (productId, val) => {
  let cleanVal = parseInt(val);
  const maxQty = Number(props.products.find((p) => p.id === productId)?.valid_stock_sum ?? 0);
  if (isNaN(cleanVal) || cleanVal < 0) cleanVal = 0;
  if (maxQty <= 0) cleanVal = 0;
  else if (cleanVal > maxQty) cleanVal = maxQty;
  inputQuantities.value.set(productId, cleanVal);
};

const handleViewGroupProducts = (product) => emit("view-group-products", product.group_id);
const handleFailures = (product) => emit("failures-products", product.id);
const handleViewPack = (pack) => emit("view-pack-details", pack);


const handleUpdateOptions = (newOptions) => {
  if (isInitialLoad.value) {
    isInitialLoad.value = false;
    // Evita refresco redundante en el montaje inicial cuando coincide con la configuración inicial
    if (!newOptions.sortBy || newOptions.sortBy.length === 0) return;
  }
  emit('update:page', newOptions.page);
  emit('update:itemsPerPage', newOptions.itemsPerPage);
  emit('update:options', newOptions);
};

const getPriceClass = (item) => {
  const prodPct = parseFloat(item.discount_percentage || item.discount_percentage_expiration || 0);
  const hasDiscount = prodPct > 0 || (shouldApplyDiscount.value && props.currentDiscount > 0);
  if (!hasDiscount) return 'precio-normal';
  if (item.discount_type === 'expiration' || item.is_expiration_discount) return 'precio-expira';
  return 'precio-oferta';
};

const getExpirationDate = (item) => {
  if (item.ultima_fecha_vencimiento) return item.ultima_fecha_vencimiento;
  if (item.next_expiration) return item.next_expiration;
  if (item.lots && Array.isArray(item.lots) && item.lots.length > 0) {
    const sortedLots = [...item.lots].filter(l => l.expiration_date && Number(l.quantity) > 0);
    if (sortedLots.length > 0) {
      sortedLots.sort((a, b) => new Date(a.expiration_date) - new Date(b.expiration_date));
      return sortedLots[0].expiration_date;
    }
  }
  return null;
};

const getExpirationColorClass = (item) => {
  const expDateStr = getExpirationDate(item);
  if (!expDateStr) {
    // Si tiene descuento por expiración activo, considerarlo <3 meses (rojo)
    if (item.discount_type === 'expiration' || item.is_expiration_discount) {
      return 'exp-rojo';
    }
    return 'exp-verde';
  }

  const now = new Date();
  const expDate = new Date(expDateStr);
  const diffDays = Math.ceil((expDate - now) / (1000 * 60 * 60 * 24));
  const diffMonths = diffDays / 30.44;

  if (diffMonths <= 3) return 'exp-rojo';
  if (diffMonths <= 6) return 'exp-amarillo';
  return 'exp-verde';
};

const getExpirationTooltip = (item) => {
  const expDateStr = getExpirationDate(item);
  if (!expDateStr) return 'Vence a > 6 meses (Stock regular)';
  const now = new Date();
  const expDate = new Date(expDateStr);
  const diffDays = Math.ceil((expDate - now) / (1000 * 60 * 60 * 24));
  const diffMonths = diffDays / 30.44;

  if (diffMonths <= 3) return `🔴 Vence en <3 meses (${expDateStr}) - Salida prioritaria`;
  if (diffMonths <= 6) return `🟡 Vence en 3 a 6 meses (${expDateStr}) - Alerta rotación`;
  return `🟢 Vence a >6 meses (${expDateStr}) - Stock regular`;
};

const getProductLocations = (item) => {
  if (item.lot_locations && Array.isArray(item.lot_locations) && item.lot_locations.length > 0) {
    return item.lot_locations.filter(Boolean);
  }
  if (item.lots && Array.isArray(item.lots)) {
    const locs = item.lots.map(l => l.location).filter(l => l && String(l).trim() !== '');
    return [...new Set(locs)];
  }
  if (item.location) {
    if (typeof item.location === 'string') {
      const parts = item.location.split(',').map(s => s.trim()).filter(Boolean);
      return [...new Set(parts)];
    }
    return [item.location];
  }
  return [];
};

const getRowClass = (item) => {
  let classes = [];
  if ((item.valid_stock_sum ?? 0) <= 0) classes.push('row-zero-stock');
  
  const labId = Number(item.laboratory_id);
  const productId = Number(item.id);
  
  if ((labId && internalAssignedLaboratoryIds.value.includes(labId)) || 
      (productId && internalAssignedProductIds.value.includes(productId))) {
    classes.push('row-assigned-lab');
  }
  return classes.join(' ');
};
</script>

<template>
  <VCard variant="flat" border class="rounded-lg overflow-hidden elevation-1">
    <!-- Vista Escritorio -->
    <VDataTableServer
      v-model:options="options"
      :headers="headers"
      :items="props.products"
      :items-length="props.totalProduct"
      :loading="props.loading"
      item-key="id"
      loading-text="Cargando productos..."
      class="premium-table d-none d-md-block"
      :row-props="(data) => ({ class: getRowClass(data.item) })"
      @update:options="handleUpdateOptions"
      hover
    >
      <template #top>
        <div v-if="internalAssignedLaboratoryIds.length > 0" class="pa-2 bg-purple-lighten-5 text-caption font-weight-bold border-b text-purple-darken-3">
          🔬 Mostrando {{ internalAssignedLaboratoryIds.length }} laboratorio(s) asignado(s)
        </div>
      </template>
      <template #item.id="{ item }">
        <a
          :href="'/inventory/traceability?q=' + item.id"
          target="_blank"
          class="text-decoration-none product-id-badge"
          :class="getExpirationColorClass(item)"
        >
          {{ item.id }}
        </a>
      </template>

      <template #item.valid_stock_sum="{ item }">
        <VChip
          :color="item.valid_stock_sum > 0 ? 'success' : 'error'"
          size="small"
          variant="flat"
          class="font-weight-black shadow-sm px-2"
        >
          {{ Math.floor(item.valid_stock_sum) }}
        </VChip>
      </template>

      <template #item.name="{ item }">
        <div class="d-flex align-center gap-x-2 py-2 w-100">
          <v-avatar
            v-if="showProductPhotos"
            size="36"
            rounded="sm"
            color="white"
            class="flex-shrink-0 border bg-white"
            :class="{ 'cursor-pointer': Boolean(item.photo_url) }"
            @click.stop="openPhotoPreview(item)"
          >
            <v-img
              v-if="item.photo_url"
              :src="item.photo_url"
              :alt="item.name"
              contain
            />
            <v-icon
              v-else
              icon="tabler-photo-off"
              size="18"
              color="grey"
            />
          </v-avatar>
          <div class="d-flex flex-column w-100">
            <div class="d-flex align-center flex-wrap gap-1">
            <span
              class="text-subtitle-2 font-weight-black text-high-emphasis leading-tight text-uppercase"
              :class="{ 'text-primary': item.psychotropic == 1 }"
            >
              {{ item.name }}
            </span>

            <!-- Indicador de combo/pack cuando aplica -->
            <VChip v-if="item.item_type === 'pack'" size="x-small" color="primary" variant="flat" class="font-weight-bold px-1.5">
              <VIcon icon="tabler-packages" size="12" class="me-0.5" /> COMBO
            </VChip>

            <!-- Indicador de variaciones activas -->
            <VChip
              v-if="hasActiveVariants(item)"
              size="x-small"
              color="info"
              variant="tonal"
              class="font-weight-bold px-1.5"
            >
              <VIcon icon="tabler-palette" size="12" class="me-0.5" />
              {{ getActiveVariants(item).length }} variac.
            </VChip>

            <!-- Indicador IVA simplificado a 'G' con tono suave y neutro -->
            <VChip v-if="item.iva == 1" size="x-small" color="secondary" variant="tonal" class="font-weight-bold px-1 text-caption">G</VChip>
            <VChip v-if="item.is_colombian_origin == 1" size="x-small" color="info" variant="tonal" class="font-weight-bold">COL</VChip>
            
            <!-- Badge de descuento con tono refinado -->
            <VChip
              v-if="(item.discount_type === 'expiration' || item.is_expiration_discount) && (item.discount_percentage > 0 || item.discount_percentage_expiration > 0)"
              color="error"
              size="x-small"
              variant="tonal"
              class="font-weight-bold"
            >
              -{{ item.discount_percentage || item.discount_percentage_expiration }}%
            </VChip>
            <VChip
              v-else-if="item.discount_percentage > 0"
              color="success"
              size="x-small"
              variant="tonal"
              class="font-weight-bold"
            >
              -{{ item.discount_percentage }}%
            </VChip>
          </div>

          <div
            class="text-super-xs mt-1"
            :class="item.item_type === 'pack' ? 'd-flex flex-column' : 'd-flex align-center flex-wrap'"
            style="white-space: pre-wrap;"
          >
            <span v-if="!isSportsRental" class="text-disabled font-weight-medium text-uppercase">{{ item.active_ingredient || '—' }}</span>
            <template v-if="item.item_type !== 'pack'">
              <span v-if="!isSportsRental" class="text-disabled mx-1">|</span>
              <span 
                class="font-weight-black text-uppercase text-primary"
                :class="internalAssignedLaboratoryIds.some(id => Number(id) === Number(item.laboratory_id)) ? 'bg-purple-lighten-4 px-1 rounded text-purple-darken-3' : ''"
              >
                {{ item.laboratory_name || 'Genérico' }}
              </span>
              <template v-if="getProductLocations(item).length > 0">
                <span class="text-disabled mx-1">|</span>
                <span class="text-success font-weight-medium text-uppercase">
                  📍 {{ getProductLocations(item).join(', ') }}
                </span>
              </template>
            </template>
          </div>
          </div>
        </div>
      </template>


      <template #item.sale_price="{ item }">
        <div class="d-flex flex-column align-end">
          <del v-if="item.original_price && Number(item.original_price) > Number(item.sale_price)" class="precio-tachado font-weight-medium text-caption text-disabled text-decoration-line-through">
            {{ formatCurrency(calculatePriceWithIVA(item.original_price, item)) }}
          </del>
          <del v-else-if="calculatePriceWithIVA(item.sale_price, item) > calculatePriceWithIVAAndDiscount(item.sale_price, item)" class="precio-tachado font-weight-medium text-caption text-disabled text-decoration-line-through">
            {{ formatCurrency(calculatePriceWithIVA(item.sale_price, item)) }}
          </del>
          <span :class="getPriceClass(item)" class="font-weight-bold text-high-emphasis text-body-2">
            {{ formatCurrency(calculatePriceWithIVAAndDiscount(item.sale_price, item)) }}
          </span>
        </div>
      </template>

      <template #item.price_bs="{ item }">
        <div class="d-flex flex-column align-end">
          <del v-if="item.original_price_bs && Number(item.original_price_bs) > Number(item.price_bs)" class="precio-tachado font-weight-medium text-caption text-disabled text-decoration-line-through">
            {{ formatCurrency(calculatePriceWithIVA(item.original_price_bs, item, 'BS'), "BS") }}
          </del>
          <del v-else-if="calculatePriceWithIVA(item.price_bs, item, 'BS') > calculatePriceWithIVAAndDiscount(item.price_bs, item, 'BS')" class="precio-tachado font-weight-medium text-caption text-disabled text-decoration-line-through">
            {{ formatCurrency(calculatePriceWithIVA(item.price_bs, item, 'BS'), "BS") }}
          </del>
          <span :class="getPriceClass(item)" class="font-weight-bold text-high-emphasis text-body-2">
            {{ formatCurrency(calculatePriceWithIVAAndDiscount(item.price_bs, item, 'BS'), "BS") }}
          </span>
        </div>
      </template>

      <template #item.price_cop="{ item }">
        <div class="d-flex flex-column align-end">
          <del v-if="item.original_price_cop && Number(item.original_price_cop) > Number(item.price_cop)" class="precio-tachado font-weight-medium text-caption text-disabled text-decoration-line-through">
            {{ calculateAndFormatCopPriceWithIVA(item.original_price_cop, item) }}
          </del>
          <del v-else-if="calculatePriceWithIVA(item.price_cop, item, 'COP') > calculatePriceWithIVAAndDiscount(item.price_cop, item, 'COP')" class="precio-tachado font-weight-medium text-caption text-disabled text-decoration-line-through">
            {{ calculateAndFormatCopPriceWithIVA(item.price_cop, item) }}
          </del>
          <span :class="getPriceClass(item)" class="font-weight-black text-primary text-body-2">
            {{ calculateAndFormatCopPriceWithIVAAndDiscount(item.price_cop, item) }}
          </span>
        </div>
      </template>

      <template #item.add_action_with_quantity="{ item }">
        <div class="d-flex align-center gap-2 justify-center">
          <VTextField
            :model-value="inputQuantities.get(item.id) ?? 0"
            @update:model-value="(val) => handleInputOrderChange(item.id, val)"
            type="number"
            min="0"
            :max="item.valid_stock_sum"
            density="compact"
            variant="outlined"
            hide-details
            class="rounded-lg font-weight-black quantity-input-field"
            style="inline-size: 76px;"
            :disabled="(item.valid_stock_sum ?? 0) <= 0"
          />
          <VBtn
            color="primary"
            variant="flat"
            icon="tabler-plus"
            size="32"
            class="rounded-lg shadow-sm"
            :disabled="(inputQuantities.get(item.id) ?? 0) <= 0 || (item.item_type === 'product' && (item.valid_stock_sum ?? 0) <= 0)"
            @click="item.item_type === 'product' ? handleAddProduct(item.id) : (item.item_type === 'dish' ? handleAddDish(item.id) : handleAddPack(item.id))"
          >
            <VIcon icon="tabler-plus" size="18" />
            <VTooltip activator="parent" location="top">Añadir al pedido</VTooltip>
          </VBtn>
        </div>
      </template>

      <template #item.actions="{ item }">
        <div class="d-flex gap-1 justify-center align-center">
          <VBtn
            icon
            variant="tonal"
            color="primary"
            size="28"
            class="rounded-lg"
            :disabled="item.item_type === 'dish'"
            @click="item.item_type === 'product' ? handleViewGroupProducts(item) : handleViewPack(item)"
          >
            <VIcon icon="tabler-eye" size="16" />
            <VTooltip activator="parent" location="top">Ver alternativas / grupo</VTooltip>
          </VBtn>
          <VBtn
            icon
            variant="tonal"
            color="error"
            size="28"
            class="rounded-lg"
            :disabled="item.item_type === 'pack' || item.item_type === 'dish'"
            @click="handleFailures(item)"
          >
            <VIcon icon="tabler-alert-triangle" size="16" />
            <VTooltip activator="parent" location="top">Reportar falla o faltante</VTooltip>
          </VBtn>
        </div>
      </template>
    </VDataTableServer>

    <!-- Vista Móvil (Cards) -->
    <div class="d-block d-md-none pa-3">
      <VProgressLinear v-if="props.loading" indeterminate color="primary" class="mb-3" />
      
      <div v-if="props.products.length === 0 && !props.loading" class="text-center py-10 text-disabled">
        <VIcon icon="tabler-search-off" size="48" class="mb-2" />
        <div class="font-weight-bold uppercase">No se encontraron productos</div>
      </div>
      
      <div v-else class="d-flex flex-column gap-3">
        <VCard
          v-for="item in props.products"
          :key="item.id"
          variant="flat"
          class="border mb-2 overflow-hidden premium-mobile-card elevation-1"
          :class="{ 
            'border-error border-opacity-50': (item.valid_stock_sum ?? 0) <= 0,
            'row-assigned-lab': internalAssignedLaboratoryIds.includes(Number(item.laboratory_id))
          }"
        >
          <div class="pa-4">
            <div class="d-flex justify-space-between align-center mb-2">
              <a
                :href="'/inventory/traceability?q=' + item.id"
                target="_blank"
                class="text-decoration-none product-id-badge text-xs"
                :class="getExpirationColorClass(item)"
              >
                #{{ item.id }}
              </a>
              <VChip
                :color="item.valid_stock_sum > 0 ? 'success' : 'error'"
                size="x-small"
                variant="flat"
                class="font-weight-black"
              >
                STOCK: {{ Math.floor(item.valid_stock_sum) }}
              </VChip>
            </div>

            <div class="d-flex align-center flex-wrap gap-1 mb-1">
              <h3 class="text-subtitle-2 font-weight-black text-high-emphasis text-uppercase leading-tight">
                {{ item.name }}
              </h3>
              <VChip v-if="item.item_type === 'pack'" size="x-small" color="primary" variant="flat" class="font-weight-bold px-1.5">
                <VIcon icon="tabler-packages" size="12" class="me-0.5" /> COMBO
              </VChip>
              <VChip
                v-if="hasActiveVariants(item)"
                size="x-small"
                color="info"
                variant="tonal"
                class="font-weight-bold px-1.5"
              >
                <VIcon icon="tabler-palette" size="12" class="me-0.5" />
                {{ getActiveVariants(item).length }} variac.
              </VChip>
              <VChip v-if="item.iva == 1" size="x-small" color="secondary" variant="tonal" class="font-weight-bold px-1">G</VChip>
              <VChip v-if="item.is_colombian_origin == 1" size="x-small" color="info" variant="tonal" class="font-weight-bold">COL</VChip>
              <VChip
                v-if="(item.discount_type === 'expiration' || item.is_expiration_discount) && (item.discount_percentage > 0 || item.discount_percentage_expiration > 0)"
                color="error"
                size="x-small"
                variant="tonal"
                class="font-weight-bold"
              >
                -{{ item.discount_percentage || item.discount_percentage_expiration }}%
              </VChip>
              <VChip
                v-else-if="item.discount_percentage > 0"
                color="success"
                size="x-small"
                variant="tonal"
                class="font-weight-bold"
              >
                -{{ item.discount_percentage }}%
              </VChip>
            </div>
            
            <div 
              class="text-super-xs mt-1" 
              :class="item.item_type === 'pack' ? 'd-flex flex-column gap-1' : 'd-flex align-center flex-wrap'"
              style="white-space: pre-wrap;"
            >
              <span v-if="!isSportsRental" class="text-disabled text-uppercase">{{ item.active_ingredient || '—' }}</span>
              <template v-if="item.item_type !== 'pack'">
                <span v-if="!isSportsRental" class="text-disabled mx-1">|</span>
                <span class="text-primary font-weight-black text-uppercase truncate" style="max-inline-size: 120px;" :class="internalAssignedLaboratoryIds.includes(Number(item.laboratory_id)) ? 'text-purple-darken-3' : ''">
                  {{ item.laboratory_name || 'Genérico' }}
                </span>
                <template v-if="getProductLocations(item).length > 0">
                  <span class="text-disabled mx-1">|</span>
                  <span class="text-success font-weight-medium text-uppercase">
                    📍 {{ getProductLocations(item).join(', ') }}
                  </span>
                </template>
              </template>
            </div>

            <VDivider class="my-3 border-opacity-10" />

            <div class="d-grid mobile-price-grid gap-2 mb-4">
              <div class="price-box">
                <span class="label">USD</span>
                <div class="d-flex flex-column">
                  <del v-if="calculatePriceWithIVA(item.sale_price, item) > calculatePriceWithIVAAndDiscount(item.sale_price, item)" class="font-weight-medium text-caption text-disabled text-decoration-line-through">
                    {{ formatCurrency(calculatePriceWithIVA(item.sale_price, item)) }}
                  </del>
                  <span class="value font-weight-bold text-high-emphasis text-body-2" :class="getPriceClass(item)">
                    {{ formatCurrency(calculatePriceWithIVAAndDiscount(item.sale_price, item)) }}
                  </span>
                </div>
              </div>
              <div class="price-box">
                <span class="label">Bs</span>
                <div class="d-flex flex-column">
                  <del v-if="calculatePriceWithIVA(item.price_bs, item, 'BS') > calculatePriceWithIVAAndDiscount(item.price_bs, item, 'BS')" class="font-weight-medium text-caption text-disabled text-decoration-line-through">
                    {{ formatCurrency(calculatePriceWithIVA(item.price_bs, item, 'BS'), "BS") }}
                  </del>
                  <span class="value font-weight-bold text-high-emphasis text-body-2" :class="getPriceClass(item)">
                    {{ formatCurrency(calculatePriceWithIVAAndDiscount(item.price_bs, item, 'BS'), "BS") }}
                  </span>
                </div>
              </div>
              <div class="price-box">
                <span class="label">COP</span>
                <div class="d-flex flex-column">
                  <del v-if="calculatePriceWithIVA(item.price_cop, item) > calculatePriceWithIVAAndDiscount(item.price_cop, item)" class="font-weight-medium text-caption text-disabled text-decoration-line-through">
                    {{ calculateAndFormatCopPriceWithIVA(item.price_cop, item) }}
                  </del>
                  <span class="value font-weight-black text-primary text-body-2" :class="getPriceClass(item)">
                    {{ calculateAndFormatCopPriceWithIVAAndDiscount(item.price_cop, item) }}
                  </span>
                </div>
              </div>
            </div>

            <div class="d-flex gap-2 mb-3">
              <VBtn variant="tonal" color="primary" size="small" class="rounded-lg flex-grow-1 font-weight-bold text-none" :disabled="item.item_type === 'dish'" @click="handleViewGroupProducts(item)">
                <VIcon start icon="tabler-eye" size="16" /> Alternativas
              </VBtn>
              <VBtn variant="tonal" color="error" size="small" class="rounded-lg flex-grow-1 font-weight-bold text-none" :disabled="item.item_type === 'pack' || item.item_type === 'dish'" @click="handleFailures(item)">
                <VIcon start icon="tabler-alert-triangle" size="16" /> FALLA
              </VBtn>
            </div>

            <div class="d-flex align-center gap-2 mt-2">
              <VTextField
                :model-value="inputQuantities.get(item.id) ?? 0"
                @update:model-value="(val) => handleInputOrderChange(item.id, val)"
                type="number"
                label="CANT."
                density="compact"
                variant="outlined"
                hide-details
                class="flex-grow-1 font-weight-black"
                :disabled="item.valid_stock_sum === 0"
              />
              <VBtn
                color="primary"
                height="40"
                class="rounded-lg font-weight-black px-4"
                @click="item.item_type === 'product' ? handleAddProduct(item.id) : (item.item_type === 'dish' ? handleAddDish(item.id) : handleAddPack(item.id))"
                :disabled="(inputQuantities.get(item.id) ?? 0) <= 0 || (item.item_type === 'product' && item.valid_stock_sum === 0)"
              >
                <VIcon icon="tabler-shopping-cart-plus" />
              </VBtn>
            </div>
          </div>
        </VCard>
      </div>

      <!-- Paginación Móvil -->
      <div class="d-flex justify-center mt-6 pb-2">
        <VPagination
          v-model="options.page"
          :length="Math.ceil(props.totalProduct / props.itemsPerPage)"
          :total-visible="3"
          density="compact"
          size="small"
          active-color="primary"
          @update:model-value="(p) => handleUpdateOptions({ ...options, page: p })"
        />
      </div>
    </div>

    <!-- Información del descuento -->
    <VCardText v-if="currentDiscount > 0" class="pa-4 bg-primary-lighten-5 border-t">
      <div class="d-flex flex-column gap-1">
        <div class="d-flex justify-space-between align-center">
          <span class="text-xs font-weight-black uppercase text-disabled">Productos seleccionados:</span>
          <VChip size="x-small" color="primary" class="font-weight-black px-3">{{ totalProductsInCart }}</VChip>
        </div>
        <div class="d-flex justify-space-between align-center">
          <span class="text-xs font-weight-black uppercase text-disabled">Estado de descuento:</span>
          <VChip 
            size="x-small" 
            :color="shouldApplyDiscount ? 'success' : 'secondary'" 
            variant="flat"
            class="font-weight-black px-3"
          >
            {{ shouldApplyDiscount ? `ACTIVO (-${currentDiscount}%)` : "INACTIVO" }}
          </VChip>
        </div>
      </div>
    </VCardText>

    <TpvVariantSelectorDialog
      v-model="variantSelector.show"
      :product="variantSelector.product"
      :currency="props.currency"
      :exchange-rates="props.exchangeRates"
      :initial-quantity="variantSelector.initialQuantity"
      @confirm="handleVariantConfirm"
    />

    <v-dialog
      v-model="previewPhoto.show"
      max-width="500"
    >
      <v-card>
        <v-card-title class="d-flex align-center justify-space-between text-subtitle-1">
          <span class="text-truncate">{{ previewPhoto.name }}</span>
          <v-btn
            icon="tabler-x"
            variant="text"
            size="small"
            @click="previewPhoto.show = false"
          />
        </v-card-title>
        <v-card-text class="bg-white pa-4 d-flex justify-center">
          <v-img
            :src="previewPhoto.url"
            :alt="previewPhoto.name"
            max-height="380"
            contain
          />
        </v-card-text>
      </v-card>
    </v-dialog>
  </VCard>
</template>

<style scoped>
.premium-table :deep(thead th) {
  color: rgba(var(--v-theme-on-surface), 0.6) !important;
  font-size: 0.75rem !important;
  font-weight: 700 !important;
  text-transform: uppercase;
}

.premium-table :deep(tr:hover) {
  background-color: rgba(var(--v-theme-primary), 0.01) !important;
}

.row-zero-stock {
  background-color: rgba(var(--v-theme-error), 0.05) !important;
}

/* Forzar estilos en las filas de Vuetify */
.premium-table :deep(.row-assigned-lab),
.premium-table :deep(.row-assigned-lab td) {
  background-color: #f3e5f5 !important; /* Purple 50 */
}

.premium-table :deep(.row-assigned-lab td:first-child) {
  border-left: 6px solid #9c27b0 !important;
}

.precio-normal {
  color: rgb(var(--v-theme-on-surface));
}

.precio-tachado {
  color: rgba(var(--v-theme-on-surface), 0.45) !important;
  font-size: 0.75rem !important;
  line-height: 1.1;
  text-decoration: line-through;
}

.precio-oferta {
  color: rgb(var(--v-theme-success));
}

.precio-expira {
  color: rgb(var(--v-theme-error));
}

/* Semáforo de Vencimiento para ID (Badge con Fondo de Color y Texto Blanco) */
.product-id-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 3px 8px;
  border-radius: 6px;
  font-weight: 900 !important;
  color: #ffffff !important;
  text-decoration: none !important;
  letter-spacing: 0.5px;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.12);
  transition: transform 0.15s ease, opacity 0.15s ease;
}

.product-id-badge.exp-verde {
  background-color: #10b981 !important; /* Verde: >6 meses (Stock regular) */
}

.product-id-badge.exp-amarillo {
  background-color: #f59e0b !important; /* Amarillo / Ámbar: 3 a 6 meses */
}

.product-id-badge.exp-rojo {
  background-color: #ef4444 !important; /* Rojo: <3 meses (Prioridad de salida) */
}

.product-id-badge:hover {
  transform: translateY(-1px);
  opacity: 0.92;
}

.leading-tight {
  line-height: 1.25 !important;
}

.text-super-xs {
  font-size: 0.65rem !important;
  line-height: 1;
}

.bg-light {
  background-color: #f8fafc !important;
}

.premium-mobile-card {
  border-radius: 8px !important;
  background: white !important;
  transition: all 0.2s ease;
}

.premium-mobile-card:active {
  transform: scale(0.98);
}

.mobile-price-grid {
  display: grid;
  grid-template-columns: 1fr 1fr 1fr;
}

.price-box {
  display: flex;
  flex-direction: column;
}

.price-box .label {
  color: rgba(var(--v-theme-on-surface), 0.4);
  font-size: 0.6rem;
  font-weight: 900;
  margin-block-end: 2px;
  text-transform: uppercase;
}

.price-box .value {
  font-size: 0.75rem;
}

.quantity-input-field {
  max-inline-size: 80px;
}

.font-weight-950 { font-weight: 950 !important; }

.gap-1 { gap: 4px !important; }
.gap-2 { gap: 8px !important; }
.gap-3 { gap: 12px !important; }
</style>
