import { useAuthStore } from '@/stores/auth'; // <-- 1. IMPORTA TU AUTH STORE
import { useBrandingStore } from '@/stores/useBrandingStore';
import { setupLayouts } from 'virtual:meta-layouts';
import { createRouter, createWebHistory } from 'vue-router/auto';

function recursiveLayouts(route) {
  if (route.children) {
    for (let i = 0; i < route.children.length; i++)
      route.children[i] = recursiveLayouts(route.children[i])
    
    return route
  }
  
  return setupLayouts([route])[0]
}

const router = createRouter({
  history: createWebHistory('/'),
  scrollBehavior(to) {
    if (to.hash)
      return { el: to.hash, behavior: 'smooth', top: 60 }
    
    return { top: 0 }
  },

  extendRoutes: pages => {
    const publicRoutes = ['/', '/login', '/p/suppliers/upload/:token', '/p/orders/confirm/:hash', '/reservar', '/tova-store', '/restaurant-store']

    function addAuthMeta(routes) {
      return routes.map(route => {
        if (!publicRoutes.includes(route.path)) {
          route.meta = { ...route.meta, requiresAuth: true }
        }

        if (route.children) {
          route.children = addAuthMeta(route.children)
        }

        return route
      })
    }

    const filteredPages = pages.filter(p => !p.path.startsWith('/public') && p.path !== '/tova-store' && p.path !== '/restaurant-store' && p.path !== '/configuration/tenants')
    
    // Cambiar la raíz '/' para usar el componente de tova-store con layout blank
    const indexRoute = filteredPages.find(p => p.path === '/')
    if (indexRoute) {
      indexRoute.component = () => import('@/pages/tova-store.vue')
      indexRoute.meta = { ...indexRoute.meta, requiresAuth: false, layout: 'blank' }
    }

    const pagesWithAuth = addAuthMeta(filteredPages)
    
    // Agregar rutas manuales no auto-generadas por unplugin-vue-router
    const manualRoutes = [
      {
        path: '/saas',
        redirect: '/saas/dashboard',
        meta: { requiresAuth: true }
      },
      {
        path: '/configuration/tenants',
        name: 'configuration-tenants',
        redirect: '/saas/clients',
        meta: { requiresAuth: true }
      },
      {
        path: '/restaurant/waste',
        name: 'restaurant-waste',
        component: () => import('@/pages/restaurant/waste.vue'),
        meta: { requiresAuth: true }
      },
      {
        path: '/restaurant/process-audit',
        name: 'restaurant-process-audit',
        component: () => import('@/pages/restaurant/process-audit.vue'),
        meta: { requiresAuth: true }
      },
      {
        path: '/p/suppliers/upload/:token',
        name: 'public-supplier-upload',
        component: () => import('@/pages/public/SupplierUpload.vue'),
        meta: { 
          requiresAuth: false,
          layout: 'blank'
        }
      },
      {
        path: '/p/orders/confirm/:hash',
        name: 'public-order-confirm',
        component: () => import('@/pages/public/OrderConfirmation.vue'),
        meta: { 
          requiresAuth: false,
          layout: 'blank'
        }
      },
      {
        path: '/reservar',
        name: 'public-booking',
        component: () => import('@/pages/public/booking.vue'),
        meta: {
          requiresAuth: false,
          layout: 'blank'
        }
      },
      {
        path: '/tova-store',
        name: 'tova-store',
        component: () => import('@/pages/tova-store.vue'),
        meta: {
          requiresAuth: false,
          layout: 'blank'
        }
      },
      {
        path: '/restaurant-store',
        name: 'restaurant-store',
        component: () => import('@/pages/restaurant-store.vue'),
        meta: {
          requiresAuth: false,
          layout: 'blank'
        }
      }
    ]
    
    return [...pagesWithAuth.map(route => recursiveLayouts(route)), ...manualRoutes.map(route => recursiveLayouts(route))]
  },
})

// Flag para evitar múltiples llamadas simultáneas a fetchUser
let isFetchingUser = false
let fetchUserPromise = null

router.beforeEach(async (to, from, next) => {
  console.log('[ROUTER] Iniciando navegación a:', to.path, to.name)
  
  let nextCalled = false
  const safeNext = (...args) => {
    if (!nextCalled) {
      nextCalled = true
      next(...args)
    }
  }
  
  // Timeout de seguridad: si el guard tarda más de 10 segundos, permitir navegación
  const safetyTimeout = setTimeout(() => {
    console.warn('[ROUTER] Timeout de seguridad alcanzado, permitiendo navegación')
    safeNext()
  }, 10000)
  
  try {
    const authStore = useAuthStore()
    const brandingStore = useBrandingStore()
    const requiresAuth = to.meta?.requiresAuth

    // Cargar settings del backend para tener el business_type real antes de evaluar rutas
    if (!brandingStore.settings.app_rif) {
      try {
        await brandingStore.fetchSettings()
      } catch (brandingError) {
        console.warn('[ROUTER] Error al cargar configuración de marca:', brandingError)
      }
    }

    // La raíz '/' siempre renderiza la tienda directamente (tova-store.vue) sin bloquear ni redirigir
    if (to.path === '/') {
      clearTimeout(safetyTimeout)
      console.log('[ROUTER] Raíz /: Sirviendo la tienda directamente por defecto')
      return safeNext()
    }

    if (to.path === '/tova-store') {
      clearTimeout(safetyTimeout)
      if (brandingStore.settings.business_type === 'restaurant') {
        console.log('[ROUTER] Ecommerce no disponible para restaurante, redirigiendo a restaurant-store')
        return safeNext({ path: '/restaurant-store' })
      }
      return safeNext()
    }

    if (to.path === '/restaurant-store') {
      clearTimeout(safetyTimeout)
      if (brandingStore.settings.business_type !== 'restaurant') {
        console.log('[ROUTER] Restaurant store no disponible, redirigiendo a tova-store')
        return safeNext({ path: '/tova-store' })
      }
      return safeNext()
    }

    console.log('[ROUTER] AuthStore estado:', { isLoaded: authStore.isLoaded, hasUser: !!authStore.user })
    
    // Intentar obtener el usuario en la carga inicial si no está cargado aún
    if (!authStore.isLoaded && !authStore.user && !isFetchingUser) {
      console.log('[ROUTER] Intentando obtener usuario...')
      isFetchingUser = true
      
      try {
        fetchUserPromise = authStore.fetchUser()
        const timeoutPromise = new Promise((resolve) => setTimeout(resolve, 8000))
        await Promise.race([fetchUserPromise, timeoutPromise])
        console.log('[ROUTER] Usuario obtenido o timeout alcanzado')
      } catch (fetchError) {
        console.warn('[ROUTER] Error al obtener usuario:', fetchError)
        // Continuar aunque falle para no bloquear la navegación
      } finally {
        isFetchingUser = false
        fetchUserPromise = null
      }
    } else if (isFetchingUser && fetchUserPromise) {
      // Si ya hay una llamada en curso, esperar a que termine (con timeout)
      console.log('[ROUTER] Esperando a que termine fetchUser en curso...')
      try {
        const timeoutPromise = new Promise((resolve) => setTimeout(resolve, 8000))
        await Promise.race([fetchUserPromise, timeoutPromise])
      } catch (error) {
        console.warn('[ROUTER] Error esperando fetchUser:', error)
      }
    }
    
    clearTimeout(safetyTimeout)

    const isAuthenticated = authStore.isAuthenticated
    console.log('[ROUTER] Verificación:', { isAuthenticated, requiresAuth })
    
    if (requiresAuth && !isAuthenticated) {
      // Si la verificación inicial de usuario aún no completó, evitar falso negativo hacia /login
      if (!authStore.isLoaded && fetchUserPromise) {
        await fetchUserPromise
      }
      if (!authStore.isAuthenticated) {
        console.log('[ROUTER] Redirigiendo a login')
        return safeNext({ path: '/login', query: to.fullPath && to.fullPath !== '/login' ? { redirect: to.fullPath } : undefined })
      }
    }
    
    // Confinamiento estricto para Asesor Comercial SaaS: cartera, hoja de ruta y potenciales clientes
    if (isAuthenticated && authStore.isAsesorComercial) {
      const allowedSellerPaths = [
        '/saas/my-portfolio',
        '/saas/roadmap',
        '/saas/leads',
      ]
      if (allowedSellerPaths.includes(to.path)) {
        return safeNext()
      }

      return safeNext({ path: '/saas/my-portfolio' })
    }

    if (to.path === '/login' && authStore.isAuthenticated) {
      const redirectTarget = typeof to.query?.redirect === 'string' && to.query.redirect.startsWith('/') && !to.query.redirect.startsWith('//')
        ? to.query.redirect
        : null

      if (redirectTarget && redirectTarget !== '/login') {
        return safeNext({ path: redirectTarget })
      }

      console.log('[ROUTER] Redirigiendo según rol')
      const brandingStore = useBrandingStore()
      const isSportsRental = brandingStore.settings?.business_type === 'sports_rental'
      
      if (isSportsRental) {
        return safeNext({ path: '/reservations' })
      }
      
      return safeNext({ path: authStore.defaultHomeRoute })
    }
    
    // Para minimarket, permitir navegación en raíz / sin redirigir
    if (to.path === '/') {
      const brandingStore = useBrandingStore()
      if (brandingStore.settings?.business_type === 'minimarket') {
        console.log('[ROUTER] Minimarket: Sirviendo tienda en / directamente')
        return safeNext()
      }
    }

    if (to.path === '/' && !isAuthenticated) {
      const brandingStore = useBrandingStore()
      if (brandingStore.settings.business_type === 'restaurant') {
        console.log('[ROUTER] Redirigiendo cliente de restaurante a restaurant-store')
        return safeNext({ path: '/restaurant-store' })
      }
    }

    if (to.path === '/' && isAuthenticated) {
      const brandingStore = useBrandingStore()

      if (brandingStore.settings?.business_type === 'minimarket') {
        console.log('[ROUTER] Minimarket: Manteniendo en raíz / para usuario logueado')
        return safeNext()
      }

      const isSportsRental = brandingStore.settings?.business_type === 'sports_rental'
      
      if (isSportsRental) {
        return safeNext({ path: '/reservations' })
      }
      
      return safeNext({ path: authStore.defaultHomeRoute })
    }
    
    if ((to.path.startsWith('/finances/pending-payments') || to.path.startsWith('/finances/cashout')) && authStore.isVendedor) {
      console.log('[ROUTER] Empleado intentó acceder a sección financiera restringida, redirigiendo')
      return safeNext({ path: '/invoice/invoices' })
    }

    // Restricción para rol Contador: acceso exclusivo a vistas fiscales a menos que tenga permisos extra
    if (authStore.isContador) {
      const allowedPrefixes = ['/fiscal', 'iva', 'islr']
      const pathLower = to.path.toLowerCase()
      const isAllowedFiscalPath = allowedPrefixes.some(p => pathLower.startsWith(p) || pathLower.startsWith('/' + p))

      const rolePermissions = authStore.user?.role?.menu_permissions
      const isExtraPermissionAllowed = Array.isArray(rolePermissions) && rolePermissions.some(perm => {
        if (!perm) return false
        const cleanPerm = String(perm).toLowerCase()
        return pathLower.includes(cleanPerm) || cleanPerm.includes(pathLower.replace(/^\//, ''))
      })

      if (!isAllowedFiscalPath && !isExtraPermissionAllowed) {
        console.log('[ROUTER] Contador intentó acceder a ruta no autorizada, redirigiendo a /fiscal/home:', to.path)
        return safeNext({ path: '/fiscal/home' })
      }
    }
    
    const currentVertical = (brandingStore.settings?.vertical || brandingStore.settings?.business_type || localStorage.getItem('vertical') || localStorage.getItem('business_type') || 'pharmacy').toLowerCase()
    const isRestaurantVertical = currentVertical === 'restaurant'
    const targetPath = to.path.toLowerCase()
    const isSaasMasterRoute =
      (targetPath === '/saas' || targetPath.startsWith('/saas/')) &&
      targetPath !== '/saas/my-portfolio' &&
      targetPath !== '/saas/roadmap' &&
      targetPath !== '/saas/leads'
    const isMasterRestrictedRoute =
      targetPath.startsWith('/master') ||
      targetPath === '/configuration/tenants' ||
      to.name === 'configuration-tenants' ||
      isSaasMasterRoute

    // En arranque en frío, esperar la confirmación de /public/bootstrap-config antes de evaluar rutas Maestras
    if (isMasterRestrictedRoute && !brandingStore.isLoaded) {
      try {
        const bootstrapTimeout = new Promise((resolve) => setTimeout(resolve, 5000))
        await Promise.race([brandingStore.fetchSettings(), bootstrapTimeout])
      } catch (e) {
        console.warn('[ROUTER] No se pudo confirmar contexto Maestro en arranque en frío:', e)
      }
    }

    // Fail-closed: únicamente autorizar contexto Maestro cuando el backend lo confirmó en bootstrap-config
    const isMasterContext = Boolean(brandingStore.isLoaded && brandingStore.settings?.is_master)

    if (!isMasterContext && isMasterRestrictedRoute) {
      console.log('[ROUTER] Ruta MASTER restringida a Tenant Maestro, redirigiendo')
      return safeNext({ path: '/' })
    }

    if (!isRestaurantVertical && (targetPath.startsWith('/restaurant') || targetPath === '/inventory/dishes')) {
      console.log('[ROUTER] Ruta de restaurante no disponible para esta vertical, redirigiendo')
      return safeNext({ path: '/' })
    }

    // Bloquear módulo de lotes cuando enable_lots === false (ej. sports_rental, saas_admin), excepto en contexto Master
    const isLotsDisabled =
      !isMasterContext && (
        brandingStore.settings?.enable_lots === false ||
        currentVertical === 'sports_rental' ||
        currentVertical === 'saas_admin'
      )
    const lotRestrictedPaths = [
      '/lot/list',
      '/lot/products',
      '/inventory/lotificacion',
      '/inventory/lots-without-location',
    ]
    if (isLotsDisabled && lotRestrictedPaths.includes(targetPath)) {
      console.log('[ROUTER] Módulo de lotes deshabilitado para esta vertical, redirigiendo')
      const fallbackPath = currentVertical === 'sports_rental' ? '/reservations' : (authStore.defaultHomeRoute || '/')
      return safeNext({ path: fallbackPath })
    }

    // Validar menu_permissions para acceso directo por URL a /lot/list
    const roleMenuPermissions = authStore.user?.role?.menu_permissions
    if (
      (targetPath === '/lot/list' || to.name === 'lot-list') &&
      !authStore.isAdmin &&
      Array.isArray(roleMenuPermissions) &&
      !roleMenuPermissions.includes('lot-list')
    ) {
      console.log('[ROUTER] Usuario sin permiso de menú para lot-list, redirigiendo')
      return safeNext({ path: authStore.defaultHomeRoute || '/' })
    }

    const isMiniMarket = brandingStore.settings?.business_type === 'minimarket'
    if (isMiniMarket) {
      const path = to.path.toLowerCase()
      if (
        path.startsWith('/fiscal') ||
        path.startsWith('/iva') ||
        path.startsWith('/islr') ||
        path.startsWith('/restaurant') ||
        path.includes('-offer') ||
        path === '/bi/discounts' ||
        path === '/crm/doctors' ||
        path === '/crm/companies'
      ) {
        console.log('[ROUTER] Ruta no disponible para minimarket, redirigiendo a Home')
        return safeNext({ path: '/' })
      }
    }
    
    console.log('[ROUTER] Permitiendo navegación')
    return safeNext()
  } catch (error) {
    clearTimeout(safetyTimeout)
    console.error('[ROUTER] Error en router guard:', error)
    // En caso de error, permitir la navegación para evitar bloqueos
    return safeNext()
  }
})

export { router };
export default function (app) {
  app.use(router)
}
