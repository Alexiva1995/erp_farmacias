<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useTheme } from 'vuetify'
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'
import { themes } from '@/plugins/vuetify/theme'
import axios from '@axios'
import { useBrandingStore } from '@/stores/useBrandingStore'

// Estado del widget flotante
const isOpen = ref(false)
const isLoading = ref(false)
const draftMessage = ref('')
const errorMessage = ref('')
const viewTitle = ref('Ayuda de Tova ERP')
const supportUrl = ref(null)
const showRouteChangedNotice = ref(false)
const conversationRoute = ref('')
const messages = ref([])
const chatLogPS = ref(null)

const route = useRoute()
const brandingStore = useBrandingStore()
const { name: themeName } = useTheme()

// Fondo dinámico reactivo al tema claro/oscuro de Vuetify
const chatContentContainerBg = computed(() => {
  return themes?.[themeName.value]?.colors?.background || 'transparent'
})

// Vertical activa normalizada según el store de branding
const activeVertical = computed(() => {
  const value = String(brandingStore.settings?.vertical || brandingStore.settings?.business_type || 'pharmacy').toLowerCase()
  const allowed = ['pharmacy', 'restaurant', 'minimarket', 'saas_admin', 'sports_rental']

  return allowed.includes(value) ? value : 'pharmacy'
})

// Ruta actual normalizada para enviar al backend
const currentRoutePath = computed(() => route.path || '/')

// Agrupación visual de mensajes consecutivos por emisor (estilo ChatLog.vue de la plantilla)
const messageGroups = computed(() => {
  if (!messages.value.length)
    return []

  const groups = []
  let currentSender = messages.value[0].role
  let currentGroup = {
    role: currentSender,
    items: [],
  }

  messages.value.forEach((item, index) => {
    if (item.role === currentSender) {
      currentGroup.items.push(item)
    }
    else {
      groups.push(currentGroup)
      currentSender = item.role
      currentGroup = {
        role: currentSender,
        items: [item],
      }
    }

    if (index === messages.value.length - 1)
      groups.push(currentGroup)
  })

  return groups
})

const canSend = computed(() => !isLoading.value && draftMessage.value.trim().length > 0)

const lastAssistantEscalated = computed(() => {
  for (let i = messages.value.length - 1; i >= 0; i--) {
    if (messages.value[i].role === 'assistant')
      return Boolean(messages.value[i].escalateToSupport)
  }

  return false
})

const formatTime = timestamp => {
  return new Date(timestamp).toLocaleTimeString('es-VE', {
    hour: '2-digit',
    minute: '2-digit',
  })
}

const scrollToBottom = async () => {
  await nextTick()
  const el = chatLogPS.value?.$el || chatLogPS.value
  if (el)
    el.scrollTop = el.scrollHeight
}

const resetConversation = () => {
  messages.value = []
  errorMessage.value = ''
  showRouteChangedNotice.value = false
  conversationRoute.value = currentRoutePath.value
  viewTitle.value = 'Ayuda de Tova ERP'
}

const togglePanel = () => {
  isOpen.value = !isOpen.value
  if (isOpen.value) {
    if (!conversationRoute.value)
      conversationRoute.value = currentRoutePath.value
    scrollToBottom()
  }
}

const openSupportLink = url => {
  if (!url)
    return
  window.open(url, '_blank', 'noopener,noreferrer')
}

// Detectar cambios de pantalla para avisar discretamente si ya hay historial
watch(currentRoutePath, (newPath, oldPath) => {
  if (!oldPath || newPath === oldPath)
    return

  if (messages.value.length > 0 && conversationRoute.value && conversationRoute.value !== newPath) {
    showRouteChangedNotice.value = true
  }
  else {
    conversationRoute.value = newPath
    viewTitle.value = 'Ayuda de Tova ERP'
    showRouteChangedNotice.value = false
  }
})

// Construir historial acotado a los últimos 6 mensajes válidos
const buildHistoryPayload = () => {
  return messages.value
    .slice(-6)
    .map(item => ({
      role: item.role,
      content: String(item.text || '').slice(0, 1000),
    }))
}

const sendMessage = async () => {
  const cleanText = draftMessage.value.trim()
  if (!cleanText || isLoading.value)
    return

  errorMessage.value = ''
  showRouteChangedNotice.value = false
  conversationRoute.value = currentRoutePath.value

  const historySnapshot = buildHistoryPayload()

  messages.value.push({
    id: `u-${Date.now()}`,
    role: 'user',
    text: cleanText,
    time: Date.now(),
    escalateToSupport: false,
  })

  draftMessage.value = ''
  isLoading.value = true
  await scrollToBottom()

  try {
    const { data } = await axios.post('/help-chat/ask', {
      route: currentRoutePath.value,
      message: cleanText.slice(0, 600),
      vertical: activeVertical.value,
      history: historySnapshot,
    })

    if (data?.view_title)
      viewTitle.value = data.view_title

    if (data?.support_url)
      supportUrl.value = data.support_url

    messages.value.push({
      id: `a-${Date.now()}`,
      role: 'assistant',
      text: data?.reply || 'No tengo esa información en la guía de esta pantalla. Contacta a Soporte Real.',
      time: Date.now(),
      escalateToSupport: Boolean(data?.escalate_to_support),
    })
  }
  catch (error) {
    const status = error?.response?.status
    if (status === 422) {
      errorMessage.value = error?.response?.data?.message || 'Revisa tu mensaje e inténtalo nuevamente.'
    }
    else if (status === 429) {
      errorMessage.value = 'Has enviado demasiadas consultas en poco tiempo. Espera un momento e intenta de nuevo.'
    }
    else {
      errorMessage.value = 'No se pudo conectar con el asistente. Por favor intenta de nuevo o contacta a Soporte Real.'
    }
  }
  finally {
    isLoading.value = false
    await scrollToBottom()
  }
}
</script>

<template>
  <div class="help-chat-widget d-print-none">
    <!-- Panel flotante del chat -->
    <VSlideYReverseTransition>
      <VCard
        v-if="isOpen"
        class="help-chat-panel d-flex flex-column elevation-10"
        rounded="lg"
      >
        <!-- Cabecera estilo .active-chat-header -->
        <div class="active-chat-header d-flex align-center text-medium-emphasis bg-surface">
          <div class="d-flex align-center flex-grow-1 overflow-hidden">
            <VBadge
              dot
              location="bottom right"
              offset-x="3"
              offset-y="0"
              color="success"
              bordered
            >
              <VAvatar
                size="38"
                variant="tonal"
                color="primary"
              >
                <VIcon
                  icon="tabler-sparkles"
                  size="20"
                />
              </VAvatar>
            </VBadge>

            <div class="flex-grow-1 ms-3 overflow-hidden">
              <div class="text-subtitle-1 font-weight-medium text-high-emphasis text-truncate">
                Asistente de Ayuda
              </div>
              <p class="text-truncate mb-0 text-caption text-medium-emphasis">
                {{ viewTitle }} · {{ currentRoutePath }}
              </p>
            </div>
          </div>

          <div class="d-flex align-center ms-2">
            <IconBtn
              v-if="messages.length"
              size="small"
              title="Limpiar conversación"
              @click="resetConversation"
            >
              <VIcon
                icon="tabler-trash"
                size="18"
              />
            </IconBtn>
            <IconBtn
              size="small"
              title="Cerrar ayuda"
              @click="isOpen = false"
            >
              <VIcon
                icon="tabler-x"
                size="20"
              />
            </IconBtn>
          </div>
        </div>

        <VDivider />

        <!-- Aviso discreto cuando cambia la ruta -->
        <div
          v-if="showRouteChangedNotice"
          class="d-flex align-center justify-space-between px-4 py-2 bg-surface border-b"
        >
          <span class="text-caption text-medium-emphasis">
            Cambiaste de pantalla. ¿Deseas reiniciar la guía?
          </span>
          <VBtn
            size="x-small"
            variant="text"
            color="primary"
            @click="resetConversation"
          >
            Reiniciar
          </VBtn>
        </div>

        <!-- Cuerpo de mensajes estilo .chat-content-container -->
        <div class="chat-content-container flex-grow-1 d-flex flex-column overflow-hidden">
          <PerfectScrollbar
            ref="chatLogPS"
            :options="{ wheelPropagation: false }"
            class="flex-grow-1"
          >
            <!-- Estado vacío estilo "Start conversation" -->
            <div
              v-if="!messages.length"
              class="d-flex flex-column align-center justify-center h-100 pa-6 text-center"
            >
              <VAvatar
                size="56"
                variant="tonal"
                color="primary"
                class="mb-3"
              >
                <VIcon
                  size="28"
                  icon="tabler-message-2"
                />
              </VAvatar>
              <div class="text-subtitle-2 font-weight-medium text-high-emphasis mb-1">
                ¿Tienes dudas sobre esta pantalla?
              </div>
              <p class="text-body-2 text-disabled mb-0">
                Respondo únicamente usando la guía oficial de la vista actual.
              </p>
            </div>

            <!-- Log de mensajes agrupados estilo ChatLog.vue -->
            <div
              v-else
              class="chat-log pa-4"
            >
              <div
                v-for="(msgGrp, groupIndex) in messageGroups"
                :key="`${msgGrp.role}-${groupIndex}`"
                class="chat-group d-flex align-start"
                :class="[
                  {
                    'flex-row-reverse': msgGrp.role === 'user',
                    'mb-4': groupIndex !== messageGroups.length - 1,
                  },
                ]"
              >
                <div
                  class="chat-avatar"
                  :class="msgGrp.role === 'user' ? 'ms-3' : 'me-3'"
                >
                  <VAvatar
                    size="30"
                    variant="tonal"
                    :color="msgGrp.role === 'user' ? 'secondary' : 'primary'"
                  >
                    <VIcon
                      :icon="msgGrp.role === 'user' ? 'tabler-user' : 'tabler-sparkles'"
                      size="16"
                    />
                  </VAvatar>
                </div>

                <div
                  class="chat-body d-inline-flex flex-column"
                  :class="msgGrp.role === 'user' ? 'align-end' : 'align-start'"
                >
                  <div
                    v-for="(item, itemIndex) in msgGrp.items"
                    :key="item.id"
                    class="chat-content py-2 px-3 elevation-2"
                    :class="[
                      msgGrp.role === 'assistant' ? 'chat-left' : 'bg-primary text-white chat-right',
                      itemIndex !== msgGrp.items.length - 1 ? 'mb-2' : 'mb-1',
                    ]"
                  >
                    <p class="mb-0 text-body-2 chat-message-text">
                      {{ item.text }}
                    </p>
                  </div>

                  <div :class="{ 'text-right': msgGrp.role === 'user' }">
                    <span class="text-xs text-disabled">
                      {{ formatTime(msgGrp.items[msgGrp.items.length - 1].time) }}
                    </span>
                  </div>
                </div>
              </div>

              <!-- Indicador de carga mientras responde la IA -->
              <div
                v-if="isLoading"
                class="d-flex align-center gap-2 mt-3"
              >
                <VAvatar
                  size="30"
                  variant="tonal"
                  color="primary"
                >
                  <VProgressCircular
                    indeterminate
                    size="16"
                    width="2"
                    color="primary"
                  />
                </VAvatar>
                <span class="text-caption text-medium-emphasis">
                  Consultando la guía de esta pantalla...
                </span>
              </div>
            </div>
          </PerfectScrollbar>

          <!-- Error visible -->
          <div
            v-if="errorMessage"
            class="px-4 pb-2"
          >
            <VAlert
              type="error"
              variant="tonal"
              density="compact"
              closable
              @click:close="errorMessage = ''"
            >
              {{ errorMessage }}
            </VAlert>
          </div>

          <!-- Acción destacada de derivación a Soporte Real -->
          <div
            v-if="lastAssistantEscalated && supportUrl"
            class="px-4 pb-2"
          >
            <VBtn
              block
              color="primary"
              variant="outlined"
              size="small"
              prepend-icon="tabler-headset"
              @click="openSupportLink(supportUrl)"
            >
              Contactar Soporte Real
            </VBtn>
          </div>

          <!-- Barra de envío estilo .chat-log-message-form -->
          <VForm
            class="chat-log-message-form px-3 pt-2 pb-2"
            @submit.prevent="sendMessage"
          >
            <VTextField
              v-model="draftMessage"
              variant="solo"
              density="compact"
              class="chat-message-input"
              placeholder="Escribe tu duda sobre esta vista..."
              maxlength="600"
              :disabled="isLoading"
              hide-details
              autofocus
              @keydown.enter.prevent="sendMessage"
            >
              <template #append-inner>
                <IconBtn
                  type="button"
                  color="primary"
                  :disabled="!canSend"
                  :loading="isLoading"
                  title="Enviar pregunta"
                  @click="sendMessage"
                >
                  <VIcon
                    icon="tabler-send"
                    size="18"
                  />
                </IconBtn>
              </template>
            </VTextField>
          </VForm>

          <!-- Pie discreto fijo para Soporte Real -->
          <div class="px-4 pb-3 d-flex align-center justify-space-between">
            <span class="text-xs text-disabled">
              Solo respuestas basadas en la guía
            </span>
            <VBtn
              v-if="supportUrl"
              variant="text"
              size="x-small"
              color="primary"
              prepend-icon="tabler-headset"
              @click="openSupportLink(supportUrl)"
            >
              Contactar Soporte Real
            </VBtn>
          </div>
        </div>
      </VCard>
    </VSlideYReverseTransition>

    <!-- Botón flotante (FAB) separado de ScrollToTop.vue -->
    <VBtn
      class="help-chat-fab elevation-6"
      color="primary"
      icon
      size="large"
      :title="isOpen ? 'Cerrar asistente de ayuda' : 'Abrir asistente de ayuda'"
      @click="togglePanel"
    >
      <VIcon
        :icon="isOpen ? 'tabler-x' : 'tabler-help'"
        size="24"
      />
    </VBtn>
  </div>
</template>

<style lang="scss">
.help-chat-widget {
  position: fixed;
  // Por encima de ScrollToTop (999) y por debajo de diálogos/overlays de Vuetify (2400)
  z-index: 1005;
  inset-block-end: 20px;
  inset-inline-end: 20px;
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 10px;
  pointer-events: none;

  > * {
    pointer-events: auto;
  }

  .help-chat-panel {
    inline-size: 370px;
    block-size: 420px;
    max-block-size: calc(100vh - 110px);
    overflow: hidden;
  }

  .active-chat-header {
    min-block-size: 64px;
    padding-inline: 1rem;
  }

  .chat-content-container {
    background-color: v-bind(chatContentContainerBg);
  }

  .chat-log {
    .chat-body {
      max-inline-size: calc(100% - 3rem);

      .chat-content {
        border-end-end-radius: 6px;
        border-end-start-radius: 6px;

        &.chat-left {
          background-color: rgb(var(--v-theme-surface));
          border-start-end-radius: 6px;
        }

        &.chat-right {
          border-start-start-radius: 6px;
        }
      }

      .chat-message-text {
        overflow-wrap: anywhere;
        white-space: pre-line;
      }
    }
  }

  .chat-message-input {
    .v-field__input {
      font-size: 0.9rem;
      line-height: 1.35rem;
    }

    .v-field__append-inner {
      align-items: center;
      padding-block-start: 0;
    }
  }

  .help-chat-fab {
    inline-size: 52px;
    block-size: 52px;
  }
}

@media (max-width: 600px) {
  .help-chat-widget {
    inset-block-end: 16px;
    inset-inline-end: 16px;

    .help-chat-panel {
      inline-size: calc(100vw - 32px);
      block-size: min(420px, calc(100vh - 110px));
    }
  }
}
</style>
