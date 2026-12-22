<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Bloqueo por suspensión de licencia
    |--------------------------------------------------------------------------
    |
    | Mantiene deshabilitado el bloqueo duro en EnsureTenantSubscriptionIsActive
    | y la ejecución automática de transiciones en processExpirationsAndSuspensions()
    | hasta que se habilite explícitamente en despliegue (Paso 5).
    |
    */
    'enforce_suspensions' => (bool) env('SAAS_ENFORCE_SUSPENSIONS', false),

    /*
    |--------------------------------------------------------------------------
    | Ventanas de gracia y mora por defecto
    |--------------------------------------------------------------------------
    |
    | default_grace_days: días de gracia tras vencer el periodo cuando el plan
    | no define grace_days.
    | past_due_days_before_suspension: días adicionales en estado past_due
    | antes de pasar automáticamente a suspended.
    |
    */
    'default_grace_days' => (int) env('SAAS_DEFAULT_GRACE_DAYS', 5),
    'past_due_days_before_suspension' => (int) env('SAAS_PAST_DUE_DAYS_BEFORE_SUSPENSION', 7),

    /*
    |--------------------------------------------------------------------------
    | Módulos retirados del catálogo comercial
    |--------------------------------------------------------------------------
    |
    | Se filtran al serializar, guardar planes y calcular módulos efectivos.
    |
    */
    'retired_modules' => [
        'wholesale',
    ],

    /*
    |--------------------------------------------------------------------------
    | Datos de cobro y cuentas receptoras para facturación SaaS
    |--------------------------------------------------------------------------
    |
    | Externaliza cuentas bancarias, correos y tasa COP por defecto usados en
    | correos de cobro y notificaciones de pago en efectivo.
    |
    */
    'billing' => [
        'default_cop_rate' => (float) env('SAAS_BILLING_DEFAULT_COP_RATE', 3400),
        'admin_notify_email' => env('SAAS_BILLING_NOTIFY_EMAIL', ''),
        'binance_email' => env('SAAS_BILLING_BINANCE_EMAIL', ''),
        'bs_banco' => env('SAAS_BILLING_BS_BANK', ''),
        'bs_cuenta' => env('SAAS_BILLING_BS_ACCOUNT', ''),
        'bs_titular' => env('SAAS_BILLING_BS_HOLDER', ''),
        'bs_cedula' => env('SAAS_BILLING_BS_ID', ''),
        'cop_cuenta' => env('SAAS_BILLING_COP_ACCOUNT', ''),
        'cop_titular' => env('SAAS_BILLING_COP_HOLDER', ''),
        'cop_cc' => env('SAAS_BILLING_COP_ID', ''),
    ],
];
