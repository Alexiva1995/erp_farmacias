export default [
  {
    title: 'Configuración',
    icon: {
      is: 'font-awesome-icon', 
      props: {
        icon: ['fas', 'gear'],
        size: 'sm',
      },
    },
    action: 'manage',
    subject: 'admin',
    children: [
      {
        title: 'Datos de Farmacia',
        to: 'configuration-pharmacy',
      },
      {
        title: 'Sucursales & Sedes',
        to: 'configuration-branches',
      },
      {
        title: 'Roles',
        to: 'configuration-roles',
      },
      {
        title: 'E-commerce',
        to: 'configuration-branding',
      },
      {
        title: 'Menú E-commerce',
        to: 'configuration-menu',
      },
      {
        title: 'Tipo y Fiscal',
        to: 'configuration',
      },
      {
        title: 'Inventario',
        to: 'configuration-inventory',
      },
      {
        title: 'TPV',
        to: 'configuration-tpv',
      },
      {
        title: 'CRM',
        to: 'configuration-crm',
      },
      {
        title: 'RRHH',
        to: 'configuration-rrhh',
      },
      {
        title: 'Gastos',
        to: 'configuration-expenses',
      },
      {
        title: 'Finanzas',
        to: 'configuration-finances',
      },
      {
        title: 'BI',
        to: 'configuration-bi',
      },
      {
        title: 'IA Assistence',
        to: 'configuration-ia-assistant',
      },
      {
        title: 'Telegram',
        to: 'configuration-telegram',
      },
      {
        title: 'Productos',
        to: 'configuration-products',
      },
      {
        title: 'Restaurante',
        to: 'configuration-restaurant',
      },
      {
        title: 'Facturas',
        to: 'configuration-invoices',
      },
      {
        title: 'Proveedores',
        to: 'configuration-suppliers',
      },
      {
        title: 'Sincronizaciones (Gmail)',
        to: 'configuration-sync',
      },
      {
        title: 'Correos',
        to: 'configuration-emails',
      },
      {
        title: 'Inteligencia Artificial (IA)',
        to: 'configuration-ai',
      },
      {
        title: 'Importar Datos',
        children: [
          {
            title: 'Generales',
            to: 'configuration-import',
          },
          {
            title: 'Droguería (Master)',
            to: 'configuration-import-drogueria',
          },
          {
            title: 'Hybrid',
            to: 'configuration-import-hybrid',
          },
          {
            title: 'A2',
            to: 'configuration-import-a2',
          },
          {
            title: 'PSKloud',
            to: 'configuration-import-pskloud',
          },
          {
            title: 'Ensalud',
            to: 'configuration-import-ensalud',
          },
        ],
      },
      {
        title: 'Auditoría Droguerías',
        to: 'configuration-suppliers-tenant-audit',
      },
    ],
  }, 
]
