<script setup>
import { ref } from 'vue'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'

const verifyKeyInput = ref('')
const isVerifyingKey = ref(false)
const verifiedLicenseResult = ref(null)

const formatPlanLabel = (codeOrName) => {
  const normalized = String(codeOrName || 'basic').trim().toLowerCase()
  if (['basic', 'esencial', 'plan basic', 'plan básico', 'básico'].includes(normalized)) {
    return 'Esencial'
  }
  if (['pro', 'plan pro'].includes(normalized)) {
    return 'Pro'
  }
  return codeOrName || 'Esencial'
}

const handleVerifyLicenseKey = async () => {
  if (!verifyKeyInput.value.trim()) {
    toast.error('Ingresa una llave de licencia para verificar')
    return
  }
  isVerifyingKey.value = true
  verifiedLicenseResult.value = null
  try {
    const { data } = await axios.post('/public/licenses/verify', {
      license_key: verifyKeyInput.value.trim(),
    })
    verifiedLicenseResult.value = data?.data || null
    toast.success('Licencia válida y verificada')
  } catch (error) {
    verifiedLicenseResult.value = error.response?.data?.data || {
      valid: false,
      can_operate: false,
      message: error.response?.data?.message || 'Licencia inválida o inexistente',
    }
    toast.error('La llave de licencia no es válida')
  } finally {
    isVerifyingKey.value = false
  }
}
</script>

<template>
  <VRow>
    <VCol cols="12" md="6">
      <h3 class="text-subtitle-1 font-weight-bold mb-1">
        Verificación de Llave de Licencia
      </h3>
      <p class="text-body-2 text-medium-emphasis mb-3">
        Comprueba cualquier llave de licencia emitida para clientes en servidores externos o híbridos.
      </p>

      <div class="d-flex ga-2">
        <VTextField
          v-model="verifyKeyInput"
          label="Llave de Licencia"
          placeholder="TOVA-FARM-PRO2026-XXXX-XXXX"
          variant="outlined"
          density="compact"
          prepend-inner-icon="tabler-key"
          hide-details
          @keyup.enter="handleVerifyLicenseKey"
        />
        <VBtn
          color="primary"
          :loading="isVerifyingKey"
          prepend-icon="tabler-shield-check"
          @click="handleVerifyLicenseKey"
        >
          Verificar
        </VBtn>
      </div>
    </VCol>

    <VCol cols="12" md="6">
      <VCard v-if="verifiedLicenseResult" variant="outlined" class="pa-4 rounded-lg">
        <div class="d-flex align-center justify-space-between mb-2">
          <span class="text-subtitle-2 font-weight-bold">
            Resultado de Validación
          </span>
          <VChip
            :color="verifiedLicenseResult.valid && verifiedLicenseResult.can_operate ? 'success' : 'error'"
            variant="tonal"
            size="small"
            class="font-weight-bold"
          >
            {{ verifiedLicenseResult.valid ? verifiedLicenseResult.status_label : 'Licencia Inválida' }}
          </VChip>
        </div>

        <div v-if="verifiedLicenseResult.valid" class="d-flex flex-column ga-1 text-body-2">
          <div class="d-flex justify-space-between">
            <span class="text-medium-emphasis">Empresa:</span>
            <strong>{{ verifiedLicenseResult.company_name }} ({{ verifiedLicenseResult.tenant_id }})</strong>
          </div>
          <div class="d-flex justify-space-between">
            <span class="text-medium-emphasis">Plan Activo:</span>
            <strong>{{ formatPlanLabel(verifiedLicenseResult.plan_name) }}</strong>
          </div>
          <div class="d-flex justify-space-between">
            <span class="text-medium-emphasis">Vencimiento:</span>
            <strong>{{ verifiedLicenseResult.current_period_ends_at }}</strong>
          </div>
        </div>
        <div v-else class="text-body-2 text-error">
          {{ verifiedLicenseResult.message }}
        </div>
      </VCard>
    </VCol>
  </VRow>
</template>
