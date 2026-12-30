<script setup>
import axios from "@/plugins/axios";
import { toast } from "@/plugins/sweetalert";
import { useBrandingStore } from "@/stores/useBrandingStore";
import { ref, watch } from "vue";

const props = defineProps({
  modelValue: { type: Boolean, required: true },
  selectedProduct: { type: Object, default: null },
});

const emit = defineEmits(["update:modelValue", "merged"]);

const brandingStore = useBrandingStore();

const isModalVisible = ref(false);
const isProductModalVisible = ref(false);
const productToMerge = ref(null);
const inputId = ref("");
const loadingProduct = ref(false);
const isMerging = ref(false);

const laboratories = ref([]);
const origins = ref([]);
const categories = ref([]);
const mergeFormData = ref({});
const selectedProductToKeep = ref("product1");

watch(
  () => props.modelValue,
  (val) => {
    isModalVisible.value = val;
    if (val) {
      inputId.value = "";
    }
  }
);

watch(isModalVisible, (val) => {
  emit("update:modelValue", val);
});

const closeModal = () => {
  isModalVisible.value = false;
  inputId.value = "";
};

const closeProductModal = () => {
  isProductModalVisible.value = false;
  productToMerge.value = null;
  selectedProductToKeep.value = "product1";
  mergeFormData.value = {};
};

const fetchSelectOptions = async () => {
  try {
    const requests = [
      axios.get("/categories").then((res) => {
        categories.value = res.data || [];
      }),
    ];

    if (!brandingStore.isSaasAdmin) {
      requests.push(
        axios.get("/laboratories").then((res) => {
          laboratories.value = res.data || [];
        })
      );
    } else {
      laboratories.value = [];
    }

    if (brandingStore.isPharmacy) {
      requests.push(
        axios.get("/origins").then((res) => {
          origins.value = res.data || [];
        })
      );
    } else {
      origins.value = [];
    }

    await Promise.all(requests);
  } catch (error) {
    console.error("Error al cargar opciones:", error);
  }
};

const handleSubmit = async () => {
  if (!inputId.value) {
    toast.warning("Por favor ingrese un ID");
    return;
  }
  loadingProduct.value = true;
  try {
    const response = await axios.get("/products", {
      params: {
        q: inputId.value,
        itemsPerPage: 100,
        isStrictSearch: false,
      },
    });
    const products = response.data.data || [];
    const foundProduct = products.find(
      (p) => p.id == inputId.value || p.id == Number(inputId.value)
    );
    if (!foundProduct) {
      toast.error("Producto no encontrado");
      return;
    }

    if (categories.value.length === 0) {
      await fetchSelectOptions();
    }

    productToMerge.value = foundProduct;
    selectedProductToKeep.value = "product1";
    mergeFormData.value = JSON.parse(JSON.stringify(props.selectedProduct));

    unifyFields();

    // Normalizar booleanos
    mergeFormData.value.iva = mergeFormData.value.iva ? 1 : 0;
    mergeFormData.value.psychotropic = mergeFormData.value.psychotropic ? 1 : 0;
    mergeFormData.value.is_colombian_origin = mergeFormData.value.is_colombian_origin
      ? 1
      : 0;

    isModalVisible.value = false;
    isProductModalVisible.value = true;
  } catch (error) {
    console.error("Error al buscar producto:", error);
    toast.error("Error al buscar el producto");
  } finally {
    loadingProduct.value = false;
  }
};

const unifyFields = () => {
  const productToDelete =
    selectedProductToKeep.value === "product1"
      ? productToMerge.value
      : props.selectedProduct;

  const isEmpty = (value) => {
    if (value === null || value === undefined) return true;
    if (typeof value === "string") {
      const trimmed = value.trim();
      return (
        trimmed === "" ||
        trimmed.toUpperCase() === "N/A" ||
        trimmed === "null"
      );
    }
    if (typeof value === "number") return value === 0;
    return false;
  };

  const fieldsToUnify = [
    "name",
    "active_ingredient",
    "laboratory_id",
    "origin_id",
    "category_id",
    "barcode",
    "unit_cost",
    "iva",
    "psychotropic",
    "is_colombian_origin",
    "group_id",
  ];

  fieldsToUnify.forEach((field) => {
    const keepValue = mergeFormData.value[field];
    const deleteValue = productToDelete[field];

    if (isEmpty(keepValue) && !isEmpty(deleteValue)) {
      mergeFormData.value[field] = deleteValue;
    }
  });
};

const switchProductToKeep = () => {
  const productToKeep =
    selectedProductToKeep.value === "product1"
      ? props.selectedProduct
      : productToMerge.value;

  mergeFormData.value = JSON.parse(JSON.stringify(productToKeep));
  unifyFields();

  mergeFormData.value.iva = mergeFormData.value.iva ? 1 : 0;
  mergeFormData.value.psychotropic = mergeFormData.value.psychotropic ? 1 : 0;
  mergeFormData.value.is_colombian_origin = mergeFormData.value.is_colombian_origin
    ? 1
    : 0;
};

const handleMerge = async () => {
  if (!props.selectedProduct || !productToMerge.value) return;

  isMerging.value = true;
  try {
    const productToKeepId =
      selectedProductToKeep.value === "product1"
        ? props.selectedProduct.id
        : productToMerge.value.id;

    const updatePayload = new FormData();
    Object.keys(mergeFormData.value).forEach((key) => {
      const value = mergeFormData.value[key];
      if (
        value !== null &&
        value !== undefined &&
        !Array.isArray(value) &&
        typeof value !== "object"
      ) {
        updatePayload.append(key, value);
      }
    });
    updatePayload.append("_method", "PUT");

    await axios.post(`/products/${productToKeepId}`, updatePayload, {
      headers: { "Content-Type": "multipart/form-data" },
    });

    const response = await axios.post("/products/merge", {
      product_id_1: props.selectedProduct.id,
      product_id_2: productToMerge.value.id,
      keep_product_id: productToKeepId,
    });

    if (response.data.success) {
      toast.success(response.data.message || "Fusión exitosa");
      closeProductModal();
      emit("merged");
    }
  } catch (error) {
    console.error("Error al fusionar:", error);
    toast.error(error.response?.data?.message || "Error al fusionar");
  } finally {
    isMerging.value = false;
  }
};
</script>

<template>
  <div>
    <!-- Modal para ingresar ID -->
    <VDialog
      v-model="isModalVisible"
      max-width="550px"
      :fullscreen="$vuetify.display.xs"
    >
      <VCard class="detail-dialog-card rounded-lg border overflow-hidden bg-surface">
        <!-- Cabecera neutra Paso 1 -->
        <div class="px-5 py-3 bg-surface border-b d-flex align-center gap-3">
          <VAvatar
            color="primary"
            variant="tonal"
            size="36"
            rounded="lg"
          >
            <VIcon icon="tabler-git-merge" size="18" />
          </VAvatar>
          <div class="d-flex flex-column min-width-0">
            <h2 class="text-subtitle-1 font-weight-semibold text-high-emphasis mb-0">
              Fusionar producto
            </h2>
            <span class="text-caption text-medium-emphasis">
              Localizar registro para consolidar
            </span>
          </div>
          <VSpacer />
          <VBtn
            icon="tabler-x"
            variant="text"
            color="default"
            size="small"
            class="text-medium-emphasis"
            @click="closeModal"
          />
        </div>

        <VCardText class="pa-5 bg-light">
          <span class="text-caption font-weight-medium text-medium-emphasis mb-2 d-block">
            ID del producto a buscar
          </span>
          <VTextField
            v-model="inputId"
            placeholder="Ej. 123456"
            variant="outlined"
            type="number"
            autofocus
            density="compact"
            hide-details
            class="rounded-lg tabular-input"
            :loading="loadingProduct"
            @keyup.enter="handleSubmit"
          />
        </VCardText>

        <div class="px-5 py-3 bg-surface border-t d-flex justify-end gap-2">
          <VBtn
            variant="outlined"
            color="default"
            height="38"
            class="quiet-btn text-none px-4"
            @click="closeModal"
          >
            Cancelar
          </VBtn>
          <VBtn
            color="primary"
            variant="flat"
            height="38"
            class="font-weight-semibold text-none px-5"
            :loading="loadingProduct"
            @click="handleSubmit"
          >
            Buscar
          </VBtn>
        </div>
      </VCard>
    </VDialog>

    <!-- Modal para comparar y fusionar -->
    <VDialog
      v-model="isProductModalVisible"
      max-width="1200px"
      persistent
      scrollable
      :fullscreen="$vuetify.display.xs"
    >
      <VCard v-if="props.selectedProduct && productToMerge" class="detail-dialog-card rounded-lg border overflow-hidden bg-surface">
        <!-- Cabecera neutra Paso 2 (destructiva/advertencia) -->
        <div class="px-5 py-3 bg-surface border-b d-flex align-center gap-3">
          <VAvatar
            color="warning"
            variant="tonal"
            size="36"
            rounded="lg"
          >
            <VIcon icon="tabler-git-merge" size="18" />
          </VAvatar>
          <div class="d-flex flex-column min-width-0">
            <h2 class="text-subtitle-1 font-weight-semibold text-high-emphasis mb-0">
              Confirmar fusión de productos
            </h2>
            <span class="text-caption text-medium-emphasis">
              El registro no seleccionado se eliminará y su historial se consolidará en el registro base.
            </span>
          </div>
          <VSpacer />
          <VBtn
            icon="tabler-x"
            variant="text"
            color="default"
            size="small"
            class="text-medium-emphasis"
            @click="closeProductModal"
          />
        </div>

        <VCardText class="pa-0 bg-light">
          <VContainer fluid class="pa-6">
            <div class="d-flex flex-column gap-6">
              <!-- Selección de Registro Base -->
              <div class="d-flex flex-column gap-3">
                <div class="d-flex align-center gap-2">
                  <div class="header-indicator primary shadow-sm" />
                  <span class="text-subtitle-2 font-weight-black text-high-emphasis uppercase letter-spacing-1">Seleccionar Registro Base (Cual se Mantiene)</span>
                </div>
                
                <VRow>
                  <VCol cols="12" md="6">
                    <VCard
                      variant="flat"
                      :class="[
                        'rounded-xl border shadow-sm cursor-pointer transition-all',
                        selectedProductToKeep === 'product1' ? 'border-primary border-opacity-100 bg-primary-light elevation-2' : 'bg-surface opacity-60'
                      ]"
                      @click="selectedProductToKeep = 'product1'; switchProductToKeep()"
                    >
                      <div class="pa-4">
                        <div class="d-flex align-center justify-space-between mb-3">
                          <VRadio
                            :model-value="selectedProductToKeep === 'product1'"
                            value="product1"
                            color="primary"
                            label="PRODUCTO ACTUAL"
                            class="font-weight-black uppercase scale-90"
                            @click.stop="selectedProductToKeep = 'product1'; switchProductToKeep()"
                          />
                          <VChip
                            :color="selectedProductToKeep === 'product1' ? 'success' : 'error'"
                            size="x-small"
                            label
                            class="font-weight-black uppercase"
                          >
                            {{ selectedProductToKeep === "product1" ? "SE MANTIENE" : "SE ELIMINA" }}
                          </VChip>
                        </div>
                        <div class="d-flex flex-column gap-1 bg-light pa-3 rounded-lg border-dashed">
                          <div class="d-flex justify-space-between text-xs">
                            <span class="text-disabled font-weight-black uppercase">ID:</span>
                            <span class="font-weight-black text-primary">{{ selectedProduct.id }}</span>
                          </div>
                          <div class="d-flex flex-column text-xs">
                            <span class="text-disabled font-weight-black uppercase">Nombre:</span>
                            <span class="font-weight-black text-high-emphasis uppercase truncate">{{ selectedProduct.name }}</span>
                          </div>
                          <div v-if="brandingStore.isPharmacy" class="d-flex flex-column text-xs">
                            <span class="text-disabled font-weight-black uppercase">P. Activo:</span>
                            <span class="font-weight-black text-medium-emphasis uppercase truncate">{{ selectedProduct.active_ingredient }}</span>
                          </div>
                        </div>
                      </div>
                    </VCard>
                  </VCol>

                  <VCol cols="12" md="6">
                    <VCard
                      variant="flat"
                      :class="[
                        'rounded-xl border shadow-sm cursor-pointer transition-all',
                        selectedProductToKeep === 'product2' ? 'border-primary border-opacity-100 bg-primary-light elevation-2' : 'bg-surface opacity-60'
                      ]"
                      @click="selectedProductToKeep = 'product2'; switchProductToKeep()"
                    >
                      <div class="pa-4">
                        <div class="d-flex align-center justify-space-between mb-3">
                          <VRadio
                            :model-value="selectedProductToKeep === 'product2'"
                            value="product2"
                            color="primary"
                            label="PRODUCTO ENCONTRADO"
                            class="font-weight-black uppercase scale-90"
                            @click.stop="selectedProductToKeep = 'product2'; switchProductToKeep()"
                          />
                          <VChip
                            :color="selectedProductToKeep === 'product2' ? 'success' : 'error'"
                            size="x-small"
                            label
                            class="font-weight-black uppercase"
                          >
                            {{ selectedProductToKeep === "product2" ? "SE MANTIENE" : "SE ELIMINA" }}
                          </VChip>
                        </div>
                        <div class="d-flex flex-column gap-1 bg-light pa-3 rounded-lg border-dashed">
                          <div class="d-flex justify-space-between text-xs">
                            <span class="text-disabled font-weight-black uppercase">ID:</span>
                            <span class="font-weight-black text-primary">{{ productToMerge.id }}</span>
                          </div>
                          <div class="d-flex flex-column text-xs">
                            <span class="text-disabled font-weight-black uppercase">Nombre:</span>
                            <span class="font-weight-black text-high-emphasis uppercase truncate">{{ productToMerge.name }}</span>
                          </div>
                          <div v-if="brandingStore.isPharmacy" class="d-flex flex-column text-xs">
                            <span class="text-disabled font-weight-black uppercase">P. Activo:</span>
                            <span class="font-weight-black text-medium-emphasis uppercase truncate">{{ productToMerge.active_ingredient }}</span>
                          </div>
                        </div>
                      </div>
                    </VCard>
                  </VCol>
                </VRow>
              </div>

              <!-- Datos Finales Consolidados -->
              <div class="d-flex flex-column gap-3">
                <div class="d-flex align-center gap-2">
                  <div class="header-indicator secondary shadow-sm" />
                  <span class="text-subtitle-2 font-weight-black text-high-emphasis uppercase letter-spacing-1">Revisión de Datos Finales</span>
                </div>
                
                <VCard variant="flat" class="pa-5 bg-surface rounded-xl border shadow-sm">
                  <VRow dense>
                    <VCol cols="12" :md="brandingStore.isPharmacy ? 6 : 12">
                      <span class="text-super-xs font-weight-black text-disabled uppercase mb-2 d-block">Nombre Maestro</span>
                      <VTextField v-model="mergeFormData.name" variant="outlined" density="comfortable" class="rounded-lg font-weight-black" hide-details="auto" />
                    </VCol>
                    <VCol v-if="brandingStore.isPharmacy" cols="12" md="6">
                      <span class="text-super-xs font-weight-black text-disabled uppercase mb-2 d-block">Principio Activo</span>
                      <VTextField v-model="mergeFormData.active_ingredient" variant="outlined" density="comfortable" class="rounded-lg font-weight-black" hide-details="auto" />
                    </VCol>
                    <VCol cols="12" md="4">
                      <span class="text-super-xs font-weight-black text-disabled uppercase mb-2 d-block">{{ brandingStore.labels.laboratorySingular }}</span>
                      <VSelect v-model="mergeFormData.laboratory_id" :items="laboratories" item-title="name" item-value="id" variant="outlined" density="comfortable" class="rounded-lg font-weight-black" hide-details="auto" />
                    </VCol>
                    <VCol cols="12" md="4">
                      <span class="text-super-xs font-weight-black text-disabled uppercase mb-2 d-block">Código de Barras</span>
                      <VTextField v-model="mergeFormData.barcode" variant="outlined" density="comfortable" class="rounded-lg font-weight-black" hide-details="auto" />
                    </VCol>
                    <VCol cols="12" md="4">
                      <span class="text-super-xs font-weight-black text-disabled uppercase mb-2 d-block">Configuración</span>
                      <VCard variant="flat" class="pa-2 bg-light rounded-lg border-dashed d-flex flex-wrap align-center gap-2 h-100 min-height-44">
                        <VCheckbox v-model="mergeFormData.iva" :true-value="1" :false-value="0" label="APLICA IVA" class="font-weight-black scale-90" hide-details />
                        <VCheckbox v-if="brandingStore.isPharmacy" v-model="mergeFormData.psychotropic" :true-value="1" :false-value="0" label="PSICOTRÓPICO" class="font-weight-black scale-90" hide-details />
                        <VCheckbox v-if="brandingStore.isPharmacy" v-model="mergeFormData.is_colombian_origin" :true-value="1" :false-value="0" label="ORIGEN COL" class="font-weight-black scale-90" hide-details />
                      </VCard>
                    </VCol>
                  </VRow>
                </VCard>
              </div>
              
              <VAlert
                type="info"
                variant="tonal"
                density="compact"
                icon="tabler-info-circle"
                class="rounded-xl font-weight-bold"
              >
                Al fusionar, el producto que **SE ELIMINA** transferirá todos sus lotes, historiales y movimientos al producto que **SE MANTIENE**. Esta acción no se puede deshacer.
              </VAlert>
            </div>
          </VContainer>
        </VCardText>

        <VCardActions class="pa-4 bg-surface border-t px-6">
          <VRow dense class="w-100 ma-0">
            <VCol cols="6">
              <VBtn
                variant="outlined"
                color="secondary"
                height="44"
                block
                class="font-weight-black rounded-lg text-button uppercase"
                @click="closeProductModal"
              >
                Cancelar
              </VBtn>
            </VCol>
            <VCol cols="6">
              <VBtn
                color="error"
                variant="flat"
                height="40"
                block
                class="font-weight-semibold rounded-lg text-none"
                prepend-icon="tabler-git-merge"
                :loading="isMerging"
                @click="handleMerge"
              >
                Confirmar fusión
              </VBtn>
            </VCol>
          </VRow>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
.bg-light {
  background-color: rgb(var(--v-theme-background)) !important;
}

.quiet-btn {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)) !important;
}

.tabular-input :deep(input) {
  font-variant-numeric: tabular-nums;
}

.bg-primary-light {
  background-color: rgba(var(--v-theme-primary), 0.04) !important;
}

.border-dashed {
  border: 1px dashed rgba(var(--v-border-color), 0.3) !important;
}

.detail-dialog-card {
  border-radius: 12px !important;
}

.header-indicator {
  border-radius: 4px !important;
  block-size: 16px;
  inline-size: 4px;
}

.header-indicator.primary {
  background-color: rgb(var(--v-theme-primary));
}

.header-indicator.secondary {
  background-color: rgb(var(--v-theme-secondary));
}

.text-super-xs {
  font-size: 0.65rem !important;
  line-height: normal;
}

.letter-spacing-1 {
  letter-spacing: 0.05em !important;
}

.leading-none {
  line-height: 1 !important;
}

.border-t {
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.scale-90 {
  transform: scale(0.9);
  transform-origin: left center;
}

.uppercase {
  text-transform: uppercase;
}

.transition-all {
  transition: all 0.2s ease-in-out;
}

.min-height-44 {
  min-height: 44px;
}
</style>
