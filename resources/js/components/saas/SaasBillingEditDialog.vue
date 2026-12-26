<script setup>
import { ref, reactive, watch } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  tenant: {
    type: Object,
    default: null,
  },
  planOptions: {
    type: Array,
    default: () => [],
  },
  subscriptionStatusOptions: {
    type: Array,
    default: () => [],
  },
  billingCycleOptions: {
    type: Array,
    default: () => [],
  },
  sellerSelectOptions: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits(['update:modelValue', 'saved'])

const isSubmitting = ref(false)

const form = reactive({
  id: '',
  company_name: '',
  plan: 'basic',
  billing_cycle: 'monthly',
  status: 'active',
  monthly_price: 30,
  billing_date: '',
  created_at: '',
  max_users: 5,
  max_branches: 1,
  can_create_branches: false,
  contact_name: '',
  contact_email: '',
  contact_phone: '',
  seller_id: null,
  notes: '',
})

watch(() => props.modelValue, (open) => {
  if (!open || !props.tenant) return
  const raw = props.tenant?.raw ?? props.tenant
  form.id = raw.id
  form.company_name = raw.company_name || raw.id
  form.plan = raw.plan || 'basic'
  form.billing_cycle = raw.billing_cycle || 'monthly'
  form.status = raw.subscription_status || 'active'
  form.monthly_price = raw.monthly_price ?? (form.plan === 'pro' ? 50 : 30)
  form.billing_date = raw.billing_date || ''
  form.created_at = raw.created_at ? String(raw.created_at).slice(0, 10) : ''
  form.max_users = raw.max_users ?? 5
  form.max_branches = raw.max_branches ?? 1
  form.can_create_branches = Boolean(raw.can_create_branches)
  form.contact_name = raw.contact_name || ''
  form.contact_email = raw.contact_email || ''
  form.contact_phone = raw.contact_phone || ''
  form.seller_id = raw.seller_id ?? null
  form.notes = raw.notes || ''
})

const onPlanChange = (planValue) => {
  const found = props.planOptions.find(p => p.value === planValue)
  if (found) {
    form.monthly_price = found.defaultPrice
    form.max_branches = found.maxBranches
    form.max_users = found.maxUsers
    form.can_create_branches = found.maxBranches > 1
  }
}

const close = () => {
  emit('update:modelValue', false)
}

const submit = async () => {
  isSubmitting.value = true
  try {
    await axios.patch(`/central/tenants/${form.id}/billing`, {
      plan: form.plan,
      billing_cycle: form.billing_cycle,
      status: form.status,
      monthly_price: form.monthly_price,
      billing_date: form.billing_date || null,
      created_at: form.created_at || null,
      max_users: form.max_users,
      max_branches: form.max_branches,
      can_create_branches: form.can_create_branches,
      contact_name: form.contact_name || null,
      contact_email: form.contact_email || null,
      contact_phone: form.contact_phone || null,
      seller_id: form.seller_id || null,
      notes: form.notes || null,
    })
    toast.success('Plan, límites y cobro actualizados')
    close()
    emit('saved')
  } catch (error) {
    const firstErr = error.response?.data?.errors ? Object.values(error.response.data.errors).flat()[0] : null
    toast.error(firstErr || error.response?.data?.message || 'Error al actualizar plan y cobro')
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="640"
    persistent
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard class="rounded-xl">
      <VCardTitle class="pa-5 d-flex align-center justify-space-between">
        <div class="d-flex align-center ga-2">
          <VIcon icon="tabler-credit-card" color="primary" />
          <span class="text-h6 font-weight-bold">Licencia y Cobro: {{ form.company_name }}</span>
        </div>
        <VBtn icon="tabler-x" variant="text" size="small" @click="close" />
      </VCardTitle>
      <VDivider />
      <VCardText class="pa-5">
        <VRow>
          <VCol cols="12" sm="6">
            <VSelect
              v-model="form.plan"
              :items="planOptions"
              item-title="title"
              item-value="value"
              label="Plan"
              variant="outlined"
              density="compact"
              @update:model-value="onPlanChange"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VSelect
              v-model="form.status"
              :items="subscriptionStatusOptions"
              label="Estado de la Licencia"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VSelect
              v-model="form.billing_cycle"
              :items="billingCycleOptions"
              label="Ciclo de Cobro"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model.number="form.monthly_price"
              label="Tarifa Acordada (USD)"
              type="number"
              min="0"
              step="0.01"
              prefix="$"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model="form.billing_date"
              label="Fecha de Vencimiento"
              type="date"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="6">
            <VTextField
              v-model="form.created_at"
              label="Fecha de Ingreso"
              type="date"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model="form.contact_name"
              label="Nombre Contacto"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model="form.contact_email"
              label="Correo de Cobro"
              type="email"
              placeholder="cliente@empresa.com"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VTextField
              v-model="form.contact_phone"
              label="Teléfono / WhatsApp"
              variant="outlined"
              density="compact"
            />
          </VCol>
          <VCol cols="12" sm="4">
            <VSelect
              v-model="form.seller_id"
              :items="sellerSelectOptions"
              label="Vendedor Asignado (opcional)"
              placeholder="Sin asignar"
              variant="outlined"
              density="compact"
              clearable
            />
          </VCol>
          <VCol cols="12">
            <VSwitch
              v-model="form.can_create_branches"
              label="Autorizar creación de sucursales (Multisede)"
              color="primary"
              density="compact"
              hide-details
            />
          </VCol>
          <VCol cols="12">
            <VTextarea
              v-model="form.notes"
              rows="2"
              label="Notas comerciales / Acuerdos"
              variant="outlined"
              density="compact"
            />
          </VCol>
        </VRow>
      </VCardText>
      <VDivider />
      <VCardActions class="pa-4 justify-end ga-2">
        <VBtn variant="text" @click="close">Cancelar</VBtn>
        <VBtn
          color="primary"
          variant="flat"
          :loading="isSubmitting"
          :disabled="isSubmitting"
          @click="submit"
        >
          Guardar Cambios
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
