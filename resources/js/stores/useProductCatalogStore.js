import axios from '@/plugins/axios'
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
  const isLoading = ref(false)

  let inFlightPromise = null

  const normalizeList = (payload) => {
    if (Array.isArray(payload)) {
      return payload
    }
    if (Array.isArray(payload?.data)) {
      return payload.data
    }
    return []
  }

  const isCacheValid = () => {
    if (!lastFetchedAt.value) {
      return false
    }
    return Date.now() - lastFetchedAt.value < CATALOG_TTL_MS
  }

  /**
   * Carga los catálogos base de productos con caché en memoria (TTL 5 min)
   * y deduplicación de promesas simultáneas.
   */
  const fetchCatalogs = async (force = false) => {
    if (!force && isCacheValid()) {
      return
    }

    if (inFlightPromise) {
      return inFlightPromise
    }

    isLoading.value = true
    inFlightPromise = (async () => {
      try {
        const [
          labResponse,
          originResponse,
          categoryResponse,
          groupsResponse,
          suppliersResponse,
        ] = await Promise.all([
          axios.get('/laboratories'),
          axios.get('/origins'),
          axios.get('/categories', { params: { type: 'inventory' } }),
          axios.get('/groups/consult-all'),
          axios.get('/suppliers', { params: { itemsPerPage: -1 } }),
        ])

        laboratories.value = normalizeList(labResponse.data)
        origins.value = normalizeList(originResponse.data)
        categories.value = normalizeList(categoryResponse.data)
        groups.value = normalizeList(groupsResponse.data)
        suppliers.value = normalizeList(suppliersResponse.data)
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
  const searchLaboratories = async (q, limit = 30) => {
    const term = String(q || '').trim()
    if (!term) {
      return laboratories.value
    }

    const response = await axios.get('/laboratories', {
      params: { q: term, limit },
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
    searchGroups,
  }
})
