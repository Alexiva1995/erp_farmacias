<script setup>
import { computed } from 'vue'

const props = defineProps({
  lead: {
    type: Object,
    required: true,
  },
  scripts: {
    type: Array,
    default: () => [],
  },
})

const digits = computed(() => String(props.lead?.phone || '').replace(/\D+/g, ''))

const buildUrl = script => {
  if (!digits.value) return null
  if (!script) return `https://wa.me/${digits.value}`

  const owner = props.lead?.owner_name || 'colega'
  const pharmacy = props.lead?.pharmacy_name || 'tu farmacia'
  let text = String(script.body || '')
    .replaceAll('[Nombre]', owner)
    .replaceAll('[Farmacia]', pharmacy)

  if (script.media_url) {
    text += `\n\n${script.media_url}`
  }

  return `https://wa.me/${digits.value}?text=${encodeURIComponent(text)}`
}
</script>

<template>
  <VMenu
    v-if="digits"
    location="bottom end"
  >
    <template #activator="{ props: menuProps }">
      <VBtn
        v-bind="menuProps"
        icon="tabler-brand-whatsapp"
        size="x-small"
        color="success"
        variant="text"
        title="Enviar WhatsApp con guion"
      />
    </template>
    <VList density="compact">
      <VListItem
        prepend-icon="tabler-message"
        title="Chat vacío"
        :href="buildUrl(null)"
        target="_blank"
        rel="noopener"
      />
      <VDivider v-if="scripts.length > 0" />
      <VListItem
        v-for="script in scripts"
        :key="script.id"
        prepend-icon="tabler-template"
        :title="script.title"
        :href="buildUrl(script)"
        target="_blank"
        rel="noopener"
      />
    </VList>
  </VMenu>
</template>
