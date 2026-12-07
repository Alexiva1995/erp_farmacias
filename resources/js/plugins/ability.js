// src/plugins/ability.js

import { AbilityBuilder } from '@casl/ability';

export const buildAbilityForRules = (user) => {
  // Inicializa can y rules. Rules SIEMPRE será un array vacío por defecto.
  const { can, rules } = new AbilityBuilder(); 
  if (user && user.role_id) {
    if (user.role_id === 1 || user.role_id === 4 || user.role?.name?.toLowerCase() === 'admin' || user.role?.name?.toLowerCase() === 'administrador') {
      can('manage', 'all');
      can('manage', 'admin'); 
      can('manage', 'user');
      can('manage', 'GeneralSetting');
      can('manage', 'supervisor-or-admin');
      can('manage', 'cyclic-menu');
      can('manage', 'cyclic-history');
      can('manage', 'pending-cyclics');
      can('manage', 'closing-cyclics');
      can('manage', 'cycli-user');
      can('manage', 'gastos-expenses');
      can('manage', 'suppliers-list');
      can('manage', 'suppliers-purchase-orders-list');
      can('manage', 'suppliers-purchase-orders-history-list');
      can('manage', 'finances-pending-payments');
      can('manage', 'finances-payment-history');
      can('manage', 'finances-cashout');
      can('manage', 'finances-payslips');
      can('manage', 'finances-cash-closure');
      can('manage', 'finances-cash-closure-user');
      can('manage', 'comparadorAssistence');
      can('manage', 'ia-pedidos');
      can('manage', 'fiscal');
      can('manage', 'iva');
      can('manage', 'islr');
    }

    if (user.role_id === 2 || user.role?.name?.toLowerCase() === 'supervisor') {
      can('manage', 'supervisor'); 
      can('manage', 'supervisor-or-admin');
      can('manage', 'cyclic-menu');
      can('manage', 'pending-cyclics');
      can('manage', 'cycli-user');
      can('manage', 'suppliers-list');
      can('manage', 'suppliers-purchase-orders-list');
      can('manage', 'suppliers-purchase-orders-history-list');
      can('manage', 'finances-pending-payments');
      can('manage', 'finances-payment-history');
      can('manage', 'finances-cashout');
      can('manage', 'finances-payslips');
      can('manage', 'finances-cash-closure');
      can('manage', 'finances-cash-closure-user');
      can('manage', 'user');
      can('manage', 'productividad');
      can('manage', 'gastos-expenses');
      can('manage', 'ia-pedidos');
      can('manage', 'fiscal');
    }

    if (user.role_id === 3 || user.role?.name?.toLowerCase() === 'employee' || user.role?.name?.toLowerCase() === 'empleado') {
      can('manage', 'user');
      can('manage', 'cyclic-menu');
      can('manage', 'pending-cyclics');
      can('manage', 'user-only-cyclic');
      can('manage', 'cycli-user');
      can('manage', 'productividad');
      can('manage', 'gastos-expenses');
      can('manage', 'ia-pedidos');
    }

    // Permisos CASL para rol Contador y perfiles de estilo contable
    const roleNameLower = user.role?.name?.toLowerCase() || '';
    const menuPermissions = Array.isArray(user.role?.menu_permissions) ? user.role.menu_permissions : [];
    const isContadorProfile = user.role_id === 5 || roleNameLower.includes('contad');

    if (isContadorProfile) {
      can('manage', 'fiscal');
      can('manage', 'fiscal-reporte-z');
      can('manage', 'supervisor-or-admin');
      can('manage', 'iva');
      can('manage', 'islr');
      can('manage', 'admin');
    }

    // Habilitar acceso a Reporte Z si el rol tiene permiso explícito en menu_permissions
    if (menuPermissions.includes('fiscal-reporte-z') || menuPermissions.includes('module::fiscal')) {
      can('manage', 'fiscal');
      can('manage', 'fiscal-reporte-z');
    }

    // Permisos CASL para roles operativos de Droguería B2B (filtrados granularmente por menu_permissions)
    const roleName = user.role?.name?.toLowerCase() || '';
    const isDrogueriaRole = [6, 7, 8, 9].includes(Number(user.role_id))
      || ['asesor comercial', 'telemarketing', 'cobranzas y crédito', 'almacén y despacho'].includes(roleName);

    if (isDrogueriaRole) {
      can('manage', 'wholesale');
      can('manage', 'user');
      can('manage', 'supervisor-or-admin');
      can('manage', 'admin');
      can('manage', 'finances-pending-payments');
      can('manage', 'finances-payment-history');
    }
  }

  // Si no hay usuario o rol, 'rules' será el array vacío inicial, lo cual es correcto.
  return rules; 
};
