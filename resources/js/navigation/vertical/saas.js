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
        title: 'Clientes y Licencias',
        to: 'saas-clients',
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
    ],
  },
]
