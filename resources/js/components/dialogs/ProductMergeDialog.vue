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
          <VContainer fluid class="pa-5">
            <div class="d-flex flex-column gap-5">
              <!-- Selección de Registro Base -->
              <div class="d-flex flex-column gap-3">
                <div class="d-flex align-center">
                  <span class="section-heading">Seleccionar registro base (cuál se mantiene)</span>
                </div>

                <VRow dense>
                  <VCol cols="12" md="6">
                    <VCard
                      variant="flat"
                      :class="[
                        'merge-option-card rounded-lg cursor-pointer transition-all h-100 bg-surface',
                        selectedProductToKeep === 'product1' ? 'merge-option-card--selected' : 'merge-option-card--discarded'
                      ]"
                      @click="selectedProductToKeep = 'product1'; switchProductToKeep()"
                    >
                      <div class="pa-4">
                        <div class="d-flex align-center justify-space-between gap-2 mb-3">
                          <VRadio
                            :model-value="selectedProductToKeep === 'product1'"
                            value="product1"
                            color="primary"
                            label="Producto actual"
                            density="compact"
                            hide-details
                            class="font-weight-semibold"
                            @click.stop="selectedProductToKeep = 'product1'; switchProductToKeep()"
                          />
                          <VChip
                            :color="selectedProductToKeep === 'product1' ? 'success' : 'error'"
                            size="x-small"
                            variant="tonal"
                            class="font-weight-semibold"
                          >
                            {{ selectedProductToKeep === "product1" ? "Se mantiene" : "Se elimina" }}
                          </VChip>
                        </div>
                        <div class="d-flex flex-column gap-1.5 pa-3 rounded-lg merge-data-box">
                          <div class="d-flex align-center justify-space-between text-caption">
                            <span class="text-medium-emphasis">ID</span>
                            <span class="id-mono text-medium-emphasis">#{{ selectedProduct.id }}</span>
                          </div>
                          <div class="d-flex flex-column">
                            <span class="text-caption text-medium-emphasis">Nombre</span>
                            <span class="text-body-2 font-weight-semibold text-high-emphasis text-truncate">{{ selectedProduct.name }}</span>
                          </div>
                          <div v-if="brandingStore.isPharmacy" class="d-flex flex-column">
                            <span class="text-caption text-medium-emphasis">Principio activo</span>
                            <span class="text-caption text-medium-emphasis text-truncate">{{ selectedProduct.active_ingredient || '—' }}</span>
                          </div>
                        </div>
                      </div>
                    </VCard>
                  </VCol>

                  <VCol cols="12" md="6">
                    <VCard
                      variant="flat"
                      :class="[
                        'merge-option-card rounded-lg cursor-pointer transition-all h-100 bg-surface',
                        selectedProductToKeep === 'product2' ? 'merge-option-card--selected' : 'merge-option-card--discarded'
                      ]"
                      @click="selectedProductToKeep = 'product2'; switchProductToKeep()"
                    >
                      <div class="pa-4">
                        <div class="d-flex align-center justify-space-between gap-2 mb-3">
                          <VRadio
                            :model-value="selectedProductToKeep === 'product2'"
                            value="product2"
                            color="primary"
                            label="Producto encontrado"
                            density="compact"
                            hide-details
                            class="font-weight-semibold"
                            @click.stop="selectedProductToKeep = 'product2'; switchProductToKeep()"
                          />
                          <VChip
                            :color="selectedProductToKeep === 'product2' ? 'success' : 'error'"
                            size="x-small"
                            variant="tonal"
                            class="font-weight-semibold"
                          >
                            {{ selectedProductToKeep === "product2" ? "Se mantiene" : "Se elimina" }}
                          </VChip>
                        </div>
                        <div class="d-flex flex-column gap-1.5 pa-3 rounded-lg merge-data-box">
                          <div class="d-flex align-center justify-space-between text-caption">
                            <span class="text-medium-emphasis">ID</span>
                            <span class="id-mono text-medium-emphasis">#{{ productToMerge.id }}</span>
                          </div>
                          <div class="d-flex flex-column">
                            <span class="text-caption text-medium-emphasis">Nombre</span>
                            <span class="text-body-2 font-weight-semibold text-high-emphasis text-truncate">{{ productToMerge.name }}</span>
                          </div>
                          <div v-if="brandingStore.isPharmacy" class="d-flex flex-column">
                            <span class="text-caption text-medium-emphasis">Principio activo</span>
                            <span class="text-caption text-medium-emphasis text-truncate">{{ productToMerge.active_ingredient || '—' }}</span>
                          </div>
                        </div>
                      </div>
                    </VCard>
                  </VCol>
                </VRow>
              </div>

              <!-- Datos Finales Consolidados -->
              <div class="d-flex flex-column gap-3">
                <div class="d-flex align-center">
                  <span class="section-heading">Revisión de datos finales</span>
                </div>

                <VCard variant="flat" class="pa-4 bg-surface rounded-lg border">
                  <VRow dense>
                    <VCol cols="12" :md="brandingStore.isPharmacy ? 6 : 12">
                      <VTextField
                        v-model="mergeFormData.name"
                        label="Nombre maestro"
                        variant="outlined"
                        density="comfortable"
                        class="rounded-lg"
                        hide-details="auto"
                      />
                    </VCol>
                    <VCol v-if="brandingStore.isPharmacy" cols="12" md="6">
                      <VTextField
                        v-model="mergeFormData.active_ingredient"
                        label="Principio activo"
                        variant="outlined"
                        density="comfortable"
                        class="rounded-lg"
                        hide-details="auto"
                      />
                    </VCol>
                    <VCol cols="12" md="4">
                      <VSelect
                        v-model="mergeFormData.laboratory_id"
                        :items="laboratories"
                        item-title="name"
                        item-value="id"
                        :label="brandingStore.labels.laboratorySingular"
                        variant="outlined"
                        density="comfortable"
                        class="rounded-lg"
                        hide-details="auto"
                      />
                    </VCol>
                    <VCol cols="12" md="4">
                      <VTextField
                        v-model="mergeFormData.barcode"
                        label="Código de barras"
                        variant="outlined"
                        density="comfortable"
                        class="rounded-lg tabular-input"
                        hide-details="auto"
                      />
                    </VCol>
                    <VCol cols="12" md="4">
                      <div class="pa-2 bg-light rounded-lg border d-flex flex-wrap align-center gap-3 h-100">
                        <VCheckbox v-model="mergeFormData.iva" :true-value="1" :false-value="0" label="Aplica IVA" density="compact" hide-details />
                        <VCheckbox v-if="brandingStore.isPharmacy" v-model="mergeFormData.psychotropic" :true-value="1" :false-value="0" label="Psicotrópico" density="compact" hide-details />
                        <VCheckbox v-if="brandingStore.isPharmacy" v-model="mergeFormData.is_colombian_origin" :true-value="1" :false-value="0" label="Origen COL" density="compact" hide-details />
                      </div>
                    </VCol>
                  </VRow>
                </VCard>
              </div>

              <VAlert
                type="warning"
                variant="tonal"
                density="compact"
                icon="tabler-info-circle"
                class="rounded-lg text-caption"
              >
                Al fusionar, el producto que se elimina transferirá todos sus lotes, historiales y movimientos al producto que se mantiene. Esta acción no se puede deshacer.
              </VAlert>
            </div>
          </VContainer>
        </VCardText>

        <div class="merge-sticky-footer px-5 py-3 bg-surface border-t d-flex align-center justify-end gap-2">
          <VBtn
            variant="outlined"
            color="default"
            height="38"
            class="quiet-btn font-weight-medium rounded-lg text-none px-5"
            @click="closeProductModal"
          >
            Cancelar
          </VBtn>
          <VBtn
            color="error"
            variant="flat"
            height="38"
            class="font-weight-semibold rounded-lg text-none px-5"
            prepend-icon="tabler-git-merge"
            :loading="isMerging"
            @click="handleMerge"
          >
            Confirmar fusión
          </VBtn>
        </div>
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

.section-heading {
  font-size: 0.9375rem;
  font-weight: 600;
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
}

.merge-option-card {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  transition: border-color 0.16s ease, box-shadow 0.16s ease, opacity 0.16s ease;
}

.merge-option-card--selected {
  border: 1.5px solid rgb(var(--v-theme-primary)) !important;
}

.merge-option-card--discarded {
  opacity: 0.78;
}

.merge-data-box {
  background-color: rgba(var(--v-theme-on-surface), 0.03);
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.id-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
  font-variant-numeric: tabular-nums;
}

.merge-sticky-footer {
  position: sticky;
  bottom: 0;
  z-index: 2;
}

.detail-dialog-card {
  border-radius: 12px !important;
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
