<script setup>
import { ref, onMounted, onUnmounted, watch, computed } from "vue";
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import Swal from "sweetalert2";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { formatCurrency as formatRawCurrency } from "@/utils/currencyFormatter";
import AppFilterBase from "@/components/AppFilterBase.vue";
import AppMobilePagination from "@/components/AppMobilePagination.vue";
import generateActiveDishesPdf from "@/utils/pdfDishesGenerator";

const brandingStore = useBrandingStore();

const defaultCurrency = computed(() => brandingStore.settings?.default_currency || "USD");

const activeExchangeRate = computed(() => {
  const currency = defaultCurrency.value;
  if (currency === "USD") return 1;

  const rates = Array.isArray(brandingStore.exchangeRates) ? brandingStore.exchangeRates : [];

  if (currency === "COP") {
    // Prioriza la tasa de venta COP y usa COPC solo como respaldo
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

const currencyPrefix = computed(() => {
  if (defaultCurrency.value === "COP") return "COP";
  if (defaultCurrency.value === "BS" || defaultCurrency.value === "Bs") return "Bs";
  return "$";
});

const formatCurrency = (price, isDesignatedPrice = false, designatedPriceCop = null) => {
  const numPrice = Number(price);
  if (isNaN(numPrice) && designatedPriceCop === null) return "—";

  const currency = defaultCurrency.value;
  if (currency === "USD") {
    return formatRawCurrency(numPrice, "USD");
  }

  const rate = activeExchangeRate.value;

  if (currency === "COP") {
    // Si viene designated_price_cop explícito para un precio designado, usarlo directamente
    if (isDesignatedPrice && designatedPriceCop !== null && designatedPriceCop !== undefined && Number(designatedPriceCop) > 0) {
      return formatRawCurrency(Math.round(Number(designatedPriceCop)), "COP");
    }

    const rawCop = numPrice * rate;
    const cleanInt = Math.round(rawCop);

    // Para precio designado: mostrar exactamente el monto ingresado sin redondeos arbitrarios
    if (isDesignatedPrice) {
      return formatRawCurrency(cleanInt, "COP");
    }

    if (rawCop > 0 && rawCop < 100) {
      return formatRawCurrency(cleanInt, "COP");
    }
    const rounded = cleanInt % 100 === 0 ? cleanInt : Math.ceil(cleanInt / 100) * 100;
    return formatRawCurrency(rounded, "COP");
  }

  if (currency === "BS" || currency === "Bs") {
    return formatRawCurrency(numPrice * rate, "BS");
  }

  return formatRawCurrency(numPrice, currency);
};

const cleanIngredientName = (name) => {
  if (!name) return "";
  return String(name).replace(/\s*\[.*?\]\s*/g, " ").trim();
};

// Listado de platos
const dishes = ref([]);
const totalDishes = ref(0);
const loading = ref(false);

const page = ref(1);
const itemsPerPage = ref(10);
const sortBy = ref("id");
const orderBy = ref("desc");

// Filtros
const searchQuery = ref("");
const selectedCategory = ref(null);
const selectedStatus = ref(null);
const categories = ref([]);

const statusOptions = [
  { title: "Inactivo", value: 0 },
  { title: "Activo", value: 1 },
  { title: "En Revisión", value: 2 },
  { title: "Base", value: 3 },
];

const statusOptionsWithoutBase = [
  { title: "Inactivo", value: 0 },
  { title: "Activo", value: 1 },
  { title: "En Revisión", value: 2 },
];

const dishStatus = ref(1);

// Diálogo de edición / creación
const isEditDialogVisible = ref(false);
const kitchenStations = ref([]);
const modifierGroups = ref([]);
const currentDish = ref({
  id: null,
  name: "",
  category_id: null,
  percentage_profit: 1.5,
  cost_price: 0,
  suggested_price: 0,
  designated_price: 0,
  designated_price_cop: null,
  status: 1,
  iva: false,
  tax_rate: 16.0,
  preparation_time_minutes: 15,
  kitchen_station_id: null,
  modifier_group_ids: [],
  ingredients: [],
});

const formErrors = ref({});
const isSaving = ref(false);
const isRecalculating = ref(false);
const isDuplicatedDish = ref(false);
const dishPhotoFile = ref(null);
const dishPhotoPreview = ref(null);
const removeDishPhoto = ref(false);

const onDishPhotoSelected = (files) => {
  const file = Array.isArray(files) ? files[0] : files;
  dishPhotoFile.value = file || null;
  if (file instanceof File) {
    removeDishPhoto.value = false;
    dishPhotoPreview.value = URL.createObjectURL(file);
  }
};

const clearDishPhoto = () => {
  dishPhotoFile.value = null;
  dishPhotoPreview.value = null;
  removeDishPhoto.value = true;
};

// Valor editable de Precio Menú (Venta) formateado como el campo adyacente
const inputDesignatedPrice = ref("0");

// Sincronizar el campo de texto con el valor del modelo formateado
const syncInputPriceFromModel = () => {
  const usdVal = Number(currentDish.value.designated_price || 0);
  const copVal = currentDish.value.designated_price_cop;
  inputDesignatedPrice.value = formatCurrency(usdVal, true, copVal);
};

// Al enfocar el campo: mostrar únicamente el valor numérico limpio y seleccionarlo todo para editar fácil
const onPriceFocus = (e) => {
  const usdVal = Number(currentDish.value.designated_price || 0);
  const copVal = currentDish.value.designated_price_cop;
  const rate = activeExchangeRate.value || 1;
  if (defaultCurrency.value === "COP") {
    const rawCop = copVal !== null && copVal !== undefined && Number(copVal) > 0
      ? Math.round(Number(copVal))
      : Math.round(usdVal * rate);
    inputDesignatedPrice.value = rawCop > 0 ? String(rawCop) : "";
  } else if (defaultCurrency.value === "USD") {
    inputDesignatedPrice.value = usdVal > 0 ? String(usdVal) : "";
  } else {
    inputDesignatedPrice.value = usdVal > 0 ? String(parseFloat((usdVal * rate).toFixed(2))) : "";
  }

  setTimeout(() => {
    e?.target?.select?.();
  }, 50);
};

// Parser para extraer el valor numérico ingresado sin importar el formato (puntos de miles o comas)
const parsePriceInput = (val) => {
  if (val === null || val === undefined || val === "") return 0;
  let str = String(val).trim();
  // Remover sufijos de moneda o texto
  str = str.replace(/[A-Za-z$]/g, "").trim();

  // Si la moneda es COP, el separador de miles es '.' y no tiene decimales
  if (defaultCurrency.value === "COP") {
    const clean = str.replace(/\./g, "").replace(",", ".");
    const num = parseFloat(clean);
    return isNaN(num) ? 0 : num;
  }

  // Si tiene tanto punto como coma (ej. 1.250,50 o 1,250.50)
  if (str.includes(".") && str.includes(",")) {
    if (str.lastIndexOf(",") > str.lastIndexOf(".")) {
      // Formato europeo/español: 1.250,50 -> 1250.50
      str = str.replace(/\./g, "").replace(",", ".");
    } else {
      // Formato americano: 1,250.50 -> 1250.50
      str = str.replace(/,/g, "");
    }
  } else if (str.includes(",")) {
    str = str.replace(",", ".");
  }

  const num = parseFloat(str);
  return isNaN(num) ? 0 : num;
};

// Mientras el usuario escribe: permitir tecleo libre sin redondeo en vivo
const onPriceInput = (val) => {
  inputDesignatedPrice.value = val;
  const numVal = parsePriceInput(val);
  if (numVal <= 0) {
    currentDish.value.designated_price = 0;
    currentDish.value.designated_price_cop = null;
    return;
  }
  const rate = activeExchangeRate.value || 1;
  currentDish.value.designated_price = parseFloat((numVal / rate).toFixed(6));
  if (defaultCurrency.value === "COP") {
    currentDish.value.designated_price_cop = Math.round(numVal);
  }
};

// Al salir del campo (blur) o presionar Enter: guardar el precio exacto ingresado por el usuario
const onPriceBlur = () => {
  const numVal = parsePriceInput(inputDesignatedPrice.value);
  if (numVal <= 0) {
    currentDish.value.designated_price = 0;
    currentDish.value.designated_price_cop = null;
    inputDesignatedPrice.value = formatCurrency(0, true);
    return;
  }

  const rate = activeExchangeRate.value || 1;
  if (defaultCurrency.value === "COP") {
    const copVal = Math.round(numVal);
    currentDish.value.designated_price_cop = copVal;
    currentDish.value.designated_price = parseFloat((copVal / rate).toFixed(4));
    inputDesignatedPrice.value = formatCurrency(currentDish.value.designated_price, true, copVal);
  } else {
    currentDish.value.designated_price = parseFloat((numVal / rate).toFixed(4));
    inputDesignatedPrice.value = formatCurrency(currentDish.value.designated_price, true);
  }
};

// Agregar ingrediente
const productSearch = ref("");
const productOptions = ref([]);
const loadingProducts = ref(false);
const selectedProduct = ref(null);
const ingredientPortion = ref(0);
const isIngredientRemovable = ref(false);
const isCpvDeductible = ref(false);

const fetchCategories = async () => {
  try {
    // Obtener únicamente categorías relacionadas con platos
    const { data } = await axios.get("/categories", { params: { type: "dishes" } });
    categories.value = data;
  } catch (error) {
    console.error("Error al obtener categorías:", error);
  }
};

// Creación rápida de categoría desde el modal de plato
const handleQuickCreateCategory = async () => {
  const { value: categoryName } = await Swal.fire({
    title: "Nueva Categoría de Platos",
    input: "text",
    inputPlaceholder: "Ej: Adicionales, Entradas, Postres...",
    showCancelButton: true,
    confirmButtonText: "Guardar",
    cancelButtonText: "Cancelar",
    inputValidator: (value) => {
      if (!value || !value.trim()) {
        return "El nombre de la categoría es obligatorio";
      }
    },
  });

  if (categoryName && categoryName.trim()) {
    try {
      const { data } = await axios.post("/inventory/categories-manage", {
        id: null,
        name: categoryName.trim(),
        type: "dish",
      });
      await fetchCategories();
      if (data?.category?.id) {
        currentDish.value.category_id = data.category.id;
      }
      toast.success("Categoría creada correctamente");
    } catch (error) {
      toast.error(error.response?.data?.message || "No se pudo crear la categoría");
    }
  }
};

const fetchKitchenStations = async () => {
  try {
    const { data } = await axios.get("/kitchen-stations");
    kitchenStations.value = data.data || [];
  } catch (error) {
    console.error("Error al obtener estaciones de cocina:", error);
  }
};

const fetchModifierGroups = async () => {
  try {
    const { data } = await axios.get("/modifier-groups");
    modifierGroups.value = data.data || [];
  } catch (error) {
    console.error("Error al obtener grupos de modificadores:", error);
  }
};

const fetchDishes = async () => {
  loading.value = true;
  const params = {
    q: searchQuery.value,
    category_id: selectedCategory.value,
    status: selectedStatus.value,
    page: page.value,
    itemsPerPage: itemsPerPage.value,
    sortBy: sortBy.value,
    orderBy: orderBy.value,
  };

  try {
    const response = await axios.get("/dishes", { params });
    dishes.value = response.data.data;
    totalDishes.value = response.data.meta.total;
  } catch (error) {
    console.error("Error al obtener platos:", error);
    toast.error("No se pudieron cargar los platos.");
  } finally {
    loading.value = false;
  }
};

// Autocomplete de productos para ingredientes
const searchProducts = async (query) => {
  loadingProducts.value = true;
  try {
    const { data } = await axios.get("/products/autocomplete", {
      params: { q: query || "" },
    });
    // El backend para forAutocomplete devuelve los datos envueltos en response.data.data
    const items = data.data || [];
    const mapped = items.map((p) => ({
      id: p.id,
      name: cleanIngredientName(p.name),
      unit_cost: parseFloat(p.unit_cost || 0),
      presentation: parseFloat(p.presentation || 1),
      unit_of_measure: p.unit_of_measure || "und",
      purchase_unit_name: p.purchase_unit_name || "Paquete",
      pack_unit_name: p.pack_unit_name || "Paquete",
      units_per_inner_pack: parseFloat(p.units_per_inner_pack || 1),
      purchase_cost: parseFloat(p.purchase_cost || 0),
      is_sub_recipe: Boolean(p.is_sub_recipe),
      is_base_dish: p.is_base_dish || false,
      ingredients: p.ingredients || [],
    }));

    // Deduplicar en frontend por nombre normalizado priorizando la sub-receta
    const uniqueMap = new Map();
    mapped.forEach((item) => {
      const key = item.name.toLowerCase().trim().replace(/\s+/g, ' ');
      if (!uniqueMap.has(key)) {
        uniqueMap.set(key, item);
      } else {
        const current = uniqueMap.get(key);
        if (!current.is_sub_recipe && item.is_sub_recipe) {
          uniqueMap.set(key, item);
        }
      }
    });

    productOptions.value = Array.from(uniqueMap.values());
  } catch (error) {
    console.error("Error al buscar productos:", error);
  } finally {
    loadingProducts.value = false;
  }
};

let searchDebounce;
watch(productSearch, (newVal) => {
  clearTimeout(searchDebounce);
  searchDebounce = setTimeout(() => {
    searchProducts(newVal);
  }, 300);
});

// Calcular costo de la porción
const calculatedPortionCost = computed(() => {
  if (!selectedProduct.value || !ingredientPortion.value) return 0;
  const cost = selectedProduct.value.unit_cost;
  const presentation = selectedProduct.value.presentation || 1;
  return parseFloat(((ingredientPortion.value * cost) / presentation).toFixed(4));
});

// Añadir ingrediente a la lista local
const addIngredient = () => {
  if (!selectedProduct.value || !ingredientPortion.value) {
    toast.warning("Debes seleccionar un ingrediente y especificar la porción.");
    return;
  }

  // Comprobar si ya existe el insumo/ingrediente
  const existing = currentDish.value.ingredients.find(
    (i) => i.product_id === selectedProduct.value.id
  );

  if (existing) {
    const qty = parseFloat(ingredientPortion.value || 0);
    existing.portion = parseFloat(qty.toFixed(4));
    existing.designated_cost = parseFloat(calculatedPortionCost.value.toFixed(4));
    
    // Limpiar campos
    selectedProduct.value = null;
    ingredientPortion.value = 0;
    isCpvDeductible.value = false;
    productSearch.value = "";
    productOptions.value = [];

    recalculateDishTotals();
    toast.success("Porción del ingrediente actualizada.");
    return;
  }

  currentDish.value.ingredients.push({
    product_id: selectedProduct.value.id,
    name: selectedProduct.value.name,
    portion: parseFloat(ingredientPortion.value),
    unit_cost: selectedProduct.value.unit_cost,
    presentation: selectedProduct.value.presentation,
    unit_of_measure: selectedProduct.value.unit_of_measure,
    designated_cost: calculatedPortionCost.value,
    is_removable: isIngredientRemovable.value,
    cpv_deductible: isCpvDeductible.value,
  });

  // Limpiar campos
  selectedProduct.value = null;
  ingredientPortion.value = 0;
  isIngredientRemovable.value = false;
  isCpvDeductible.value = false;
  productSearch.value = "";
  productOptions.value = [];

  recalculateDishTotals();
  toast.success("Ingrediente añadido.");
};

// Eliminar ingrediente de la lista local
const removeIngredient = (index) => {
  currentDish.value.ingredients.splice(index, 1);
  recalculateDishTotals();
};

// Recalcular costo total y sugerido
const recalculateDishTotals = () => {
  let rawCost = 0;
  currentDish.value.ingredients.forEach((ing) => {
    rawCost += parseFloat(ing.designated_cost || 0);
  });

  // Sumar 5% del costo por Imprevisto
  const totalCost = parseFloat((rawCost * 1.05).toFixed(2));

  currentDish.value.cost_price = totalCost;
  
  // Calcular sugerido = costo * porcentaje_ganancia
  const profitMultiplier = parseFloat(currentDish.value.percentage_profit || 0);
  currentDish.value.suggested_price = parseFloat((totalCost * profitMultiplier).toFixed(2));
  
  // Por defecto, igualar precio designado al sugerido si es un plato nuevo (no duplicado)
  if (!currentDish.value.id && !isDuplicatedDish.value) {
    currentDish.value.designated_price = currentDish.value.suggested_price;
    if (defaultCurrency.value === "COP") {
      const rate = activeExchangeRate.value || 1;
      currentDish.value.designated_price_cop = Math.round(currentDish.value.suggested_price * rate);
    }
    syncInputPriceFromModel();
  }
};

watch(
  () => currentDish.value.percentage_profit,
  () => {
    recalculateDishTotals();
  }
);

// Paginación y filtros optimizados
let debounceTimer;

watch([searchQuery, selectedCategory, selectedStatus], () => {
  page.value = 1;
});

watch(
  [page, itemsPerPage, sortBy, orderBy, searchQuery, selectedCategory, selectedStatus],
  () => {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => fetchDishes(), 300);
  }
);

// Cargar la lista inicial de productos y categorías al abrir el diálogo
watch(isEditDialogVisible, (val) => {
  if (val) {
    searchProducts("");
    fetchCategories();
  }
});

// Inicializar la porción por defecto en 1 al seleccionar un insumo
watch(selectedProduct, (newVal) => {
  if (newVal) {
    ingredientPortion.value = 1;
  }
});

const updateTableOptions = (options) => {
  page.value = options.page;
  itemsPerPage.value = options.itemsPerPage;
  if (options.sortBy && options.sortBy.length > 0) {
    sortBy.value = options.sortBy[0].key;
    orderBy.value = options.sortBy[0].order;
  }
};

// Acciones de dialogos
const handleAddDish = () => {
  isDuplicatedDish.value = false;
  currentDish.value = {
    id: null,
    name: "",
    category_id: null,
    percentage_profit: 1.5,
    cost_price: 0,
    suggested_price: 0,
    designated_price: 0,
    designated_price_cop: null,
    status: 1,
    iva: false,
    tax_rate: 16.0,
    preparation_time_minutes: 15,
    kitchen_station_id: null,
    modifier_group_ids: [],
    ingredients: [],
  };
  dishStatus.value = 1;
  dishPhotoFile.value = null;
  dishPhotoPreview.value = null;
  removeDishPhoto.value = false;
  formErrors.value = {};
  syncInputPriceFromModel();
  isEditDialogVisible.value = true;
};

const handleEditDish = async (dish) => {
  try {
    isDuplicatedDish.value = false;
    const { data } = await axios.get(`/dishes/${dish.id}`);
    const details = data.data;

    currentDish.value = {
      id: details.id,
      name: details.name,
      category_id: details.category_id,
      percentage_profit: details.percentage_profit,
      cost_price: details.cost_price,
      suggested_price: details.suggested_price,
      designated_price: details.designated_price,
      designated_price_cop: details.designated_price_cop !== undefined ? details.designated_price_cop : null,
      status: details.status,
      iva: Boolean(details.iva),
      tax_rate: details.tax_rate !== null && details.tax_rate !== undefined ? details.tax_rate : 16.0,
      preparation_time_minutes: details.preparation_time_minutes || 15,
      kitchen_station_id: details.kitchen_station_id || null,
      modifier_group_ids: (details.modifier_groups || []).map((g) => g.id),
      expected_yield_quantity: details.expected_yield_quantity || 1,
      shelf_life_days: details.shelf_life_days || 7,
      ingredients: details.ingredients.map((ing) => {
        const portion = parseFloat(ing.portion || 0);
        const unitCost = parseFloat(ing.unit_cost || 0);
        const presentation = parseFloat(ing.presentation || 1) || 1;
        const livePortionCost = unitCost > 0
          ? parseFloat(((portion * unitCost) / presentation).toFixed(4))
          : parseFloat(ing.designated_cost || 0);

        return {
          product_id: ing.id,
          name: cleanIngredientName(ing.name),
          portion: ing.portion,
          unit_cost: ing.unit_cost,
          presentation: ing.presentation,
          unit_of_measure: ing.unit_of_measure,
          designated_cost: livePortionCost,
          is_removable: Boolean(ing.is_removable),
          cpv_deductible: false,
        };
      }),
    };
    dishStatus.value = details.status;
    dishPhotoFile.value = null;
    dishPhotoPreview.value = details.photo_url || null;
    removeDishPhoto.value = false;
    formErrors.value = {};
    recalculateDishTotals();
    syncInputPriceFromModel();
    isEditDialogVisible.value = true;
  } catch (error) {
    console.error("Error al cargar detalles del plato:", error);
    toast.error("No se pudo cargar la información del plato.");
  }
};

// Duplicar un plato existente precargando todos sus ingredientes y precios en el modal
const handleDuplicateDish = async (dish) => {
  try {
    isDuplicatedDish.value = true;
    const { data } = await axios.get(`/dishes/${dish.id}`);
    const details = data.data;

    currentDish.value = {
      id: null,
      name: `${details.name} (Copia)`,
      category_id: details.category_id,
      percentage_profit: details.percentage_profit,
      cost_price: details.cost_price,
      suggested_price: details.suggested_price,
      designated_price: details.designated_price,
      designated_price_cop: details.designated_price_cop !== undefined ? details.designated_price_cop : null,
      status: details.status,
      iva: Boolean(details.iva),
      tax_rate: details.tax_rate !== null && details.tax_rate !== undefined ? details.tax_rate : 16.0,
      preparation_time_minutes: details.preparation_time_minutes || 15,
      kitchen_station_id: details.kitchen_station_id || null,
      modifier_group_ids: (details.modifier_groups || []).map((g) => g.id),
      expected_yield_quantity: details.expected_yield_quantity || 1,
      shelf_life_days: details.shelf_life_days || 7,
      ingredients: details.ingredients.map((ing) => {
        const portion = parseFloat(ing.portion || 0);
        const unitCost = parseFloat(ing.unit_cost || 0);
        const presentation = parseFloat(ing.presentation || 1) || 1;
        const livePortionCost = unitCost > 0
          ? parseFloat(((portion * unitCost) / presentation).toFixed(4))
          : parseFloat(ing.designated_cost || 0);

        return {
          product_id: ing.id,
          name: cleanIngredientName(ing.name),
          portion: ing.portion,
          unit_cost: ing.unit_cost,
          presentation: ing.presentation,
          unit_of_measure: ing.unit_of_measure,
          designated_cost: livePortionCost,
          is_removable: Boolean(ing.is_removable),
          cpv_deductible: false,
        };
      }),
    };
    dishStatus.value = details.status;
    dishPhotoFile.value = null;
    dishPhotoPreview.value = details.photo_url || null;
    removeDishPhoto.value = false;
    formErrors.value = {};
    recalculateDishTotals();
    syncInputPriceFromModel();
    isEditDialogVisible.value = true;
    toast.info(`Plato "${details.name}" cargado para duplicar.`);
  } catch (error) {
    console.error("Error al duplicar plato:", error);
    toast.error("No se pudo cargar la información del plato para duplicar.");
  }
};

const handleSaveDish = async () => {
  onPriceBlur();
  if (currentDish.value.ingredients.length === 0) {
    toast.warning("Debes agregar al menos un ingrediente al plato.");
    return;
  }

  currentDish.value.status = dishStatus.value;
  isSaving.value = true;
  formErrors.value = {};

  const isNew = !currentDish.value.id;
  const url = isNew ? "/dishes" : `/dishes/${currentDish.value.id}`;
  const hasPhotoChange = Boolean(dishPhotoFile.value) || removeDishPhoto.value;

  try {
    if (hasPhotoChange) {
      const formData = new FormData();
      if (!isNew) formData.append("_method", "PUT");

      Object.entries(currentDish.value).forEach(([key, val]) => {
        if (val === undefined) return;
        if (key === "ingredients" || key === "modifier_group_ids") {
          formData.append(key, JSON.stringify(val || []));
        } else if (typeof val === "boolean") {
          formData.append(key, val ? "1" : "0");
        } else if (val !== null) {
          formData.append(key, String(val));
        }
      });

      if (dishPhotoFile.value instanceof File) {
        formData.append("photo", dishPhotoFile.value);
      }
      if (removeDishPhoto.value) {
        formData.append("remove_photo", "1");
      }

      await axios.post(url, formData, {
        headers: { "Content-Type": "multipart/form-data" },
      });
    } else {
      const method = isNew ? "post" : "put";
      await axios[method](url, currentDish.value);
    }

    toast.success(`Plato ${isNew ? "creado" : "actualizado"} con éxito.`);
    isEditDialogVisible.value = false;
    fetchDishes();
  } catch (error) {
    if (error.response && error.response.status === 422) {
      formErrors.value = error.response.data.errors;
      toast.error("Por favor, corrige los errores en el formulario.");
    } else {
      console.error("Error al guardar el plato:", error);
      toast.error("Hubo un error al guardar el plato.");
    }
  } finally {
    isSaving.value = false;
  }
};

const handleDeleteDish = async (dish) => {
  const result = await Swal.fire({
    title: "¿Estás seguro?",
    text: `¡No podrás revertir la eliminación del plato "${dish.name}"!`,
    icon: "warning",
    showCancelButton: true,
    cancelButtonText: "Cancelar",
    confirmButtonText: "Eliminar",
    reverseButtons: true,
    customClass: {
      confirmButton:
        "v-btn v-btn--variant-flat bg-error text-white h-auto py-2 px-6 rounded-lg font-weight-black uppercase",
      cancelButton:
        "v-btn v-btn--variant-tonal text-secondary h-auto py-2 px-6 rounded-lg font-weight-black uppercase",
    },
  });

  if (result.isConfirmed) {
    try {
      await axios.delete(`/dishes/${dish.id}`);
      toast.success("Plato eliminado con éxito.");
      fetchDishes();
    } catch (error) {
      console.error("Error al eliminar plato:", error);
      toast.error(
        error.response?.data?.message || "No se pudo eliminar el plato."
      );
    }
  }
};

// Eliminar costo fijo e imprevisto de todos los platos y recalcular costos sin alterar el precio de venta
const handleRemoveFixedCostsAndRecalculate = async () => {
  const result = await Swal.fire({
    title: "¿Eliminar costo fijo e imprevisto?",
    text: "Se eliminarán el costo fijo y el imprevisto de todas las recetas y se recalcularán todos los costos sin modificar el precio de venta.",
    icon: "warning",
    showCancelButton: true,
    cancelButtonText: "Cancelar",
    confirmButtonText: "Sí, recalcular",
    reverseButtons: true,
    customClass: {
      confirmButton:
        "v-btn v-btn--variant-flat bg-warning text-white h-auto py-2 px-6 rounded-lg font-weight-black uppercase",
      cancelButton:
        "v-btn v-btn--variant-tonal text-secondary h-auto py-2 px-6 rounded-lg font-weight-black uppercase",
    },
  });

  if (!result.isConfirmed) return;

  isRecalculating.value = true;
  try {
    const { data } = await axios.post("/dishes/remove-fixed-costs-recalculate");
    const responseData = data?.data || data;
    toast.success(
      responseData?.message ||
        "Costos fijos e imprevistos eliminados y costos recalculados con éxito."
    );
    fetchDishes();
  } catch (error) {
    console.error("Error al recalcular costos de platos:", error);
    toast.error(
      error.response?.data?.message ||
        "No se pudieron recalcular los costos de los platos."
    );
  } finally {
    isRecalculating.value = false;
  }
};

const isExportingPdf = ref(false);

const handleExportActiveDishesPdf = async () => {
  isExportingPdf.value = true;
  try {
    toast.info("Generando PDF de platos activos...");
    const response = await axios.get("/dishes", {
      params: {
        status: 1, // Únicamente platos activos
        all: true,
        itemsPerPage: 5000,
        sortBy: "id",
        orderBy: "asc",
      },
    });

    const activeDishes = response.data?.data || [];
    if (!activeDishes.length) {
      toast.warning("No se encontraron platos activos para exportar.");
      return;
    }

    generateActiveDishesPdf(
      activeDishes,
      formatCurrency,
      defaultCurrency.value
    );
    toast.success("PDF de platos activos generado correctamente.");
  } catch (error) {
    console.error("Error al exportar PDF de platos activos:", error);
    toast.error("No se pudo generar el PDF de platos activos.");
  } finally {
    isExportingPdf.value = false;
  }
};

const getStatusChipColor = (status) => {
  if (status === 1) return "success";
  if (status === 2) return "info";
  if (status === 3) return "warning";
  return "error";
};

const getStatusLabel = (status) => {
  if (status === 1) return "Activo";
  if (status === 2) return "En Revisión";
  if (status === 3) return "Base";
  return "Inactivo";
};

onMounted(() => {
  brandingStore.fetchSettings();
  fetchCategories();
  fetchKitchenStations();
  fetchModifierGroups();
  fetchDishes();
});

onUnmounted(() => {
  clearTimeout(debounceTimer);
  clearTimeout(searchDebounce);
});
</script>

<template>
  <div class="inventory-dishes-view pb-12">
    <!-- Header/Filters Premium -->
    <!-- Header/Filters Premium utilizando AppFilterBase -->
    <AppFilterBase
      v-model:search="searchQuery"
      search-placeholder="Buscar platos..."
      :show-add="true"
      add-button-text="Crear Plato"
      :show-advanced="true"
      :has-advanced-filters="!!selectedCategory || selectedStatus !== null"
      @clear="searchQuery = ''; selectedCategory = null; selectedStatus = null; fetchDishes()"
      @add="handleAddDish"
    >
      <template #actions-extra>
        <VBtn
          icon
          color="error"
          variant="tonal"
          size="38"
          rounded="circle"
          :loading="isExportingPdf"
          :disabled="isExportingPdf || loading"
          @click="handleExportActiveDishesPdf"
        >
          <VIcon icon="tabler-file-type-pdf" />
          <VTooltip activator="parent" location="top">
            Exportar PDF de Platos Activos (ID, Nombre y Precio)
          </VTooltip>
        </VBtn>

        <VBtn
          icon
          color="warning"
          variant="tonal"
          size="38"
          rounded="circle"
          :loading="isRecalculating"
          :disabled="isRecalculating || loading"
          @click="handleRemoveFixedCostsAndRecalculate"
        >
          <VIcon icon="tabler-calculator-off" />
          <VTooltip activator="parent" location="top">
            Eliminar Costo Fijo e Imprevisto y Recalcular Costos
          </VTooltip>
        </VBtn>
      </template>

      <template #advanced-filters>
        <VCol cols="12" sm="6" md="4">
          <VSelect
            v-model="selectedCategory"
            :items="categories"
            item-title="name"
            item-value="id"
            placeholder="Filtrar por Categoría"
            clearable
            density="compact"
            hide-details
          />
        </VCol>
        <VCol cols="12" sm="6" md="4">
          <VSelect
            v-model="selectedStatus"
            :items="statusOptions"
            placeholder="Filtrar por Estado"
            clearable
            density="compact"
            hide-details
          />
        </VCol>
      </template>
    </AppFilterBase>

    <!-- Listado Principal -->
    <VCard variant="flat" class="border rounded-lg bg-surface overflow-hidden">
      <!-- Loading State con Skeleton Loader en carga inicial -->
      <div v-if="loading && dishes.length === 0" class="pa-6">
        <VSkeletonLoader
          type="table-row-divider@5"
          class="bg-transparent"
        />
      </div>

      <!-- Empty State -->
      <div v-else-if="!loading && dishes.length === 0" class="pa-16 text-center text-disabled">
        <VIcon icon="tabler-meat" size="64" class="mb-4 opacity-20" />
        <h3 class="text-h6 font-weight-black opacity-50 uppercase">No hay platos registrados</h3>
        <p>Registra un nuevo plato o ajusta tus filtros</p>
      </div>

      <!-- Desktop Table view -->
      <div v-else class="d-none d-md-block">
        <VDataTableServer
          :items-per-page="itemsPerPage"
          :page="page"
          :items="dishes"
          :items-length="totalDishes"
          :loading="loading"
          :sort-by="[{ key: sortBy, order: orderBy }]"
          :must-sort="true"
          class="premium-table text-no-wrap"
          @update:options="updateTableOptions"
          :headers="[
            { title: 'ID', key: 'id', sortable: true },
            { title: 'Nombre', key: 'name', sortable: true },
            { title: 'Categoría', key: 'category.name', sortable: false },
            { title: 'Costo', key: 'cost_price', sortable: true, align: 'end' },
            { title: 'Ganancia', key: 'percentage_profit', sortable: true, align: 'end' },
            { title: 'Sugerido', key: 'suggested_price', sortable: true, align: 'end' },
            { title: 'Designado', key: 'designated_price', sortable: true, align: 'end' },
            { title: 'Estado', key: 'status', sortable: true, align: 'center' },
            { title: 'Acciones', key: 'actions', sortable: false, align: 'end' },
          ]"
        >
          <template #item.id="{ item }">
            <span class="font-weight-black text-primary">{{ item.id }}</span>
          </template>

          <template #item.name="{ item }">
            <div class="d-flex align-center gap-2 py-1">
              <VAvatar
                size="52"
                rounded="lg"
                :color="item.photo_url ? undefined : 'primary'"
                :variant="item.photo_url ? 'flat' : 'tonal'"
              >
                <VImg v-if="item.photo_url" :src="item.photo_url" cover />
                <VIcon v-else icon="tabler-tools-kitchen-2" size="22" />
              </VAvatar>
              <span class="font-weight-bold text-high-emphasis uppercase text-xs">{{ item.name }}</span>
            </div>
          </template>

          <template #item.category.name="{ item }">
            <span class="text-xs uppercase text-disabled">{{ item.category?.name || 'S/C' }}</span>
          </template>

          <template #item.cost_price="{ item }">
            <span class="text-xs text-high-emphasis">{{ formatCurrency(item.cost_price) }}</span>
          </template>

          <template #item.percentage_profit="{ item }">
            <span class="text-xs font-weight-black text-secondary">{{ item.percentage_profit }}x</span>
          </template>

          <template #item.suggested_price="{ item }">
            <span class="text-xs text-disabled">{{ formatCurrency(item.suggested_price) }}</span>
          </template>

          <template #item.designated_price="{ item }">
            <span class="text-xs font-weight-black text-success">{{ formatCurrency(item.designated_price, true, item.designated_price_cop) }}</span>
          </template>

          <template #item.status="{ item }">
            <VChip :color="getStatusChipColor(item.status)" size="x-small" label class="font-weight-black uppercase">
              {{ getStatusLabel(item.status) }}
            </VChip>
          </template>

          <template #item.actions="{ item }">
            <div class="d-flex gap-2 justify-end">
              <IconBtn color="info" class="bg-info-light" title="Duplicar plato" @click="handleDuplicateDish(item)">
                <VIcon icon="tabler-copy" />
              </IconBtn>
              <IconBtn color="warning" class="bg-warning-light" title="Editar plato" @click="handleEditDish(item)">
                <VIcon icon="tabler-edit" />
              </IconBtn>
              <IconBtn color="error" class="bg-error-light" title="Eliminar plato" @click="handleDeleteDish(item)">
                <VIcon icon="tabler-trash" />
              </IconBtn>
            </div>
          </template>
        </VDataTableServer>
      </div>

      <!-- Mobile Cards view -->
      <div v-if="dishes.length > 0" class="d-block d-md-none pa-2">
        <div class="d-flex flex-column gap-2">
          <VCard
            v-for="item in dishes"
            :key="item.id"
            variant="flat"
            class="product-mobile-card border mb-1"
          >
            <div class="pa-3">
              <div class="d-flex gap-3 align-start">
                <div class="flex-grow-1 min-width-0">
                  <div class="d-flex align-center gap-1 mb-1">
                    <h3 class="text-sm font-weight-black text-high-emphasis text-uppercase leading-tight truncate-2-lines">
                      <span class="text-primary text-xs">{{ item.id }}</span>
                      <span class="mx-1 text-disabled">|</span>
                      {{ item.name.toUpperCase() }}
                    </h3>
                  </div>
                  
                  <div class="d-flex align-center flex-wrap gap-x-2 text-super-xs">
                    <span class="text-medium-emphasis font-weight-medium text-truncate" style="max-inline-size: 150px;">{{ item.category?.name || 'S/C' }}</span>
                  </div>
                </div>
                
                <VChip :color="getStatusChipColor(item.status)" size="x-small" label class="font-weight-black uppercase">
                  {{ getStatusLabel(item.status) }}
                </VChip>
              </div>

              <VDivider class="my-3 border-opacity-10" />

              <div class="d-flex align-center justify-space-between bg-var-theme-background px-3 py-2 rounded border-dashed-thin">
                <div class="d-flex flex-column">
                  <span class="text-super-xs text-disabled text-uppercase font-weight-black text-xs">Costo</span>
                  <span class="text-base font-weight-black">
                    {{ formatCurrency(item.cost_price) }}
                  </span>
                </div>
                <div class="d-flex flex-column text-right">
                  <span class="text-super-xs text-disabled text-uppercase font-weight-black text-xs">Designado</span>
                  <span class="text-base font-weight-black text-success">
                    {{ formatCurrency(item.designated_price, true, item.designated_price_cop) }}
                  </span>
                </div>
              </div>
            </div>

            <!-- Acciones Rectangulares al 100% -->
            <div class="d-flex border-t border-opacity-10">
              <VBtn 
                color="info" 
                variant="text" 
                class="flex-grow-1 rounded-0" 
                height="40"
                icon="tabler-copy"
                title="Duplicar plato"
                @click="handleDuplicateDish(item)"
              />
              <VDivider vertical class="border-opacity-10" />
              <VBtn 
                color="warning" 
                variant="text" 
                class="flex-grow-1 rounded-0" 
                height="40"
                icon="tabler-edit" 
                title="Editar plato"
                @click="handleEditDish(item)"
              />
              <VDivider vertical class="border-opacity-10" />
              <VBtn 
                color="error" 
                variant="text" 
                class="flex-grow-1 rounded-0" 
                height="40"
                icon="tabler-trash" 
                title="Eliminar plato"
                @click="handleDeleteDish(item)"
              />
            </div>
          </VCard>
        </div>

        <div class="mt-4">
          <AppMobilePagination
            :page="page"
            :items-per-page="itemsPerPage"
            :total-items="totalDishes"
            :loading="loading"
            :sort-by="sortBy"
            :order-by="orderBy"
            @change="updateTableOptions"
          />
        </div>
      </div>
    </VCard>

    <!-- Diálogo de Formulario -->
    <VDialog v-model="isEditDialogVisible" max-width="1100px" persistent :fullscreen="$vuetify.display.xs" scrollable>
      <VCard class="overflow-hidden rounded-lg">
        <!-- Header Premium -->
        <VCardTitle class="pa-0">
          <div class="header-gradient pa-4 d-flex align-center shadow-sm text-white">
            <VAvatar color="white" variant="flat" size="44" class="me-4 elevation-2">
              <VIcon icon="tabler-meat" color="primary" size="26" />
            </VAvatar>
            <div class="flex-grow-1 text-white">
              <h2 class="text-h6 font-weight-black mb-0 text-uppercase text-white" style="color: #ffffff !important;">
                {{ currentDish.id ? "Editar Plato" : "Crear Nuevo Plato" }}
              </h2>
              <span class="text-super-xs opacity-75 uppercase font-weight-bold text-white" style="color: #ffffff !important;">
                Asignación de ingredientes, porciones y precios
              </span>
            </div>
            <VSpacer />
            <VBtn icon variant="tonal" color="white" size="small" class="rounded-lg ms-3" @click="isEditDialogVisible = false">
              <VIcon>tabler-x</VIcon>
            </VBtn>
          </div>
        </VCardTitle>

        <VDivider />

        <VCardText class="bg-light pa-4 pa-sm-5" style="overflow-y: auto; max-height: calc(88vh - 140px);">
          <VRow>
            <!-- Columna Izquierda: Información, Cocina, IVA y Precios -->
            <VCol cols="12" md="5" class="d-flex flex-column gap-4">
              <!-- Tarjeta 1: Información General y Cocina -->
              <VCard variant="flat" class="pa-4 bg-white border rounded-lg d-flex flex-column gap-3">
                <div class="d-flex align-center justify-space-between mb-1">
                  <h3 class="text-subtitle-2 font-weight-black text-high-emphasis uppercase">
                    Información Básica
                  </h3>
                  <VChip size="x-small" color="primary" variant="tonal" class="font-weight-bold">
                    Plato
                  </VChip>
                </div>

                <div class="d-flex align-center gap-3 mb-1">
                  <VAvatar
                    size="72"
                    rounded="lg"
                    :color="dishPhotoPreview ? undefined : 'primary'"
                    :variant="dishPhotoPreview ? 'flat' : 'tonal'"
                    class="border"
                  >
                    <VImg v-if="dishPhotoPreview" :src="dishPhotoPreview" cover />
                    <VIcon v-else icon="tabler-tools-kitchen-2" size="28" />
                  </VAvatar>
                  <div class="flex-grow-1 d-flex flex-column gap-1">
                    <VFileInput
                      :model-value="dishPhotoFile ? [dishPhotoFile] : []"
                      label="Foto del Plato (Opcional)"
                      accept="image/*"
                      prepend-icon="tabler-camera"
                      density="compact"
                      variant="outlined"
                      hide-details
                      @update:model-value="onDishPhotoSelected"
                    />
                    <div v-if="dishPhotoPreview" class="d-flex justify-end">
                      <VBtn
                        size="x-small"
                        variant="text"
                        color="error"
                        prepend-icon="tabler-trash"
                        @click="clearDishPhoto"
                      >
                        Quitar foto
                      </VBtn>
                    </div>
                  </div>
                </div>

                <VTextField
                  v-model="currentDish.name"
                  label="Nombre del Plato"
                  placeholder="Ej: Hamburguesa Doble Bacon"
                  :error-messages="formErrors.name"
                  density="compact"
                  hide-details="auto"
                  required
                />

                <VRow dense>
                  <VCol cols="12" sm="7" class="d-flex align-center gap-1">
                    <VSelect
                      v-model="currentDish.category_id"
                      :items="categories"
                      item-title="name"
                      item-value="id"
                      label="Categoría"
                      placeholder="Seleccionar"
                      :error-messages="formErrors.category_id"
                      density="compact"
                      hide-details
                      required
                      class="flex-grow-1"
                    />
                    <VBtn
                      icon
                      size="small"
                      color="primary"
                      variant="tonal"
                      title="Crear nueva categoría"
                      @click="handleQuickCreateCategory"
                    >
                      <VIcon icon="tabler-plus" size="18" />
                    </VBtn>
                  </VCol>
                  <VCol cols="12" sm="5">
                    <VSelect
                      v-model="dishStatus"
                      :items="currentDish.status === 3 || dishStatus === 3 ? statusOptions : statusOptionsWithoutBase"
                      label="Estado"
                      :error-messages="formErrors.status"
                      density="compact"
                      hide-details
                      required
                    />
                  </VCol>
                </VRow>

                <!-- IVA Directo y Tiempo de Cocina -->
                <div class="pa-3 rounded-lg border bg-light d-flex align-center justify-space-between mt-1">
                  <div>
                    <div class="font-weight-black text-xs text-high-emphasis">Aplica IVA (16%)</div>
                    <div class="text-super-xs text-medium-emphasis">
                      {{ currentDish.iva ? 'Gravado (genera impuesto en TPV)' : 'Exento de IVA' }}
                    </div>
                  </div>
                  <VSwitch
                    v-model="currentDish.iva"
                    color="primary"
                    density="compact"
                    hide-details
                  />
                </div>

                <VRow dense>
                  <VCol cols="12" sm="6">
                    <VTextField
                      v-model="currentDish.preparation_time_minutes"
                      label="Tiempo Cocina"
                      type="number"
                      step="1"
                      min="1"
                      suffix="min"
                      prepend-inner-icon="tabler-clock-hour-4"
                      placeholder="15"
                      density="compact"
                      hide-details="auto"
                      :error-messages="formErrors.preparation_time_minutes"
                    />
                  </VCol>
                  <VCol cols="12" sm="6">
                    <VSelect
                      v-model="currentDish.kitchen_station_id"
                      :items="kitchenStations"
                      item-title="name"
                      item-value="id"
                      label="Estación KDS"
                      placeholder="Estación"
                      density="compact"
                      clearable
                      hide-details
                      prepend-inner-icon="tabler-flame"
                    />
                  </VCol>

                  <!-- Grupos de Modificadores (Sabores / Opciones) -->
                  <VCol cols="12" class="mt-1">
                    <VSelect
                      v-model="currentDish.modifier_group_ids"
                      :items="modifierGroups"
                      item-title="name"
                      item-value="id"
                      label="Grupos de Modificadores (Sabores / Opciones)"
                      placeholder="Seleccionar grupos (ej: Sabor de helado)"
                      density="compact"
                      multiple
                      chips
                      closable-chips
                      clearable
                      hide-details
                      prepend-inner-icon="tabler-adjustments-alt"
                    />
                  </VCol>
                </VRow>
              </VCard>

              <!-- Tarjeta 2: Rentabilidad y Precios -->
              <VCard variant="flat" class="pa-4 bg-white border rounded-lg d-flex flex-column gap-3">
                <div class="d-flex align-center justify-space-between mb-1">
                  <h3 class="text-subtitle-2 font-weight-black text-high-emphasis uppercase">
                    Ajuste de Precios
                  </h3>
                  <VIcon icon="tabler-currency-dollar" size="18" color="success" />
                </div>

                <VRow dense>
                  <VCol cols="6">
                    <VTextField
                      v-model="currentDish.percentage_profit"
                      label="Ganancia (x Costo)"
                      type="number"
                      step="0.01"
                      placeholder="1.8"
                      density="compact"
                      hide-details="auto"
                      :error-messages="formErrors.percentage_profit"
                      required
                    />
                  </VCol>
                  <VCol cols="6">
                    <VTextField
                      :model-value="formatCurrency(currentDish.cost_price)"
                      label="Costo Receta"
                      readonly
                      density="compact"
                      hide-details="auto"
                    />
                  </VCol>
                </VRow>

                <VRow dense>
                  <VCol cols="6">
                    <VTextField
                      :model-value="formatCurrency(currentDish.suggested_price)"
                      label="Sugerido (Matemático)"
                      readonly
                      density="compact"
                      hide-details="auto"
                    />
                  </VCol>
                  <VCol cols="6">
                    <VTextField
                      :model-value="inputDesignatedPrice"
                      @update:model-value="onPriceInput"
                      @focus="onPriceFocus"
                      @blur="onPriceBlur"
                      @keyup.enter="onPriceBlur"
                      label="Precio Menú (Venta)"
                      density="compact"
                      hide-details="auto"
                      :error-messages="formErrors.designated_price"
                      required
                    />
                  </VCol>
                </VRow>
              </VCard>
            </VCol>

            <!-- Columna Derecha: Receta, Insumos y Control TPV para Quitar Ingredientes -->
            <VCol cols="12" md="7" class="d-flex flex-column gap-4">
              <!-- Buscador de Insumos -->
              <VCard variant="flat" class="pa-4 bg-white border rounded-lg">
                <div class="d-flex align-center justify-space-between mb-2">
                  <h3 class="text-subtitle-2 font-weight-black text-high-emphasis uppercase">
                    Añadir Ingredientes a la Receta
                  </h3>
                  <span class="text-super-xs text-medium-emphasis">Descarga automática de stock</span>
                </div>

                <VRow dense align="center">
                  <VCol cols="12">
                    <VAutocomplete
                      v-model="selectedProduct"
                      v-model:search="productSearch"
                      :items="productOptions"
                      :loading="loadingProducts"
                      item-title="name"
                      return-object
                      label="Buscar insumo"
                      placeholder="Carne, pan, queso, salsa..."
                      clearable
                      density="compact"
                      hide-details
                      :custom-filter="() => true"
                      no-data-text="Escribe para buscar ingredientes..."
                    />
                  </VCol>

                  <VCol cols="12" v-if="selectedProduct" class="pt-2">
                    <div class="pa-2.5 bg-light rounded-lg border text-xs text-medium-emphasis d-flex flex-wrap justify-space-between align-center gap-2">
                      <div>
                        <span v-if="selectedProduct.units_per_inner_pack > 1" class="me-2">
                          Compra: <strong>1 {{ selectedProduct.purchase_unit_name }} = {{ selectedProduct.units_per_inner_pack }} {{ selectedProduct.pack_unit_name }}s</strong>
                        </span>
                        <span>
                          Empaque: <strong>{{ selectedProduct.presentation }} {{ selectedProduct.unit_of_measure }} / {{ selectedProduct.pack_unit_name }}</strong>
                        </span>
                      </div>
                      <div class="d-flex align-center gap-2">
                        <span>Costo empaque: <strong>{{ formatCurrency(selectedProduct.unit_cost) }}</strong></span>
                        <span class="text-disabled">|</span>
                        <span>Costo unitario en receta: <strong class="text-success">{{ formatCurrency(selectedProduct.presentation > 0 ? (selectedProduct.unit_cost / selectedProduct.presentation) : selectedProduct.unit_cost) }}</strong> / {{ selectedProduct.unit_of_measure }}</span>
                      </div>
                    </div>
                  </VCol>
                </VRow>

                <VRow dense align="center" v-if="selectedProduct" class="mt-2">
                  <VCol cols="12" sm="4">
                    <VTextField
                      v-model="ingredientPortion"
                      label="Porción"
                      type="number"
                      step="0.01"
                      :suffix="selectedProduct.unit_of_measure"
                      density="compact"
                      hide-details
                    />
                  </VCol>
                  <VCol cols="12" sm="4">
                    <VTextField
                      :model-value="formatCurrency(calculatedPortionCost)"
                      label="Costo Porción"
                      readonly
                      density="compact"
                      hide-details
                    />
                  </VCol>
                  <VCol cols="12" sm="4" class="text-right">
                    <VBtn color="success" block height="40" class="font-weight-black" @click="addIngredient">
                      <VIcon icon="tabler-plus" class="me-1" />
                      Agregar
                    </VBtn>
                  </VCol>
                </VRow>
              </VCard>

              <!-- Tabla de Receta con opción de Quitar en TPV -->
              <VCard variant="flat" class="border rounded-lg overflow-hidden bg-white flex-grow-1 d-flex flex-column">
                <div class="pa-3 bg-light border-b d-flex align-center justify-space-between">
                  <div class="d-flex align-center gap-2">
                    <h3 class="text-subtitle-2 font-weight-black text-high-emphasis uppercase mb-0">
                      Escandallo de Receta
                    </h3>
                    <VChip size="x-small" color="primary" variant="flat">
                      {{ currentDish.ingredients.length }} insumos
                    </VChip>
                  </div>
                  <span class="text-super-xs text-disabled">
                    Activa <strong>"Quitar en TPV"</strong> si el cliente puede pedir el plato sin él
                  </span>
                </div>

                <VTable density="compact" class="bg-transparent inner-recipe-table">
                  <thead>
                    <tr>
                      <th class="text-super-xs font-weight-black uppercase">Ingrediente</th>
                      <th class="text-super-xs font-weight-black uppercase text-center" style="width: 100px;">Porción</th>
                      <th class="text-super-xs font-weight-black uppercase text-end" style="width: 105px;">Costo</th>
                      <th class="text-super-xs font-weight-black uppercase text-center" style="width: 130px;">
                        Quitar en TPV
                      </th>
                      <th class="text-super-xs font-weight-black uppercase text-center" style="width: 60px;">Acción</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(ing, index) in currentDish.ingredients" :key="index">
                      <td>
                        <span class="text-xs font-weight-bold text-high-emphasis uppercase">{{ cleanIngredientName(ing.name) }}</span>
                      </td>
                      <td class="text-center">
                        <span class="text-xs">{{ ing.portion }} {{ ing.unit_of_measure }}</span>
                      </td>
                      <td class="text-end">
                        <span class="text-xs font-weight-black text-primary">{{ formatCurrency(ing.designated_cost) }}</span>
                      </td>
                      <td class="text-center">
                        <VTooltip text="Permite al cajero/mesonero quitar este ingrediente con un clic en el TPV (ej: Sin Cebolla)" location="top">
                          <template #activator="{ props }">
                            <div v-bind="props" class="d-inline-flex align-center justify-center">
                              <VSwitch
                                v-model="ing.is_removable"
                                color="warning"
                                density="compact"
                                hide-details
                              />
                            </div>
                          </template>
                        </VTooltip>
                      </td>
                      <td class="text-center">
                        <IconBtn color="error" size="x-small" @click="removeIngredient(index)">
                          <VIcon icon="tabler-x" size="16" />
                        </IconBtn>
                      </td>
                    </tr>
                    <tr v-if="currentDish.ingredients.length === 0">
                      <td colspan="5" class="text-center py-8 text-disabled text-xs font-weight-bold uppercase">
                        No has añadido ingredientes a la receta aún
                      </td>
                    </tr>
                  </tbody>
                </VTable>
              </VCard>
            </VCol>
          </VRow>
        </VCardText>

        <VDivider />

        <VCardActions class="pa-4 bg-light">
          <VRow no-gutters class="w-100">
            <VCol cols="12" sm="6" class="pa-1">
              <VBtn color="secondary" variant="outlined" size="large" block height="50" class="font-weight-black rounded-lg uppercase" @click="isEditDialogVisible = false">
                Cancelar
              </VBtn>
            </VCol>
            <VCol cols="12" sm="6" class="pa-1">
              <VBtn color="primary" variant="flat" size="large" block height="50" class="font-weight-black rounded-lg shadow-primary uppercase" :loading="isSaving" @click="handleSaveDish">
                <VIcon icon="tabler-device-floppy" class="me-2" />
                {{ currentDish.id ? 'Guardar Cambios' : 'Crear Plato' }}
              </VBtn>
            </VCol>
          </VRow>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
.inventory-dishes-view {
  min-height: 100vh;
}

.bg-light {
  background-color: #f8fafc !important;
}

.header-gradient {
  background: linear-gradient(135deg, #7A0099 0%, #E20074 100%) !important;
}

.shadow-sm {
  box-shadow: 0 2px 4px rgba(0,0,0,0.05);
}

.shadow-primary {
  box-shadow: 0 4px 14px 0 rgba(var(--v-theme-primary), 0.39) !important;
}

.product-row {
  transition: transform 0.2s, box-shadow 0.2s;
}

.product-row:hover {
  transform: translateY(-2px);
  box-shadow: 0 4px 12px rgba(0,0,0,0.1);
}

.premium-table {
  border-radius: 8px;
  overflow: hidden;
}

.text-super-xs {
  font-size: 0.65rem !important;
  line-height: 1;
}

.text-xs {
  font-size: 0.75rem !important;
}

.product-mobile-card {
  overflow: hidden;
  border-radius: 8px !important;
  background: rgb(var(--v-theme-surface));
}

.truncate-2-lines {
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  line-clamp: 2;
}

.border-dashed-thin {
  border: 1px dashed rgba(var(--v-border-color), 0.3) !important;
}

.bg-var-theme-background {
  background-color: rgba(var(--v-border-color), 0.05);
}

:deep(.v-data-table th) {
  color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)) !important;
  font-size: 0.75rem !important;
  font-weight: 700 !important;
  text-transform: uppercase;
}

.bg-info-light {
  background-color: rgba(var(--v-theme-info), 0.1) !important;
}

.bg-warning-light {
  background-color: rgba(var(--v-theme-warning), 0.1) !important;
}

.bg-error-light {
  background-color: rgba(var(--v-theme-error), 0.1) !important;
}

.premium-table :deep(th) {
  background-color: #f8fafc !important;
  text-transform: uppercase !important;
  font-size: 0.75rem !important;
  font-weight: 700 !important;
  letter-spacing: 0.5px !important;
}

.inner-recipe-table :deep(th) {
  background-color: rgba(var(--v-border-color), 0.04) !important;
  color: rgba(var(--v-theme-on-surface), 0.6) !important;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.08) !important;
}

.text-super-xs {
  font-size: 0.62rem !important;
  line-height: normal;
}
</style>
