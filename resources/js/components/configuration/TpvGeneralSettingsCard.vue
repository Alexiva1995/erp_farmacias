<script setup>
import { computed } from 'vue'

const props = defineProps({
  tpvMode: {
    type: String,
    default: 'complete'
  },
  tpvSalesFlow: {
    type: String,
    default: 'classic'
  },
  tpvStyle: {
    type: String,
    default: 'pharmacy'
  },
  enableFlashCheckout: {
    type: Boolean,
    default: false
  },
  enableZoom: {
    type: Boolean,
    default: false
  },
  tpvRateType: {
    type: String,
    default: 'bcv'
  },
  defaultCurrency: {
    type: String,
    default: 'USD'
  },
  enableQuotations: {
    type: Boolean,
    default: true
  },
  quotationStyle: {
    type: String,
    default: 'pharmacy'
  },
  roundUsdUp: {
    type: Boolean,
    default: false
  },
  enableCustomChangeCurrency: {
    type: Boolean,
    default: false
  },
  enableManualChangeEntry: {
    type: Boolean,
    default: false
  },
  tpvOptionalClientContact: {
    type: Boolean,
    default: false
  },
  canEdit: {
    type: Boolean,
    default: true
  },
  isSaving: {
    type: Boolean,
    default: false
  }
})

const emit = defineEmits([
  'update:tpvMode',
  'update:tpvSalesFlow',
  'update:tpvStyle',
  'update:enableFlashCheckout',
  'update:enableZoom',
  'update:tpvRateType',
  'update:defaultCurrency',
  'update:enableQuotations',
  'update:quotationStyle',
  'update:roundUsdUp',
  'update:enableCustomChangeCurrency',
  'update:enableManualChangeEntry',
  'update:tpvOptionalClientContact'
])

const isCompleteMode = computed({
  get: () => props.tpvMode === 'complete',
  set: (val) => emit('update:tpvMode', val ? 'complete' : 'simple')
})

const currentSalesFlow = computed({
  get: () => props.tpvSalesFlow || 'classic',
  set: (val) => emit('update:tpvSalesFlow', val)
})

const salesFlowOptions = [
  { title: 'Clásico (Directo en caja)', value: 'classic' },
  { title: 'Precotización → Caja', value: 'pre_quotation' },
  { title: 'Híbrido (Ambos modos)', value: 'hybrid' }
]

const currentStyle = computed({
  get: () => props.tpvStyle,
  set: (val) => emit('update:tpvStyle', val)
})

const currentRateType = computed({
  get: () => props.tpvRateType,
  set: (val) => emit('update:tpvRateType', val)
})

const currentCurrency = computed({
  get: () => props.defaultCurrency,
  set: (val) => emit('update:defaultCurrency', val)
})

const currentQuotationStyle = computed({
  get: () => props.quotationStyle,
  set: (val) => emit('update:quotationStyle', val)
})

const isFlashCheckout = computed({
  get: () => props.enableFlashCheckout,
  set: (val) => emit('update:enableFlashCheckout', val)
})

const isZoomEnabled = computed({
  get: () => props.enableZoom,
  set: (val) => emit('update:enableZoom', val)
})

const isQuotations = computed({
  get: () => props.enableQuotations,
  set: (val) => emit('update:enableQuotations', val)
})

const isRoundUsdUp = computed({
  get: () => props.roundUsdUp,
  set: (val) => emit('update:roundUsdUp', val)
})

const isCustomChangeCurrency = computed({
  get: () => props.enableCustomChangeCurrency,
  set: (val) => emit('update:enableCustomChangeCurrency', val)
})

const isManualChangeEntry = computed({
  get: () => props.enableManualChangeEntry,
  set: (val) => emit('update:enableManualChangeEntry', val)
})

const isOptionalClientContact = computed({
  get: () => props.tpvOptionalClientContact,
  set: (val) => emit('update:tpvOptionalClientContact', val)
})

const styleOptions = [
  { title: 'Farmacia (Catálogo y Lotes)', value: 'pharmacy' },
  { title: 'Restaurante / Minimarket', value: 'restaurant' },
  { title: 'Alquiler Deportivo', value: 'sports_rental' }
]

const rateOptions = [
  { title: 'Tasa BCV Oficial', value: 'bcv' },
  { title: 'Tasa EUR', value: 'eur' },
  { title: 'Tasa Binance P2P', value: 'binance' }
]

const currencyOptions = [
  { title: 'Dólares (USD)', value: 'USD' },
  { title: 'Bolívares (BS)', value: 'BS' },
  { title: 'Pesos Colombianos (COP)', value: 'COP' }
]

const quotationStyleOptions = [
  { title: 'Estilo Farmacéutico', value: 'pharmacy' },
  { title: 'Estilo Restaurante / Carta', value: 'restaurant' },
  { title: 'Estilo Estético / Cosmético', value: 'cosmetic' }
]
</script>

<template>
  <VCard class="mb-6 rounded-lg border shadow-sm">
    <VCardItem class="px-6 py-5">
      <!-- Encabezado Principal Estandarizado -->
      <div class="d-flex align-center gap-3 mb-2">
        <VAvatar color="primary" variant="tonal" size="36" class="rounded-lg">
          <VIcon icon="tabler-cash-register" size="22" />
        </VAvatar>
        <div>
          <VCardTitle class="text-h6 font-weight-bold mb-0">
            Parámetros Operativos del TPV
          </VCardTitle>
          <VCardSubtitle class="text-body-2 text-medium-emphasis">
            Define la interfaz visual, el tipo de flujo de caja y los criterios de conversión monetaria.
          </VCardSubtitle>
        </div>
      </div>

      <VDivider class="my-4" />

      <VRow>
        <!-- Modalidad del TPV -->
        <VCol cols="12" sm="6" md="4">
          <VCard
            variant="outlined"
            class="rounded-lg h-100 pa-4 d-flex flex-column justify-space-between"
            :class="isCompleteMode ? 'border-primary bg-var-theme-background' : 'opacity-90'"
          >
            <div>
              <div class="d-flex align-center justify-space-between mb-3">
                <div class="d-flex align-center gap-2">
                  <VAvatar
                    :color="isCompleteMode ? 'primary' : 'secondary'"
                    variant="tonal"
                    size="36"
                    class="rounded-lg"
                  >
                    <VIcon icon="tabler-arrows-right-left" size="20" />
                  </VAvatar>
                  <div>
                    <span class="text-subtitle-2 font-weight-bold d-block">Modalidad TPV</span>
                    <VChip
                      :color="isCompleteMode ? 'primary' : 'secondary'"
                      size="x-small"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ isCompleteMode ? 'Modo Completo' : 'Modo Simple' }}
                    </VChip>
                  </div>
                </div>
                <VSwitch
                  v-model="isCompleteMode"
                  color="primary"
                  density="comfortable"
                  hide-details="auto"
                  :disabled="!canEdit || isSaving"
                />
              </div>
              <p class="text-caption text-medium-emphasis mb-0">
                <strong>Modo completo:</strong> Exige selección de cliente y asignación de lotes.<br>
                <strong>Modo simple:</strong> Venta rápida directa en mostrador.
              </p>
            </div>
          </VCard>
        </VCol>

        <!-- Estilo Visual de TPV -->
        <VCol cols="12" sm="6" md="4">
          <VCard
            variant="outlined"
            class="rounded-lg h-100 pa-4 d-flex flex-column justify-space-between border-primary bg-var-theme-background"
          >
            <div>
              <div class="d-flex align-center gap-2 mb-3">
                <VAvatar color="primary" variant="tonal" size="36" class="rounded-lg">
                  <VIcon icon="tabler-layout-grid" size="20" />
                </VAvatar>
                <div>
                  <span class="text-subtitle-2 font-weight-bold d-block">Estilo de Interfaz</span>
                  <span class="text-caption text-medium-emphasis">Experiencia visual adaptada</span>
                </div>
              </div>
              <p class="text-caption text-medium-emphasis mb-3">
                Distribución de catálogo y paneles según el tipo de comercio.
              </p>
            </div>
            <VSelect
              v-model="currentStyle"
              :items="styleOptions"
              item-title="title"
              item-value="value"
              variant="outlined"
              density="comfortable"
              hide-details="auto"
              :disabled="!canEdit || isSaving"
            />
          </VCard>
        </VCol>

        <!-- Cobro Rápido (Flash Checkout) -->
        <VCol cols="12" sm="6" md="4">
          <VCard
            variant="outlined"
            class="rounded-lg h-100 pa-4 d-flex flex-column justify-space-between"
            :class="isFlashCheckout ? 'border-primary bg-var-theme-background' : 'opacity-90'"
          >
            <div>
              <div class="d-flex align-center justify-space-between mb-3">
                <div class="d-flex align-center gap-2">
                  <VAvatar
                    :color="isFlashCheckout ? 'primary' : 'secondary'"
                    variant="tonal"
                    size="36"
                    class="rounded-lg"
                  >
                    <VIcon icon="tabler-bolt" size="20" />
                  </VAvatar>
                  <div>
                    <span class="text-subtitle-2 font-weight-bold d-block">Cobro Rápido (Flash)</span>
                    <VChip
                      :color="isFlashCheckout ? 'success' : 'secondary'"
                      size="x-small"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ isFlashCheckout ? 'Habilitado' : 'Deshabilitado' }}
                    </VChip>
                  </div>
                </div>
                <VSwitch
                  v-model="isFlashCheckout"
                  color="primary"
                  density="comfortable"
                  hide-details="auto"
                  :disabled="!canEdit || isSaving"
                />
              </div>
              <p class="text-caption text-medium-emphasis mb-0">
                Procesamiento instantáneo en un clic con cliente genérico para cobros en efectivo exacto.
              </p>
            </div>
          </VCard>
        </VCol>

        <!-- Módulo de Envíos y Facturación Zoom -->
        <VCol cols="12" sm="6" md="4">
          <VCard
            variant="outlined"
            class="rounded-lg h-100 pa-4 d-flex flex-column justify-space-between"
            :class="isZoomEnabled ? 'border-primary bg-var-theme-background' : 'opacity-90'"
          >
            <div>
              <div class="d-flex align-center justify-space-between mb-3">
                <div class="d-flex align-center gap-2">
                  <VAvatar
                    :color="isZoomEnabled ? 'primary' : 'secondary'"
                    variant="tonal"
                    size="36"
                    class="rounded-lg"
                  >
                    <VIcon icon="tabler-truck-delivery" size="20" />
                  </VAvatar>
                  <div>
                    <span class="text-subtitle-2 font-weight-bold d-block">Módulo Zoom</span>
                    <VChip
                      :color="isZoomEnabled ? 'success' : 'secondary'"
                      size="x-small"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ isZoomEnabled ? 'Habilitado' : 'Deshabilitado' }}
                    </VChip>
                  </div>
                </div>
                <VSwitch
                  v-model="isZoomEnabled"
                  color="primary"
                  density="comfortable"
                  hide-details="auto"
                  :disabled="!canEdit || isSaving"
                />
              </div>
              <p class="text-caption text-medium-emphasis mb-0">
                Habilita en el TPV la sección para facturar envíos y encomiendas Zoom con cálculo automático de IVA (16%).
              </p>
            </div>
          </VCard>
        </VCol>

        <!-- Tasa de Cambio TPV a Bs -->
        <VCol cols="12" sm="6" md="4">
          <VCard
            variant="outlined"
            class="rounded-lg h-100 pa-4 d-flex flex-column justify-space-between border-primary bg-var-theme-background"
          >
            <div>
              <div class="d-flex align-center gap-2 mb-3">
                <VAvatar color="primary" variant="tonal" size="36" class="rounded-lg">
                  <VIcon icon="tabler-currency-dollar-singapore" size="20" />
                </VAvatar>
                <div>
                  <span class="text-subtitle-2 font-weight-bold d-block">Tasa de Conversión</span>
                  <span class="text-caption text-medium-emphasis">Fuente de tasa a Bolívares</span>
                </div>
              </div>
              <p class="text-caption text-medium-emphasis mb-3">
                Referencia cambiaria para el cálculo del total en Bs al procesar la venta.
              </p>
            </div>
            <VSelect
              v-model="currentRateType"
              :items="rateOptions"
              item-title="title"
              item-value="value"
              variant="outlined"
              density="comfortable"
              hide-details="auto"
              :disabled="!canEdit || isSaving"
            />
          </VCard>
        </VCol>

        <!-- Moneda por Defecto -->
        <VCol cols="12" sm="6" md="4">
          <VCard
            variant="outlined"
            class="rounded-lg h-100 pa-4 d-flex flex-column justify-space-between border-primary bg-var-theme-background"
          >
            <div>
              <div class="d-flex align-center gap-2 mb-3">
                <VAvatar color="primary" variant="tonal" size="36" class="rounded-lg">
                  <VIcon icon="tabler-coins" size="20" />
                </VAvatar>
                <div>
                  <span class="text-subtitle-2 font-weight-bold d-block">Moneda Principal</span>
                  <span class="text-caption text-medium-emphasis">Moneda base en el terminal</span>
                </div>
              </div>
              <p class="text-caption text-medium-emphasis mb-3">
                Moneda inicial con la que se cargarán los montos de cobro por defecto.
              </p>
            </div>
            <VSelect
              v-model="currentCurrency"
              :items="currencyOptions"
              item-title="title"
              item-value="value"
              variant="outlined"
              density="comfortable"
              hide-details="auto"
              :disabled="!canEdit || isSaving"
            />
          </VCard>
        </VCol>

        <!-- Redondeo USD -->
        <VCol cols="12" sm="6" md="4">
          <VCard
            variant="outlined"
            class="rounded-lg h-100 pa-4 d-flex flex-column justify-space-between"
            :class="isRoundUsdUp ? 'border-primary bg-var-theme-background' : 'opacity-90'"
          >
            <div>
              <div class="d-flex align-center justify-space-between mb-3">
                <div class="d-flex align-center gap-2">
                  <VAvatar
                    :color="isRoundUsdUp ? 'primary' : 'secondary'"
                    variant="tonal"
                    size="36"
                    class="rounded-lg"
                  >
                    <VIcon icon="tabler-math-symbols" size="20" />
                  </VAvatar>
                  <div>
                    <span class="text-subtitle-2 font-weight-bold d-block">Redondeo en USD</span>
                    <VChip
                      :color="isRoundUsdUp ? 'success' : 'secondary'"
                      size="x-small"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ isRoundUsdUp ? 'Entero Superior (Ceil)' : 'Valor Exacto' }}
                    </VChip>
                  </div>
                </div>
                <VSwitch
                  v-model="isRoundUsdUp"
                  color="primary"
                  density="comfortable"
                  hide-details="auto"
                  :disabled="!canEdit || isSaving"
                />
              </div>
              <p class="text-caption text-medium-emphasis mb-0">
                Ajusta el precio de los artículos en USD hacia el número entero superior para facilitar vuelto.
              </p>
            </div>
          </VCard>
        </VCol>

        <!-- Gestión de Vueltos Multimoneda (USD / COP / BS / Mixto) -->
        <VCol cols="12" sm="6" md="4">
          <VCard
            variant="outlined"
            class="rounded-lg h-100 pa-4 d-flex flex-column justify-space-between"
            :class="isCustomChangeCurrency ? 'border-primary bg-var-theme-background' : 'opacity-90'"
          >
            <div>
              <div class="d-flex align-center justify-space-between mb-3">
                <div class="d-flex align-center gap-2">
                  <VAvatar
                    :color="isCustomChangeCurrency ? 'primary' : 'secondary'"
                    variant="tonal"
                    size="36"
                    class="rounded-lg"
                  >
                    <VIcon icon="tabler-arrows-exchange" size="20" />
                  </VAvatar>
                  <div>
                    <span class="text-subtitle-2 font-weight-bold d-block">Vueltos Multimoneda</span>
                    <VChip
                      :color="isCustomChangeCurrency ? 'success' : 'secondary'"
                      size="x-small"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ isCustomChangeCurrency ? 'USD / COP / BS / Mixto' : 'Estándar (COP)' }}
                    </VChip>
                  </div>
                </div>
                <VSwitch
                  v-model="isCustomChangeCurrency"
                  color="primary"
                  density="comfortable"
                  hide-details="auto"
                  :disabled="!canEdit || isSaving"
                />
              </div>
              <p class="text-caption text-medium-emphasis mb-0">
                Permite al cajero seleccionar la moneda del vuelto (COP, BS efectivo, USD o Mixto) e indicar los dólares entregados.
              </p>
            </div>
          </VCard>
        </VCol>

        <!-- Vuelto Manual / Combinado por Falta de Sencillo -->
        <VCol cols="12" sm="6" md="4">
          <VCard
            variant="outlined"
            class="rounded-lg h-100 pa-4 d-flex flex-column justify-space-between"
            :class="isManualChangeEntry ? 'border-primary bg-var-theme-background' : 'opacity-90'"
          >
            <div>
              <div class="d-flex align-center justify-space-between mb-3">
                <div class="d-flex align-center gap-2">
                  <VAvatar
                    :color="isManualChangeEntry ? 'primary' : 'secondary'"
                    variant="tonal"
                    size="36"
                    class="rounded-lg"
                  >
                    <VIcon icon="tabler-coin-off" size="20" />
                  </VAvatar>
                  <div>
                    <span class="text-subtitle-2 font-weight-bold d-block">Vuelto Manual (Sencillo)</span>
                    <VChip
                      :color="isManualChangeEntry ? 'success' : 'secondary'"
                      size="x-small"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ isManualChangeEntry ? 'Combinado Editable' : 'Automático' }}
                    </VChip>
                  </div>
                </div>
                <VSwitch
                  v-model="isManualChangeEntry"
                  color="primary"
                  density="comfortable"
                  hide-details="auto"
                  :disabled="!canEdit || isSaving"
                />
              </div>
              <p class="text-caption text-medium-emphasis mb-0">
                Permite indicar exactamente cuánto vuelto se entrega en USD, COP y/o BS en TPV y créditos sin descontar pesos no entregados.
              </p>
            </div>
          </VCard>
        </VCol>

        <!-- Teléfono y Dirección opcionales al registrar clientes -->
        <VCol cols="12" sm="6" md="4">
          <VCard
            variant="outlined"
            class="rounded-lg h-100 pa-4 d-flex flex-column justify-space-between"
            :class="isOptionalClientContact ? 'border-primary bg-var-theme-background' : 'opacity-90'"
          >
            <div>
              <div class="d-flex align-center justify-space-between mb-3">
                <div class="d-flex align-center gap-2">
                  <VAvatar
                    :color="isOptionalClientContact ? 'primary' : 'secondary'"
                    variant="tonal"
                    size="36"
                    class="rounded-lg"
                  >
                    <VIcon icon="tabler-user-check" size="20" />
                  </VAvatar>
                  <div>
                    <span class="text-subtitle-2 font-weight-bold d-block">Registro Rápido de Cliente</span>
                    <VChip
                      :color="isOptionalClientContact ? 'success' : 'secondary'"
                      size="x-small"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ isOptionalClientContact ? 'Tel. / Dir. opcionales' : 'Obligatorios' }}
                    </VChip>
                  </div>
                </div>
                <VSwitch
                  v-model="isOptionalClientContact"
                  color="primary"
                  density="comfortable"
                  hide-details="auto"
                  :disabled="!canEdit"
                />
              </div>
              <p class="text-caption text-medium-emphasis mb-0">
                Si se activa, el teléfono y la dirección dejan de ser obligatorios al crear o editar clientes.
              </p>
            </div>
          </VCard>
        </VCol>

        <!-- Módulo de Cotizaciones -->
        <VCol cols="12">
          <VCard
            variant="outlined"
            class="rounded-lg pa-4"
            :class="isQuotations ? 'border-primary bg-var-theme-background' : 'opacity-90'"
          >
            <VRow align="center">
              <VCol cols="12" md="6">
                <div class="d-flex align-center justify-space-between">
                  <div class="d-flex align-center gap-2">
                    <VAvatar
                      :color="isQuotations ? 'primary' : 'secondary'"
                      variant="tonal"
                      size="36"
                      class="rounded-lg"
                    >
                      <VIcon icon="tabler-receipt" size="20" />
                    </VAvatar>
                    <div>
                      <span class="text-subtitle-2 font-weight-bold d-block">Cotizaciones y Presupuestos</span>
                      <VChip
                        :color="isQuotations ? 'success' : 'secondary'"
                        size="x-small"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        {{ isQuotations ? 'Habilitado' : 'Deshabilitado' }}
                      </VChip>
                    </div>
                  </div>
                  <VSwitch
                    v-model="isQuotations"
                    color="primary"
                    density="comfortable"
                    hide-details="auto"
                    :disabled="!canEdit || isSaving"
                  />
                </div>
                <p class="text-caption text-medium-emphasis mt-2 mb-0">
                  Permite a los cajeros generar e imprimir presupuestos con vencimiento sin descontar stock.
                </p>
              </VCol>

              <VCol v-if="isQuotations" cols="12" md="6">
                <label class="text-caption font-weight-bold text-medium-emphasis d-block mb-1">
                  Plantilla de Impresión para Cotizaciones
                </label>
                <VSelect
                  v-model="currentQuotationStyle"
                  :items="quotationStyleOptions"
                  item-title="title"
                  item-value="value"
                  variant="outlined"
                  density="comfortable"
                  hide-details="auto"
                  :disabled="!canEdit || isSaving"
                />
              </VCol>

              <VCol cols="12" md="6">
                <label class="text-caption font-weight-bold text-medium-emphasis d-block mb-1">
                  Modo de Flujo de Venta (TPV)
                </label>
                <VSelect
                  v-model="currentSalesFlow"
                  :items="salesFlowOptions"
                  item-title="title"
                  item-value="value"
                  variant="outlined"
                  density="comfortable"
                  hide-details="auto"
                  :disabled="!canEdit || isSaving"
                />
                <p class="text-caption text-medium-emphasis mt-1 mb-0">
                  En modo Precotización o Híbrido, el empleado puede crear precotizaciones abiertas y cobrarlas en caja conservando su moneda (USD, BS o COP).
                </p>
              </VCol>
            </VRow>
          </VCard>
        </VCol>
      </VRow>
    </VCardItem>
  </VCard>
</template>

