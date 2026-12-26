<script setup>
import { computed, nextTick, onMounted, ref, watch } from "vue";
import { useBrandingStore } from "@/stores/useBrandingStore";
import BarcodeScannerDialog from "@/components/dialogs/BarcodeScannerDialog.vue";

const props = defineProps({
  modelValue: { type: String, default: "" },
  isSearching: { type: Boolean, default: false },
  lookupStatus: {
    type: String,
    default: "idle", // idle | found_local | found_master | not_found | error
  },
  lookupProduct: { type: Object, default: null },
  errorMessage: { type: String, default: "" },
  xs: { type: Boolean, default: false },
});

const emit = defineEmits([
  "update:modelValue",
  "search",
  "continue-master",
  "continue-new",
  "edit-existing",
  "skip",
  "reset",
]);

const brandingStore = useBrandingStore();
const inputRef = ref(null);
const scannerOpen = ref(false);

const productLabel = computed(() => brandingStore.labels?.productSingular || "Producto");
const cleanBarcode = computed(() => String(props.modelValue || "").trim());
const canSearch = computed(() => cleanBarcode.value.length >= 3 && !props.isSearching);

const focusInput = async () => {
  await nextTick();
  const el = inputRef.value?.$el?.querySelector("input");
  if (el) {
    el.focus();
    el.select();
  }
};

const handleSearch = () => {
  if (!canSearch.value) return;
  emit("search", cleanBarcode.value);
};

const handleCameraScan = (decodedText) => {
  const code = String(decodedText || "").trim();
  if (!code) return;
  emit("update:modelValue", code);
  emit("search", code);
};

const handleReset = () => {
  emit("update:modelValue", "");
  emit("reset");
  focusInput();
};

const handleInputUpdate = (val) => {
  emit("update:modelValue", val ?? "");
  if (props.lookupStatus !== "idle") {
    emit("reset");
  }
};

watch(
  () => props.lookupStatus,
  (status) => {
    if (status === "idle") {
      focusInput();
    }
  }
);

onMounted(() => {
  focusInput();
});
</script>

<template>
  <div :class="[xs ? 'pa-3' : 'pa-6', 'd-flex flex-column align-center justify-center flex-grow-1']">
    <VCard
      variant="flat"
      :class="[xs ? 'pa-4' : 'pa-6', 'bg-surface rounded-xl border w-100']"
      style="max-inline-size: 620px;"
    >
      <div class="d-flex flex-column align-center text-center mb-5">
        <VAvatar
          color="primary"
          variant="tonal"
          :size="xs ? 52 : 60"
          class="mb-3 rounded-xl"
        >
          <VIcon icon="tabler-barcode" :size="xs ? 28 : 32" />
        </VAvatar>
        <h3 class="text-h6 font-weight-black text-high-emphasis mb-1">
          Escanea o ingresa el código de barras
        </h3>
        <p class="text-body-2 text-medium-emphasis mb-0">
          Verificamos primero si el {{ productLabel.toLowerCase() }} ya existe en tu inventario o en el Catálogo Maestro antes de registrarlo.
        </p>
      </div>

      <!-- Entrada de escaneo (lector USB / manual / cámara) -->
      <div class="d-flex flex-column flex-sm-row align-stretch align-sm-start gap-2">
        <VTextField
          ref="inputRef"
          :model-value="props.modelValue"
          label="Código de barras"
          placeholder="Escanea con lector o escribe el código"
          variant="outlined"
          density="comfortable"
          prepend-inner-icon="tabler-scan"
          clearable
          :loading="props.isSearching"
          :disabled="props.isSearching"
          autofocus
          hide-details="auto"
          class="flex-grow-1 rounded-lg font-weight-bold"
          @update:model-value="handleInputUpdate"
          @keydown.enter.prevent="handleSearch"
          @click:clear="handleReset"
        />
        <div class="d-flex gap-2">
          <VBtn
            color="primary"
            variant="flat"
            height="48"
            class="rounded-lg font-weight-bold flex-grow-1 flex-sm-grow-0"
            :loading="props.isSearching"
            :disabled="!canSearch"
            @click="handleSearch"
          >
            <VIcon icon="tabler-search" size="18" class="me-1" />
            Buscar
          </VBtn>
          <VBtn
            color="secondary"
            variant="outlined"
            height="48"
            icon="tabler-camera"
            class="rounded-lg"
            title="Escanear con cámara"
            :disabled="props.isSearching"
            @click="scannerOpen = true"
          />
        </div>
      </div>

      <!-- Estado: Buscando -->
      <div v-if="props.isSearching" class="mt-5">
        <VSkeletonLoader type="list-item-avatar-two-line" class="rounded-lg border" />
      </div>

      <!-- Resultado: Ya existe localmente -->
      <VAlert
        v-else-if="props.lookupStatus === 'found_local' && props.lookupProduct"
        type="warning"
        variant="tonal"
        border="start"
        class="mt-5 rounded-lg"
      >
        <div class="d-flex flex-column gap-2">
          <div class="font-weight-black text-body-1">
            Este {{ productLabel.toLowerCase() }} ya existe en tu inventario
          </div>
          <div class="d-flex align-center gap-3">
            <VAvatar
              v-if="props.lookupProduct.photo_url"
              :image="props.lookupProduct.photo_url"
              size="48"
              rounded="lg"
              class="border bg-surface flex-shrink-0"
            />
            <div class="d-flex flex-column text-body-2">
              <span class="font-weight-bold text-high-emphasis">{{ props.lookupProduct.name }}</span>
              <span class="text-medium-emphasis">
                Código: {{ props.lookupProduct.barcode }}
                <template v-if="props.lookupProduct.laboratory_name">
                  · {{ props.lookupProduct.laboratory_name }}
                </template>
              </span>
              <span v-if="props.lookupProduct.category_name" class="text-caption text-medium-emphasis">
                Categoría: {{ props.lookupProduct.category_name }}
              </span>
            </div>
          </div>
          <div class="d-flex flex-wrap gap-2 mt-2">
            <VBtn
              color="warning"
              variant="flat"
              size="small"
              class="rounded-lg font-weight-bold"
              @click="emit('edit-existing', props.lookupProduct)"
            >
              <VIcon icon="tabler-pencil" size="16" class="me-1" />
              Editar este {{ productLabel.toLowerCase() }}
            </VBtn>
            <VBtn
              color="secondary"
              variant="outlined"
              size="small"
              class="rounded-lg font-weight-bold"
              @click="handleReset"
            >
              Escanear otro código
            </VBtn>
          </div>
        </div>
      </VAlert>

      <!-- Resultado: Encontrado en Catálogo Maestro -->
      <VAlert
        v-else-if="props.lookupStatus === 'found_master' && props.lookupProduct"
        type="success"
        variant="tonal"
        border="start"
        class="mt-5 rounded-lg"
      >
        <div class="d-flex flex-column gap-2">
          <div class="d-flex align-center justify-space-between flex-wrap gap-2">
            <span class="font-weight-black text-body-1">
              Encontrado en el Catálogo Maestro
            </span>
            <VChip size="x-small" color="success" variant="elevated" class="font-weight-bold">
              ID #{{ props.lookupProduct.id }}
            </VChip>
          </div>
          <div class="d-flex align-center gap-3">
            <VAvatar
              v-if="props.lookupProduct.photo_url"
              :image="props.lookupProduct.photo_url"
              size="52"
              rounded="lg"
              class="border bg-surface flex-shrink-0"
            />
            <div class="d-flex flex-column text-body-2">
              <span class="font-weight-bold text-high-emphasis">{{ props.lookupProduct.name }}</span>
              <span v-if="props.lookupProduct.active_ingredient" class="text-medium-emphasis">
                Principio activo: {{ props.lookupProduct.active_ingredient }}
              </span>
              <span class="text-caption text-medium-emphasis">
                <template v-if="props.lookupProduct.laboratory_name">
                  {{ props.lookupProduct.laboratory_name }}
                </template>
                <template v-if="props.lookupProduct.category_name">
                  · {{ props.lookupProduct.category_name }}
                </template>
                <template v-if="props.lookupProduct.presentation">
                  · Pres.: {{ props.lookupProduct.presentation }}
                </template>
              </span>
            </div>
          </div>
          <div class="d-flex flex-wrap gap-2 mt-2">
            <VBtn
              color="primary"
              variant="flat"
              size="small"
              class="rounded-lg font-weight-bold"
              @click="emit('continue-master', props.lookupProduct)"
            >
              <VIcon icon="tabler-check" size="16" class="me-1" />
              Continuar con estos datos
            </VBtn>
            <VBtn
              color="secondary"
              variant="outlined"
              size="small"
              class="rounded-lg font-weight-bold"
              @click="handleReset"
            >
              Escanear otro código
            </VBtn>
          </div>
        </div>
      </VAlert>

      <!-- Resultado: No encontrado ni local ni en Master -->
      <VAlert
        v-else-if="props.lookupStatus === 'not_found'"
        type="info"
        variant="tonal"
        border="start"
        class="mt-5 rounded-lg"
      >
        <div class="d-flex flex-column gap-2">
          <div class="font-weight-black text-body-1">
            No encontrado en tu inventario ni en el Catálogo Maestro
          </div>
          <div class="text-body-2">
            El código <strong>{{ cleanBarcode }}</strong> está disponible para registrar un {{ productLabel.toLowerCase() }} nuevo.
          </div>
          <div class="d-flex flex-wrap gap-2 mt-2">
            <VBtn
              color="primary"
              variant="flat"
              size="small"
              class="rounded-lg font-weight-bold"
              @click="emit('continue-new', cleanBarcode)"
            >
              <VIcon icon="tabler-plus" size="16" class="me-1" />
              Crear {{ productLabel.toLowerCase() }} nuevo
            </VBtn>
            <VBtn
              color="secondary"
              variant="outlined"
              size="small"
              class="rounded-lg font-weight-bold"
              @click="handleReset"
            >
              Escanear otro código
            </VBtn>
          </div>
        </div>
      </VAlert>

      <!-- Resultado: Error de consulta -->
      <VAlert
        v-else-if="props.lookupStatus === 'error'"
        type="error"
        variant="tonal"
        border="start"
        class="mt-5 rounded-lg"
      >
        <div class="d-flex flex-column gap-2">
          <div class="font-weight-bold text-body-2">
            {{ props.errorMessage || "No se pudo consultar el Catálogo Maestro. Intenta nuevamente o continúa manualmente." }}
          </div>
          <div class="d-flex flex-wrap gap-2">
            <VBtn
              color="primary"
              variant="flat"
              size="small"
              class="rounded-lg font-weight-bold"
              @click="handleSearch"
            >
              Reintentar
            </VBtn>
            <VBtn
              color="secondary"
              variant="outlined"
              size="small"
              class="rounded-lg font-weight-bold"
              @click="emit('continue-new', cleanBarcode)"
            >
              Crear manualmente con este código
            </VBtn>
          </div>
        </div>
      </VAlert>

      <VDivider class="my-5" />

      <div class="d-flex align-center justify-space-between flex-wrap gap-2">
        <span class="text-caption text-medium-emphasis">
          Compatible con lector USB (Enter automático) y cámara
        </span>
        <VBtn
          variant="text"
          color="secondary"
          size="small"
          class="font-weight-bold text-none"
          @click="emit('skip')"
        >
          Continuar sin código de barras
        </VBtn>
      </div>
    </VCard>

    <BarcodeScannerDialog
      v-model="scannerOpen"
      @scan="handleCameraScan"
    />
  </div>
</template>
