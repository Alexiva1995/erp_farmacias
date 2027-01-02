<script setup>
import { ref, reactive, computed, onMounted, onUnmounted, watch } from 'vue'
import { useTheme } from 'vuetify'
import axios from '@axios'
import { toast } from '@/plugins/sweetalert'
import SaasGoogleMapsConfigDrawer from '@/components/saas/SaasGoogleMapsConfigDrawer.vue'
import SaasLeadLocationDialog from '@/components/saas/SaasLeadLocationDialog.vue'

definePage({
  meta: {
    requiresAuth: true,
  },
})

const theme = useTheme()

// Estado general de UI y configuración
const activeTab = ref('search')
const configDrawerOpen = ref(false)
const isLoadingConfig = ref(false)
const isMapReady = ref(false)
const mapLoadError = ref(null)
const mapConfig = reactive({
  enabled: false,
  has_server_key: false,
  has_browser_key: false,
  map_api_key: null,
  default_country: 'VE',
  default_city: 'San Cristóbal, Táchira',
})

// Referencias del mapa Google Maps
const mapContainerRef = ref(null)
let mapInstance = null
let markersList = []
let polylineInstance = null
let googleMapsPromise = null
let autocompleteService = null
let geocoderService = null
let cityDebounceTimer = null
const selectedPin = ref(null)

// Pestaña 1: Buscar en Google Maps
const searchForm = reactive({
  city: 'San Cristóbal, Táchira',
  query: 'Farmacia',
})
const citySuggestions = ref([])
const isLoadingCitySuggestions = ref(false)
const isSearchingPlaces = ref(false)
const placesResults = ref([])
const nextPageToken = ref(null)
const resultsFromCache = ref(false)
const importingPlaceId = ref(null)

// Pestaña 2: Leads en mapa
const sellers = ref([])
const leadsPins = ref([])
const leadsTotal = ref(0)
const leadsPage = ref(1)
const leadsLastPage = ref(1)
const isLoadingLeads = ref(false)
const isLoadingMoreLeads = ref(false)
const geocodingLeadId = ref(null)
const isGeocodingAll = ref(false)
const cancelGeocodeAll = ref(false)
const geocodeProgress = reactive({
  done: 0,
  total: 0,
  located: 0,
  failed: 0,
})
const leadFilters = reactive({
  city: '',
  status: 'all',
  seller_id: 'all',
})

const sellerFilterOptions = computed(() => [
  { title: 'Todos los vendedores', value: 'all' },
  ...sellers.value.map(seller => ({
    title: seller.name,
    value: seller.id,
  })),
])

const statusOptions = [
  { title: 'Todos los estados', value: 'all' },
  { title: 'Sin contactar', value: 'sin_contactar' },
  { title: 'Visitado', value: 'visitado' },
  { title: 'Contactado', value: 'contactado' },
  { title: 'En seguimiento', value: 'en_seguimiento' },
  { title: 'Demo agendada', value: 'demo_agendada' },
  { title: 'Cliente', value: 'cliente' },
  { title: 'Descartado', value: 'descartado' },
]

// Mapa de token semántico de Vuetify por estado (sin hex quemados)
const resolveStatusPinColor = status => {
  const colors = themeColors.value
  const map = {
    sin_contactar: colors['grey-600'],
    visitado: colors.primary,
    contactado: colors.secondary,
    en_seguimiento: colors.warning,
    demo_agendada: colors.info,
    cliente: colors.success,
    descartado: colors.error,
  }

  return map[status] || colors['grey-500'] || colors['on-surface']
}

const mapLegendItems = computed(() => [
  { label: 'Sin contactar', color: resolveStatusPinColor('sin_contactar') },
  { label: 'Visitado', color: resolveStatusPinColor('visitado') },
  { label: 'Contactado', color: resolveStatusPinColor('contactado') },
  { label: 'En seguimiento', color: resolveStatusPinColor('en_seguimiento') },
  { label: 'Demo agendada', color: resolveStatusPinColor('demo_agendada') },
  { label: 'Cliente', color: resolveStatusPinColor('cliente') },
  { label: 'Descartado', color: resolveStatusPinColor('descartado') },
])

// Pestaña 3: Rutas planificadas y ruta activa
const savedRoutes = ref([])
const isLoadingRoutes = ref(false)
const isSavingRoute = ref(false)
const isOptimizingRoute = ref(false)
const isAutoGeneratingRoutes = ref(false)
const selectedRouteId = ref(null)

const activeRoute = reactive({
  id: null,
  name: '',
  planned_date: new Date().toISOString().slice(0, 10),
  seller_id: null,
  city: 'San Cristóbal, Táchira',
  status: 'draft',
  origin_address: '',
  origin_lat: null,
  origin_lng: null,
  total_distance_meters: null,
  total_duration_seconds: null,
  encoded_polyline: null,
  google_maps_share_url: null,
  notes: '',
  stops: [],
})

// Modal corto de check-in de parada
const checkInDialog = ref(false)
const isSubmittingCheckIn = ref(false)
const checkInTargetStop = ref(null)
const checkInForm = reactive({
  visited_at: '',
  notes: '',
})

// Supervisión y corrección manual de ubicaciones
const isLoadingAudit = ref(false)
const auditFilter = ref('out_of_city')
const auditCity = ref('')
const auditMaxDistanceKm = ref(25)
const auditData = reactive({
  city: null,
  max_distance_km: 25,
  median_center: null,
  counts: {
    total: 0,
    geolocated: 0,
    out_of_city: 0,
    duplicate_coords: 0,
    missing_coords: 0,
    total_alerts: 0,
  },
  out_of_city: [],
  duplicate_coords: [],
  missing_coords: [],
})

const locationDialogOpen = ref(false)
const locationTargetLead = ref(null)
const pickedCoordsForDialog = ref(null)
const isPickingLocationOnMap = ref(false)

const outOfCityLeadIds = computed(() => new Set(auditData.out_of_city.map(item => item.id)))
const duplicateLeadIds = computed(() => new Set(auditData.duplicate_coords.map(item => item.id)))

const auditFilteredItems = computed(() => {
  if (auditFilter.value === 'duplicate_coords')
    return auditData.duplicate_coords
  if (auditFilter.value === 'missing_coords')
    return auditData.missing_coords

  return auditData.out_of_city
})

const getStopAlertType = stop => {
  if (!stop?.lead_id)
    return null
  if (outOfCityLeadIds.value.has(stop.lead_id))
    return 'out_of_city'
  if (duplicateLeadIds.value.has(stop.lead_id))
    return 'duplicate_coords'

  return null
}

// Valores derivados
const isDarkTheme = computed(() => Boolean(theme.global.current.value.dark))

const themeColors = computed(() => theme.global.current.value.colors || {})

const stopsCount = computed(() => activeRoute.stops.length)

const visitedStopsCount = computed(() => activeRoute.stops.filter(s => s.status === 'visited').length)

const meetsPerDiemGoal = computed(() => stopsCount.value >= 5)

const formattedDistance = computed(() => {
  if (!activeRoute.total_distance_meters)
    return null

  const km = activeRoute.total_distance_meters / 1000

  return `${km.toFixed(1)} km`
})

const formattedDuration = computed(() => {
  if (!activeRoute.total_duration_seconds)
    return null

  const totalMinutes = Math.round(activeRoute.total_duration_seconds / 60)
  if (totalMinutes < 60)
    return `${totalMinutes} min`

  const hours = Math.floor(totalMinutes / 60)
  const minutes = totalMinutes % 60

  return `${hours} h ${minutes} min`
})

const routeOptions = computed(() => savedRoutes.value.map(route => ({
  title: route.name,
  value: route.id,
})))

const stopWord = computed(() => (stopsCount.value === 1 ? 'parada' : 'paradas'))

const activeRoutePlaceIds = computed(() => new Set(
  activeRoute.stops.map(s => s.google_place_id).filter(Boolean),
))

const activeRouteLeadIds = computed(() => new Set(
  activeRoute.stops.map(s => s.lead_id).filter(Boolean),
))

const isPlaceInRoute = place => Boolean(
  (place?.google_place_id && activeRoutePlaceIds.value.has(place.google_place_id))
  || (place?.lead_id && activeRouteLeadIds.value.has(place.lead_id)),
)

const isLeadInRoute = lead => Boolean(
  (lead?.id && activeRouteLeadIds.value.has(lead.id))
  || (lead?.google_place_id && activeRoutePlaceIds.value.has(lead.google_place_id)),
)

const pendingGeocodeLeads = computed(() => leadsPins.value.filter(
  lead => lead.latitude == null || lead.longitude == null,
))

const geolocatedLeadsCount = computed(() => leadsPins.value.length - pendingGeocodeLeads.value.length)

const hasMoreLeads = computed(() => leadsPage.value < leadsLastPage.value)

const remainingLeadsCount = computed(() => Math.max(0, (leadsTotal.value || 0) - leadsPins.value.length))

const placesAlreadyLeadCount = computed(() => placesResults.value.filter(
  place => place.already_lead,
).length)

// Decodificador de polyline de Google Routes API sin dependencias externas
const decodePolyline = encoded => {
  if (!encoded || typeof encoded !== 'string')
    return []

  const points = []
  let index = 0
  let lat = 0
  let lng = 0

  while (index < encoded.length) {
    let result = 0
    let shift = 0
    let byte

    do {
      byte = encoded.charCodeAt(index++) - 63
      result |= (byte & 0x1f) << shift
      shift += 5
    } while (byte >= 0x20)

    lat += (result & 1) !== 0 ? ~(result >> 1) : result >> 1
    result = 0
    shift = 0

    do {
      byte = encoded.charCodeAt(index++) - 63
      result |= (byte & 0x1f) << shift
      shift += 5
    } while (byte >= 0x20)

    lng += (result & 1) !== 0 ? ~(result >> 1) : result >> 1
    points.push({ lat: lat / 1e5, lng: lng / 1e5 })
  }

  return points
}

// Carga dinámica del SDK de Google Maps JS usando la clave del endpoint seguro
const loadGoogleMapsScript = apiKey => {
  if (window.google?.maps)
    return Promise.resolve(window.google.maps)

  if (googleMapsPromise)
    return googleMapsPromise

  googleMapsPromise = new Promise((resolve, reject) => {
    const script = document.createElement('script')

    script.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(apiKey)}&libraries=geometry,places`
    script.async = true
    script.defer = true
    script.onload = () => resolve(window.google.maps)
    script.onerror = () => {
      googleMapsPromise = null
      reject(new Error('No se pudo cargar Google Maps JS API.'))
    }
    document.head.appendChild(script)
  })

  return googleMapsPromise
}

const initMap = async () => {
  if (!mapConfig.enabled || !mapConfig.map_api_key || !mapContainerRef.value)
    return

  mapLoadError.value = null
  try {
    const maps = await loadGoogleMapsScript(mapConfig.map_api_key)

    mapInstance = new maps.Map(mapContainerRef.value, {
      center: { lat: 7.7669, lng: -72.225 },
      zoom: 13,
      mapTypeControl: false,
      streetViewControl: false,
      fullscreenControl: true,
      colorScheme: isDarkTheme.value ? 'DARK' : 'LIGHT',
    })
    isMapReady.value = true
    if (maps.places?.AutocompleteService)
      autocompleteService = new maps.places.AutocompleteService()
    if (maps.Geocoder)
      geocoderService = new maps.Geocoder()
    mapInstance.addListener('click', event => {
      if (!isPickingLocationOnMap.value || !event?.latLng)
        return

      pickedCoordsForDialog.value = {
        lat: event.latLng.lat(),
        lng: event.latLng.lng(),
      }
      isPickingLocationOnMap.value = false
      locationDialogOpen.value = true
      toast.success('Coordenadas capturadas del mapa.')
    })
    renderMarkersAndPolyline(false)
  } catch (error) {
    isMapReady.value = false
    mapLoadError.value = error?.message || 'Error al inicializar el mapa.'
  }
}

const clearOverlays = () => {
  markersList.forEach(marker => marker.setMap(null))
  markersList = []
  if (polylineInstance) {
    polylineInstance.setMap(null)
    polylineInstance = null
  }
}

const centerMapOnCity = cityName => {
  if (!geocoderService || !mapInstance || !cityName || !cityName.trim())
    return Promise.resolve(false)

  return new Promise(resolve => {
    const request = { address: cityName.trim() }
    if (mapConfig.default_country)
      request.componentRestrictions = { country: mapConfig.default_country.toUpperCase() }

    geocoderService.geocode(request, (results, status) => {
      if (status === 'OK' && results?.[0]?.geometry?.location) {
        const loc = results[0].geometry.location
        if (results[0].geometry.viewport)
          mapInstance.fitBounds(results[0].geometry.viewport)
        else {
          mapInstance.setCenter(loc)
          mapInstance.setZoom(13)
        }
        resolve(true)
      } else {
        resolve(false)
      }
    })
  })
}

const fetchCitySuggestions = input => {
  if (cityDebounceTimer)
    clearTimeout(cityDebounceTimer)

  const trimmed = (input || '').trim()
  if (trimmed.length < 2 || !mapConfig.enabled) {
    citySuggestions.value = []
    return
  }

  cityDebounceTimer = setTimeout(async () => {
    isLoadingCitySuggestions.value = true
    try {
      const { data } = await axios.get('/central/saas/growth/maps/cities/autocomplete', {
        params: { input: trimmed },
      })
      const list = Array.isArray(data?.data) ? data.data : []

      citySuggestions.value = list.map(item => item.description).filter(Boolean)
    } catch {
      citySuggestions.value = []
    } finally {
      isLoadingCitySuggestions.value = false
    }
  }, 250)
}

const onCitySelected = async value => {
  if (typeof value === 'string' && value.trim()) {
    await centerMapOnCity(value)
  }
}

const renderMarkersAndPolyline = (fitToBounds = false) => {
  if (!mapInstance || !window.google?.maps)
    return

  clearOverlays()

  const maps = window.google.maps
  const bounds = new maps.LatLngBounds()
  let hasAnyPoint = false

  const primaryColor = themeColors.value.primary
  const successColor = themeColors.value.success
  const warningColor = themeColors.value.warning
  const surfaceColor = themeColors.value.surface
  const onSurfaceColor = themeColors.value['on-surface']
  const neutralPinColor = themeColors.value['grey-400'] || onSurfaceColor

  const stopPlaceIds = new Set(activeRoute.stops.map(s => s.google_place_id).filter(Boolean))
  const stopLeadIds = new Set(activeRoute.stops.map(s => s.lead_id).filter(Boolean))

  // 1. Pines de resultados de búsqueda en Google Maps
  placesResults.value.forEach(place => {
    if (place.latitude == null || place.longitude == null)
      return
    if (stopPlaceIds.has(place.google_place_id))
      return

    const position = { lat: Number(place.latitude), lng: Number(place.longitude) }
    const pinColor = place.already_lead
      ? resolveStatusPinColor(place.lead_status)
      : neutralPinColor

    const marker = new maps.Marker({
      position,
      map: mapInstance,
      title: place.name,
      icon: {
        path: maps.SymbolPath.CIRCLE,
        scale: 8,
        fillColor: pinColor,
        fillOpacity: 0.9,
        strokeColor: surfaceColor,
        strokeWeight: 2,
      },
    })

    marker.addListener('click', () => {
      selectedPin.value = { type: 'place', data: place }
    })
    markersList.push(marker)
    bounds.extend(position)
    hasAnyPoint = true
  })

  // 2. Pines de leads existentes geolocalizados
  leadsPins.value.forEach(lead => {
    if (lead.latitude == null || lead.longitude == null)
      return
    if (stopLeadIds.has(lead.id))
      return

    const position = { lat: Number(lead.latitude), lng: Number(lead.longitude) }
    const marker = new maps.Marker({
      position,
      map: mapInstance,
      title: lead.pharmacy_name,
      icon: {
        path: maps.SymbolPath.CIRCLE,
        scale: 7,
        fillColor: resolveStatusPinColor(lead.status),
        fillOpacity: 0.95,
        strokeColor: surfaceColor,
        strokeWeight: 2,
      },
    })

    marker.addListener('click', () => {
      selectedPin.value = { type: 'lead', data: lead }
    })
    markersList.push(marker)
    bounds.extend(position)
    hasAnyPoint = true
  })

  // 3. Pines numerados de la ruta activa
  activeRoute.stops.forEach((stop, index) => {
    if (stop.latitude == null || stop.longitude == null)
      return

    const position = { lat: Number(stop.latitude), lng: Number(stop.longitude) }
    const isVisited = stop.status === 'visited'
    const marker = new maps.Marker({
      position,
      map: mapInstance,
      title: `${index + 1}. ${stop.place_name}`,
      zIndex: 1000 + index,
      label: {
        text: String(index + 1),
        color: surfaceColor,
        fontWeight: '600',
        fontSize: '12px',
      },
      icon: {
        path: maps.SymbolPath.CIRCLE,
        scale: 13,
        fillColor: isVisited ? successColor : primaryColor,
        fillOpacity: 1,
        strokeColor: surfaceColor,
        strokeWeight: 2,
      },
    })

    marker.addListener('click', () => {
      selectedPin.value = { type: 'stop', data: stop, order: index + 1 }
    })
    markersList.push(marker)
    bounds.extend(position)
    hasAnyPoint = true
  })

  // 4. Polilínea de ruta optimizada
  if (activeRoute.encoded_polyline) {
    const path = decodePolyline(activeRoute.encoded_polyline)
    if (path.length > 1) {
      polylineInstance = new maps.Polyline({
        path,
        geodesic: true,
        strokeColor: primaryColor,
        strokeOpacity: 0.85,
        strokeWeight: 4,
        map: mapInstance,
      })
      path.forEach(pt => bounds.extend(pt))
      hasAnyPoint = true
    }
  } else if (activeRoute.stops.length > 1) {
    const simplePath = activeRoute.stops
      .filter(s => s.latitude != null && s.longitude != null)
      .map(s => ({ lat: Number(s.latitude), lng: Number(s.longitude) }))

    if (simplePath.length > 1) {
      polylineInstance = new maps.Polyline({
        path: simplePath,
        geodesic: true,
        strokeColor: primaryColor,
        strokeOpacity: 0.45,
        strokeWeight: 3,
        map: mapInstance,
      })
    }
  }

  if (fitToBounds && hasAnyPoint)
    mapInstance.fitBounds(bounds, 48)
}

// Carga de datos iniciales
const fetchMapConfig = async () => {
  isLoadingConfig.value = true
  try {
    const { data } = await axios.get('/central/saas/growth/maps/config')
    const cfg = data?.data || {}

    Object.assign(mapConfig, cfg)
    if (cfg.default_city) {
      searchForm.city = cfg.default_city
      if (!activeRoute.id)
        activeRoute.city = cfg.default_city
    }

    if (cfg.enabled && cfg.map_api_key)
      await initMap()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar la configuración de Google Maps.')
  } finally {
    isLoadingConfig.value = false
  }
}

const fetchSellers = async () => {
  try {
    const { data } = await axios.get('/central/saas/sellers')

    sellers.value = data?.data || []
  } catch {
    sellers.value = []
  }
}

const fetchLeadsPins = async (append = false) => {
  const nextPage = append === true ? leadsPage.value + 1 : 1
  if (append === true) {
    if (isLoadingMoreLeads.value || !hasMoreLeads.value)
      return
    isLoadingMoreLeads.value = true
  } else {
    isLoadingLeads.value = true
  }

  try {
    const { data } = await axios.get('/central/saas/growth/maps/leads-pins', {
      params: {
        city: leadFilters.city || undefined,
        status: leadFilters.status !== 'all' ? leadFilters.status : undefined,
        seller_id: leadFilters.seller_id && leadFilters.seller_id !== 'all' ? leadFilters.seller_id : undefined,
        page: nextPage,
        per_page: 100,
      },
    })

    const incoming = data?.data || []
    if (append === true) {
      const existingIds = new Set(leadsPins.value.map(item => item.id))
      const uniqueIncoming = incoming.filter(item => !existingIds.has(item.id))

      leadsPins.value = [...leadsPins.value, ...uniqueIncoming]
    } else {
      leadsPins.value = incoming
    }

    leadsPage.value = Number(data?.meta?.current_page ?? nextPage)
    leadsLastPage.value = Number(data?.meta?.last_page ?? nextPage)
    leadsTotal.value = Number(data?.meta?.total ?? leadsPins.value.length)
    renderMarkersAndPolyline(false)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudieron cargar los leads del mapa.')
  } finally {
    isLoadingLeads.value = false
    isLoadingMoreLeads.value = false
  }
}

const fetchSavedRoutes = async () => {
  isLoadingRoutes.value = true
  try {
    const { data } = await axios.get('/central/saas/growth/maps/routes', { params: { per_page: 50 } })

    savedRoutes.value = data?.data || []
  } catch {
    savedRoutes.value = []
  } finally {
    isLoadingRoutes.value = false
  }
}

const fetchAuditData = async cityOverride => {
  isLoadingAudit.value = true
  const targetCity = typeof cityOverride === 'string'
    ? cityOverride
    : (auditCity.value || activeRoute.city || leadFilters.city || searchForm.city || '')

  try {
    const { data } = await axios.get('/central/saas/growth/maps/audit', {
      params: {
        city: targetCity.trim() || undefined,
        max_distance_km: Number(auditMaxDistanceKm.value) || 25,
      },
    })

    if (data?.data) {
      Object.assign(auditData, data.data)
    }
  } catch {
    // Mantener silencioso en carga inicial si aún no hay mapa configurado
  } finally {
    isLoadingAudit.value = false
  }
}

const openLocationDialog = item => {
  pickedCoordsForDialog.value = null
  locationTargetLead.value = item
  locationDialogOpen.value = true
}

const startPickOnMap = lead => {
  locationTargetLead.value = lead
  isPickingLocationOnMap.value = true
  toast.info('Haz clic en el punto exacto del mapa para ubicar este lead.')
}

const handleLocationSaved = async () => {
  await Promise.all([
    fetchAuditData(),
    fetchLeadsPins(false),
    fetchSavedRoutes(),
  ])
  if (activeRoute.id)
    await loadRouteById(activeRoute.id)
}

// Acciones de búsqueda en Google Maps
const searchPlaces = async (append = false) => {
  if (!searchForm.city.trim()) {
    toast.warning('Indica una ciudad para buscar.')

    return
  }

  isSearchingPlaces.value = true
  try {
    const { data } = await axios.get('/central/saas/growth/maps/places/search', {
      params: {
        city: searchForm.city.trim(),
        query: searchForm.query.trim() || 'farmacia',
        page_token: append ? nextPageToken.value : undefined,
      },
    })

    const result = data?.data || {}
    const items = result.places || []

    placesResults.value = append ? [...placesResults.value, ...items] : items
    nextPageToken.value = result.next_page_token || null
    resultsFromCache.value = Boolean(result.cached)
    renderMarkersAndPolyline(false)
    if (!append) {
      const centered = await centerMapOnCity(searchForm.city.trim())
      if (!centered && mapInstance && items.length > 0 && items[0].latitude != null && items[0].longitude != null) {
        mapInstance.setCenter({ lat: Number(items[0].latitude), lng: Number(items[0].longitude) })
        mapInstance.setZoom(13)
      }
    }
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo consultar Google Places API.')
  } finally {
    isSearchingPlaces.value = false
  }
}

const importPlaceAsLead = async place => {
  importingPlaceId.value = place.google_place_id
  try {
    const { data } = await axios.post('/central/saas/growth/maps/places/import-lead', {
      google_place_id: place.google_place_id,
      name: place.name,
      address: place.address,
      city: searchForm.city,
      phone: place.phone,
      latitude: place.latitude,
      longitude: place.longitude,
      google_maps_url: place.google_maps_url,
      seller_id: activeRoute.seller_id || null,
    })

    const newLead = data?.data

    place.already_lead = true
    place.lead_id = newLead?.id || null
    place.lead_status = newLead?.status || 'sin_contactar'
    place.lead_status_label = newLead?.status_label || 'Sin contactar'
    toast.success('Lugar convertido en potencial cliente.')
    await fetchLeadsPins()
    renderMarkersAndPolyline()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo importar el lugar como lead.')
  } finally {
    importingPlaceId.value = null
  }
}

const geocodeAllPendingLeads = async () => {
  const targets = [...pendingGeocodeLeads.value]
  if (!targets.length)
    return

  isGeocodingAll.value = true
  cancelGeocodeAll.value = false
  geocodeProgress.done = 0
  geocodeProgress.total = targets.length
  geocodeProgress.located = 0
  geocodeProgress.failed = 0

  for (const lead of targets) {
    if (cancelGeocodeAll.value)
      break

    geocodingLeadId.value = lead.id
    try {
      const { data } = await axios.post(`/central/saas/growth/maps/leads/${lead.id}/geocode`)
      const updated = data?.data

      if (updated) {
        Object.assign(lead, updated)
        geocodeProgress.located += 1
        renderMarkersAndPolyline(false)
      }
    } catch {
      geocodeProgress.failed += 1
    } finally {
      geocodeProgress.done += 1
    }
  }

  geocodingLeadId.value = null
  isGeocodingAll.value = false

  if (cancelGeocodeAll.value) {
    toast.warning(`Proceso detenido: ${geocodeProgress.located} ubicados, ${geocodeProgress.failed} sin coincidencia.`)
  } else {
    toast.success(`Geocodificación finalizada: ${geocodeProgress.located} ubicados, ${geocodeProgress.failed} sin coincidencia.`)
  }
}

const geocodeExistingLead = async lead => {
  geocodingLeadId.value = lead.id
  try {
    const { data } = await axios.post(`/central/saas/growth/maps/leads/${lead.id}/geocode`)
    const updated = data?.data

    if (updated) {
      Object.assign(lead, updated)
      toast.success('Lead ubicado en el mapa.')
      renderMarkersAndPolyline()
    }
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se encontraron coordenadas para este lead.')
  } finally {
    geocodingLeadId.value = null
  }
}

// Gestión de paradas y rutas
const createNewRoute = () => {
  selectedRouteId.value = null
  Object.assign(activeRoute, {
    id: null,
    name: `Ruta ${searchForm.city.split(',')[0] || 'Comercial'} - ${new Date().toISOString().slice(0, 10)}`,
    planned_date: new Date().toISOString().slice(0, 10),
    seller_id: null,
    city: searchForm.city || mapConfig.default_city,
    status: 'draft',
    origin_address: '',
    origin_lat: null,
    origin_lng: null,
    total_distance_meters: null,
    total_duration_seconds: null,
    encoded_polyline: null,
    google_maps_share_url: null,
    notes: '',
    stops: [],
  })
  activeTab.value = 'route'
  selectedPin.value = null
  renderMarkersAndPolyline()
}

const loadRouteById = async routeId => {
  if (!routeId)
    return

  try {
    const { data } = await axios.get(`/central/saas/growth/maps/routes/${routeId}`)
    const route = data?.data

    if (!route)
      return

    Object.assign(activeRoute, {
      id: route.id,
      name: route.name,
      planned_date: route.planned_date,
      seller_id: route.seller_id,
      city: route.city || '',
      status: route.status,
      origin_address: route.origin_address || '',
      origin_lat: route.origin_lat,
      origin_lng: route.origin_lng,
      total_distance_meters: route.total_distance_meters,
      total_duration_seconds: route.total_duration_seconds,
      encoded_polyline: route.encoded_polyline,
      google_maps_share_url: route.google_maps_share_url,
      notes: route.notes || '',
      stops: (route.stops || []).map(stop => ({ ...stop })),
    })
    renderMarkersAndPolyline(true)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al cargar la ruta seleccionada.')
  }
}

const addPlaceToRoute = place => {
  const exists = activeRoute.stops.some(
    s => s.google_place_id && s.google_place_id === place.google_place_id,
  )

  if (exists) {
    toast.warning('Este lugar ya está agregado a la ruta activa.')

    return
  }

  activeRoute.stops.push({
    id: null,
    lead_id: place.lead_id || null,
    google_place_id: place.google_place_id,
    place_name: place.name,
    address: place.address || null,
    phone: place.phone || null,
    latitude: Number(place.latitude),
    longitude: Number(place.longitude),
    stop_order: activeRoute.stops.length + 1,
    status: 'pending',
    notes: '',
  })
  activeRoute.encoded_polyline = null
  toast.success(`${place.name} agregado a la ruta.`)
  renderMarkersAndPolyline()
}

const addLeadToRoute = lead => {
  if (lead.latitude == null || lead.longitude == null) {
    toast.warning('Primero ubica este lead en el mapa para agregarlo a la ruta.')

    return
  }

  const exists = activeRoute.stops.some(s => s.lead_id && s.lead_id === lead.id)

  if (exists) {
    toast.warning('Este lead ya está en la ruta activa.')

    return
  }

  activeRoute.stops.push({
    id: null,
    lead_id: lead.id,
    google_place_id: lead.google_place_id || null,
    place_name: lead.pharmacy_name,
    address: lead.address || null,
    phone: lead.phone || null,
    latitude: Number(lead.latitude),
    longitude: Number(lead.longitude),
    stop_order: activeRoute.stops.length + 1,
    status: 'pending',
    notes: '',
  })
  activeRoute.encoded_polyline = null
  toast.success(`${lead.pharmacy_name} agregado a la ruta.`)
  renderMarkersAndPolyline()
}

const moveStop = (index, direction) => {
  const target = index + direction
  if (target < 0 || target >= activeRoute.stops.length)
    return

  const temp = activeRoute.stops[index]

  activeRoute.stops[index] = activeRoute.stops[target]
  activeRoute.stops[target] = temp
  activeRoute.stops.forEach((stop, i) => {
    stop.stop_order = i + 1
  })
  activeRoute.encoded_polyline = null
  renderMarkersAndPolyline()
}

const removeStop = index => {
  activeRoute.stops.splice(index, 1)
  activeRoute.stops.forEach((stop, i) => {
    stop.stop_order = i + 1
  })
  activeRoute.encoded_polyline = null
  renderMarkersAndPolyline()
}

const saveRoute = async () => {
  if (!activeRoute.name.trim()) {
    activeRoute.name = `Ruta ${activeRoute.city || 'Comercial'} - ${activeRoute.planned_date}`
  }

  isSavingRoute.value = true
  try {
    const payload = {
      name: activeRoute.name.trim(),
      planned_date: activeRoute.planned_date,
      seller_id: activeRoute.seller_id || null,
      city: activeRoute.city || null,
      status: activeRoute.status || 'draft',
      origin_address: activeRoute.origin_address || null,
      origin_lat: activeRoute.origin_lat,
      origin_lng: activeRoute.origin_lng,
      notes: activeRoute.notes || null,
      stops: activeRoute.stops.map((stop, idx) => ({
        id: stop.id || undefined,
        lead_id: stop.lead_id || null,
        google_place_id: stop.google_place_id || null,
        place_name: stop.place_name,
        address: stop.address || null,
        phone: stop.phone || null,
        latitude: Number(stop.latitude),
        longitude: Number(stop.longitude),
        stop_order: idx + 1,
        status: stop.status || 'pending',
        notes: stop.notes || null,
      })),
    }

    const { data } = activeRoute.id
      ? await axios.put(`/central/saas/growth/maps/routes/${activeRoute.id}`, payload)
      : await axios.post('/central/saas/growth/maps/routes', payload)

    const saved = data?.data

    if (saved) {
      activeRoute.id = saved.id
      selectedRouteId.value = saved.id
      activeRoute.google_maps_share_url = saved.google_maps_share_url
      activeRoute.stops = (saved.stops || []).map(s => ({ ...s }))
    }

    toast.success('Ruta guardada correctamente.')
    await fetchSavedRoutes()
    renderMarkersAndPolyline()
    return saved
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo guardar la ruta.')
    return null
  } finally {
    isSavingRoute.value = false
  }
}

const optimizeRoute = async () => {
  if (activeRoute.stops.length === 0) {
    toast.warning('Agrega al menos una parada para optimizar.')

    return
  }

  isOptimizingRoute.value = true
  try {
    // Asegurar que la ruta exista y tenga sincronizadas las paradas antes de optimizar
    const saved = await saveRoute()
    if (!saved?.id)
      return

    const { data } = await axios.post(`/central/saas/growth/maps/routes/${saved.id}/optimize`, {
      origin_lat: activeRoute.origin_lat || undefined,
      origin_lng: activeRoute.origin_lng || undefined,
      origin_address: activeRoute.origin_address || undefined,
    })

    const optimized = data?.data

    if (optimized) {
      Object.assign(activeRoute, {
        total_distance_meters: optimized.total_distance_meters,
        total_duration_seconds: optimized.total_duration_seconds,
        encoded_polyline: optimized.encoded_polyline,
        google_maps_share_url: optimized.google_maps_share_url,
        stops: (optimized.stops || []).map(s => ({ ...s })),
      })
      toast.success('Ruta optimizada y enlace de Google Maps actualizado.')
      renderMarkersAndPolyline(true)
    }
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo optimizar la ruta.')
  } finally {
    isOptimizingRoute.value = false
  }
}

const openInGoogleMaps = url => {
  const targetUrl = typeof url === 'string' && url ? url : activeRoute.google_maps_share_url
  if (!targetUrl) {
    toast.warning('Guarda u optimiza la ruta para generar el enlace de Google Maps.')

    return
  }

  window.open(targetUrl, '_blank', 'noopener,noreferrer')
}

const copyToClipboard = async (text, successMessage = 'Enlace copiado al portapapeles.') => {
  if (!text) {
    toast.warning('No hay enlace disponible para copiar.')

    return
  }

  try {
    await navigator.clipboard.writeText(text)
    toast.success(successMessage)
  } catch {
    toast.error('No se pudo copiar al portapapeles.')
  }
}

const copyAllRoutesLinks = async () => {
  const withUrl = savedRoutes.value.filter(r => r.google_maps_share_url)
  if (!withUrl.length) {
    toast.warning('No hay rutas guardadas con enlace de Google Maps.')

    return
  }

  const lines = withUrl.map(r => `• ${r.name} (${r.stops_count || 0} paradas)\n${r.google_maps_share_url}`)

  await copyToClipboard(lines.join('\n\n'), `${withUrl.length} enlaces copiados para compartir.`)
}

// Distancia aproximada Haversine en kilómetros entre dos coordenadas
const haversineKm = (a, b) => {
  const toRad = deg => (deg * Math.PI) / 180
  const R = 6371
  const dLat = toRad(b.latitude - a.latitude)
  const dLng = toRad(b.longitude - a.longitude)
  const lat1 = toRad(a.latitude)
  const lat2 = toRad(b.latitude)
  const sinDLat = Math.sin(dLat / 2)
  const sinDLng = Math.sin(dLng / 2)
  const h = sinDLat * sinDLat + Math.cos(lat1) * Math.cos(lat2) * sinDLng * sinDLng

  return 2 * R * Math.asin(Math.min(1, Math.sqrt(h)))
}

// Ordena un bloque de paradas por vecino más cercano (optimización geográfica local)
const sortStopsNearestNeighbor = stops => {
  if (stops.length <= 2)
    return stops

  const remaining = [...stops]
  const ordered = [remaining.shift()]

  while (remaining.length > 0) {
    const current = ordered[ordered.length - 1]
    let bestIdx = 0
    let bestDist = Infinity

    for (let i = 0; i < remaining.length; i++) {
      const dist = haversineKm(current, remaining[i])
      if (dist < bestDist) {
        bestDist = dist
        bestIdx = i
      }
    }

    ordered.push(remaining.splice(bestIdx, 1)[0])
  }

  return ordered
}

// Agrupa farmacias en clústeres geográficos compactos de tamaño máximo `chunkSize`
// tomando como semilla la farmacia más alejada del centroide restante
// y ordenando cada clúster internamente por vecino más cercano
const clusterStopsByProximity = (stops, chunkSize = 10) => {
  const remaining = [...stops]
  const clusters = []

  while (remaining.length > 0) {
    if (remaining.length <= chunkSize) {
      clusters.push(sortStopsNearestNeighbor(remaining))
      break
    }

    // Calcular centroide actual de las paradas pendientes
    const avgLat = remaining.reduce((sum, s) => sum + s.latitude, 0) / remaining.length
    const avgLng = remaining.reduce((sum, s) => sum + s.longitude, 0) / remaining.length
    const centroid = { latitude: avgLat, longitude: avgLng }

    // Semilla: el punto más alejado del centroide (evita dejar extremos sueltos al final)
    let seedIdx = 0
    let maxDist = -1
    for (let i = 0; i < remaining.length; i++) {
      const dist = haversineKm(centroid, remaining[i])
      if (dist > maxDist) {
        maxDist = dist
        seedIdx = i
      }
    }

    const seed = remaining.splice(seedIdx, 1)[0]

    // Seleccionar las (chunkSize - 1) farmacias más cercanas a la semilla
    remaining.sort((a, b) => haversineKm(seed, a) - haversineKm(seed, b))
    const neighbors = remaining.splice(0, chunkSize - 1)

    clusters.push(sortStopsNearestNeighbor([seed, ...neighbors]))
  }

  return clusters
}

// Descarga todas las páginas de leads geolocalizados de una ciudad desde el backend
const fetchAllGeolocatedLeadsForCity = async cityQuery => {
  const all = []
  let page = 1
  let lastPage = 1

  do {
    const { data } = await axios.get('/central/saas/growth/maps/leads-pins', {
      params: {
        city: cityQuery || undefined,
        only_geolocated: true,
        page,
        per_page: 200,
      },
    })
    const items = Array.isArray(data?.data) ? data.data : []

    all.push(...items)
    lastPage = Number(data?.meta?.last_page ?? 1)
    page += 1
  } while (page <= lastPage)

  return all
}

// Auto-genera y guarda rutas optimizadas de 10 en 10 para la ciudad seleccionada
const autoGenerateRoutesByTen = async () => {
  const rawCity = (activeRoute.city || leadFilters.city || searchForm.city || '').trim()
  const cityToken = (rawCity.split(',')[0] || '').trim()

  const seenPlaceIds = new Set()
  const seenLeadIds = new Set()
  const pool = []

  isAutoGeneratingRoutes.value = true
  try {
    // 1. Auditar ciudad y excluir automáticamente outliers fuera de ciudad (ej. otro país)
    await fetchAuditData(cityToken)
    const excludedIds = new Set(auditData.out_of_city.map(item => item.id))

    // 2. Evaluar TODOS los leads geolocalizados válidos de la ciudad en BD
    const cityLeads = await fetchAllGeolocatedLeadsForCity(cityToken)

    cityLeads.forEach(lead => {
      if (lead.latitude == null || lead.longitude == null)
        return
      if (excludedIds.has(lead.id))
        return

      seenLeadIds.add(lead.id)
      if (lead.google_place_id)
        seenPlaceIds.add(lead.google_place_id)

      pool.push({
        lead_id: lead.id,
        google_place_id: lead.google_place_id || null,
        place_name: lead.pharmacy_name,
        address: lead.address || null,
        phone: lead.phone || null,
        latitude: Number(lead.latitude),
        longitude: Number(lead.longitude),
        status: 'pending',
      })
    })

    // 2. Sumar resultados visibles de Buscar en Maps sin duplicar
    placesResults.value.forEach(place => {
      if (place.latitude == null || place.longitude == null)
        return
      if (place.google_place_id && seenPlaceIds.has(place.google_place_id))
        return
      if (place.lead_id && seenLeadIds.has(place.lead_id))
        return

      if (place.google_place_id)
        seenPlaceIds.add(place.google_place_id)
      if (place.lead_id)
        seenLeadIds.add(place.lead_id)

      pool.push({
        lead_id: place.lead_id || null,
        google_place_id: place.google_place_id || null,
        place_name: place.name,
        address: place.address || null,
        phone: place.phone || null,
        latitude: Number(place.latitude),
        longitude: Number(place.longitude),
        status: 'pending',
      })
    })

    if (!pool.length) {
      toast.warning('No hay farmacias geolocalizadas en esta ciudad. Usa "Ubicar todas" en Leads en mapa o busca en Google Maps.')

      return
    }

    // Agrupar por cercanía geográfica real en zonas compactas de 10 paradas
    const chunks = clusterStopsByProximity(pool, 10)
    const cityLabel = cityToken || 'Comercial'
    const plannedDate = activeRoute.planned_date || new Date().toISOString().slice(0, 10)
    const createdIds = []

    for (let idx = 0; idx < chunks.length; idx++) {
      const stops = chunks[idx].map((stop, stopIdx) => ({
        ...stop,
        stop_order: stopIdx + 1,
      }))

      const { data } = await axios.post('/central/saas/growth/maps/routes', {
        name: `Ruta ${cityLabel} #${idx + 1}`,
        planned_date: plannedDate,
        seller_id: activeRoute.seller_id || null,
        city: cityLabel,
        status: 'scheduled',
        stops,
      })

      if (data?.data?.id)
        createdIds.push(data.data.id)
    }

    await fetchSavedRoutes()
    if (createdIds.length > 0) {
      selectedRouteId.value = createdIds[0]
      await loadRouteById(createdIds[0])
    }

    toast.success(`${createdIds.length} ${createdIds.length === 1 ? 'ruta compacta generada' : 'rutas compactas generadas'} (${pool.length} farmacias evaluadas).`)
    if (excludedIds.size > 0)
      toast.warning(`${excludedIds.size} ${excludedIds.size === 1 ? 'farmacia fue excluida' : 'farmacias fueron excluidas'} por estar fuera de la ciudad. Revísalas en Supervisión.`)
  } catch (error) {
    toast.error(error?.response?.data?.message || 'Error al auto-generar rutas.')
  } finally {
    isAutoGeneratingRoutes.value = false
  }
}

const deleteSavedRoute = async route => {
  if (!route?.id)
    return

  if (!window.confirm(`¿Eliminar "${route.name}"?`))
    return

  try {
    await axios.delete(`/central/saas/growth/maps/routes/${route.id}`)
    if (activeRoute.id === route.id)
      createNewRoute()

    await fetchSavedRoutes()
    toast.success('Ruta eliminada.')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo eliminar la ruta.')
  }
}

const isDeletingAllRoutes = ref(false)
const deleteAllSavedRoutes = async () => {
  if (!savedRoutes.value.length)
    return

  if (!window.confirm(`¿Eliminar las ${savedRoutes.value.length} rutas guardadas? Podrás regenerarlas luego con Auto-generar.`))
    return

  isDeletingAllRoutes.value = true
  try {
    const ids = savedRoutes.value.map(r => r.id)
    for (const id of ids) {
      await axios.delete(`/central/saas/growth/maps/routes/${id}`)
    }

    createNewRoute()
    await fetchSavedRoutes()
    toast.success('Todas las rutas guardadas fueron eliminadas.')
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudieron eliminar todas las rutas.')
  } finally {
    isDeletingAllRoutes.value = false
  }
}

const openCheckInDialog = stop => {
  if (!activeRoute.id || !stop.id) {
    toast.warning('Guarda la ruta antes de registrar visitas (check-in).')

    return
  }

  checkInTargetStop.value = stop
  checkInForm.visited_at = new Date().toISOString().slice(0, 16)
  checkInForm.notes = stop.notes || ''
  checkInDialog.value = true
}

const submitCheckIn = async () => {
  if (!activeRoute.id || !checkInTargetStop.value?.id)
    return

  isSubmittingCheckIn.value = true
  try {
    const { data } = await axios.post(
      `/central/saas/growth/maps/routes/${activeRoute.id}/stops/${checkInTargetStop.value.id}/check-in`,
      {
        visited_at: checkInForm.visited_at || undefined,
        notes: checkInForm.notes || null,
      },
    )

    const updated = data?.data

    if (updated) {
      activeRoute.status = updated.status
      activeRoute.stops = (updated.stops || []).map(s => ({ ...s }))
    }

    checkInDialog.value = false
    toast.success('Check-in registrado correctamente.')
    renderMarkersAndPolyline()
  } catch (error) {
    toast.error(error?.response?.data?.message || 'No se pudo registrar el check-in.')
  } finally {
    isSubmittingCheckIn.value = false
  }
}

const handleConfigSaved = async () => {
  await fetchMapConfig()
}

// Re-sincronizar colorScheme cuando cambia el tema claro/oscuro de Vuetify
watch(isDarkTheme, () => {
  if (mapInstance) {
    mapInstance.setOptions({
      colorScheme: isDarkTheme.value ? 'DARK' : 'LIGHT',
    })
    renderMarkersAndPolyline()
  }
})

watch(selectedRouteId, value => {
  if (value && value !== activeRoute.id)
    loadRouteById(value)
})

onMounted(async () => {
  createNewRoute()
  activeTab.value = 'search'
  await Promise.all([
    fetchMapConfig(),
    fetchSellers(),
    fetchLeadsPins(),
    fetchSavedRoutes(),
  ])
  auditCity.value = (mapConfig.default_city || '').split(',')[0].trim()
  fetchAuditData(auditCity.value)
})

onUnmounted(() => {
  if (cityDebounceTimer)
    clearTimeout(cityDebounceTimer)
  clearOverlays()
  mapInstance = null
})
</script>

<template>
  <div class="d-flex flex-column gap-4">
    <!-- Cabecera neutra compacta -->
    <VCard
      elevation="0"
      class="border rounded-lg bg-surface"
    >
      <div class="d-flex flex-wrap align-center justify-space-between gap-3 px-5 py-3">
        <div>
          <h1 class="text-h6 font-weight-semibold text-high-emphasis mb-0">
            Mapa y rutas de visita
          </h1>
          <div class="text-caption text-medium-emphasis">
            Prospección por ciudad, leads geolocalizados y rutas optimizadas en Google Maps
          </div>
        </div>

        <div class="d-flex align-center gap-2">
          <VBtn
            variant="outlined"
            prepend-icon="tabler-settings"
            @click="configDrawerOpen = true"
          >
            Configurar Google Maps
          </VBtn>
          <VBtn
            color="primary"
            prepend-icon="tabler-plus"
            @click="createNewRoute"
          >
            Nueva ruta
          </VBtn>
        </div>
      </div>
    </VCard>

    <!-- Layout split-view -->
    <VRow>
      <!-- Panel izquierdo scrollable -->
      <VCol
        cols="12"
        lg="5"
        xl="4"
      >
        <VCard
          elevation="0"
          class="border rounded-lg bg-surface d-flex flex-column panel-card"
        >
          <VTabs
            v-model="activeTab"
            color="primary"
            density="compact"
            grow
            class="border-b tabs-header"
          >
            <VTab value="search">
              Buscar
              <VChip
                v-if="placesResults.length > 0"
                size="x-small"
                variant="tonal"
                color="default"
                class="ms-1 tabular-nums"
              >
                {{ placesResults.length }}
              </VChip>
            </VTab>
            <VTab value="leads">
              Leads
              <VChip
                v-if="leadsPins.length > 0"
                size="x-small"
                variant="tonal"
                color="default"
                class="ms-1 tabular-nums"
              >
                {{ leadsTotal || leadsPins.length }}
              </VChip>
            </VTab>
            <VTab value="route">
              Rutas
              <VChip
                v-if="stopsCount > 0"
                size="x-small"
                variant="tonal"
                :color="meetsPerDiemGoal ? 'success' : 'default'"
                class="ms-1 tabular-nums"
              >
                {{ stopsCount }}
              </VChip>
            </VTab>
            <VTab value="audit">
              Supervisión
              <VChip
                v-if="auditData.counts.total_alerts > 0"
                size="x-small"
                variant="tonal"
                color="warning"
                class="ms-1 tabular-nums"
              >
                {{ auditData.counts.total_alerts }}
              </VChip>
            </VTab>
          </VTabs>

          <div class="flex-grow-1 overflow-y-auto pa-4 panel-scroll-body">
            <!-- Pestaña 1: Buscar en Google Maps -->
            <div
              v-if="activeTab === 'search'"
              class="d-flex flex-column gap-3"
            >
              <div class="d-flex align-center gap-2">
                <VCombobox
                  v-model="searchForm.city"
                  :items="citySuggestions"
                  :loading="isLoadingCitySuggestions"
                  label="Ciudad"
                  placeholder="San Cristóbal"
                  density="compact"
                  variant="outlined"
                  hide-details
                  no-filter
                  clearable
                  class="flex-grow-1"
                  @update:search="fetchCitySuggestions"
                  @update:model-value="onCitySelected"
                  @keyup.enter="searchPlaces(false)"
                />
                <VTextField
                  v-model="searchForm.query"
                  label="Rubro"
                  placeholder="Farmacia"
                  density="compact"
                  variant="outlined"
                  hide-details
                  class="rubro-input flex-shrink-0"
                  @keyup.enter="searchPlaces(false)"
                />
                <VBtn
                  color="primary"
                  icon="tabler-search"
                  rounded="lg"
                  title="Buscar en Google Maps"
                  class="search-icon-btn flex-shrink-0"
                  :loading="isSearchingPlaces"
                  :disabled="!mapConfig.enabled"
                  @click="searchPlaces(false)"
                />
              </div>
              <div
                v-if="placesResults.length > 0"
                class="text-caption text-medium-emphasis tabular-nums"
              >
                {{ placesResults.length }} {{ placesResults.length === 1 ? 'resultado' : 'resultados' }}
                <template v-if="placesAlreadyLeadCount > 0">
                  · {{ placesAlreadyLeadCount }} ya {{ placesAlreadyLeadCount === 1 ? 'es lead' : 'son leads' }}
                </template>
                <template v-if="resultsFromCache">
                  · caché 15 min
                </template>
              </div>

              <VAlert
                v-if="!mapConfig.enabled"
                type="warning"
                variant="tonal"
                density="compact"
              >
                Activa la integración en
                <button
                  type="button"
                  class="text-decoration-underline font-weight-semibold"
                  @click="configDrawerOpen = true"
                >
                  Configurar Google Maps
                </button>
                para buscar farmacias por ciudad.
              </VAlert>

              <VSkeletonLoader
                v-if="isSearchingPlaces && !placesResults.length"
                type="list-item-two-line, list-item-two-line, list-item-two-line"
              />

              <div
                v-else-if="placesResults.length"
                class="d-flex flex-column gap-2"
              >
                <div
                  v-for="place in placesResults"
                  :key="place.google_place_id"
                  class="pa-3 rounded-lg border"
                >
                  <div class="d-flex align-start justify-space-between gap-2">
                    <div class="min-w-0">
                      <div class="text-body-2 font-weight-semibold text-high-emphasis">
                        {{ place.name }}
                      </div>
                      <div class="text-caption text-medium-emphasis">
                        {{ place.address || 'Sin dirección' }}
                      </div>
                      <div class="d-flex flex-wrap align-center gap-1 mt-1">
                        <VChip
                          v-if="place.is_protected"
                          size="x-small"
                          color="warning"
                          variant="tonal"
                        >
                          Protegido: {{ place.protected_by_seller }}
                        </VChip>
                        <VChip
                          v-else-if="place.already_lead"
                          size="x-small"
                          color="success"
                          variant="tonal"
                        >
                          Lead: {{ place.lead_status_label || 'Registrado' }}
                        </VChip>
                        <span
                          v-if="place.phone"
                          class="text-caption text-medium-emphasis tabular-nums"
                        >
                          {{ place.phone }}
                        </span>
                      </div>
                    </div>

                    <div class="d-flex flex-column gap-1 flex-shrink-0">
                      <VBtn
                        v-if="!place.already_lead"
                        size="x-small"
                        variant="outlined"
                        :loading="importingPlaceId === place.google_place_id"
                        @click="importPlaceAsLead(place)"
                      >
                        + Lead
                      </VBtn>
                      <VChip
                        v-if="isPlaceInRoute(place)"
                        size="small"
                        color="success"
                        variant="tonal"
                        prepend-icon="tabler-check"
                      >
                        En ruta
                      </VChip>
                      <VBtn
                        v-else
                        size="x-small"
                        variant="tonal"
                        color="primary"
                        @click="addPlaceToRoute(place)"
                      >
                        + A la ruta
                      </VBtn>
                    </div>
                  </div>
                </div>

                <VBtn
                  v-if="nextPageToken"
                  variant="outlined"
                  size="small"
                  block
                  :loading="isSearchingPlaces"
                  @click="searchPlaces(true)"
                >
                  Cargar más resultados
                </VBtn>
              </div>

              <div
                v-else
                class="text-center text-caption text-medium-emphasis py-8"
              >
                Escribe una ciudad y rubro para listar negocios desde Google Maps.
              </div>
            </div>

            <!-- Pestaña 2: Mis leads en mapa -->
            <div
              v-else-if="activeTab === 'leads'"
              class="d-flex flex-column gap-3"
            >
              <VRow dense>
                <VCol cols="12" sm="6">
                  <VCombobox
                    v-model="leadFilters.city"
                    :items="citySuggestions"
                    :loading="isLoadingCitySuggestions"
                    label="Ciudad"
                    placeholder="Todas las ciudades"
                    density="compact"
                    variant="outlined"
                    hide-details
                    no-filter
                    clearable
                    @update:search="fetchCitySuggestions"
                    @keyup.enter="fetchLeadsPins"
                  />
                </VCol>
                <VCol cols="12" sm="6">
                  <VSelect
                    v-model="leadFilters.status"
                    :items="statusOptions"
                    label="Estado"
                    density="compact"
                    variant="outlined"
                    hide-details
                    @update:model-value="fetchLeadsPins"
                  />
                </VCol>
                <VCol cols="12">
                  <div class="d-flex align-center gap-2">
                    <VSelect
                      v-model="leadFilters.seller_id"
                      :items="sellerFilterOptions"
                      label="Vendedora"
                      density="compact"
                      variant="outlined"
                      hide-details
                      class="flex-grow-1"
                      @update:model-value="fetchLeadsPins"
                    />
                    <VBtn
                      color="primary"
                      icon="tabler-search"
                      rounded="lg"
                      title="Filtrar leads"
                      class="search-icon-btn flex-shrink-0"
                      :loading="isLoadingLeads"
                      @click="fetchLeadsPins"
                    />
                  </div>
                </VCol>
              </VRow>

              <div
                v-if="!isLoadingLeads && leadsPins.length > 0"
                class="text-caption text-medium-emphasis tabular-nums"
              >
                Mostrando {{ leadsPins.length }} de {{ leadsTotal || leadsPins.length }} {{ (leadsTotal || leadsPins.length) === 1 ? 'lead' : 'leads' }} · {{ geolocatedLeadsCount }} en mapa
              </div>

              <div
                v-if="pendingGeocodeLeads.length > 0"
                class="d-flex align-center justify-space-between gap-2 pa-2 rounded-lg border"
              >
                <span class="text-caption text-medium-emphasis tabular-nums">
                  <template v-if="isGeocodingAll">
                    Ubicando {{ geocodeProgress.done }} / {{ geocodeProgress.total }} ({{ geocodeProgress.located }} ok)
                  </template>
                  <template v-else>
                    {{ pendingGeocodeLeads.length }} {{ pendingGeocodeLeads.length === 1 ? 'lead sin coordenadas' : 'leads sin coordenadas' }}
                  </template>
                </span>
                <VBtn
                  v-if="isGeocodingAll"
                  size="x-small"
                  variant="outlined"
                  color="error"
                  @click="cancelGeocodeAll = true"
                >
                  Detener
                </VBtn>
                <VBtn
                  v-else
                  size="x-small"
                  variant="tonal"
                  color="primary"
                  prepend-icon="tabler-map-pin-plus"
                  :disabled="!mapConfig.enabled"
                  @click="geocodeAllPendingLeads"
                >
                  Ubicar todas
                </VBtn>
              </div>

              <VSkeletonLoader
                v-if="isLoadingLeads"
                type="list-item-two-line, list-item-two-line"
              />

              <div
                v-else-if="leadsPins.length"
                class="d-flex flex-column gap-2"
              >
                <div
                  v-for="lead in leadsPins"
                  :key="lead.id"
                  class="pa-3 rounded-lg border"
                >
                  <div class="d-flex align-start justify-space-between gap-2">
                    <div class="min-w-0">
                      <div class="text-body-2 font-weight-semibold text-high-emphasis">
                        {{ lead.pharmacy_name }}
                      </div>
                      <div class="text-caption text-medium-emphasis">
                        {{ lead.address || lead.city || 'Sin dirección' }}
                      </div>
                      <div class="d-flex flex-wrap align-center gap-1 mt-1">
                        <VChip
                          size="x-small"
                          variant="tonal"
                          :color="lead.is_protected ? 'warning' : 'default'"
                        >
                          {{ lead.status_label }}
                        </VChip>
                        <VChip
                          v-if="lead.latitude == null"
                          size="x-small"
                          variant="outlined"
                        >
                          Sin coordenadas
                        </VChip>
                      </div>
                    </div>

                    <div class="flex-shrink-0">
                      <VChip
                        v-if="isLeadInRoute(lead)"
                        size="small"
                        color="success"
                        variant="tonal"
                        prepend-icon="tabler-check"
                      >
                        En ruta
                      </VChip>
                      <VBtn
                        v-else-if="lead.latitude != null && lead.longitude != null"
                        size="x-small"
                        variant="tonal"
                        color="primary"
                        @click="addLeadToRoute(lead)"
                      >
                        + A la ruta
                      </VBtn>
                      <VBtn
                        v-else
                        size="x-small"
                        variant="outlined"
                        :loading="geocodingLeadId === lead.id"
                        :disabled="!mapConfig.enabled"
                        @click="geocodeExistingLead(lead)"
                      >
                        Ubicar en mapa
                      </VBtn>
                    </div>
                  </div>
                </div>

                <VBtn
                  v-if="hasMoreLeads"
                  variant="outlined"
                  size="small"
                  block
                  :loading="isLoadingMoreLeads"
                  @click="fetchLeadsPins(true)"
                >
                  Cargar más leads ({{ remainingLeadsCount }} restantes)
                </VBtn>
              </div>

              <div
                v-else
                class="text-center text-caption text-medium-emphasis py-8"
              >
                No hay leads que coincidan con los filtros.
              </div>
            </div>

            <!-- Pestaña 3: Ruta activa y guardadas -->
            <div
              v-else-if="activeTab === 'route'"
              class="d-flex flex-column gap-3"
            >
              <VSelect
                v-model="selectedRouteId"
                :items="routeOptions"
                :loading="isLoadingRoutes"
                label="Cargar ruta guardada"
                density="compact"
                variant="outlined"
                clearable
                hide-details
              />

              <VRow dense>
                <VCol cols="12">
                  <VTextField
                    v-model="activeRoute.name"
                    label="Nombre de la ruta"
                    density="compact"
                    variant="outlined"
                    hide-details
                  />
                </VCol>
                <VCol cols="12" sm="6">
                  <VTextField
                    v-model="activeRoute.planned_date"
                    type="date"
                    label="Fecha planificada"
                    density="compact"
                    variant="outlined"
                    hide-details
                  />
                </VCol>
                <VCol cols="12" sm="6">
                  <VSelect
                    v-model="activeRoute.seller_id"
                    :items="sellers"
                    item-title="name"
                    item-value="id"
                    label="Vendedora"
                    density="compact"
                    variant="outlined"
                    clearable
                    hide-details
                  />
                </VCol>
              </VRow>

              <!-- Indicador meta diaria viáticos -->
              <div class="d-flex align-center justify-space-between pa-3 rounded-lg border">
                <div>
                  <div class="text-body-2 font-weight-semibold tabular-nums">
                    {{ stopsCount }} / 5 {{ stopWord }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ meetsPerDiemGoal ? 'Cumple mínimo de día de ruta para viáticos' : 'Agrega 5+ para meta de día de ruta' }}
                  </div>
                </div>
                <VChip
                  size="small"
                  variant="tonal"
                  :color="meetsPerDiemGoal ? 'success' : 'default'"
                  class="tabular-nums"
                >
                  {{ visitedStopsCount }} visitadas
                </VChip>
              </div>

              <!-- Resumen distancia / tiempo -->
              <div
                v-if="formattedDistance || formattedDuration"
                class="d-flex align-center justify-space-between px-3 py-2 rounded-lg border text-caption tabular-nums"
              >
                <span>Distancia estimada: <strong>{{ formattedDistance || '—' }}</strong></span>
                <span>Duración: <strong>{{ formattedDuration || '—' }}</strong></span>
              </div>

              <!-- Lista de paradas ordenables -->
              <div
                v-if="activeRoute.stops.length"
                class="d-flex flex-column gap-2"
              >
                <div
                  v-for="(stop, idx) in activeRoute.stops"
                  :key="stop.id || stop.google_place_id || idx"
                  class="pa-2 rounded-lg border d-flex align-start justify-space-between gap-2"
                >
                  <div class="d-flex align-start gap-2 flex-grow-1 min-w-0">
                    <VAvatar
                      size="24"
                      variant="flat"
                      :color="stop.status === 'visited' ? 'success' : 'primary'"
                      class="text-caption font-weight-semibold tabular-nums flex-shrink-0 mt-1 stop-order-avatar"
                    >
                      {{ idx + 1 }}
                    </VAvatar>
                    <div class="flex-grow-1 min-w-0">
                      <div class="text-body-2 font-weight-semibold stop-wrap-text d-flex align-center gap-1 flex-wrap">
                        <span>{{ stop.place_name }}</span>
                        <VChip
                          v-if="getStopAlertType(stop) === 'out_of_city'"
                          size="x-small"
                          color="error"
                          variant="tonal"
                        >
                          Fuera de ciudad
                        </VChip>
                        <VChip
                          v-else-if="getStopAlertType(stop) === 'duplicate_coords'"
                          size="x-small"
                          color="warning"
                          variant="tonal"
                        >
                          Mismo punto
                        </VChip>
                      </div>
                      <div class="text-caption text-medium-emphasis stop-wrap-text">
                        {{ stop.address || 'Sin dirección' }}
                      </div>
                    </div>
                  </div>

                  <div class="d-flex align-center flex-shrink-0">
                    <VBtn
                      v-if="stop.lead_id"
                      icon="tabler-map-pin-cog"
                      variant="text"
                      size="x-small"
                      title="Corregir ubicación"
                      @click="openLocationDialog({ id: stop.lead_id, pharmacy_name: stop.place_name, address: stop.address, city: activeRoute.city, latitude: stop.latitude, longitude: stop.longitude })"
                    />
                    <VBtn
                      icon="tabler-arrow-up"
                      variant="text"
                      size="x-small"
                      :disabled="idx === 0"
                      @click="moveStop(idx, -1)"
                    />
                    <VBtn
                      icon="tabler-arrow-down"
                      variant="text"
                      size="x-small"
                      :disabled="idx === activeRoute.stops.length - 1"
                      @click="moveStop(idx, 1)"
                    />
                    <VBtn
                      v-if="stop.status !== 'visited'"
                      icon="tabler-check"
                      variant="text"
                      size="x-small"
                      color="success"
                      title="Registrar visita"
                      @click="openCheckInDialog(stop)"
                    />
                    <VBtn
                      icon="tabler-trash"
                      variant="text"
                      size="x-small"
                      color="error"
                      @click="removeStop(idx)"
                    />
                  </div>
                </div>
              </div>

              <div
                v-else
                class="text-center text-caption text-medium-emphasis py-6 border rounded-lg"
              >
                Agrega farmacias desde <strong>Buscar en Maps</strong> o <strong>Leads en mapa</strong>.
              </div>

              <!-- Acciones de ruta -->
              <div class="d-flex flex-wrap gap-2 pt-1">
                <VBtn
                  variant="tonal"
                  color="primary"
                  size="small"
                  prepend-icon="tabler-sparkles"
                  :loading="isAutoGeneratingRoutes"
                  @click="autoGenerateRoutesByTen"
                >
                  Auto-generar (10 en 10)
                </VBtn>
                <VBtn
                  variant="outlined"
                  size="small"
                  prepend-icon="tabler-route"
                  :loading="isOptimizingRoute"
                  :disabled="!activeRoute.stops.length || !mapConfig.enabled"
                  @click="optimizeRoute"
                >
                  Optimizar ruta
                </VBtn>
                <VBtn
                  color="primary"
                  size="small"
                  prepend-icon="tabler-device-floppy"
                  :loading="isSavingRoute"
                  @click="saveRoute"
                >
                  Guardar ruta
                </VBtn>
                <VBtn
                  variant="outlined"
                  size="small"
                  prepend-icon="tabler-external-link"
                  :disabled="!activeRoute.google_maps_share_url"
                  @click="openInGoogleMaps()"
                >
                  Abrir en Maps
                </VBtn>
                <VBtn
                  variant="outlined"
                  size="small"
                  prepend-icon="tabler-copy"
                  :disabled="!activeRoute.google_maps_share_url"
                  @click="copyToClipboard(activeRoute.google_maps_share_url)"
                >
                  Copiar link
                </VBtn>
              </div>

              <!-- Lista rápida de rutas guardadas y exportación de enlaces -->
              <div
                v-if="savedRoutes.length"
                class="pt-2 border-t d-flex flex-column gap-2"
              >
                <div class="d-flex align-center justify-space-between gap-2">
                  <span class="text-caption font-weight-semibold text-medium-emphasis">
                    Rutas guardadas ({{ savedRoutes.length }})
                  </span>
                  <div class="d-flex align-center gap-1">
                    <VBtn
                      variant="text"
                      size="x-small"
                      prepend-icon="tabler-copy"
                      @click="copyAllRoutesLinks"
                    >
                      Copiar links
                    </VBtn>
                    <VBtn
                      variant="text"
                      size="x-small"
                      color="error"
                      prepend-icon="tabler-trash"
                      :loading="isDeletingAllRoutes"
                      @click="deleteAllSavedRoutes"
                    >
                      Eliminar todas
                    </VBtn>
                  </div>
                </div>

                <div
                  v-for="route in savedRoutes"
                  :key="route.id"
                  class="pa-2 rounded-lg border d-flex align-center justify-space-between gap-2"
                >
                  <button
                    type="button"
                    class="text-start min-w-0 flex-grow-1"
                    @click="selectedRouteId = route.id"
                  >
                    <div class="text-body-2 font-weight-semibold text-truncate text-high-emphasis">
                      {{ route.name }}
                    </div>
                    <div class="text-caption text-medium-emphasis tabular-nums">
                      {{ route.planned_date }} · {{ route.stops_count || 0 }} paradas
                    </div>
                  </button>
                  <div class="d-flex align-center flex-shrink-0">
                    <VBtn
                      icon="tabler-copy"
                      variant="text"
                      size="x-small"
                      title="Copiar link de Google Maps"
                      :disabled="!route.google_maps_share_url"
                      @click="copyToClipboard(route.google_maps_share_url)"
                    />
                    <VBtn
                      icon="tabler-external-link"
                      variant="text"
                      size="x-small"
                      title="Abrir en Google Maps"
                      :disabled="!route.google_maps_share_url"
                      @click="openInGoogleMaps(route.google_maps_share_url)"
                    />
                    <VBtn
                      icon="tabler-trash"
                      variant="text"
                      size="x-small"
                      color="error"
                      title="Eliminar ruta"
                      @click="deleteSavedRoute(route)"
                    />
                  </div>
                </div>
              </div>
            </div>

            <!-- Pestaña 4: Supervisión y corrección de ubicaciones -->
            <div
              v-else
              class="d-flex flex-column gap-3"
            >
              <div class="d-flex align-center gap-2">
                <VCombobox
                  v-model="auditCity"
                  :items="citySuggestions"
                  :loading="isLoadingCitySuggestions"
                  label="Ciudad"
                  placeholder="Todas"
                  density="compact"
                  variant="outlined"
                  hide-details
                  no-filter
                  clearable
                  class="flex-grow-1"
                  @update:search="fetchCitySuggestions"
                  @keyup.enter="fetchAuditData(auditCity)"
                />
                <VTextField
                  v-model.number="auditMaxDistanceKm"
                  type="number"
                  label="Radio km"
                  density="compact"
                  variant="outlined"
                  hide-details
                  class="rubro-input flex-shrink-0"
                  style="max-width: 90px;"
                />
                <VBtn
                  color="primary"
                  icon="tabler-search"
                  rounded="lg"
                  title="Auditar ubicaciones"
                  class="search-icon-btn flex-shrink-0"
                  :loading="isLoadingAudit"
                  @click="fetchAuditData(auditCity)"
                />
              </div>

              <div class="d-flex flex-wrap gap-1">
                <VBtn
                  size="x-small"
                  :variant="auditFilter === 'out_of_city' ? 'flat' : 'outlined'"
                  :color="auditFilter === 'out_of_city' ? 'error' : 'default'"
                  @click="auditFilter = 'out_of_city'"
                >
                  Fuera de ciudad ({{ auditData.counts.out_of_city }})
                </VBtn>
                <VBtn
                  size="x-small"
                  :variant="auditFilter === 'duplicate_coords' ? 'flat' : 'outlined'"
                  :color="auditFilter === 'duplicate_coords' ? 'warning' : 'default'"
                  @click="auditFilter = 'duplicate_coords'"
                >
                  Mismo punto ({{ auditData.counts.duplicate_coords }})
                </VBtn>
                <VBtn
                  size="x-small"
                  :variant="auditFilter === 'missing_coords' ? 'flat' : 'outlined'"
                  :color="auditFilter === 'missing_coords' ? 'primary' : 'default'"
                  @click="auditFilter = 'missing_coords'"
                >
                  Sin ubicar ({{ auditData.counts.missing_coords }})
                </VBtn>
              </div>

              <VSkeletonLoader
                v-if="isLoadingAudit"
                type="list-item-two-line, list-item-two-line"
              />

              <div
                v-else-if="auditFilteredItems.length"
                class="d-flex flex-column gap-2"
              >
                <div
                  v-for="item in auditFilteredItems"
                  :key="item.id"
                  class="pa-3 rounded-lg border d-flex align-start justify-space-between gap-2"
                >
                  <div class="flex-grow-1 min-w-0">
                    <div class="text-body-2 font-weight-semibold stop-wrap-text">
                      {{ item.pharmacy_name }}
                    </div>
                    <div class="text-caption text-medium-emphasis stop-wrap-text">
                      {{ item.address || item.city || 'Sin dirección' }}
                    </div>
                    <div class="d-flex flex-wrap align-center gap-1 mt-1">
                      <VChip
                        size="x-small"
                        variant="tonal"
                        :color="auditFilter === 'out_of_city' ? 'error' : (auditFilter === 'duplicate_coords' ? 'warning' : 'default')"
                      >
                        {{ item.reason }}
                      </VChip>
                    </div>
                  </div>
                  <div class="d-flex flex-column gap-1 flex-shrink-0">
                    <VBtn
                      size="x-small"
                      color="primary"
                      variant="tonal"
                      @click="openLocationDialog(item)"
                    >
                      Corregir
                    </VBtn>
                    <VBtn
                      v-if="auditFilter === 'missing_coords'"
                      size="x-small"
                      variant="outlined"
                      :loading="geocodingLeadId === item.id"
                      :disabled="!mapConfig.enabled"
                      @click="geocodeExistingLead(item).then(() => fetchAuditData())"
                    >
                      Auto-ubicar
                    </VBtn>
                  </div>
                </div>
              </div>

              <div
                v-else
                class="text-center text-caption text-medium-emphasis py-8 border rounded-lg"
              >
                No hay alertas en esta categoría.
              </div>
            </div>
          </div>
        </VCard>
      </VCol>

      <!-- Panel derecho: Mapa interactivo -->
      <VCol
        cols="12"
        lg="7"
        xl="8"
      >
        <VCard
          elevation="0"
          class="border rounded-lg bg-surface position-relative overflow-hidden panel-card"
        >
          <div
            ref="mapContainerRef"
            class="w-100 h-100"
          />

          <!-- Overlay si aún no está configurado -->
          <div
            v-if="!isLoadingConfig && (!mapConfig.enabled || mapLoadError)"
            class="map-placeholder d-flex flex-column align-center justify-center text-center pa-6 bg-surface"
          >
            <VAvatar
              color="surface-variant"
              size="56"
              class="mb-3"
            >
              <VIcon icon="tabler-map-off" size="28" />
            </VAvatar>
            <div class="text-subtitle-1 font-weight-semibold mb-1">
              {{ mapLoadError ? 'No se pudo cargar el mapa' : 'Google Maps aún no está activo' }}
            </div>
            <div class="text-body-2 text-medium-emphasis mb-4">
              {{ mapLoadError || 'Configura tu API key encriptada para visualizar pines y optimizar rutas.' }}
            </div>
            <VBtn
              color="primary"
              prepend-icon="tabler-settings"
              @click="configDrawerOpen = true"
            >
              Configurar Google Maps
            </VBtn>
          </div>

          <!-- Banner de modo selección de punto en el mapa -->
          <div
            v-if="isPickingLocationOnMap"
            class="pick-banner d-flex align-center justify-space-between gap-2 px-4 py-2 rounded-lg border bg-surface"
          >
            <span class="text-caption font-weight-semibold">
              Haz clic en el mapa para fijar la ubicación de {{ locationTargetLead?.pharmacy_name || 'este lead' }}
            </span>
            <VBtn
              size="x-small"
              variant="text"
              @click="isPickingLocationOnMap = false"
            >
              Cancelar
            </VBtn>
          </div>

          <!-- Leyenda compacta de colores por estado -->
          <div
            v-if="mapConfig.enabled && isMapReady"
            class="map-legend d-flex flex-wrap align-center gap-3 px-3 py-2 rounded-lg border bg-surface"
          >
            <span
              v-for="item in mapLegendItems"
              :key="item.label"
              class="d-inline-flex align-center gap-1 text-caption text-medium-emphasis"
            >
              <span
                class="legend-dot"
                :style="{ backgroundColor: item.color }"
              />
              {{ item.label }}
            </span>
          </div>

          <!-- Popover limpio de pin seleccionado -->
          <VCard
            v-if="selectedPin"
            elevation="2"
            class="pin-popover border rounded-lg bg-surface pa-3"
          >
            <div class="d-flex align-start justify-space-between gap-2">
              <div>
                <div class="text-body-2 font-weight-semibold text-high-emphasis">
                  <span v-if="selectedPin.type === 'stop'">{{ selectedPin.order }}. {{ selectedPin.data.place_name }}</span>
                  <span v-else-if="selectedPin.type === 'lead'">{{ selectedPin.data.pharmacy_name }}</span>
                  <span v-else>{{ selectedPin.data.name }}</span>
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ selectedPin.data.address || 'Sin dirección' }}
                </div>
              </div>
              <VBtn
                icon="tabler-x"
                variant="text"
                size="x-small"
                @click="selectedPin = null"
              />
            </div>
            <div class="d-flex flex-wrap gap-2 mt-2">
              <VBtn
                v-if="selectedPin.type === 'place' && !selectedPin.data.already_lead"
                size="x-small"
                variant="outlined"
                @click="importPlaceAsLead(selectedPin.data)"
              >
                + Lead
              </VBtn>
              <VChip
                v-if="selectedPin.type === 'place' && isPlaceInRoute(selectedPin.data)"
                size="small"
                color="success"
                variant="tonal"
                prepend-icon="tabler-check"
              >
                En ruta
              </VChip>
              <VBtn
                v-else-if="selectedPin.type === 'place'"
                size="x-small"
                color="primary"
                @click="addPlaceToRoute(selectedPin.data)"
              >
                + A la ruta
              </VBtn>
              <VChip
                v-if="selectedPin.type === 'lead' && isLeadInRoute(selectedPin.data)"
                size="small"
                color="success"
                variant="tonal"
                prepend-icon="tabler-check"
              >
                En ruta
              </VChip>
              <VBtn
                v-else-if="selectedPin.type === 'lead'"
                size="x-small"
                color="primary"
                @click="addLeadToRoute(selectedPin.data)"
              >
                + A la ruta
              </VBtn>
              <VBtn
                v-if="selectedPin.type === 'stop' && selectedPin.data.status !== 'visited'"
                size="x-small"
                color="success"
                @click="openCheckInDialog(selectedPin.data)"
              >
                Check-in
              </VBtn>
            </div>
          </VCard>
        </VCard>
      </VCol>
    </VRow>

    <!-- Side-drawer de configuración de Google Maps -->
    <SaasGoogleMapsConfigDrawer
      v-model="configDrawerOpen"
      @saved="handleConfigSaved"
    />

    <!-- Modal de corrección manual de ubicación -->
    <SaasLeadLocationDialog
      v-model="locationDialogOpen"
      :lead="locationTargetLead"
      :picked-coords="pickedCoordsForDialog"
      @saved="handleLocationSaved"
      @pick-on-map="startPickOnMap"
    />

    <!-- Modal corto de check-in -->
    <VDialog
      v-model="checkInDialog"
      max-width="520"
    >
      <VCard class="bg-surface">
        <div class="d-flex align-center justify-space-between px-5 py-4 border-b">
          <div class="text-subtitle-1 font-weight-semibold">
            Registrar visita
          </div>
          <VBtn
            icon="tabler-x"
            variant="text"
            size="small"
            @click="checkInDialog = false"
          />
        </div>
        <VCardText class="pa-5">
          <div class="text-body-2 font-weight-semibold mb-3">
            {{ checkInTargetStop?.place_name }}
          </div>
          <VRow dense>
            <VCol cols="12">
              <VTextField
                v-model="checkInForm.visited_at"
                type="datetime-local"
                label="Fecha y hora de visita"
                density="compact"
                variant="outlined"
              />
            </VCol>
            <VCol cols="12">
              <VTextarea
                v-model="checkInForm.notes"
                label="Notas de la visita"
                rows="3"
                density="compact"
                variant="outlined"
              />
            </VCol>
          </VRow>
        </VCardText>
        <div class="d-flex justify-end gap-2 px-5 py-3 border-t">
          <VBtn
            variant="text"
            @click="checkInDialog = false"
          >
            Cancelar
          </VBtn>
          <VBtn
            color="primary"
            :loading="isSubmittingCheckIn"
            @click="submitCheckIn"
          >
            Confirmar visita
          </VBtn>
        </div>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
.panel-card {
  height: calc(100vh - 200px);
  max-height: calc(100vh - 200px);
  min-height: 520px;
  overflow: hidden;
}

.panel-scroll-body {
  min-height: 0;
  flex: 1 1 auto;
}

.tabs-header {
  flex: 0 0 auto !important;
  height: auto !important;
  min-height: 40px;
}

.rubro-input {
  max-width: 130px;
}

.search-icon-btn {
  width: 36px !important;
  height: 36px !important;
  min-width: 36px !important;
  padding: 0 !important;
  border-radius: 6px !important;
}

.search-icon-btn :deep(.v-icon) {
  font-size: 18px !important;
}

.map-legend {
  position: absolute;
  top: 12px;
  left: 12px;
  max-width: calc(100% - 76px);
  z-index: 2;
}

.legend-dot {
  width: 10px;
  height: 10px;
  border-radius: 50%;
  display: inline-block;
  flex-shrink: 0;
}

.stop-order-avatar {
  color: rgb(var(--v-theme-on-primary)) !important;
}

.stop-wrap-text {
  white-space: normal;
  word-break: break-word;
  line-height: 1.3;
}

.pick-banner {
  position: absolute;
  bottom: 16px;
  left: 50%;
  transform: translateX(-50%);
  z-index: 4;
}

.map-placeholder {
  position: absolute;
  inset: 0;
  z-index: 2;
}

.pin-popover {
  position: absolute;
  bottom: 16px;
  left: 16px;
  right: 16px;
  max-width: 380px;
  z-index: 3;
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}
</style>
