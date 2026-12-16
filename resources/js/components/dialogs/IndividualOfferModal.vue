<script setup>
import { computed, watch, ref } from "vue";
import { useDisplay } from "vuetify";
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { formatCurrency } from "@/utils/currencyFormatter";
import { useBrandingStore } from "@/stores/useBrandingStore";

const props = defineProps({
  modelValue: {
    type: Boolean,
    required: true,
  },
  product: {
    type: Object,
    default: null,
  },
  formData: {
    type: Object,
    default: () => ({}),
  },
  loading: { type: Boolean, default: false },
  productsData: {
    type: Array,
    default: () => [],
  },
  formErrors: {
    type: Object,
    default: () => ({}),
  },
  isEditing: { type: Boolean, default: false },
  productOfferToEdit: { type: Object, default: null },
});

const emit = defineEmits(["update:modelValue", "save", "modal-closed"]);

const defaultIndividualOffer = {
  product_id: null,
  dish_id: null,
  discount_percent: null,
  start_date: "",
  end_date: "",
  one_per_customer: false,
};

const brandingStore = useBrandingStore();
const supportsDishes = computed(
  () => brandingStore.isRestaurant || !!brandingStore.settings?.enable_dishes
);

const defaultCurrency = computed(() => brandingStore.settings?.default_currency || "USD");

const activeExchangeRate = computed(() => {
  const currency = defaultCurrency.value;
  if (currency === "USD") return 1;

  const rates = Array.isArray(brandingStore.exchangeRates) ? brandingStore.exchangeRates : [];
  if (currency === "COP") {
    const copObj =
      rates.find((r) => r && r.currency_code === "COP") ||
      rates.find((r) => r && r.currency_code === "COPC");
    return Number(copObj?.rate || 4000);
  }
  if (currency === "BS" || currency === "Bs") {
    const bsObj = rates.find((r) => r && r.currency_code === "BS");
    return Number(bsObj?.rate || 1);
  }
  return 1;
});

const resolveDisplayPrice = (item) => {
  if (!item) return 0;
  const currency = defaultCurrency.value;
  if (currency === "COP") {
    if (item.designated_price_cop !== null && item.designated_price_cop !== undefined && Number(item.designated_price_cop) > 0) {
      return Math.round(Number(item.designated_price_cop));
    }
    return Math.round((parseFloat(item.sale_price) || 0) * activeExchangeRate.value);
  }
  if (currency === "BS" || currency === "Bs") {
    return (parseFloat(item.sale_price) || 0) * activeExchangeRate.value;
  }
  return parseFloat(item.sale_price) || 0;
};

const formatDisplayPrice = (item) => {
  return formatCurrency(resolveDisplayPrice(item), defaultCurrency.value);
};

const localFormData = ref({ ...defaultIndividualOffer });
const availableProducts = ref([]);
const loadingProducts = ref(false);
const selectedItemKey = ref(null);
const targetOfferPrice = ref("");

const { mobile } = useDisplay();

const dialogTitle = computed(() => {
  return props.isEditing ? "Editar Oferta" : "Nueva Oferta Individual";
});

// Producto o plato seleccionado
const selectedProduct = computed(() => {
  const dishId = localFormData.value.dish_id;
  if (dishId) {
    const fromList = availableProducts.value.find(
      (p) => p.item_type === "dish" && Number(p.id) === Number(dishId)
    );
    if (fromList) return fromList;
    const rawDish = props.productOfferToEdit?.dish;
    if (rawDish) {
      return {
        item_key: `dish-${rawDish.id}`,
        item_type: "dish",
        id: rawDish.id,
        name: rawDish.name,
        sale_price: rawDish.designated_price ?? rawDish.sale_price ?? 0,
        designated_price_cop: rawDish.designated_price_cop ?? null,
        category_name: rawDish.category?.name || null,
      };
    }
    return null;
  }

  const pid = localFormData.value.product_id;
  if (!pid) return null;
  const fromList = availableProducts.value.find(
    (p) => p.item_type !== "dish" && Number(p.id) === Number(pid)
  );
  return fromList || props.product || props.productOfferToEdit?.product || null;
});

// Producto o plato seleccionado en modo edición
const selectedProductDisplay = computed(() => {
  if (localFormData.value.dish_id) {
    const d = selectedProduct.value || props.productOfferToEdit?.dish;
    return d ? `${d.id} - ${d.name}` : `Plato ID: ${localFormData.value.dish_id}`;
  }
  if (!localFormData.value.product_id) return "";
  const p = selectedProduct.value || props.product || props.productOfferToEdit?.product;
  return p ? `${p.id} - ${p.name}` : `ID: ${localFormData.value.product_id}`;
});

const selectedBasePrice = computed(() => {
  const product = selectedProduct.value;
  if (!product || (product.sale_price == null && product.designated_price_cop == null)) return 0;
  return resolveDisplayPrice(product);
});

const syncTargetPriceFromDiscount = (discountVal) => {
  const base = selectedBasePrice.value;
  if (base <= 0 || discountVal === "" || discountVal === null || discountVal === undefined) {
    targetOfferPrice.value = "";
    return;
  }
  const disc = parseFloat(discountVal);
  if (isNaN(disc)) {
    targetOfferPrice.value = "";
    return;
  }
  const clampedDisc = Math.min(100, Math.max(0, disc));
  const rawFinal = base * (1 - clampedDisc / 100);
  const finalVal = defaultCurrency.value === "COP" ? Math.round(rawFinal) : Number(rawFinal.toFixed(2));
  targetOfferPrice.value = String(finalVal);
};

const onDiscountInput = (val) => {
  localFormData.value.discount_percent = val;
  syncTargetPriceFromDiscount(val);
};

const onTargetPriceInput = (val) => {
  targetOfferPrice.value = val;
  const base = selectedBasePrice.value;
  if (base <= 0) return;

  if (val === "" || val === null || val === undefined) {
    localFormData.value.discount_percent = null;
    return;
  }

  const numericTarget = parseFloat(val);
  if (isNaN(numericTarget)) return;

  const clampedTarget = Math.min(base, Math.max(0, numericTarget));
  const pct = ((base - clampedTarget) / base) * 100;
  localFormData.value.discount_percent = Number(pct.toFixed(2));
};

watch(selectedBasePrice, (newBase) => {
  if (newBase > 0) {
    syncTargetPriceFromDiscount(localFormData.value.discount_percent);
  } else {
    targetOfferPrice.value = "";
  }
});

// Precio con descuento en la moneda configurada
const priceInfo = computed(() => {
  const basePrice = selectedBasePrice.value;
  if (basePrice <= 0) return null;
  const parsedTarget = parseFloat(targetOfferPrice.value);
  let finalPrice;
  if (!isNaN(parsedTarget) && targetOfferPrice.value !== "") {
    finalPrice = Math.min(basePrice, Math.max(0, parsedTarget));
  } else {
    const discount = parseFloat(localFormData.value.discount_percent) || 0;
    const rawFinal = basePrice * (1 - discount / 100);
    finalPrice = defaultCurrency.value === "COP" ? Math.round(rawFinal) : rawFinal;
  }
  const savings = basePrice - finalPrice;
  return { salePrice: basePrice, finalPrice, savings };
});

// Sincronizar item seleccionado (producto o plato) con el formulario
const handleSelectItem = (val) => {
  selectedItemKey.value = val;
  if (!val) {
    localFormData.value.product_id = null;
    localFormData.value.dish_id = null;
    return;
  }
  if (String(val).startsWith("dish-")) {
    localFormData.value.dish_id = parseInt(String(val).replace("dish-", ""), 10);
    localFormData.value.product_id = null;
  } else {
    localFormData.value.product_id = parseInt(String(val).replace("product-", ""), 10);
    localFormData.value.dish_id = null;
  }
};

// Cargar productos y platos con búsqueda
const loadAvailableProducts = async (search = "") => {
  const trimmedSearch = String(search ?? "").trim();
  const isNumeric = /^\d+$/.test(trimmedSearch);
  if (trimmedSearch.length > 0 && !isNumeric && trimmedSearch.length < 2) return;

  loadingProducts.value = true;
  try {
    const productParams = {
      q: trimmedSearch || undefined,
      itemsPerPage: 20,
      isStrictSearch: false,
      sortBy: "name",
      orderBy: "asc",
    };
    if (isNumeric) {
      productParams.product_id = parseInt(trimmedSearch, 10);
    }
    Object.keys(productParams).forEach((k) => productParams[k] === undefined && delete productParams[k]);

    const requests = [axios.get("/products", { params: productParams })];

    if (supportsDishes.value) {
      const dishParams = {
        q: trimmedSearch || undefined,
        all: true,
        sortBy: "name",
        orderBy: "asc",
      };
      Object.keys(dishParams).forEach((k) => dishParams[k] === undefined && delete dishParams[k]);
      requests.push(axios.get("/dishes", { params: dishParams }));
    }

    const results = await Promise.allSettled(requests);

    if (results[1]?.status === "rejected") {
      console.error("Error al cargar platos:", results[1].reason);
    }

    const productItems =
      results[0]?.status === "fulfilled" && Array.isArray(results[0].value.data?.data)
        ? results[0].value.data.data
        : [];

    const dishPayload = results[1]?.status === "fulfilled" ? results[1].value.data?.data : null;
    const dishItems = Array.isArray(dishPayload)
      ? dishPayload
      : Array.isArray(dishPayload?.data)
        ? dishPayload.data
        : [];

    const mappedDishes = [];
    const seenDishIds = new Set();
    for (const dish of dishItems) {
      if (!dish?.id || seenDishIds.has(dish.id)) continue;
      // Excluir sub-recetas base (status 3)
      if (Number(dish.status) === 3) continue;
      if (isNumeric && Number(dish.id) !== parseInt(trimmedSearch, 10) && !String(dish.name || "").includes(trimmedSearch)) {
        continue;
      }
      seenDishIds.add(dish.id);
      mappedDishes.push({
        item_key: `dish-${dish.id}`,
        item_type: "dish",
        id: dish.id,
        name: dish.name,
        active_ingredient: null,
        stock: null,
        sale_price: dish.designated_price ?? dish.sale_price ?? 0,
        designated_price_cop: dish.designated_price_cop ?? null,
        barcode: null,
        laboratory: null,
        category_name: dish.category?.name || null,
      });
    }

    const mappedProducts = [];
    const seenProductIds = new Set();
    for (const product of productItems) {
      if (!product?.id || seenProductIds.has(product.id)) continue;
      seenProductIds.add(product.id);
      mappedProducts.push({
        item_key: `product-${product.id}`,
        item_type: "product",
        id: product.id,
        name: product.name,
        active_ingredient: product.active_ingredient,
        stock: product.stock_calculado || product.stock || 0,
        sale_price: product.sale_price,
        barcode: product.barcode,
        laboratory: product.laboratory,
        category_name: null,
      });
    }

    availableProducts.value = supportsDishes.value
      ? [...mappedDishes, ...mappedProducts]
      : [...mappedProducts, ...mappedDishes];
  } catch (error) {
    console.error("Error al cargar productos/platos:", error);
    toast.error("Error al cargar productos o platos");
  } finally {
    loadingProducts.value = false;
  }
};

let searchTimeout;
const handleProductSearch = (search) => {
  const searchStr = String(search ?? "");
  clearTimeout(searchTimeout);
  searchTimeout = setTimeout(() => loadAvailableProducts(searchStr), 300);
};

const formatDateForInput = (dateString) => {
  if (!dateString) return "";
  const date = new Date(dateString);
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, "0");
  const day = String(date.getDate()).padStart(2, "0");
  return `${year}-${month}-${day}`;
};

function onSave() {
  const dataToSend = {
    ...localFormData.value,
    discount_percent: parseFloat(localFormData.value.discount_percent) || 0,
  };

  emit("save", dataToSend);
}

const onCancel = () => {
  emit("update:modelValue", false);
  emit("modal-closed");
};

// Resetear formulario al abrir el modal
watch(
  () => props.modelValue,
  (isVisible) => {
    if (isVisible) {
      if (props.isEditing && props.productOfferToEdit) {
        localFormData.value = {
          id: props.productOfferToEdit.id,
          product_id: props.productOfferToEdit.product_id ?? null,
          dish_id: props.productOfferToEdit.dish_id ?? null,
          discount_percent: props.productOfferToEdit.discount_percent,
          start_date: formatDateForInput(props.productOfferToEdit.start_date),
          end_date: formatDateForInput(props.productOfferToEdit.end_date),
          one_per_customer: !!props.productOfferToEdit.one_per_customer,
        };
      } else {
        localFormData.value = {
          ...defaultIndividualOffer,
          ...(props.formData || {}),
        };
      }

      const targetProduct = props.product || props.productOfferToEdit?.product;
      const targetDish = props.productOfferToEdit?.dish;
      if (targetDish && !targetProduct) {
        const dishObj = {
          item_key: `dish-${targetDish.id}`,
          item_type: "dish",
          id: targetDish.id,
          name: targetDish.name,
          active_ingredient: null,
          stock: null,
          sale_price: targetDish.designated_price ?? targetDish.sale_price ?? 0,
          designated_price_cop: targetDish.designated_price_cop ?? null,
          barcode: null,
          laboratory: null,
          category_name: targetDish.category?.name || null,
        };
        availableProducts.value = [dishObj];
        localFormData.value.dish_id = dishObj.id;
        localFormData.value.product_id = null;
        selectedItemKey.value = dishObj.item_key;
      } else if (targetProduct) {
        const prodObj = {
          item_key: `product-${targetProduct.id}`,
          item_type: "product",
          id: targetProduct.id,
          name: targetProduct.name || targetProduct.product_name,
          active_ingredient: targetProduct.active_ingredient,
          stock: targetProduct.current_stock ?? targetProduct.stock ?? 0,
          sale_price: targetProduct.sale_price,
          barcode: targetProduct.barcode,
          laboratory: targetProduct.laboratory || { name: targetProduct.laboratory_name },
          category_name: null,
        };
        availableProducts.value = [prodObj];
        localFormData.value.product_id = prodObj.id;
        localFormData.value.dish_id = null;
        selectedItemKey.value = prodObj.item_key;
      } else {
        selectedItemKey.value = null;
        const preselectedId = props.formData?.product_id || localFormData.value?.product_id;
        if (preselectedId) {
          selectedItemKey.value = `product-${preselectedId}`;
          loadAvailableProducts(String(preselectedId));
        } else {
          loadAvailableProducts("");
        }
      }
    }
  },
  { immediate: true }
);

// Sincronizar con formData del padre
watch(
  () => props.formData,
  (newFormData) => {
    if (newFormData && Object.keys(newFormData).length > 0) {
      Object.assign(localFormData.value, newFormData);
    }
  },
  { deep: true, immediate: true }
);

const endDateConfig = computed(() => ({
  altFormat: "Y-m-d",
  dateFormat: "Y-m-d",
  minDate: localFormData.value.start_date || undefined,
}));
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="680px"
    width="680px"
    persistent
    scrollable
    transition="dialog-bottom-transition"
    class="premium-dialog"
    :fullscreen="mobile"
    @click:outside.prevent
    @keydown.esc.prevent="onCancel"
  >
    <VCard :class="mobile ? 'rounded-0' : 'detail-dialog-card rounded-xl border-0 shadow-xl overflow-hidden bg-surface'">
      <!-- Header Premium -->
      <VCardTitle class="pa-0">
        <div class="header-gradient pa-4 d-flex align-center shadow-sm">
          <VAvatar
            color="white"
            variant="flat"
            size="38"
            class="me-3 elevation-1"
          >
            <VIcon
              icon="tabler-tags"
              size="22"
              color="primary"
            />
          </VAvatar>
          <div class="d-flex flex-column leading-none">
            <h2 class="text-h6 font-weight-black text-white leading-tight mb-0">
              {{ dialogTitle }}
            </h2>
            <div class="d-flex align-center gap-2 mt-1">
              <span
                class="text-white opacity-75 uppercase font-weight-bold"
                style="font-size: 0.65rem; letter-spacing: 0.05em;"
              >
                Promoción Individual de Producto
              </span>
            </div>
          </div>
          <VSpacer />
          <VBtn
            icon="tabler-x"
            variant="tonal"
            color="white"
            size="small"
            class="rounded-lg"
            @click="onCancel"
            :disabled="props.loading"
          />
        </div>
      </VCardTitle>

      <VCardText class="pa-4 pa-sm-5 bg-surface">
        <!-- Sección Producto en Oferta -->
        <div class="mb-5">
          <div class="d-flex align-center gap-1-5 mb-2">
            <div class="header-indicator primary" />
            <span class="text-xs font-weight-black text-high-emphasis uppercase letter-spacing-1">
              {{ supportsDishes ? "Producto o Plato en Oferta" : "Producto en Oferta" }}
            </span>
          </div>

          <!-- Producto o Plato Seleccionado (Edición o con Selección) -->
          <div v-if="props.isEditing || selectedProduct" class="selected-product-box pa-3 rounded-lg border bg-surface">
            <div class="d-flex align-center gap-2 mb-1-5 flex-wrap">
              <span class="text-xs font-weight-black text-primary bg-primary-lighten-5 px-2 py-0-5 rounded">
                ID: #{{ selectedProduct?.id || localFormData.dish_id || localFormData.product_id }}
              </span>
              <VChip
                v-if="selectedProduct?.item_type === 'dish' || localFormData.dish_id"
                size="x-small"
                color="warning"
                variant="tonal"
                class="font-weight-black"
              >
                PLATO
              </VChip>
              <span v-if="selectedProduct?.category_name" class="text-xs font-weight-bold text-medium-emphasis text-uppercase">
                {{ selectedProduct.category_name }}
              </span>
              <span v-else-if="selectedProduct?.laboratory?.name" class="text-xs font-weight-black text-primary text-uppercase">
                LAB: {{ selectedProduct.laboratory.name }}
              </span>
              <VSpacer />
              <VChip
                v-if="selectedProduct?.sale_price != null || selectedProduct?.designated_price_cop != null"
                size="x-small"
                color="primary"
                variant="tonal"
                class="font-weight-black"
              >
                Precio Actual: {{ formatDisplayPrice(selectedProduct) }}
              </VChip>
            </div>

            <div class="text-sm font-weight-black text-high-emphasis text-uppercase leading-tight mb-1">
              {{ selectedProduct?.name || selectedProductDisplay }}
            </div>

            <div v-if="selectedProduct?.active_ingredient" class="text-super-xs text-medium-emphasis">
              Principio Activo: <strong class="text-high-emphasis">{{ selectedProduct.active_ingredient }}</strong>
            </div>
          </div>

          <!-- Buscador de Producto o Plato -->
          <VAutocomplete
            v-if="!props.isEditing"
            :model-value="selectedItemKey"
            :placeholder="supportsDishes ? 'Buscar producto o plato por nombre o ID...' : 'Buscar por nombre, ID o código...'"
            variant="outlined"
            :items="availableProducts"
            item-title="name"
            item-value="item_key"
            clearable
            :no-data-text="supportsDishes ? 'No se encontraron productos ni platos' : 'No se encontraron productos'"
            :loading="loadingProducts"
            :disabled="props.loading"
            :custom-filter="() => true"
            density="compact"
            hide-details
            class="rounded-lg font-weight-medium mt-2"
            :error="!!(props.formErrors.product_id || props.formErrors.dish_id)"
            :error-messages="props.formErrors.product_id || props.formErrors.dish_id"
            @update:model-value="handleSelectItem"
            @update:search="handleProductSearch"
          >
            <template #item="{ props: itemProps, item: productItem }">
              <VListItem v-bind="{ ...itemProps, title: '' }">
                <VListItemTitle class="font-weight-black text-sm uppercase d-flex align-center gap-2">
                  <VChip
                    v-if="productItem.raw.item_type === 'dish'"
                    size="x-small"
                    color="warning"
                    variant="tonal"
                    class="font-weight-black"
                  >
                    PLATO
                  </VChip>
                  <span>{{ productItem.raw.name }}</span>
                </VListItemTitle>
                <VListItemSubtitle class="text-super-xs font-weight-bold uppercase">
                  ID: {{ productItem.raw.id }} |
                  {{ productItem.raw.item_type === 'dish' ? (productItem.raw.category_name || 'Menú') : (productItem.raw.laboratory?.name || 'S/L') }} |
                  <span class="text-success font-weight-black">{{ formatDisplayPrice(productItem.raw) }}</span>
                </VListItemSubtitle>
              </VListItem>
            </template>
          </VAutocomplete>
        </div>

        <!-- Sección Parámetros de la Oferta -->
        <div class="mb-5">
          <div class="d-flex align-center gap-1-5 mb-2">
            <div class="header-indicator primary" />
            <span class="text-xs font-weight-black text-high-emphasis uppercase letter-spacing-1">Parámetros de la Oferta</span>
          </div>

          <VRow dense>
            <!-- Descuento -->
            <VCol cols="12" sm="6">
              <div class="mb-2">
                <span class="text-super-xs font-weight-bold text-high-emphasis uppercase mb-1 d-block">% Descuento</span>
                <VTextField
                  :model-value="localFormData.discount_percent"
                  type="number"
                  min="0"
                  max="100"
                  step="0.01"
                  placeholder="Ej. 10.00"
                  variant="outlined"
                  density="compact"
                  hide-details
                  prepend-inner-icon="tabler-percentage"
                  class="rounded-lg font-weight-black"
                  :error="!!props.formErrors.discount_percent"
                  :error-messages="props.formErrors.discount_percent"
                  :disabled="props.loading"
                  @update:model-value="onDiscountInput"
                />
              </div>
            </VCol>

            <!-- Precio Designado de la Oferta -->
            <VCol cols="12" sm="6">
              <div class="mb-2">
                <span class="text-super-xs font-weight-bold text-high-emphasis uppercase mb-1 d-block">
                  Precio Designado ({{ defaultCurrency }})
                </span>
                <VTextField
                  :model-value="targetOfferPrice"
                  type="number"
                  min="0"
                  :max="selectedBasePrice || undefined"
                  :step="defaultCurrency === 'COP' ? 100 : 0.01"
                  :placeholder="defaultCurrency === 'COP' ? 'Ej. 20000' : 'Ej. 10.00'"
                  variant="outlined"
                  density="compact"
                  hide-details
                  prepend-inner-icon="tabler-currency-dollar"
                  :suffix="defaultCurrency"
                  class="rounded-lg font-weight-black"
                  :disabled="props.loading || selectedBasePrice <= 0"
                  @update:model-value="onTargetPriceInput"
                />
              </div>
            </VCol>

            <!-- Fecha Inicio -->
            <VCol cols="12" sm="6">
              <div class="mb-2 mb-sm-0">
                <span class="text-super-xs font-weight-bold text-high-emphasis uppercase mb-1 d-block">Fecha Inicio</span>
                <AppDateTimePicker
                  v-model="localFormData.start_date"
                  placeholder="Seleccionar fecha..."
                  prepend-inner-icon="tabler-calendar-event"
                  density="compact"
                  hide-details
                  class="rounded-lg"
                  :error="!!props.formErrors.start_date"
                  :error-messages="props.formErrors.start_date"
                  :disabled="props.loading"
                  :config="{ altFormat: 'Y-m-d', dateFormat: 'Y-m-d' }"
                />
              </div>
            </VCol>

            <!-- Fecha Final -->
            <VCol cols="12" sm="6">
              <div>
                <span class="text-super-xs font-weight-bold text-high-emphasis uppercase mb-1 d-block">Fecha Final</span>
                <AppDateTimePicker
                  v-model="localFormData.end_date"
                  placeholder="Seleccionar fecha..."
                  prepend-inner-icon="tabler-calendar-off"
                  density="compact"
                  hide-details
                  class="rounded-lg"
                  :error="!!props.formErrors.end_date"
                  :error-messages="props.formErrors.end_date"
                  :disabled="props.loading"
                  :config="endDateConfig"
                />
              </div>
            </VCol>

            <!-- Límite 1 por persona -->
            <VCol cols="12" class="mt-2">
              <VCheckbox
                v-model="localFormData.one_per_customer"
                label="Limitar a 1 oferta por cliente/persona"
                color="primary"
                hide-details
                density="compact"
                class="font-weight-black text-high-emphasis"
                :disabled="props.loading"
              />
            </VCol>
          </VRow>
        </div>

        <!-- Simulación de Oferta -->
        <VExpandTransition>
          <div
            v-if="priceInfo"
            class="pa-4 rounded-lg border bg-surface elevation-1 simulation-box"
          >
            <div class="d-flex align-center justify-space-between mb-3">
              <div class="d-flex align-center gap-1-5">
                <VIcon
                  icon="tabler-calculator"
                  size="18"
                  color="success"
                />
                <span class="text-xs font-weight-black text-high-emphasis uppercase letter-spacing-1">Simulación de la Oferta</span>
              </div>
              <VChip
                v-if="priceInfo.savings > 0"
                color="success"
                variant="flat"
                size="x-small"
                class="font-weight-black px-2 rounded"
              >
                AHORRO: {{ formatCurrency(priceInfo.savings, defaultCurrency) }}
              </VChip>
            </div>

            <div class="d-flex align-center justify-space-between flex-wrap gap-2">
              <!-- Comparativa de Precios Integrada -->
              <div class="d-flex flex-column">
                <span class="text-super-xs font-weight-bold text-disabled uppercase">Precio Normal</span>
                <span class="text-sm font-weight-bold text-medium-emphasis text-decoration-line-through">
                  {{ formatCurrency(priceInfo.salePrice, defaultCurrency) }}
                </span>
              </div>

              <div class="d-flex flex-column align-end">
                <span class="text-super-xs font-weight-black text-success uppercase">Precio Final de Oferta</span>
                <span class="text-h4 font-weight-950 text-success leading-none">
                  {{ formatCurrency(priceInfo.finalPrice, defaultCurrency) }}
                </span>
              </div>
            </div>
          </div>
        </VExpandTransition>
      </VCardText>

      <VDivider />

      <!-- Acciones del Modal -->
      <VCardActions class="pa-3 pa-sm-4 bg-surface border-t">
        <VRow dense class="w-100 ma-0">
          <VCol cols="6" class="pa-1">
            <VBtn
              color="secondary"
              variant="outlined"
              height="44"
              block
              class="font-weight-bold rounded-lg text-button uppercase"
              @click="onCancel"
              :disabled="props.loading"
            >
              Cancelar
            </VBtn>
          </VCol>
          <VCol cols="6" class="pa-1">
            <VBtn
              color="primary"
              variant="flat"
              height="44"
              block
              class="font-weight-black rounded-lg shadow-primary text-button uppercase"
              :loading="props.loading"
              @click="onSave"
            >
              <VIcon
                start
                icon="tabler-device-floppy"
                size="18"
              />
              {{ props.isEditing ? "Guardar Cambios" : "Crear Oferta" }}
            </VBtn>
          </VCol>
        </VRow>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.header-gradient {
  background: linear-gradient(
    135deg,
    rgb(var(--v-theme-primary)) 0%,
    rgb(var(--v-theme-gradient-end, var(--v-theme-primary))) 100%
  );
}

.detail-dialog-card {
  border-radius: 12px !important;
}

.header-indicator {
  inline-size: 3px;
  block-size: 14px;
  border-radius: 4px;
}

.header-indicator.primary {
  background-color: rgb(var(--v-theme-primary));
}

.selected-product-box {
  background-color: rgba(var(--v-theme-primary), 0.02) !important;
  border-color: rgba(var(--v-theme-primary), 0.2) !important;
}

.simulation-box {
  border-color: rgba(var(--v-theme-success), 0.3) !important;
  background-color: rgba(var(--v-theme-success), 0.02) !important;
}

.shadow-primary {
  box-shadow: 0 4px 14px 0 rgba(var(--v-theme-primary), 0.39) !important;
}

.text-super-xs {
  font-size: 0.65rem !important;
  line-height: normal;
}

.letter-spacing-1 {
  letter-spacing: 0.5px !important;
}

.leading-none {
  line-height: 1 !important;
}

.mt-0-5 {
  margin-top: 2px !important;
}

.gap-1-5 {
  gap: 6px !important;
}

.bg-primary-lighten-5 {
  background-color: rgba(var(--v-theme-primary), 0.08) !important;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), 0.08) !important;
}

.font-weight-950 {
  font-weight: 950 !important;
}
</style>
