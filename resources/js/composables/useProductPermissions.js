import { useAuthStore } from '@/stores/auth'
import { computed } from 'vue'

/**
 * Composable de permisos por capacidad para el módulo de Productos.
 * Lee las capacidades resueltas por el backend (config/product_permissions.php)
 * sin hardcodear role_id en el frontend.
 */
export function useProductPermissions() {
  const authStore = useAuthStore()

  const permissions = computed(() => {
    const fromUser = authStore.user?.product_permissions
    if (Array.isArray(fromUser)) {
      return fromUser
    }
    return Array.isArray(authStore.productPermissions) ? authStore.productPermissions : []
  })

  const hasProductPermission = (capability) => permissions.value.includes(capability)

  const canView = computed(() => hasProductPermission('products.view'))
  const canViewPrice = computed(() => hasProductPermission('products.view_price'))
  const canCreate = computed(() => hasProductPermission('products.create'))
  const canEdit = computed(() => hasProductPermission('products.edit'))
  const canEditPrice = computed(() => hasProductPermission('products.edit_price'))
  const canViewCost = computed(() => hasProductPermission('products.view_cost'))
  const canDelete = computed(() => hasProductPermission('products.delete'))
  const canMerge = computed(() => hasProductPermission('products.merge'))
  const canExport = computed(() => hasProductPermission('products.export'))

  return {
    permissions,
    hasProductPermission,
    canView,
    canViewPrice,
    canCreate,
    canEdit,
    canEditPrice,
    canViewCost,
    canDelete,
    canMerge,
    canExport,
  }
}
