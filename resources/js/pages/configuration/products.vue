<script setup>
import { ref, computed, onMounted } from 'vue'
import { useAbility } from '@casl/vue'
import axios from '@/plugins/axios'
import { toast } from "@/plugins/sweetalert"
import { useBrandingStore } from "@/stores/useBrandingStore"
import { useVerticalCapabilities } from '@/composables/useVerticalCapabilities'
import ProductSettingsCard from '@/components/configuration/ProductSettingsCard.vue'
import ProductTypesCard from '@/components/configuration/ProductTypesCard.vue'
import ProductFormFieldsCard from '@/components/configuration/ProductFormFieldsCard.vue'

const ability = useAbility()
const brandingStore = useBrandingStore()
const {
  isSettingAllowed,
  isProductTypeAllowed,
  isFormFieldAllowed,
} = useVerticalCapabilities()

// Normaliza tipos de producto habilitados según las capacidades de la vertical activa
const normalizeEnabledProductTypes = (types) => {
  const list = Array.isArray(types) ? types : []
  return list.filter(type => isProductTypeAllowed(type))
}

// Normaliza campos del formulario y garantiza 'name' como campo base obligatorio
const normalizeProductFormFields = (fields) => {
  const list = Array.isArray(fields) ? fields : []
  const filtered = list.filter(field => isFormFieldAllowed(field))
  if (!filtered.includes('name')) {
    return ['name', ...filtered]
  }
  return filtered
}

// Permisos de edición mediante CASL
const canEdit = computed(() => {
  return ability.can('manage', 'admin') || 
         ability.can('manage', 'all') || 
         ability.can('edit', 'Configuration')
})

// Estados reactivos de la UI
const isLoading = ref(true)
const isSaving = ref(false)
const hasError = ref(false)
const errorMessage = ref('')

// Campos de configuración
const enableProductTypes      = ref(true)
const showProductPhotos       = ref(false)
const enabledProductTypes     = ref([])
const enableFavorites         = ref(true)
const enableBulkToggleActive  = ref(true)
const enableEcommerceToggle   = ref(true)
const enableVariations        = ref(true)
const enableMerge             = ref(false)
const enableGroups            = ref(true)
const enableExpirations       = ref(true)
const enableBrandGroups       = ref(false)
const enableDonations         = ref(true)
const enableLocations         = ref(true)
const enableOptimization      = ref(true)
const enableDishes            = ref(true)
const enableReservations      = ref(true)
const enableTables            = ref(false)
const enableKds               = ref(false)
const enableLiveSimulator     = ref(false)
const enableModifiers         = ref(false)
const enableSplitCheck        = ref(false)
const enableTips              = ref(false)
const enableSubRecipes        = ref(false)
const traceabilityMode        = ref('units')
const productFormFields       = ref([])

// Carga inicial optimizada mediante filtro 'only'
const fetchSettings = async () => {
  isLoading.value = true
  hasError.value = false
  errorMessage.value = ''

  const fields = [
    'enable_product_types',
    'show_product_photos',
    'enabled_product_types',
    'enable_favorites',
    'enable_bulk_toggle_active',
    'enable_ecommerce_toggle',
    'enable_variations',
    'enable_merge',
    'enable_groups',
    'enable_expirations',
    'enable_brand_groups',
    'enable_donations',
    'enable_locations',
    'enable_optimization',
    'enable_dishes',
    'enable_tables',
    'enable_kds',
    'enable_live_simulator',
    'enable_modifiers',
    'enable_split_check',
    'enable_tips',
    'enable_sub_recipes',
    'enable_reservations',
    'traceability_mode',
    'product_form_fields'
  ].join(',')

  try {
    const response = await axios.get('/general-settings', {
      params: { only: fields }
    })
    const settings = response.data.data
    if (settings) {
      enableProductTypes.value     = settings.enable_product_types     ?? true
      showProductPhotos.value      = settings.show_product_photos      ?? false
      enabledProductTypes.value    = normalizeEnabledProductTypes(settings.enabled_product_types ?? [])
      enableFavorites.value        = settings.enable_favorites         ?? true
      enableBulkToggleActive.value = settings.enable_bulk_toggle_active ?? true
      enableEcommerceToggle.value  = settings.enable_ecommerce_toggle  ?? true
      enableVariations.value       = settings.enable_variations        ?? true
      enableMerge.value            = settings.enable_merge             ?? false
      enableGroups.value           = settings.enable_groups            ?? true
      enableExpirations.value      = settings.enable_expirations       ?? true
      enableBrandGroups.value      = settings.enable_brand_groups      ?? false
      enableDonations.value        = settings.enable_donations         ?? true
      enableLocations.value        = settings.enable_locations         ?? true
      enableOptimization.value     = settings.enable_optimization      ?? true
      enableDishes.value           = settings.enable_dishes            ?? true
      enableReservations.value     = settings.enable_reservations      ?? true
      enableTables.value           = settings.enable_tables            ?? false
      enableKds.value              = settings.enable_kds               ?? false
      enableLiveSimulator.value    = settings.enable_live_simulator    ?? false
      enableModifiers.value        = settings.enable_modifiers         ?? false
      enableSplitCheck.value       = settings.enable_split_check       ?? false
      enableTips.value             = settings.enable_tips              ?? false
      enableSubRecipes.value       = settings.enable_sub_recipes       ?? false
      traceabilityMode.value       = settings.traceability_mode        ?? 'units'
      productFormFields.value      = normalizeProductFormFields(settings.product_form_fields ?? [])
    }
  } catch (error) {
    console.error("Error cargando configuración de productos:", error)
    hasError.value = true
    errorMessage.value = "No se pudo cargar la configuración de productos. Verifique su conexión e intente de nuevo."
    toast.error("Error al cargar la configuración")
  } finally {
    isLoading.value = false
  }
}

// Control de guardado con debounce
let saveDebounceTimer = null
const updateSettings = () => {
  if (isLoading.value || !canEdit.value) return
  isSaving.value = true
  if (saveDebounceTimer) clearTimeout(saveDebounceTimer)

  saveDebounceTimer = setTimeout(async () => {
    try {
      const normalizedTypes = normalizeEnabledProductTypes(enabledProductTypes.value)
      const normalizedFields = normalizeProductFormFields(productFormFields.value)
      enabledProductTypes.value = normalizedTypes
      productFormFields.value = normalizedFields

      await axios.post('/general-settings', {
        enable_product_types:      enableProductTypes.value,
        show_product_photos:       showProductPhotos.value,
        enabled_product_types:     normalizedTypes,
        enable_favorites:          enableFavorites.value,
        enable_bulk_toggle_active: enableBulkToggleActive.value,
        enable_ecommerce_toggle:   enableEcommerceToggle.value,
        enable_variations:         enableVariations.value,
        enable_merge:              enableMerge.value,
        enable_groups:             enableGroups.value,
        enable_expirations:        enableExpirations.value,
        enable_brand_groups:       enableBrandGroups.value,
        enable_donations:          enableDonations.value,
        enable_locations:          enableLocations.value,
        enable_optimization:       enableOptimization.value,
        enable_dishes:             enableDishes.value,
        enable_tables:             enableTables.value,
        enable_kds:                enableKds.value,
        enable_live_simulator:     enableLiveSimulator.value,
        enable_modifiers:          enableModifiers.value,
        enable_split_check:        enableSplitCheck.value,
        enable_tips:               enableTips.value,
        enable_sub_recipes:        enableSubRecipes.value,
        enable_reservations:       enableReservations.value,
        traceability_mode:         traceabilityMode.value,
        product_form_fields:       normalizedFields,
      })
      await brandingStore.fetchSettings(true)
      toast.success("Configuración de productos actualizada exitosamente")
    } catch (error) {
      console.error("Error al guardar configuración de productos:", error)
      toast.error("Error al actualizar la configuración")
    } finally {
      isSaving.value = false
    }
  }, 350)
}

onMounted(fetchSettings)
</script>

<template>
  <div class="position-relative">
    <!-- Barra de procesamiento superior -->
    <VProgressLinear
      v-if="isSaving"
      color="primary"
      indeterminate
      height="4"
      class="position-absolute top-0 left-0 right-0"
      style="z-index: 99;"
    />

    <!-- Alerta de permisos insuficientes -->
    <VAlert
      v-if="!canEdit"
      type="warning"
      variant="tonal"
      density="comfortable"
      class="mb-6 rounded-lg"
    >
      <template #title> Modo de Solo Lectura </template>
      No dispones de permisos suficientes para modificar las configuraciones de productos en el sistema.
    </VAlert>

    <!-- Banner de Error con Reintento -->
    <VAlert
      v-if="hasError"
      type="error"
      variant="tonal"
      density="comfortable"
      class="mb-6 rounded-lg"
      closable
    >
      <template #title> Error de Carga </template>
      {{ errorMessage }}
      <template #append>
        <VBtn
          color="error"
          variant="text"
          size="small"
          @click="fetchSettings"
        >
          Reintentar
        </VBtn>
      </template>
    </VAlert>

    <!-- Skeletons durante Carga Inicial -->
    <div v-if="isLoading" class="d-flex flex-column gap-6">
      <VCard class="mb-6 rounded-lg border shadow-sm">
        <VCardItem class="py-5">
          <VSkeletonLoader type="article, grid" height="180" />
        </VCardItem>
      </VCard>
      <VCard class="mb-6 rounded-lg border shadow-sm">
        <VCardItem class="py-5">
          <VSkeletonLoader type="article, grid" height="180" />
        </VCardItem>
      </VCard>
    </div>

    <!-- CONTENIDO PRINCIPAL -->
    <div v-else-if="!hasError">
      <!-- Configuración de Características de Productos -->
      <ProductSettingsCard
        v-model:enable-product-types="enableProductTypes"
        v-model:show-product-photos="showProductPhotos"
        v-model:enable-favorites="enableFavorites"
        v-model:enable-bulk-toggle-active="enableBulkToggleActive"
        v-model:enable-ecommerce-toggle="enableEcommerceToggle"
        v-model:enable-variations="enableVariations"
        v-model:enable-merge="enableMerge"
        v-model:enable-groups="enableGroups"
        v-model:enable-expirations="enableExpirations"
        v-model:enable-donations="enableDonations"
        v-model:enable-brand-groups="enableBrandGroups"
        v-model:enable-locations="enableLocations"
        v-model:enable-optimization="enableOptimization"
        v-model:enable-dishes="enableDishes"
        v-model:enable-reservations="enableReservations"
        v-model:enable-tables="enableTables"
        v-model:enable-kds="enableKds"
        v-model:enable-live-simulator="enableLiveSimulator"
        v-model:enable-modifiers="enableModifiers"
        v-model:enable-split-check="enableSplitCheck"
        v-model:enable-tips="enableTips"
        v-model:enable-sub-recipes="enableSubRecipes"
        v-model:traceability-mode="traceabilityMode"
        :is-saving="isSaving"
        :can-edit="canEdit"
        @change="updateSettings"
      />

      <!-- Tipos de Productos Habilitados -->
      <ProductTypesCard
        v-if="enableProductTypes && isSettingAllowed('enable_product_types')"
        v-model:enabled-product-types="enabledProductTypes"
        :is-saving="isSaving"
        :can-edit="canEdit"
        @change="updateSettings"
      />

      <!-- Campos de Formulario de Productos -->
      <ProductFormFieldsCard
        v-model:product-form-fields="productFormFields"
        :is-saving="isSaving"
        :can-edit="canEdit"
        @change="updateSettings"
      />
    </div>
  </div>
</template>
