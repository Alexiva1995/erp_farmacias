export default [
  {
    title: 'Fiscal',
    icon: {
      is: 'font-awesome-icon', 
      props: {
        icon: ['fas', 'barcode'],
        size: 'sm',
      },
    },
    action: 'manage',
    subject: 'supervisor-or-admin',
    children: [
      {
        title: 'Home',
        to: 'fiscal-home',
        action: 'manage',
        subject: 'supervisor-or-admin',
      },
      {
        title: 'Facturas',
        to: 'fiscal-history',
        action: 'manage',
        subject: 'admin',
      },
      {
        title: 'Reporte Z',
        to: 'fiscal-reporte-z',
        action: 'manage',
        subject: 'fiscal-reporte-z',
      },
      {
        title: 'Máquina Fiscal',
        to: 'fiscal-control',
        action: 'manage',
        subject: 'admin',
      },
      {
        title: 'IVA',
        to: 'iva-general',
        action: 'manage',
        subject: 'admin',
      },
      {
        title: 'ISRL',
        to: 'islr-general',
        action: 'manage',
        subject: 'admin',
      },
      {
        title: 'Retenciones',
        to: 'fiscal-retenciones',
        action: 'manage',
        subject: 'supervisor-or-admin',
      },
      {
        title: 'Contribuciones',
        to: 'fiscal-contribuciones',
        action: 'manage',
        subject: 'supervisor-or-admin',
      },
      {
        title: 'Libro de Compras',
        to: 'fiscal-libros-compras',
        action: 'manage',
        subject: 'supervisor-or-admin',
      },
      {
        title: 'Libro de Ventas',
        to: 'fiscal-libros-ventas',
        action: 'manage',
        subject: 'supervisor-or-admin',
      },
      {
        title: 'Libro de Inventario',
        to: 'fiscal-libros-inventario',
        action: 'manage',
        subject: 'supervisor-or-admin',
      },
      {
        title: 'Reporte Retenciones',
        to: 'fiscal-libros-retenciones',
        action: 'manage',
        subject: 'supervisor-or-admin',
      },
    ],
  },
]
