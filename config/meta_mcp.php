<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Configuración global de infraestructura — Cliente Meta MCP (Solo lectura)
    |--------------------------------------------------------------------------
    |
    | La URL y el token de autenticación del servidor MCP viven encriptados en
    | base de datos (tabla saas_meta_integrations). Aquí solo se definen límites
    | globales y la lista blanca estricta de herramientas de solo lectura.
    |
    */
    'timeout_seconds' => (int) env('META_MCP_TIMEOUT_SECONDS', 30),

    // Lista blanca estricta de herramientas MCP de solo lectura
    'allowed_read_only_tools' => [
        'get_insights',
        'get_campaigns',
        'get_adsets',
        'get_ads',
        'get_ad_account',
        'diagnose_ad',
        'list_insights',
    ],
];
