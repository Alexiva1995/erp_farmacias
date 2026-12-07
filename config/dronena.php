<?php

declare(strict_types=1);

return [
    // URL base por defecto (ambiente de pruebas según documentación oficial de Droguería Nena)
    'base_url' => env('DRONENA_API_BASE_URL', 'http://test.dronena.com:8083'),

    // Sede por defecto (DN: Barquisimeto / Principal, DC: Guarenas / Sucursal)
    'default_branch' => env('DRONENA_API_DEFAULT_BRANCH', 'DN'),

    // Identificación del software de farmacia requerida en VNT001 v2
    'app_name' => env('DRONENA_API_APP_NAME', 'TOVA ERP'),
    'app_version' => env('DRONENA_API_APP_VERSION', '1.0.0'),

    // Tiempo de vida del token GUID en caché (segundos)
    'token_ttl' => (int) env('DRONENA_API_TOKEN_TTL', 1800),

    // Timeout HTTP por petición (segundos)
    'timeout' => (int) env('DRONENA_API_TIMEOUT', 90),

    // Días hacia atrás para consultar facturas si no se especifica fecha en sincronización
    'invoice_lookback_days' => (int) env('DRONENA_API_INVOICE_LOOKBACK_DAYS', 3),
];
