// Utilidades y catálogos puros compartidos entre las vistas del módulo Control SaaS

export const DEFAULT_VERTICAL_OPTIONS = [
  {
    title: 'Farmacia & Salud Integral',
    value: 'pharmacy',
    icon: 'tabler-pill',
    color: 'primary',
    description: 'Control de medicamentos, lotes FEFO, vencimientos, psicotrópicos y récipes.',
  },
  {
    title: 'Restaurante con Salón (Mesas & Comandas)',
    value: 'restaurant',
    icon: 'tabler-tools-kitchen-2',
    color: 'success',
    description: 'Gestión de mesas, comanderas/KDS por estación, recetas y división de cuentas.',
  },
  {
    title: 'Bodegón / Minimarket / Retail',
    value: 'minimarket',
    icon: 'tabler-building-store',
    color: 'secondary',
    description: 'Venta minorista de alta rotación, códigos de barras, bultos y promociones.',
  },
  {
    title: 'Complejo & Alquiler Deportivo',
    value: 'sports_rental',
    icon: 'tabler-ball-football',
    color: 'info',
    description: 'Reservas de canchas, horarios fijos, equipamiento deportivo y punto de venta.',
  },
  {
    title: 'Consola de Suscripciones SaaS & Licencias',
    value: 'saas_admin',
    icon: 'tabler-cloud-lock',
    color: 'primary',
    description: 'Consola comercial de software: venta de licencias, catálogo de planes y cobros recurrentes.',
  },
]

export const SUBSCRIPTION_STATUS_OPTIONS = [
  { title: 'Al día', value: 'active' },
  { title: 'En prueba', value: 'trial' },
  { title: 'En gracia', value: 'grace' },
  { title: 'Vencida', value: 'past_due' },
  { title: 'Suspendida', value: 'suspended' },
  { title: 'Cancelada', value: 'cancelled' },
  { title: 'Entornos demo', value: 'demo' },
]

export const STATUS_FILTER_OPTIONS = [
  { title: 'Todos los estados', value: 'all' },
  { title: 'En riesgo / mora', value: 'at_risk' },
  { title: 'Por vencer (≤7d)', value: 'expiring_soon' },
  { title: 'Al día', value: 'active' },
  { title: 'En prueba', value: 'trial' },
  { title: 'En gracia', value: 'grace' },
  { title: 'Vencida', value: 'past_due' },
  { title: 'Suspendida', value: 'suspended' },
  { title: 'Cancelada', value: 'cancelled' },
  { title: 'Entornos demo', value: 'demo' },
]

export const AT_RISK_STATUSES = new Set(['grace', 'past_due', 'suspended'])

export const BILLING_CYCLE_OPTIONS = [
  { title: 'Mensual', value: 'monthly' },
  { title: 'Trimestral', value: 'quarterly' },
  { title: 'Anual', value: 'annual' },
  { title: 'Vitalicia (Pago Único)', value: 'lifetime' },
]

export const PAYMENT_METHOD_OPTIONS = [
  { title: 'Transferencia Bancaria', value: 'transfer' },
  { title: 'Pago Móvil', value: 'pago_movil' },
  { title: 'Zelle (USD)', value: 'zelle' },
  { title: 'Binance Pay (USDT)', value: 'binance' },
  { title: 'Efectivo', value: 'cash' },
  { title: 'Efectivo Divisas', value: 'cash_usd' },
  { title: 'Otro', value: 'other' },
]

// Retorna el primer y último día del mes en curso en formato YYYY-MM-DD
export const getCurrentMonthRange = () => {
  const now = new Date()
  const from = new Date(now.getFullYear(), now.getMonth(), 1).toISOString().slice(0, 10)
  const to = new Date(now.getFullYear(), now.getMonth() + 1, 0).toISOString().slice(0, 10)

  return { from, to }
}

export const formatUsd = (value) => {
  const num = Number(value || 0)
  return `$${num.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
}

export const formatUsdWhole = (value) => {
  const num = Number(value || 0)
  return `$${num.toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 0 })}`
}

export const formatPlanLabel = (codeOrName) => {
  const normalized = String(codeOrName || 'basic').trim().toLowerCase()
  if (['basic', 'esencial', 'plan basic', 'plan básico', 'básico'].includes(normalized)) {
    return 'Esencial'
  }
  if (['pro', 'plan pro'].includes(normalized)) {
    return 'Pro'
  }
  return codeOrName || 'Esencial'
}

export const buildPlanOptions = (saasPlans = []) => {
  const activePlans = Array.isArray(saasPlans)
    ? saasPlans.filter(p => p && p.code && p.is_active !== false)
    : []

  if (activePlans.length > 0) {
    return activePlans.map((plan) => {
      const code = String(plan.code).trim().toLowerCase()
      const label = plan.commercial_name || formatPlanLabel(plan.name || code)
      const price = Number(plan.price_usd ?? 0)

      return {
        title: `${label} ($${price.toFixed(2)} USD)`,
        value: code,
        defaultPrice: price,
        maxBranches: Number(plan.max_branches || 1),
        maxUsers: Number(plan.max_users || 5),
      }
    })
  }

  return [
    {
      title: 'Esencial ($30.00 USD)',
      value: 'basic',
      defaultPrice: 30,
      maxBranches: 1,
      maxUsers: 5,
    },
    {
      title: 'Pro ($50.00 USD)',
      value: 'pro',
      defaultPrice: 50,
      maxBranches: 5,
      maxUsers: 20,
    },
  ]
}

export const isMasterRow = (item) => Boolean(item?.is_master ?? item?.raw?.is_master)

export const getSubscriptionStatusMeta = (item) => {
  const raw = item?.raw ?? item ?? {}
  if (raw.is_orphan) {
    return { label: 'Sin vincular', color: 'error', icon: 'tabler-database-off' }
  }
  if (raw.is_master) {
    return { label: 'Instancia Principal', color: 'primary', icon: 'tabler-shield-check' }
  }
  const status = String(raw.subscription_status || 'active').toLowerCase()
  switch (status) {
    case 'trial':
      return { label: 'En prueba', color: 'info', icon: 'tabler-clock-play' }
    case 'grace':
      return { label: 'En gracia', color: 'warning', icon: 'tabler-clock-exclamation' }
    case 'past_due':
      return { label: 'Vencida', color: 'error', icon: 'tabler-alert-circle' }
    case 'suspended':
      return { label: 'Suspendida', color: 'error', icon: 'tabler-ban' }
    case 'cancelled':
      return { label: 'Cancelada', color: 'secondary', icon: 'tabler-circle-x' }
    case 'active':
    default:
      return { label: 'Al día', color: 'success', icon: 'tabler-circle-check' }
  }
}

export const getTenantDomain = (item) => {
  const doms = item?.domains ?? item?.raw?.domains
  if (Array.isArray(doms) && doms.length > 0 && doms[0]?.domain) {
    return doms[0].domain
  }
  const id = item?.id ?? item?.raw?.id
  return id ? `${id}.tovaerp.com` : ''
}

export const getTenantUrl = (item) => {
  const domain = getTenantDomain(item)
  return domain ? `https://${domain}` : '#'
}

export const getVerticalBadge = (key, verticalOptions = DEFAULT_VERTICAL_OPTIONS) => {
  switch (key) {
    case 'restaurant':
      return { label: 'Restaurante', color: 'success', icon: 'tabler-tools-kitchen-2' }
    case 'minimarket':
      return { label: 'Minimarket', color: 'secondary', icon: 'tabler-building-store' }
    case 'sports_rental':
      return { label: 'Alquiler Deportivo', color: 'info', icon: 'tabler-ball-football' }
    case 'saas_admin':
      return { label: 'Consola SaaS', color: 'primary', icon: 'tabler-cloud-lock' }
    case 'orphan':
      return { label: 'Sin vincular', color: 'error', icon: 'tabler-database-off' }
    case 'pharmacy':
      return { label: 'Farmacia', color: 'primary', icon: 'tabler-pill' }
    default: {
      const custom = verticalOptions.find(v => v.value === key)
      if (custom) {
        return { label: custom.title, color: custom.color || 'primary', icon: custom.icon || 'tabler-building' }
      }
      return { label: 'Farmacia', color: 'primary', icon: 'tabler-pill' }
    }
  }
}

export const isDemoTenantRow = (item) => {
  const row = item?.raw ?? item ?? {}
  if (typeof row.is_demo === 'boolean') {
    return row.is_demo
  }
  const id = String(row.id ?? '').toLowerCase()
  const name = String(row.company_name ?? '').toLowerCase()
  const domains = Array.isArray(row.domains) ? row.domains : []
  const hasDemoDomain = domains.some(d => String(d?.domain ?? d ?? '').toLowerCase().startsWith('demo.'))
  return id === 'demo' || name.includes('demo') || hasDemoDomain
}

export const normalizeQueryString = (value, fallback = '') => {
  if (Array.isArray(value)) {
    return typeof value[0] === 'string' ? value[0] : fallback
  }
  return typeof value === 'string' ? value : fallback
}

// Determina si el cliente está en riesgo o mora (en gracia, vencida o suspendida)
export const isAtRiskTenant = (item) => {
  const raw = item?.raw ?? item ?? {}
  if (raw.is_orphan || raw.is_master) return false
  const status = String(raw.subscription_status || 'active').toLowerCase()
  return AT_RISK_STATUSES.has(status)
}

// Determina si el cliente vence en los próximos 7 días (excluye vitalicias y estados ya en riesgo)
export const isExpiringSoonTenant = (item) => {
  const raw = item?.raw ?? item ?? {}
  if (raw.is_orphan || raw.is_master) return false
  const cycle = String(raw.billing_cycle || 'monthly').toLowerCase()
  if (cycle === 'lifetime') return false
  const status = String(raw.subscription_status || 'active').toLowerCase()
  if (!['active', 'trial'].includes(status)) return false
  const days = raw.days_remaining
  return days !== null && days !== undefined && Number(days) >= 0 && Number(days) <= 7
}

// Retorna sufijo compacto del ciclo de facturación para mostrar junto a la tarifa
export const formatBillingCycleSuffix = (cycle) => {
  switch (String(cycle || 'monthly').toLowerCase()) {
    case 'annual':
      return '/año'
    case 'quarterly':
      return '/trim'
    case 'semiannual':
      return '/sem'
    case 'lifetime':
      return 'Vitalicia'
    case 'monthly':
    default:
      return '/mes'
  }
}

// Prioridad operativa para ordenar por defecto: vencidas, en gracia, suspendidas y por vencer primero
export const getTenantPriorityRank = (item) => {
  const raw = item?.raw ?? item ?? {}
  if (raw.is_master) return 8
  const status = String(raw.subscription_status || 'active').toLowerCase()
  if (status === 'past_due') return 1
  if (status === 'grace') return 2
  if (status === 'suspended') return 3
  if (isExpiringSoonTenant(raw)) return 4
  if (status === 'trial') return 5
  if (status === 'active') return 6
  if (status === 'cancelled') return 7
  return 6
}
