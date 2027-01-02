export default [
  {
    title: 'Control SaaS',
    icon: { icon: 'tabler-cloud-lock' },
    action: 'manage',
    subject: 'admin',
    children: [
      {
        title: 'Resumen',
        to: 'saas-dashboard',
      },
      {
        title: 'Clientes',
        to: 'saas-clients',
      },
      {
        title: 'Potenciales Clientes',
        to: 'saas-leads',
      },
      {
        title: 'Hoja de Ruta',
        to: 'saas-roadmap',
      },
      {
        title: 'Facturación y Cobros',
        to: 'saas-invoices',
      },
      {
        title: 'Equipo Comercial',
        to: 'saas-sellers',
      },
      {
        title: 'Planes y Configuración',
        to: 'saas-settings',
      },
      {
        title: 'Growth y Scorecard EOS',
        to: 'saas-growth',
      },
      {
        title: 'Pipeline y Protección',
        to: 'saas-growth-pipeline',
      },
      {
        title: 'Mapa y Rutas',
        to: 'saas-growth-routes-map',
      },
      {
        title: 'Liquidación Vendedoras',
        to: 'saas-growth-settlements',
      },
      {
        title: 'Rolling Forecast 90d',
        to: 'saas-growth-forecast',
      },
    ],
  },
]
