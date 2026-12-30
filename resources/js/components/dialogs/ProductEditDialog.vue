<script setup>
import { computed, onBeforeUnmount, ref, watch } from "vue";
import { useDisplay } from "vuetify";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { useProductCatalogStore } from "@/stores/useProductCatalogStore";
import { useProductPermissions } from "@/composables/useProductPermissions";
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import ImageCropperDialog from "@/components/dialogs/ImageCropperDialog.vue";
import ProductEditGeneralTab from "./product-edit/ProductEditGeneralTab.vue";
import ProductEditInventoryTab from "./product-edit/ProductEditInventoryTab.vue";
import ProductEditVariationsTab from "./product-edit/ProductEditVariationsTab.vue";
import ProductEditRelationsTab from "./product-edit/ProductEditRelationsTab.vue";
import ProductCreateLaboratoryDialog from "./product-edit/ProductCreateLaboratoryDialog.vue";
import ProductEcommercePreviewDialog from "./product-edit/ProductEcommercePreviewDialog.vue";
import ProductBarcodeGate from "./product-edit/ProductBarcodeGate.vue";

const { xs, smAndDown } = useDisplay();
const brandingStore = useBrandingStore();
const { canEdit, canEditPrice } = useProductPermissions();

// Ancho adaptativo: compacto en paso de escaneo (560px) y equilibrado en ficha (820px)
const editDrawerWidth = computed(() => {
  if (smAndDown.value) return "100vw";
  if (showBarcodeGate.value) return "560px";
  return "820px";
});

const props = defineProps({
  modelValue: { type: Boolean, required: true },
  product: { type: Object, default: () => ({}) },
  laboratories: { type: Array, default: () => [] },
  origins: { type: Array, default: () => [] },
  categories: { type: Array, default: () => [] },
  suppliers: { type: Array, default: () => [] },
  allProducts: { type: Array, default: () => [] },
  errors: { type: Object, default: () => ({}) },
  isSaving: { type: Boolean, default: false },
  isMaster: { type: Boolean, default: false },
  prefillBarcode: { type: String, default: "" },
  prefillName: { type: String, default: "" },
});

const emit = defineEmits([
  "update:modelValue",
  "save",
  "clearErrors",
  "laboratory-created",
  "edit-existing",
]);

const formData = ref({});
const imageFile = ref(null);
const formErrors = ref({});
const isSubmitting = ref(false);

// --- Cropper de imagen ---
const cropperOpen = ref(false);
const cropperSrc = ref("");
const croppingVariantIndex = ref(null);
const imgPreviewOpen = ref(false);
let skipCropper = false;

watch(imageFile, (file) => {
  if (!file || !(file instanceof File)) return;
  if (skipCropper) {
    skipCropper = false;
    return;
  }
  croppingVariantIndex.value = null;
  const reader = new FileReader();
  reader.onload = (e) => {
    cropperSrc.value = e.target.result;
    cropperOpen.value = true;
  };
  reader.readAsDataURL(file);
});

const openVariantCropper = ({ index, file }) => {
  if (!file || !(file instanceof File)) return;
  croppingVariantIndex.value = index;
  const reader = new FileReader();
  reader.onload = (e) => {
    cropperSrc.value = e.target.result;
    cropperOpen.value = true;
  };
  reader.readAsDataURL(file);
};

const onCropConfirm = (croppedFile) => {
  if (croppingVariantIndex.value !== null) {
    const variant = formData.value?.variants?.[croppingVariantIndex.value];
    if (variant) {
      if (typeof variant.preview_url === "string" && variant.preview_url.startsWith("blob:")) {
        URL.revokeObjectURL(variant.preview_url);
      }
      variant.imageFile = croppedFile;
      variant.preview_url = URL.createObjectURL(croppedFile);
      variant.remove_photo = false;
    }
    croppingVariantIndex.value = null;
    return;
  }

  skipCropper = true;
  imageFile.value = croppedFile;
};

watch(cropperOpen, (open) => {
  if (!open) {
    croppingVariantIndex.value = null;
  }
});

const isLabDialogVisible = ref(false);
const activeTab = ref(0);
const localLaboratories = ref([...props.laboratories]);

watch(
  () => props.laboratories,
  (newVal) => {
    localLaboratories.value = Array.isArray(newVal) ? [...newVal] : [];
  },
  { deep: true, immediate: true }
);

const isPharmacyLayout = computed(() => brandingStore.isPharmacy && !props.isMaster);
const isRestaurantLayout = computed(() => brandingStore.isRestaurant && !props.isMaster);
const isMiniMarketLayout = computed(() => brandingStore.isMiniMarket && !props.isMaster);
const isSportsRentalLayout = computed(() => brandingStore.isSportsRental && !props.isMaster);
const isSaasAdminLayout = computed(() => brandingStore.isSaasAdmin && !props.isMaster);
const isTwoTabLayout = computed(() => isPharmacyLayout.value || isRestaurantLayout.value || isMiniMarketLayout.value || isSportsRentalLayout.value || isSaasAdminLayout.value);
const showVariationsTab = computed(
  () => Boolean(brandingStore.settings?.enable_variations && !props.isMaster)
);
const showInventoryTab = computed(
  () => !props.isMaster && !(isPharmacyLayout.value && isNewProduct.value) && (!isSaasAdminLayout.value || brandingStore.settings?.enable_lots || brandingStore.settings?.enable_stock_control)
);
const showRelationsTab = computed(
  () => !isTwoTabLayout.value || Boolean(isSaasAdminLayout.value && brandingStore.settings?.enable_groups)
);
const visibleTabsCount = computed(
  () => 1 + (showVariationsTab.value ? 1 : 0) + (showInventoryTab.value ? 1 : 0) + (showRelationsTab.value ? 1 : 0)
);

const isNewProduct = computed(() => !formData.value.id);

const fieldToTabMap = computed(() => {
  if (isTwoTabLayout.value) {
    return {
      name: 0,
      photo_url: 0,
      barcode: 0,
      active_ingredient: 0,
      laboratory_id: 0,
      category_id: 0,
      origin_id: 0,
      group_id: 0,
      supplier_id: 0,
      supplier_ids: 0,
      purchase_unit_name: isPharmacyLayout.value ? 1 : 0,
      units_per_inner_pack: isPharmacyLayout.value ? 1 : 0,
      pack_unit_name: 0,
      presentation: 0,
      unit_of_measure: 0,
      description: 0,
      unit_cost: 0,
      purchase_cost: 0,
      sale_price: 0,
      iva: isPharmacyLayout.value ? 1 : 0,
      no_pvp: 1,
      initial_stock: 0,
      stock: 0,
      initial_lot_number: 0,
      initial_expiration_date: 0,
      alternate_barcodes: 0,
      psychotropic: 1,
      requires_cold_chain: 1,
      exclude_from_promotions: 1,
      is_chronic: 1,
      treatment_duration_days: 1,
      is_colombian_origin: 1,
      is_novaventa: 1,
      is_scarce: 1,
      is_unified_group: 1,
      min_stock: 1,
      max_stock: 1,
      reorder_point: 1,
      allow_fractional_sale: 1,
      fraction_unit_name: 1,
      fractions_per_box: 1,
      fraction_sale_price: 1,
      variants: brandingStore.settings?.enable_variations ? 3 : 0,
    };
  }

  return {
    name: 0,
    photo_url: 0,
    barcode: 0,
    active_ingredient: 0,
    laboratory_id: 0,
    category_id: 0,
    origin_id: 0,
    supplier_id: 0,
    purchase_unit_name: 0,
    units_per_inner_pack: 0,
    pack_unit_name: 0,
    presentation: 0,
    unit_of_measure: 0,
    description: 0,
    unit_cost: 1,
    purchase_cost: 1,
    sale_price: 1,
    iva: 1,
    no_pvp: 1,
    initial_stock: 1,
    stock: 1,
    initial_lot_number: 1,
    initial_expiration_date: 1,
    psychotropic: 1,
    requires_cold_chain: 1,
    exclude_from_promotions: 1,
    is_chronic: 1,
    treatment_duration_days: 1,
    is_colombian_origin: 1,
    is_novaventa: 1,
    is_scarce: 1,
    is_unified_group: 1,
    group_id: 2,
    supplier_ids: 2,
    variants: brandingStore.settings?.enable_variations ? 3 : 0,
  };
});

const tabErrorCounts = computed(() => {
  const counts = { 0: 0, 1: 0, 2: 0, 3: 0 };
  const errs = formErrors.value || {};
  Object.keys(errs).forEach((key) => {
    const baseKey = key.split(".")[0];
    const tab = fieldToTabMap.value[baseKey] ?? 0;
    counts[tab] = (counts[tab] || 0) + 1;
  });
  return counts;
});

const assignedGroupName = computed(() => {
  return formData.value.group ? formData.value.group.name : null;
});

// Sincronizar errores y enfocar el primer tab con error
watch(
  () => props.errors,
  (newErrors) => {
    formErrors.value = newErrors || {};
    isSubmitting.value = false;

    const keys = Object.keys(formErrors.value);
    if (keys.length > 0) {
      const firstKey = keys[0].split(".")[0];
      const targetTab = fieldToTabMap.value[firstKey];
      if (targetTab !== undefined) {
        activeTab.value = targetTab;
      }
    }
  },
  { deep: true, immediate: true }
);

watch(
  () => props.isSaving,
  (newSaving) => {
    if (!newSaving) {
      isSubmitting.value = false;
    }
  }
);

const onLaboratoryCreated = (lab) => {
  if (lab && lab.id) {
    const exists = localLaboratories.value.some((l) => l.id === lab.id);
    if (!exists) {
      localLaboratories.value.unshift(lab);
    }
    formData.value.laboratory_id = lab.id;
  }
  emit("laboratory-created", lab);
};

// --- Búsqueda y Auto-completado con Catálogo Maestro ---
const isMasterSearching = ref(false);
const masterFound = ref(false);
const masterFoundProduct = ref(null);
const barcodeGateCompleted = ref(false);
const gateBarcode = ref("");
const gateLookupStatus = ref("idle");
const gateLookupProduct = ref(null);
const gateErrorMessage = ref("");
let barcodeSearchTimer = null;

const showBarcodeGate = computed(
  () => isNewProduct.value && !props.isMaster && !barcodeGateCompleted.value
);

const resetBarcodeGate = () => {
  gateLookupStatus.value = "idle";
  gateLookupProduct.value = null;
  gateErrorMessage.value = "";
};

const normalizeCatalogName = (value) =>
  String(value || "")
    .trim()
    .toLowerCase();

const findCatalogItemId = (items, targetId, targetName) => {
  if (!Array.isArray(items) || items.length === 0) return null;
  if (targetId !== null && targetId !== undefined && targetId !== "") {
    const byId = items.find((item) => Number(item.id) === Number(targetId));
    if (byId) return byId.id;
  }
  const normalized = normalizeCatalogName(targetName);
  if (normalized) {
    const byName = items.find((item) => normalizeCatalogName(item.name) === normalized);
    if (byName) return byName.id;
  }
  return null;
};

const applyMasterProductToForm = (product, scannedBarcode = "") => {
  if (!product) return;

  const finalBarcode = String(scannedBarcode || product.barcode || formData.value.barcode || "").trim();
  if (finalBarcode) {
    formData.value.barcode = finalBarcode;
  }
  if (!formData.value.name || formData.value.name.trim() === "") {
    formData.value.name = product.name || "";
  }
  if (!formData.value.active_ingredient && product.active_ingredient) {
    formData.value.active_ingredient = product.active_ingredient;
  }
  if (!formData.value.presentation && product.presentation) {
    formData.value.presentation = product.presentation;
  }
  if (!formData.value.unit_of_measure && product.unit_of_measure) {
    formData.value.unit_of_measure = product.unit_of_measure;
  }
  if (!formData.value.description && product.description) {
    formData.value.description = product.description;
  }
  if (!formData.value.photo_url && product.photo_url) {
    formData.value.photo_url = product.photo_url;
  }

  const matchedLabId = findCatalogItemId(localLaboratories.value, product.laboratory_id, product.laboratory_name);
  if (!formData.value.laboratory_id && matchedLabId) {
    formData.value.laboratory_id = matchedLabId;
  }

  const matchedCatId = findCatalogItemId(props.categories, product.category_id, product.category_name);
  if (!formData.value.category_id && matchedCatId) {
    formData.value.category_id = matchedCatId;
  }

  const matchedOriginId = findCatalogItemId(props.origins, product.origin_id, product.origin_name);
  if (!formData.value.origin_id && matchedOriginId) {
    formData.value.origin_id = matchedOriginId;
  }

  if (product.psychotropic !== undefined && product.psychotropic !== null) {
    formData.value.psychotropic = product.psychotropic ? 1 : 0;
  }
  if (product.iva !== undefined && product.iva !== null && Number(product.iva) > 0) {
    formData.value.iva = 1;
  }

  formData.value.master_id = product.id;
};

const resetFormData = () => {
  formData.value = {
    name: "",
    description: "",
    active_ingredient: "",
    laboratory_id: null,
    unit_cost: null,
    sale_price: null,
    origin_id: null,
    category_id: null,
    group_id: null,
    group: null,
    barcode: "",
    iva: 0,
    psychotropic: 0,
    is_colombian_origin: 0,
    is_novaventa: 0,
    is_scarce: 0,
    is_unified_group: 0,
    no_pvp: 0,
    is_chronic: 0,
    treatment_duration_days: 30,
    requires_cold_chain: 0,
    exclude_from_promotions: 0,
    min_stock: null,
    max_stock: null,
    reorder_point: null,
    allow_fractional_sale: 0,
    fraction_unit_name: "",
    fractions_per_box: null,
    fraction_sale_price: null,
    alternate_barcodes: [],
    lots: [],
    photo_url: null,
    presentation: null,
    initial_stock: null,
    initial_lot_number: "",
    initial_expiration_date: "",
    unit_of_measure: null,
    purchase_unit_name: "Paquete",
    pack_unit_name: "Paquete",
    units_per_inner_pack: 1,
    purchase_cost: null,
    supplier_ids: [],
    supplier_id: null,
    master_id: null,
    variants: [],
  };
  masterFound.value = false;
  masterFoundProduct.value = null;
  imageFile.value = null;
  formErrors.value = {};
};

const createVariantUid = () => `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`;

// Inicializar formData al cambiar el producto seleccionado
watch(
  () => props.product,
  (newProduct) => {
    if (newProduct && Object.keys(newProduct).length > 0) {
      const clonedProduct = JSON.parse(JSON.stringify(newProduct));
      clonedProduct.iva = clonedProduct.iva ? 1 : 0;
      clonedProduct.psychotropic = clonedProduct.psychotropic ? 1 : 0;
      clonedProduct.is_colombian_origin = clonedProduct.is_colombian_origin ? 1 : 0;
      clonedProduct.is_novaventa = clonedProduct.is_novaventa ? 1 : 0;
      clonedProduct.is_scarce = clonedProduct.is_scarce ? 1 : 0;
      clonedProduct.is_unified_group = clonedProduct.is_unified_group ? 1 : 0;
      clonedProduct.no_pvp = clonedProduct.no_pvp ? 1 : 0;
      clonedProduct.is_chronic = clonedProduct.is_chronic ? 1 : 0;
      clonedProduct.treatment_duration_days = clonedProduct.treatment_duration_days ?? 30;
      clonedProduct.requires_cold_chain = clonedProduct.requires_cold_chain ? 1 : 0;
      clonedProduct.exclude_from_promotions = clonedProduct.exclude_from_promotions ? 1 : 0;
      clonedProduct.allow_fractional_sale = clonedProduct.allow_fractional_sale ? 1 : 0;
      clonedProduct.fraction_unit_name = clonedProduct.fraction_unit_name || "";
      clonedProduct.fractions_per_box = clonedProduct.fractions_per_box ?? null;
      clonedProduct.fraction_sale_price = clonedProduct.fraction_sale_price ?? null;
      clonedProduct.min_stock = clonedProduct.min_stock ?? null;
      clonedProduct.max_stock = clonedProduct.max_stock ?? null;
      clonedProduct.reorder_point = clonedProduct.reorder_point ?? null;
      clonedProduct.alternate_barcodes = Array.isArray(clonedProduct.alternate_barcodes)
        ? clonedProduct.alternate_barcodes.map((b) => ({
            id: b.id || null,
            barcode: b.barcode || "",
            label: b.label || null,
          }))
        : [];
      clonedProduct.initial_lot_number = "";
      clonedProduct.initial_expiration_date = "";
      clonedProduct.purchase_unit_name = clonedProduct.purchase_unit_name || "Paquete";
      clonedProduct.pack_unit_name = clonedProduct.pack_unit_name || "Paquete";
      clonedProduct.units_per_inner_pack = clonedProduct.units_per_inner_pack ? Number(clonedProduct.units_per_inner_pack) : 1;
      clonedProduct.purchase_cost = clonedProduct.purchase_cost !== undefined && clonedProduct.purchase_cost !== null ? Number(clonedProduct.purchase_cost) : null;
      if (Array.isArray(clonedProduct.supplier_ids)) {
        clonedProduct.supplier_ids = clonedProduct.supplier_ids.map((id) => Number(id));
      } else if (Array.isArray(clonedProduct.product_suppliers)) {
        clonedProduct.supplier_ids = clonedProduct.product_suppliers.map((ps) => Number(ps.supplier_id));
      } else {
        clonedProduct.supplier_ids = [];
      }
      clonedProduct.supplier_id = clonedProduct.supplier_id || null;

      if (clonedProduct.variants && Array.isArray(clonedProduct.variants)) {
        clonedProduct.variants = clonedProduct.variants.map((v) => ({
          ...v,
          _uid: v.id || createVariantUid(),
          imageFile: null,
          preview_url: v.photo_url || v.image_url || null,
          remove_photo: false,
        }));
      } else {
        clonedProduct.variants = [];
      }

      formData.value = clonedProduct;
      masterFound.value = false;
      masterFoundProduct.value = null;
      imageFile.value = null;
      formErrors.value = {};
    } else {
      resetFormData();
    }
  },
  { deep: true, immediate: true }
);

const checkBarcodeMasterCatalog = async (barcode, fromGate = false) => {
  const cleanBarcode = String(barcode || "").trim();
  const minLength = fromGate ? 3 : 4;
  if (!cleanBarcode || cleanBarcode.length < minLength) {
    masterFound.value = false;
    masterFoundProduct.value = null;
    if (fromGate) {
      resetBarcodeGate();
    }
    return;
  }

  isMasterSearching.value = true;
  if (fromGate) {
    gateErrorMessage.value = "";
  }

  try {
    const { data } = await axios.get("/catalog/master-lookup", {
      params: { barcode: cleanBarcode },
    });

    if (data?.exists_locally && data?.product) {
      masterFound.value = false;
      masterFoundProduct.value = null;
      formData.value.master_id = null;

      if (fromGate) {
        gateLookupStatus.value = "found_local";
        gateLookupProduct.value = data.product;
      } else {
        toast.warning(`El código ${cleanBarcode} ya está registrado en tu inventario (${data.product.name}).`);
      }
      return;
    }

    if (data?.found_in_master && data?.product) {
      masterFound.value = true;
      masterFoundProduct.value = data.product;

      if (fromGate) {
        gateLookupStatus.value = "found_master";
        gateLookupProduct.value = data.product;
      } else {
        applyMasterProductToForm(data.product, cleanBarcode);
        toast.info(`${brandingStore.labels?.productSingular || "Producto"} homologado encontrado en el Catálogo Maestro (ID #${data.product.id})`);
      }
      return;
    }

    masterFound.value = false;
    masterFoundProduct.value = null;
    formData.value.master_id = null;

    if (fromGate) {
      gateLookupStatus.value = "not_found";
      gateLookupProduct.value = null;
    }
  } catch (error) {
    masterFound.value = false;
    masterFoundProduct.value = null;
    if (fromGate) {
      gateLookupStatus.value = "error";
      gateLookupProduct.value = null;
      gateErrorMessage.value = error?.response?.data?.message || "No se pudo consultar el Catálogo Maestro.";
    }
  } finally {
    isMasterSearching.value = false;
  }
};

const handleGateSearch = (barcode) => {
  gateBarcode.value = String(barcode || "").trim();
  checkBarcodeMasterCatalog(gateBarcode.value, true);
};

const handleGateContinueMaster = (product) => {
  const code = String(gateBarcode.value || product?.barcode || "").trim();
  applyMasterProductToForm(product, code);
  masterFound.value = true;
  masterFoundProduct.value = product;
  barcodeGateCompleted.value = true;
};

const handleGateContinueNew = (barcode) => {
  const code = String(barcode || gateBarcode.value || "").trim();
  if (code) {
    formData.value.barcode = code;
  }
  formData.value.master_id = null;
  masterFound.value = false;
  masterFoundProduct.value = null;
  barcodeGateCompleted.value = true;
};

const handleGateSkip = () => {
  barcodeGateCompleted.value = true;
};

const handleGateEditExisting = (existingProduct) => {
  if (!existingProduct?.id) return;
  emit("edit-existing", existingProduct);
};

const reopenBarcodeGate = () => {
  gateBarcode.value = formData.value.barcode || "";
  resetBarcodeGate();
  barcodeGateCompleted.value = false;
};

watch(
  () => formData.value.barcode,
  (newBarcode) => {
    if (!isNewProduct.value || showBarcodeGate.value) return;
    if (barcodeSearchTimer) clearTimeout(barcodeSearchTimer);
    barcodeSearchTimer = setTimeout(() => {
      checkBarcodeMasterCatalog(newBarcode, false);
    }, 450);
  }
);

const catalogStore = useProductCatalogStore();
const selectedGroup = ref(null);
const groups = computed(() => catalogStore.groups);
const loadingGroups = computed(() => catalogStore.isLoading);

const fetchAllGroups = async () => {
  if (catalogStore.groups.length > 0) {
    return;
  }
  try {
    await catalogStore.fetchCatalogs();
  } catch (error) {
    console.error("Error al cargar grupos:", error);
  }
};

watch(
  () => props.modelValue,
  (newVal) => {
    if (newVal) {
      activeTab.value = 0;
      resetBarcodeGate();
      if (!props.product || Object.keys(props.product).length === 0) {
        resetFormData();
        if (props.isMaster) {
          barcodeGateCompleted.value = true;
          gateBarcode.value = "";
        } else if (props.prefillBarcode) {
          gateBarcode.value = props.prefillBarcode;
          barcodeGateCompleted.value = false;
          checkBarcodeMasterCatalog(props.prefillBarcode, true);
        } else if (props.prefillName) {
          gateBarcode.value = "";
          formData.value.name = props.prefillName;
          barcodeGateCompleted.value = true;
        } else {
          gateBarcode.value = "";
          barcodeGateCompleted.value = false;
        }
      } else {
        barcodeGateCompleted.value = true;
        gateBarcode.value = "";
      }
      fetchAllGroups();
    }
  },
  { immediate: true }
);

function onGroupSelect(group) {
  if (!group) return;
  formData.value.group_id = group.id;
  formData.value.group = group;
  selectedGroup.value = null;
  toast.success(`${brandingStore.labels?.productSingular || "Producto"} asignado al grupo "${group.name}".`);
}

function removeGroup() {
  formData.value.group_id = null;
  formData.value.group = null;
  selectedGroup.value = null;
  toast.success(`${brandingStore.labels?.productSingular || "Producto"} removido del grupo.`);
}

const addVariantRow = () => {
  if (!formData.value.variants) {
    formData.value.variants = [];
  }
  formData.value.variants.push({
    _uid: createVariantUid(),
    attribute_type: "presentation",
    attribute_value: "",
    sku: "",
    barcode: "",
    color_hex: "#E20074",
    price_modifier: 0,
    initial_stock: 0,
    stock: 0,
    is_active: true,
    photo_url: null,
    imageFile: null,
    preview_url: null,
    remove_photo: false,
  });
};

const removeVariantRow = (index) => {
  formData.value.variants.splice(index, 1);
};

const closeDialog = () => {
  emit("update:modelValue", false);
  formErrors.value = {};
  isSubmitting.value = false;
  activeTab.value = 0;
  emit("clearErrors");
};

const submitForm = () => {
  if (props.isSaving || isSubmitting.value || (!canEdit.value && !canEditPrice.value)) {
    return;
  }
  isSubmitting.value = true;

  formErrors.value = {};
  emit("clearErrors");

  const payload = new FormData();
  const financialKeys = new Set(["unit_cost", "sale_price", "purchase_cost", "iva", "no_pvp"]);

  Object.keys(formData.value).forEach((key) => {
    if (key === "unit_cost" || key === "sale_price" || key === "variants" || key === "initial_stock" || key === "stock" || key === "photo_url") {
      return;
    }
    if (!canEditPrice.value && financialKeys.has(key)) {
      return;
    }

    const value = formData.value[key];
    if (value === null) {
      payload.append(key, "");
    } else if (value !== undefined && !Array.isArray(value) && typeof value !== "object") {
      payload.append(key, value);
    }
  });

  if (imageFile.value) {
    payload.append("photo_url", imageFile.value);
  }

  if (
    canEditPrice.value &&
    formData.value.unit_cost !== null &&
    formData.value.unit_cost !== undefined &&
    formData.value.unit_cost !== "" &&
    !isNaN(formData.value.unit_cost)
  ) {
    payload.append("unit_cost", formData.value.unit_cost);
  }

  if (
    canEditPrice.value &&
    formData.value.sale_price !== null &&
    formData.value.sale_price !== undefined &&
    formData.value.sale_price !== "" &&
    !isNaN(formData.value.sale_price)
  ) {
    payload.append("sale_price", formData.value.sale_price);
  }

  const rawStock = formData.value.initial_stock ?? formData.value.stock;
  if (
    isNewProduct.value &&
    rawStock !== null &&
    rawStock !== undefined &&
    rawStock !== "" &&
    !isNaN(rawStock) &&
    Number(rawStock) >= 0
  ) {
    payload.append("initial_stock", Number(rawStock));
  }

  if (Array.isArray(formData.value.supplier_ids)) {
    formData.value.supplier_ids.forEach((id) => {
      payload.append("supplier_ids[]", id);
    });
  }

  if (Array.isArray(formData.value.alternate_barcodes)) {
    const cleanedBarcodes = formData.value.alternate_barcodes
      .map((item) => ({
        barcode: String(item?.barcode || "").trim(),
        label: item?.label ? String(item.label).trim() : null,
      }))
      .filter((item) => item.barcode !== "");
    payload.append("alternate_barcodes", JSON.stringify(cleanedBarcodes));
  }

  if (Array.isArray(formData.value.variants) && formData.value.variants.length > 0) {
    for (const v of formData.value.variants) {
      if (!v.attribute_value || !v.attribute_value.trim()) {
        toast.error("Debe ingresar el valor del atributo para todas las variaciones.");
        isSubmitting.value = false;
        return;
      }
      if (v.color_hex && !/^#[0-9A-Fa-f]{6}$/.test(v.color_hex.trim())) {
        toast.error(`El color "${v.color_hex}" no es un código hexadecimal válido (debe ser formato #RRGGBB).`);
        isSubmitting.value = false;
        return;
      }
    }

    const sanitizedVariants = formData.value.variants.map((v, index) => {
      if (v.imageFile instanceof File) {
        payload.append(`variant_photos_${index}`, v.imageFile);
      }
      return {
        id: v.id || null,
        sku: v.sku || null,
        barcode: v.barcode || null,
        attribute_type: v.attribute_type || "presentation",
        attribute_value: v.attribute_value,
        color_hex: v.color_hex,
        price_modifier: v.price_modifier,
        initial_stock: v.id ? undefined : Math.max(0, Number(v.initial_stock || 0)),
        is_active: v.is_active !== false,
        photo_url: v.photo_url,
        remove_photo: Boolean(v.remove_photo),
      };
    });

    payload.append("variants", JSON.stringify(sanitizedVariants));
  } else if (!isNewProduct.value && Array.isArray(formData.value.variants) && formData.value.variants.length === 0) {
    // Si se eliminaron todas las variantes al editar, enviar array vacío para que el backend elimine las anteriores
    payload.append("variants", JSON.stringify([]));
  }

  emit("save", payload);
};

const localObjectUrl = ref(null);
const imagePreviewUrl = ref(null);

const revokeLocalObjectUrl = () => {
  if (localObjectUrl.value) {
    URL.revokeObjectURL(localObjectUrl.value);
    localObjectUrl.value = null;
  }
};

watch(
  [imageFile, () => formData.value?.photo_url],
  ([newFile, photoUrl]) => {
    revokeLocalObjectUrl();
    if (newFile instanceof File) {
      localObjectUrl.value = URL.createObjectURL(newFile);
      imagePreviewUrl.value = localObjectUrl.value;
    } else {
      imagePreviewUrl.value = photoUrl || null;
    }
  },
  { immediate: true },
);

onBeforeUnmount(() => {
  if (barcodeSearchTimer) {
    clearTimeout(barcodeSearchTimer);
    barcodeSearchTimer = null;
  }
  revokeLocalObjectUrl();
});
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    persistent
    scrollable
    content-class="tova-side-drawer-content"
    :width="editDrawerWidth"
    max-width="100vw"
    transition="slide-x-reverse-transition"
    @update:model-value="(val) => { if (!val) closeDialog() }"
  >
    <VCard
      v-if="formData"
      class="d-flex flex-column h-100 rounded-0 bg-surface"
      elevation="0"
    >
      <!-- Cabecera neutra fija (sticky) -->
      <div class="drawer-sticky-header py-3 px-4 px-sm-5 bg-surface border-b d-flex align-center flex-shrink-0 gap-3">
        <VAvatar
          color="primary"
          variant="tonal"
          :size="xs ? 34 : 38"
          rounded="lg"
          class="flex-shrink-0"
        >
          <VIcon
            :icon="isNewProduct ? 'tabler-plus' : 'tabler-pencil'"
            :size="xs ? 18 : 20"
          />
        </VAvatar>

        <div class="d-flex flex-column min-width-0 flex-grow-1">
          <div class="d-flex align-center flex-wrap gap-2">
            <h2 class="text-subtitle-1 font-weight-semibold text-high-emphasis mb-0 text-truncate">
              {{ isNewProduct ? (props.isMaster ? "Nuevo producto (Master)" : `Nuevo ${brandingStore.labels.productSingular.toLowerCase()}`) : (props.isMaster ? "Editar ficha maestra" : `Editar ${brandingStore.labels.productSingular.toLowerCase()}`) }}
            </h2>
            <VChip
              v-if="assignedGroupName && !xs"
              variant="outlined"
              size="x-small"
              class="font-weight-medium text-medium-emphasis"
            >
              Grupo: {{ assignedGroupName }}
            </VChip>
          </div>
          <span class="text-caption text-medium-emphasis text-truncate">
            <span v-if="!isNewProduct && formData.id" class="barcode-mono me-1">#{{ formData.id }} ·</span>
            {{ props.isMaster ? "Catálogo maestro global" : `${isNewProduct ? "Registro" : "Actualización"} de ficha de ${brandingStore.labels.productSingular.toLowerCase()}` }}
          </span>
        </div>

        <VBtn
          v-if="isNewProduct && !props.isMaster && barcodeGateCompleted && !xs"
          variant="outlined"
          color="default"
          size="small"
          class="quiet-btn text-none flex-shrink-0"
          prepend-icon="tabler-scan"
          @click="reopenBarcodeGate"
        >
          Escanear otro
        </VBtn>

        <VBtn
          icon="tabler-x"
          variant="text"
          color="default"
          size="small"
          class="text-medium-emphasis flex-shrink-0"
          @click="closeDialog"
        />
      </div>

      <div :class="['pa-0 bg-light d-flex flex-column flex-grow-1 overflow-hidden', xs ? 'overflow-y-auto' : 'justify-start']">
        <!-- Paso inicial: escaneo de código de barras antes de abrir el formulario -->
        <ProductBarcodeGate
          v-if="showBarcodeGate"
          v-model="gateBarcode"
          :is-searching="isMasterSearching"
          :lookup-status="gateLookupStatus"
          :lookup-product="gateLookupProduct"
          :error-message="gateErrorMessage"
          :xs="xs"
          @search="handleGateSearch"
          @continue-master="handleGateContinueMaster"
          @continue-new="handleGateContinueNew"
          @edit-existing="handleGateEditExisting"
          @skip="handleGateSkip"
          @reset="resetBarcodeGate"
        />

        <template v-else>
          <!-- Pestañas (ocultas cuando solo existe 1 pestaña visible) -->
          <VTabs
          v-if="visibleTabsCount > 1"
          v-model="activeTab"
          grow
          color="primary"
          class="border-b mb-0 flex-shrink-0"
          :height="xs ? 44 : 48"
        >
          <VTab :value="0" class="text-button font-weight-black">
            <VIcon icon="tabler-info-circle" class="me-2" size="18" />
            {{ isPharmacyLayout ? 'Ficha' : ((isMiniMarketLayout || isSportsRentalLayout || isSaasAdminLayout) ? 'Ficha y Precios' : (isRestaurantLayout ? 'Ficha, Unidades y Costos' : 'General')) }}
            <VBadge
              v-if="tabErrorCounts[0] > 0"
              :content="tabErrorCounts[0]"
              color="error"
              inline
              class="ms-2"
            />
          </VTab>
          <VTab v-if="showVariationsTab" :value="3" class="text-button font-weight-black">
            <VIcon icon="tabler-palette" class="me-2" size="18" />
            Variaciones
            <VBadge
              v-if="tabErrorCounts[3] > 0"
              :content="tabErrorCounts[3]"
              color="error"
              inline
              class="ms-2"
            />
          </VTab>
          <VTab v-if="showInventoryTab" :value="1" class="text-button font-weight-black">
            <VIcon :icon="isTwoTabLayout ? 'tabler-shield-check' : 'tabler-database'" class="me-2" size="18" />
            {{ isPharmacyLayout ? 'Control, Reglas y Lotes' : ((isRestaurantLayout || isMiniMarketLayout) ? 'Control, Umbrales y Lotes' : (isSportsRentalLayout ? 'Control y Reglas' : 'Inventario')) }}
            <VBadge
              v-if="tabErrorCounts[1] > 0"
              :content="tabErrorCounts[1]"
              color="error"
              inline
              class="ms-2"
            />
          </VTab>
          <VTab v-if="showRelationsTab" :value="2" class="text-button font-weight-black">
            <VIcon icon="tabler-hierarchy-2" class="me-2" size="18" />
            Relaciones
            <VBadge
              v-if="tabErrorCounts[2] > 0"
              :content="tabErrorCounts[2]"
              color="error"
              inline
              class="ms-2"
            />
          </VTab>
        </VTabs>

        <VWindow
          v-model="activeTab"
          :class="[xs ? 'pa-3 flex-grow-1 overflow-y-auto' : 'pa-4 pa-sm-5 flex-grow-1 overflow-y-auto', 'product-edit-window']"
          style="min-block-size: 0 !important;"
        >
          <!-- Pestaña General (en Farmacia incluye Grupo y bloque compacto de Precios/Stock) -->
          <VWindowItem :value="0" class="pa-0">
            <div :class="[isRestaurantLayout ? 'gap-3' : 'gap-4', 'd-flex flex-column']">
              <fieldset :disabled="!canEdit" class="border-0 pa-0 ma-0">
                <ProductEditGeneralTab
                  v-model:form-data="formData"
                  :form-errors="formErrors"
                  :laboratories="localLaboratories"
                  :origins="props.origins"
                  :categories="props.categories"
                  :suppliers="props.suppliers"
                  :image-file="imageFile"
                  :image-preview-url="imagePreviewUrl"
                  :is-master-searching="isMasterSearching"
                  :master-found="masterFound"
                  :master-found-product="masterFoundProduct"
                  :show-group-selector="isPharmacyLayout"
                  :groups="groups"
                  :loading-groups="loadingGroups"
                  :selected-group="selectedGroup"
                  :section="isRestaurantLayout ? 'general' : 'all'"
                  :xs="xs"
                  @update:image-file="imageFile = $event"
                  @open-lab-dialog="isLabDialogVisible = true"
                  @open-img-preview="imgPreviewOpen = true"
                  @group-selected="onGroupSelect"
                  @remove-group="removeGroup"
                  @submit="submitForm()"
                />
              </fieldset>

              <!-- En Restaurante: Unidades y Precios/Costos lado a lado en 2 columnas -->
              <VRow v-if="isTwoTabLayout && isRestaurantLayout" dense class="align-stretch">
                <VCol cols="12" md="6">
                  <fieldset :disabled="!canEdit" class="border-0 pa-0 ma-0 h-100">
                    <ProductEditGeneralTab
                      v-model:form-data="formData"
                      :form-errors="formErrors"
                      :laboratories="localLaboratories"
                      :origins="props.origins"
                      :categories="props.categories"
                      :suppliers="props.suppliers"
                      :image-file="imageFile"
                      :image-preview-url="imagePreviewUrl"
                      :is-master-searching="isMasterSearching"
                      :master-found="masterFound"
                      :master-found-product="masterFoundProduct"
                      :show-group-selector="false"
                      :groups="groups"
                      :loading-groups="loadingGroups"
                      :selected-group="selectedGroup"
                      section="units"
                      :xs="xs"
                      @submit="submitForm()"
                    />
                  </fieldset>
                </VCol>
                <VCol cols="12" md="6">
                  <ProductEditInventoryTab
                    :form-data="formData"
                    :form-errors="formErrors"
                    :is-new-product="isNewProduct"
                    :show-switches="false"
                    :show-pricing-and-stock="true"
                    :show-lots="false"
                    :compact-pricing="true"
                    :xs="xs"
                  />
                </VCol>
              </VRow>

              <ProductEditInventoryTab
                v-else-if="isTwoTabLayout && !isPharmacyLayout"
                :form-data="formData"
                :form-errors="formErrors"
                :is-new-product="isNewProduct"
                :show-switches="false"
                :show-pricing-and-stock="true"
                :show-lots="false"
                :compact-pricing="true"
                :xs="xs"
              />
            </div>
          </VWindowItem>

          <!-- Pestaña Inventario / Control, Reglas y Lotes -->
          <VWindowItem v-if="!props.isMaster && !(isPharmacyLayout && isNewProduct) && (!isSaasAdminLayout || brandingStore.settings?.enable_lots || brandingStore.settings?.enable_stock_control)" :value="1" class="pa-2 pt-0">
            <div class="d-flex flex-column gap-4">
              <ProductEditInventoryTab
                :form-data="formData"
                :form-errors="formErrors"
                :is-new-product="isNewProduct"
                :show-switches="true"
                :show-pricing-and-stock="!isTwoTabLayout"
                :show-lots="brandingStore.settings?.enable_lots !== false"
                :compact-pricing="isTwoTabLayout && !isPharmacyLayout"
                :xs="xs"
              />

              <fieldset v-if="isPharmacyLayout" :disabled="!canEdit" class="border-0 pa-0 ma-0">
                <ProductEditRelationsTab
                  :form-data="formData"
                  :groups="groups"
                  :suppliers="props.suppliers"
                  :is-open="props.modelValue"
                  :loading-groups="loadingGroups"
                  :selected-group="selectedGroup"
                  :show-group-selector="false"
                  :show-suppliers="false"
                  :show-related-products="true"
                  :xs="xs"
                  @group-selected="onGroupSelect"
                  @remove-group="removeGroup"
                />
              </fieldset>
            </div>
          </VWindowItem>

          <!-- Pestaña Variaciones Desacoplada -->
          <VWindowItem v-if="brandingStore.settings?.enable_variations && !props.isMaster" :value="3" class="pa-2 pt-0">
            <fieldset :disabled="!canEdit" class="border-0 pa-0 ma-0">
              <ProductEditVariationsTab
                :form-data="formData"
                :xs="xs"
                @add-variant="addVariantRow"
                @remove-variant="removeVariantRow"
                @crop-variant-photo="openVariantCropper"
              />
            </fieldset>
          </VWindowItem>

          <!-- Pestaña Relaciones Desacoplada (otras verticales, SaaS con grupos y Master) -->
          <VWindowItem v-if="!isTwoTabLayout || (isSaasAdminLayout && brandingStore.settings?.enable_groups)" :value="2" class="pa-2 pt-0">
            <fieldset :disabled="!canEdit" class="border-0 pa-0 ma-0">
              <ProductEditRelationsTab
                :form-data="formData"
                :groups="groups"
                :suppliers="props.suppliers"
                :is-open="props.modelValue"
                :loading-groups="loadingGroups"
                :selected-group="selectedGroup"
                :xs="xs"
                @group-selected="onGroupSelect"
                @remove-group="removeGroup"
              />
              </fieldset>
            </VWindowItem>
          </VWindow>
        </template>
      </div>

      <!-- Footer de acciones fijo (sticky) -->
      <div class="py-3 px-4 px-sm-5 bg-surface border-t d-flex align-center justify-end gap-2 flex-shrink-0">
        <VBtn
          color="default"
          variant="outlined"
          height="40"
          class="quiet-btn font-weight-medium text-none px-5"
          @click="closeDialog"
        >
          Cancelar
        </VBtn>
        <VBtn
          v-if="!showBarcodeGate"
          color="primary"
          variant="flat"
          height="40"
          class="font-weight-semibold text-none px-5"
          :prepend-icon="isNewProduct ? 'tabler-check' : 'tabler-device-floppy'"
          :loading="props.isSaving || isSubmitting"
          :disabled="props.isSaving || isSubmitting || (!canEdit && !canEditPrice)"
          @click="submitForm()"
        >
          {{ isNewProduct ? "Guardar producto" : "Guardar cambios" }}
        </VBtn>
      </div>
    </VCard>
  </VDialog>

  <!-- Diálogo Desacoplado para crear Laboratorio / Marca -->
  <ProductCreateLaboratoryDialog
    v-model="isLabDialogVisible"
    @created="onLaboratoryCreated"
  />

  <!-- Diálogo Desacoplado de Preview ecommerce de imagen -->
  <ProductEcommercePreviewDialog
    v-model="imgPreviewOpen"
    :image-preview-url="imagePreviewUrl"
  />

  <!-- Editor de recorte de imagen -->
  <ImageCropperDialog
    v-model="cropperOpen"
    :image-source="cropperSrc"
    @confirm="onCropConfirm"
  />
</template>

<style scoped>
.drawer-sticky-header {
  position: sticky;
  top: 0;
  z-index: 2;
}

.bg-light {
  background-color: rgb(var(--v-theme-background)) !important;
}

.quiet-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)) !important;
}

.barcode-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-variant-numeric: tabular-nums;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.product-edit-window {
  display: block;
  flex-grow: 1;
}

.product-edit-window :deep(.v-window__container) {
  block-size: auto !important;
  min-block-size: auto !important;
  display: block !important;
}

.product-edit-window :deep(.v-window-item) {
  block-size: auto !important;
  min-block-size: auto !important;
  margin-block-start: 0 !important;
  padding-block-start: 0 !important;
}

@media (max-width: 600px) {
  .product-edit-window :deep(.v-window__container) {
    max-block-size: none !important;
    overflow-y: visible !important;
  }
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

.v-overlay__content.tova-side-drawer-content input[type="number"] {
  font-variant-numeric: tabular-nums;
}
</style>
