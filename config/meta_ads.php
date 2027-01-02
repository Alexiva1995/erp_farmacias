<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Configuración global de infraestructura — Meta Marketing API (Solo lectura)
    |--------------------------------------------------------------------------
    |
    | Las credenciales por cuenta (ad_account_id y access_token) viven encriptadas
    | en base de datos (tabla saas_meta_integrations) y se gestionan desde la UI.
    | Este archivo conserva únicamente parámetros globales de infraestructura
    | y la futura configuración OAuth de la aplicación Meta para multi-tenant.
    |
    */
    'api_version' => env('META_ADS_API_VERSION', 'v21.0'),
    'base_url' => env('META_ADS_BASE_URL', 'https://graph.facebook.com'),
    'timeout_seconds' => (int) env('META_ADS_TIMEOUT_SECONDS', 30),
    'default_sync_days' => (int) env('META_ADS_DEFAULT_SYNC_DAYS', 7),
    'lead_source_key' => env('META_ADS_LEAD_SOURCE_KEY', 'meta_ads'),

    // Configuración global OAuth reservada para futuro flujo "Conectar con Facebook" multi-tenant
    'oauth' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
    ],
];
