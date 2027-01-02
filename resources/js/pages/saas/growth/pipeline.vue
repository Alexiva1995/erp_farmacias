<script setup>
import { ref, reactive, onMounted } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

definePage({
  meta: {
    requiresAuth: true,
  },
})

const isLoading = ref(false)
const isSaving = ref(false)
const prospects = ref([])
const sellers = ref([])
const meta = reactive({
  current_page: 1,
  last_page: 1,
  per_page: 30,
  total: 0,
})

const filters = reactive({
  search: '',
  status: 'all',
  seller_id: null,
  protected_only: false,
})

const dialog = ref(false)
const editingId = ref(null)
const protectionAlert = ref(null)

const form = reactive({
  pharmacy_name: '',
  vertical: 'pharmacy',
  city: '',
  zone: '',
  address: '',
  google_maps_url: '',
  owner_name: '',
  whatsapp: '',
  source: 'field_rep',
  seller_id: null,
  status: 'contactado',
  demo_scheduled_at: '',
  demo_done_at: '',
  trial_started_at: '',
  first_paid_at: '',
  converted_tenant_id: '',
  lost_reason: '',
  notes: '',
})

const statusOptions = [
  { title: 'Todos', value: 'all' },
  { title: 'Sin contactar', value: 'sin_contactar' },
  { title: 'Visitado', value: 'visitado' },
  { title: 'Contactado', value: 'contactado' },
  { title: 'En seguimiento', value: 'en_seguimiento' },
  { title: 'Demo agendada', value: 'demo_agendada' },
  { title: 'Cliente', value: 'cliente' },
  { title: 'Descartado', value: 'descartado' },
]

const sourceOptions = [
  { title: 'Vendedora en calle', value: 'field_rep' },
  { title: 'Meta Ads', value: 'meta_ads' },
  { title: 'Orgánico', value: 'organic' },
  { title: 'Referido', value: 'referral' },
]

const verticalOptions = [
  { title: 'Farmacia', value: 'pharmacy' },
  { title: 'Restaurante', value: 'restaurant' },
  { title: 'Minimarket', value: 'minimarket' },
  { title: 'Alquiler Deportivo', value: 'sports_rental' },
]

const fetchSellers = async () => {
  try {
    const { data } = await axios.get('/central/saas/sellers')
    sellers.value = data.data || []
  } catch {
    sellers.value = []
  }
}

const fetchProspects = async (page = 1) => {
  isLoading.value = true
  try {
    const params = {
      page,
      per_page: meta.per_page,
      search: filters.search || undefined,
      status: filters.status !== 'all' ? filters.status : undefined,
      seller_id: filters.seller_id || undefined,
      protected_only: filters.protected_only || undefined,
    }
    const { data } = await axios.get('/central/saas/growth/prospects', { params })
    prospects.value = data.data || []
    Object.assign(meta, data.meta || {})
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar el pipeline.')
  } finally {
    isLoading.value = false
  }
}

const checkDuplicateProtection = async () => {
  if (!form.pharmacy_name && !form.whatsapp) {
    protectionAlert.value = null
    return
  }
  try {
    const { data } = await axios.post('/central/saas/growth/prospects/check-protection', {
      pharmacy_name: form.pharmacy_name,
      whatsapp: form.whatsapp,
      exclude_lead_id: editingId.value || undefined,
    })
    protectionAlert.value = data.blocked ? data.message : null
  } catch {
    protectionAlert.value = null
  }
}

const openCreate = () => {
  editingId.value = null
  protectionAlert.value = null
  Object.assign(form, {
    pharmacy_name: '',
    vertical: 'pharmacy',
    city: '',
    zone: '',
    address: '',
    google_maps_url: '',
    owner_name: '',
    whatsapp: '',
    source: 'field_rep',
    seller_id: null,
    status: 'contactado',
    demo_scheduled_at: '',
    demo_done_at: '',
    trial_started_at: '',
    first_paid_at: '',
    converted_tenant_id: '',
    lost_reason: '',
    notes: '',
  })
  dialog.value = true
}

const openEdit = (item) => {
  editingId.value = item.id
  protectionAlert.value = null
  Object.assign(form, {
    pharmacy_name: item.pharmacy_name || '',
    vertical: item.vertical || 'pharmacy',
    city: item.city || '',
    zone: item.zone || '',
    address: item.address || '',
    google_maps_url: item.google_maps_url || '',
    owner_name: item.owner_name || '',
    whatsapp: item.whatsapp || '',
    source: item.source || 'field_rep',
    seller_id: item.seller_id || null,
    status: item.status || 'contactado',
    demo_scheduled_at: item.demo_scheduled_at ? item.demo_scheduled_at.slice(0, 16) : '',
    demo_done_at: item.demo_done_at ? item.demo_done_at.slice(0, 16) : '',
    trial_started_at: item.trial_started_at || '',
    first_paid_at: item.first_paid_at || '',
    converted_tenant_id: item.converted_tenant_id || '',
    lost_reason: item.lost_reason || '',
    notes: item.notes || '',
  })
  dialog.value = true
}

const saveProspect = async () => {
  isSaving.value = true
  try {
    const payload = {
      ...form,
      demo_scheduled_at: form.demo_scheduled_at || null,
      demo_done_at: form.demo_done_at || null,
      trial_started_at: form.trial_started_at || null,
      first_paid_at: form.first_paid_at || null,
      converted_tenant_id: form.converted_tenant_id || null,
    }
    if (editingId.value) {
      await axios.put(`/central/saas/growth/prospects/${editingId.value}`, payload)
      toast.success('Prospecto actualizado.')
    } else {
      await axios.post('/central/saas/growth/prospects', payload)
      toast.success('Prospecto registrado con protección comercial de 60 días.')
    }
    dialog.value = false
    await fetchProspects(meta.current_page)
  } catch (error) {
    if (error?.response?.status === 409) {
      protectionAlert.value = error.response.data?.message || 'Prospecto protegido.'
      toast.error(protectionAlert.value)
    } else {
      toast.error(error?.response?.data?.message || 'No se pudo guardar el prospecto.')
    }
  } finally {
    isSaving.value = false
  }
}

onMounted(() => {
  fetchSellers()
  fetchProspects(1)
})
</script>

<template>
  <div>
    <VRow class="mb-4 align-center">
      <VCol cols="12" md="7">
        <h1 class="text-h4 font-weight-bold">
          Pipeline y Protección Comercial (60 días)
        </h1>
        <p class="text-body-2 text-medium-emphasis mb-0">
          Prospectos vinculados a saas_leads con bloqueo automático de duplicados protegidos.
        </p>
      </VCol>
      <VCol cols="12" md="5" class="d-flex gap-2 justify-md-end">
        <VBtn variant="outlined" to="/saas/growth" prepend-icon="tabler-arrow-left">
          Scorecard
        </VBtn>
        <VBtn color="primary" prepend-icon="tabler-plus" @click="openCreate">
          Nuevo Prospecto
        </VBtn>
      </VCol>
    </VRow>

    <VCard class="mb-4">
      <VCardText>
        <VRow class="align-center">
          <VCol cols="12" md="4">
            <VTextField
              v-model="filters.search"
              label="Buscar farmacia, dueño, WhatsApp o ciudad"
              density="compact"
              hide-details
              clearable
              @keyup.enter="fetchProspects(1)"
            />
          </VCol>
          <VCol cols="12" sm="6" md="2">
            <VSelect
              v-model="filters.status"
              :items="statusOptions"
              label="Estado"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol cols="12" sm="6" md="2">
            <VSelect
              v-model="filters.seller_id"
              :items="sellers"
              item-title="name"
              item-value="id"
              label="Vendedora"
              density="compact"
              hide-details
              clearable
            />
          </VCol>
          <VCol cols="12" sm="6" md="2">
            <VCheckbox
              v-model="filters.protected_only"
              label="Solo protegidos"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol cols="12" sm="6" md="2" class="text-md-end">
            <VBtn color="primary" :loading="isLoading" @click="fetchProspects(1)">
              Filtrar
            </VBtn>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <VCard>
      <VCardText>
        <VSkeletonLoader v-if="isLoading" type="table" />
        <VTable v-else density="comfortable">
          <thead>
            <tr>
              <th>Farmacia / Negocio</th>
              <th>WhatsApp</th>
              <th>Ciudad / Zona</th>
              <th>Vendedora</th>
              <th>Estado</th>
              <th>Protección (60d)</th>
              <th class="text-end">Acción</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in prospects" :key="item.id">
              <td>
                <div class="font-weight-medium">{{ item.pharmacy_name }}</div>
                <div class="text-caption text-medium-emphasis">
                  {{ item.owner_name || 'Sin contacto' }} · {{ item.vertical }}
                </div>
              </td>
              <td>{{ item.whatsapp || '—' }}</td>
              <td>{{ item.city || '—' }}{{ item.zone ? ` / ${item.zone}` : '' }}</td>
              <td>{{ item.seller?.name || 'Sin asignar' }}</td>
              <td>
                <VChip :color="item.status_color" size="small" variant="tonal">
                  {{ item.status_label }}
                </VChip>
              </td>
              <td>
                <VChip v-if="item.is_protected" color="success" size="small" variant="tonal">
                  Hasta {{ item.protected_until }}
                </VChip>
                <span v-else class="text-caption text-medium-emphasis">Sin protección</span>
              </td>
              <td class="text-end">
                <VBtn size="small" variant="text" @click="openEdit(item)">
                  Editar
                </VBtn>
              </td>
            </tr>
            <tr v-if="!prospects.length">
              <td colspan="7" class="text-center text-medium-emphasis py-6">
                No se encontraron prospectos con los filtros seleccionados.
              </td>
            </tr>
          </tbody>
        </VTable>

        <div v-if="meta.last_page > 1" class="d-flex justify-center mt-4">
          <VPagination
            :model-value="meta.current_page"
            :length="meta.last_page"
            @update:model-value="fetchProspects"
          />
        </div>
      </VCardText>
    </VCard>

    <VDialog v-model="dialog" max-width="720">
      <VCard>
        <VCardTitle>{{ editingId ? 'Editar Prospecto' : 'Registrar Prospecto' }}</VCardTitle>
        <VCardText>
          <VAlert v-if="protectionAlert" type="warning" variant="tonal" class="mb-4">
            {{ protectionAlert }}
          </VAlert>

          <VRow>
            <VCol cols="12" sm="8">
              <VTextField
                v-model="form.pharmacy_name"
                label="Nombre de la farmacia / negocio"
                required
                @blur="checkDuplicateProtection"
              />
            </VCol>
            <VCol cols="12" sm="4">
              <VSelect v-model="form.vertical" :items="verticalOptions" label="Vertical" />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField v-model="form.owner_name" label="Dueño / Contacto" />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model="form.whatsapp"
                label="WhatsApp"
                @blur="checkDuplicateProtection"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField v-model="form.city" label="Ciudad" />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField v-model="form.zone" label="Zona / Sector" />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField v-model="form.address" label="Dirección" />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField
                v-model="form.google_maps_url"
                label="Enlace de Google Maps"
                placeholder="https://maps.google.com/..."
              >
                <template v-if="form.google_maps_url" #append-inner>
                  <VBtn
                    icon="tabler-external-link"
                    variant="text"
                    size="x-small"
                    :href="form.google_maps_url"
                    target="_blank"
                    rel="noopener noreferrer"
                  />
                </template>
              </VTextField>
            </VCol>
            <VCol cols="12" sm="4">
              <VSelect v-model="form.source" :items="sourceOptions" label="Origen" />
            </VCol>
            <VCol cols="12" sm="4">
              <VSelect
                v-model="form.seller_id"
                :items="sellers"
                item-title="name"
                item-value="id"
                label="Vendedora"
                clearable
              />
            </VCol>
            <VCol cols="12" sm="4">
              <VSelect
                v-model="form.status"
                :items="statusOptions.filter(s => s.value !== 'all')"
                label="Estado"
              />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField v-model="form.demo_scheduled_at" type="datetime-local" label="Demo agendada" />
            </VCol>
            <VCol cols="12" sm="6">
              <VTextField v-model="form.demo_done_at" type="datetime-local" label="Demo realizada" />
            </VCol>
            <VCol cols="12" sm="4">
              <VTextField v-model="form.trial_started_at" type="date" label="Inicio prueba 30d" />
            </VCol>
            <VCol cols="12" sm="4">
              <VTextField v-model="form.first_paid_at" type="date" label="1er pago efectivo" />
            </VCol>
            <VCol cols="12" sm="4">
              <VTextField v-model="form.converted_tenant_id" label="ID Tenant vinculado" />
            </VCol>
            <VCol cols="12">
              <VTextarea v-model="form.notes" label="Notas" rows="2" />
            </VCol>
            <VCol v-if="form.status === 'descartado'" cols="12">
              <VTextField v-model="form.lost_reason" label="Motivo de pérdida" />
            </VCol>
          </VRow>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="dialog = false">Cancelar</VBtn>
          <VBtn color="primary" :loading="isSaving" @click="saveProspect">Guardar</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>
