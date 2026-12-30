<script setup>
import { useDisplay } from "vuetify";

const props = defineProps({
  closing: { type: Array, required: true },
  loading: { type: Boolean, default: false },
  totalClosing: { type: Number, required: true },
  itemsPerPage: { type: Number, required: true },
  page: { type: Number, required: true },
  downloadingCashId: { type: [Number, String], default: null },
});

const emit = defineEmits(["update:options", "print-cash", "print-cash-standard", "download-cash"]);
const { mobile } = useDisplay();

const headers = [
  { title: "ID", key: "id", sortable: true },
  { title: "Fecha", key: "date", sortable: true },
  { title: "Acción", key: "actions", sortable: false, align: "end" },
];

const formatDate = (dateStr) => {
  if (!dateStr) return "—";
  const date = new Date(dateStr);
  return date.toLocaleDateString("es-ES", {
    day: "2-digit",
    month: "2-digit",
    year: "numeric",
  });
};
</script>

<template>
  <div class="closing-history-container">
    <!-- Vista de Escritorio (Tabla) -->
    <VDataTableServer
      v-if="!mobile"
      :items-per-page="props.itemsPerPage"
      :page="props.page"
      :headers="headers"
      :items="props.closing"
      :items-length="props.totalClosing"
      :loading="props.loading"
      class="premium-table"
      @update:options="(options) => emit('update:options', options)"
    >
      <template #item.id="{ item }">
        <span class="text-sm font-weight-black text-primary">{{ item.id }}</span>
      </template>

      <template #item.date="{ item }">
        <div class="d-flex flex-column">
          <span class="text-sm font-weight-medium">{{ formatDate(item.closing_date) }}</span>
          <span class="text-xs text-disabled">{{ item.created_at ? new Date(item.created_at).toLocaleTimeString() : '' }}</span>
        </div>
      </template>

      <template #item.actions="{ item }">
        <div class="d-flex align-center justify-end gap-1">
          <VMenu location="bottom end">
            <template #activator="{ props: menuProps }">
              <VBtn
                v-bind="menuProps"
                icon="tabler-printer"
                variant="tonal"
                color="primary"
                size="32"
                class="rounded-lg"
                title="Opciones de impresión"
              />
            </template>
            <VList density="compact" min-width="230">
              <VListItem
                prepend-icon="tabler-receipt"
                title="Imprimir Ticket (80mm)"
                @click="emit('print-cash', item)"
              />
              <VListItem
                prepend-icon="tabler-printer"
                title="Imprimir Hoja Blanca (Carta/A4)"
                @click="emit('print-cash-standard', item)"
              />
            </VList>
          </VMenu>

          <VTooltip text="Descargar PDF">
            <template #activator="{ props: tooltip }">
              <VBtn
                v-bind="tooltip"
                icon="tabler-file-type-pdf"
                variant="tonal"
                color="error"
                size="32"
                class="rounded-lg"
                :loading="props.downloadingCashId === item.id"
                :disabled="props.downloadingCashId !== null"
                @click="emit('download-cash', item)"
              />
            </template>
          </VTooltip>
        </div>
      </template>
    </VDataTableServer>

    <!-- Vista Móvil (Cards) -->
    <div v-else class="mobile-cards-container pa-4">
      <VRow>
        <VCol v-for="item in props.closing" :key="item.id" cols="12">
          <VCard class="rounded-lg border shadow-sm history-card" variant="flat">
            <VCardText class="pa-4">
              <div class="d-flex justify-space-between align-start mb-3">
                <div class="d-flex align-center gap-3">
                  <VAvatar color="primary" variant="tonal" size="40" class="rounded-lg">
                    <VIcon icon="tabler-hash" size="20" />
                  </VAvatar>
                  <div>
                    <div class="text-lg font-weight-black text-primary leading-none">{{ item.id }}</div>
                    <div class="text-caption text-disabled font-weight-medium uppercase mt-1">
                      Cierre Final
                    </div>
                  </div>
                </div>
                <div class="d-flex align-center gap-2">
                  <VMenu location="bottom end">
                    <template #activator="{ props: menuProps }">
                      <VBtn
                        v-bind="menuProps"
                        icon="tabler-printer"
                        variant="tonal"
                        color="primary"
                        size="40"
                        class="rounded-lg"
                      />
                    </template>
                    <VList density="compact" min-width="230">
                      <VListItem
                        prepend-icon="tabler-receipt"
                        title="Imprimir Ticket (80mm)"
                        @click="emit('print-cash', item)"
                      />
                      <VListItem
                        prepend-icon="tabler-printer"
                        title="Imprimir Hoja Blanca (Carta/A4)"
                        @click="emit('print-cash-standard', item)"
                      />
                    </VList>
                  </VMenu>
                  <VBtn
                    icon="tabler-file-type-pdf"
                    variant="tonal"
                    color="error"
                    size="40"
                    class="rounded-lg"
                    :loading="props.downloadingCashId === item.id"
                    :disabled="props.downloadingCashId !== null"
                    @click="emit('download-cash', item)"
                  />
                </div>
              </div>

              <VDivider class="my-3 border-dashed" />

              <div class="d-flex justify-space-between align-center">
                <div class="d-flex align-center gap-2">
                  <VIcon icon="tabler-calendar" size="16" color="disabled" />
                  <span class="text-body-2 font-weight-semibold">{{ formatDate(item.closing_date) }}</span>
                </div>
                <div class="d-flex align-center gap-2">
                  <VIcon icon="tabler-clock" size="16" color="disabled" />
                  <span class="text-caption text-medium-emphasis">
                    {{ item.created_at ? new Date(item.created_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '—' }}
                  </span>
                </div>
              </div>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>

      <!-- Paginación Móvil Simbolizada -->
      <div class="d-flex justify-center mt-4">
        <VPagination
          :model-value="props.page"
          :length="Math.ceil(props.totalClosing / props.itemsPerPage)"
          density="comfortable"
          variant="tonal"
          @update:model-value="(val) => emit('update:options', { page: val, itemsPerPage: props.itemsPerPage })"
        />
      </div>
    </div>
  </div>
</template>

<style scoped>
.premium-table :deep(.v-data-table-header th) {
  background: white !important;
  color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)) !important;
  block-size: 44px !important;
  font-size: 0.75rem !important;
  font-weight: 700 !important;
  text-transform: uppercase !important;
  letter-spacing: 0.05rem !important;
  border-block-end: 1px solid rgba(var(--v-theme-on-surface), 0.05) !important;
}

.premium-table :deep(.v-data-table__td) {
  padding-block: 12px !important;
  border-block-end: 1px solid rgba(var(--v-theme-on-surface), 0.03) !important;
}

.history-card {
  transition: transform 0.2s ease, box-shadow 0.2s ease;
}

.history-card:active {
  transform: scale(0.98);
}

.border-dashed {
  border-style: dashed !important;
  opacity: 0.15;
}

.leading-none {
  line-height: 1 !important;
}
</style>
