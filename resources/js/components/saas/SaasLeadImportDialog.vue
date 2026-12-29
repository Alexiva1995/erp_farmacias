<script setup>
import { ref, computed, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  channelOptions: {
    type: Array,
    default: () => [],
  },
  statusOptions: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['update:modelValue', 'imported'])

const activeTab = ref('file')
const selectedFile = ref(null)
const jsonText = ref('')
const parseError = ref('')
const parsedLeads = ref([])
const defaultChannel = ref('whatsapp')
const defaultStatus = ref('sin_contactar')
const updateExisting = ref(false)
const isImporting = ref(false)
const importResult = ref(null)

const previewHeaders = [
  { title: 'Negocio', key: 'pharmacy_name' },
  { title: 'Contacto', key: 'owner_name' },
  { title: 'Teléfono', key: 'phone' },
  { title: 'Ciudad', key: 'channel' },
  { title: 'Estado', key: 'status' },
]

const whatsappScript = `(() => {
  const seen = new Map();
  document.querySelectorAll('[data-testid^="list-item-"]').forEach(el => {
    const titleEl = el.querySelector('[data-testid="cell-frame-title"] span[title]');
    const phoneEl = el.querySelector('[data-testid="cell-frame-secondary"] [role="gridcell"][aria-colindex="1"] span[dir="auto"]');
    const rawName = (titleEl?.getAttribute('title') || titleEl?.textContent || '').replace(/^~\\s*/, '').trim();
    const rawPhone = (phoneEl?.textContent || '').trim();
    const key = rawPhone.replace(/\\D+/g, '') || rawName.toLowerCase();
    if (!key || seen.has(key)) return;
    seen.set(key, {
      pharmacy_name: null,
      owner_name: rawName || null,
      phone: rawPhone || null,
      channel: 'whatsapp',
      status: 'sin_contactar',
      next_follow_up_at: null,
      notes: rawName ? 'Importado desde WhatsApp' : 'Importado desde WhatsApp (solo número)'
    });
  });
  const data = JSON.stringify([...seen.values()], null, 2);
  console.log(data);
  if (typeof copy === 'function') copy(data);
  console.log('Contactos detectados:', seen.size);
})();`

const previewRows = computed(() => parsedLeads.value.slice(0, 8))

const canImport = computed(() => parsedLeads.value.length > 0 && !parseError.value && !isImporting.value)

const resetState = () => {
  activeTab.value = 'file'
  selectedFile.value = null
  jsonText.value = ''
  parseError.value = ''
  parsedLeads.value = []
  defaultChannel.value = 'whatsapp'
  defaultStatus.value = 'sin_contactar'
  updateExisting.value = false
  importResult.value = null
}

watch(
  () => props.modelValue,
  isOpen => {
    if (isOpen) {
      resetState()
    }
  },
)

const parseRawJson = raw => {
  parseError.value = ''
  parsedLeads.value = []
  importResult.value = null

  const trimmed = String(raw || '').trim()
  if (!trimmed) return

  try {
    const parsed = JSON.parse(trimmed)
    const list = Array.isArray(parsed)
      ? parsed
      : (Array.isArray(parsed?.leads) ? parsed.leads : (Array.isArray(parsed?.data) ? parsed.data : null))

    if (!list) {
      parseError.value = 'El JSON debe ser un arreglo de contactos (ej. [ { "owner_name": "...", "phone": "..." } ]).'
      return
    }

    parsedLeads.value = list
  } catch {
    parseError.value = 'El contenido no es un JSON válido. Verifica comas, comillas y llaves.'
  }
}

watch(jsonText, val => {
  if (activeTab.value === 'paste') {
    parseRawJson(val)
  }
})

const handleFileChange = async files => {
  const file = Array.isArray(files) ? files[0] : files
  if (!file) {
    parsedLeads.value = []
    parseError.value = ''
    return
  }

  try {
    const text = await file.text()
    jsonText.value = text
    parseRawJson(text)
  } catch {
    parseError.value = 'No se pudo leer el archivo seleccionado.'
  }
}

const copyExtractorScript = async () => {
  try {
    await navigator.clipboard.writeText(whatsappScript)
    toast.success('Script copiado. Pégalo en la consola de WhatsApp Web.')
  } catch {
    toast.error('No se pudo copiar el script automáticamente.')
  }
}

// Tamaño de lote para no exceder tiempo de ejecución en archivos grandes
const IMPORT_CHUNK_SIZE = 500

const handleImport = async () => {
  if (!canImport.value) return

  isImporting.value = true
  importResult.value = null

  const summary = { created: 0, updated: 0, skipped: 0, total: 0, errors: [] }

  try {
    for (let start = 0; start < parsedLeads.value.length; start += IMPORT_CHUNK_SIZE) {
      const response = await axios.post('/central/saas/leads/import-json', {
        leads: parsedLeads.value.slice(start, start + IMPORT_CHUNK_SIZE),
        default_channel: defaultChannel.value,
        default_status: defaultStatus.value,
        update_existing: updateExisting.value,
      })

      const chunk = response.data?.data || {}
      summary.created += Number(chunk.created || 0)
      summary.updated += Number(chunk.updated || 0)
      summary.skipped += Number(chunk.skipped || 0)
      summary.total += Number(chunk.total || 0)
      summary.errors.push(...(chunk.errors || []))
      importResult.value = { ...summary }
    }

    toast.success(`Importación completada: ${summary.created} creados, ${summary.updated} actualizados, ${summary.skipped} omitidos.`)
    emit('imported', importResult.value)
  } catch (error) {
    const msg = error?.response?.data?.message || 'No se pudo completar la importación del JSON.'
    toast.error(msg)
  } finally {
    isImporting.value = false
  }
}

const closeDialog = () => {
  emit('update:modelValue', false)
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="760"
    persistent
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard>
      <VCardTitle class="d-flex align-center justify-space-between pa-4">
        <div class="d-flex align-center ga-2">
          <VIcon
            icon="tabler-file-import"
            color="primary"
          />
          <span class="text-h6">Importar potenciales clientes (JSON)</span>
        </div>
        <VBtn
          icon="tabler-x"
          variant="text"
          size="small"
          :disabled="isImporting"
          @click="closeDialog"
        />
      </VCardTitle>

      <VDivider />

      <VCardText class="pa-4">
        <VTabs
          v-model="activeTab"
          density="compact"
          class="mb-4"
        >
          <VTab value="file">
            Subir archivo .json
          </VTab>
          <VTab value="paste">
            Pegar JSON
          </VTab>
        </VTabs>

        <VWindow v-model="activeTab">
          <VWindowItem value="file">
            <VFileInput
              v-model="selectedFile"
              label="Selecciona tu archivo .json"
              accept=".json,application/json"
              prepend-icon="tabler-upload"
              variant="outlined"
              density="compact"
              show-size
              @update:model-value="handleFileChange"
            />
          </VWindowItem>

          <VWindowItem value="paste">
            <VTextarea
              v-model="jsonText"
              label="Pega aquí el arreglo JSON"
              placeholder='[{"pharmacy_name": "Farmacia Ejemplo", "owner_name": "Juan Pérez", "phone": "+58 414-0000000", "channel": "whatsapp", "status": "contacted"}]'
              variant="outlined"
              rows="6"
              auto-grow
            />
          </VWindowItem>
        </VWindow>

        <VRow class="mt-2">
          <VCol
            cols="12"
            md="4"
          >
            <VSelect
              v-model="defaultChannel"
              :items="channelOptions"
              item-title="title"
              item-value="value"
              label="Canal por defecto"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol
            cols="12"
            md="4"
          >
            <VSelect
              v-model="defaultStatus"
              :items="statusOptions"
              item-title="title"
              item-value="value"
              label="Estado por defecto"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol
            cols="12"
            md="4"
            class="d-flex align-center"
          >
            <VSwitch
              v-model="updateExisting"
              label="Actualizar duplicados"
              density="compact"
              hide-details
              color="primary"
            />
          </VCol>
        </VRow>

        <VAlert
          v-if="parseError"
          type="error"
          variant="tonal"
          density="compact"
          class="mt-3"
        >
          {{ parseError }}
        </VAlert>

        <VAlert
          v-if="importResult"
          type="success"
          variant="tonal"
          density="compact"
          class="mt-3"
        >
          Procesados: <strong>{{ importResult.total }}</strong> —
          Creados: <strong>{{ importResult.created }}</strong>,
          Actualizados: <strong>{{ importResult.updated }}</strong>,
          Omitidos: <strong>{{ importResult.skipped }}</strong>.
        </VAlert>

        <div
          v-if="parsedLeads.length > 0"
          class="mt-4"
        >
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-subtitle-2">
              Vista previa ({{ parsedLeads.length }} registros detectados)
            </span>
            <span
              v-if="parsedLeads.length > 8"
              class="text-caption text-medium-emphasis"
            >
              Mostrando los primeros 8
            </span>
          </div>

          <VDataTable
            :headers="previewHeaders"
            :items="previewRows"
            density="compact"
            hide-default-footer
          >
            <template #item.pharmacy_name="{ item }">
              {{ item.pharmacy_name || item.negocio || item.farmacia || '—' }}
            </template>
            <template #item.owner_name="{ item }">
              {{ item.owner_name || item.contacto_nombre || item.dueno || item.dueño || '—' }}
            </template>
            <template #item.phone="{ item }">
              {{ item.phone || item.telefono || item.teléfono || '—' }}
            </template>
            <template #item.channel="{ item }">
              {{ item.city || item.ciudad || '—' }}
            </template>
            <template #item.status="{ item }">
              {{ item.status || item.estado || defaultStatus }}
            </template>
          </VDataTable>
        </div>

        <VDivider class="my-4" />

        <div class="d-flex align-center justify-space-between flex-wrap ga-2">
          <span class="text-caption text-medium-emphasis">
            ¿Quieres extraer contactos directo desde WhatsApp Web?
          </span>
          <VBtn
            size="small"
            variant="text"
            prepend-icon="tabler-copy"
            @click="copyExtractorScript"
          >
            Copiar script extractor
          </VBtn>
        </div>
      </VCardText>

      <VDivider />

      <VCardActions class="pa-4 justify-end ga-2">
        <VBtn
          variant="outlined"
          :disabled="isImporting"
          @click="closeDialog"
        >
          Cerrar
        </VBtn>
        <VBtn
          color="primary"
          prepend-icon="tabler-database-import"
          :loading="isImporting"
          :disabled="!canImport"
          @click="handleImport"
        >
          Importar {{ parsedLeads.length > 0 ? `(${parsedLeads.length})` : '' }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
