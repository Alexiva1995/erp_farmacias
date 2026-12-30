import axios from '@/plugins/axios'
import { useBrandingStore } from '@/stores/useBrandingStore'
import { defineStore } from 'pinia'
import { ref } from 'vue'

const CATALOG_TTL_MS = 5 * 60 * 1000

export const useProductCatalogStore = defineStore('productCatalog', () => {
  const laboratories = ref([])
  const origins = ref([])
  const categories = ref([])
  const groups = ref([])
  const suppliers = ref([])
  const lastFetchedAt = ref(null)
  const lastVertical = ref(null)
  const isLoading = ref(false)

  let inFlightPromise = null

  const getCurrentVertical = () => {
    const brandingStore = useBrandingStore()
    return String(brandingStore.settings?.vertical || brandingStore.settings?.business_type || 'pharmacy').toLowerCase()
  }

  const normalizeList = (payload) => {
    if (Array.isArray(payload)) {
      return payload
    }
    if (Array.isArray(payload?.data)) {
      return payload.data
    }
    return []
  }

  const isCacheValid = (currentVertical) => {
    if (!lastFetchedAt.value || lastVertical.value !== currentVertical) {
      return false
    }
    return Date.now() - lastFetchedAt.value < CATALOG_TTL_MS
  }

  /**
   * Carga los catálogos base de productos con caché en memoria (TTL 5 min)
   * y deduplicación de promesas simultáneas, adaptándose a la vertical activa.
   */
  const fetchCatalogs = async (force = false) => {
    const brandingStore = useBrandingStore()
    const currentVertical = getCurrentVertical()

    if (!force && isCacheValid(currentVertical)) {
      return
    }

    if (inFlightPromise) {
      return inFlightPromise
    }

    const isPharmacy = brandingStore.isPharmacy
    const isSaasAdmin = brandingStore.isSaasAdmin
    const enableGroups = brandingStore.settings?.enable_groups !== false

    isLoading.value = true
    inFlightPromise = (async () => {
      try {
        const requests = [
          axios.get('/categories', { params: { type: 'inventory' } }).then((res) => {
            categories.value = normalizeList(res.data)
          }),
        ]

        if (isPharmacy) {
          requests.push(
            axios.get('/origins').then((res) => {
              origins.value = normalizeList(res.data)
            })
          )
        } else {
          origins.value = []
        }

        if (!isSaasAdmin) {
          requests.push(
            axios.get('/laboratories').then((res) => {
              laboratories.value = normalizeList(res.data)
            }),
            axios.get('/suppliers', { params: { itemsPerPage: -1 } }).then((res) => {
              suppliers.value = normalizeList(res.data)
            })
          )
        } else {
          laboratories.value = []
          suppliers.value = []
        }

        if (!isSaasAdmin && enableGroups) {
          requests.push(
            axios.get('/groups/consult-all').then((res) => {
              groups.value = normalizeList(res.data)
            })
          )
        } else {
          groups.value = []
        }

        await Promise.all(requests)
        lastVertical.value = currentVertical
        lastFetchedAt.value = Date.now()
      } finally {
        isLoading.value = false
        inFlightPromise = null
      }
    })()

    return inFlightPromise
  }

  /**
   * Inserta o actualiza un laboratorio en memoria sin re-fetchear los demás catálogos.
   */
  const addLaboratory = (lab) => {
    if (!lab || !lab.id) {
      return
    }

    const existsIndex = laboratories.value.findIndex((item) => item.id === lab.id)
    if (existsIndex !== -1) {
      laboratories.value[existsIndex] = lab
      return
    }

    laboratories.value = [...laboratories.value, lab].sort((a, b) =>
      String(a.name || '').localeCompare(String(b.name || ''), 'es', { sensitivity: 'base' })
    )
  }

  /**
   * Recarga únicamente el catálogo de laboratorios.
   */
  const refreshLaboratories = async () => {
    const response = await axios.get('/laboratories')
    laboratories.value = normalizeList(response.data)
  }

  /**
   * Invalida uno o todos los catálogos cacheados.
   */
  const invalidate = (catalogKey = null) => {
    if (!catalogKey) {
      lastFetchedAt.value = null
      lastVertical.value = null
      return
    }

    if (catalogKey === 'laboratories') laboratories.value = []
    if (catalogKey === 'origins') origins.value = []
    if (catalogKey === 'categories') categories.value = []
    if (catalogKey === 'groups') groups.value = []
    if (catalogKey === 'suppliers') suppliers.value = []
    lastFetchedAt.value = null
  }

  /**
   * Búsqueda remota de laboratorios por nombre con límite configurable.
   */
  const searchLaboratories = async (q, limit = 30, onlyWithStock = false) => {
    const term = String(q || '').trim()
    if (!term && !onlyWithStock) {
      return laboratories.value
    }

    const params = { limit }
    if (term) params.q = term
    if (onlyWithStock) params.onlyWithStock = 1

    const response = await axios.get('/laboratories', { params })

    return normalizeList(response.data)
  }

  /**
   * Obtiene únicamente laboratorios que tienen al menos 1 unidad en inventario.
   */
  const fetchLaboratoriesWithStock = async () => {
    const response = await axios.get('/laboratories', {
      params: { onlyWithStock: 1 },
    })

    return normalizeList(response.data)
  }

  /**
   * Búsqueda remota de grupos de productos por nombre con límite configurable.
   */
  const searchGroups = async (q, limit = 30) => {
    const term = String(q || '').trim()
    if (!term) {
      return groups.value
    }

    const response = await axios.get('/groups/consult-all', {
      params: { q: term, limit },
    })

    return normalizeList(response.data)
  }

  return {
    laboratories,
    origins,
    categories,
    groups,
    suppliers,
    lastFetchedAt,
    isLoading,
    fetchCatalogs,
    addLaboratory,
    refreshLaboratories,
    invalidate,
    searchLaboratories,
    fetchLaboratoriesWithStock,
    searchGroups,
  }
})
